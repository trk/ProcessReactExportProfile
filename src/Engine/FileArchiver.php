<?php

declare(strict_types=1);

namespace Totoglu\ProcessReactExportProfile\Engine;

use ProcessWire\Wire;
use Totoglu\ProcessReactExportProfile\Contributor\MergedContributorRules;
use Totoglu\ProcessReactExportProfile\Plan\ExportPlan;

/**
 * Single-manifest file & archive packager ensuring Directory and ZIP outputs contain the exact same files,
 * while strictly validating realpath containment, rejecting symlinks, and supporting chunked execution.
 */
class FileArchiver extends Wire
{
	/**
	 * Build the deterministic list of files to package into the exported profile.
	 *
	 * @return array{
	 *   entries: list<array{src: string, destRel: string, size: int}>,
	 *   totalBytes: int,
	 *   prunedOrphanDirs: int,
	 *   skippedJunkCount: int
	 * }
	 */
	public function buildManifest(
		ExportPlan $plan,
		MergedContributorRules $rules,
		string $ownModuleDir = 'ProcessReactExportProfile',
	): array {
		$wire = $this->wire();
		$config = $wire->config;
		$sitePath = rtrim((string) $config->paths->site, '/\\');
		$realSitePath = realpath($sitePath);
		if ($realSitePath === false) {
			return ['entries' => [], 'totalBytes' => 0, 'prunedOrphanDirs' => 0, 'skippedJunkCount' => 0];
		}
		$sitePrefix = rtrim($realSitePath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

		$matcher = ExclusionMatcher::fromPlan($plan, $rules, $ownModuleDir);
		$entries = [];
		$totalBytes = 0;
		$prunedOrphanDirs = 0;
		$skippedJunkCount = 0;

		// Build orphan lookup sets when pruning is enabled
		$database = $wire->database;
		$validPageIds = $plan->pruneOrphanAssets ? SiteScopeHelper::loadValidPageIds($database) : [];
		$excludedUserIds = (!in_array('users', $plan->extras, true))
			? array_fill_keys(array_map('strval', SiteScopeHelper::resolveExcludedUserIds($wire)), true)
			: [];
		$contributorValidIdsByAssetPath = $plan->pruneOrphanAssets
			? SiteScopeHelper::loadContributorValidAssetIds($database, $rules)
			: [];

		// 1. Walk enabled site/* directories (excluding assets and modules which have dedicated rules)
		$topEntries = scandir($realSitePath);
		if (is_array($topEntries)) {
			sort($topEntries);
			foreach ($topEntries as $dirName) {
				if ($dirName === '.' || $dirName === '..' || str_starts_with($dirName, '.')) {
					continue;
				}
				$fullDir = $realSitePath . DIRECTORY_SEPARATOR . $dirName;
				if (!is_dir($fullDir) || is_link($fullDir)) {
					continue;
				}
				if (in_array($dirName, ['assets', 'modules', 'tests', 'node_modules'], true)) {
					continue;
				}
				$defaultEnabled = !in_array($dirName, ['seeders', 'profiles'], true);
				$isEnabled = $plan->siteDirectories[$dirName] ?? $defaultEnabled;
				if (!$isEnabled) {
					continue;
				}

				$this->collectDirectoryFiles(
					$fullDir,
					$dirName,
					$dirName,
					$sitePrefix,
					$matcher,
					$entries,
					$totalBytes,
					$skippedJunkCount,
				);
			}
		}

		// 2. Walk selected site/modules/* directories
		if (($plan->siteDirectories['modules'] ?? true) === true) {
			$defaultExcludedModules = array_values(array_unique(array_merge(PreflightAuditor::DEV_RECOMMENDED_EXCLUDES, [$ownModuleDir])));
			$siteModulesDir = $realSitePath . DIRECTORY_SEPARATOR . 'modules';
			if (is_dir($siteModulesDir) && !is_link($siteModulesDir)) {
				$modEntries = scandir($siteModulesDir);
				if (is_array($modEntries)) {
					sort($modEntries);
					foreach ($modEntries as $modDir) {
						if ($modDir === '.' || $modDir === '..' || str_starts_with($modDir, '.')) {
							continue;
						}
						if (in_array($modDir, $defaultExcludedModules, true) && !($plan->includedModules[$modDir] ?? false)) {
							continue;
						}
						if (array_key_exists($modDir, $plan->includedModules) && !$plan->includedModules[$modDir]) {
							continue;
						}
						$fullModDir = $siteModulesDir . DIRECTORY_SEPARATOR . $modDir;
						if (!is_dir($fullModDir) || is_link($fullModDir)) {
							continue;
						}
						$this->collectDirectoryFiles(
							$fullModDir,
							'modules/' . $modDir,
							'modules/' . $modDir,
							$sitePrefix,
							$matcher,
							$entries,
							$totalBytes,
							$skippedJunkCount,
						);
					}
				}
			}
		}

		// 3. Walk site/assets/files/* -> profile install/files/* (pruning orphans & excluded users)
		if (($plan->siteDirectories['assets'] ?? true) === true) {
			$filesDir = $realSitePath . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'files';
			if (is_dir($filesDir) && !is_link($filesDir)) {
				$assetEntries = scandir($filesDir);
				if (is_array($assetEntries)) {
					sort($assetEntries);
					foreach ($assetEntries as $subEntry) {
						if ($subEntry === '.' || $subEntry === '..' || str_starts_with($subEntry, '.')) {
							continue;
						}
						$fullSub = $filesDir . DIRECTORY_SEPARATOR . $subEntry;
						if (is_link($fullSub)) {
							continue;
						}
						if (is_file($fullSub)) {
							$siteRel = 'assets/files/' . $subEntry;
							if ($matcher->isExcluded($siteRel, false)) {
								$skippedJunkCount++;
								continue;
							}
							$realSub = realpath($fullSub);
							if ($realSub !== false && str_starts_with($realSub, $sitePrefix)) {
								$size = max(0, (int) (filesize($realSub) ?: 0));
								$entries[] = ['src' => $realSub, 'destRel' => 'install/files/' . $subEntry, 'size' => $size];
								$totalBytes += $size;
							}
							continue;
						}

						if (!is_dir($fullSub)) {
							continue;
						}

						// Page ID folders
						if (ctype_digit($subEntry)) {
							if (isset($excludedUserIds[$subEntry])) {
								$prunedOrphanDirs++;
								continue;
							}
							if ($plan->pruneOrphanAssets && !isset($validPageIds[$subEntry])) {
								$prunedOrphanDirs++;
								continue;
							}
							$this->collectDirectoryFiles(
								$fullSub,
								'assets/files/' . $subEntry,
								'install/files/' . $subEntry,
								$sitePrefix,
								$matcher,
								$entries,
								$totalBytes,
								$skippedJunkCount,
							);
							continue;
						}

						// Contributor-managed subdirectories under assets/files/ (e.g. files/entries/{uuid})
						$contributorKey = 'files/' . $subEntry;
						if (isset($contributorValidIdsByAssetPath[$contributorKey])) {
							$this->collectContributorPrunedDirectory(
								$fullSub,
								'assets/files/' . $subEntry,
								'install/files/' . $subEntry,
								$sitePrefix,
								$matcher,
								$plan->pruneOrphanAssets,
								$contributorValidIdsByAssetPath[$contributorKey],
								$entries,
								$totalBytes,
								$prunedOrphanDirs,
								$skippedJunkCount,
							);
							continue;
						}

						// Other non-numeric subdirectories under assets/files/
						$this->collectDirectoryFiles(
							$fullSub,
							'assets/files/' . $subEntry,
							'install/files/' . $subEntry,
							$sitePrefix,
							$matcher,
							$entries,
							$totalBytes,
							$skippedJunkCount,
						);
					}
				}
			}

			// Walk contributor-declared assetDirectories outside assets/files/ (e.g. assets/ai -> assets/ai)
			foreach (SiteScopeHelper::resolveExtraAssetPaths($rules) as $cleanAssetPath) {
				$assetFullDir = $realSitePath . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $cleanAssetPath);
				$realAssetDir = is_dir($assetFullDir) && !is_link($assetFullDir) ? realpath($assetFullDir) : false;
				if ($realAssetDir === false || !str_starts_with($realAssetDir, $sitePrefix)) {
					continue;
				}

				if (isset($contributorValidIdsByAssetPath[$cleanAssetPath])) {
					$this->collectContributorPrunedDirectory(
						$realAssetDir,
						'assets/' . $cleanAssetPath,
						'assets/' . $cleanAssetPath,
						$sitePrefix,
						$matcher,
						$plan->pruneOrphanAssets,
						$contributorValidIdsByAssetPath[$cleanAssetPath],
						$entries,
						$totalBytes,
						$prunedOrphanDirs,
						$skippedJunkCount,
					);
				} else {
					$this->collectDirectoryFiles(
						$realAssetDir,
						'assets/' . $cleanAssetPath,
						'assets/' . $cleanAssetPath,
						$sitePrefix,
						$matcher,
						$entries,
						$totalBytes,
						$skippedJunkCount,
					);
				}
			}
		}

		// 4. Walk optional status files (init.php, ready.php, finished.php, README.md, $config->statusFiles)
		$statusBasenames = $this->resolveStatusFileBasenames($plan);
		foreach ($statusBasenames as $basename) {
			$srcFile = $realSitePath . DIRECTORY_SEPARATOR . $basename;
			if (!is_file($srcFile) || is_link($srcFile)) {
				continue;
			}
			if ($matcher->isExcluded($basename, false)) {
				$skippedJunkCount++;
				continue;
			}
			$realSrc = realpath($srcFile);
			if ($realSrc === false || !str_starts_with($realSrc, $sitePrefix)) {
				continue;
			}
			$size = max(0, (int) (filesize($realSrc) ?: 0));
			$entries[] = [
				'src' => $realSrc,
				'destRel' => $basename,
				'size' => $size,
			];
			$totalBytes += $size;
		}

		return [
			'entries' => $entries,
			'totalBytes' => $totalBytes,
			'prunedOrphanDirs' => $prunedOrphanDirs,
			'skippedJunkCount' => $skippedJunkCount,
		];
	}

	/**
	 * Copy a contiguous slice of manifest entries into `$targetDir`.
	 *
	 * @param list<array{src: string, destRel: string, size: int}> $entries
	 * @return array{copied: int, nextOffset: int, done: bool, errors: list<string>}
	 */
	public function copyChunk(array $entries, string $targetDir, int $offset, int $batchSize = 250): array
	{
		$files = $this->wire()->files;
		if (!is_dir($targetDir) && !$files->mkdir($targetDir, true) && !is_dir($targetDir)) {
			return [
				'copied' => 0,
				'nextOffset' => max(0, $offset),
				'done' => false,
				'errors' => ["Failed to create target directory: {$targetDir}"],
			];
		}

		$realTargetRoot = realpath($targetDir);
		if ($realTargetRoot === false) {
			return [
				'copied' => 0,
				'nextOffset' => max(0, $offset),
				'done' => false,
				'errors' => ["Failed to resolve target directory: {$targetDir}"],
			];
		}

		$targetRoot = rtrim($realTargetRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
		$total = count($entries);
		$slice = array_slice($entries, max(0, $offset), max(1, $batchSize));
		$copied = 0;
		$errors = [];

		foreach ($slice as $item) {
			$src = $item['src'];
			$destRel = ltrim(str_replace('\\', '/', $item['destRel']), '/');
			if ($destRel === '' || str_contains($destRel, '..') || str_contains($destRel, "\0")) {
				$errors[] = "Rejected unsafe relative path: {$destRel}";
				continue;
			}

			$destPath = $targetRoot . str_replace('/', DIRECTORY_SEPARATOR, $destRel);
			$destDir = dirname($destPath);
			if (!is_dir($destDir) && !$files->mkdir($destDir, true) && !is_dir($destDir)) {
				$errors[] = "Failed to create directory: {$destDir}";
				continue;
			}

			$realDestDir = realpath($destDir);
			if (
				$realDestDir === false
				|| ($realDestDir !== $realTargetRoot && !str_starts_with($realDestDir, $targetRoot))
			) {
				$errors[] = "Rejected out-of-bounds destination directory: {$destRel}";
				continue;
			}

			if (is_link($destPath)) {
				$errors[] = "Rejected symlink destination path: {$destRel}";
				continue;
			}

			if (!is_file($src) || is_link($src)) {
				continue;
			}

			if (!@copy($src, $destPath)) {
				$errors[] = "Failed to copy file: {$destRel}";
				continue;
			}
			$copied++;
		}

		$nextOffset = min($total, max(0, $offset) + count($slice));

		return [
			'copied' => $copied,
			'nextOffset' => $nextOffset,
			'done' => $nextOffset >= $total,
			'errors' => $errors,
		];
	}

	/**
	 * Build a ZIP archive from a fully assembled profile directory cleanly using `\ZipArchive`.
	 *
	 * @return array{ok: bool, zipFile: string, fileCount: int, bytes: int, error: string}
	 */
	public function archiveDirectoryToZip(string $profileDir, string $profileDirName, string $zipFilePath): array
	{
		if (!extension_loaded('zip')) {
			return [
				'ok' => false,
				'zipFile' => '',
				'fileCount' => 0,
				'bytes' => 0,
				'error' => 'PHP ZipArchive extension is not available.',
			];
		}

		$realProfileDir = realpath($profileDir);
		if ($realProfileDir === false || !is_dir($realProfileDir)) {
			return [
				'ok' => false,
				'zipFile' => '',
				'fileCount' => 0,
				'bytes' => 0,
				'error' => 'Profile directory does not exist for ZIP packaging.',
			];
		}

		$cleanProfileDirName = trim($profileDirName, '/\\');
		if ($cleanProfileDirName === '' || str_contains($cleanProfileDirName, '..') || preg_match('/^[A-Za-z0-9._-]+$/', $cleanProfileDirName) !== 1) {
			return [
				'ok' => false,
				'zipFile' => '',
				'fileCount' => 0,
				'bytes' => 0,
				'error' => 'Invalid profile archive directory name.',
			];
		}

		$tmpZip = $zipFilePath . '.tmp.' . bin2hex(random_bytes(4));
		$zip = new \ZipArchive();
		$opened = $zip->open($tmpZip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
		if ($opened !== true) {
			return [
				'ok' => false,
				'zipFile' => '',
				'fileCount' => 0,
				'bytes' => 0,
				'error' => 'Unable to open ZIP archive for writing (code ' . (string) $opened . ').',
			];
		}

		$baseLen = strlen($realProfileDir) + 1;
		$realPrefix = rtrim($realProfileDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
		$prefix = $cleanProfileDirName . '/';
		$count = 0;

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($realProfileDir, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::SELF_FIRST,
		);

		foreach ($iterator as $item) {
			/** @var \SplFileInfo $item */
			if ($item->isLink()) {
				continue;
			}
			$realItem = realpath($item->getPathname());
			if ($realItem === false || !str_starts_with($realItem, $realPrefix)) {
				continue;
			}
			$rel = str_replace('\\', '/', substr($realItem, $baseLen));
			if ($rel === '' || str_starts_with($rel, '.')) {
				continue;
			}
			// Internal exporter state files never ship inside the distributable ZIP
			if (in_array($rel, ['manifest.json', 'export-plan.json'], true)) {
				continue;
			}

			if ($item->isDir()) {
				$zip->addEmptyDir($prefix . rtrim($rel, '/') . '/');
			} elseif ($item->isFile()) {
				$zip->addFile($realItem, $prefix . $rel);
				$count++;
			}
		}

		$zip->close();

		if (!is_file($tmpZip)) {
			return [
				'ok' => false,
				'zipFile' => '',
				'fileCount' => 0,
				'bytes' => 0,
				'error' => 'ZIP archive creation produced no output file.',
			];
		}

		$files = $this->wire()->files;
		$zipDir = dirname($zipFilePath);
		if (is_file($zipFilePath) && !is_link($zipFilePath)) {
			$files->unlink($zipFilePath, $zipDir);
		}
		if (!@rename($tmpZip, $zipFilePath)) {
			$files->unlink($tmpZip, $zipDir);

			return [
				'ok' => false,
				'zipFile' => '',
				'fileCount' => 0,
				'bytes' => 0,
				'error' => 'Failed to move completed ZIP archive into place.',
			];
		}

		return [
			'ok' => true,
			'zipFile' => $zipFilePath,
			'fileCount' => $count,
			'bytes' => (int) (filesize($zipFilePath) ?: 0),
			'error' => '',
		];
	}

	/**
	 * Build `composer-requirements.json` summarizing root & included module composer requirements.
	 */
	public function compileComposerManifest(ExportPlan $plan, string $ownModuleDir = 'ProcessReactExportProfile'): string
	{
		$wire = $this->wire();
		$rootPath = rtrim((string) $wire->config->paths->root, '/\\');
		$siteModulesPath = rtrim((string) $wire->config->paths->siteModules, '/\\');

		$rootRequire = [];
		$rootComposer = $rootPath . '/composer.json';
		if (is_file($rootComposer) && !is_link($rootComposer)) {
			$decoded = json_decode((string) file_get_contents($rootComposer), true);
			if (is_array($decoded) && is_array($decoded['require'] ?? null)) {
				$rootRequire = $decoded['require'];
			}
		}

		$modulePackages = [];
		if (($plan->siteDirectories['modules'] ?? true) === true) {
			$defaultExcludedModules = array_values(array_unique(array_merge(PreflightAuditor::DEV_RECOMMENDED_EXCLUDES, [$ownModuleDir])));
			$entries = is_dir($siteModulesPath) ? scandir($siteModulesPath) : false;
			if (is_array($entries)) {
				sort($entries);
				foreach ($entries as $modDir) {
					if ($modDir === '.' || $modDir === '..' || str_starts_with($modDir, '.')) {
						continue;
					}
					if (in_array($modDir, $defaultExcludedModules, true) && !($plan->includedModules[$modDir] ?? false)) {
						continue;
					}
					if (array_key_exists($modDir, $plan->includedModules) && !$plan->includedModules[$modDir]) {
						continue;
					}
					$composerFile = $siteModulesPath . '/' . $modDir . '/composer.json';
					if (!is_file($composerFile) || is_link($composerFile)) {
						continue;
					}
					$decoded = json_decode((string) file_get_contents($composerFile), true);
					if (!is_array($decoded)) {
						continue;
					}
					$modulePackages[$modDir] = [
						'name' => (string) ($decoded['name'] ?? $modDir),
						'version' => (string) ($decoded['version'] ?? ''),
						'require' => is_array($decoded['require'] ?? null) ? $decoded['require'] : [],
						'suggest' => is_array($decoded['suggest'] ?? null) ? $decoded['suggest'] : [],
					];
				}
			}
		}

		$manifest = [
			'profile' => $plan->name,
			'version' => $plan->version,
			'generatedAt' => gmdate('c'),
			'phpVersion' => PHP_VERSION,
			'processwireVersion' => (string) $wire->config->version,
			'rootRequire' => $rootRequire,
			'modulePackages' => $modulePackages,
		];

		$encoded = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

		return is_string($encoded) ? $encoded . "\n" : "{}\n";
	}

	/**
	 * @param list<array{src: string, destRel: string, size: int}> $entries
	 * @param array<int|string, true> $validUuids
	 */
	private function collectContributorPrunedDirectory(
		string $rootDir,
		string $siteRelPrefix,
		string $destRelPrefix,
		string $sitePrefix,
		ExclusionMatcher $matcher,
		bool $pruneOrphanAssets,
		array $validUuids,
		array &$entries,
		int &$totalBytes,
		int &$prunedOrphanDirs,
		int &$skippedJunkCount,
	): void {
		$items = scandir($rootDir);
		if (!is_array($items)) {
			return;
		}
		sort($items);

		foreach ($items as $item) {
			if ($item === '.' || $item === '..' || str_starts_with($item, '.')) {
				continue;
			}
			$itemPath = $rootDir . DIRECTORY_SEPARATOR . $item;
			if (is_link($itemPath)) {
				continue;
			}
			if (is_file($itemPath)) {
				$siteRel = $siteRelPrefix . '/' . $item;
				if ($matcher->isExcluded($siteRel, false)) {
					$skippedJunkCount++;
					continue;
				}
				$realItem = realpath($itemPath);
				if ($realItem !== false && str_starts_with($realItem, $sitePrefix)) {
					$size = max(0, (int) (filesize($realItem) ?: 0));
					$entries[] = ['src' => $realItem, 'destRel' => $destRelPrefix . '/' . $item, 'size' => $size];
					$totalBytes += $size;
				}
				continue;
			}
			if (is_dir($itemPath)) {
				if ($pruneOrphanAssets && !isset($validUuids[strtolower($item)])) {
					$prunedOrphanDirs++;
					continue;
				}
				$this->collectDirectoryFiles(
					$itemPath,
					$siteRelPrefix . '/' . $item,
					$destRelPrefix . '/' . $item,
					$sitePrefix,
					$matcher,
					$entries,
					$totalBytes,
					$skippedJunkCount,
				);
			}
		}
	}

	/**
	 * @param list<array{src: string, destRel: string, size: int}> $entries
	 */
	private function collectDirectoryFiles(
		string $rootDir,
		string $siteRelPrefix,
		string $destRelPrefix,
		string $sitePrefix,
		ExclusionMatcher $matcher,
		array &$entries,
		int &$totalBytes,
		int &$skippedJunkCount,
	): void {
		$realDir = realpath($rootDir);
		if ($realDir === false || !str_starts_with($realDir, $sitePrefix)) {
			return;
		}
		$baseLen = strlen($realDir) + 1;

		$dirIterator = new \RecursiveDirectoryIterator($realDir, \FilesystemIterator::SKIP_DOTS);
		$filterIterator = new \RecursiveCallbackFilterIterator(
			$dirIterator,
			static function (\SplFileInfo $current) use ($baseLen, $siteRelPrefix, $matcher, &$skippedJunkCount): bool {
				if ($current->isLink()) {
					return false;
				}
				$subRel = str_replace('\\', '/', substr($current->getPathname(), $baseLen));
				$siteRel = $siteRelPrefix . '/' . $subRel;
				if ($matcher->isExcluded($siteRel, $current->isDir())) {
					$skippedJunkCount++;

					return false;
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
			$realFile = realpath($file->getPathname());
			if ($realFile === false || !str_starts_with($realFile, $sitePrefix)) {
				continue;
			}
			$subRel = str_replace('\\', '/', substr($realFile, $baseLen));
			$siteRel = $siteRelPrefix . '/' . $subRel;
			if ($matcher->isExcluded($siteRel, false)) {
				$skippedJunkCount++;
				continue;
			}
			$size = max(0, (int) (filesize($realFile) ?: 0));
			$entries[] = [
				'src' => $realFile,
				'destRel' => $destRelPrefix . '/' . $subRel,
				'size' => $size,
			];
			$totalBytes += $size;
		}
	}

	/**
	 * @return list<string>
	 */
	private function resolveStatusFileBasenames(ExportPlan $plan): array
	{
		$enabled = [];
		foreach (PreflightAuditor::resolveStatusFileCandidates($this->wire()->config) as $basename) {
			if (($plan->statusFiles[$basename] ?? true) === true) {
				$enabled[] = $basename;
			}
		}

		return $enabled;
	}
}
