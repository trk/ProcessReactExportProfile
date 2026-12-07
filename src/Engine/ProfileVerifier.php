<?php

declare(strict_types=1);

namespace Totoglu\ProcessReactExportProfile\Engine;

use ProcessWire\Wire;

/**
 * Post-export verification suite ("Export Doctor") confirming installer compatibility,
 * SQL integrity, absence of forbidden development artifacts, secret hygiene, and SHA-256 digests.
 *
 * @phpstan-type VerificationCheck array{id: string, label: string, passed: bool, severity: 'error'|'warning', detail: string}
 */
class ProfileVerifier extends Wire
{
	public const int MAX_PHP_FILE_BYTES = 2 * 1024 * 1024;
	public const int MAX_ZIP_SQL_BYTES = 512 * 1024 * 1024;
	public const float MAX_ZIP_EXPANSION_RATIO = 100.0;

	/** @var list<string> */
	private const array FORBIDDEN_DIRECT_PATHS = [
		'down.json',
		'config-dev.php',
		'assets/active.php',
		'assets/installed.php',
	];

	/** @var list<string> */
	private const array FORBIDDEN_SEGMENTS = [
		'node_modules',
		'.git',
		'.turbo',
	];

	/** @var list<string> */
	private const array FORBIDDEN_BASENAMES = [
		'.DS_Store',
		'Thumbs.db',
	];

	/**
	 * Verify an exported profile directory (and optional ZIP archive) on disk.
	 *
	 * @param list<string> $secretValuesToCheck Optional literal secrets (e.g. from pre-flight scan) to verify zero leaks in install.sql
	 * @return array{
	 *   ok: bool,
	 *   status: 'verified'|'warnings'|'failed',
	 *   checks: list<VerificationCheck>,
	 *   checksums: array<string, string>,
	 *   verifiedAt: string
	 * }
	 */
	public function verify(
		string $profileDir,
		?string $zipFilePath = null,
		array $secretValuesToCheck = [],
	): array {
		/** @var list<VerificationCheck> $checks */
		$checks = [];
		$checksums = [];
		$dir = rtrim($profileDir, '/\\');

		// Support verifying a ZIP-only profile when directory output was not retained
		if (!is_dir($dir) && $zipFilePath !== null && $zipFilePath !== '' && is_file($zipFilePath)) {
			return $this->verifyZipArchive($zipFilePath, $secretValuesToCheck);
		}

		// 1. Required installer structure
		$requiredFiles = [
			'config.php',
			'install/info.php',
			'install/install.sql',
		];
		$requiredDirs = [
			'install/files',
			'templates',
		];

		$missingFiles = [];
		foreach ($requiredFiles as $rel) {
			if (!is_file($dir . '/' . $rel)) {
				$missingFiles[] = $rel;
			}
		}
		foreach ($requiredDirs as $relDir) {
			if (!is_dir($dir . '/' . $relDir)) {
				$missingFiles[] = $relDir . '/';
			}
		}

		$checks[] = [
			'id' => 'installer_layout',
			'label' => 'ProcessWire Installer Directory Layout',
			'passed' => $missingFiles === [],
			'severity' => 'error',
			'detail' => $missingFiles === []
				? 'All required installer files (config.php, install/info.php, install/install.sql, install/files/, templates/) are present.'
				: 'Missing required installer artifact(s): ' . implode(', ', $missingFiles),
		];

		$needleGroups = $this->buildSecretNeedleGroups($secretValuesToCheck);

		// 2. Validate install/info.php parses cleanly without syntax issues (bounded, non-symlink)
		$infoPath = $dir . '/install/info.php';
		$infoValid = false;
		$infoDetail = 'install/info.php not found.';
		if (is_file($infoPath) || is_link($infoPath)) {
			$readErr = null;
			$infoRaw = $this->readBoundedPhpFile($infoPath, $readErr);
			if ($infoRaw !== null) {
				$infoValid = $this->validateInfoPhpSource($infoRaw);
				$infoDetail = $infoValid
					? 'install/info.php passes token syntax validation and PROCESSWIRE_INSTALL guard check.'
					: 'install/info.php failed syntax or guard validation.';
			} else {
				$infoDetail = $readErr ?? 'install/info.php could not be read safely.';
			}
		}
		$checks[] = [
			'id' => 'info_php_syntax',
			'label' => 'Installer Metadata (install/info.php)',
			'passed' => $infoValid,
			'severity' => 'error',
			'detail' => $infoDetail,
		];

		// 2b. Optional install/finish.php token syntax check
		$finishPath = $dir . '/install/finish.php';
		if (is_file($finishPath) || is_link($finishPath)) {
			$readErr = null;
			$finishRaw = $this->readBoundedPhpFile($finishPath, $readErr);
			$finishErr = $finishRaw !== null
				? FinishScriptGenerator::validatePhpSyntax($finishRaw)
				: ($readErr ?? 'install/finish.php could not be read safely.');
			$checks[] = [
				'id' => 'finish_php_syntax',
				'label' => 'Post-Install Script (install/finish.php)',
				'passed' => $finishErr === null,
				'severity' => 'error',
				'detail' => $finishErr === null
					? 'install/finish.php passes PHP syntax validation.'
					: 'install/finish.php syntax error: ' . $finishErr,
			];
		}

		// 3. Validate install/install.sql structure & absence of exporter row
		$sqlPath = $dir . '/install/install.sql';
		$sqlValid = false;
		$sqlDetail = 'install/install.sql not found.';
		$leakedSecrets = 0;

		if (is_file($sqlPath) && !is_link($sqlPath)) {
			$sqlSize = (int) (filesize($sqlPath) ?: 0);
			$fp = fopen($sqlPath, 'rb');
			if ($fp !== false) {
				$sqlInspect = $this->inspectSqlStream($fp, $needleGroups, null, $sqlSize);
				fclose($fp);
				$sqlValid = $sqlInspect['valid'];
				$sqlDetail = $sqlInspect['detail'];
				$leakedSecrets += $sqlInspect['leakedSecrets'];
			}
		} elseif (is_link($sqlPath)) {
			$sqlDetail = 'Rejected symlinked install/install.sql.';
		}

		$configPath = $dir . '/config.php';
		if ((is_file($configPath) || is_link($configPath)) && $needleGroups !== []) {
			$cfgErr = null;
			$configRaw = $this->readBoundedPhpFile($configPath, $cfgErr);
			if ($configRaw !== null) {
				$leakedSecrets += $this->countSecretMatches($configRaw, $needleGroups);
			} else {
				$leakedSecrets++;
			}
		}

		$checks[] = [
			'id' => 'sql_integrity',
			'label' => 'SQL Dump Integrity (install/install.sql)',
			'passed' => $sqlValid,
			'severity' => 'error',
			'detail' => $sqlDetail,
		];

		$checks[] = [
			'id' => 'secret_hygiene',
			'label' => 'Credential & Secret Scrub Verification',
			'passed' => $leakedSecrets === 0,
			'severity' => 'error',
			'detail' => $leakedSecrets === 0
				? 'Zero unredacted secret literals matched in install.sql and config.php.'
				: sprintf('Detected %d unredacted secret match(es) in install.sql or config.php.', $leakedSecrets),
		];

		// 4. Forbidden files check (down.json, config-dev.php, node_modules, .git)
		$forbiddenFound = $this->findForbiddenArtifacts($dir);
		$checks[] = [
			'id' => 'forbidden_artifacts',
			'label' => 'Development & Runtime Hygiene',
			'passed' => $forbiddenFound === [],
			'severity' => 'error',
			'detail' => $forbiddenFound === []
				? 'No forbidden files (down.json, config-dev.php, node_modules/, .git/, sessions) present in profile directory.'
				: 'Forbidden artifact(s) found: ' . implode(', ', array_slice($forbiddenFound, 0, 5)),
		];

		// 5. Optional ZIP integrity verification
		if ($zipFilePath !== null && $zipFilePath !== '') {
			$zipOk = false;
			$zipDetail = 'ZIP archive missing.';
			if (is_file($zipFilePath) && extension_loaded('zip')) {
				$zip = new \ZipArchive();
				if ($zip->open($zipFilePath, \ZipArchive::CHECKCONS) === true) {
					$numFiles = $zip->numFiles;
					$unsafeEntries = [];
					for ($zi = 0; $zi < $numFiles; $zi++) {
						$st = $zip->statIndex($zi);
						if (is_array($st) && $this->hasUnsafeZipEntryPath((string) ($st['name'] ?? ''))) {
							$unsafeEntries[] = (string) ($st['name'] ?? '');
							if (count($unsafeEntries) >= 5) {
								break;
							}
						}
					}
					$zip->close();
					$zipOk = $numFiles > 0 && $unsafeEntries === [];
					$zipDetail = $unsafeEntries !== []
						? 'Unsafe ZIP entry path(s) detected: ' . implode(', ', $unsafeEntries)
						: sprintf('ZIP archive verified (%d entries, %s).', $numFiles, PreflightAuditor::formatBytes((int) (filesize($zipFilePath) ?: 0)));
				} else {
					$zipDetail = 'ZIP archive failed ZipArchive::CHECKCONS integrity verification.';
				}
			}
			$checks[] = [
				'id' => 'zip_archive',
				'label' => 'ZIP Archive Integrity',
				'passed' => $zipOk,
				'severity' => 'error',
				'detail' => $zipDetail,
			];
		}

		// Compute SHA-256 checksums for key artifacts
		foreach (['config.php', 'install/info.php', 'install/install.sql', 'install/finish.php'] as $rel) {
			$path = $dir . '/' . $rel;
			if (is_file($path)) {
				$hash = hash_file('sha256', $path);
				if (is_string($hash)) {
					$checksums[$rel] = $hash;
				}
			}
		}
		if ($zipFilePath !== null && $zipFilePath !== '' && is_file($zipFilePath)) {
			$zipHash = hash_file('sha256', $zipFilePath);
			if (is_string($zipHash)) {
				$checksums[basename($zipFilePath)] = $zipHash;
			}
		}

		return $this->finalizeReport($checks, $checksums);
	}

	private function validateInfoPhpSource(string $source): bool
	{
		return (str_contains($source, '$info = [') || str_contains($source, '$info = array'))
			&& str_contains($source, 'PROCESSWIRE_INSTALL')
			&& FinishScriptGenerator::validatePhpSyntax($source) === null;
	}

	/**
	 * Precompute raw, SQL-escaped, JSON-encoded, and SQL-escaped-JSON variants for each secret needle.
	 *
	 * @param list<string> $secretValuesToCheck
	 * @return list<list<string>>
	 */
	private function buildSecretNeedleGroups(array $secretValuesToCheck): array
	{
		$groups = [];
		foreach ($secretValuesToCheck as $needle) {
			if ($needle === '' || strlen($needle) < 8) {
				continue;
			}
			$variants = [
				$needle,
				addslashes($needle),
			];

			$jsonEscapedSlash = json_encode($needle, JSON_UNESCAPED_UNICODE);
			if (is_string($jsonEscapedSlash) && strlen($jsonEscapedSlash) >= 2) {
				$inner = substr($jsonEscapedSlash, 1, -1);
				$variants[] = $inner;
				$variants[] = addslashes($inner);
			}

			$jsonUnescapedSlash = json_encode($needle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
			if (is_string($jsonUnescapedSlash) && strlen($jsonUnescapedSlash) >= 2) {
				$inner = substr($jsonUnescapedSlash, 1, -1);
				$variants[] = $inner;
				$variants[] = addslashes($inner);
			}

			$groups[] = array_values(array_unique(array_filter(
				$variants,
				static fn(string $v): bool => strlen($v) >= 8,
			)));
		}

		return array_values(array_filter($groups, static fn(array $g): bool => $g !== []));
	}

	/**
	 * @param list<list<string>> $needleGroups
	 */
	private function countSecretMatches(string $content, array $needleGroups): int
	{
		$matches = 0;
		foreach ($needleGroups as $variants) {
			foreach ($variants as $variant) {
				if (str_contains($content, $variant)) {
					$matches++;
					break;
				}
			}
		}

		return $matches;
	}

	private function readBoundedPhpFile(string $path, ?string &$errorReason = null): ?string
	{
		if (is_link($path)) {
			$errorReason = sprintf('Rejected symlinked PHP file: %s', basename($path));

			return null;
		}
		if (!is_file($path)) {
			$errorReason = sprintf('PHP file not found: %s', basename($path));

			return null;
		}
		$size = filesize($path);
		if ($size === false || $size > self::MAX_PHP_FILE_BYTES) {
			$errorReason = sprintf('PHP file %s exceeds %s limit.', basename($path), PreflightAuditor::formatBytes(self::MAX_PHP_FILE_BYTES));

			return null;
		}

		$raw = file_get_contents($path);

		return is_string($raw) ? $raw : null;
	}

	private function readBoundedZipEntry(\ZipArchive $zip, string $entryName, int $index, ?string &$errorReason = null): ?string
	{
		$stat = $zip->statIndex($index);
		$declaredSize = is_array($stat) ? (int) ($stat['size'] ?? 0) : 0;
		if ($declaredSize > self::MAX_PHP_FILE_BYTES) {
			$errorReason = sprintf('ZIP entry %s exceeds %s limit.', $entryName, PreflightAuditor::formatBytes(self::MAX_PHP_FILE_BYTES));

			return null;
		}

		$stream = $zip->getStream($entryName);
		if ($stream === false) {
			$errorReason = sprintf('Unable to open ZIP entry stream: %s', $entryName);

			return null;
		}

		$buffer = '';
		try {
			while (!feof($stream)) {
				$chunk = fread($stream, 8192);
				if (!is_string($chunk) || $chunk === '') {
					break;
				}
				$buffer .= $chunk;
				if (strlen($buffer) > self::MAX_PHP_FILE_BYTES) {
					$errorReason = sprintf('ZIP entry %s exceeded %s streaming limit.', $entryName, PreflightAuditor::formatBytes(self::MAX_PHP_FILE_BYTES));

					return null;
				}
			}
		} finally {
			fclose($stream);
		}

		return $buffer;
	}

	/**
	 * Stream-inspect `install.sql` line by line for core DDL, footer, exporter rows, secret leaks, and ZIP-bomb bounds.
	 *
	 * @param resource $fp
	 * @param list<list<string>> $needleGroups
	 * @return array{valid: bool, detail: string, leakedSecrets: int}
	 */
	private function inspectSqlStream($fp, array $needleGroups, ?int $compressedSize = null, ?int $knownUncompressedSize = null): array
	{
		$hasCreatePages = false;
		$hasCreateModules = false;
		$hasFooter = false;
		$containsExporter = false;
		$leakedSecrets = 0;
		$totalBytes = 0;
		$bombed = false;
		$bombReason = '';

		while (($line = fgets($fp)) !== false) {
			$totalBytes += strlen($line);

			if ($totalBytes > self::MAX_ZIP_SQL_BYTES) {
				$bombed = true;
				$bombReason = sprintf('SQL dump exceeds %s safety cap.', PreflightAuditor::formatBytes(self::MAX_ZIP_SQL_BYTES));
				break;
			}
			if (
				$compressedSize !== null
				&& $totalBytes > self::MAX_PHP_FILE_BYTES
				&& ($totalBytes / max(1, $compressedSize)) > self::MAX_ZIP_EXPANSION_RATIO
			) {
				$bombed = true;
				$bombReason = 'ZIP SQL entry expansion ratio exceeded safety threshold (possible ZIP bomb).';
				break;
			}

			if (!$hasCreatePages && str_contains($line, 'CREATE TABLE `pages`')) {
				$hasCreatePages = true;
			}
			if (!$hasCreateModules && str_contains($line, 'CREATE TABLE `modules`')) {
				$hasCreateModules = true;
			}
			if (!$hasFooter && str_contains($line, '--- /WireDatabaseBackup')) {
				$hasFooter = true;
			}
			if (!$containsExporter && str_contains($line, "'ProcessReactExportProfile'")) {
				$containsExporter = true;
			}
			if ($needleGroups !== []) {
				$leakedSecrets += $this->countSecretMatches($line, $needleGroups);
			}
		}

		if ($bombed) {
			return [
				'valid' => false,
				'detail' => $bombReason,
				'leakedSecrets' => $leakedSecrets,
			];
		}

		$effectiveSize = $knownUncompressedSize ?? $totalBytes;
		$sqlValid = $effectiveSize > 256 && $hasCreatePages && $hasCreateModules && $hasFooter && !$containsExporter;
		if ($sqlValid) {
			return [
				'valid' => true,
				'detail' => sprintf('SQL dump (%s) verified with core schema, backup footer, and zero exporter rows.', PreflightAuditor::formatBytes($effectiveSize)),
				'leakedSecrets' => $leakedSecrets,
			];
		}

		$reasons = [];
		if ($effectiveSize <= 256) {
			$reasons[] = 'SQL dump too small';
		}
		if (!$hasCreatePages) {
			$reasons[] = 'missing pages DDL';
		}
		if (!$hasCreateModules) {
			$reasons[] = 'missing modules DDL';
		}
		if (!$hasFooter) {
			$reasons[] = 'missing WireDatabaseBackup footer';
		}
		if ($containsExporter) {
			$reasons[] = 'contains ProcessReactExportProfile row';
		}

		return [
			'valid' => false,
			'detail' => 'SQL validation failed: ' . implode(', ', $reasons) . '.',
			'leakedSecrets' => $leakedSecrets,
		];
	}

	private function isForbiddenRelativePath(string $relPath): bool
	{
		$clean = trim(str_replace('\\', '/', $relPath), '/');
		if ($clean === '') {
			return false;
		}
		if (in_array($clean, self::FORBIDDEN_DIRECT_PATHS, true)) {
			return true;
		}
		if (in_array(basename($clean), self::FORBIDDEN_BASENAMES, true)) {
			return true;
		}
		foreach (explode('/', $clean) as $segment) {
			if (in_array($segment, self::FORBIDDEN_SEGMENTS, true)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<VerificationCheck> $checks
	 * @param array<string, string> $checksums
	 * @return array{
	 *   ok: bool,
	 *   status: 'verified'|'warnings'|'failed',
	 *   checks: list<VerificationCheck>,
	 *   checksums: array<string, string>,
	 *   verifiedAt: string
	 * }
	 */
	private function finalizeReport(array $checks, array $checksums): array
	{
		$hasErrors = false;
		$hasWarnings = false;
		foreach ($checks as $check) {
			if (!$check['passed']) {
				if ($check['severity'] === 'error') {
					$hasErrors = true;
				} else {
					$hasWarnings = true;
				}
			}
		}

		return [
			'ok' => !$hasErrors,
			'status' => $hasErrors ? 'failed' : ($hasWarnings ? 'warnings' : 'verified'),
			'checks' => $checks,
			'checksums' => $checksums,
			'verifiedAt' => gmdate('c'),
		];
	}

	/**
	 * @return list<string>
	 */
	private function findForbiddenArtifacts(string $dir): array
	{
		if (!is_dir($dir)) {
			return [];
		}

		$found = [];
		foreach (self::FORBIDDEN_DIRECT_PATHS as $rel) {
			if (is_file($dir . '/' . $rel)) {
				$found[$rel] = true;
			}
		}

		$baseLen = strlen($dir) + 1;
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::SELF_FIRST,
		);

		foreach ($iterator as $item) {
			/** @var \SplFileInfo $item */
			$rel = str_replace('\\', '/', substr($item->getPathname(), $baseLen));
			if ($this->isForbiddenRelativePath($rel)) {
				$found[$rel] = true;
			}
			if (count($found) >= 10) {
				break;
			}
		}

		return array_keys($found);
	}

	/**
	 * Verify a ZIP-only exported profile directly via `\ZipArchive`.
	 *
	 * @param list<string> $secretValuesToCheck
	 * @return array{
	 *   ok: bool,
	 *   status: 'verified'|'warnings'|'failed',
	 *   checks: list<VerificationCheck>,
	 *   checksums: array<string, string>,
	 *   verifiedAt: string
	 * }
	 */
	private function verifyZipArchive(string $zipFilePath, array $secretValuesToCheck = []): array
	{
		/** @var list<VerificationCheck> $checks */
		$checks = [];
		$checksums = [];

		if (!extension_loaded('zip')) {
			return [
				'ok' => false,
				'status' => 'failed',
				'checks' => [[
					'id' => 'zip_archive',
					'label' => 'ZIP Archive Integrity',
					'passed' => false,
					'severity' => 'error',
					'detail' => 'PHP ZipArchive extension is not available.',
				]],
				'checksums' => [],
				'verifiedAt' => gmdate('c'),
			];
		}

		$zip = new \ZipArchive();
		if ($zip->open($zipFilePath, \ZipArchive::CHECKCONS) !== true) {
			return [
				'ok' => false,
				'status' => 'failed',
				'checks' => [[
					'id' => 'zip_archive',
					'label' => 'ZIP Archive Integrity',
					'passed' => false,
					'severity' => 'error',
					'detail' => 'ZIP archive failed ZipArchive::CHECKCONS integrity check.',
				]],
				'checksums' => [],
				'verifiedAt' => gmdate('c'),
			];
		}

		$numFiles = $zip->numFiles;
		$rootPrefix = '';
		$hasConfig = false;
		$hasInfo = false;
		$hasSql = false;
		$hasTemplates = false;
		$forbidden = [];
		$needleGroups = $this->buildSecretNeedleGroups($secretValuesToCheck);

		$configIndex = -1;
		$configEntryName = '';
		$infoIndex = -1;
		$infoEntryName = '';
		$sqlIndex = -1;
		$sqlEntryName = '';
		$sqlDeclaredSize = 0;
		$sqlCompSize = 0;
		$finishIndex = -1;
		$finishEntryName = '';

		for ($i = 0; $i < $numFiles; $i++) {
			$stat = $zip->statIndex($i);
			if (!is_array($stat)) {
				continue;
			}
			$rawEntryName = (string) $stat['name'];
			if ($this->hasUnsafeZipEntryPath($rawEntryName) && count($forbidden) < 10) {
				$forbidden[] = $rawEntryName;
			}
			$entryName = str_replace('\\', '/', $rawEntryName);
			if ($rootPrefix === '' && str_starts_with($entryName, 'site-')) {
				$slash = strpos($entryName, '/');
				if ($slash !== false) {
					$rootPrefix = substr($entryName, 0, $slash + 1);
				}
			}
			$rel = $rootPrefix !== '' && str_starts_with($entryName, $rootPrefix)
				? substr($entryName, strlen($rootPrefix))
				: $entryName;

			if ($rel === 'config.php') {
				$hasConfig = true;
				$configIndex = $i;
				$configEntryName = (string) $stat['name'];
			} elseif ($rel === 'install/info.php') {
				$hasInfo = true;
				$infoIndex = $i;
				$infoEntryName = (string) $stat['name'];
			} elseif ($rel === 'install/install.sql') {
				$hasSql = true;
				$sqlIndex = $i;
				$sqlEntryName = (string) $stat['name'];
				$sqlDeclaredSize = (int) ($stat['size'] ?? 0);
				$sqlCompSize = (int) ($stat['comp_size'] ?? 0);
			} elseif ($rel === 'install/finish.php') {
				$finishIndex = $i;
				$finishEntryName = (string) $stat['name'];
			} elseif (str_starts_with($rel, 'templates/')) {
				$hasTemplates = true;
			}

			if ($this->isForbiddenRelativePath($rel) && count($forbidden) < 10) {
				$forbidden[] = $rel;
			}
		}

		$checks[] = [
			'id' => 'installer_layout',
			'label' => 'ProcessWire Installer Directory Layout',
			'passed' => $hasConfig && $hasInfo && $hasSql && $hasTemplates,
			'severity' => 'error',
			'detail' => ($hasConfig && $hasInfo && $hasSql && $hasTemplates)
				? 'All required installer entries found inside ZIP archive.'
				: 'ZIP archive is missing one or more required installer entries (config.php, install/info.php, install/install.sql, templates/).',
		];

		$infoValid = false;
		$infoErr = null;
		if ($infoIndex >= 0 && $infoEntryName !== '') {
			$infoRaw = $this->readBoundedZipEntry($zip, $infoEntryName, $infoIndex, $infoErr);
			if ($infoRaw !== null) {
				$infoValid = $this->validateInfoPhpSource($infoRaw);
			}
		}
		$checks[] = [
			'id' => 'info_php_syntax',
			'label' => 'Installer Metadata (install/info.php)',
			'passed' => $infoValid,
			'severity' => 'error',
			'detail' => $infoValid
				? 'install/info.php inside ZIP passes syntax validation.'
				: ($infoErr ?? 'install/info.php inside ZIP is invalid or missing.'),
		];

		if ($finishIndex >= 0 && $finishEntryName !== '') {
			$finishReadErr = null;
			$finishRaw = $this->readBoundedZipEntry($zip, $finishEntryName, $finishIndex, $finishReadErr);
			$finishErr = $finishRaw !== null
				? FinishScriptGenerator::validatePhpSyntax($finishRaw)
				: ($finishReadErr ?? 'install/finish.php inside ZIP could not be read safely.');
			$checks[] = [
				'id' => 'finish_php_syntax',
				'label' => 'Post-Install Script (install/finish.php)',
				'passed' => $finishErr === null,
				'severity' => 'error',
				'detail' => $finishErr === null
					? 'install/finish.php inside ZIP passes PHP syntax validation.'
					: 'install/finish.php syntax error: ' . $finishErr,
			];
		}

		$sqlValid = false;
		$sqlDetail = 'install/install.sql inside ZIP is missing.';
		$leakedSecrets = 0;
		if ($sqlIndex >= 0 && $sqlEntryName !== '') {
			if ($sqlDeclaredSize > self::MAX_ZIP_SQL_BYTES) {
				$sqlDetail = sprintf('ZIP SQL entry exceeds %s safety cap.', PreflightAuditor::formatBytes(self::MAX_ZIP_SQL_BYTES));
			} elseif (
				$sqlDeclaredSize > self::MAX_PHP_FILE_BYTES
				&& ($sqlDeclaredSize / max(1, $sqlCompSize)) > self::MAX_ZIP_EXPANSION_RATIO
			) {
				$sqlDetail = 'ZIP SQL entry expansion ratio exceeded safety threshold (possible ZIP bomb).';
			} else {
				$sqlStream = $zip->getStream($sqlEntryName);
				if ($sqlStream === false) {
					$sqlDetail = 'Unable to open stream for install/install.sql inside ZIP.';
				} else {
					try {
						$sqlInspect = $this->inspectSqlStream($sqlStream, $needleGroups, $sqlCompSize);
						$sqlValid = $sqlInspect['valid'];
						$sqlDetail = $sqlInspect['detail'];
						$leakedSecrets += $sqlInspect['leakedSecrets'];
					} finally {
						fclose($sqlStream);
					}
				}
			}
		}

		if ($configIndex >= 0 && $configEntryName !== '' && $needleGroups !== []) {
			$cfgErr = null;
			$configRaw = $this->readBoundedZipEntry($zip, $configEntryName, $configIndex, $cfgErr);
			if ($configRaw !== null) {
				$leakedSecrets += $this->countSecretMatches($configRaw, $needleGroups);
			} else {
				$leakedSecrets++;
			}
		}

		$checks[] = [
			'id' => 'sql_integrity',
			'label' => 'SQL Dump Integrity (install/install.sql)',
			'passed' => $sqlValid,
			'severity' => 'error',
			'detail' => $sqlDetail,
		];

		$checks[] = [
			'id' => 'secret_hygiene',
			'label' => 'Credential & Secret Scrub Verification',
			'passed' => $leakedSecrets === 0,
			'severity' => 'error',
			'detail' => $leakedSecrets === 0
				? 'Zero unredacted secret matches inside ZIP install.sql and config.php.'
				: sprintf('Detected %d unredacted secret match(es) inside ZIP.', $leakedSecrets),
		];

		$checks[] = [
			'id' => 'forbidden_artifacts',
			'label' => 'Development & Runtime Hygiene',
			'passed' => $forbidden === [],
			'severity' => 'error',
			'detail' => $forbidden === [] ? 'Zero forbidden dev/runtime artifacts found inside ZIP.' : 'Forbidden artifact(s) inside ZIP: ' . implode(', ', array_slice($forbidden, 0, 5)),
		];

		$checks[] = [
			'id' => 'zip_archive',
			'label' => 'ZIP Archive Integrity',
			'passed' => $numFiles > 0,
			'severity' => 'error',
			'detail' => sprintf('ZIP archive verified (%d entries, %s).', $numFiles, PreflightAuditor::formatBytes((int) (filesize($zipFilePath) ?: 0))),
		];

		$zip->close();

		$zipHash = hash_file('sha256', $zipFilePath);
		if (is_string($zipHash)) {
			$checksums[basename($zipFilePath)] = $zipHash;
		}

		return $this->finalizeReport($checks, $checksums);
	}

	/**
	 * Detect unsafe ZIP entry paths (Zip-Slip traversal, absolute paths, drive letters, or NUL bytes).
	 */
	private function hasUnsafeZipEntryPath(string $entryName): bool
	{
		if ($entryName === '' || str_contains($entryName, "\0")) {
			return true;
		}
		$normalized = str_replace('\\', '/', $entryName);
		if (str_starts_with($normalized, '/') || preg_match('/^[A-Za-z]:/', $normalized) === 1) {
			return true;
		}
		foreach (explode('/', $normalized) as $segment) {
			if ($segment === '..') {
				return true;
			}
		}

		return false;
	}
}
