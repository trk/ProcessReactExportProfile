<?php // __(file-not-translatable)

declare(strict_types=1);

use ProcessWire\ProcessReactExportProfile;
use ProcessWire\User;
use ProcessWire\WirePermissionException;
use Totoglu\ProcessReactExportProfile\Plan\ExportPlan;
use Totoglu\ProcessReactExportProfile\Storage\ProfileRepository;
use function ProcessWire\wire;

require_once __DIR__ . '/../bootstrap.php';

test('ProcessReactExportProfile rejects guest and unauthorized users with WirePermissionException', function (): void {
	$pw = \ProcessWire\ProcessWire::getCurrentInstance();
	$module = rpeTestModule();
	$users = $pw->users;
	$originalUser = $users->getCurrentUser();

	try {
		$guest = $users->getGuestUser();
		$users->setCurrentUser($guest);

		expect(fn(): string => $module->___execute())
			->toThrow(WirePermissionException::class);

		expect(function () use ($module): void {
			$module->___executeScreenshot();
		})->toThrow(WirePermissionException::class);

		$chunkJson = $module->___executeChunk();
		$decoded = json_decode($chunkJson, true);
		expect($decoded['ok'] ?? null)->toBeFalse();
	} finally {
		$users->setCurrentUser($originalUser);
	}
});

test('non-superuser is blocked from exporting users, disabling secret scrubbing, or injecting custom finish PHP', function (): void {
	$pw = \ProcessWire\ProcessWire::getCurrentInstance();
	$users = $pw->users;
	$roles = $pw->roles;
	$permissions = $pw->permissions;
	$originalUser = $users->getCurrentUser();

	$tmpUserName = 'rpe_limited_' . bin2hex(random_bytes(3));
	$tmpRoleName = 'rpe-limited-role-' . bin2hex(random_bytes(2));

	try {
		$role = $roles->add($tmpRoleName);
		foreach ([
			ProcessReactExportProfile::PERMISSION_VIEW,
			ProcessReactExportProfile::PERMISSION_RUN,
			ProcessReactExportProfile::PERMISSION_DOWNLOAD,
		] as $permName) {
			$perm = $permissions->get($permName);
			if ($perm && $perm->id) {
				$role->addPermission($perm);
			}
		}
		$roles->save($role);

		$limited = $users->add($tmpUserName);
		$limited->of(false);
		$limited->pass = 'RpeLimitedPass123!';
		$limited->addRole($role);
		$users->save($limited);

		$users->setCurrentUser($limited);
		$module = rpeTestModule();

		$probe = new class extends ProcessReactExportProfile {
			public function checkPlan(ExportPlan $plan): void
			{
				$this->assertCanRunPlan($plan);
			}
		};
		$pw->wire($probe);

		expect(fn() => $probe->checkPlan(new ExportPlan(name: 'u-test', extras: ['users'])))
			->toThrow(WirePermissionException::class);

		expect(fn() => $probe->checkPlan(new ExportPlan(name: 's-test', scrubSecrets: false)))
			->toThrow(WirePermissionException::class);

		expect(fn() => $probe->checkPlan(new ExportPlan(name: 'k-test', secretKeepAllowlist: ['module:Foo:Password'])))
			->toThrow(WirePermissionException::class);

		expect(fn() => $probe->checkPlan(new ExportPlan(name: 'f-test', customFinishPhp: 'echo 1;')))
			->toThrow(WirePermissionException::class);

		// Safe plan succeeds for authorized non-superuser
		$probe->checkPlan(new ExportPlan(name: 'safe-test', scrubSecrets: true, extras: ['roles']));
		expect(true)->toBeTrue();
	} finally {
		$users->setCurrentUser($originalUser);
		$u = $users->get($tmpUserName);
		if ($u && $u->id) {
			$users->delete($u);
		}
		$r = $roles->get($tmpRoleName);
		if ($r && $r->id) {
			$roles->delete($r);
		}
	}
});

test('ProcessReactExportProfile blocks mutations in demo mode and rejects invalid CSRF tokens', function (): void {
	$pw = \ProcessWire\ProcessWire::getCurrentInstance();
	$module = rpeTestModule();
	$originalDemo = $pw->config->demo;
	$originalMethod = $_SERVER['REQUEST_METHOD'] ?? null;

	try {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$pw->config->demo = true;

		$demoChunk = json_decode($module->___executeChunk(), true);
		expect($demoChunk['ok'] ?? null)->toBeFalse()
			->and((string) ($demoChunk['error'] ?? ''))->toContain('demo mode');

		expect(function () use ($module): void {
			$module->___executeDownload();
		})->toThrow(WirePermissionException::class);

		// Restore demo=false, test CSRF rejection on chunk POST
		$pw->config->demo = false;
		$pw->input->post->set('op', 'start');
		$pw->input->post->set('_token', 'forged_csrf_token_000');

		$csrfChunk = json_decode($module->___executeChunk(), true);
		expect($csrfChunk['ok'] ?? null)->toBeFalse()
			->and((string) ($csrfChunk['error'] ?? ''))->toContain('CSRF');
	} finally {
		$pw->config->demo = $originalDemo;
		$pw->input->post->removeAll();
		if ($originalMethod === null) {
			unset($_SERVER['REQUEST_METHOD']);
		} else {
			$_SERVER['REQUEST_METHOD'] = $originalMethod;
		}
	}
});

test('ProfileRepository blocks path traversal and symlinks cleanly', function (): void {
	$tmpBase = sys_get_temp_dir() . '/rpe-sec-repo-' . bin2hex(random_bytes(4));
	mkdir($tmpBase . '/.uploads', 0755, true);
	$outside = sys_get_temp_dir() . '/rpe-outside-' . bin2hex(random_bytes(4)) . '.zip';
	file_put_contents($outside, 'secret');

	$symlinkZip = $tmpBase . '/site-symlink.zip';
	@symlink($outside, $symlinkZip);

	$repo = new ProfileRepository($tmpBase);

	try {
		expect($repo->resolveZipDownloadPath('../../etc/passwd'))->toBeNull()
			->and($repo->resolveZipDownloadPath('symlink'))->toBeNull()
			->and($repo->resolveUploadedScreenshot('../../config.php'))->toBeNull()
			->and($repo->deleteProfile('../../etc'))->toBeFalse();
	} finally {
		@unlink($symlinkZip);
		@unlink($outside);
		$repo->recursiveRemoveDir($tmpBase);
	}
});

test('composer.json and getModuleInfo() remain synchronized and ___install/___uninstall leave zero orphans', function (): void {
	$pw = \ProcessWire\ProcessWire::getCurrentInstance();
	$moduleRoot = dirname(__DIR__, 2);
	$composer = json_decode((string) file_get_contents($moduleRoot . '/composer.json'), true);
	$info = require $moduleRoot . '/ProcessReactExportProfile.info.php';

	expect($composer)->not->toHaveKey('version')
		->and($info['version'] ?? null)->toBe(101)
		->and($composer['require']['trk/processwire-inertia'] ?? null)->toBe('^1.0')
		->and($composer['require']['trk/processwire-react'] ?? null)->toBe('^0.3 || ^1.0')
		->and($info['requires'])->toContain('Inertia', 'React>=30');

	$probe = new class extends ProcessReactExportProfile {
		public function className($options = null)
		{
			$ns = $options === true || (is_array($options) && !empty($options['namespace']));
			$name = $ns ? 'ProcessWire\\ProcessReactExportProfile' : 'ProcessReactExportProfile';
			if (is_array($options) && !empty($options['lowercase'])) {
				return strtolower($name);
			}

			return $name;
		}

		protected function installPage(
			$name = '',
			$parent = null,
			$title = '',
			$template = 'admin',
			$extras = []
		) {
			return wire('pages')->newNullPage();
		}

		protected function uninstallPage()
		{
			return 0;
		}
	};
	$pw->wire($probe);

	$probe->___install();
	expect((int) ($pw->permissions->get(ProcessReactExportProfile::PERMISSION_VIEW)?->id ?? 0))->toBeGreaterThan(0);

	$probe->runtime()->audit('lifecycle.test', 'ok');
	$pw->cache->save(ProcessReactExportProfile::class . '_probe', '1', 60);
	$exportDir = $probe->runtime()->repository()->getBasePath();
	expect(is_dir($exportDir))->toBeTrue();

	try {
		$probe->___uninstall();
		expect(is_dir($exportDir))->toBeFalse()
			->and((int) ($pw->permissions->get(ProcessReactExportProfile::PERMISSION_VIEW)?->id ?? 0))->toBe(0);
	} finally {
		$probe->___install();
	}
});

test('API.md public method list matches ProcessReactExportProfile and ExportProfileRuntime via Reflection', function (): void {
	$apiMd = (string) file_get_contents(dirname(__DIR__, 2) . '/API.md');

	$refMod = new ReflectionClass(ProcessReactExportProfile::class);
	foreach ($refMod->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
		if ($m->getDeclaringClass()->getName() !== ProcessReactExportProfile::class) {
			continue;
		}
		$name = $m->getName();
		if ($name === '__construct') {
			continue;
		}
		$short = str_starts_with($name, '___') ? substr($name, 3) : $name;
		expect($apiMd)->toContain($short);
	}

	$refRuntime = new ReflectionClass(\Totoglu\ProcessReactExportProfile\ExportProfileRuntime::class);
	foreach ($refRuntime->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
		if ($m->getDeclaringClass()->getName() !== \Totoglu\ProcessReactExportProfile\ExportProfileRuntime::class) {
			continue;
		}
		expect($apiMd)->toContain($m->getName());
	}
});

test('___executeUpload validates extensionless tmp_name images via FileValidator and cleans up failed files', function (): void {
	$pw = \ProcessWire\ProcessWire::getCurrentInstance();
	$module = rpeTestModule();
	$repo = $module->runtime()->repository();
	$uploadsDir = $repo->getUploadsPath();

	$originalMethod = $_SERVER['REQUEST_METHOD'] ?? null;
	$originalFiles = $_FILES;
	$createdFiles = [];

	// Create an extensionless temp file just like PHP's upload tmp_name (e.g. /tmp/phpXXXXXX)
	$validTmp = sys_get_temp_dir() . '/phpUploadValid_' . bin2hex(random_bytes(4));
	$img = imagecreatetruecolor(64, 48);
	expect($img)->not->toBeFalse();
	$bg = imagecolorallocate($img, 16, 120, 96);
	if ($bg !== false) {
		imagefilledrectangle($img, 0, 0, 63, 47, $bg);
	}
	imagepng($img, $validTmp);
	unset($img);

	$fakeTmp = sys_get_temp_dir() . '/phpUploadFake_' . bin2hex(random_bytes(4));
	file_put_contents($fakeTmp, "not a real png image\x00\xff");

	try {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$csrf = $pw->session->CSRF;
		$tokenValue = (string) $csrf->getTokenValue();

		$pw->input->post->set('_token', $tokenValue);
		$_FILES = [
			'screenshot' => [
				'name' => 'valid-shot.png',
				'type' => 'image/png',
				'tmp_name' => $validTmp,
				'error' => UPLOAD_ERR_OK,
				'size' => (int) filesize($validTmp),
			],
		];

		$okJson = $module->___executeUpload();
		$okData = json_decode($okJson, true);
		expect($okData)->toBeArray()
			->and($okData['ok'] ?? false)->toBeTrue()
			->and((string) ($okData['filename'] ?? ''))->toStartWith('shot_')
			->and((string) ($okData['filename'] ?? ''))->toEndWith('.png')
			->and((int) ($okData['width'] ?? 0))->toBe(64)
			->and((int) ($okData['height'] ?? 0))->toBe(48);

		$storedFile = $uploadsDir . (string) $okData['filename'];
		expect(is_file($storedFile))->toBeTrue();
		$createdFiles[] = $storedFile;

		$beforeFake = glob($uploadsDir . 'shot_*') ?: [];

		$pw->input->post->set('_token', $tokenValue);
		$_FILES = [
			'screenshot' => [
				'name' => 'bad.png',
				'type' => 'image/png',
				'tmp_name' => $fakeTmp,
				'error' => UPLOAD_ERR_OK,
				'size' => (int) filesize($fakeTmp),
			],
		];

		$badJson = $module->___executeUpload();
		$badData = json_decode($badJson, true);
		expect($badData)->toBeArray()
			->and($badData['ok'] ?? true)->toBeFalse();

		$afterFake = glob($uploadsDir . 'shot_*') ?: [];
		expect($afterFake)->toBe($beforeFake);
	} finally {
		foreach ($createdFiles as $f) {
			if (is_file($f)) {
				unlink($f);
			}
		}
		foreach ([$validTmp, $fakeTmp] as $tmp) {
			if (is_file($tmp)) {
				unlink($tmp);
			}
		}
		$_FILES = $originalFiles;
		$pw->input->post->removeAll();
		if ($originalMethod === null) {
			unset($_SERVER['REQUEST_METHOD']);
		} else {
			$_SERVER['REQUEST_METHOD'] = $originalMethod;
		}
	}
});

test('non-superuser cannot bypass privilege rules via save_preset, cross-user chunk jobs, or sensitive ZIP downloads', function (): void {
	$pw = \ProcessWire\ProcessWire::getCurrentInstance();
	$users = $pw->users;
	$roles = $pw->roles;
	$permissions = $pw->permissions;
	$originalUser = $users->getCurrentUser();
	$originalMethod = $_SERVER['REQUEST_METHOD'] ?? null;

	$suffix = bin2hex(random_bytes(3));
	$roleName = 'rpe-priv-' . $suffix;
	$userAName = 'rpe_user_a_' . $suffix;
	$userBName = 'rpe_user_b_' . $suffix;
	$presetSlug = 'rpe-evil-preset-' . $suffix;
	$sensitiveSlug = 'rpe-sens-' . $suffix;
	$createdJobId = '';

	try {
		$role = $roles->add($roleName);
		foreach ([
			ProcessReactExportProfile::PERMISSION_VIEW,
			ProcessReactExportProfile::PERMISSION_RUN,
			ProcessReactExportProfile::PERMISSION_DOWNLOAD,
		] as $permName) {
			$perm = $permissions->get($permName);
			if ($perm && $perm->id) {
				$role->addPermission($perm);
			}
		}
		$roles->save($role);

		$userA = $users->add($userAName);
		$userA->of(false);
		$userA->pass = 'RpePrivPassA123!';
		$userA->addRole($role);
		$users->save($userA);

		$userB = $users->add($userBName);
		$userB->of(false);
		$userB->pass = 'RpePrivPassB123!';
		$userB->addRole($role);
		$users->save($userB);

		$probe = new class extends ProcessReactExportProfile {
			public function className($options = null)
			{
				$ns = $options === true || (is_array($options) && !empty($options['namespace']));
				$name = $ns ? 'ProcessWire\\ProcessReactExportProfile' : 'ProcessReactExportProfile';
				if (is_array($options) && !empty($options['lowercase'])) {
					return strtolower($name);
				}

				return $name;
			}

			/**
			 * @param array<string, mixed> $payload
			 * @return array<string, mixed>
			 */
			public function runMutation(string $action, array $payload): array
			{
				return $this->handleWorkspaceMutation($action, $payload);
			}
		};
		$pw->wire($probe);

		// 1. User A cannot save a poisoned preset with users, scrubSecrets=false, or customFinishPhp
		$users->setCurrentUser($userA);
		$resCustomPhp = $probe->runMutation('save_preset', [
			'preset_slug' => $presetSlug,
			'preset_label' => 'Evil Preset',
			'plan' => ['name' => 'p', 'customFinishPhp' => 'unlink("/tmp/x");'],
		]);
		expect($resCustomPhp['ok'])->toBeFalse();

		$resUsers = $probe->runMutation('save_preset', [
			'preset_slug' => $presetSlug,
			'preset_label' => 'Evil Users',
			'plan' => ['name' => 'p', 'extras' => ['users']],
		]);
		expect($resUsers['ok'])->toBeFalse();

		$resNoScrub = $probe->runMutation('save_preset', [
			'preset_slug' => $presetSlug,
			'preset_label' => 'Evil Raw',
			'plan' => ['name' => 'p', 'scrubSecrets' => false],
		]);
		expect($resNoScrub['ok'])->toBeFalse();
		expect($probe->runtime()->presetStore()->getPreset($presetSlug))->toBeNull();

		// 2. Cross-user chunk job isolation: User A starts job, User B is denied step & status
		$module = rpeTestModule();
		$runner = $module->runtime()->runner();
		$job = $runner->startJob(
			new ExportPlan(name: 'owner-check-' . $suffix),
			$module->runtime()->collectRulesWithModuleHook(),
			false,
			'ProcessReactExportProfile',
			(int) $userA->id,
		);
		$createdJobId = (string) $job['jobId'];

		$users->setCurrentUser($userB);
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$tokenValue = (string) $pw->session->CSRF->getTokenValue();

		foreach (['status', 'step'] as $op) {
			$pw->input->post->set('op', $op);
			$pw->input->post->set('jobId', $createdJobId);
			$pw->input->post->set('_token', $tokenValue);
			$denied = json_decode($module->___executeChunk(), true);
			expect($denied['ok'] ?? true)->toBeFalse()
				->and((string) ($denied['error'] ?? ''))->toContain('permission');
		}

		// Owner A can still query status cleanly
		$users->setCurrentUser($userA);
		$pw->input->post->set('op', 'status');
		$pw->input->post->set('jobId', $createdJobId);
		$pw->input->post->set('_token', $tokenValue);
		$ownerStatus = json_decode($module->___executeChunk(), true);
		expect($ownerStatus['ok'] ?? false)->toBeTrue();

		// 3. Non-superuser with PERMISSION_DOWNLOAD cannot download a ZIP flagged containsUsers or containsUnredactedSecrets
		$repo = $module->runtime()->repository();
		$repo->ensureDirectories();
		$zipFile = $repo->getBasePath() . 'site-' . $sensitiveSlug . '.zip';
		file_put_contents($zipFile, 'PKTEST');
		$repo->writeMetadata($sensitiveSlug, [
			'slug' => $sensitiveSlug,
			'dirName' => 'site-' . $sensitiveSlug,
			'title' => 'Sensitive',
			'containsUsers' => true,
			'containsUnredactedSecrets' => false,
		], ['name' => $sensitiveSlug], false);

		$pw->input->get->set('profile', $sensitiveSlug);
		expect(function () use ($module): void {
			$module->___executeDownload();
		})->toThrow(WirePermissionException::class);

		// 4. Non-superuser with PERMISSION_DOWNLOAD cannot download a ZIP whose manifest is missing (fail-closed)
		$missingManifestSlug = 'rpe-nomani-' . $suffix;
		$missingManifestZip = $repo->getBasePath() . 'site-' . $missingManifestSlug . '.zip';
		file_put_contents($missingManifestZip, 'PKNOMANI');
		$pw->input->get->set('profile', $missingManifestSlug);
		expect(function () use ($module): void {
			$module->___executeDownload();
		})->toThrow(WirePermissionException::class);
		@unlink($missingManifestZip);
	} finally {
		$pw->input->post->removeAll();
		$pw->input->get->removeAll();
		if ($originalMethod === null) {
			unset($_SERVER['REQUEST_METHOD']);
		} else {
			$_SERVER['REQUEST_METHOD'] = $originalMethod;
		}
		$users->setCurrentUser($originalUser);
		$mod = rpeTestModule();
		$repo = $mod->runtime()->repository();
		if ($createdJobId !== '') {
			$jobFile = $repo->getJobsPath() . $createdJobId . '.json';
			$stageDir = $repo->getJobsPath() . 'stage-' . $createdJobId;
			if (is_file($jobFile)) {
				unlink($jobFile);
			}
			if (is_dir($stageDir)) {
				$repo->recursiveRemoveDir($stageDir);
			}
		}
		$repo->deleteProfile($sensitiveSlug);
		$mod->runtime()->presetStore()->deletePreset($presetSlug);
		foreach ([$userAName, $userBName] as $uname) {
			$u = $users->get($uname);
			if ($u && $u->id) {
				$users->delete($u);
			}
		}
		$r = $roles->get($roleName);
		if ($r && $r->id) {
			$roles->delete($r);
		}
	}
});

test('ProcessReactExportProfile executeNavJSON enforces RBAC and emits clickable root URL and vector icons', function (): void {
	$pw = \ProcessWire\ProcessWire::getCurrentInstance();
	$users = $pw->users;
	$originalUser = $users->getCurrentUser();
	$module = rpeTestModule();
	$module->init();

	try {
		$users->setCurrentUser($users->getGuestUser());
		expect(fn () => $module->executeNavJSON())->toThrow(WirePermissionException::class);

		$super = $users->get((int) ($pw->config->superUserPageID ?: 41));
		if ($super instanceof User && $super->id) {
			$users->setCurrentUser($super);
		}

		$navJson = json_decode((string) $module->executeNavJSON(), true, 16, JSON_THROW_ON_ERROR);
		expect($navJson)->toBeArray()
			->and($navJson['add'] ?? null)->toBeNull()
			->and($navJson['list'] ?? [])->toHaveCount(3)
			->and((string) ($navJson['list'][0]['url'] ?? ''))->toStartWith('/')
			->and($navJson['list'][1]['url'] ?? '')->toBe('builder/')
			->and($navJson['list'][2]['url'] ?? '')->toBe('presets/')
			->and(array_column($navJson['list'] ?? [], 'icon'))->toBe([
				'rwv--archive',
				'rwv--package-export',
				'rwv--bookmarks',
			]);

		$css = (string) file_get_contents(\ProcessWire\React::instance($pw)->icons()->generateAdminCss());
		foreach (array_column($navJson['list'] ?? [], 'icon') as $navIcon) {
			expect($css)->toContain('.fa-' . (string) $navIcon);
		}
	} finally {
		if ($originalUser instanceof User && $originalUser->id) {
			$users->setCurrentUser($originalUser);
		}
	}
});

test('ProcessReactExportProfile deferred workspace hooks are idempotent and detachable via React::forgetDeferredRegistrations()', function (): void {
	$pw = \ProcessWire\ProcessWire::getCurrentInstance();
	$react = \ProcessWire\React::instance($pw);
	$wsBefore = count($react->getHooks('registerWorkspaces'));
	$wdBefore = count($react->getHooks('registerWidgets'));

	$probe = new ProcessReactExportProfile();
	$pw->wire($probe);

	try {
		$probe->init();
		$probe->init();
		expect(count($react->getHooks('registerWorkspaces')))->toBe($wsBefore + 1)
			->and(count($react->getHooks('registerWidgets')))->toBe($wdBefore + 1);
	} finally {
		\ProcessWire\React::forgetDeferredRegistrations($probe);
	}

	expect(count($react->getHooks('registerWorkspaces')))->toBe($wsBefore)
		->and(count($react->getHooks('registerWidgets')))->toBe($wdBefore);
});

test('ProcessReactExportProfile is autoload => false and lazily pulled via reactCapabilities on clean boot', function (): void {
	$info = (require dirname(__DIR__, 2) . '/ProcessReactExportProfile.info.php');
	expect($info['autoload'] ?? null)->toBeFalse()
		->and($info['reactCapabilities'] ?? null)->toBe(['workspace', 'icons'])
		->and((new ProcessReactExportProfile())->isAutoload())->toBeFalse();

	$pw = \ProcessWire\ProcessWire::getCurrentInstance();
	expect($pw->modules->isAutoload('ProcessReactExportProfile'))->toBeFalse();

	$root = dirname(__DIR__, 5);
	$code = <<<'PHP'
require __ROOT__ . '/wire/core/ProcessWire.php';
$config = \ProcessWire\ProcessWire::buildConfig(__ROOT__);
$wire = new \ProcessWire\ProcessWire($config);
$home = $wire->pages->get(1);
if ($home && $home->id) {
	$wire->fuel->set('page', $home);
}
$loadedBefore = !($wire->modules->offsetGet('ProcessReactExportProfile') instanceof \ProcessWire\ModulePlaceholder)
	&& class_exists(\ProcessWire\ProcessReactExportProfile::class, false);
$classBefore = class_exists(\ProcessWire\ProcessReactExportProfile::class, false);
/** @var \ProcessWire\React $react */
$react = $wire->modules->get('React');
$discovered = $react->discoverCapabilityModules();
$loadedAfterDiscover = !($wire->modules->offsetGet('ProcessReactExportProfile') instanceof \ProcessWire\ModulePlaceholder)
	&& class_exists(\ProcessWire\ProcessReactExportProfile::class, false);
// Guest user must still succeed when React pulls capabilities
$guest = $wire->users->getGuestUser();
$wire->users->setCurrentUser($guest);
$ws = $react->workspaces();
$wd = $react->widgets();
$tmpAssets = sys_get_temp_dir() . '/rpe-cleanboot-' . bin2hex(random_bytes(4)) . '/';
mkdir($tmpAssets, 0777, true);
$origAssets = $wire->config->paths->assets;
$wire->config->paths->assets = $tmpAssets;
$cssPath = $react->icons()->generateAdminCss();
$wire->config->paths->assets = $origAssets;
$css = (string) @file_get_contents($cssPath);
$wire->files->rmdir($tmpAssets, true);
echo json_encode([
	'loaded_before' => $loadedBefore,
	'class_before' => $classBefore,
	'discovered_ws' => in_array('ProcessReactExportProfile', $discovered['workspace'] ?? [], true),
	'discovered_icons' => in_array('ProcessReactExportProfile', $discovered['icons'] ?? [], true),
	'loaded_after_discover' => $loadedAfterDiscover,
	'loaded_after_pull' => $wire->modules->offsetGet('ProcessReactExportProfile') instanceof \ProcessWire\ProcessReactExportProfile,
	'has_workspace' => $ws->has('export-profile'),
	'has_widget' => $wd->has('export-profile-overview'),
	'icon_archive' => \Totoglu\React\Icon\IconManager::isAdminIconRegistered('archive'),
	'icon_pkg' => \Totoglu\React\Icon\IconManager::isAdminIconRegistered('package-export'),
	'icon_bookmarks' => \Totoglu\React\Icon\IconManager::isAdminIconRegistered('bookmarks'),
	'css_has_pkg' => str_contains($css, '.fa-rwv--package-export'),
], JSON_THROW_ON_ERROR);
PHP;
	$code = str_replace('__ROOT__', var_export($root, true), $code);

	$spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
	$proc = proc_open([PHP_BINARY, '-r', $code], $spec, $pipes, $root);
	expect(is_resource($proc))->toBeTrue();
	fclose($pipes[0]);
	$stdout = (string) stream_get_contents($pipes[1]);
	$stderr = (string) stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$exit = proc_close($proc);

	expect($exit)->toBe(0, 'Subprocess failed: ' . $stderr)
		->and($stderr)->toBe('');
	$data = json_decode($stdout, true, 16, JSON_THROW_ON_ERROR);
	expect($data['loaded_before'] ?? null)->toBeFalse()
		->and($data['class_before'] ?? null)->toBeFalse()
		->and($data['discovered_ws'] ?? null)->toBeTrue()
		->and($data['discovered_icons'] ?? null)->toBeTrue()
		->and($data['loaded_after_discover'] ?? null)->toBeFalse()
		->and($data['loaded_after_pull'] ?? null)->toBeTrue()
		->and($data['has_workspace'] ?? null)->toBeTrue()
		->and($data['has_widget'] ?? null)->toBeTrue()
		->and($data['icon_archive'] ?? null)->toBeTrue()
		->and($data['icon_pkg'] ?? null)->toBeTrue()
		->and($data['icon_bookmarks'] ?? null)->toBeTrue()
		->and($data['css_has_pkg'] ?? null)->toBeTrue();
});

test('ProcessReactExportProfile rejects oversized JSON bodies with 413, rejects GET on action/, and never leaks config statements in non-superuser props', function (): void {
	$pw = \ProcessWire\ProcessWire::getCurrentInstance();
	$users = $pw->users;
	$roles = $pw->roles;
	$permissions = $pw->permissions;
	$originalUser = $users->getCurrentUser();

	$tmpUserName = 'rpe_viewer_' . bin2hex(random_bytes(3));
	$tmpRoleName = 'rpe-viewer-role-' . bin2hex(random_bytes(2));

	try {
		$role = $roles->add($tmpRoleName);
		$viewPerm = $permissions->get(ProcessReactExportProfile::PERMISSION_VIEW);
		if ($viewPerm && $viewPerm->id) {
			$role->addPermission($viewPerm);
		}
		$roles->save($role);

		$viewer = $users->add($tmpUserName);
		$viewer->of(false);
		$viewer->pass = 'RpeViewerPass123!';
		$viewer->addRole($role);
		$users->save($viewer);

		// 1. Test GET on action/ is rejected (405)
		$probe = new class extends ProcessReactExportProfile {
			public string $mockRawBody = '';
			/** @var array<string, mixed> */
			public array $capturedProps = [];

			public function className($options = null)
			{
				$ns = $options === true || (is_array($options) && !empty($options['namespace']));
				$name = $ns ? 'ProcessWire\\ProcessReactExportProfile' : 'ProcessReactExportProfile';
				if (is_array($options) && !empty($options['lowercase'])) {
					return strtolower($name);
				}

				return $name;
			}

			protected function readRawJsonBody(): string
			{
				return $this->mockRawBody;
			}

			public function inertiaRender(\UnitEnum|string $component, array $props = []): \Totoglu\Inertia\PageResponse
			{
				$this->capturedProps = $props;

				return parent::inertiaRender($component, $props);
			}
		};
		$pw->wire($probe);

		$_SERVER['REQUEST_METHOD'] = 'GET';
		$getRes = json_decode($probe->___executeAction(), true);
		expect($getRes['ok'] ?? true)->toBeFalse()
			->and((string) ($getRes['error'] ?? ''))->toContain('POST request required.');

		// 2. Test oversized JSON payload (> MAX_JSON_BODY_BYTES) fails explicitly on chunk/ and action/
		$prevContentType = $_SERVER['CONTENT_TYPE'] ?? null;
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['CONTENT_TYPE'] = 'application/json';
		$probe->mockRawBody = str_repeat('a', ProcessReactExportProfile::MAX_JSON_BODY_BYTES + 32);

		$chunkErr = json_decode($probe->___executeChunk(), true);
		expect($chunkErr['ok'] ?? true)->toBeFalse()
			->and((string) ($chunkErr['error'] ?? ''))->toContain('exceeds maximum size limit');

		$probe->___executeAction();
		expect($probe->capturedProps['feedback']['ok'] ?? true)->toBeFalse()
			->and((string) ($probe->capturedProps['feedback']['message'] ?? ''))->toContain('exceeds maximum size limit');

		// 3. Test non-superuser VIEW props have zero raw statement/valueSource in audit.configDiffs
		$probe->mockRawBody = '';
		$_SERVER['REQUEST_METHOD'] = 'GET';
		unset($_SERVER['CONTENT_TYPE']);
		$users->setCurrentUser($viewer);
		$probe->capturedProps = [];
		$probe->___execute();

		expect($probe->capturedProps['isSuperuser'] ?? true)->toBeFalse();
		foreach ((array) ($probe->capturedProps['audit']['configDiffs'] ?? []) as $diff) {
			expect(array_key_exists('statement', $diff))->toBeFalse()
				->and(array_key_exists('valueSource', $diff))->toBeFalse()
				->and($diff)->toHaveKeys(['property', 'preview', 'isCustom', 'sensitive']);
		}
	} finally {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		unset($_SERVER['CONTENT_TYPE']);
		$users->setCurrentUser($originalUser);
		$u = $users->get("name={$tmpUserName}");
		if ($u && $u->id) {
			$users->delete($u, true);
		}
		$r = $roles->get("name={$tmpRoleName}");
		if ($r && $r->id) {
			$roles->delete($r);
		}
	}
});
