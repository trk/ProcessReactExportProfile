<?php

declare(strict_types=1);

namespace Totoglu\ProcessReactExportProfile\Engine;

use ProcessWire\Wire;
use Totoglu\ProcessReactExportProfile\Contributor\MergedContributorRules;
use Totoglu\ProcessReactExportProfile\Plan\ExportPlan;

/**
 * Performs comprehensive pre-export discovery and risk analysis ("Export Doctor")
 * across `/site/*` directories, installed modules, database tables, orphan assets,
 * and sensitive secrets without mutating the live site.
 *
 * @phpstan-import-type SecretFinding from SecretScanner
 */
class PreflightAuditor extends Wire
{
	/**
	 * Operational tables that contain ephemeral runtime state and default to `schema_only`.
	 *
	 * @var list<string>
	 */
	public const array OPERATIONAL_TABLES = [
		'caches',
		'session_login_throttle',
		'page_path_history',
		'queue_jobs',
		'failed_jobs',
		'schema_log',
		'wire_migrations',
	];

	/**
	 * Legacy PW 2.x tables excluded from exports entirely.
	 *
	 * @var list<string>
	 */
	public const array LEGACY_EXCLUDED_TABLES = [
		'pages_drafts',
		'pages_roles',
		'permissions',
		'roles',
		'roles_permissions',
		'users',
		'users_roles',
		'user',
		'role',
		'permission',
	];

	/**
	 * Core ProcessWire tables.
	 *
	 * @var list<string>
	 */
	public const array CORE_TABLES = [
		'fieldgroups',
		'fieldgroups_fields',
		'fields',
		'fieldtype_options',
		'modules',
		'pages',
		'pages_access',
		'pages_meta',
		'pages_parents',
		'pages_sortfields',
		'templates',
	];

	public const string TEST_FIELD_TABLE_PATTERN = '/^field_(?:[a-z0-9_]+_)?(?:e2e|test|fixture|tmp|sec_sqli|ops_pkg|ref_mask)_/i';

	/**
	 * Site-level modules recommended for exclusion on public starter profiles.
	 *
	 * @var list<string>
	 */
	public const array DEV_RECOMMENDED_EXCLUDES = [
		'ProcessReactExportProfile',
		'ProcessExportProfile',
		'TracyDebugger',
	];

	public function __construct(
		private readonly ConfigCompiler $configCompiler = new ConfigCompiler(),
		private readonly SecretScanner $secretScanner = new SecretScanner(),
	) {
		parent::__construct();
	}

	/**
	 * Run full pre-flight audit of the current ProcessWire installation.
	 *
	 * @param list<string> $discoveryWarnings
	 * @return array<string, mixed>
	 */
	public function audit(MergedContributorRules $rules, ?ExportPlan $plan = null, array $discoveryWarnings = []): array
	{
		$wire = $this->wire();
		$config = $wire->config;
		$sitePath = rtrim((string) $config->paths->site, '/\\');
		$siteModulesPath = rtrim((string) $config->paths->siteModules, '/\\');
		$assetsPath = rtrim((string) $config->paths->assets, '/\\');
		$activePlan = $plan ?? new ExportPlan();

		if (!$this->configCompiler->wire()) {
			$wire->wire($this->configCompiler);
		}
		if (!$this->secretScanner->wire()) {
			$wire->wire($this->secretScanner);
		}

		$matcher = ExclusionMatcher::fromPlan($activePlan, $rules);

		$modules = $this->discoverModules($siteModulesPath, $matcher);
		$siteDirectories = $this->discoverSiteDirectories($sitePath, $rules, $matcher, $modules);
		$statusFiles = $this->discoverStatusFiles($sitePath);
		$tables = $this->discoverDatabaseTables($rules);
		$rawConfigDiffs = $this->configCompiler->findConfigDifferences($activePlan->extras);
		$secrets = $this->secretScanner->scan($rules, $rawConfigDiffs);
		$sanitizedConfigDiffs = [];
		foreach ($rawConfigDiffs as $diff) {
			$property = $diff['property'];
			$isSensitive = ConfigCompiler::containsSensitiveKey($property, $diff['valueSource']);
			$sanitizedConfigDiffs[] = [
				'property' => $property,
				'preview' => $isSensitive
					? SecretScanner::maskScalar($diff['valueSource'])
					: $diff['preview'],
				'isCustom' => $diff['isCustom'],
				'sensitive' => $isSensitive,
			];
		}
		$orphanAssets = $this->auditOrphanAssets($assetsPath, $rules);
		$warnings = $this->collectWarnings($sitePath, $tables, $orphanAssets, $secrets, $rules, $discoveryWarnings);

		$totalIncludedBytes = 0;
		$totalJunkSavedBytes = 0;
		$totalJunkSavedFiles = 0;
		foreach ($siteDirectories as $dir) {
			$totalIncludedBytes += (int) $dir['includedBytes'];
			$totalJunkSavedBytes += (int) $dir['skippedBytes'];
			$totalJunkSavedFiles += (int) $dir['skippedFiles'];
		}

		$exportDir = $assetsPath . '/backups/export-profile/';
		$exportDirWritable = is_dir($exportDir) ? is_writable($exportDir) : is_writable(dirname($exportDir));

		return [
			'environment' => [
				'phpVersion' => PHP_VERSION,
				'processwireVersion' => (string) $config->version,
				'dbEngine' => (string) ($config->dbEngine ?: 'InnoDB'),
				'dbCharset' => (string) ($config->dbCharset ?: 'utf8mb4'),
				'zipExtensionAvailable' => extension_loaded('zip'),
				'exportDirWritable' => $exportDirWritable,
				'downModeActive' => is_file($sitePath . '/down.json'),
			],
			'siteDirectories' => $siteDirectories,
			'statusFiles' => $statusFiles,
			'modules' => $modules,
			'tables' => $tables,
			'configDiffs' => $sanitizedConfigDiffs,
			'secrets' => $secrets,
			'orphanAssets' => $orphanAssets,
			'contributors' => $rules->getSummaries(),
			'warnings' => $warnings,
			'metrics' => [
				'estimatedPayloadBytes' => $totalIncludedBytes,
				'estimatedPayloadFormatted' => self::formatBytes($totalIncludedBytes),
				'junkSavedBytes' => $totalJunkSavedBytes,
				'junkSavedFormatted' => self::formatBytes($totalJunkSavedBytes),
				'junkSavedFiles' => $totalJunkSavedFiles,
				'tableCount' => count($tables),
				'secretCount' => count($secrets),
				'warningCount' => count($warnings),
			],
		];
	}

	/**
	 * @param list<array<string, mixed>> $discoveredModules
	 * @return list<array<string, mixed>>
	 */
	private function discoverSiteDirectories(
		string $sitePath,
		MergedContributorRules $rules,
		ExclusionMatcher $matcher,
		array $discoveredModules = [],
	): array {
		if ($sitePath === '' || !is_dir($sitePath)) {
			return [];
		}

		$contributorDirs = $rules->getSiteDirectories();
		$builtinMeta = [
			'templates' => ['label' => 'Templates & Frontend', 'description' => 'Template files, frontend views, and compiled frontend bundles.', 'defaultIncluded' => true],
			'classes' => ['label' => 'Custom Page Classes', 'description' => 'ProcessWire custom Page classes mapped to templates.', 'defaultIncluded' => true],
			'modules' => ['label' => 'Site Modules', 'description' => 'Third-party and custom site modules (selectable individually).', 'defaultIncluded' => true],
			'assets' => ['label' => 'Page Files & Uploads', 'description' => 'Uploaded page files and media assets (caches, logs, sessions, backups excluded).', 'defaultIncluded' => true],
			'inertia' => ['label' => 'Inertia Providers', 'description' => 'Custom Inertia data providers and adapters.', 'defaultIncluded' => true],
			'migrations' => ['label' => 'Database Migrations', 'description' => 'Schema migration files in site/migrations/.', 'defaultIncluded' => true],
			'seeders' => ['label' => 'Database Seeders', 'description' => 'Data seeders and seed fixtures in site/seeders/.', 'defaultIncluded' => false],
			'queue' => ['label' => 'Queue Handlers', 'description' => 'Background queue jobs in site/queue/.', 'defaultIncluded' => true],
			'schedule' => ['label' => 'Scheduled Tasks', 'description' => 'Recurring cron task definitions in site/schedule/.', 'defaultIncluded' => true],
			'profiles' => ['label' => 'Export Presets', 'description' => 'Reusable profile export presets in site/profiles/.', 'defaultIncluded' => false],
		];

		$entries = scandir($sitePath);
		if (!is_array($entries)) {
			return [];
		}
		sort($entries);

		$discovered = [];
		foreach ($entries as $entry) {
			if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
				continue;
			}
			$fullPath = $sitePath . DIRECTORY_SEPARATOR . $entry;
			if (!is_dir($fullPath) || is_link($fullPath)) {
				continue;
			}

			// Skip dev/test-only folders unless explicitly selected by user
			if (in_array($entry, ['tests', 'node_modules'], true)) {
				continue;
			}

			$meta = $contributorDirs[$entry] ?? $builtinMeta[$entry] ?? [
				'label' => ucfirst(str_replace(['-', '_'], ' ', $entry)),
				'description' => "Custom site directory (site/{$entry}/).",
				'defaultIncluded' => !in_array($entry, ['tests'], true),
			];

			if ($entry === 'modules' && $discoveredModules !== []) {
				$stats = [
					'includedFiles' => 0,
					'includedBytes' => 0,
					'skippedFiles' => 0,
					'skippedBytes' => 0,
				];
				foreach ($discoveredModules as $mod) {
					$stats['includedFiles'] += (int) ($mod['slimFiles'] ?? 0);
					$stats['includedBytes'] += (int) ($mod['slimBytes'] ?? 0);
					$stats['skippedFiles'] += (int) ($mod['skippedFiles'] ?? 0);
					$stats['skippedBytes'] += (int) ($mod['skippedBytes'] ?? 0);
				}
			} elseif ($entry === 'assets') {
				// Measure assets/files plus contributor non-files/ asset directories 1:1 with FileArchiver
				$stats = $this->measureDirectory($fullPath . DIRECTORY_SEPARATOR . 'files', 'assets/files', $matcher);
				foreach (SiteScopeHelper::resolveExtraAssetPaths($rules) as $cleanAssetPath) {
					$assetFullPath = $fullPath . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $cleanAssetPath);
					$extraStats = $this->measureDirectory($assetFullPath, 'assets/' . $cleanAssetPath, $matcher);
					$stats['includedFiles'] += $extraStats['includedFiles'];
					$stats['includedBytes'] += $extraStats['includedBytes'];
					$stats['skippedFiles'] += $extraStats['skippedFiles'];
					$stats['skippedBytes'] += $extraStats['skippedBytes'];
				}
			} else {
				$stats = $this->measureDirectory($fullPath, $entry, $matcher);
			}

			$discovered[] = [
				'path' => $entry,
				'label' => (string) $meta['label'],
				'description' => (string) $meta['description'],
				'defaultIncluded' => (bool) $meta['defaultIncluded'],
				'includedFiles' => $stats['includedFiles'],
				'includedBytes' => $stats['includedBytes'],
				'includedFormatted' => self::formatBytes($stats['includedBytes']),
				'skippedFiles' => $stats['skippedFiles'],
				'skippedBytes' => $stats['skippedBytes'],
				'skippedFormatted' => self::formatBytes($stats['skippedBytes']),
			];
		}

		return $discovered;
	}

	/**
	 * @return list<array{basename: string, exists: bool, sizeBytes: int, sizeFormatted: string, defaultIncluded: bool}>
	 */
	private function discoverStatusFiles(string $sitePath): array
	{
		$candidates = self::resolveStatusFileCandidates($this->wire()->config);

		$result = [];
		foreach ($candidates as $basename) {
			$full = $sitePath . DIRECTORY_SEPARATOR . $basename;
			if (!is_file($full) || is_link($full)) {
				continue;
			}
			$size = (int) (filesize($full) ?: 0);
			$result[] = [
				'basename' => $basename,
				'exists' => true,
				'sizeBytes' => $size,
				'sizeFormatted' => self::formatBytes($size),
				'defaultIncluded' => true,
			];
		}

		return $result;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function discoverModules(string $siteModulesPath, ExclusionMatcher $matcher): array
	{
		if ($siteModulesPath === '' || !is_dir($siteModulesPath)) {
			return [];
		}

		$entries = scandir($siteModulesPath);
		if (!is_array($entries)) {
			return [];
		}
		sort($entries);

		$modulesApi = $this->wire()->modules;
		$items = [];

		foreach ($entries as $dirName) {
			if ($dirName === '.' || $dirName === '..' || str_starts_with($dirName, '.')) {
				continue;
			}
			$fullDir = $siteModulesPath . DIRECTORY_SEPARATOR . $dirName;
			if (!is_dir($fullDir) || is_link($fullDir)) {
				continue;
			}

			$stats = $this->measureDirectory($fullDir, 'modules/' . $dirName, $matcher);
			$installed = $modulesApi->isInstalled($dirName) || $this->hasAnyInstalledSubmodule($fullDir, $modulesApi);
			$hasVendor = is_dir($fullDir . DIRECTORY_SEPARATOR . 'vendor');
			$hasDist = is_dir($fullDir . DIRECTORY_SEPARATOR . 'dist');
			$isDevRecommendExclude = in_array($dirName, self::DEV_RECOMMENDED_EXCLUDES, true);

			$items[] = [
				'dir' => $dirName,
				'installed' => $installed,
				'hasVendor' => $hasVendor,
				'hasDist' => $hasDist,
				'defaultIncluded' => !$isDevRecommendExclude && $installed,
				'excludeReason' => $isDevRecommendExclude
					? 'Exporter / developer utility module (recommended to omit from distributed profiles).'
					: (!$installed ? 'Currently uninstalled module directory.' : ''),
				'slimFiles' => $stats['includedFiles'],
				'slimBytes' => $stats['includedBytes'],
				'slimFormatted' => self::formatBytes($stats['includedBytes']),
				'skippedFiles' => $stats['skippedFiles'],
				'skippedBytes' => $stats['skippedBytes'],
				'skippedFormatted' => self::formatBytes($stats['skippedBytes']),
			];
		}

		return $items;
	}

	/**
	 * @return list<array{name: string, category: 'core'|'field'|'module'|'operational'|'test_artifact', rows: int, defaultPolicy: 'data'|'schema_only'|'exclude'}>
	 */
	private function discoverDatabaseTables(MergedContributorRules $rules): array
	{
		$wire = $this->wire();
		$database = $wire->database;
		$fieldsApi = $wire->fields;

		$knownFieldTables = [];
		foreach ($fieldsApi as $field) {
			$knownFieldTables[$field->getTable()] = true;
		}

		$contributorPolicies = $rules->getTablePolicies();
		$tables = $database->getTables();
		sort($tables);

		$result = [];
		foreach ($tables as $table) {
			$classified = self::classifyTable($table, $knownFieldTables, $contributorPolicies);
			if ($classified['category'] === 'legacy') {
				continue;
			}

			$rows = $this->countTableRows($database, $table);

			$result[] = [
				'name' => $table,
				'category' => $classified['category'],
				'rows' => $rows,
				'defaultPolicy' => $classified['defaultPolicy'],
			];
		}

		return $result;
	}

	/**
	 * Identify orphan file directories in `site/assets/files/{pageId}` and contributor asset dirs.
	 *
	 * @return array{orphanPageAssetDirs: list<string>, contributorOrphans: array<string, list<string>>, totalOrphanDirs: int}
	 */
	private function auditOrphanAssets(string $assetsPath, MergedContributorRules $rules): array
	{
		$database = $this->wire()->database;

		$filesDir = $assetsPath . '/files';
		$orphanPageDirs = [];
		if (is_dir($filesDir)) {
			$existingIds = SiteScopeHelper::loadValidPageIds($database);

			$entries = scandir($filesDir);
			if (is_array($entries)) {
				foreach ($entries as $entry) {
					if (ctype_digit($entry) && !isset($existingIds[$entry]) && is_dir($filesDir . '/' . $entry)) {
						$orphanPageDirs[] = $entry;
					}
				}
			}
			sort($orphanPageDirs);
		}

		$contributorOrphans = [];
		$totalOrphans = count($orphanPageDirs);
		$contributorValidIds = SiteScopeHelper::loadContributorValidAssetIds($database, $rules);

		foreach ($rules->getAssetDirectories() as $assetDirRule) {
			$cleanPath = trim($assetDirRule['path'], '/');
			if (!isset($contributorValidIds[$cleanPath])) {
				continue;
			}

			$targetDir = $assetsPath . '/' . $cleanPath;
			if (!is_dir($targetDir)) {
				continue;
			}

			$validIds = $contributorValidIds[$cleanPath];
			$orphans = [];
			$dirEntries = scandir($targetDir);
			if (is_array($dirEntries)) {
				foreach ($dirEntries as $entry) {
					if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
						continue;
					}
					if (!is_dir($targetDir . '/' . $entry)) {
						continue;
					}
					if (!isset($validIds[strtolower($entry)])) {
						$orphans[] = $entry;
					}
				}
			}
			sort($orphans);
			if ($orphans !== []) {
				$totalOrphans += count($orphans);
				$contributorOrphans[$assetDirRule['path']] = array_slice($orphans, 0, 50);
			}
		}

		return [
			'orphanPageAssetDirs' => array_slice($orphanPageDirs, 0, 50),
			'contributorOrphans' => $contributorOrphans,
			'totalOrphanDirs' => $totalOrphans,
		];
	}

	/**
	 * @param list<array{name: string, category: string, rows: int, defaultPolicy: string}> $tables
	 * @param array{orphanPageAssetDirs: list<string>, contributorOrphans: array<string, list<string>>, totalOrphanDirs: int} $orphanAssets
	 * @param list<SecretFinding> $secrets
	 * @param list<string> $discoveryWarnings
	 * @return list<array{severity: 'info'|'warning', code: string, message: string}>
	 */
	private function collectWarnings(
		string $sitePath,
		array $tables,
		array $orphanAssets,
		array $secrets,
		MergedContributorRules $rules,
		array $discoveryWarnings = [],
	): array {
		$warnings = [];
		$modulesApi = $this->wire()->modules;

		if (is_file($sitePath . '/down.json')) {
			$warnings[] = [
				'severity' => 'warning',
				'code' => 'DOWN_MODE_ACTIVE',
				'message' => 'Maintenance mode (site/down.json) is currently active and will be automatically excluded from exports.',
			];
		}

		foreach (['SessionHandlerDB', 'SystemNotifications'] as $modName) {
			if ($modulesApi->isInstalled($modName)) {
				$warnings[] = [
					'severity' => 'info',
					'code' => 'RUNTIME_MODULE_' . strtoupper($modName),
					'message' => sprintf('Module %s is installed; consider whether it belongs in a public starter profile.', $modName),
				];
			}
		}

		$testTables = array_values(array_filter(
			$tables,
			static fn(array $t): bool => $t['category'] === 'test_artifact',
		));
		if ($testTables !== []) {
			$warnings[] = [
				'severity' => 'warning',
				'code' => 'LEFTOVER_TEST_TABLES',
				'message' => sprintf('Detected %d orphaned or test artifact field table(s); excluded by default.', count($testTables)),
			];
		}

		if ($orphanAssets['totalOrphanDirs'] > 0) {
			$warnings[] = [
				'severity' => 'info',
				'code' => 'ORPHAN_ASSET_DIRS',
				'message' => sprintf('Detected %d orphan asset directory/directories that can be pruned automatically during export.', $orphanAssets['totalOrphanDirs']),
			];
		}

		if ($secrets !== []) {
			$warnings[] = [
				'severity' => 'warning',
				'code' => 'SECRETS_DETECTED',
				'message' => sprintf('Detected %d secret/credential value(s) across config/modules/records; automatic scrubbing is enabled.', count($secrets)),
			];
		}

		foreach ($rules->getWarnings() as $contributorWarning) {
			$warnings[] = [
				'severity' => $contributorWarning['severity'],
				'code' => 'CONTRIBUTOR_' . strtoupper($contributorWarning['module']),
				'message' => $contributorWarning['message'],
			];
		}

		foreach ($discoveryWarnings as $discoveryWarning) {
			$cleanMessage = trim($discoveryWarning);
			if ($cleanMessage === '') {
				continue;
			}
			$warnings[] = [
				'severity' => 'warning',
				'code' => 'CONTRIBUTOR_DISCOVERY_WARNING',
				'message' => $cleanMessage,
			];
		}

		return $warnings;
	}

	/**
	 * @return array{includedFiles: int, includedBytes: int, skippedFiles: int, skippedBytes: int}
	 */
	private function measureDirectory(string $rootPath, string $siteRelativePrefix, ExclusionMatcher $matcher): array
	{
		$includedFiles = 0;
		$includedBytes = 0;
		$skippedFiles = 0;
		$skippedBytes = 0;

		if (!is_dir($rootPath) || is_link($rootPath)) {
			return [
				'includedFiles' => 0,
				'includedBytes' => 0,
				'skippedFiles' => 0,
				'skippedBytes' => 0,
			];
		}

		$baseLen = strlen(rtrim($rootPath, '/\\')) + 1;

		$dirIterator = new \RecursiveDirectoryIterator($rootPath, \FilesystemIterator::SKIP_DOTS);
		$filterIterator = new \RecursiveCallbackFilterIterator(
			$dirIterator,
			static function (\SplFileInfo $current) use (&$skippedFiles): bool {
				if ($current->isLink()) {
					return false;
				}
				if ($current->isDir()) {
					$name = $current->getFilename();
					if (in_array($name, ExclusionMatcher::FAST_PRUNE_DIR_NAMES, true)) {
						// Estimate skipped dir lazily without crawling huge node_modules trees
						$skippedFiles += 1;

						return false;
					}
					if ($current->getPathname() !== '' && str_contains(str_replace('\\', '/', $current->getPathname()), '/assets/')) {
						$parent = basename(dirname($current->getPathname()));
						if ($parent === 'assets' && in_array($name, ['cache', 'logs', 'sessions', 'backups'], true)) {
							return false;
						}
					}
				}

				return true;
			}
		);

		$iterator = new \RecursiveIteratorIterator($filterIterator, \RecursiveIteratorIterator::LEAVES_ONLY);
		foreach ($iterator as $file) {
			/** @var \SplFileInfo $file */
			if (!$file->isFile() || $file->isLink()) {
				continue;
			}
			$subRel = str_replace('\\', '/', substr($file->getPathname(), $baseLen));
			$fullSiteRel = $siteRelativePrefix . '/' . $subRel;
			$size = max(0, (int) $file->getSize());

			if ($matcher->isExcluded($fullSiteRel, false)) {
				$skippedFiles++;
				$skippedBytes += $size;
			} else {
				$includedFiles++;
				$includedBytes += $size;
			}
		}

		return [
			'includedFiles' => $includedFiles,
			'includedBytes' => $includedBytes,
			'skippedFiles' => $skippedFiles,
			'skippedBytes' => $skippedBytes,
		];
	}

	private function hasAnyInstalledSubmodule(string $dirPath, \ProcessWire\Modules $modules): bool
	{
		foreach (self::discoverModuleClassesInDirectory($dirPath) as $name) {
			if ($modules->isInstalled($name)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Classify a database table and resolve its default export policy.
	 *
	 * @param array<string, bool> $knownFieldTables
	 * @param array<string, 'data'|'schema_only'|'exclude'> $contributorPolicies
	 * @return array{category: 'legacy'|'core'|'operational'|'field'|'test_artifact'|'module', defaultPolicy: 'data'|'schema_only'|'exclude'}
	 */
	public static function classifyTable(string $table, array $knownFieldTables, array $contributorPolicies = []): array
	{
		if (in_array($table, self::LEGACY_EXCLUDED_TABLES, true)) {
			return [
				'category' => 'legacy',
				'defaultPolicy' => 'exclude',
			];
		}

		if (in_array($table, self::CORE_TABLES, true)) {
			$category = 'core';
			$defaultPolicy = 'data';
		} elseif (in_array($table, self::OPERATIONAL_TABLES, true)) {
			$category = 'operational';
			$defaultPolicy = 'schema_only';
		} elseif (str_starts_with($table, 'field_')) {
			$isTestArtifact = preg_match(self::TEST_FIELD_TABLE_PATTERN, $table) === 1
				|| !isset($knownFieldTables[$table]);
			$category = $isTestArtifact ? 'test_artifact' : 'field';
			$defaultPolicy = $isTestArtifact ? 'exclude' : 'data';
		} else {
			$category = 'module';
			$defaultPolicy = 'data';
		}

		if (isset($contributorPolicies[$table])) {
			$defaultPolicy = $contributorPolicies[$table];
		}

		return [
			'category' => $category,
			'defaultPolicy' => $defaultPolicy,
		];
	}

	/**
	 * Extract module class names from `*.module.php` / `*.module` files inside a module directory.
	 *
	 * @return list<string>
	 */
	public static function discoverModuleClassesInDirectory(string $dirPath): array
	{
		if ($dirPath === '' || !is_dir($dirPath)) {
			return [];
		}

		$files = array_merge(
			glob($dirPath . DIRECTORY_SEPARATOR . '*.module.php') ?: [],
			glob($dirPath . DIRECTORY_SEPARATOR . '*.module') ?: [],
		);
		$classes = [];
		foreach ($files as $file) {
			$base = basename($file);
			$name = str_ends_with($base, '.module.php')
				? substr($base, 0, -strlen('.module.php'))
				: substr($base, 0, -strlen('.module'));
			if ($name !== '') {
				$classes[] = $name;
			}
		}

		$classes = array_values(array_unique($classes));
		sort($classes);

		return $classes;
	}

	/**
	 * Resolve deduplicated site-root status and bootstrap file basenames.
	 *
	 * @return list<string>
	 */
	public static function resolveStatusFileCandidates(\ProcessWire\Config $config): array
	{
		$candidates = ['init.php', 'ready.php', 'finished.php', 'README.md'];
		$statusFiles = $config->statusFiles;
		if (is_array($statusFiles)) {
			foreach ($statusFiles as $file) {
				if (is_string($file) && trim($file) !== '') {
					$candidates[] = basename(trim($file));
				}
			}
		}

		return array_values(array_unique($candidates));
	}

	private function countTableRows(\ProcessWire\WireDatabasePDO $database, string $table): int
	{
		try {
			$safeTable = $database->escapeTable($table);
			$stmt = $database->query("SELECT COUNT(*) FROM `{$safeTable}`");

			return $stmt !== false ? max(0, (int) $stmt->fetchColumn()) : 0;
		} catch (\Throwable) {
			return 0;
		}
	}

	public static function formatBytes(int $bytes): string
	{
		if ($bytes < 1024) {
			return $bytes . ' B';
		}
		if ($bytes < 1048576) {
			return round($bytes / 1024, 1) . ' KB';
		}
		if ($bytes < 1073741824) {
			return round($bytes / 1048576, 2) . ' MB';
		}

		return round($bytes / 1073741824, 2) . ' GB';
	}
}
