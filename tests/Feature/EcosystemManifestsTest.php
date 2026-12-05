<?php // __(file-not-translatable)

declare(strict_types=1);

use ProcessWire\ProcessWire;
use Totoglu\ProcessReactExportProfile\Contributor\ContributorCollector;
use Totoglu\ProcessReactExportProfile\Engine\DatabaseExporter;
use Totoglu\ProcessReactExportProfile\Engine\FileArchiver;
use Totoglu\ProcessReactExportProfile\Engine\FinishScriptGenerator;
use Totoglu\ProcessReactExportProfile\Engine\SecretScanner;
use Totoglu\ProcessReactExportProfile\Plan\ExportPlan;

require_once __DIR__ . '/../bootstrap.php';

test('ContributorCollector discovers all 18 ecosystem profile-export.json manifests and surfaces invalid rule warnings loudly', function (): void {
	$pw = ProcessWire::getCurrentInstance();
	expect($pw)->not->toBeNull();

	$collector = new ContributorCollector();
	$pw->wire($collector);
	$merged = $collector->collect();

	// Note: site/modules/Forms/profile-export.json currently declares unsupported rowFilter operator "in"
	// (canonical contract allows only "equals" | "prefix"), which must surface loudly as a discovery warning
	// while valid sibling rules from Forms remain active.
	$warnings = $collector->getDiscoveryWarnings();
	expect($warnings)->toHaveCount(1)
		->and($warnings[0])->toContain('Forms/profile-export.json')
		->and($warnings[0])->toContain('"in"');

	$moduleNames = array_map(
		static fn($set): string => $set->moduleName,
		$merged->all(),
	);

	foreach ([
		'Ai',
		'Account',
		'Blocks',
		'Charter',
		'Commerce',
		'Contacts',
		'Currency',
		'Entries',
		'Forms',
		'Headless',
		'Navigation',
		'Packages',
		'Payments',
		'PaymentsIyzico',
		'PaymentsPaddle',
		'PaymentsStripe',
		'Seo',
		'WireMailPHPMailer',
	] as $expectedModule) {
		expect($moduleNames)->toContain($expectedModule);
	}

	$policies = $merged->getTablePolicies();
	expect($policies['entries_items'] ?? null)->toBe('data')
		->and($policies['entries_index'] ?? null)->toBe('data')
		->and($policies['entries_history'] ?? null)->toBe('schema_only');

	$siteDirs = $merged->getSiteDirectories();
	expect($siteDirs)->toHaveKeys(['entries', 'ai', 'forms', 'blocks', 'navigation']);

	$finishIds = array_map(static fn(array $step): string => $step['id'], $merged->getFinishSteps());
	expect($finishIds)->toContain('entries_reindex')
		->toContain('navigation_clear_cache');

	$moduleSecrets = $merged->getModuleSecretKeys();
	expect($moduleSecrets['WireMailPHPMailer'] ?? [])->toContain('Password', 'dsn', 'OAuthClientSecret', 'OAuthRefreshToken', 'DKIM_private', 'DKIM_private_string', 'DKIM_passphrase');
});

test('FinishScriptGenerator emits valid method_exists guards for Entries and Navigation finish steps', function (): void {
	$pw = ProcessWire::getCurrentInstance();
	expect($pw)->not->toBeNull();

	$collector = new ContributorCollector();
	$pw->wire($collector);
	$merged = $collector->collect();

	$plan = new ExportPlan(
		name: 'eco-finish',
		finishTasks: ['refresh_modules', 'clear_caches', 'entries_reindex', 'navigation_clear_cache'],
	);

	$generator = new FinishScriptGenerator();
	$php = $generator->generate($plan, $merged, false);

	expect($php)->toContain("\$wire->modules->isInstalled('Entries')")
		->toContain("method_exists(\$modInstance, '___reindex')")
		->toContain("\$modInstance->___reindex();")
		->toContain("\$wire->modules->isInstalled('Navigation')")
		->toContain("method_exists(\$modInstance, '___clearCache')")
		->toContain("\$modInstance->___clearCache();");

	// Verify generated PHP tokens parse without syntax errors
	$tokens = token_get_all($php, TOKEN_PARSE);
	expect($tokens)->not->toBe([]);
});

test('Ecosystem manifests filter transient rows, scrub module JSON & PHPMailer secrets, and prune orphan Entries UUID asset directories', function (): void {
	$pw = ProcessWire::getCurrentInstance();
	expect($pw)->not->toBeNull();

	$database = $pw->database;
	$collector = new ContributorCollector();
	$pw->wire($collector);
	$merged = $collector->collect();

	// 1. Test SecretScanner directly on WireMailPHPMailer module config JSON
	$scanner = new SecretScanner();
	$pw->wire($scanner);
	$phpmailerJson = json_encode([
		'Mailer' => 'smtp',
		'Host' => 'smtp.example.org',
		'Password' => 'smtp-pass-99999',
		'dsn' => 'smtps://user:dsnpass@smtp.example.org:465',
		'OAuthClientSecret' => 'oauth-secret-xyz',
		'OAuthRefreshToken' => 'oauth-refresh-xyz',
		'DKIM_private' => '/etc/ssl/dkim.key',
		'DKIM_private_string' => '-----BEGIN PRIVATE KEY-----abc',
		'DKIM_passphrase' => 'dkim-pass-123',
	], JSON_THROW_ON_ERROR);
	$scrubbedPhpMailer = $scanner->scrubModuleDataJson('WireMailPHPMailer', $phpmailerJson, $merged, true, []);
	$decodedPhpMailer = json_decode($scrubbedPhpMailer, true, 16, JSON_THROW_ON_ERROR);

	expect($decodedPhpMailer['Host'])->toBe('smtp.example.org')
		->and($decodedPhpMailer['Password'])->toBe('')
		->and($decodedPhpMailer['dsn'])->toBe('')
		->and($decodedPhpMailer['OAuthClientSecret'])->toBe('')
		->and($decodedPhpMailer['OAuthRefreshToken'])->toBe('')
		->and($decodedPhpMailer['DKIM_private'])->toBe('')
		->and($decodedPhpMailer['DKIM_private_string'])->toBe('')
		->and($decodedPhpMailer['DKIM_passphrase'])->toBe('');

	// 2. Insert temporary entries_items records across Ai/Account/Forms/Seo/Headless + test valid vs orphan UUID dir
	$validEntryUuid = 'ec000001-0000-4000-8000-000000000001';
	$orphanEntryUuid = 'ec000002-0000-4000-8000-000000000002';
	$tempUuids = [
		$validEntryUuid,
		'ec000001-0000-4000-8000-000000000002',
		'ec000001-0000-4000-8000-000000000003',
		'ec000001-0000-4000-8000-000000000004',
		'ec000001-0000-4000-8000-000000000005',
		'ec000001-0000-4000-8000-000000000006',
		'ec000001-0000-4000-8000-000000000007',
		'ec000001-0000-4000-8000-000000000008',
		'ec000001-0000-4000-8000-000000000009',
		'ec000001-0000-4000-8000-000000000010',
		'ec000001-0000-4000-8000-000000000011',
	];

	$rows = [
		[$validEntryUuid, 'ai-connections', 'eco-ai-conn', json_encode(['label' => 'Primary AI', 'keys_json' => '[{"label":"prod","key":"sk-live-secret-value-123456"}]'], JSON_THROW_ON_ERROR)],
		['ec000001-0000-4000-8000-000000000002', 'ai-settings', 'eco-ai-settings', json_encode(['qdrant_api_key' => 'qd-secret-token-987654'], JSON_THROW_ON_ERROR)],
		['ec000001-0000-4000-8000-000000000003', 'ai-usage-logs', 'eco-ai-log', json_encode(['tokens' => 42], JSON_THROW_ON_ERROR)],
		['ec000001-0000-4000-8000-000000000004', 'account', 'eco-account-cfg', json_encode(['secret_key' => 'account-hmac-secret-999999', 'oauth_providers_kv' => ['google' => '{"clientSecret":"goog-secret-88888"}']], JSON_THROW_ON_ERROR)],
		['ec000001-0000-4000-8000-000000000005', 'account-sessions', 'eco-account-sess', json_encode(['ip' => '127.0.0.1'], JSON_THROW_ON_ERROR)],
		['ec000001-0000-4000-8000-000000000011', 'account-profiles', 'eco-account-prof', json_encode(['display_name' => 'Eco Member'], JSON_THROW_ON_ERROR)],
		['ec000001-0000-4000-8000-000000000006', 'forms', 'eco-forms-cfg', json_encode(['captcha_secret_key' => 'turnstile-secret-777777'], JSON_THROW_ON_ERROR)],
		['ec000001-0000-4000-8000-000000000007', 'forms-sub-contact', 'eco-forms-sub', json_encode(['email' => 'pii-submitter@example.test'], JSON_THROW_ON_ERROR)],
		['ec000001-0000-4000-8000-000000000008', 'seo-404s', 'eco-seo-404', json_encode(['path' => '/missing-page-eco-test'], JSON_THROW_ON_ERROR)],
		['ec000001-0000-4000-8000-000000000009', 'headless', 'eco-hl-cfg', json_encode(['secret_key' => 'headless-jwt-secret-666666'], JSON_THROW_ON_ERROR)],
		['ec000001-0000-4000-8000-000000000010', 'headless-keys', 'eco-hl-key', json_encode(['prefix' => 'whk_test'], JSON_THROW_ON_ERROR)],
	];

	$tmpInstallDir = sys_get_temp_dir() . '/rpe-eco-' . bin2hex(random_bytes(4));
	mkdir($tmpInstallDir, 0755, true);

	$entriesFilesBase = rtrim((string) $pw->config->paths->files, '/\\') . DIRECTORY_SEPARATOR . 'entries';
	$validEntryAssetDir = $entriesFilesBase . DIRECTORY_SEPARATOR . $validEntryUuid;
	$orphanEntryAssetDir = $entriesFilesBase . DIRECTORY_SEPARATOR . $orphanEntryUuid;
	$createdEntriesBase = !is_dir($entriesFilesBase);
	$cleanupTempUuids = static function () use ($database, $tempUuids): void {
		$placeholders = implode(',', array_fill(0, count($tempUuids), '?'));
		$delStmt = $database->prepare("DELETE FROM `entries_items` WHERE `id` IN ({$placeholders})");
		foreach ($tempUuids as $idx => $uuid) {
			$delStmt->bindValue($idx + 1, $uuid, \PDO::PARAM_STR);
		}
		$database->execute($delStmt);
	};

	try {
		$cleanupTempUuids();
		$insertStmt = $database->prepare(
			"INSERT INTO `entries_items` (`id`, `root_id`, `parent_id`, `type`, `kind`, `field_name`, `page_id`, `name`, `status`, `depth`, `sort`, `data`, `created`, `modified`, `created_users_id`, `modified_users_id`)
			VALUES (:id, :root_id, '', :type, 'entry', '', 0, :name, 1, 0, 0, :data, NOW(), NOW(), 41, 41)"
		);
		foreach ($rows as [$id, $type, $name, $jsonData]) {
			$insertStmt->bindValue(':id', $id, \PDO::PARAM_STR);
			$insertStmt->bindValue(':root_id', $id, \PDO::PARAM_STR);
			$insertStmt->bindValue(':type', $type, \PDO::PARAM_STR);
			$insertStmt->bindValue(':name', $name, \PDO::PARAM_STR);
			$insertStmt->bindValue(':data', $jsonData, \PDO::PARAM_STR);
			$database->execute($insertStmt);
		}

		// Export excluding users (default safe policy)
		$dbExporter = new DatabaseExporter($scanner);
		$pw->wire($dbExporter);
		$planNoUsers = new ExportPlan(
			name: 'eco-test-nousers',
			extras: [],
			scrubSecrets: true,
			applyContributorRowFilters: true,
		);
		$exportResult = $dbExporter->export($tmpInstallDir, $planNoUsers, $merged, 'ProcessReactExportProfile');
		expect($exportResult['errors'])->toBe([]);

		$sql = file_get_contents($exportResult['file']);
		expect(is_string($sql))->toBeTrue();
		$sqlStr = (string) $sql;

		// Secret values must be scrubbed
		expect($sqlStr)->not->toContain('sk-live-secret-value-123456')
			->not->toContain('qd-secret-token-987654')
			->not->toContain('account-hmac-secret-999999')
			->not->toContain('goog-secret-88888')
			->not->toContain('turnstile-secret-777777')
			->not->toContain('headless-jwt-secret-666666')
			// Transient rows & user-scoped rows must be filtered out when excluding users
			->not->toContain('eco-ai-log')
			->not->toContain('eco-account-sess')
			->not->toContain('eco-account-prof')
			->not->toContain('eco-forms-sub')
			->not->toContain('eco-seo-404')
			->not->toContain('eco-hl-key')
			// Permanent structural records stay present
			->toContain('eco-ai-conn')
			->toContain('eco-account-cfg')
			->toContain('eco-forms-cfg')
			->toContain('eco-hl-cfg');

		// Confirm entries_history schema_only (no INSERT rows in entries_history)
		expect($sqlStr)->toContain('CREATE TABLE `entries_history`')
			->not->toContain('INSERT INTO `entries_history`');

		// 3. Export including users must retain onlyWhenExcludingUsers=true rows (account-profiles, headless-keys)
		$planWithUsers = new ExportPlan(
			name: 'eco-test-users',
			extras: ['users', 'roles', 'permissions'],
			scrubSecrets: true,
			applyContributorRowFilters: true,
		);
		$exportWithUsers = $dbExporter->export($tmpInstallDir, $planWithUsers, $merged, 'ProcessReactExportProfile');
		$sqlWithUsers = (string) file_get_contents($exportWithUsers['file']);
		expect($sqlWithUsers)->toContain('eco-account-prof')
			->toContain('eco-hl-key')
			// Still excludes always-filtered rows
			->not->toContain('eco-ai-log')
			->not->toContain('eco-account-sess')
			->not->toContain('eco-forms-sub')
			->not->toContain('eco-seo-404');

		// 4. Test FileArchiver orphan UUID pruning under site/assets/files/entries/
		if (!is_dir($validEntryAssetDir)) {
			mkdir($validEntryAssetDir, 0755, true);
		}
		if (!is_dir($orphanEntryAssetDir)) {
			mkdir($orphanEntryAssetDir, 0755, true);
		}
		file_put_contents($validEntryAssetDir . '/keep.txt', 'keep');
		file_put_contents($orphanEntryAssetDir . '/orphan.txt', 'drop');

		$archiver = new FileArchiver();
		$pw->wire($archiver);
		$manifestPlan = new ExportPlan(
			name: 'eco-assets',
			pruneOrphanAssets: true,
			siteDirectories: [
				'templates' => false,
				'classes' => false,
				'modules' => false,
				'assets' => true,
				'entries' => false,
				'ai' => false,
				'forms' => false,
				'blocks' => false,
				'navigation' => false,
			],
		);
		$manifest = $archiver->buildManifest($manifestPlan, $merged, 'ProcessReactExportProfile');
		$destRels = array_map(static fn(array $e): string => $e['destRel'], $manifest['entries']);

		expect($destRels)->toContain("install/files/entries/{$validEntryUuid}/keep.txt")
			->not->toContain("install/files/entries/{$orphanEntryUuid}/orphan.txt");
	} finally {
		$cleanupTempUuids();

		foreach ([$validEntryAssetDir, $orphanEntryAssetDir] as $dir) {
			if (is_dir($dir)) {
				$files = scandir($dir) ?: [];
				foreach ($files as $f) {
					if ($f !== '.' && $f !== '..') {
						@unlink($dir . DIRECTORY_SEPARATOR . $f);
					}
				}
				@rmdir($dir);
			}
		}
		if ($createdEntriesBase && is_dir($entriesFilesBase)) {
			@rmdir($entriesFilesBase);
		}
		if (is_dir($tmpInstallDir)) {
			$tmpFiles = scandir($tmpInstallDir) ?: [];
			foreach ($tmpFiles as $f) {
				if ($f !== '.' && $f !== '..') {
					@unlink($tmpInstallDir . DIRECTORY_SEPARATOR . $f);
				}
			}
			@rmdir($tmpInstallDir);
		}
	}
});
