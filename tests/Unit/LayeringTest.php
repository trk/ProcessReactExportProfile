<?php // __(file-not-translatable)

declare(strict_types=1);

namespace Totoglu\ProcessReactExportProfile\Tests\Unit;

/**
 * Self-contained module boundary & dependency scanner.
 *
 * Verifies that ProcessReactExportProfile references only its own classes/namespaces,
 * declared lower-layer dependencies (Inertia, React, Console), and scoped `rpe-` prefixes.
 */
final class LayeringScanner
{
	public const string MODULE = 'ProcessReactExportProfile';

	public const string MAIN_MODULE = 'ProcessReactExportProfile';

	/** @var list<string> */
	public const array ALLOWED_MODULES = ['ProcessReactExportProfile', 'React', 'Inertia'];

	/** @var list<string> */
	public const array REQUIRED_DIRECT = ['Inertia', 'React'];

	/** @var list<string> */
	public const array ALLOWED_PREFIXES = ['rpe-', 'rw-'];

	public const bool ALLOW_SIBLING_INTEGRATIONS = false;

	/** @var list<string> */
	public const array VENDORED_PATHS = ['dist/'];

	/** @var list<string> */
	public const array KNOWN_VIOLATIONS = [];

	private const array EXCLUDED_DIRECTORIES = ['tests', 'vendor', 'node_modules', '.git'];

	private const array SCANNED_EXTENSIONS = ['php', 'js', 'css', 'ts', 'tsx'];

	public static function moduleRoot(): string
	{
		return dirname(__DIR__, 2);
	}

	/**
	 * @return array<string, string>
	 */
	public static function files(): array
	{
		$root = self::moduleRoot();
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveCallbackFilterIterator(
				new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
				static function (\SplFileInfo $file): bool {
					return !$file->isDir() || !in_array($file->getFilename(), self::EXCLUDED_DIRECTORIES, true);
				}
			)
		);

		$files = [];
		foreach ($iterator as $file) {
			/** @var \SplFileInfo $file */
			if (!in_array(strtolower($file->getExtension()), self::SCANNED_EXTENSIONS, true)) {
				continue;
			}
			$relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
			foreach (self::VENDORED_PATHS as $vendored) {
				if (str_starts_with($relative, $vendored)) {
					continue 2;
				}
			}
			$files[$relative] = (string) file_get_contents($file->getPathname());
		}
		ksort($files);

		return $files;
	}

	/**
	 * @return list<string>
	 */
	public static function ownedNames(string $module): array
	{
		$names = [$module];
		if ($module === self::MODULE) {
			$names[] = self::MAIN_MODULE;
		}
		$directory = dirname(self::moduleRoot()) . '/' . $module;
		foreach (glob($directory . '/*.module.php') ?: [] as $moduleFile) {
			$names[] = basename($moduleFile, '.module.php');
		}
		foreach (glob($directory . '/*.module') ?: [] as $moduleFile) {
			$names[] = basename($moduleFile, '.module');
		}

		return array_values(array_unique($names));
	}

	/**
	 * @return array<string, string>
	 */
	public static function violations(): array
	{
		$violations = [];
		$files = self::files();
		$allowedTotogluRoots = array_merge(self::ALLOWED_MODULES, ['Console']);
		$allowedModuleClasses = [];
		foreach (self::ALLOWED_MODULES as $allowedMod) {
			$allowedModuleClasses = array_merge($allowedModuleClasses, self::ownedNames($allowedMod));
		}
		$allowedModuleClasses = array_values(array_unique($allowedModuleClasses));

		$disallowedModules = [];
		foreach (glob(dirname(self::moduleRoot()) . '/*', GLOB_ONLYDIR) ?: [] as $siblingDir) {
			$otherMod = basename($siblingDir);
			if (in_array($otherMod, self::ALLOWED_MODULES, true) || $otherMod === 'TracyDebugger') {
				continue;
			}
			$disallowedModules[] = $otherMod;
		}

		foreach ($files as $path => $contents) {
			if (preg_match_all('/\bTotoglu\\\\{1,2}([A-Za-z0-9_]+)\b/', $contents, $nsMatches, PREG_OFFSET_CAPTURE) > 0) {
				foreach ($nsMatches[1] as $idx => $nsMatch) {
					$pkg = $nsMatch[0];
					if (in_array($pkg, $allowedTotogluRoots, true)) {
						continue;
					}
					self::recordOffset($violations, $path, 'ref:' . $pkg, $nsMatches[0][$idx][0], $nsMatches[0][$idx][1], $contents);
				}
			}

			foreach ($disallowedModules as $otherMod) {
				if (preg_match('#/' . preg_quote($otherMod, '#') . '/#', $contents, $pMatch, PREG_OFFSET_CAPTURE) === 1) {
					self::recordOffset($violations, $path, 'path:' . $otherMod, $pMatch[0][0], $pMatch[0][1], $contents);
				}
			}

			if (preg_match_all('/(?:(?<=[.#])(?:pw-)?(w[a-z]-)|\b(?<=[.#\'"\s])pw-(w[a-z]-)|\bdata-(?:pw-)?(w[a-z]-))[a-z][a-z0-9-]*/', $contents, $prefMatches, PREG_OFFSET_CAPTURE) > 0) {
				foreach ($prefMatches[0] as $idx => $fullMatch) {
					$shortPrefix = $prefMatches[1][$idx][0] !== ''
						? $prefMatches[1][$idx][0]
						: ($prefMatches[2][$idx][0] !== '' ? $prefMatches[2][$idx][0] : $prefMatches[3][$idx][0]);
					if (in_array($shortPrefix, self::ALLOWED_PREFIXES, true)) {
						continue;
					}
					self::recordOffset($violations, $path, 'prefix:' . $shortPrefix, $fullMatch[0], $fullMatch[1], $contents);
				}
			}

			foreach ($disallowedModules as $otherMod) {
				foreach (self::ownedNames($otherMod) as $otherClass) {
					if (in_array($otherClass, $allowedModuleClasses, true)) {
						continue;
					}
					if (preg_match('/\b' . preg_quote($otherClass, '/') . '\b/', $contents, $m, PREG_OFFSET_CAPTURE) === 1) {
						self::recordOffset($violations, $path, 'class:' . $otherClass, $m[0][0], $m[0][1], $contents);
					}
				}
			}
		}

		foreach (self::requiresViolations($files) as $key => $location) {
			$violations[$key] = $location;
		}
		ksort($violations);

		return $violations;
	}

	/**
	 * @param array<string, string> $files
	 * @return array<string, string>
	 */
	public static function requiresViolations(array $files): array
	{
		$allowedForMain = array_merge(['PHP', 'ProcessWire'], self::REQUIRED_DIRECT);
		$violations = [];
		foreach ($files as $path => $contents) {
			if ($path !== self::MAIN_MODULE . '.info.php') {
				continue;
			}
			$requires = self::parseRequires($contents);
			foreach ($requires as $requirement) {
				if (!in_array($requirement, $allowedForMain, true)) {
					$violations[$path . '|requires:' . $requirement] = $path . ": 'requires' lists " . $requirement;
				}
			}
			foreach (self::REQUIRED_DIRECT as $direct) {
				if (!in_array($direct, $requires, true)) {
					$violations[$path . '|requires-missing:' . $direct] = $path . ": 'requires' does not list " . $direct;
				}
			}
		}

		return $violations;
	}

	/**
	 * @return list<string>
	 */
	public static function parseRequires(string $contents): array
	{
		if (preg_match('/[\'"]requires[\'"]\s*=>\s*(\[[^\]]*\]|[\'"][^\'"]*[\'"])/', $contents, $match) !== 1) {
			return [];
		}
		preg_match_all('/[\'"]([^\'"]+)[\'"]/', $match[1], $entries);
		$names = [];
		foreach ($entries[1] as $entry) {
			foreach (explode(',', $entry) as $part) {
				$name = trim((string) preg_replace('/[<>=!].*$/', '', $part));
				if ($name !== '') {
					$names[] = $name;
				}
			}
		}

		return $names;
	}

	/**
	 * @param array<string, string> $violations
	 */
	private static function recordOffset(array &$violations, string $path, string $reference, string $matchedText, int $offset, string $contents): void
	{
		$key = $path . '|' . $reference;
		if (!array_key_exists($key, $violations)) {
			$line = substr_count($contents, "\n", 0, $offset) + 1;
			$violations[$key] = $path . ':' . $line . " matches '" . $matchedText . "'";
		}
	}
}

test('scans ProcessReactExportProfile source files', function (): void {
	expect(LayeringScanner::files())->not->toBeEmpty();
});

test('introduces zero layering or reverse-coupling violations', function (): void {
	expect(LayeringScanner::violations())->toBe([]);
});
