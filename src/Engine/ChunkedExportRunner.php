<?php

declare(strict_types=1);

namespace Totoglu\ProcessReactExportProfile\Engine;

use ProcessWire\Wire;
use Totoglu\ProcessReactExportProfile\Contributor\MergedContributorRules;
use Totoglu\ProcessReactExportProfile\Plan\ExportPlan;
use Totoglu\ProcessReactExportProfile\Storage\ProfileRepository;

/**
 * Resumable 6-step profile export orchestrator supporting both chunked HTTP stepping
 * (preventing PHP-FPM/Nginx timeouts on large sites) and single-pass execution (CLI & Queue).
 */
class ChunkedExportRunner extends Wire
{
	public const int DEFAULT_BATCH_SIZE = 250;

	/** @var list<string> */
	public const array STEPS = [
		'preflight',
		'config',
		'database',
		'files',
		'finish',
		'archive_verify',
	];

	public function __construct(
		private readonly ProfileRepository $repository = new ProfileRepository(),
		private readonly ConfigCompiler $configCompiler = new ConfigCompiler(),
		private readonly DatabaseExporter $databaseExporter = new DatabaseExporter(),
		private readonly FileArchiver $fileArchiver = new FileArchiver(),
		private readonly FinishScriptGenerator $finishGenerator = new FinishScriptGenerator(),
		private readonly ProfileVerifier $verifier = new ProfileVerifier(),
		private readonly SecretScanner $secretScanner = new SecretScanner(),
	) {
		parent::__construct();
	}

	/**
	 * Initialize a new chunked export job on disk and return its initial state.
	 *
	 * @return array<string, mixed>
	 */
	public function startJob(
		ExportPlan $plan,
		MergedContributorRules $rules,
		bool $allowCustomFinishPhp = false,
		string $ownModuleDir = 'ProcessReactExportProfile',
		int $actorId = 0,
	): array {
		if ((bool) $this->wire()->config->demo) {
			throw new \RuntimeException('Profile exports are disabled in demo mode.');
		}
		$this->wireDependencies();

		if (!$this->repository->ensureDirectories()) {
			throw new \RuntimeException('Export backup directory is not writable: ' . $this->repository->getBasePath());
		}

		$this->repository->pruneStaleArtifacts();

		$errors = $plan->validate();
		if ($errors !== []) {
			throw new \InvalidArgumentException(implode(' ', $errors));
		}

		$jobId = bin2hex(random_bytes(12));
		$dirName = $plan->profileDirectoryName();
		$stagingDir = $this->repository->getJobsPath() . 'stage-' . $jobId . '/';

		if (!$this->wire()->files->mkdir($stagingDir . 'install/files', true) && !is_dir($stagingDir . 'install/files')) {
			throw new \RuntimeException('Failed to create staging directory.');
		}

		$state = [
			'jobId' => $jobId,
			'actorId' => $actorId,
			'status' => 'running',
			'stepIndex' => 0,
			'currentStep' => self::STEPS[0],
			'percent' => 5,
			'slug' => ExportPlan::normalizeProfileSlug($plan->name),
			'dirName' => $dirName,
			'stagingDir' => $stagingDir,
			'ownModuleDir' => $ownModuleDir,
			'allowCustomFinishPhp' => $allowCustomFinishPhp,
			'plan' => $plan->toArray(),
			'manifestEntries' => [],
			'fileOffset' => 0,
			'totalFiles' => 0,
			'totalBytes' => 0,
			'prunedOrphanDirs' => 0,
			'skippedJunkCount' => 0,
			'scrubbedTables' => [],
			'filteredTables' => [],
			'screenshotFilename' => '',
			'logs' => ['Initialized export job ' . $jobId . ' for ' . $dirName . '.'],
			'verification' => null,
			'profile' => null,
			'error' => '',
			'createdAt' => gmdate('c'),
		];

		$this->saveJobState($jobId, $state);

		return $this->publicJobState($state);
	}

	/**
	 * Advance a chunked export job by one step (or one file-copy batch).
	 *
	 * @return array<string, mixed>
	 */
	public function runStep(string $jobId, MergedContributorRules $rules, int $batchSize = self::DEFAULT_BATCH_SIZE): array
	{
		if ((bool) $this->wire()->config->demo) {
			throw new \RuntimeException('Profile exports are disabled in demo mode.');
		}
		if (preg_match('/^[a-f0-9]{16,32}$/', $jobId) !== 1) {
			throw new \RuntimeException('Invalid export job ID.');
		}

		$this->wireDependencies();

		return $this->repository->withJobLock($jobId, function () use ($jobId, $rules, $batchSize): array {
			$state = $this->loadJobState($jobId);
			if ($state === null) {
				throw new \RuntimeException('Export job not found or expired: ' . $jobId);
			}

			if ($state['status'] === 'completed' || $state['status'] === 'failed') {
				return $this->publicJobState($state);
			}

			$plan = ExportPlan::fromArray(is_array($state['plan'] ?? null) ? $state['plan'] : []);
			$rawStagingDir = (string) ($state['stagingDir'] ?? '');
			$ownModuleDir = (string) ($state['ownModuleDir'] ?? 'ProcessReactExportProfile');
			$step = (string) $state['currentStep'];

			try {
				$stagingDir = $this->assertValidStagingDir($rawStagingDir);

				switch ($step) {
					case 'preflight':
						$state = $this->executePreflightStep($state, $plan, $rules, $stagingDir, $ownModuleDir);
						break;

					case 'config':
						$state = $this->executeConfigStep($state, $plan, $stagingDir, $ownModuleDir);
						break;

					case 'database':
						$state = $this->executeDatabaseStep($state, $plan, $rules, $stagingDir, $ownModuleDir);
						break;

					case 'files':
						$state = $this->executeFilesStep($state, $stagingDir, $batchSize);
						break;

					case 'finish':
						$state = $this->executeFinishStep($state, $plan, $rules, $stagingDir);
						break;

					case 'archive_verify':
						$state = $this->executeArchiveVerifyStep($state, $plan, $rules, $stagingDir);
						break;

					default:
						throw new \RuntimeException('Unknown export job step: ' . $step);
				}
			} catch (\Throwable $e) {
				$state['status'] = 'failed';
				$state['error'] = $e->getMessage();
				$state['logs'][] = 'ERROR: ' . $e->getMessage();
				$this->saveJobState($jobId, $state);
				$this->cleanupStagingDir($rawStagingDir);

				return $this->publicJobState($state);
			}

			$this->saveJobState($jobId, $state);

			return $this->publicJobState($state);
		});
	}

	/**
	 * Execute all steps synchronously (used by CLI commands and background Queue jobs).
	 *
	 * @return array<string, mixed>
	 */
	public function runAll(
		ExportPlan $plan,
		MergedContributorRules $rules,
		bool $allowCustomFinishPhp = false,
		string $ownModuleDir = 'ProcessReactExportProfile',
		int $maxSteps = 500,
	): array {
		$initial = $this->startJob($plan, $rules, $allowCustomFinishPhp, $ownModuleDir);
		$jobId = (string) $initial['jobId'];
		$state = $initial;
		$limit = max(1, $maxSteps);

		$guard = 0;
		while (($state['status'] ?? '') === 'running' && $guard < $limit) {
			$state = $this->runStep($jobId, $rules, 1000);
			$guard++;
		}

		if (($state['status'] ?? '') === 'running') {
			$state = $this->failJobOnGuardLimit(
				$jobId,
				sprintf('Export aborted after exceeding maximum step limit (%d).', $limit),
			);
		}

		return $state;
	}

	/**
	 * Fetch current status of a job (useful for queued job polling).
	 *
	 * @return array<string, mixed>|null
	 */
	public function getJobStatus(string $jobId): ?array
	{
		$state = $this->loadJobState($jobId);

		return $state !== null ? $this->publicJobState($state) : null;
	}

	/**
	 * Return the ProcessWire user ID that initiated the export job, or null if not found.
	 */
	public function getJobActorId(string $jobId): ?int
	{
		$state = $this->loadJobState($jobId);
		if ($state === null) {
			return null;
		}

		return (int) ($state['actorId'] ?? 0);
	}

	/**
	 * @param array<string, mixed> $state
	 * @return array<string, mixed>
	 */
	private function executePreflightStep(
		array $state,
		ExportPlan $plan,
		MergedContributorRules $rules,
		string $stagingDir,
		string $ownModuleDir,
	): array {
		$manifestData = $this->fileArchiver->buildManifest($plan, $rules, $ownModuleDir);
		$state['manifestEntries'] = $manifestData['entries'];
		$state['totalFiles'] = count($manifestData['entries']);
		$state['totalBytes'] = $manifestData['totalBytes'];
		$state['prunedOrphanDirs'] = $manifestData['prunedOrphanDirs'];
		$state['skippedJunkCount'] = $manifestData['skippedJunkCount'];

		// Handle optional installer screenshot (from new upload or preserved from existing profile)
		$screenshotFilename = '';
		$slug = (string) $state['slug'];
		$srcScreenshot = null;

		if ($plan->screenshotPath !== '') {
			$uploaded = $this->repository->resolveUploadedScreenshot($plan->screenshotPath);
			if ($uploaded !== null) {
				$srcScreenshot = $uploaded;
			}
		} elseif ($plan->preserveExistingScreenshot) {
			$existing = $this->repository->resolveScreenshotPath($slug);
			if ($existing !== null) {
				$srcScreenshot = $existing;
			}
		}

		if ($srcScreenshot !== null && is_file($srcScreenshot) && !is_link($srcScreenshot)) {
			$ext = strtolower(pathinfo($srcScreenshot, PATHINFO_EXTENSION));
			if (in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'gif'], true)) {
				$screenshotFilename = 'screenshot.' . $ext;
				@copy($srcScreenshot, $stagingDir . 'install/' . $screenshotFilename);
			}
		}

		$state['screenshotFilename'] = $screenshotFilename;

		$infoContent = $this->configCompiler->compileInfoPhp($plan->title, $plan->summary, $screenshotFilename);
		file_put_contents($stagingDir . 'install/info.php', $infoContent);

		$assetsIndexStub = dirname(__DIR__, 2) . '/stubs/assets-index.php.stub';
		if (is_file($assetsIndexStub)) {
			$this->wire()->files->mkdir($stagingDir . 'assets', true);
			@copy($assetsIndexStub, $stagingDir . 'assets/index.php');
		}

		$state['logs'][] = sprintf(
			'Pre-flight complete: %d file(s) queued (%s), %d dev artifact(s) skipped, %d orphan dir(s) pruned.',
			$state['totalFiles'],
			PreflightAuditor::formatBytes((int) $state['totalBytes']),
			$state['skippedJunkCount'],
			$state['prunedOrphanDirs'],
		);
		$state['stepIndex'] = 1;
		$state['currentStep'] = self::STEPS[1];
		$state['percent'] = 15;

		return $state;
	}

	/**
	 * @param array<string, mixed> $state
	 * @return array<string, mixed>
	 */
	private function executeConfigStep(array $state, ExportPlan $plan, string $stagingDir, string $ownModuleDir): array
	{
		$configContent = $this->configCompiler->compileSiteConfig(
			$plan->configProperties,
			$plan->extras,
			null,
			null,
			$plan->scrubSecrets,
			$plan->secretKeepAllowlist,
		);
		file_put_contents($stagingDir . 'config.php', $configContent);

		if ($plan->includeConfigDevExample) {
			file_put_contents($stagingDir . 'config-dev.php.example', $this->configCompiler->compileConfigDevExample());
		}

		if ($plan->includeComposerManifest) {
			file_put_contents($stagingDir . 'composer-requirements.json', $this->fileArchiver->compileComposerManifest($plan, $ownModuleDir));
		}

		$state['logs'][] = sprintf(
			'Compiled site/config.php (%d override property/properties)%s%s.',
			count($plan->configProperties),
			$plan->includeConfigDevExample ? ' + config-dev.php.example' : '',
			$plan->includeComposerManifest ? ' + composer-requirements.json' : '',
		);
		$state['stepIndex'] = 2;
		$state['currentStep'] = self::STEPS[2];
		$state['percent'] = 30;

		return $state;
	}

	/**
	 * @param array<string, mixed> $state
	 * @return array<string, mixed>
	 */
	private function executeDatabaseStep(
		array $state,
		ExportPlan $plan,
		MergedContributorRules $rules,
		string $stagingDir,
		string $ownModuleDir,
	): array {
		$dbResult = $this->databaseExporter->export($stagingDir . 'install/', $plan, $rules, $ownModuleDir);
		if ($dbResult['file'] === '' || $dbResult['errors'] !== []) {
			$errMsg = $dbResult['errors'] !== [] ? implode(' | ', $dbResult['errors']) : 'SQL dump failed.';
			throw new \RuntimeException($errMsg);
		}

		$state['scrubbedTables'] = $dbResult['scrubbedTables'];
		$state['filteredTables'] = $dbResult['filteredTables'];

		$state['logs'][] = sprintf(
			'Database exported to install/install.sql (%s). Scrubbed tables: %s.',
			PreflightAuditor::formatBytes($dbResult['bytes']),
			$dbResult['scrubbedTables'] !== [] ? implode(', ', $dbResult['scrubbedTables']) : 'none',
		);
		$state['stepIndex'] = 3;
		$state['currentStep'] = self::STEPS[3];
		$state['percent'] = 45;

		return $state;
	}

	/**
	 * @param array<string, mixed> $state
	 * @return array<string, mixed>
	 */
	private function executeFilesStep(array $state, string $stagingDir, int $batchSize): array
	{
		/** @var list<array{src: string, destRel: string, size: int}> $entries */
		$entries = is_array($state['manifestEntries'] ?? null) ? $state['manifestEntries'] : [];
		$offset = (int) ($state['fileOffset'] ?? 0);
		$total = count($entries);

		$chunk = $this->fileArchiver->copyChunk($entries, $stagingDir, $offset, $batchSize);
		if ($chunk['errors'] !== []) {
			throw new \RuntimeException(implode(' | ', array_slice($chunk['errors'], 0, 3)));
		}

		$state['fileOffset'] = $chunk['nextOffset'];
		$copyRatio = $total > 0 ? ($chunk['nextOffset'] / $total) : 1.0;
		$state['percent'] = min(80, 45 + (int) round($copyRatio * 35));

		if ($chunk['done']) {
			$state['logs'][] = sprintf('Copied %d site & asset file(s) into staging directory.', $total);
			$state['stepIndex'] = 4;
			$state['currentStep'] = self::STEPS[4];
			$state['percent'] = 82;
		} else {
			$state['logs'][] = sprintf('Copied %d / %d file(s)...', $chunk['nextOffset'], $total);
		}

		return $state;
	}

	/**
	 * @param array<string, mixed> $state
	 * @return array<string, mixed>
	 */
	private function executeFinishStep(
		array $state,
		ExportPlan $plan,
		MergedContributorRules $rules,
		string $stagingDir,
	): array {
		$allowCustom = (bool) ($state['allowCustomFinishPhp'] ?? false);
		$finishContent = $this->finishGenerator->generate($plan, $rules, $allowCustom);
		file_put_contents($stagingDir . 'install/finish.php', $finishContent);

		$state['logs'][] = sprintf('Generated install/finish.php (%d declarative task(s)).', count($plan->finishTasks));
		$state['stepIndex'] = 5;
		$state['currentStep'] = self::STEPS[5];
		$state['percent'] = 90;

		return $state;
	}

	/**
	 * @param array<string, mixed> $state
	 * @return array<string, mixed>
	 */
	private function executeArchiveVerifyStep(
		array $state,
		ExportPlan $plan,
		MergedContributorRules $rules,
		string $stagingDir,
	): array {
		$base = $this->repository->getBasePath();
		$slug = (string) $state['slug'];
		$dirName = (string) $state['dirName'];
		$finalDir = $base . $dirName;
		$zipPath = $base . $dirName . '.zip';

		$keepDir = in_array($plan->target, [ExportPlan::TARGET_DIRECTORY, ExportPlan::TARGET_BOTH], true);
		$createZip = in_array($plan->target, [ExportPlan::TARGET_ZIP, ExportPlan::TARGET_BOTH], true);

		// Verify and atomically promote artifacts (plus screenshot sidecar) under a per-slug exclusive lock
		$screenshotFilename = (string) ($state['screenshotFilename'] ?? '');
		$secretNeedles = $this->secretScanner->collectRedactedSecretValuesForPlan($plan, $rules, $this->configCompiler);

		$verification = $this->repository->withSlugLock($slug, function () use (
			$stagingDir,
			$dirName,
			$finalDir,
			$zipPath,
			$base,
			$slug,
			$plan,
			$keepDir,
			$createZip,
			$screenshotFilename,
			$secretNeedles,
			$state,
		): array {
			$zipBackupPath = null;
			$producedZip = null;
			if ($createZip) {
				if (is_file($zipPath) && !is_link($zipPath)) {
					$zipBackupPath = $base . '.' . $dirName . '.zip.bak.' . bin2hex(random_bytes(4));
					@copy($zipPath, $zipBackupPath);
				}
				$zipResult = $this->fileArchiver->archiveDirectoryToZip($stagingDir, $dirName, $zipPath);
				if (!$zipResult['ok']) {
					if ($zipBackupPath !== null && is_file($zipBackupPath)) {
						@rename($zipBackupPath, $zipPath);
					}
					throw new \RuntimeException($zipResult['error']);
				}
				$producedZip = $zipResult['zipFile'];
			}

			$verification = $this->verifier->verify($stagingDir, $producedZip, $secretNeedles);

			if ($screenshotFilename !== '' && is_file($stagingDir . 'install/' . $screenshotFilename)) {
				$this->repository->saveSidecarPreview($slug, $stagingDir . 'install/' . $screenshotFilename);
			}

			$backupDir = null;
			try {
				if ($keepDir) {
					if (is_dir($finalDir)) {
						$backupDir = rtrim($base, '/\\') . '/.' . $dirName . '.bak.' . bin2hex(random_bytes(4));
						if (!@rename($finalDir, $backupDir)) {
							throw new \RuntimeException('Failed to backup existing profile directory: ' . $dirName);
						}
					}
					if (!@rename(rtrim($stagingDir, '/\\'), $finalDir)) {
						throw new \RuntimeException('Failed to finalize profile directory: ' . $dirName);
					}
					if ($backupDir !== null && is_dir($backupDir)) {
						$this->repository->recursiveRemoveDir($backupDir);
					}
				} else {
					if (is_dir($finalDir)) {
						$this->repository->recursiveRemoveDir($finalDir);
					}
					$this->cleanupStagingDir($stagingDir);
				}

				$files = $this->wire()->files;
				if (!$createZip && is_file($zipPath) && !is_link($zipPath)) {
					$files->unlink($zipPath, $base);
				}
				if ($zipBackupPath !== null && is_file($zipBackupPath) && !is_link($zipBackupPath)) {
					$files->unlink($zipBackupPath, $base);
				}
			} catch (\Throwable $e) {
				if ($backupDir !== null && is_dir($backupDir) && !is_dir($finalDir)) {
					@rename($backupDir, $finalDir);
				}
				if ($zipBackupPath !== null && is_file($zipBackupPath)) {
					@rename($zipBackupPath, $zipPath);
				}
				throw $e;
			}

			$manifest = [
				'slug' => $slug,
				'dirName' => $dirName,
				'title' => $plan->title,
				'summary' => $plan->summary,
				'version' => $plan->version,
				'target' => $plan->target,
				'packagingMode' => $plan->packagingMode,
				'fileCount' => (int) ($state['totalFiles'] ?? 0),
				'skippedJunkCount' => (int) ($state['skippedJunkCount'] ?? 0),
				'prunedOrphanDirs' => (int) ($state['prunedOrphanDirs'] ?? 0),
				'containsUsers' => in_array('users', $plan->extras, true),
				'containsUnredactedSecrets' => !$plan->scrubSecrets || $plan->secretKeepAllowlist !== [],
				'checksums' => $verification['checksums'],
				'verification' => $verification,
				'exportedAt' => gmdate('c'),
			];

			$this->repository->writeMetadata($slug, $manifest, $plan->toArray(), $keepDir);

			return $verification;
		});

		if ($createZip && is_file($zipPath)) {
			$state['logs'][] = sprintf(
				'Created ZIP archive %s (%s).',
				basename($zipPath),
				PreflightAuditor::formatBytes((int) (filesize($zipPath) ?: 0)),
			);
		}

		$state['verification'] = $verification;
		$state['profile'] = $this->repository->getProfileSummary($slug);
		$state['status'] = 'completed';
		$state['percent'] = 100;
		$state['logs'][] = sprintf('Verification complete (%s). Profile %s is ready.', strtoupper($verification['status']), $dirName);
		$state['manifestEntries'] = [];

		return $state;
	}

	/**
	 * Verify that `$stagingDir` is strictly contained inside `.jobs/stage-*`.
	 */
	private function assertValidStagingDir(string $stagingDir): string
	{
		$jobsRoot = realpath($this->repository->getJobsPath());
		$realStaging = $stagingDir !== '' && !is_link($stagingDir) ? realpath($stagingDir) : false;
		if ($jobsRoot === false || $realStaging === false) {
			throw new \RuntimeException('Export job staging directory missing or invalid.');
		}

		$jobsPrefix = rtrim($jobsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
		if (
			$realStaging === $jobsRoot
			|| !str_starts_with($realStaging, $jobsPrefix)
			|| !str_starts_with(basename($realStaging), 'stage-')
		) {
			throw new \RuntimeException('Rejected out-of-bounds job staging directory.');
		}

		return rtrim($realStaging, DIRECTORY_SEPARATOR) . '/';
	}

	/**
	 * @return array<string, mixed>
	 */
	private function failJobOnGuardLimit(string $jobId, string $error): array
	{
		return $this->repository->withJobLock($jobId, function () use ($jobId, $error): array {
			$state = $this->loadJobState($jobId);
			if ($state === null) {
				return [
					'jobId' => $jobId,
					'status' => 'failed',
					'error' => $error,
					'logs' => ['ERROR: ' . $error],
				];
			}

			$rawStagingDir = (string) ($state['stagingDir'] ?? '');
			$state['status'] = 'failed';
			$state['error'] = $error;
			$state['logs'][] = 'ERROR: ' . $error;
			$this->saveJobState($jobId, $state);
			$this->cleanupStagingDir($rawStagingDir);

			return $this->publicJobState($state);
		});
	}

	private function wireDependencies(): void
	{
		$wire = $this->wire();
		foreach ([
			$this->repository,
			$this->configCompiler,
			$this->databaseExporter,
			$this->fileArchiver,
			$this->verifier,
			$this->secretScanner,
		] as $dep) {
			if (!$dep->wire()) {
				$wire->wire($dep);
			}
		}
	}

	/**
	 * @param array<string, mixed> $state
	 */
	private function saveJobState(string $jobId, array $state): void
	{
		if (preg_match('/^[a-f0-9]{16,32}$/', $jobId) !== 1) {
			return;
		}
		$file = $this->repository->getJobsPath() . $jobId . '.json';
		$json = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		if (is_string($json)) {
			ProfileRepository::writeFileAtomically($file, $json, $this->wire()->files);
		}
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function loadJobState(string $jobId): ?array
	{
		if (preg_match('/^[a-f0-9]{16,32}$/', $jobId) !== 1) {
			return null;
		}
		$file = $this->repository->getJobsPath() . $jobId . '.json';
		if (!is_file($file) || is_link($file)) {
			return null;
		}
		$decoded = json_decode((string) file_get_contents($file), true);

		return is_array($decoded) ? $decoded : null;
	}

	private function cleanupStagingDir(string $stagingDir): void
	{
		try {
			$validated = $this->assertValidStagingDir($stagingDir);
			$this->repository->recursiveRemoveDir($validated);
		} catch (\Throwable) {
			// Out-of-bounds or missing staging dirs are ignored safely
		}
	}

	/**
	 * Strip bulky internal manifest entries before returning state to HTTP/UI clients.
	 *
	 * @param array<string, mixed> $state
	 * @return array<string, mixed>
	 */
	private function publicJobState(array $state): array
	{
		unset($state['manifestEntries'], $state['stagingDir'], $state['actorId']);

		return $state;
	}
}
