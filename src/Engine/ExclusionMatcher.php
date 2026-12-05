<?php

declare(strict_types=1);

namespace Totoglu\ProcessReactExportProfile\Engine;

use Totoglu\ProcessReactExportProfile\Contributor\MergedContributorRules;
use Totoglu\ProcessReactExportProfile\Plan\ExportPlan;

/**
 * Deterministic path and glob exclusion engine shared identically by
 * pre-flight size estimation, directory copying, ZIP packaging, and profile verification.
 */
final class ExclusionMatcher
{
	/**
	 * Always-excluded safety patterns relative to `/site/`.
	 *
	 * @var list<string>
	 */
	public const array BASE_EXCLUSIONS = [
		'down.json',
		'config-dev.php',
		'assets/active.php',
		'assets/installed.php',
		'assets/sessions/**',
		'assets/cache/**',
		'assets/logs/**',
		'assets/backups/**',
		'**/.DS_Store',
		'**/Thumbs.db',
		'**/.git',
		'**/.git/**',
		'**/node_modules',
		'**/node_modules/**',
		'**/.turbo',
		'**/.turbo/**',
		'**/.phpstan.cache',
		'**/.phpstan.cache/**',
		'**/.phpunit.cache',
		'**/.phpunit.cache/**',
		'**/playwright-report',
		'**/playwright-report/**',
		'**/test-results',
		'**/test-results/**',
	];

	/**
	 * Development-only files excluded inside each module when packaged in `slim` mode.
	 * Note: `vendor/**` and `dist/**` are strictly preserved for runtime compatibility.
	 *
	 * @var list<string>
	 */
	public const array SLIM_MODULE_EXCLUSIONS = [
		'tests',
		'tests/**',
		'resources/ts',
		'resources/ts/**',
		'resources/css',
		'resources/css/**',
		'phpstan.neon',
		'phpstan.neon.dist',
		'phpunit.xml',
		'phpunit.xml.dist',
		'tsconfig.json',
		'vite.config.ts',
		'vite.config.js',
		'vite.config.mjs',
		'package.json',
		'package-lock.json',
		'.github',
		'.github/**',
		'.gitignore',
		'.gitattributes',
		'.phpstan.cache',
		'.phpstan.cache/**',
		'.phpunit.cache',
		'.phpunit.cache/**',
	];

	/**
	 * Directory basenames that can be short-circuited immediately during recursive traversal.
	 *
	 * @var list<string>
	 */
	public const array FAST_PRUNE_DIR_NAMES = [
		'.git',
		'node_modules',
		'.turbo',
		'.phpstan.cache',
		'.phpunit.cache',
		'playwright-report',
		'test-results',
	];

	/** @var int */
	public const int MAX_GLOB_WILDCARDS = 8;

	/** @var list<string> */
	private array $exactPaths = [];

	/** @var list<string> */
	private array $prefixPaths = [];

	/** @var list<list<string>> */
	private array $globSegmentPatterns = [];

	/** @var list<string> */
	private array $regexPatterns = [];

	/** @var array<string, 'slim'|'full'> */
	private array $moduleModes = [];

	private string $defaultPackagingMode;

	/**
	 * @param list<string> $patterns Relative to `/site/` (e.g. `assets/ai/vectors.sqlite`, `templates/*.map`)
	 * @param array<string, 'slim'|'full'> $moduleModes Keyed by module directory name under `modules/`
	 */
	public function __construct(
		array $patterns = [],
		string $defaultPackagingMode = ExportPlan::MODE_SLIM,
		array $moduleModes = [],
	) {
		$this->defaultPackagingMode = $defaultPackagingMode === ExportPlan::MODE_FULL
			? ExportPlan::MODE_FULL
			: ExportPlan::MODE_SLIM;
		$this->moduleModes = $moduleModes;

		$allPatterns = array_merge(self::BASE_EXCLUSIONS, $patterns);
		foreach ($allPatterns as $raw) {
			$normalized = self::normalizeSiteRelative($raw);
			if ($normalized === '') {
				continue;
			}
			$this->registerPattern($normalized);
		}
	}

	/**
	 * Construct a matcher bound to an ExportPlan and merged contributor exclusion rules.
	 */
	public static function fromPlan(ExportPlan $plan, MergedContributorRules $rules, string $ownModuleDir = 'ProcessReactExportProfile'): self
	{
		$patterns = [];
		foreach ($rules->getExcludePaths() as $rulePath) {
			$patterns[] = $rulePath;
		}
		foreach ($plan->customExclusions as $custom) {
			$patterns[] = $custom;
		}

		// Never export the profile exporter modules themselves unless explicitly forced
		if (!($plan->includedModules[$ownModuleDir] ?? false)) {
			$patterns[] = "modules/{$ownModuleDir}";
			$patterns[] = "modules/{$ownModuleDir}/**";
		}

		$moduleModes = [];
		foreach ($plan->moduleSourceOverrides as $modDir => $mode) {
			$moduleModes[$modDir] = $mode;
		}

		return new self($patterns, $plan->packagingMode, $moduleModes);
	}

	/**
	 * Normalize a path relative to `/site/` (stripping optional leading `site/`).
	 */
	public static function normalizeSiteRelative(string $path): string
	{
		$clean = str_replace('\\', '/', trim($path));
		$clean = ltrim($clean, '/');
		if (str_starts_with($clean, 'site/')) {
			$clean = substr($clean, 5);
		}

		return trim($clean, '/');
	}

	/**
	 * Determine whether a site-relative path is excluded.
	 */
	public function isExcluded(string $siteRelativePath, bool $isDir = false): bool
	{
		$rel = self::normalizeSiteRelative($siteRelativePath);
		if ($rel === '') {
			return false;
		}

		$basename = basename($rel);
		if ($isDir && in_array($basename, self::FAST_PRUNE_DIR_NAMES, true)) {
			return true;
		}
		if (!$isDir && ($basename === '.DS_Store' || $basename === 'Thumbs.db')) {
			return true;
		}

		foreach ($this->exactPaths as $exact) {
			if ($rel === $exact) {
				return true;
			}
		}

		foreach ($this->prefixPaths as $prefix) {
			if (str_starts_with($rel, $prefix)) {
				return true;
			}
		}

		if ($this->globSegmentPatterns !== []) {
			$pathSegments = explode('/', $rel);
			foreach ($this->globSegmentPatterns as $patternSegments) {
				if (self::matchGlobSegments($patternSegments, $pathSegments)) {
					return true;
				}
			}
		}

		foreach ($this->regexPatterns as $regex) {
			if (@preg_match($regex, $rel) === 1) {
				return true;
			}
		}

		// Slim packaging mode rules scoped inside `modules/<DirName>/...`
		if (str_starts_with($rel, 'modules/')) {
			$rest = substr($rel, 8);
			$slashPos = strpos($rest, '/');
			if ($slashPos !== false) {
				$modDir = substr($rest, 0, $slashPos);
				$inner = substr($rest, $slashPos + 1);
				$mode = $this->moduleModes[$modDir] ?? $this->defaultPackagingMode;
				if ($mode === ExportPlan::MODE_SLIM && $this->matchesSlimModuleInnerPath($inner)) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Determine whether a path inside `site/modules/<Module>/` is dev-only in `slim` mode.
	 * Preserves `vendor/**` and `dist/**` strictly.
	 */
	public function matchesSlimModuleInnerPath(string $innerPath): bool
	{
		$clean = trim(str_replace('\\', '/', $innerPath), '/');
		if ($clean === '') {
			return false;
		}

		// Preserve runtime composer vendor dependencies and compiled dist bundles
		if (
			$clean === 'vendor'
			|| str_starts_with($clean, 'vendor/')
			|| $clean === 'dist'
			|| str_starts_with($clean, 'dist/')
		) {
			return false;
		}

		foreach (self::SLIM_MODULE_EXCLUSIONS as $pattern) {
			if (str_ends_with($pattern, '/**')) {
				$dirPrefix = substr($pattern, 0, -3);
				if ($clean === $dirPrefix || str_starts_with($clean, $dirPrefix . '/')) {
					return true;
				}
				continue;
			}
			if ($clean === $pattern) {
				return true;
			}
		}

		return false;
	}

	private function registerPattern(string $pattern): void
	{
		if (strlen($pattern) > ExportPlan::MAX_EXCLUSION_PATTERN_LENGTH || str_contains($pattern, "\0")) {
			return;
		}

		if (!str_contains($pattern, '*') && !str_contains($pattern, '?')) {
			$this->exactPaths[] = $pattern;
			$this->prefixPaths[] = $pattern . '/';

			return;
		}

		if (str_ends_with($pattern, '/**') && !str_contains(substr($pattern, 0, -3), '*')) {
			$base = substr($pattern, 0, -3);
			$this->exactPaths[] = $base;
			$this->prefixPaths[] = $base . '/';

			return;
		}

		// Collapse redundant repeated wildcards (`***` -> `**`, `**/**/` -> `**/`)
		$collapsed = preg_replace('/\*{3,}/', '**', $pattern) ?? $pattern;
		$collapsed = preg_replace('#(?:\*\*/){2,}#', '**/', $collapsed) ?? $collapsed;
		$collapsed = preg_replace('#(?:/\*\*){2,}#', '/**', $collapsed) ?? $collapsed;

		// Count wildcard tokens after collapsing; cap unbounded patterns safely
		$segments = array_values(array_filter(explode('/', $collapsed), static fn(string $s): bool => $s !== ''));
		$normalizedSegments = [];
		$prevWasGlobstar = false;
		$hasEmbeddedGlobstar = false;
		foreach ($segments as $seg) {
			if ($seg === '**') {
				if (!$prevWasGlobstar) {
					$normalizedSegments[] = '**';
					$prevWasGlobstar = true;
				}
				continue;
			}
			$prevWasGlobstar = false;
			if (str_contains($seg, '**')) {
				$hasEmbeddedGlobstar = true;
			}
			$normalizedSegments[] = $seg;
		}

		$collapsedGlob = implode('/', $normalizedSegments);
		preg_match_all('/\*\*|\*|\?/', $collapsedGlob, $wildcardMatches);
		if (count($wildcardMatches[0]) > self::MAX_GLOB_WILDCARDS) {
			return;
		}

		if (!$hasEmbeddedGlobstar && $normalizedSegments !== []) {
			$this->globSegmentPatterns[] = $normalizedSegments;

			return;
		}

		$this->regexPatterns[] = self::globToRegex($collapsedGlob);
	}

	/**
	 * Match normalized glob path segments (where `'**'` matches 0+ segments) in linear O(P * S) time.
	 *
	 * @param list<string> $patternSegments
	 * @param list<string> $pathSegments
	 */
	private static function matchGlobSegments(array $patternSegments, array $pathSegments): bool
	{
		$pLen = count($patternSegments);
		$sLen = count($pathSegments);
		$pi = 0;
		$si = 0;
		$starIdx = -1;
		$matchIdx = 0;

		while ($si < $sLen) {
			if ($pi < $pLen && $patternSegments[$pi] === '**') {
				$starIdx = $pi;
				$matchIdx = $si;
				$pi++;
			} elseif ($pi < $pLen && self::matchSingleSegment($patternSegments[$pi], $pathSegments[$si])) {
				$pi++;
				$si++;
			} elseif ($starIdx !== -1) {
				$pi = $starIdx + 1;
				$matchIdx++;
				$si = $matchIdx;
			} else {
				return false;
			}
		}

		while ($pi < $pLen && $patternSegments[$pi] === '**') {
			$pi++;
		}

		return $pi === $pLen;
	}

	/**
	 * Match a single filename segment containing `*` and `?` in linear time (no regex backtracking).
	 */
	private static function matchSingleSegment(string $pattern, string $segment): bool
	{
		if (!str_contains($pattern, '*') && !str_contains($pattern, '?')) {
			return $pattern === $segment;
		}

		$pLen = strlen($pattern);
		$sLen = strlen($segment);
		$pi = 0;
		$si = 0;
		$starIdx = -1;
		$matchIdx = 0;

		while ($si < $sLen) {
			if ($pi < $pLen && ($pattern[$pi] === '?' || $pattern[$pi] === $segment[$si])) {
				$pi++;
				$si++;
			} elseif ($pi < $pLen && $pattern[$pi] === '*') {
				$starIdx = $pi;
				$matchIdx = $si;
				$pi++;
			} elseif ($starIdx !== -1) {
				$pi = $starIdx + 1;
				$matchIdx++;
				$si = $matchIdx;
			} else {
				return false;
			}
		}

		while ($pi < $pLen && $pattern[$pi] === '*') {
			$pi++;
		}

		return $pi === $pLen;
	}

	private static function globToRegex(string $glob): string
	{
		$collapsed = preg_replace('/\*{3,}/', '**', $glob) ?? $glob;
		$collapsed = preg_replace('#(?:\*\*/){2,}#', '**/', $collapsed) ?? $collapsed;
		$quoted = preg_quote($collapsed, '#');
		$regex = str_replace(
			['\*\*/', '\*\*', '\*', '\?'],
			['(?:.+?/)?', '.*', '[^/]*+', '[^/]'],
			$quoted,
		);

		return '#^' . $regex . '$#';
	}
}
