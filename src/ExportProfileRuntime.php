<?php

declare(strict_types=1);

namespace Totoglu\ProcessReactExportProfile;

use ProcessWire\ProcessReactExportProfile;
use ProcessWire\ProcessWire;
use ProcessWire\Wire;
use Totoglu\Console\Queue\QueueManager;
use Totoglu\ProcessReactExportProfile\Contributor\ContributorCollector;
use Totoglu\ProcessReactExportProfile\Contributor\MergedContributorRules;
use Totoglu\ProcessReactExportProfile\Engine\ChunkedExportRunner;
use Totoglu\ProcessReactExportProfile\Engine\ConfigCompiler;
use Totoglu\ProcessReactExportProfile\Engine\DatabaseExporter;
use Totoglu\ProcessReactExportProfile\Engine\FileArchiver;
use Totoglu\ProcessReactExportProfile\Engine\FinishScriptGenerator;
use Totoglu\ProcessReactExportProfile\Engine\PreflightAuditor;
use Totoglu\ProcessReactExportProfile\Engine\ProfileVerifier;
use Totoglu\ProcessReactExportProfile\Engine\SecretScanner;
use Totoglu\ProcessReactExportProfile\Plan\ExportPlan;
use Totoglu\ProcessReactExportProfile\Queue\ExportProfileQueue;
use Totoglu\ProcessReactExportProfile\Storage\PresetStore;
use Totoglu\ProcessReactExportProfile\Storage\ProfileRepository;

/**
 * Primary domain coordinator wiring contributors, pre-flight auditing,
 * chunked/synchronous profile export, verification, presets, and optional queue dispatch.
 *
 * @phpstan-import-type VerificationCheck from ProfileVerifier
 */
class ExportProfileRuntime extends Wire
{
	public const string AUDIT_LOG_CHANNEL = 'react-export-profile-audit';
	public const string CACHE_NAMESPACE = 'ProcessReactExportProfile';
	public const string AUDIT_CACHE_KEY = 'ProcessReactExportProfile_audit';
	public const int AUDIT_CACHE_TTL = 60;

	private ?ContributorCollector $collectorInstance = null;
	private ?ConfigCompiler $configCompilerInstance = null;
	private ?SecretScanner $secretScannerInstance = null;
	private ?PreflightAuditor $auditorInstance = null;
	private ?ProfileRepository $repositoryInstance = null;
	private ?PresetStore $presetStoreInstance = null;
	private ?ProfileVerifier $verifierInstance = null;
	private ?ChunkedExportRunner $runnerInstance = null;

	public static function make(ProcessWire $wire): self
	{
		$instance = new self();
		$wire->wire($instance);

		return $instance;
	}

	public function collector(): ContributorCollector
	{
		if ($this->collectorInstance === null) {
			$this->collectorInstance = new ContributorCollector();
			$this->wire()->wire($this->collectorInstance);
		}

		return $this->collectorInstance;
	}

	public function repository(): ProfileRepository
	{
		if ($this->repositoryInstance === null) {
			$this->repositoryInstance = new ProfileRepository();
			$this->wire()->wire($this->repositoryInstance);
		}

		return $this->repositoryInstance;
	}

	public function presetStore(): PresetStore
	{
		if ($this->presetStoreInstance === null) {
			$this->presetStoreInstance = new PresetStore();
			$this->wire()->wire($this->presetStoreInstance);
		}

		return $this->presetStoreInstance;
	}

	public function auditor(): PreflightAuditor
	{
		if ($this->auditorInstance === null) {
			$this->auditorInstance = new PreflightAuditor($this->configCompiler(), $this->secretScanner());
			$this->wire()->wire($this->auditorInstance);
		}

		return $this->auditorInstance;
	}

	public function verifier(): ProfileVerifier
	{
		if ($this->verifierInstance === null) {
			$this->verifierInstance = new ProfileVerifier();
			$this->wire()->wire($this->verifierInstance);
		}

		return $this->verifierInstance;
	}

	public function runner(): ChunkedExportRunner
	{
		if ($this->runnerInstance === null) {
			$wire = $this->wire();
			$secretScanner = $this->secretScanner();
			$databaseExporter = new DatabaseExporter($secretScanner);
			$fileArchiver = new FileArchiver();
			$finishGenerator = new FinishScriptGenerator();
			$wire->wire($databaseExporter);
			$wire->wire($fileArchiver);
			$this->runnerInstance = new ChunkedExportRunner(
				$this->repository(),
				$this->configCompiler(),
				$databaseExporter,
				$fileArchiver,
				$finishGenerator,
				$this->verifier(),
				$secretScanner,
			);
			$wire->wire($this->runnerInstance);
		}

		return $this->runnerInstance;
	}

	private function configCompiler(): ConfigCompiler
	{
		if ($this->configCompilerInstance === null) {
			$this->configCompilerInstance = new ConfigCompiler();
			$this->wire()->wire($this->configCompilerInstance);
		}

		return $this->configCompilerInstance;
	}

	private function secretScanner(): SecretScanner
	{
		if ($this->secretScannerInstance === null) {
			$this->secretScannerInstance = new SecretScanner();
			$this->wire()->wire($this->secretScannerInstance);
		}

		return $this->secretScannerInstance;
	}

	/**
	 * Collect merged contributor rules, optionally invoking `ProcessReactExportProfile::collectContributors`.
	 *
	 * @param callable(ContributorCollector): void|null $hookInvoker
	 */
	public function collectRules(?callable $hookInvoker = null): MergedContributorRules
	{
		return $this->collector()->collect($hookInvoker);
	}

	/**
	 * Collect merged contributor rules while automatically invoking `ProcessReactExportProfile::collectContributors`.
	 */
	public function collectRulesWithModuleHook(): MergedContributorRules
	{
		$modules = $this->wire()->modules;
		$hookInvoker = null;
		if ($modules->isInstalled('ProcessReactExportProfile')) {
			$module = $modules->getModule('ProcessReactExportProfile', ['noPermissionCheck' => true]);
			if ($module instanceof ProcessReactExportProfile) {
				$hookInvoker = static function (ContributorCollector $collector) use ($module): void {
					$module->collectContributors($collector);
				};
			}
		}

		return $this->collectRules($hookInvoker);
	}

	/**
	 * Return a short-lived WireCache snapshot of the live pre-flight audit report (or recompute on demand).
	 *
	 * @return array<string, mixed>
	 */
	public function getCachedAudit(bool $forceRefresh = false, ?MergedContributorRules $rules = null): array
	{
		$cache = $this->wire()->cache;
		if (!$forceRefresh) {
			$cached = $cache->get(self::AUDIT_CACHE_KEY);
			if (is_array($cached) && is_array($cached['metrics'] ?? null)) {
				return $cached;
			}
		}

		$activeRules = $rules ?? $this->collectRulesWithModuleHook();
		$discoveryWarnings = $this->collector()->getDiscoveryWarnings();
		$report = $this->auditor()->audit($activeRules, null, $discoveryWarnings);
		$report['contributorDiscoveryWarnings'] = $discoveryWarnings;

		if (!(bool) $this->wire()->config->demo) {
			try {
				$cache->save(self::AUDIT_CACHE_KEY, $report, self::AUDIT_CACHE_TTL);
			} catch (\Throwable) {
				// Cache write failure is non-fatal
			}
		}

		return $report;
	}

	/**
	 * Invalidate the cached pre-flight audit snapshot after exports or profile mutations.
	 */
	public function invalidateAuditCache(): void
	{
		if ((bool) $this->wire()->config->demo) {
			return;
		}
		try {
			$this->wire()->cache->delete(self::AUDIT_CACHE_KEY);
		} catch (\Throwable) {
			// Ignore cache deletion errors
		}
	}

	/**
	 * Collect redacted secret strings expected to be absent from exported `config.php` and `install.sql`.
	 *
	 * @return list<string>
	 */
	public function collectSecretNeedlesForPlan(ExportPlan $plan, MergedContributorRules $rules): array
	{
		return $this->secretScanner()->collectRedactedSecretValuesForPlan(
			$plan,
			$rules,
			$this->configCompiler(),
		);
	}

	/**
	 * Verify an exported site profile (directory and/or ZIP archive) using strict path containment
	 * and saved-plan secret-leak verification, optionally persisting updated results to manifest metadata.
	 *
	 * @return array{
	 *   slug: string,
	 *   dirName: string,
	 *   verification: array{
	 *     ok: bool,
	 *     status: 'verified'|'warnings'|'failed',
	 *     checks: list<VerificationCheck>,
	 *     checksums: array<string, string>,
	 *     verifiedAt: string
	 *   }
	 * }|null
	 */
	public function verifyProfile(string $slug, bool $persistMetadata = false, ?MergedContributorRules $rules = null): ?array
	{
		$cleanSlug = ExportPlan::normalizeProfileSlug($slug);
		if ($cleanSlug === '') {
			return null;
		}

		$repo = $this->repository();
		$summary = $repo->getProfileSummary($cleanSlug);
		if ($summary === null) {
			return null;
		}

		$dirName = 'site-' . $cleanSlug;
		$dirPath = $repo->resolveProfileDirPath($cleanSlug) ?? '';
		$zipPath = $repo->resolveZipDownloadPath($cleanSlug);

		$secretNeedles = [];
		if (is_array($summary['plan'] ?? null)) {
			$savedPlan = ExportPlan::fromArray($summary['plan']);
			$secretNeedles = $this->collectSecretNeedlesForPlan($savedPlan, $rules ?? $this->collectRulesWithModuleHook());
		}

		$verification = $this->verifier()->verify($dirPath, $zipPath, $secretNeedles);

		if ($persistMetadata && !(bool) $this->wire()->config->demo) {
			$repo->withSlugLock($cleanSlug, static function () use ($repo, $cleanSlug, $dirName, $summary, $verification): void {
				$existingManifest = $repo->readManifest($cleanSlug);
				if ($existingManifest === null) {
					// Fail closed: never synthesize an unflagged manifest that clears the missing-manifest superuser gate
					$manifest = [
						'slug' => $cleanSlug,
						'dirName' => $dirName,
						'title' => (string) $summary['title'],
						'summary' => (string) $summary['summary'],
						'version' => (string) $summary['version'],
						'containsUsers' => true,
						'containsUnredactedSecrets' => true,
						'synthesizedManifest' => true,
					];
				} else {
					$manifest = $existingManifest;
				}
				$manifest['verification'] = $verification;
				$manifest['checksums'] = $verification['checksums'];
				$repo->writeMetadata(
					$cleanSlug,
					$manifest,
					is_array($summary['plan'] ?? null) ? $summary['plan'] : [],
					(bool) $summary['hasDirectory'],
				);
			});
		}

		return [
			'slug' => $cleanSlug,
			'dirName' => $dirName,
			'verification' => $verification,
		];
	}

	/**
	 * Run full pre-flight audit against the live site.
	 *
	 * @param callable(ContributorCollector): void|null $hookInvoker
	 * @return array<string, mixed>
	 */
	public function runAudit(?ExportPlan $plan = null, ?callable $hookInvoker = null): array
	{
		$rules = $this->collectRules($hookInvoker);
		$discoveryWarnings = $this->collector()->getDiscoveryWarnings();
		$report = $this->auditor()->audit($rules, $plan, $discoveryWarnings);
		$report['contributorDiscoveryWarnings'] = $discoveryWarnings;

		return $report;
	}

	/**
	 * Check whether `trk/processwire-console` is installed in the project so optional background queue jobs can run.
	 */
	public function isConsoleQueueAvailable(): bool
	{
		$root = rtrim((string) $this->wire()->config->paths->root, '/\\');

		return is_file($root . '/vendor/trk/processwire-console/src/Queue/QueueManager.php')
			|| is_file($root . '/packages/processwire-console/src/Queue/QueueManager.php');
	}

	/**
	 * Validate an ExportPlan and translate validation messages using the active runtime locale.
	 *
	 * @return list<string>
	 */
	public function validatePlan(ExportPlan $plan): array
	{
		$map = [
			'Profile name must be 2–63 lowercase alphanumeric characters or hyphens.' => $this->_('Profile name must be 2–63 lowercase alphanumeric characters or hyphens.'),
			'Target must be directory, zip, or both.' => $this->_('Target must be directory, zip, or both.'),
			'Packaging mode must be slim or full.' => $this->_('Packaging mode must be slim or full.'),
			'Custom exclusion pattern contains invalid null byte.' => $this->_('Custom exclusion pattern contains invalid null byte.'),
		];
		$maxCountMsg = sprintf($this->_('Too many custom exclusion patterns (maximum %d allowed).'), ExportPlan::MAX_CUSTOM_EXCLUSIONS);
		$maxCountKey = sprintf('Too many custom exclusion patterns (maximum %d allowed).', ExportPlan::MAX_CUSTOM_EXCLUSIONS);
		$map[$maxCountKey] = $maxCountMsg;

		$maxLenMsg = sprintf($this->_('Custom exclusion pattern exceeds %d-character limit.'), ExportPlan::MAX_EXCLUSION_PATTERN_LENGTH);
		$maxLenKey = sprintf('Custom exclusion pattern exceeds %d-character limit.', ExportPlan::MAX_EXCLUSION_PATTERN_LENGTH);
		$map[$maxLenKey] = $maxLenMsg;

		$translated = [];
		foreach ($plan->validate() as $err) {
			$translated[] = $map[$err] ?? $err;
		}

		return $translated;
	}

	/**
	 * Dispatch a full export job onto the `trk/processwire-console` database queue.
	 *
	 * @return array{ok: bool, jobId: int, message: string}
	 */
	public function dispatchQueueExport(ExportPlan $plan, bool $allowCustomFinishPhp = false): array
	{
		if ((bool) $this->wire()->config->demo) {
			return [
				'ok' => false,
				'jobId' => 0,
				'message' => 'Profile export is disabled in demo mode.',
			];
		}

		if (!$this->isConsoleQueueAvailable()) {
			return [
				'ok' => false,
				'jobId' => 0,
				'message' => $this->_('Background queue execution requires trk/processwire-console.'),
			];
		}

		$wire = $this->wire();
		$manager = new QueueManager($wire->database);
		$manager->ensureTables();
		$queueJobId = $manager->push(ExportProfileQueue::class, [
			'plan' => $plan->toArray(),
			'allowCustomFinishPhp' => $allowCustomFinishPhp,
			'requestedBy' => $wire->user->name,
		]);

		$this->audit('profile.queue', 'queued', [
			'slug' => $plan->name,
			'queueJobId' => $queueJobId,
		]);

		return [
			'ok' => true,
			'jobId' => $queueJobId,
			'message' => sprintf($this->_('Export job queued (#%d) for %s.'), $queueJobId, $plan->profileDirectoryName()),
		];
	}

	/**
	 * Build a sensible default ExportPlan pre-populated from live audit discovery.
	 *
	 * @param array<string, mixed> $auditReport
	 */
	public function buildDefaultPlan(array $auditReport, MergedContributorRules $rules): ExportPlan
	{
		$siteDirectories = [];
		foreach ((array) ($auditReport['siteDirectories'] ?? []) as $dir) {
			if (is_array($dir) && is_string($dir['path'] ?? null)) {
				$siteDirectories[$dir['path']] = (bool) ($dir['defaultIncluded'] ?? true);
			}
		}

		$statusFiles = [];
		foreach ((array) ($auditReport['statusFiles'] ?? []) as $file) {
			if (is_array($file) && is_string($file['basename'] ?? null)) {
				$statusFiles[$file['basename']] = (bool) ($file['defaultIncluded'] ?? true);
			}
		}

		$includedModules = [];
		foreach ((array) ($auditReport['modules'] ?? []) as $mod) {
			if (is_array($mod) && is_string($mod['dir'] ?? null)) {
				$includedModules[$mod['dir']] = (bool) ($mod['defaultIncluded'] ?? true);
			}
		}

		$tablePolicies = [];
		foreach ((array) ($auditReport['tables'] ?? []) as $tbl) {
			if (is_array($tbl) && is_string($tbl['name'] ?? null)) {
				$policy = (string) ($tbl['defaultPolicy'] ?? 'data');
				if (in_array($policy, ['data', 'schema_only', 'exclude'], true)) {
					$tablePolicies[$tbl['name']] = $policy;
				}
			}
		}

		$configProps = [];
		foreach ((array) ($auditReport['configDiffs'] ?? []) as $diff) {
			if (is_array($diff) && is_string($diff['property'] ?? null)) {
				$configProps[] = $diff['property'];
			}
		}

		$finishTasks = ['clear_caches', 'refresh_modules'];
		foreach ($rules->getFinishSteps() as $step) {
			if ($step['defaultEnabled']) {
				$finishTasks[] = $step['id'];
			}
		}

		return new ExportPlan(
			name: 'starter-profile',
			title: 'Starter Profile',
			summary: 'Modern ProcessWire site profile exported with ProcessReactExportProfile.',
			version: '1.0.0',
			screenshotPath: '',
			preserveExistingScreenshot: true,
			target: ExportPlan::TARGET_BOTH,
			packagingMode: ExportPlan::MODE_SLIM,
			includeConfigDevExample: true,
			includeComposerManifest: true,
			siteDirectories: $siteDirectories,
			statusFiles: $statusFiles,
			includedModules: $includedModules,
			moduleSourceOverrides: [],
			customExclusions: [],
			preserveModernEngine: true,
			tablePolicies: $tablePolicies,
			extras: [],
			scrubSecrets: true,
			secretKeepAllowlist: [],
			applyContributorRowFilters: true,
			pruneOrphanAssets: true,
			configProperties: $configProps,
			finishTasks: array_values(array_unique($finishTasks)),
			customFinishPhp: '',
		);
	}

	/**
	 * Redact filesystem root paths in payloads intended for non-superuser display.
	 *
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	public function redactPathsForNonSuperuser(array $payload, bool $isSuperuser): array
	{
		if ($isSuperuser) {
			return $payload;
		}
		$rootPath = rtrim((string) $this->wire()->config->paths->root, '/\\');
		if ($rootPath === '') {
			return $payload;
		}

		$json = json_encode($payload, JSON_UNESCAPED_SLASHES);
		if (!is_string($json)) {
			return $payload;
		}
		$redacted = str_replace(
			[$rootPath . '/', $rootPath, str_replace('/', '\\/', $rootPath)],
			['/', '[site-root]', ''],
			$json,
		);
		$decoded = json_decode($redacted, true);

		return is_array($decoded) ? $decoded : $payload;
	}

	/**
	 * Write a structured entry to the dedicated `react-export-profile-audit` ProcessWire log.
	 *
	 * @param array<string, mixed> $context
	 */
	public function audit(string $action, string $outcome, array $context = []): void
	{
		if ((bool) $this->wire()->config->demo) {
			return;
		}
		try {
			$wire = $this->wire();
			$user = $wire->user;
			$actor = sprintf('%s#%d', $user->name, (int) $user->id);
			$ctxJson = json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
			$wire->log->save(
				self::AUDIT_LOG_CHANNEL,
				sprintf('[%s] actor=%s outcome=%s context=%s', $action, $actor, $outcome, is_string($ctxJson) ? $ctxJson : '{}'),
			);
		} catch (\Throwable) {
			// Audit failures must not mask primary security exceptions
		}
	}
}
