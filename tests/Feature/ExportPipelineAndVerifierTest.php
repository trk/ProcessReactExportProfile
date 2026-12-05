<?php // __(file-not-translatable)

declare(strict_types=1);

use Totoglu\ProcessReactExportProfile\Contributor\ContributorCollector;
use Totoglu\ProcessReactExportProfile\Contributor\ContributorRuleSet;
use Totoglu\ProcessReactExportProfile\Contributor\MergedContributorRules;
use Totoglu\ProcessReactExportProfile\Contributor\ProfileContributorInterface;
use Totoglu\ProcessReactExportProfile\Engine\ChunkedExportRunner;
use Totoglu\ProcessReactExportProfile\Engine\ConfigCompiler;
use Totoglu\ProcessReactExportProfile\Engine\DatabaseExporter;
use Totoglu\ProcessReactExportProfile\Engine\FileArchiver;
use Totoglu\ProcessReactExportProfile\Engine\FinishScriptGenerator;
use Totoglu\ProcessReactExportProfile\Engine\PreflightAuditor;
use Totoglu\ProcessReactExportProfile\Engine\ProfileVerifier;
use Totoglu\ProcessReactExportProfile\Engine\SecretScanner;
use Totoglu\ProcessReactExportProfile\ExportProfileRuntime;
use Totoglu\ProcessReactExportProfile\Plan\ExportPlan;
use Totoglu\ProcessReactExportProfile\Queue\ExportProfileQueue;
use Totoglu\ProcessReactExportProfile\Storage\PresetStore;
use Totoglu\ProcessReactExportProfile\Storage\ProfileRepository;
use function ProcessWire\wire;

require_once __DIR__ . '/../bootstrap.php';

test('ChunkedExportRunner executes 6-step pipeline cleanly and produces verified Directory + ZIP outputs with modern InnoDB + utf8mb4', function (): void {
	$pw = \ProcessWire\ProcessWire::getCurrentInstance();
	expect($pw)->not->toBeNull();

	$tmpExportBase = sys_get_temp_dir() . '/rpe-pipe-' . bin2hex(random_bytes(4));
	mkdir($tmpExportBase, 0755, true);

	try {
		$repo = new ProfileRepository($tmpExportBase);
		$pw->wire($repo);
		$configCompiler = new ConfigCompiler();
		$secretScanner = new SecretScanner();
		$dbExporter = new DatabaseExporter($secretScanner);
		$fileArchiver = new FileArchiver();
		$finishGen = new FinishScriptGenerator();
		$verifier = new ProfileVerifier();

		foreach ([$configCompiler, $secretScanner, $dbExporter, $fileArchiver, $verifier] as $svc) {
			$pw->wire($svc);
		}

		$runner = new ChunkedExportRunner(
			$repo,
			$configCompiler,
			$dbExporter,
			$fileArchiver,
			$finishGen,
			$verifier,
			$secretScanner,
		);
		$pw->wire($runner);

		$rules = new MergedContributorRules([
			new ContributorRuleSet(
				id: 'test-contrib',
				moduleName: 'TestContrib',
				label: 'Test Contributor',
				finishSteps: [
					[
						'id' => 'custom-step-ok',
						'label' => 'Run custom verification task',
						'module' => 'React',
						'method' => 'getModuleInfo',
						'defaultEnabled' => true,
					],
				],
			),
		]);

		// Scope files strictly to light directories (templates off/assets off, classes on) for fast test execution
		$plan = new ExportPlan(
			name: 'ci-smoke',
			title: 'CI Smoke Profile',
			summary: 'Automated export test profile',
			version: '1.2.3',
			target: ExportPlan::TARGET_BOTH,
			packagingMode: ExportPlan::MODE_SLIM,
			includeConfigDevExample: true,
			includeComposerManifest: true,
			siteDirectories: [
				'templates' => true,
				'classes' => true,
				'modules' => false,
				'assets' => false,
				'entries' => false,
				'blocks' => false,
				'ai' => false,
				'forms' => false,
				'navigation' => false,
				'inertia' => false,
				'migrations' => false,
				'seeders' => false,
				'queue' => false,
				'schedule' => false,
				'profiles' => false,
			],
			preserveModernEngine: true,
			scrubSecrets: true,
			finishTasks: ['clear_caches', 'refresh_modules', 'custom-step-ok'],
		);

		$job = $runner->startJob($plan, $rules, false, 'ProcessReactExportProfile');
		expect($job['status'])->toBe('running');

		$guard = 0;
		while ($job['status'] === 'running' && $guard < 50) {
			$job = $runner->runStep((string) $job['jobId'], $rules, 200);
			$guard++;
		}

		expect($job['status'])->toBe('completed')
			->and($job['percent'])->toBe(100)
			->and($job['verification']['ok'])->toBeTrue()
			->and($job['verification']['status'])->toBe('verified');

		$dir = $tmpExportBase . '/site-ci-smoke';
		$zip = $tmpExportBase . '/site-ci-smoke.zip';

		expect(is_dir($dir))->toBeTrue()
			->and(is_file($zip))->toBeTrue()
			->and(is_file($dir . '/config.php'))->toBeTrue()
			->and(is_file($dir . '/config-dev.php.example'))->toBeTrue()
			->and(is_file($dir . '/composer-requirements.json'))->toBeTrue()
			->and(is_file($dir . '/install/info.php'))->toBeTrue()
			->and(is_file($dir . '/install/install.sql'))->toBeTrue()
			->and(is_file($dir . '/install/finish.php'))->toBeTrue()
			->and(is_file($dir . '/manifest.json'))->toBeTrue();

		// Modern InnoDB + utf8mb4 preserved cleanly (official swapped-if bug fixed!)
		$sql = (string) file_get_contents($dir . '/install/install.sql');
		expect($sql)->toContain('ENGINE=InnoDB')
			->toContain('utf8mb4')
			->not->toContain("'ProcessReactExportProfile'");

		$finishPhp = (string) file_get_contents($dir . '/install/finish.php');
		expect($finishPhp)->toContain("defined('PROCESSWIRE_INSTALL')")
			->toContain('$wire->cache->deleteAll()')
			->toContain('$wire->modules->refresh(true)')
			->toContain("isInstalled('React')");

		// Also verify ZIP-only verification passes cleanly when directory is removed
		$repo->recursiveRemoveDir($dir);
		$zipOnlyVerify = $verifier->verify($dir, $zip);
		expect($zipOnlyVerify['ok'])->toBeTrue()
			->and($zipOnlyVerify['status'])->toBe('verified');
	} finally {
		if (is_dir($tmpExportBase)) {
			$repoCleanup = new ProfileRepository($tmpExportBase);
			$repoCleanup->recursiveRemoveDir($tmpExportBase);
		}
	}
});

test('DatabaseExporter converts InnoDB+utf8mb4 to MyISAM+utf8 only when preserveModernEngine is explicitly false', function (): void {
	$pw = \ProcessWire\ProcessWire::getCurrentInstance();
	$tmpDir = sys_get_temp_dir() . '/rpe-legacy-' . bin2hex(random_bytes(4));
	mkdir($tmpDir, 0755, true);

	try {
		$secretScanner = new SecretScanner();
		$pw->wire($secretScanner);
		$exporter = new DatabaseExporter($secretScanner);
		$pw->wire($exporter);

		$plan = new ExportPlan(
			name: 'legacy-test',
			preserveModernEngine: false,
			tablePolicies: ['pages' => 'schema_only', 'modules' => 'schema_only', 'templates' => 'schema_only', 'fields' => 'schema_only'],
		);
		$res = $exporter->export($tmpDir . '/', $plan, new MergedContributorRules());
		expect($res['file'])->not->toBe('')
			->and(is_file($res['file']))->toBeTrue();

		$sql = (string) file_get_contents($res['file']);
		expect($sql)->toContain('ENGINE=MyISAM')
			->toContain('DEFAULT CHARSET=utf8');
	} finally {
		@unlink($tmpDir . '/install.sql');
		@rmdir($tmpDir);
	}
});

test('ProfileVerifier detects forbidden files and leaked exporter rows', function (): void {
	$tmpProfile = sys_get_temp_dir() . '/rpe-badprof-' . bin2hex(random_bytes(4));
	mkdir($tmpProfile . '/install/files', 0755, true);
	mkdir($tmpProfile . '/templates', 0755, true);
	file_put_contents($tmpProfile . '/config.php', "<?php\n");
	file_put_contents($tmpProfile . '/down.json', '{"status":503}');
	file_put_contents($tmpProfile . '/install/info.php', "<?php\nif(!defined('PROCESSWIRE_INSTALL')) die();\n\$info = ['title'=>'Bad'];");
	file_put_contents($tmpProfile . '/install/install.sql', str_repeat(' ', 300) . "\nCREATE TABLE `pages` (`id` INT);\nCREATE TABLE `modules` (`id` INT);\nINSERT INTO `modules` VALUES(1, 'ProcessReactExportProfile', '');\n# --- /WireDatabaseBackup");

	try {
		$verifier = new ProfileVerifier();
		$res = $verifier->verify($tmpProfile);
		expect($res['ok'])->toBeFalse()
			->and($res['status'])->toBe('failed');

		$byId = [];
		foreach ($res['checks'] as $check) {
			$byId[$check['id']] = $check;
		}
		expect($byId['sql_integrity']['passed'])->toBeFalse()
			->and($byId['forbidden_artifacts']['passed'])->toBeFalse();
	} finally {
		@unlink($tmpProfile . '/config.php');
		@unlink($tmpProfile . '/down.json');
		@unlink($tmpProfile . '/install/info.php');
		@unlink($tmpProfile . '/install/install.sql');
		@rmdir($tmpProfile . '/install/files');
		@rmdir($tmpProfile . '/install');
		@rmdir($tmpProfile . '/templates');
		@rmdir($tmpProfile);
	}
});

test('PresetStore saves, loads, and deletes custom presets cleanly under isolated directory', function (): void {
	$tmpPresets = sys_get_temp_dir() . '/rpe-presets-' . bin2hex(random_bytes(4));
	$store = new PresetStore($tmpPresets);

	try {
		$builtIns = $store->listPresets();
		expect(count($builtIns))->toBe(3);

		$saveRes = $store->savePreset('agency-starter', 'Agency Starter', 'Custom recipe', [
			'name' => 'agency-starter',
			'target' => 'zip',
			'packagingMode' => 'full',
		]);
		expect($saveRes['ok'])->toBeTrue()
			->and(is_file($tmpPresets . '/agency-starter.json'))->toBeTrue();

		$loaded = $store->getPreset('agency-starter');
		expect($loaded)->not->toBeNull()
			->and($loaded['builtIn'])->toBeFalse()
			->and($loaded['plan']['target'])->toBe('zip');

		expect($store->deletePreset('agency-starter'))->toBeTrue()
			->and(is_file($tmpPresets . '/agency-starter.json'))->toBeFalse();
	} finally {
		if (is_file($tmpPresets . '/agency-starter.json')) {
			unlink($tmpPresets . '/agency-starter.json');
		}
		if (is_dir($tmpPresets)) {
			rmdir($tmpPresets);
		}
	}
});

test('CLI commands profile:audit, profile:list, and profile:verify execute cleanly via vendor/bin/wire', function (): void {
	$root = dirname(__DIR__, 5);
	$auditOut = shell_exec('cd ' . escapeshellarg($root) . ' && php vendor/bin/wire profile:audit --json');
	$auditJson = json_decode((string) $auditOut, true);
	expect($auditJson)->toBeArray()
		->and($auditJson['ok'] ?? false)->toBeTrue()
		->and($auditJson['data']['metrics'] ?? null)->toBeArray();

	$listOut = shell_exec('cd ' . escapeshellarg($root) . ' && php vendor/bin/wire profile:list --json');
	$listJson = json_decode((string) $listOut, true);
	expect($listJson)->toBeArray()
		->and($listJson['ok'] ?? false)->toBeTrue()
		->and(count((array) ($listJson['data']['presets'] ?? [])))->toBeGreaterThanOrEqual(3);
});

test('SecretScanner::collectRedactedSecretValues and ProfileVerifier detect config.php secret leaks in directory and ZIP modes', function (): void {
	$pw = \ProcessWire\ProcessWire::getCurrentInstance();
	$scanner = new SecretScanner();
	$pw->wire($scanner);

	$configDiffs = [
		'customApiSecret' => [
			'property' => 'customApiSecret',
			'statement' => "\$config->customApiSecret = 'sk_live_leaked_secret_887766';",
			'valueSource' => "'sk_live_leaked_secret_887766'",
			'preview' => "'sk_live_leaked_secret_887766'",
			'isCustom' => true,
		],
		'keepMeSecret' => [
			'property' => 'keepMeSecret',
			'statement' => "\$config->keepMeSecret = 'sk_live_kept_explicitly_1122';",
			'valueSource' => "'sk_live_kept_explicitly_1122'",
			'preview' => "'sk_live_kept_explicitly_1122'",
			'isCustom' => true,
		],
	];

	$needles = $scanner->collectRedactedSecretValues(
		new MergedContributorRules(),
		$configDiffs,
		['config:keepMeSecret'],
		[],
	);
	expect($needles)->toContain('sk_live_leaked_secret_887766')
		->not->toContain('sk_live_kept_explicitly_1122');

	$tmpProfile = sys_get_temp_dir() . '/rpe-cfgleak-' . bin2hex(random_bytes(4));
	mkdir($tmpProfile . '/install/files', 0755, true);
	mkdir($tmpProfile . '/templates', 0755, true);
	$validSql = str_repeat(' ', 300) . "\nCREATE TABLE `pages` (`id` INT);\nCREATE TABLE `modules` (`id` INT);\n# --- /WireDatabaseBackup";
	file_put_contents($tmpProfile . '/install/info.php', "<?php\nif(!defined('PROCESSWIRE_INSTALL')) die();\n\$info = ['title'=>'Leak Test'];");
	file_put_contents($tmpProfile . '/install/install.sql', $validSql);
	file_put_contents($tmpProfile . '/config.php', "<?php\n\$config->customApiSecret = 'sk_live_leaked_secret_887766';\n");

	$zipPath = sys_get_temp_dir() . '/rpe-cfgleak-' . bin2hex(random_bytes(4)) . '.zip';

	try {
		$verifier = new ProfileVerifier();

		// Directory check catches leak in config.php
		$dirFail = $verifier->verify($tmpProfile, null, ['sk_live_leaked_secret_887766']);
		expect($dirFail['ok'])->toBeFalse();

		// ZIP-only check catches leak in config.php inside archive
		$archiver = new FileArchiver();
		$pw->wire($archiver);
		$zipRes = $archiver->archiveDirectoryToZip($tmpProfile, 'site-leak-test', $zipPath);
		expect($zipRes['ok'])->toBeTrue();

		$zipFail = $verifier->verify($tmpProfile . '-missing', $zipPath, ['sk_live_leaked_secret_887766']);
		expect($zipFail['ok'])->toBeFalse();

		// Scrubbing config.php makes verification pass cleanly
		file_put_contents($tmpProfile . '/config.php', "<?php\n\$config->customApiSecret = ''; // scrubbed\n");
		$dirPass = $verifier->verify($tmpProfile, null, ['sk_live_leaked_secret_887766']);
		expect($dirPass['ok'])->toBeTrue()
			->and($dirPass['status'])->toBe('verified');
	} finally {
		$repoCleanup = new ProfileRepository($tmpProfile);
		if (is_dir($tmpProfile)) {
			$repoCleanup->recursiveRemoveDir($tmpProfile);
		}
		if (is_file($zipPath)) {
			unlink($zipPath);
		}
	}
});

test('PresetStore rejects overwriting built-in preset slugs and ProfileRepository::pruneStaleArtifacts cleans expired temp files', function (): void {
	$tmpBase = sys_get_temp_dir() . '/rpe-prune-' . bin2hex(random_bytes(4));
	mkdir($tmpBase . '/.jobs/stage-old123', 0755, true);
	mkdir($tmpBase . '/.jobs/stage-fresh456', 0755, true);
	mkdir($tmpBase . '/.jobs/.locks', 0755, true);
	mkdir($tmpBase . '/.uploads', 0755, true);
	mkdir($tmpBase . '/presets', 0755, true);

	$repo = new ProfileRepository($tmpBase);
	$presets = new PresetStore($tmpBase . '/presets');
	$activeLockFp = null;

	try {
		foreach (PresetStore::BUILT_IN_SLUGS as $builtInSlug) {
			$res = $presets->savePreset($builtInSlug, 'Hijacked', '', ['name' => 'hijack']);
			expect($res['ok'])->toBeFalse()
				->and($res['error'])->toContain('Built-in preset slugs cannot be overwritten');
		}

		$oldJobJson = $tmpBase . '/.jobs/deadbeefdeadbeef.json';
		$freshJobJson = $tmpBase . '/.jobs/1122334455667788.json';
		$oldShot = $tmpBase . '/.uploads/shot_old123.png';
		$freshShot = $tmpBase . '/.uploads/shot_fresh123.png';
		$oldStage = $tmpBase . '/.jobs/stage-old123';
		$oldJobLock = $tmpBase . '/.jobs/.locks/job-old123.lock';
		$freshJobLock = $tmpBase . '/.jobs/.locks/job-fresh456.lock';
		$activeJobLock = $tmpBase . '/.jobs/.locks/job-active789.lock';
		$slugKeepLock = $tmpBase . '/.jobs/.locks/slug-keep.lock';

		file_put_contents($oldJobJson, '{}');
		file_put_contents($freshJobJson, '{}');
		file_put_contents($oldShot, 'old');
		file_put_contents($freshShot, 'fresh');
		file_put_contents($oldStage . '/marker.txt', 'old');
		file_put_contents($oldJobLock, '');
		file_put_contents($freshJobLock, '');
		file_put_contents($activeJobLock, '');
		file_put_contents($slugKeepLock, '');

		$oldTime = time() - 7200;
		touch($oldJobJson, $oldTime);
		touch($oldShot, $oldTime);
		touch($oldStage, $oldTime);
		touch($oldJobLock, $oldTime);
		touch($activeJobLock, $oldTime);
		touch($slugKeepLock, $oldTime);

		$activeLockFp = fopen($activeJobLock, 'c+');
		expect($activeLockFp)->not->toBeFalse();
		if (is_resource($activeLockFp)) {
			expect(flock($activeLockFp, LOCK_EX | LOCK_NB))->toBeTrue();
		}

		$pruned = $repo->pruneStaleArtifacts(3600);
		expect($pruned)->toBe(4)
			->and(is_file($oldJobJson))->toBeFalse()
			->and(is_file($oldShot))->toBeFalse()
			->and(is_dir($oldStage))->toBeFalse()
			->and(is_file($oldJobLock))->toBeFalse()
			->and(is_file($freshJobJson))->toBeTrue()
			->and(is_file($freshShot))->toBeTrue()
			->and(is_dir($tmpBase . '/.jobs/stage-fresh456'))->toBeTrue()
			->and(is_file($freshJobLock))->toBeTrue()
			->and(is_file($activeJobLock))->toBeTrue()
			->and(is_file($slugKeepLock))->toBeTrue();
	} finally {
		if (is_resource($activeLockFp)) {
			flock($activeLockFp, LOCK_UN);
			fclose($activeLockFp);
		}
		$repo->recursiveRemoveDir($tmpBase);
	}
});

test('ExportProfileQueue::handle invokes collectContributors hook and produces a verified profile', function (): void {
	$pw = \ProcessWire\ProcessWire::getCurrentInstance();
	$runtime = ExportProfileRuntime::make($pw);
	$slug = 'rpe-queue-' . bin2hex(random_bytes(3));
	$hookFired = false;

	$hookId = $pw->addHookAfter(
		'ProcessReactExportProfile::collectContributors',
		static function (\ProcessWire\HookEvent $event) use (&$hookFired): void {
			$hookFired = true;
			/** @var ContributorCollector $collector */
			$collector = $event->arguments(0);
			$collector->add(new class implements ProfileContributorInterface {
				public function contribute(\ProcessWire\ProcessWire $wire): ContributorRuleSet
				{
					return new ContributorRuleSet(
						id: 'queue-hook-probe',
						moduleName: 'React',
						label: 'Queue Hook Probe',
						finishSteps: [
							[
								'id' => 'queue-probe-step',
								'label' => 'Queue Hook Probe Step',
								'module' => 'React',
								'method' => 'getModuleInfo',
								'defaultEnabled' => true,
							],
						],
					);
				}
			});
		},
	);

	try {
		$plan = new ExportPlan(
			name: $slug,
			title: 'Queue Hook Smoke Profile',
			target: ExportPlan::TARGET_DIRECTORY,
			siteDirectories: [
				'templates' => true,
				'classes' => true,
				'modules' => false,
				'assets' => false,
			],
			finishTasks: ['clear_caches', 'refresh_modules', 'queue-probe-step'],
		);

		$queue = new ExportProfileQueue();
		$queue->handle([
			'plan' => $plan->toArray(),
			'allowCustomFinishPhp' => false,
			'requestedBy' => 'pest-test',
		]);

		expect($hookFired)->toBeTrue();
		$summary = $runtime->repository()->getProfileSummary($slug);
		expect($summary)->not->toBeNull()
			->and($summary['verificationStatus'])->toBe('verified');

		$finishPhp = (string) file_get_contents($runtime->repository()->getBasePath() . 'site-' . $slug . '/install/finish.php');
		expect($finishPhp)->toContain('Queue Hook Probe Step');
	} finally {
		$pw->removeHook($hookId);
		$runtime->repository()->deleteProfile($slug);
		$runtime->invalidateAuditCache();
	}
});

test('CLI commands profile:export and profile:verify execute a scoped ZIP export cleanly via vendor/bin/wire', function (): void {
	$pw = \ProcessWire\ProcessWire::getCurrentInstance();
	$runtime = ExportProfileRuntime::make($pw);
	$root = dirname(__DIR__, 5);
	$presetSlug = 'rpe-cli-preset-' . bin2hex(random_bytes(3));
	$profileSlug = 'rpe-cli-prof-' . bin2hex(random_bytes(3));

	try {
		$saved = $runtime->presetStore()->savePreset($presetSlug, 'CLI Smoke Preset', 'Fast scoped preset', [
			'name' => $profileSlug,
			'target' => ExportPlan::TARGET_ZIP,
			'packagingMode' => ExportPlan::MODE_SLIM,
			'siteDirectories' => [
				'templates' => true,
				'classes' => true,
				'modules' => false,
				'assets' => false,
			],
		]);
		expect($saved['ok'])->toBeTrue();

		$exportCmd = 'cd ' . escapeshellarg($root) . ' && php vendor/bin/wire profile:export '
			. escapeshellarg($profileSlug) . ' --preset=' . escapeshellarg($presetSlug) . ' --json';
		$exportOut = shell_exec($exportCmd);
		$exportJson = json_decode((string) $exportOut, true);
		expect($exportJson)->toBeArray()
			->and($exportJson['ok'] ?? false)->toBeTrue()
			->and($exportJson['data']['status'] ?? null)->toBe('completed');

		$verifyCmd = 'cd ' . escapeshellarg($root) . ' && php vendor/bin/wire profile:verify '
			. escapeshellarg($profileSlug) . ' --json';
		$verifyOut = shell_exec($verifyCmd);
		$verifyJson = json_decode((string) $verifyOut, true);
		expect($verifyJson)->toBeArray()
			->and($verifyJson['ok'] ?? false)->toBeTrue()
			->and($verifyJson['data']['verification']['status'] ?? null)->toBe('verified');
	} finally {
		$runtime->repository()->deleteProfile($profileSlug);
		$runtime->presetStore()->deletePreset($presetSlug);
		$runtime->invalidateAuditCache();
	}
});

test('ContributorCollector::collect resets programmatic contributors across repeated calls without duplicating finish steps', function (): void {
	$pw = \ProcessWire\ProcessWire::getCurrentInstance();
	$collector = new ContributorCollector();
	$pw->wire($collector);

	$invoker = static function (ContributorCollector $c): void {
		$c->add(new class implements ProfileContributorInterface {
			public function contribute(\ProcessWire\ProcessWire $wire): ContributorRuleSet
			{
				return new ContributorRuleSet(
					id: 'repeat-probe',
					moduleName: 'React',
					label: 'Repeat Probe',
					finishSteps: [
						[
							'id' => 'repeat-probe-step',
							'label' => 'Unique Repeat Probe Step',
							'module' => 'React',
							'method' => 'getModuleInfo',
							'defaultEnabled' => true,
						],
					],
				);
			}
		});
	};

	$first = $collector->collect($invoker);
	$second = $collector->collect($invoker);

	$repeatFirst = array_values(array_filter(
		$first->getFinishSteps(),
		static fn(array $s): bool => $s['id'] === 'repeat-probe-step',
	));
	$repeatSecond = array_values(array_filter(
		$second->getFinishSteps(),
		static fn(array $s): bool => $s['id'] === 'repeat-probe-step',
	));

	expect(count($repeatFirst))->toBe(1)
		->and(count($repeatSecond))->toBe(1);
});

test('PreflightAuditor::audit does not double-count site/modules skipped files or junkSavedBytes', function (): void {
	$pw = \ProcessWire\ProcessWire::getCurrentInstance();
	$mod = rpeTestModule();
	$report = $mod->runtime()->runAudit();

	$dirs = (array) ($report['siteDirectories'] ?? []);
	$modulesDirSummary = null;
	$sumDirSkippedBytes = 0;
	$sumDirSkippedFiles = 0;
	foreach ($dirs as $d) {
		if (is_array($d)) {
			$sumDirSkippedBytes += (int) ($d['skippedBytes'] ?? 0);
			$sumDirSkippedFiles += (int) ($d['skippedFiles'] ?? 0);
			if (($d['path'] ?? '') === 'modules') {
				$modulesDirSummary = $d;
			}
		}
	}

	$sumModsSkippedBytes = 0;
	$sumModsSkippedFiles = 0;
	$sumModsSlimBytes = 0;
	foreach ((array) ($report['modules'] ?? []) as $m) {
		if (is_array($m)) {
			$sumModsSkippedBytes += (int) ($m['skippedBytes'] ?? 0);
			$sumModsSkippedFiles += (int) ($m['skippedFiles'] ?? 0);
			$sumModsSlimBytes += (int) ($m['slimBytes'] ?? 0);
		}
	}

	expect($modulesDirSummary)->not->toBeNull()
		->and((int) $modulesDirSummary['skippedBytes'])->toBe($sumModsSkippedBytes)
		->and((int) $modulesDirSummary['skippedFiles'])->toBe($sumModsSkippedFiles)
		->and((int) $modulesDirSummary['includedBytes'])->toBe($sumModsSlimBytes)
		->and((int) $report['metrics']['junkSavedBytes'])->toBe($sumDirSkippedBytes)
		->and((int) $report['metrics']['junkSavedFiles'])->toBe($sumDirSkippedFiles);
});

test('ExportPlan::mergeWithDefaults preserves contributor finishTasks and populates empty defaults', function (): void {
	$defaults = new ExportPlan(
		name: 'default-slug',
		siteDirectories: ['templates' => true, 'assets' => true],
		statusFiles: ['init.php' => true],
		includedModules: ['React' => true],
		tablePolicies: ['pages' => 'data', 'caches' => 'schema_only'],
		configProperties: ['useFunctionsAPI'],
		finishTasks: ['clear_caches', 'refresh_modules', 'entries_reindex'],
	);

	$sparsePreset = new ExportPlan(
		name: 'agency-kit',
		title: 'Agency Kit',
		packagingMode: ExportPlan::MODE_FULL,
		finishTasks: [],
	);

	$merged = $sparsePreset->mergeWithDefaults($defaults);
	expect($merged->name)->toBe('agency-kit')
		->and($merged->packagingMode)->toBe(ExportPlan::MODE_FULL)
		->and($merged->siteDirectories)->toBe(['templates' => true, 'assets' => true])
		->and($merged->includedModules)->toBe(['React' => true])
		->and($merged->tablePolicies)->toBe(['pages' => 'data', 'caches' => 'schema_only'])
		->and($merged->configProperties)->toBe(['useFunctionsAPI'])
		->and($merged->finishTasks)->toBe(['clear_caches', 'refresh_modules', 'entries_reindex']);
});

test('PreflightAuditor::classifyTable matches DatabaseExporter and safely ignores empty rowFilter values', function (): void {
	$pw = \ProcessWire\ProcessWire::getCurrentInstance();
	$knownFields = ['field_title' => true];

	expect(PreflightAuditor::classifyTable('users', $knownFields)['category'])->toBe('legacy')
		->and(PreflightAuditor::classifyTable('pages', $knownFields))->toBe(['category' => 'core', 'defaultPolicy' => 'data'])
		->and(PreflightAuditor::classifyTable('caches', $knownFields))->toBe(['category' => 'operational', 'defaultPolicy' => 'schema_only'])
		->and(PreflightAuditor::classifyTable('field_title', $knownFields))->toBe(['category' => 'field', 'defaultPolicy' => 'data'])
		->and(PreflightAuditor::classifyTable('field_e2e_probe', $knownFields))->toBe(['category' => 'test_artifact', 'defaultPolicy' => 'exclude'])
		->and(PreflightAuditor::classifyTable('custom_items', $knownFields, ['custom_items' => 'schema_only']))->toBe(['category' => 'module', 'defaultPolicy' => 'schema_only']);

	$tmpDir = sys_get_temp_dir() . '/rpe-empty-filter-' . bin2hex(random_bytes(4));
	mkdir($tmpDir, 0755, true);
	try {
		$rules = new MergedContributorRules([
			new ContributorRuleSet(
				id: 'empty-filter',
				moduleName: 'React',
				label: 'Empty Filter Probe',
				rowFilters: [
					[
						'table' => 'modules',
						'column' => 'class',
						'operator' => 'equals',
						'values' => [],
						'onlyWhenExcludingUsers' => false,
						'reason' => 'Empty values must not break SQL',
					],
				],
			),
		]);

		$exporter = new DatabaseExporter(new SecretScanner());
		$pw->wire($exporter);
		$res = $exporter->export($tmpDir . '/', new ExportPlan(name: 'empty-filter-sql', tablePolicies: ['modules' => 'data']), $rules);
		expect($res['errors'])->toBe([])
			->and($res['file'])->not->toBe('')
			->and(is_file($res['file']))->toBeTrue();
	} finally {
		@unlink($tmpDir . '/install.sql');
		@rmdir($tmpDir);
	}
});

test('FileArchiver packages non-files contributor assetDirectories while honoring exclusions and compileComposerManifest scope', function (): void {
	$pw = \ProcessWire\ProcessWire::getCurrentInstance();
	$aiDir = rtrim((string) $pw->config->paths->assets, '/\\') . '/ai';
	$walFile = $aiDir . '/test-probe.sqlite-wal';
	$createdWal = false;

	if (is_dir($aiDir) && !is_file($walFile)) {
		file_put_contents($walFile, 'wal-temp');
		$createdWal = true;
	}

	try {
		$archiver = new FileArchiver();
		$pw->wire($archiver);

		$rules = new MergedContributorRules([
			new ContributorRuleSet(
				id: 'ai-probe',
				moduleName: 'Ai',
				label: 'AI Assets',
				assetDirectories: [
					['path' => 'ai', 'label' => 'Vector Store'],
				],
				excludePaths: ['assets/ai/*.sqlite-wal', 'assets/ai/*.sqlite-shm'],
			),
		]);

		$planAssetsOn = new ExportPlan(
			name: 'ai-asset-scope',
			siteDirectories: [
				'templates' => false,
				'classes' => false,
				'modules' => false,
				'assets' => true,
			],
		);
		$manifest = $archiver->buildManifest($planAssetsOn, $rules, 'ProcessReactExportProfile');
		$destRels = array_map(static fn(array $e): string => $e['destRel'], $manifest['entries']);

		if (is_file($aiDir . '/vectors.sqlite')) {
			expect($destRels)->toContain('assets/ai/vectors.sqlite');
		}
		expect($destRels)->not->toContain('assets/ai/test-probe.sqlite-wal');

		// compileComposerManifest respects siteDirectories['modules'] => false and excludes ProcessReactExportProfile by default
		$composerNoMods = json_decode($archiver->compileComposerManifest($planAssetsOn, 'ProcessReactExportProfile'), true);
		expect($composerNoMods['modulePackages'] ?? null)->toBe([]);

		$planModsDefault = new ExportPlan(
			name: 'mods-composer-scope',
			siteDirectories: ['modules' => true],
		);
		$composerWithMods = json_decode($archiver->compileComposerManifest($planModsDefault, 'ProcessReactExportProfile'), true);
		expect(array_key_exists('ProcessReactExportProfile', (array) ($composerWithMods['modulePackages'] ?? [])))->toBeFalse();
	} finally {
		if ($createdWal && is_file($walFile)) {
			unlink($walFile);
		}
	}
});

test('ExportProfileRuntime::verifyProfile persists metadata and ProfileVerifier flags root-level forbidden dirs inside ZIP archives', function (): void {
	$pw = \ProcessWire\ProcessWire::getCurrentInstance();
	$runtime = ExportProfileRuntime::make($pw);
	$slug = 'rpe-verify-seam-' . bin2hex(random_bytes(3));

	try {
		$plan = new ExportPlan(
			name: $slug,
			title: 'Verify Seam Test',
			target: ExportPlan::TARGET_BOTH,
			siteDirectories: [
				'templates' => true,
				'classes' => false,
				'modules' => false,
				'assets' => false,
			],
		);
		$rules = new MergedContributorRules();
		$res = $runtime->runner()->runAll($plan, $rules);
		expect($res['status'])->toBe('completed');

		$verified = $runtime->verifyProfile($slug, true, $rules);
		expect($verified)->not->toBeNull()
			->and($verified['verification']['ok'])->toBeTrue();

		$manifest = $runtime->repository()->readManifest($slug);
		expect($manifest['verification']['status'] ?? null)->toBe('verified');

		// Confirm ZIP-only check detects root-level node_modules/ and .turbo/
		$zipPath = sys_get_temp_dir() . '/rpe-zip-forbid-' . bin2hex(random_bytes(4)) . '.zip';
		$zip = new \ZipArchive();
		$zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
		$zip->addFromString('site-bad/config.php', "<?php\n");
		$zip->addFromString('site-bad/install/info.php', "<?php\nif(!defined('PROCESSWIRE_INSTALL')) die();\n\$info = ['title'=>'Bad'];");
		$zip->addFromString('site-bad/install/install.sql', str_repeat(' ', 300) . "\nCREATE TABLE `pages` (`id` INT);\nCREATE TABLE `modules` (`id` INT);\n# --- /WireDatabaseBackup");
		$zip->addFromString('site-bad/templates/home.php', "<?php\n");
		$zip->addFromString('site-bad/node_modules/pkg/index.js', "export {};");
		$zip->addFromString('site-bad/.turbo/turbo.log', "log");
		$zip->close();

		try {
			$verifier = new ProfileVerifier();
			$badVerify = $verifier->verify(sys_get_temp_dir() . '/missing-dir-' . bin2hex(random_bytes(3)), $zipPath);
			$byId = [];
			foreach ($badVerify['checks'] as $chk) {
				$byId[$chk['id']] = $chk;
			}
			expect($badVerify['ok'])->toBeFalse()
				->and($byId['forbidden_artifacts']['passed'])->toBeFalse()
				->and($byId['forbidden_artifacts']['detail'])->toContain('node_modules');
		} finally {
			if (is_file($zipPath)) {
				unlink($zipPath);
			}
		}
	} finally {
		$runtime->repository()->deleteProfile($slug);
		$runtime->invalidateAuditCache();
	}
});

test('PreflightAuditor, WireCache, and profile:audit mask sensitive configDiffs and omit raw statement/valueSource', function (): void {
	$pw = \ProcessWire\ProcessWire::getCurrentInstance();
	$runtime = ExportProfileRuntime::make($pw);
	$tmpDir = sys_get_temp_dir() . '/rpe-audit-mask-' . bin2hex(random_bytes(4));
	mkdir($tmpDir, 0755, true);

	try {
		$wireCfg = $tmpDir . '/wire-config.php';
		$siteCfg = $tmpDir . '/site-config.php';
		file_put_contents($wireCfg, "<?php namespace ProcessWire;\n\$config->defaultAdminTheme = 'AdminThemeDefault';\n");
		file_put_contents($siteCfg, <<<'PHP'
<?php
namespace ProcessWire;
$config->customApiSecret = 'sk_live_audit_leak_99887766';
$config->webhooks = ['signingSecret' => 'whsec_nested_audit_11223344'];
$config->brandLabel = 'Acme Public';
PHP);

		$testCompiler = new class($siteCfg, $wireCfg) extends ConfigCompiler {
			public function __construct(
				private readonly string $sitePath,
				private readonly string $wirePath,
			) {
				parent::__construct();
			}

			public function findConfigDifferences(array $extras = [], ?string $siteConfigPath = null, ?string $wireConfigPath = null): array
			{
				return parent::findConfigDifferences($extras, $this->sitePath, $this->wirePath);
			}
		};
		$pw->wire($testCompiler);

		$auditor = new PreflightAuditor($testCompiler, new SecretScanner());
		$pw->wire($auditor);
		$report = $auditor->audit(new MergedContributorRules());
		$byProp = [];
		foreach ((array) ($report['configDiffs'] ?? []) as $entry) {
			$byProp[$entry['property']] = $entry;
			expect(array_key_exists('statement', $entry))->toBeFalse()
				->and(array_key_exists('valueSource', $entry))->toBeFalse();
		}

		expect($byProp['customApiSecret']['sensitive'] ?? null)->toBeTrue()
			->and((string) ($byProp['customApiSecret']['preview'] ?? ''))->not->toContain('sk_live_audit_leak_99887766')
			->and($byProp['webhooks']['sensitive'] ?? null)->toBeTrue()
			->and((string) ($byProp['webhooks']['preview'] ?? ''))->not->toContain('whsec_nested_audit_11223344')
			->and($byProp['brandLabel']['sensitive'] ?? null)->toBeFalse()
			->and($byProp['brandLabel']['preview'] ?? null)->toBe("'Acme Public'");

		// Live cache + CLI profile:audit --json must never expose raw statement/valueSource
		$liveReport = $runtime->getCachedAudit(true);
		$cached = $pw->cache->get(ExportProfileRuntime::AUDIT_CACHE_KEY);
		expect($cached)->toBeArray();
		foreach ((array) ($cached['configDiffs'] ?? []) as $cachedEntry) {
			expect(array_key_exists('statement', $cachedEntry))->toBeFalse()
				->and(array_key_exists('valueSource', $cachedEntry))->toBeFalse()
				->and($cachedEntry)->toHaveKeys(['property', 'preview', 'isCustom', 'sensitive']);
		}

		$root = dirname(__DIR__, 5);
		$cliOut = shell_exec('cd ' . escapeshellarg($root) . ' && php vendor/bin/wire profile:audit --json');
		$cliJson = json_decode((string) $cliOut, true);
		expect($cliJson['ok'] ?? false)->toBeTrue();
		foreach ((array) ($cliJson['data']['configDiffs'] ?? []) as $cliEntry) {
			expect(array_key_exists('statement', $cliEntry))->toBeFalse()
				->and(array_key_exists('valueSource', $cliEntry))->toBeFalse();
		}
	} finally {
		$runtime->invalidateAuditCache();
		@unlink($tmpDir . '/wire-config.php');
		@unlink($tmpDir . '/site-config.php');
		@rmdir($tmpDir);
	}
});

test('DatabaseExporter preserves NULL rows, applies regex pages_id filters to scrubbed field_* tables, excludes custom userTemplateIDs, and filters pages_meta/pages_sortfields', function (): void {
	$pw = \ProcessWire\ProcessWire::getCurrentInstance();
	$database = $pw->database;
	$templates = $pw->templates;
	$fieldgroups = $pw->fieldgroups;
	$fields = $pw->fields;
	$users = $pw->users;
	$config = $pw->config;

	$suffix = bin2hex(random_bytes(3));
	$nullTable = 'rpe_null_filter_' . $suffix;
	$scrubFieldName = 'rpe_reg_' . $suffix;
	$scrubFieldTable = 'field_' . $scrubFieldName;
	$customTplName = 'rpe-custom-user-' . $suffix;
	$customUserName = 'rpe_custom_usr_' . $suffix;

	$origUserTplIds = $config->userTemplateIDs;
	$createdField = null;
	$createdTpl = null;
	$createdFg = null;
	$createdUser = null;
	$tmpDir = sys_get_temp_dir() . '/rpe-db-null-' . bin2hex(random_bytes(4));
	mkdir($tmpDir, 0755, true);

	try {
		$database->exec("CREATE TABLE `{$nullTable}` (`id` INT NOT NULL PRIMARY KEY, `type` VARCHAR(64) NULL, `label` VARCHAR(64) NOT NULL) ENGINE=InnoDB");
		$database->exec("INSERT INTO `{$nullTable}` (`id`, `type`, `label`) VALUES (1, NULL, 'null_row_preserved'), (2, 'keep_item', 'kept_row'), (3, 'drop_exact', 'dropped_exact_row'), (4, 'pref_drop_1', 'dropped_prefix_row')");

		$fg = new \ProcessWire\Fieldgroup();
		$fg->name = $customTplName;
		$fg->save();
		$createdFg = $fg;

		$tpl = new \ProcessWire\Template();
		$tpl->name = $customTplName;
		$tpl->fieldgroup = $fg;
		$tpl->save();
		$createdTpl = $tpl;

		$config->userTemplateIDs = array_values(array_unique(array_merge((array) $origUserTplIds, [(int) $tpl->id])));

		$usr = new \ProcessWire\Page();
		$usr->of(false);
		$usr->template = $tpl;
		$usr->parent = $pw->pages->get($config->usersPageID);
		$usr->name = $customUserName;
		$pw->pages->save($usr);
		$createdUser = $usr;
		$customUserId = (int) $usr->id;
		expect($customUserId)->toBeGreaterThan(0);

		// Add metadata and sortfields rows linked to the custom user page
		if ($database->tableExists('pages_meta')) {
			$metaStmt = $database->prepare("INSERT INTO `pages_meta` (`source_id`, `name`, `data`) VALUES (:sid, 'rpe_meta_key', 'rpe_excluded_user_meta')");
			$metaStmt->bindValue(':sid', $customUserId, \PDO::PARAM_INT);
			$database->execute($metaStmt);
		}
		if ($database->tableExists('pages_sortfields')) {
			$sortStmt = $database->prepare("INSERT INTO `pages_sortfields` (`pages_id`, `sortfield`) VALUES (:pid, 'title')");
			$sortStmt->bindValue(':pid', $customUserId, \PDO::PARAM_INT);
			$database->execute($sortStmt);
		}

		// Also create a scrubbed field_* table row belonging to the excluded custom user page vs kept page (1)
		$database->exec("CREATE TABLE `{$scrubFieldTable}` (`pages_id` INT NOT NULL PRIMARY KEY, `type` VARCHAR(32) NOT NULL, `data` TEXT NOT NULL) ENGINE=InnoDB");
		$insScrub = $database->prepare("INSERT INTO `{$scrubFieldTable}` (`pages_id`, `type`, `data`) VALUES (:pid, 'cfg', :data)");
		$insScrub->bindValue(':pid', $customUserId, \PDO::PARAM_INT);
		$insScrub->bindValue(':data', json_encode(['api_secret' => 'hidden_user_secret_xyz', 'marker' => 'user_field_leaked_' . $suffix], JSON_THROW_ON_ERROR));
		$database->execute($insScrub);
		$insScrub->bindValue(':pid', 1, \PDO::PARAM_INT);
		$insScrub->bindValue(':data', json_encode(['api_secret' => 'home_secret_12345678', 'marker' => 'home_field_kept_' . $suffix], JSON_THROW_ON_ERROR));
		$database->execute($insScrub);

		$rules = new MergedContributorRules([
			new ContributorRuleSet(
				id: 'db-test-mod',
				moduleName: 'DbTestMod',
				label: 'DB Test',
				tablePolicies: [
					$nullTable => 'data',
					$scrubFieldTable => 'data',
				],
				rowFilters: [
					[
						'table' => $nullTable,
						'column' => 'type',
						'operator' => 'equals',
						'values' => ['drop_exact'],
						'onlyWhenExcludingUsers' => false,
						'reason' => 'Equals NULL check',
					],
					[
						'table' => $nullTable,
						'column' => 'type',
						'operator' => 'prefix',
						'values' => ['pref_drop_'],
						'onlyWhenExcludingUsers' => false,
						'reason' => 'Prefix NULL check',
					],
				],
				tableJsonSecretFields: [
					[
						'table' => $scrubFieldTable,
						'jsonColumn' => 'data',
						'typeColumn' => 'type',
						'typeValue' => 'cfg',
						'fields' => ['api_secret'],
						'reason' => 'Scrub field table secret',
					],
				],
			),
		]);

		$exporter = new DatabaseExporter(new SecretScanner());
		$pw->wire($exporter);
		$plan = new ExportPlan(
			name: 'db-null-test',
			extras: [],
			scrubSecrets: true,
			applyContributorRowFilters: true,
			tablePolicies: [
				$nullTable => 'data',
				$scrubFieldTable => 'data',
			],
		);

		$result = $exporter->export($tmpDir, $plan, $rules, 'ProcessReactExportProfile');
		expect($result['errors'])->toBe([]);
		$sql = (string) file_get_contents($result['file']);

		// NULL row and valid row are preserved while exact & prefix filtered rows are omitted
		expect($sql)->toContain('null_row_preserved')
			->toContain('kept_row')
			->not->toContain('dropped_exact_row')
			->not->toContain('dropped_prefix_row');

		// Custom user template user + its pages_meta + its scrubbed field_* row must be excluded
		expect($sql)->not->toContain($customUserName)
			->not->toContain('rpe_excluded_user_meta')
			->not->toContain('user_field_leaked_' . $suffix)
			->toContain('home_field_kept_' . $suffix)
			->not->toContain('home_secret_12345678');

		expect($sql)->not->toContain("VALUES({$customUserId},");
	} finally {
		$config->userTemplateIDs = $origUserTplIds;
		if ($createdUser instanceof \ProcessWire\Page && $createdUser->id) {
			if ($database->tableExists('pages_meta')) {
				$delMeta = $database->prepare("DELETE FROM `pages_meta` WHERE `source_id` = :sid AND `name` = 'rpe_meta_key'");
				$delMeta->bindValue(':sid', (int) $createdUser->id, \PDO::PARAM_INT);
				$database->execute($delMeta);
			}
			$pw->pages->delete($createdUser, true);
		}
		if ($createdTpl instanceof \ProcessWire\Template && $createdTpl->id) {
			$templates->delete($createdTpl);
		}
		if ($createdFg instanceof \ProcessWire\Fieldgroup && $createdFg->id) {
			$fieldgroups->delete($createdFg);
		}
		$database->exec("DROP TABLE IF EXISTS `{$nullTable}`");
		$database->exec("DROP TABLE IF EXISTS `{$scrubFieldTable}`");
		foreach (scandir($tmpDir) ?: [] as $f) {
			if ($f !== '.' && $f !== '..') {
				@unlink($tmpDir . DIRECTORY_SEPARATOR . $f);
			}
		}
		@rmdir($tmpDir);
	}
});

test('ProfileVerifier streams ZIP checks, rejects ZIP bombs cleanly, detects SQL/JSON-escaped secrets, and validates install/finish.php syntax', function (): void {
	$verifier = new ProfileVerifier();
	$tmpZip = sys_get_temp_dir() . '/rpe-zip-stream-' . bin2hex(random_bytes(4)) . '.zip';
	$bombZip = sys_get_temp_dir() . '/rpe-zip-bomb-' . bin2hex(random_bytes(4)) . '.zip';

	try {
		// 1. Escaped JSON secret inside SQL + invalid finish.php syntax in ZIP mode
		$escapedSecret = 'sk_live_"quote"\\slash/secret99';
		$jsonInSql = addslashes((string) json_encode(['api_key' => $escapedSecret], JSON_UNESCAPED_UNICODE));
		$sql = str_repeat(' ', 300)
			. "\nCREATE TABLE `pages` (`id` INT);\nCREATE TABLE `modules` (`id` INT);\n"
			. "INSERT INTO `modules` VALUES(1, 'Mod', '{$jsonInSql}');\n# --- /WireDatabaseBackup\n";

		$zip = new \ZipArchive();
		$zip->open($tmpZip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
		$zip->addFromString('site-esc/config.php', "<?php\n");
		$zip->addFromString('site-esc/install/info.php', "<?php\nif(!defined('PROCESSWIRE_INSTALL')) die();\n\$info = ['title'=>'Escaped'];");
		$zip->addFromString('site-esc/install/finish.php', "<?php\nif (unclosed { \$broken = ;");
		$zip->addFromString('site-esc/install/install.sql', $sql);
		$zip->addFromString('site-esc/templates/home.php', "<?php\n");
		$zip->close();

		$res = $verifier->verify(sys_get_temp_dir() . '/absent-dir-' . bin2hex(random_bytes(3)), $tmpZip, [$escapedSecret]);
		$byId = [];
		foreach ($res['checks'] as $c) {
			$byId[$c['id']] = $c;
		}
		expect($res['ok'])->toBeFalse()
			->and($byId['secret_hygiene']['passed'] ?? true)->toBeFalse()
			->and($byId['finish_php_syntax']['passed'] ?? true)->toBeFalse();

		// 2. Highly compressible payload exceeding MAX_ZIP_EXPANSION_RATIO (3 MB zeros compresses to a few KB)
		$zeroPayload = str_repeat("\0", 3 * 1024 * 1024) . "\nCREATE TABLE `pages` (`id` INT);\nCREATE TABLE `modules` (`id` INT);\n# --- /WireDatabaseBackup\n";
		$bz = new \ZipArchive();
		$bz->open($bombZip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
		$bz->addFromString('site-bomb/config.php', "<?php\n");
		$bz->addFromString('site-bomb/install/info.php', "<?php\nif(!defined('PROCESSWIRE_INSTALL')) die();\n\$info = ['title'=>'Bomb'];");
		$bz->addFromString('site-bomb/install/install.sql', $zeroPayload);
		$bz->addFromString('site-bomb/templates/home.php', "<?php\n");
		$bz->close();

		$bombRes = $verifier->verify(sys_get_temp_dir() . '/absent-dir-' . bin2hex(random_bytes(3)), $bombZip);
		$bombById = [];
		foreach ($bombRes['checks'] as $c) {
			$bombById[$c['id']] = $c;
		}
		expect($bombRes['ok'])->toBeFalse()
			->and($bombById['sql_integrity']['passed'] ?? true)->toBeFalse()
			->and((string) ($bombById['sql_integrity']['detail'] ?? ''))->toContain('expansion ratio');
	} finally {
		@unlink($tmpZip);
		@unlink($bombZip);
	}
});

test('ChunkedExportRunner enforces stagingDir containment and fails loudly when maxSteps limit is reached', function (): void {
	$pw = \ProcessWire\ProcessWire::getCurrentInstance();
	$tmpBase = sys_get_temp_dir() . '/rpe-runner-lock-' . bin2hex(random_bytes(4));
	$outsideDir = sys_get_temp_dir() . '/rpe-outside-preserve-' . bin2hex(random_bytes(4));
	mkdir($outsideDir, 0755, true);
	file_put_contents($outsideDir . '/keep.txt', 'must-not-be-deleted');

	$repo = new ProfileRepository($tmpBase);
	$runner = new ChunkedExportRunner($repo);
	$pw->wire($repo);
	$pw->wire($runner);

	try {
		$plan = new ExportPlan(
			name: 'step-guard-check',
			siteDirectories: ['templates' => true, 'classes' => false, 'modules' => false, 'assets' => false],
		);
		$rules = new MergedContributorRules();

		// 1. Tampered stagingDir pointing outside .jobs/ must be rejected AND outsideDir must not be deleted
		$job = $runner->startJob($plan, $rules);
		$jobId = (string) $job['jobId'];
		$jobJsonPath = $repo->getJobsPath() . $jobId . '.json';
		$state = json_decode((string) file_get_contents($jobJsonPath), true);
		$origStaging = (string) ($state['stagingDir'] ?? '');
		$state['stagingDir'] = $outsideDir;
		file_put_contents($jobJsonPath, json_encode($state, JSON_THROW_ON_ERROR));

		$stepRes = $runner->runStep($jobId, $rules);
		expect($stepRes['status'])->toBe('failed')
			->and((string) ($stepRes['error'] ?? ''))->toContain('staging directory')
			->and(is_file($outsideDir . '/keep.txt'))->toBeTrue();
		$repo->recursiveRemoveDir($origStaging);

		// 2. Step-guard limit triggers explicit failure and cleans up staging dir
		$guardedRes = $runner->runAll($plan, $rules, false, 'ProcessReactExportProfile', 1);
		expect($guardedRes['status'])->toBe('failed')
			->and((string) ($guardedRes['error'] ?? ''))->toContain('maximum step limit');
	} finally {
		$repo->recursiveRemoveDir($tmpBase);
		@unlink($outsideDir . '/keep.txt');
		@rmdir($outsideDir);
	}
});

test('CLI profile:verify includes failed checks in JSON output and profile:export --dry-run writes zero files and requires --force on overwrite', function (): void {
	$pw = \ProcessWire\ProcessWire::getCurrentInstance();
	$runtime = ExportProfileRuntime::make($pw);
	$root = dirname(__DIR__, 5);
	$slug = 'rpe-cli-guard-' . bin2hex(random_bytes(3));

	try {
		// 1. --dry-run must NOT create any profile directory or ZIP
		$dryCmd = 'cd ' . escapeshellarg($root) . ' && php vendor/bin/wire profile:export '
			. escapeshellarg($slug) . ' --preset=public-starter --dry-run --json';
		$dryJson = json_decode((string) shell_exec($dryCmd), true);
		expect($dryJson['ok'] ?? false)->toBeTrue()
			->and($dryJson['data']['dryRun'] ?? false)->toBeTrue()
			->and($dryJson['data']['slug'] ?? null)->toBe($slug)
			->and($runtime->repository()->getProfileSummary($slug))->toBeNull();

		// 2. Real minimal export
		$presetSlug = 'rpe-fast-preset-' . bin2hex(random_bytes(3));
		$runtime->presetStore()->savePreset($presetSlug, 'Fast Test Preset', '', [
			'name' => $slug,
			'target' => ExportPlan::TARGET_ZIP,
			'siteDirectories' => ['templates' => true, 'classes' => false, 'modules' => false, 'assets' => false],
		]);

		$exportCmd = 'cd ' . escapeshellarg($root) . ' && php vendor/bin/wire profile:export '
			. escapeshellarg($slug) . ' --preset=' . escapeshellarg($presetSlug) . ' --json';
		$exportJson = json_decode((string) shell_exec($exportCmd), true);
		expect($exportJson['ok'] ?? false)->toBeTrue();

		// 3. Re-running without --force in --json mode must refuse overwrite
		$blockedJson = json_decode((string) shell_exec($exportCmd), true);
		expect($blockedJson['ok'] ?? true)->toBeFalse()
			->and($blockedJson['error']['code'] ?? null)->toBe('PROFILE_EXISTS');

		// 4. Passing --force succeeds
		$forcedJson = json_decode((string) shell_exec($exportCmd . ' --force'), true);
		expect($forcedJson['ok'] ?? false)->toBeTrue();

		// 5. Corrupt ZIP by creating an empty non-zip file to verify profile:verify --json returns structured checks on failure
		$zipPath = $runtime->repository()->resolveZipDownloadPath($slug);
		expect($zipPath)->not->toBeNull();
		file_put_contents((string) $zipPath, 'corrupt-zip-data');
		$verifyFailOut = shell_exec('cd ' . escapeshellarg($root) . ' && php vendor/bin/wire profile:verify ' . escapeshellarg($slug) . ' --json');
		$verifyFailJson = json_decode((string) $verifyFailOut, true);
		expect($verifyFailJson['ok'] ?? true)->toBeFalse()
			->and($verifyFailJson['error']['code'] ?? null)->toBe('VERIFICATION_FAILED')
			->and($verifyFailJson['data']['verification']['checks'] ?? null)->toBeArray()
			->and($verifyFailJson['details']['checks'] ?? null)->toBeArray();
	} finally {
		if (isset($presetSlug)) {
			$runtime->presetStore()->deletePreset($presetSlug);
		}
		$runtime->repository()->deleteProfile($slug);
		$runtime->invalidateAuditCache();
	}
});
