<?php

declare(strict_types=1);

namespace Totoglu\ProcessReactExportProfile\Engine;

use ProcessWire\Wire;

/**
 * Token-based PHP configuration parser and safe code generator for `/site/config.php`,
 * `/site/config-dev.php.example`, and `/site/install/info.php`.
 *
 * Uses `token_get_all()` instead of regex line-scanning so modern PHP syntax,
 * `declare(strict_types=1);`, multi-line arrays, and `array_merge()` calls are parsed accurately.
 */
class ConfigCompiler extends Wire
{
	/**
	 * Environment-bound properties excluded from exported `site/config.php` files.
	 *
	 * @var list<string>
	 */
	public const array IGNORED_PROPERTIES = [
		'dbName',
		'dbUser',
		'dbPass',
		'dbPath',
		'dbPort',
		'dbHost',
		'dbSocket',
		'dbEngine',
		'dbCharset',
		'dbReader',
		'adminEmail',
		'chmodDir',
		'chmodFile',
		'timezone',
		'httpHosts',
		'httpHost',
		'installed',
		'tableSalt',
		'debug',
		'uploadUnzipCommand',
		'wireMail',
		'noHTTPS',
		'sessionCookieSecure',
	];

	private string $moduleRoot;

	public function __construct(?string $moduleRoot = null)
	{
		parent::__construct();
		$this->moduleRoot = $moduleRoot ?? dirname(__DIR__, 2);
	}

	/**
	 * Parse `$config->property = <expr>;` assignments from a PHP config file using `token_get_all()`.
	 *
	 * @param list<string> $extras
	 * @return array<string, array{statement: string, valueSource: string, normalized: string, preview: string}>
	 */
	public function parseConfigAssignments(string $filePath, array $extras = []): array
	{
		if (!is_file($filePath)) {
			return [];
		}

		$source = file_get_contents($filePath);
		if (!is_string($source) || $source === '') {
			return [];
		}

		$ignored = self::IGNORED_PROPERTIES;
		if (!in_array('users', $extras, true)) {
			$ignored[] = 'userAuthSalt';
		}

		$tokens = token_get_all($source);
		$count = count($tokens);
		$assignments = [];
		$topBraceDepth = 0;

		for ($i = 0; $i < $count; $i++) {
			$tok = $tokens[$i];
			if ($tok === '{' || (is_array($tok) && in_array($tok[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
				$topBraceDepth++;
				continue;
			}
			if ($tok === '}') {
				$topBraceDepth = max(0, $topBraceDepth - 1);
				continue;
			}
			if ($topBraceDepth > 0) {
				continue;
			}
			if (!is_array($tok) || $tok[0] !== T_VARIABLE || $tok[1] !== '$config') {
				continue;
			}

			// Verify this `$config->prop = ...;` starts a statement
			if (!$this->isAtStatementBoundary($tokens, $i)) {
				continue;
			}

			$cursor = $this->nextNonTriviaIndex($tokens, $i + 1);
			if ($cursor === null || !is_array($tokens[$cursor]) || $tokens[$cursor][0] !== T_OBJECT_OPERATOR) {
				continue;
			}

			$propIdx = $this->nextNonTriviaIndex($tokens, $cursor + 1);
			if ($propIdx === null || !is_array($tokens[$propIdx]) || $tokens[$propIdx][0] !== T_STRING) {
				continue;
			}
			$property = $tokens[$propIdx][1];

			$eqIdx = $this->nextNonTriviaIndex($tokens, $propIdx + 1);
			if ($eqIdx === null || $tokens[$eqIdx] !== '=') {
				continue;
			}

			$valStartIdx = $this->nextNonTriviaIndex($tokens, $eqIdx + 1);
			if ($valStartIdx === null) {
				continue;
			}

			// Advance to the terminating top-level semicolon
			$parenDepth = 0;
			$bracketDepth = 0;
			$braceDepth = 0;
			$endIdx = null;

			for ($j = $valStartIdx; $j < $count; $j++) {
				$t = $tokens[$j];
				if ($t === '(') {
					$parenDepth++;
				} elseif ($t === ')') {
					$parenDepth = max(0, $parenDepth - 1);
				} elseif ($t === '[') {
					$bracketDepth++;
				} elseif ($t === ']') {
					$bracketDepth = max(0, $bracketDepth - 1);
				} elseif ($t === '{') {
					$braceDepth++;
				} elseif ($t === '}') {
					$braceDepth = max(0, $braceDepth - 1);
				} elseif ($t === ';' && $parenDepth === 0 && $bracketDepth === 0 && $braceDepth === 0) {
					$endIdx = $j;
					break;
				}
			}

			if ($endIdx === null) {
				continue;
			}

			if (in_array($property, $ignored, true)) {
				$i = $endIdx;
				continue;
			}

			$valueSource = $this->joinTokens($tokens, $valStartIdx, $endIdx - 1);
			$statement = '$config->' . $property . ' = ' . trim($valueSource) . ';';
			$normalized = preg_replace('/\s+/', '', $statement) ?? $statement;

			$previewRaw = trim((string) (preg_replace('/\s+/', ' ', $valueSource) ?? $valueSource));
			if (strlen($previewRaw) > 160) {
				$previewRaw = substr($previewRaw, 0, 157) . '...';
			}

			$assignments[$property] = [
				'statement' => $statement,
				'valueSource' => trim($valueSource),
				'normalized' => $normalized,
				'preview' => $previewRaw,
			];

			$i = $endIdx;
		}

		return $assignments;
	}

	/**
	 * Compute properties in `/site/config.php` that differ from or add to `/wire/config.php`.
	 *
	 * @param list<string> $extras
	 * @return array<string, array{property: string, statement: string, valueSource: string, preview: string, isCustom: bool}>
	 */
	public function findConfigDifferences(array $extras = [], ?string $siteConfigPath = null, ?string $wireConfigPath = null): array
	{
		$config = $this->wire()->config;
		$sitePath = $siteConfigPath ?? rtrim((string) $config->paths->site, '/\\') . '/config.php';
		$wirePath = $wireConfigPath ?? rtrim((string) $config->paths->wire, '/\\') . '/config.php';

		$siteConfig = $this->parseConfigAssignments($sitePath, $extras);
		$wireConfig = $this->parseConfigAssignments($wirePath, $extras);

		$differences = [];
		foreach ($siteConfig as $property => $entry) {
			if (!isset($wireConfig[$property])) {
				$differences[$property] = [
					'property' => $property,
					'statement' => $entry['statement'],
					'valueSource' => $entry['valueSource'],
					'preview' => $entry['preview'],
					'isCustom' => true,
				];
				continue;
			}

			if ($entry['normalized'] !== $wireConfig[$property]['normalized']) {
				$differences[$property] = [
					'property' => $property,
					'statement' => $entry['statement'],
					'valueSource' => $entry['valueSource'],
					'preview' => $entry['preview'],
					'isCustom' => false,
				];
			}
		}

		return $differences;
	}

	/**
	 * Compile the exported `/site/config.php` content from `stubs/config.php.stub`
	 * using only selected property names, scrubbing sensitive properties unless explicitly allowlisted.
	 *
	 * @param list<string> $selectedProperties
	 * @param list<string> $extras
	 * @param list<string> $secretKeepAllowlist
	 */
	public function compileSiteConfig(
		array $selectedProperties,
		array $extras = [],
		?string $siteConfigPath = null,
		?string $wireConfigPath = null,
		bool $scrubSecrets = true,
		array $secretKeepAllowlist = [],
	): string {
		$stubPath = $this->moduleRoot . '/stubs/config.php.stub';
		$stub = is_file($stubPath) ? file_get_contents($stubPath) : false;
		if (!is_string($stub) || $stub === '') {
			throw new \RuntimeException('Missing stubs/config.php.stub template.');
		}

		if (in_array('users', $extras, true) && !in_array('userAuthSalt', $selectedProperties, true)) {
			$selectedProperties[] = 'userAuthSalt';
		}

		$differences = $this->findConfigDifferences($extras, $siteConfigPath, $wireConfigPath);
		$selectedLookup = array_flip($selectedProperties);

		$blocks = [];
		foreach ($differences as $property => $diff) {
			if (!isset($selectedLookup[$property])) {
				continue;
			}
			$isSensitive = self::containsSensitiveKey($property, $diff['valueSource']);
			$isAllowlisted = in_array('config:' . $property, $secretKeepAllowlist, true)
				|| ($property === 'userAuthSalt' && in_array('users', $extras, true));

			if ($scrubSecrets && $isSensitive && !$isAllowlisted) {
				$emptyVal = preg_match('/^(?:\[|array\s*\()/i', ltrim($diff['valueSource'])) === 1 ? '[]' : "''";
				$blocks[] = '$config->' . $property . ' = ' . $emptyVal . '; // scrubbed by ProcessReactExportProfile';
				continue;
			}

			$blocks[] = $diff['statement'];
		}

		$rendered = $blocks === [] ? '' : implode("\n", $blocks) . "\n";

		return str_replace('/*{ProcessReactExportProfile}*/', $rendered, $stub);
	}

	/**
	 * Determine whether a `$config->*` property or any nested array literal key inside its value
	 * matches the credential key pattern.
	 */
	public static function containsSensitiveKey(string $property, string $valueSource): bool
	{
		if (preg_match(SecretScanner::KEY_PATTERN, $property) === 1) {
			return true;
		}

		if ($valueSource === '' || !str_contains($valueSource, '=>')) {
			return false;
		}

		try {
			$tokens = token_get_all('<?php ' . $valueSource);
		} catch (\Throwable) {
			return false;
		}

		$count = count($tokens);
		for ($i = 0; $i < $count; $i++) {
			$token = $tokens[$i];
			if (!is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING) {
				continue;
			}

			$nextIdx = self::nextNonTriviaStatic($tokens, $i + 1);
			if ($nextIdx === null || !is_array($tokens[$nextIdx]) || $tokens[$nextIdx][0] !== T_DOUBLE_ARROW) {
				continue;
			}

			$keyName = self::decodePhpStringToken($token[1]);
			if ($keyName !== '' && preg_match(SecretScanner::KEY_PATTERN, $keyName) === 1) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
	 */
	private static function nextNonTriviaStatic(array $tokens, int $start): ?int
	{
		$count = count($tokens);
		for ($i = $start; $i < $count; $i++) {
			$tok = $tokens[$i];
			if (is_array($tok) && in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
				continue;
			}

			return $i;
		}

		return null;
	}

	private static function decodePhpStringToken(string $rawToken): string
	{
		if (strlen($rawToken) < 2) {
			return '';
		}
		$quote = $rawToken[0];
		$inner = substr($rawToken, 1, -1);

		return $quote === "'"
			? str_replace(["\\'", "\\\\"], ["'", "\\"], $inner)
			: stripcslashes($inner);
	}

	/**
	 * Compile a clean, credential-free `/site/config-dev.php.example` template.
	 */
	public function compileConfigDevExample(): string
	{
		return <<<'PHP'
<?php

declare(strict_types=1);

namespace ProcessWire;

/**
 * ProcessWire Local Development Configuration Example
 *
 * Copy to /site/config-dev.php for local overrides without committing credentials.
 */

if (!defined('PROCESSWIRE')) {
	die();
}

/** @var Config $config */
require __DIR__ . '/config.php';

$config->dbHost = '127.0.0.1';
$config->dbName = 'processwire';
$config->dbUser = 'root';
$config->dbPass = '';
$config->dbPort = '3306';

$config->httpHosts = [
	'localhost',
	'127.0.0.1',
];

$config->debug = true;
$config->noHTTPS = true;
$config->sessionFingerprint = false;
$config->sessionCookieSecure = 0;

PHP;
	}

	/**
	 * Generate `/site/install/info.php` safely using `var_export()` (zero PHP injection risk).
	 */
	public function compileInfoPhp(string $title, string $summary, string $screenshot = ''): string
	{
		$safeInfo = [
			'title' => trim($title),
			'summary' => trim($summary),
			'screenshot' => basename(trim($screenshot)),
		];

		$exported = var_export($safeInfo, true);
		$exported = preg_replace('/^array \(/m', '[', $exported) ?? $exported;
		$exported = preg_replace('/\)$/', ']', $exported) ?? $exported;
		$exported = str_replace('  ', "\t", $exported);

		return "<?php\n\ndeclare(strict_types=1);\n\nnamespace ProcessWire;\n\n"
			. "if (!defined('PROCESSWIRE_INSTALL')) {\n\tdie();\n}\n\n"
			. "\$info = {$exported};\n";
	}

	/**
	 * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
	 */
	private function isAtStatementBoundary(array $tokens, int $varIndex): bool
	{
		for ($i = $varIndex - 1; $i >= 0; $i--) {
			$tok = $tokens[$i];
			if (is_array($tok) && in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
				continue;
			}
			if ($tok === ';' || $tok === '{' || $tok === '}') {
				return true;
			}
			if (is_array($tok) && $tok[0] === T_OPEN_TAG) {
				return true;
			}

			return false;
		}

		return true;
	}

	/**
	 * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
	 */
	private function nextNonTriviaIndex(array $tokens, int $start): ?int
	{
		$count = count($tokens);
		for ($i = $start; $i < $count; $i++) {
			$tok = $tokens[$i];
			if (is_array($tok) && in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
				continue;
			}

			return $i;
		}

		return null;
	}

	/**
	 * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
	 */
	private function joinTokens(array $tokens, int $start, int $end): string
	{
		$buffer = '';
		for ($i = $start; $i <= $end; $i++) {
			$tok = $tokens[$i];
			$buffer .= is_array($tok) ? $tok[1] : $tok;
		}

		return $buffer;
	}
}
