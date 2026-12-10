<?php

declare(strict_types=1);

namespace Totoglu\ProcessReactExportProfile\Storage;

use ProcessWire\ProcessWire;
use ProcessWire\Wire;
use ProcessWire\WireFileTools;
use Totoglu\ProcessReactExportProfile\Engine\PreflightAuditor;
use Totoglu\ProcessReactExportProfile\Plan\ExportPlan;

/**
 * Manages multiple exported site profiles stored under `site/assets/backups/export-profile/`,
 * including metadata manifests, installer preview assets, and strict path-contained downloads/deletions.
 */
class ProfileRepository extends Wire
{
	private ?string $basePathOverride;

	public function __construct(?string $basePathOverride = null)
	{
		parent::__construct();
		$this->basePathOverride = $basePathOverride !== null ? rtrim($basePathOverride, '/\\') . '/' : null;
	}

	public function getBasePath(): string
	{
		if ($this->basePathOverride !== null) {
			return $this->basePathOverride;
		}

		return rtrim((string) $this->wire()->config->paths->assets, '/\\') . '/backups/export-profile/';
	}

	public function getJobsPath(): string
	{
		return $this->getBasePath() . '.jobs/';
	}

	public function getUploadsPath(): string
	{
		return $this->getBasePath() . '.uploads/';
	}

	public function getLocksPath(): string
	{
		return $this->getJobsPath() . '.locks/';
	}

	public function ensureDirectories(): bool
	{
		if ((bool) $this->wire()->config->demo) {
			return false;
		}
		$base = $this->getBasePath();
		$files = $this->wire()->files;
		foreach ([$base, $this->getJobsPath(), $this->getUploadsPath(), $this->getLocksPath()] as $dir) {
			if (!is_dir($dir) && !$files->mkdir($dir, true) && !is_dir($dir)) {
				return false;
			}
		}

		return is_writable($base);
	}

	/**
	 * Atomically write contents to `$path` via a sibling temporary file + `rename()`, rejecting symlinks.
	 */
	public static function writeFileAtomically(string $path, string $contents, ?WireFileTools $files = null): bool
	{
		if (is_link($path)) {
			return false;
		}
		if ($files === null) {
			$pw = ProcessWire::getCurrentInstance();
			if (!$pw instanceof ProcessWire) {
				return false;
			}
			$files = $pw->files;
		}
		$dir = dirname($path);
		if (!is_dir($dir) && !$files->mkdir($dir, true) && !is_dir($dir)) {
			return false;
		}

		$limitDir = realpath($dir) ?: $dir;
		$tmp = $limitDir . DIRECTORY_SEPARATOR . '.' . basename($path) . '.tmp.' . bin2hex(random_bytes(6));
		if (@file_put_contents($tmp, $contents, LOCK_EX) === false) {
			$files->unlink($tmp, $limitDir);

			return false;
		}
		@chmod($tmp, 0644);

		if (!@rename($tmp, $path)) {
			$files->unlink($tmp, $limitDir);

			return false;
		}

		return true;
	}

	/**
	 * Execute `$callback` while holding an exclusive `flock()` lock under `.jobs/.locks/`.
	 *
	 * @template TReturn
	 * @param callable(): TReturn $callback
	 * @return TReturn
	 */
	public function withLock(string $lockName, callable $callback): mixed
	{
		if ((bool) $this->wire()->config->demo) {
			throw new \RuntimeException('Profile mutations are disabled in demo mode.');
		}
		$this->ensureDirectories();
		$safe = preg_replace('/[^a-zA-Z0-9._-]/', '_', $lockName) ?? 'lock';
		if ($safe === '') {
			$safe = 'lock';
		}

		$lockPath = $this->getLocksPath() . $safe . '.lock';
		if (is_link($lockPath)) {
			throw new \RuntimeException('Refusing symlinked lock path: ' . $safe);
		}

		$fp = @fopen($lockPath, 'c+');
		if ($fp === false) {
			throw new \RuntimeException('Unable to open lock file: ' . $safe);
		}

		if (!@flock($fp, LOCK_EX)) {
			@fclose($fp);
			throw new \RuntimeException('Unable to acquire exclusive lock: ' . $safe);
		}

		try {
			return $callback();
		} finally {
			@flock($fp, LOCK_UN);
			@fclose($fp);
		}
	}

	/**
	 * Execute `$callback` under a per-profile-slug exclusive lock.
	 *
	 * @template TReturn
	 * @param callable(): TReturn $callback
	 * @return TReturn
	 */
	public function withSlugLock(string $slug, callable $callback): mixed
	{
		$clean = ExportPlan::normalizeProfileSlug($slug);

		return $this->withLock('slug-' . ($clean !== '' ? $clean : 'default'), $callback);
	}

	/**
	 * Execute `$callback` under a per-job exclusive lock.
	 *
	 * @template TReturn
	 * @param callable(): TReturn $callback
	 * @return TReturn
	 */
	public function withJobLock(string $jobId, callable $callback): mixed
	{
		return $this->withLock('job-' . $jobId, $callback);
	}

	/**
	 * List all exported profiles (directory and/or ZIP) sorted newest first.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function listProfiles(): array
	{
		$base = $this->getBasePath();
		if (!is_dir($base) || is_link($base)) {
			return [];
		}

		$entries = scandir($base);
		if (!is_array($entries)) {
			return [];
		}

		$slugs = [];
		foreach ($entries as $entry) {
			if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
				continue;
			}
			$full = $base . $entry;
			if (is_link($full)) {
				continue;
			}
			if (is_dir($full) && str_starts_with($entry, 'site-')) {
				$slug = ExportPlan::normalizeProfileSlug($entry);
				if ($slug !== '') {
					$slugs[$slug] = true;
				}
			} elseif (is_file($full) && str_starts_with($entry, 'site-') && str_ends_with($entry, '.zip')) {
				$slug = ExportPlan::normalizeProfileSlug(substr($entry, 0, -4));
				if ($slug !== '') {
					$slugs[$slug] = true;
				}
			}
		}

		$profiles = [];
		foreach (array_keys($slugs) as $slug) {
			$item = $this->getProfileSummary($slug);
			if ($item !== null) {
				$profiles[] = $item;
			}
		}

		usort($profiles, static fn(array $a, array $b): int => ((int) $b['updatedTimestamp']) <=> ((int) $a['updatedTimestamp']));

		return $profiles;
	}

	/**
	 * Return full summary metadata for a single profile slug.
	 *
	 * @return array<string, mixed>|null
	 */
	public function getProfileSummary(string $slug, bool $includeSizes = true): ?array
	{
		$cleanSlug = ExportPlan::normalizeProfileSlug($slug);
		if ($cleanSlug === '') {
			return null;
		}

		$base = $this->getBasePath();
		$dirName = 'site-' . $cleanSlug;
		$dirPath = $base . $dirName;
		$zipPath = $base . $dirName . '.zip';
		$hasDir = is_dir($dirPath) && !is_link($dirPath);
		$hasZip = is_file($zipPath) && !is_link($zipPath);

		if (!$hasDir && !$hasZip) {
			return null;
		}

		$manifest = $this->readManifest($cleanSlug);
		$plan = $this->readSavedPlan($cleanSlug);
		$info = $this->readInfoMetadata($cleanSlug, $manifest, $plan);

		$manifestDirBytes = is_array($manifest) && isset($manifest['directoryBytes']) && is_int($manifest['directoryBytes']) && $manifest['directoryBytes'] >= 0
			? $manifest['directoryBytes']
			: null;
		$dirBytes = !$hasDir
			? 0
			: ($manifestDirBytes !== null ? $manifestDirBytes : ($includeSizes ? $this->calculateDirectoryBytes($dirPath) : 0));
		$zipBytes = $hasZip ? (int) (filesize($zipPath) ?: 0) : 0;
		$totalBytes = $dirBytes + $zipBytes;

		$updatedTs = max(
			$hasDir ? (int) (@filemtime($dirPath) ?: 0) : 0,
			$hasZip ? (int) (@filemtime($zipPath) ?: 0) : 0,
		);

		$verification = is_array($manifest['verification'] ?? null) ? $manifest['verification'] : null;
		$verificationStatus = is_array($verification) ? (string) ($verification['status'] ?? 'unverified') : 'unverified';

		$screenshotFile = $this->resolveScreenshotPath($cleanSlug);

		return [
			'slug' => $cleanSlug,
			'dirName' => $dirName,
			'title' => (string) $info['title'],
			'summary' => (string) $info['summary'],
			'version' => (string) ($manifest['version'] ?? ($plan['version'] ?? '1.0.0')),
			'hasDirectory' => $hasDir,
			'hasZip' => $hasZip,
			'hasManifest' => $manifest !== null && empty($manifest['synthesizedManifest']),
			'hasScreenshot' => $screenshotFile !== null,
			'screenshotFilename' => $screenshotFile !== null ? basename($screenshotFile) : '',
			'directoryBytes' => $dirBytes,
			'directoryFormatted' => PreflightAuditor::formatBytes($dirBytes),
			'zipBytes' => $zipBytes,
			'zipFormatted' => PreflightAuditor::formatBytes($zipBytes),
			'totalBytes' => $totalBytes,
			'totalFormatted' => PreflightAuditor::formatBytes($totalBytes),
			'fileCount' => (int) ($manifest['fileCount'] ?? 0),
			'updatedTimestamp' => $updatedTs,
			'updatedAt' => $updatedTs > 0 ? gmdate('Y-m-d H:i:s', $updatedTs) . ' UTC' : '',
			'verificationStatus' => $verificationStatus,
			'verification' => $verification,
			'checksums' => is_array($manifest['checksums'] ?? null) ? $manifest['checksums'] : [],
			'containsUsers' => $manifest === null
				|| !array_key_exists('containsUsers', $manifest)
				|| (bool) $manifest['containsUsers'],
			'containsUnredactedSecrets' => $manifest === null
				|| !array_key_exists('containsUnredactedSecrets', $manifest)
				|| (bool) $manifest['containsUnredactedSecrets'],
			'packagingMode' => (string) ($manifest['packagingMode'] ?? ($plan['packagingMode'] ?? ExportPlan::MODE_SLIM)),
			'canQuickUpdate' => $plan !== null,
			'plan' => $plan,
		];
	}

	/**
	 * Persist manifest and plan metadata for a completed export.
	 *
	 * @param array<string, mixed> $manifest
	 * @param array<string, mixed> $planArray
	 */
	public function writeMetadata(string $slug, array $manifest, array $planArray, bool $hasDirectory): void
	{
		if ((bool) $this->wire()->config->demo) {
			return;
		}
		$cleanSlug = ExportPlan::normalizeProfileSlug($slug);
		if ($cleanSlug === '') {
			return;
		}
		$base = $this->getBasePath();
		$dirName = 'site-' . $cleanSlug;

		$manifestJson = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		$planJson = json_encode($planArray, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

		$files = $this->wire()->files;
		if ($hasDirectory && is_dir($base . $dirName)) {
			if (is_string($manifestJson)) {
				self::writeFileAtomically($base . $dirName . '/manifest.json', $manifestJson . "\n", $files);
			}
			if (is_string($planJson)) {
				self::writeFileAtomically($base . $dirName . '/export-plan.json', $planJson . "\n", $files);
			}
		}

		// Also persist sidecar metadata so ZIP-only profiles retain verification, preview & quick-update capabilities
		$sidecar = [
			'manifest' => $manifest,
			'plan' => $planArray,
		];
		$sidecarJson = json_encode($sidecar, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		if (is_string($sidecarJson)) {
			self::writeFileAtomically($base . '.' . $dirName . '.meta.json', $sidecarJson . "\n", $files);
		}
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function readManifest(string $slug): ?array
	{
		$cleanSlug = ExportPlan::normalizeProfileSlug($slug);
		if ($cleanSlug === '') {
			return null;
		}
		$base = $this->getBasePath();
		$dirName = 'site-' . $cleanSlug;

		$dirManifest = $base . $dirName . '/manifest.json';
		if (is_file($dirManifest) && !is_link($dirManifest)) {
			$decoded = json_decode((string) file_get_contents($dirManifest), true);
			if (is_array($decoded)) {
				return $decoded;
			}
		}

		$sidecarPath = $base . '.' . $dirName . '.meta.json';
		if (is_file($sidecarPath) && !is_link($sidecarPath)) {
			$decoded = json_decode((string) file_get_contents($sidecarPath), true);
			if (is_array($decoded) && is_array($decoded['manifest'] ?? null)) {
				return $decoded['manifest'];
			}
		}

		return null;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function readSavedPlan(string $slug): ?array
	{
		$cleanSlug = ExportPlan::normalizeProfileSlug($slug);
		if ($cleanSlug === '') {
			return null;
		}
		$base = $this->getBasePath();
		$dirName = 'site-' . $cleanSlug;

		$dirPlan = $base . $dirName . '/export-plan.json';
		if (is_file($dirPlan) && !is_link($dirPlan)) {
			$decoded = json_decode((string) file_get_contents($dirPlan), true);
			if (is_array($decoded)) {
				return $decoded;
			}
		}

		$sidecarPath = $base . '.' . $dirName . '.meta.json';
		if (is_file($sidecarPath) && !is_link($sidecarPath)) {
			$decoded = json_decode((string) file_get_contents($sidecarPath), true);
			if (is_array($decoded) && is_array($decoded['plan'] ?? null)) {
				return $decoded['plan'];
			}
		}

		return null;
	}

	/**
	 * Resolve a strictly contained ZIP file path for download (`realpath()` + symlink check).
	 */
	public function resolveZipDownloadPath(string $slug): ?string
	{
		$cleanSlug = ExportPlan::normalizeProfileSlug($slug);
		if ($cleanSlug === '') {
			return null;
		}

		return $this->resolveContainedFile('site-' . $cleanSlug . '.zip');
	}

	/**
	 * Resolve a strictly contained profile directory path.
	 */
	public function resolveProfileDirPath(string $slug): ?string
	{
		$cleanSlug = ExportPlan::normalizeProfileSlug($slug);
		if ($cleanSlug === '') {
			return null;
		}

		$realBase = realpath($this->getBasePath());
		if ($realBase === false) {
			return null;
		}
		$candidate = $realBase . DIRECTORY_SEPARATOR . 'site-' . $cleanSlug;
		if (!is_dir($candidate) || is_link($candidate)) {
			return null;
		}
		$realDir = realpath($candidate);
		$prefix = rtrim($realBase, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
		if ($realDir === false || !str_starts_with($realDir, $prefix)) {
			return null;
		}

		return $realDir;
	}

	/**
	 * Resolve an exported profile's screenshot image path safely (from profile dir or sidecar preview).
	 */
	public function resolveScreenshotPath(string $slug): ?string
	{
		$cleanSlug = ExportPlan::normalizeProfileSlug($slug);
		if ($cleanSlug === '') {
			return null;
		}

		$dirName = 'site-' . $cleanSlug;
		$allowedExts = ['png', 'jpg', 'jpeg', 'webp', 'gif'];

		foreach ($allowedExts as $ext) {
			$inDir = $this->resolveContainedFile($dirName . '/install/screenshot.' . $ext);
			if ($inDir !== null) {
				return $inDir;
			}
		}

		// Also check custom filename referenced in install/info.php
		$dirPath = $this->resolveProfileDirPath($cleanSlug);
		if ($dirPath !== null) {
			foreach ($allowedExts as $ext) {
				$matches = glob($dirPath . '/install/*.' . $ext) ?: [];
				foreach ($matches as $match) {
					$rel = $dirName . '/install/' . basename($match);
					$contained = $this->resolveContainedFile($rel);
					if ($contained !== null) {
						return $contained;
					}
				}
			}
		}

		// Sidecar preview for ZIP-only profiles
		foreach ($allowedExts as $ext) {
			$sidecarImg = $this->resolveContainedFile('.' . $dirName . '.preview.' . $ext);
			if ($sidecarImg !== null) {
				return $sidecarImg;
			}
		}

		return null;
	}

	/**
	 * Copy a profile screenshot into sidecar preview storage for ZIP-only profiles.
	 */
	public function saveSidecarPreview(string $slug, string $sourceImagePath): void
	{
		if ((bool) $this->wire()->config->demo) {
			return;
		}
		$cleanSlug = ExportPlan::normalizeProfileSlug($slug);
		if ($cleanSlug === '' || !is_file($sourceImagePath) || is_link($sourceImagePath)) {
			return;
		}

		$ext = strtolower(pathinfo($sourceImagePath, PATHINFO_EXTENSION));
		if (!in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'gif'], true)) {
			return;
		}

		$base = $this->getBasePath();
		$files = $this->wire()->files;
		foreach (['png', 'jpg', 'jpeg', 'webp', 'gif'] as $oldExt) {
			$old = $base . '.site-' . $cleanSlug . '.preview.' . $oldExt;
			if (is_file($old) && !is_link($old)) {
				$files->unlink($old, $base);
			}
		}

		@copy($sourceImagePath, $base . '.site-' . $cleanSlug . '.preview.' . $ext);
	}

	/**
	 * Delete a single exported profile (directory, ZIP, and sidecars) with strict path containment.
	 */
	public function deleteProfile(string $slug): bool
	{
		if ((bool) $this->wire()->config->demo) {
			return false;
		}
		$cleanSlug = ExportPlan::normalizeProfileSlug($slug);
		if ($cleanSlug === '') {
			return false;
		}

		return $this->withSlugLock($cleanSlug, function () use ($cleanSlug): bool {
			$deletedAny = false;
			$dirName = 'site-' . $cleanSlug;
			$base = $this->getBasePath();
			$realBase = realpath($base) ?: $base;
			$basePrefix = rtrim($realBase, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
			$files = $this->wire()->files;

			$dirPath = $this->resolveProfileDirPath($cleanSlug);
			if ($dirPath !== null && $this->recursiveRemoveDir($dirPath)) {
				$deletedAny = true;
			}

			$zipPath = $this->resolveZipDownloadPath($cleanSlug);
			if ($zipPath !== null && $files->unlink($zipPath, $realBase)) {
				$deletedAny = true;
			}

			$metaPath = $this->resolveContainedFile('.' . $dirName . '.meta.json');
			if ($metaPath !== null) {
				$files->unlink($metaPath, $realBase);
			}

			foreach (['png', 'jpg', 'jpeg', 'webp', 'gif'] as $ext) {
				$preview = $this->resolveContainedFile('.' . $dirName . '.preview.' . $ext);
				if ($preview !== null) {
					$files->unlink($preview, $realBase);
				}
			}

			// Clean leftover tmp zips
			foreach (glob($base . $dirName . '.zip.tmp.*') ?: [] as $tmpFile) {
				if (is_file($tmpFile) && !is_link($tmpFile)) {
					$realTmp = realpath($tmpFile);
					if ($realTmp !== false && str_starts_with($realTmp, $basePrefix)) {
						$files->unlink($realTmp, $realBase);
					}
				}
			}

			return $deletedAny;
		});
	}

	/**
	 * Validate and resolve an uploaded or existing screenshot inside `.uploads/`.
	 */
	public function resolveUploadedScreenshot(string $filename): ?string
	{
		$clean = basename(trim($filename));
		if ($clean === '' || str_starts_with($clean, '.') || str_contains($clean, '..') || str_contains($clean, "\0")) {
			return null;
		}
		if (preg_match('/^[a-zA-Z0-9._-]+$/', $clean) !== 1) {
			return null;
		}
		$ext = strtolower((string) pathinfo($clean, PATHINFO_EXTENSION));
		if (!in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'gif'], true)) {
			return null;
		}

		return $this->resolveContainedFile('.uploads/' . $clean);
	}

	/**
	 * Remove stale chunk job manifests, staging directories, unlocked per-job lock files, and uploaded screenshots older than TTL.
	 */
	public function pruneStaleArtifacts(int $ttlSeconds = 86400): int
	{
		if ((bool) $this->wire()->config->demo) {
			return 0;
		}
		$realBase = realpath($this->getBasePath());
		if ($realBase === false || is_link($this->getBasePath())) {
			return 0;
		}
		$basePrefix = rtrim($realBase, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
		$cutoff = time() - max(60, $ttlSeconds);
		$pruned = 0;
		$files = $this->wire()->files;

		$jobsDir = $this->getJobsPath();
		$realJobs = is_dir($jobsDir) && !is_link($jobsDir) ? realpath($jobsDir) : false;
		if ($realJobs !== false && str_starts_with($realJobs, $basePrefix)) {
			$jobsPrefix = rtrim($realJobs, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
			foreach (scandir($realJobs) ?: [] as $entry) {
				if ($entry === '.' || $entry === '..') {
					continue;
				}
				$candidate = $jobsPrefix . $entry;
				if (is_link($candidate)) {
					continue;
				}
				$mtime = (int) (@filemtime($candidate) ?: 0);
				if ($mtime <= 0 || $mtime >= $cutoff) {
					continue;
				}
				if (is_file($candidate) && str_ends_with($entry, '.json') && $files->unlink($candidate, $realJobs)) {
					$pruned++;
				} elseif (is_dir($candidate) && str_starts_with($entry, 'stage-') && $this->recursiveRemoveDir($candidate)) {
					$pruned++;
				}
			}
		}

		$uploadsDir = $this->getUploadsPath();
		$realUploads = is_dir($uploadsDir) && !is_link($uploadsDir) ? realpath($uploadsDir) : false;
		if ($realUploads !== false && str_starts_with($realUploads, $basePrefix)) {
			$uploadsPrefix = rtrim($realUploads, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
			foreach (scandir($realUploads) ?: [] as $entry) {
				if (!str_starts_with($entry, 'shot_')) {
					continue;
				}
				$candidate = $uploadsPrefix . $entry;
				if (!is_file($candidate) || is_link($candidate)) {
					continue;
				}
				$mtime = (int) (@filemtime($candidate) ?: 0);
				if ($mtime > 0 && $mtime < $cutoff && $files->unlink($candidate, $realUploads)) {
					$pruned++;
				}
			}
		}

		$locksDir = $this->getLocksPath();
		$realLocks = is_dir($locksDir) && !is_link($locksDir) ? realpath($locksDir) : false;
		if ($realLocks !== false && str_starts_with($realLocks, $basePrefix)) {
			$locksPrefix = rtrim($realLocks, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
			foreach (scandir($realLocks) ?: [] as $entry) {
				if (!str_starts_with($entry, 'job-') || !str_ends_with($entry, '.lock')) {
					continue;
				}
				$candidate = $locksPrefix . $entry;
				if (!is_file($candidate) || is_link($candidate)) {
					continue;
				}
				$realCandidate = realpath($candidate);
				if ($realCandidate === false || !str_starts_with($realCandidate, $locksPrefix)) {
					continue;
				}
				$mtime = (int) (@filemtime($realCandidate) ?: 0);
				if ($mtime <= 0 || $mtime >= $cutoff) {
					continue;
				}
				$fp = @fopen($realCandidate, 'c+');
				if ($fp === false) {
					continue;
				}
				try {
					if (@flock($fp, LOCK_EX | LOCK_NB)) {
						try {
							if ($files->unlink($realCandidate, $realLocks)) {
								$pruned++;
							}
						} finally {
							@flock($fp, LOCK_UN);
						}
					}
				} finally {
					@fclose($fp);
				}
			}
		}

		return $pruned;
	}

	public function recursiveRemoveDir(string $dir): bool
	{
		if ((bool) $this->wire()->config->demo) {
			return false;
		}
		if (!is_dir($dir) || is_link($dir)) {
			return false;
		}
		$realDir = realpath($dir);
		$realBase = realpath($this->getBasePath());
		if ($realDir === false || $realBase === false) {
			return false;
		}
		$basePrefix = rtrim($realBase, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
		if (!str_starts_with($realDir, $basePrefix) && $realDir !== $realBase) {
			return false;
		}

		$files = $this->wire()->files;
		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($realDir, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST,
		);
		foreach ($items as $item) {
			/** @var \SplFileInfo $item */
			if ($item->isLink() || $item->isFile()) {
				$files->unlink($item->getPathname(), $realDir);
			} elseif ($item->isDir()) {
				$files->rmdir($item->getPathname(), false, ['limitPath' => $realDir]);
			}
		}

		$limitRoot = $realDir === $realBase ? dirname($realBase) : $realBase;

		return $files->rmdir($realDir, false, ['limitPath' => $limitRoot]);
	}

	private function resolveContainedFile(string $relativePath): ?string
	{
		$cleanRel = ltrim(str_replace('\\', '/', $relativePath), '/');
		if ($cleanRel === '' || str_contains($cleanRel, '..') || str_contains($cleanRel, "\0")) {
			return null;
		}

		$realBase = realpath($this->getBasePath());
		if ($realBase === false) {
			return null;
		}
		$prefix = rtrim($realBase, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
		$candidate = $realBase . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $cleanRel);
		if (!is_file($candidate) || is_link($candidate)) {
			return null;
		}
		$realFile = realpath($candidate);
		if ($realFile === false || !str_starts_with($realFile, $prefix)) {
			return null;
		}

		return $realFile;
	}

	/**
	 * @param array<string, mixed>|null $manifest
	 * @param array<string, mixed>|null $plan
	 * @return array{title: string, summary: string}
	 */
	private function readInfoMetadata(string $slug, ?array $manifest, ?array $plan): array
	{
		$title = is_string($manifest['title'] ?? null) && $manifest['title'] !== ''
			? $manifest['title']
			: (is_string($plan['title'] ?? null) && $plan['title'] !== '' ? $plan['title'] : ucwords(str_replace('-', ' ', $slug)));
		$summary = is_string($manifest['summary'] ?? null)
			? $manifest['summary']
			: (is_string($plan['summary'] ?? null) ? $plan['summary'] : '');

		return [
			'title' => $title,
			'summary' => $summary,
		];
	}

	private function calculateDirectoryBytes(string $dir): int
	{
		$total = 0;
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::LEAVES_ONLY,
		);
		foreach ($iterator as $item) {
			/** @var \SplFileInfo $item */
			if ($item->isFile() && !$item->isLink()) {
				$total += max(0, (int) $item->getSize());
			}
		}

		return $total;
	}
}
