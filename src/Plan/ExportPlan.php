<?php

declare(strict_types=1);

namespace Totoglu\ProcessReactExportProfile\Plan;

/**
 * Immutable export configuration plan shared across the React Workbench, Presets, CLI, and Queue runner.
 *
 * @phpstan-type TablePolicy 'data'|'schema_only'|'exclude'
 */
final class ExportPlan
{
	public const string TARGET_DIRECTORY = 'directory';
	public const string TARGET_ZIP = 'zip';
	public const string TARGET_BOTH = 'both';

	public const string MODE_SLIM = 'slim';
	public const string MODE_FULL = 'full';

	public const int MAX_CUSTOM_EXCLUSIONS = 64;
	public const int MAX_EXCLUSION_PATTERN_LENGTH = 256;

	/**
	 * @param 'directory'|'zip'|'both' $target
	 * @param 'slim'|'full' $packagingMode
	 * @param array<string, bool> $siteDirectories
	 * @param array<string, bool> $statusFiles
	 * @param array<string, bool> $includedModules
	 * @param array<string, 'slim'|'full'> $moduleSourceOverrides
	 * @param list<string> $customExclusions
	 * @param array<string, TablePolicy> $tablePolicies
	 * @param list<'permissions'|'roles'|'users'> $extras
	 * @param list<string> $secretKeepAllowlist
	 * @param list<string> $configProperties
	 * @param list<string> $finishTasks
	 */
	public function __construct(
		public string $name = 'starter-profile',
		public string $title = 'Starter Profile',
		public string $summary = '',
		public string $version = '1.0.0',
		public string $screenshotPath = '',
		public bool $preserveExistingScreenshot = true,
		public string $target = self::TARGET_BOTH,
		public string $packagingMode = self::MODE_SLIM,
		public bool $includeConfigDevExample = true,
		public bool $includeComposerManifest = true,
		public array $siteDirectories = [],
		public array $statusFiles = [],
		public array $includedModules = [],
		public array $moduleSourceOverrides = [],
		public array $customExclusions = [],
		public bool $preserveModernEngine = true,
		public array $tablePolicies = [],
		public array $extras = [],
		public bool $scrubSecrets = true,
		public array $secretKeepAllowlist = [],
		public bool $applyContributorRowFilters = true,
		public bool $pruneOrphanAssets = true,
		public array $configProperties = [],
		public array $finishTasks = ['clear_caches', 'refresh_modules'],
		public string $customFinishPhp = '',
	) {
	}

	/**
	 * Directory name prefixed with `site-` required by ProcessWire installer.
	 */
	public function profileDirectoryName(): string
	{
		$slug = self::normalizeProfileSlug($this->name);

		return 'site-' . ($slug !== '' ? $slug : 'starter-profile');
	}

	/**
	 * Whether executing this plan requires Superuser privilege.
	 */
	public function requiresSuperuser(): bool
	{
		return in_array('users', $this->extras, true)
			|| !$this->scrubSecrets
			|| $this->secretKeepAllowlist !== []
			|| trim($this->customFinishPhp) !== '';
	}

	/**
	 * Merge discovered defaults for map/list selections left empty in a saved or preset plan.
	 */
	public function mergeWithDefaults(self $defaults): self
	{
		return new self(
			name: $this->name,
			title: $this->title,
			summary: $this->summary,
			version: $this->version,
			screenshotPath: $this->screenshotPath,
			preserveExistingScreenshot: $this->preserveExistingScreenshot,
			target: $this->target,
			packagingMode: $this->packagingMode,
			includeConfigDevExample: $this->includeConfigDevExample,
			includeComposerManifest: $this->includeComposerManifest,
			siteDirectories: $this->siteDirectories !== [] ? $this->siteDirectories : $defaults->siteDirectories,
			statusFiles: $this->statusFiles !== [] ? $this->statusFiles : $defaults->statusFiles,
			includedModules: $this->includedModules !== [] ? $this->includedModules : $defaults->includedModules,
			moduleSourceOverrides: $this->moduleSourceOverrides,
			customExclusions: $this->customExclusions,
			preserveModernEngine: $this->preserveModernEngine,
			tablePolicies: $this->tablePolicies !== [] ? $this->tablePolicies : $defaults->tablePolicies,
			extras: $this->extras,
			scrubSecrets: $this->scrubSecrets,
			secretKeepAllowlist: $this->secretKeepAllowlist,
			applyContributorRowFilters: $this->applyContributorRowFilters,
			pruneOrphanAssets: $this->pruneOrphanAssets,
			configProperties: $this->configProperties !== [] ? $this->configProperties : $defaults->configProperties,
			finishTasks: $this->finishTasks !== [] ? $this->finishTasks : $defaults->finishTasks,
			customFinishPhp: $this->customFinishPhp,
		);
	}

	/**
	 * Validate core invariants and return human-readable error strings.
	 *
	 * @return list<string>
	 */
	public function validate(): array
	{
		$errors = [];
		$slug = self::normalizeProfileSlug($this->name);
		if ($slug === '' || preg_match('/^[a-z0-9][a-z0-9-]{1,62}$/', $slug) !== 1) {
			$errors[] = 'Profile name must be 2–63 lowercase alphanumeric characters or hyphens.';
		}

		if (!in_array($this->target, [self::TARGET_DIRECTORY, self::TARGET_ZIP, self::TARGET_BOTH], true)) {
			$errors[] = 'Target must be directory, zip, or both.';
		}

		if (!in_array($this->packagingMode, [self::MODE_SLIM, self::MODE_FULL], true)) {
			$errors[] = 'Packaging mode must be slim or full.';
		}

		if (count($this->customExclusions) > self::MAX_CUSTOM_EXCLUSIONS) {
			$errors[] = sprintf('Too many custom exclusion patterns (maximum %d allowed).', self::MAX_CUSTOM_EXCLUSIONS);
		}

		foreach ($this->customExclusions as $pattern) {
			if (str_contains($pattern, "\0")) {
				$errors[] = 'Custom exclusion pattern contains invalid null byte.';
			}
			if (strlen($pattern) > self::MAX_EXCLUSION_PATTERN_LENGTH) {
				$errors[] = sprintf('Custom exclusion pattern exceeds %d-character limit.', self::MAX_EXCLUSION_PATTERN_LENGTH);
			}
		}

		return $errors;
	}

	public static function normalizeProfileSlug(string $raw): string
	{
		$clean = strtolower(trim($raw));
		if (str_starts_with($clean, 'site-')) {
			$clean = substr($clean, 5);
		}
		$clean = preg_replace('/[^a-z0-9-]+/', '-', $clean) ?? '';
		$clean = trim(preg_replace('/-+/', '-', $clean) ?? '', '-');

		return substr($clean, 0, 63);
	}

	/**
	 * Hydrate a strictly typed ExportPlan from raw array/JSON payload.
	 *
	 * @param array<string, mixed> $data
	 */
	public static function fromArray(array $data): self
	{
		$name = self::normalizeProfileSlug((string) ($data['name'] ?? 'starter-profile'));
		if ($name === '') {
			$name = 'starter-profile';
		}

		$title = trim((string) ($data['title'] ?? ''));
		if ($title === '') {
			$title = ucwords(str_replace('-', ' ', $name));
		}

		$summary = trim((string) ($data['summary'] ?? ''));
		$version = trim((string) ($data['version'] ?? '1.0.0'));
		if ($version === '' || preg_match('/^[0-9A-Za-z._-]{1,32}$/', $version) !== 1) {
			$version = '1.0.0';
		}

		$screenshotPath = trim((string) ($data['screenshotPath'] ?? ''));
		if (str_contains($screenshotPath, '..') || str_contains($screenshotPath, "\0")) {
			$screenshotPath = '';
		}

		$rawTarget = (string) ($data['target'] ?? self::TARGET_BOTH);
		$target = match ($rawTarget) {
			self::TARGET_DIRECTORY => self::TARGET_DIRECTORY,
			self::TARGET_ZIP => self::TARGET_ZIP,
			default => self::TARGET_BOTH,
		};

		$rawMode = (string) ($data['packagingMode'] ?? self::MODE_SLIM);
		$packagingMode = $rawMode === self::MODE_FULL ? self::MODE_FULL : self::MODE_SLIM;

		$siteDirectories = self::normalizeBoolMap($data['siteDirectories'] ?? []);
		$statusFiles = self::normalizeBoolMap($data['statusFiles'] ?? []);
		$includedModules = self::normalizeBoolMap($data['includedModules'] ?? []);

		$moduleSourceOverrides = [];
		if (is_array($data['moduleSourceOverrides'] ?? null)) {
			foreach ($data['moduleSourceOverrides'] as $mod => $mode) {
				if (is_string($mod) && preg_match('/^[A-Za-z0-9_-]+$/', $mod) === 1 && in_array($mode, [self::MODE_SLIM, self::MODE_FULL], true)) {
					$moduleSourceOverrides[$mod] = $mode;
				}
			}
		}

		$customExclusions = [];
		if (is_array($data['customExclusions'] ?? null)) {
			foreach ($data['customExclusions'] as $pattern) {
				if (!is_string($pattern)) {
					continue;
				}
				$normalized = trim(str_replace('\\', '/', $pattern));
				if ($normalized === '' || str_contains($normalized, "\0") || strlen($normalized) > self::MAX_EXCLUSION_PATTERN_LENGTH) {
					continue;
				}
				$customExclusions[] = $normalized;
				if (count($customExclusions) >= self::MAX_CUSTOM_EXCLUSIONS) {
					break;
				}
			}
		}

		$tablePolicies = [];
		if (is_array($data['tablePolicies'] ?? null)) {
			foreach ($data['tablePolicies'] as $table => $policy) {
				if (
					is_string($table)
					&& preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table) === 1
					&& in_array($policy, ['data', 'schema_only', 'exclude'], true)
				) {
					$tablePolicies[$table] = $policy;
				}
			}
		}

		$extras = [];
		if (is_array($data['extras'] ?? null)) {
			foreach ($data['extras'] as $extra) {
				if (in_array($extra, ['permissions', 'roles', 'users'], true)) {
					$extras[] = $extra;
				}
			}
		}
		if (in_array('users', $extras, true)) {
			$extras[] = 'roles';
			$extras[] = 'permissions';
		}
		$extras = array_values(array_unique($extras));

		$secretKeepAllowlist = [];
		if (is_array($data['secretKeepAllowlist'] ?? null)) {
			foreach ($data['secretKeepAllowlist'] as $id) {
				if (is_string($id) && trim($id) !== '') {
					$secretKeepAllowlist[] = trim($id);
				}
			}
		}

		$configProperties = [];
		if (is_array($data['configProperties'] ?? null)) {
			foreach ($data['configProperties'] as $prop) {
				if (is_string($prop) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $prop) === 1) {
					$configProperties[] = $prop;
				}
			}
		}

		$finishTasks = [];
		if (is_array($data['finishTasks'] ?? null)) {
			foreach ($data['finishTasks'] as $taskId) {
				if (is_string($taskId) && preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $taskId) === 1) {
					$finishTasks[] = $taskId;
				}
			}
		}

		$customFinishPhp = is_string($data['customFinishPhp'] ?? null)
			? (string) $data['customFinishPhp']
			: '';

		return new self(
			name: $name,
			title: $title,
			summary: $summary,
			version: $version,
			screenshotPath: $screenshotPath,
			preserveExistingScreenshot: (bool) ($data['preserveExistingScreenshot'] ?? true),
			target: $target,
			packagingMode: $packagingMode,
			includeConfigDevExample: (bool) ($data['includeConfigDevExample'] ?? true),
			includeComposerManifest: (bool) ($data['includeComposerManifest'] ?? true),
			siteDirectories: $siteDirectories,
			statusFiles: $statusFiles,
			includedModules: $includedModules,
			moduleSourceOverrides: $moduleSourceOverrides,
			customExclusions: array_values(array_unique($customExclusions)),
			preserveModernEngine: (bool) ($data['preserveModernEngine'] ?? true),
			tablePolicies: $tablePolicies,
			extras: $extras,
			scrubSecrets: (bool) ($data['scrubSecrets'] ?? true),
			secretKeepAllowlist: array_values(array_unique($secretKeepAllowlist)),
			applyContributorRowFilters: (bool) ($data['applyContributorRowFilters'] ?? true),
			pruneOrphanAssets: (bool) ($data['pruneOrphanAssets'] ?? true),
			configProperties: array_values(array_unique($configProperties)),
			finishTasks: array_values(array_unique($finishTasks)),
			customFinishPhp: $customFinishPhp,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'name' => self::normalizeProfileSlug($this->name),
			'title' => $this->title,
			'summary' => $this->summary,
			'version' => $this->version,
			'screenshotPath' => $this->screenshotPath,
			'preserveExistingScreenshot' => $this->preserveExistingScreenshot,
			'target' => $this->target,
			'packagingMode' => $this->packagingMode,
			'includeConfigDevExample' => $this->includeConfigDevExample,
			'includeComposerManifest' => $this->includeComposerManifest,
			'siteDirectories' => $this->siteDirectories,
			'statusFiles' => $this->statusFiles,
			'includedModules' => $this->includedModules,
			'moduleSourceOverrides' => $this->moduleSourceOverrides,
			'customExclusions' => $this->customExclusions,
			'preserveModernEngine' => $this->preserveModernEngine,
			'tablePolicies' => $this->tablePolicies,
			'extras' => $this->extras,
			'scrubSecrets' => $this->scrubSecrets,
			'secretKeepAllowlist' => $this->secretKeepAllowlist,
			'applyContributorRowFilters' => $this->applyContributorRowFilters,
			'pruneOrphanAssets' => $this->pruneOrphanAssets,
			'configProperties' => $this->configProperties,
			'finishTasks' => $this->finishTasks,
			'customFinishPhp' => $this->customFinishPhp,
		];
	}

	/**
	 * @param mixed $raw
	 * @return array<string, bool>
	 */
	private static function normalizeBoolMap(mixed $raw): array
	{
		if (!is_array($raw)) {
			return [];
		}
		$map = [];
		foreach ($raw as $key => $value) {
			if (!is_string($key) || trim($key) === '' || str_contains($key, '..') || str_contains($key, "\0")) {
				continue;
			}
			$map[trim($key)] = (bool) $value;
		}

		return $map;
	}
}
