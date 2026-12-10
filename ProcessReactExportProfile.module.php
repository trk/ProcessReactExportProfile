<?php

declare(strict_types=1);

namespace ProcessWire;

use Totoglu\ProcessReactExportProfile\Contributor\ContributorCollector;
use Totoglu\ProcessReactExportProfile\Contributor\MergedContributorRules;
use Totoglu\ProcessReactExportProfile\ExportProfileRuntime;
use Totoglu\ProcessReactExportProfile\Plan\ExportPlan;
use Totoglu\React\Icon\IconManager;
use Totoglu\React\Inertia\ProcessReact;

/**
 * @method void collectContributors(ContributorCollector $collector)
 */
class ProcessReactExportProfile extends ProcessReact
{
	public const string PERMISSION_VIEW = 'react-export-profile';
	public const string PERMISSION_RUN = 'react-export-profile-run';
	public const string PERMISSION_DOWNLOAD = 'react-export-profile-download';
	public const string PERMISSION_DELETE = 'react-export-profile-delete';

	public const string AUDIT_LOG_CHANNEL = 'react-export-profile-audit';
	public const int MAX_JSON_BODY_BYTES = 524288;
	public const int MAX_JSON_DEPTH = 16;
	public const int MAX_JSON_ELEMENTS = 8192;
	public const int MAX_SCREENSHOT_BYTES = 5242880;

	private ?ExportProfileRuntime $runtimeInstance = null;

	/** @var array{message: string, status: int}|null */
	private ?array $lastPayloadError = null;

	private bool $workspaceRegistered = false;

	public function __construct()
	{
		parent::__construct();
		if ($this->wire() !== null) {
			$this->registerNamespaces();
		}
	}

	public function wired(): void
	{
		parent::wired();
		$this->registerNamespaces();
	}

	private function registerNamespaces(): void
	{
		$classLoader = $this->wire()->classLoader;
		$classLoader->addNamespace('Totoglu\\ProcessReactExportProfile', __DIR__ . '/src/');
		$classLoader->addNamespace('Totoglu\\ProcessReactExportProfile\\Commands', __DIR__ . '/commands/');
		$classLoader->addNamespace('Totoglu\\ProcessReactExportProfile\\Queue', __DIR__ . '/queue/');
	}

	public function init(): void
	{
		parent::init();
		IconManager::registerAdminIcons([
			'archive',
			'package-export',
			'bookmarks',
		]);
		$this->registerWorkspace();
	}

	/**
	 * Opt out of full-page Inertia interception on binary streams, JSON chunk endpoints, and navJSON.
	 */
	public function inertiaFullPageAdmin(): bool
	{
		$seg1 = strtolower(trim((string) $this->wire()->input->urlSegment1));
		if (in_array($seg1, ['navjson', 'download', 'screenshot', 'chunk', 'upload'], true)) {
			return false;
		}

		return parent::inertiaFullPageAdmin();
	}

	/**
	 * Return the module-specific compiled script bundle loaded after `ReactInertia.js`.
	 *
	 * @return list<string>
	 */
	public function getModuleScriptAssets(): array
	{
		$config = $this->wire()->config;
		$scriptPath = __DIR__ . '/dist/ProcessReactExportProfile.js';
		if (!is_file($scriptPath)) {
			return [];
		}

		$ver = (string) (@filemtime($scriptPath) ?: '1.0.0');
		$moduleUrl = rtrim((string) $config->urls->siteModules, '/') . '/' . basename(__DIR__) . '/';
		try {
			$iconAssets = React::instance($this)->resolveModuleAssetUrl('ReactIcons.js');
		} catch (\Throwable) {
			$iconAssets = [];
		}

		return array_values(array_unique(array_merge(
			$iconAssets,
			[$moduleUrl . 'dist/ProcessReactExportProfile.js?v=' . $ver],
		)));
	}

	/**
	 * Return module-specific delta stylesheet assets loaded after `ReactInertia.css`.
	 *
	 * @return list<string>
	 */
	public function getModuleStyleAssets(): array
	{
		$config = $this->wire()->config;
		$stylePath = __DIR__ . '/dist/ExportProfile.css';
		if (!is_file($stylePath)) {
			return [];
		}

		$ver = (string) (@filemtime($stylePath) ?: '1.0.0');
		$moduleUrl = rtrim((string) $config->urls->siteModules, '/') . '/' . basename(__DIR__) . '/';

		return [$moduleUrl . 'dist/ExportProfile.css?v=' . $ver];
	}

	/**
	 * Return the wired ExportProfileRuntime domain service.
	 */
	public function runtime(): ExportProfileRuntime
	{
		return $this->runtimeInstance ??= ExportProfileRuntime::make($this->wire());
	}

	/**
	 * Hookable extension point allowing programmatic registration of `ProfileContributorInterface` instances.
	 */
	public function ___collectContributors(ContributorCollector $collector): void
	{
		// Modules or site/ready.php hooks can call $event->arguments(0)->add($contributor)
	}

	/**
	 * Profiles Library tab (`Setup > Export Site Profile`).
	 */
	public function ___execute(): string
	{
		return $this->renderTab('profiles');
	}

	/**
	 * Export Workbench tab (`./builder/`).
	 */
	public function ___executeBuilder(): string
	{
		return $this->renderTab('builder');
	}

	/**
	 * Presets & Recipes tab (`./presets/`).
	 */
	public function ___executePresets(): string
	{
		return $this->renderTab('presets');
	}

	/**
	 * Dedicated Inertia POST mutation handler (`./action/`).
	 */
	public function ___executeAction(): string
	{
		$method = strtoupper(trim($this->wire()->input->requestMethod()));
		if ($method !== 'POST') {
			$wire = $this->wire();
			$isInertia = self::scalarString($_SERVER['HTTP_X_INERTIA'] ?? null) !== '';
			if (PHP_SAPI !== 'cli' && !$wire->config->ajax && !$isInertia) {
				$wire->session->redirect($this->resolveAdminProcessRootUrl());

				return '';
			}

			return $this->jsonResponse(['ok' => false, 'error' => $this->_('POST request required.')], 405);
		}

		$input = $this->wire()->input;
		$tab = trim(self::scalarString($input->post('tab') ?? $input->get('tab'), 'profiles'));
		if (!in_array($tab, ['profiles', 'builder', 'presets'], true)) {
			$tab = 'profiles';
		}

		return $this->renderTab($tab);
	}

	/**
	 * Chunked AJAX endpoint (`./chunk/`) for starting and stepping profile exports without PHP-FPM timeouts.
	 *
	 * @throws WirePermissionException
	 */
	public function ___executeChunk(): string
	{
		$wire = $this->wire();
		$runtime = $this->runtime();

		if (!$this->userHasAccess(self::PERMISSION_RUN)) {
			$runtime->audit('profile.chunk', 'denied_rbac');

			return $this->jsonResponse(['ok' => false, 'error' => $this->_('Permission denied.')], 403);
		}
		if ($this->isDemoMode()) {
			$runtime->audit('profile.chunk', 'denied_demo');

			return $this->jsonResponse(['ok' => false, 'error' => $this->_('Profile exports are disabled in demo mode.')], 403);
		}
		if (strtoupper(trim($wire->input->requestMethod())) !== 'POST') {
			return $this->jsonResponse(['ok' => false, 'error' => $this->_('POST request required.')], 405);
		}

		$payload = $this->extractRequestPayload();
		if ($this->lastPayloadError !== null) {
			return $this->jsonResponse(['ok' => false, 'error' => $this->lastPayloadError['message']], $this->lastPayloadError['status']);
		}
		if (!$this->verifyActionCsrf($payload)) {
			$runtime->audit('profile.chunk', 'denied_csrf');

			return $this->jsonResponse(['ok' => false, 'error' => $this->_('Invalid or missing CSRF token.')], 403);
		}

		$op = trim(self::scalarString($payload['op'] ?? null));
		$rules = $this->collectAllRules();

		try {
			if ($op === 'start') {
				$rawPlan = is_array($payload['plan'] ?? null) ? $payload['plan'] : [];
				$plan = ExportPlan::fromArray($rawPlan);
				$this->assertCanRunPlan($plan);
				$planErrors = $runtime->validatePlan($plan);
				if ($planErrors !== []) {
					throw new \InvalidArgumentException(implode(' ', $planErrors));
				}

				$state = $runtime->runner()->startJob(
					$plan,
					$rules,
					$this->isSuperuser() && trim($plan->customFinishPhp) !== '',
					basename(__DIR__),
					(int) $wire->user->id,
				);

				$runtime->audit('profile.export.start', 'ok', [
					'slug' => $plan->name,
					'target' => $plan->target,
					'jobId' => $state['jobId'] ?? '',
				]);

				return $this->jsonResponse(['ok' => true, 'job' => $runtime->redactPathsForNonSuperuser($state, $this->isSuperuser())]);
			}

			if ($op === 'step') {
				$jobId = trim(self::scalarString($payload['jobId'] ?? null));
				$ownerId = $runtime->runner()->getJobActorId($jobId);
				if ($ownerId !== null && !$this->isSuperuser() && $ownerId !== (int) $wire->user->id) {
					$runtime->audit('profile.chunk', 'denied_job_owner', ['op' => $op, 'jobId' => $jobId]);

					return $this->jsonResponse(['ok' => false, 'error' => $this->_('You do not have permission to access this export job.')], 403);
				}

				$state = $runtime->runner()->runStep($jobId, $rules);

				if (($state['status'] ?? '') === 'completed') {
					$runtime->invalidateAuditCache();
					$runtime->audit('profile.export.completed', 'ok', [
						'slug' => (string) ($state['slug'] ?? ''),
						'jobId' => $jobId,
					]);
				}

				return $this->jsonResponse(['ok' => true, 'job' => $runtime->redactPathsForNonSuperuser($state, $this->isSuperuser())]);
			}

			if ($op === 'status') {
				$jobId = trim(self::scalarString($payload['jobId'] ?? null));
				$ownerId = $runtime->runner()->getJobActorId($jobId);
				if ($ownerId === null) {
					return $this->jsonResponse(['ok' => false, 'error' => $this->_('Export job not found.')], 404);
				}
				if (!$this->isSuperuser() && $ownerId !== (int) $wire->user->id) {
					$runtime->audit('profile.chunk', 'denied_job_owner', ['op' => $op, 'jobId' => $jobId]);

					return $this->jsonResponse(['ok' => false, 'error' => $this->_('You do not have permission to access this export job.')], 403);
				}
				$state = $runtime->runner()->getJobStatus($jobId);
				if ($state === null) {
					return $this->jsonResponse(['ok' => false, 'error' => $this->_('Export job not found.')], 404);
				}

				return $this->jsonResponse(['ok' => true, 'job' => $runtime->redactPathsForNonSuperuser($state, $this->isSuperuser())]);
			}
		} catch (WirePermissionException $e) {
			$runtime->audit('profile.chunk', 'denied_privilege', ['op' => $op, 'message' => $e->getMessage()]);

			return $this->jsonResponse(['ok' => false, 'error' => $e->getMessage()], 403);
		} catch (\Throwable $e) {
			$runtime->audit('profile.chunk', 'error', ['op' => $op, 'error' => $e->getMessage()]);
			$safeError = $runtime->redactPathsForNonSuperuser(['error' => $e->getMessage()], $this->isSuperuser())['error'] ?? $e->getMessage();

			return $this->jsonResponse(['ok' => false, 'error' => self::scalarString($safeError)], 400);
		}

		return $this->jsonResponse(['ok' => false, 'error' => $this->_('Unsupported chunk operation.')], 400);
	}

	/**
	 * Safe screenshot image upload endpoint (`./upload/`) returning temporary upload handle + preview URL.
	 */
	public function ___executeUpload(): string
	{
		$runtime = $this->runtime();

		if (!$this->userHasAccess(self::PERMISSION_RUN)) {
			$runtime->audit('profile.upload_screenshot', 'denied_rbac');

			return $this->jsonResponse(['ok' => false, 'error' => $this->_('Permission denied.')], 403);
		}
		if ($this->isDemoMode()) {
			$runtime->audit('profile.upload_screenshot', 'denied_demo');

			return $this->jsonResponse(['ok' => false, 'error' => $this->_('File uploads are disabled in demo mode.')], 403);
		}
		if (strtoupper(trim($this->wire()->input->requestMethod())) !== 'POST') {
			return $this->jsonResponse(['ok' => false, 'error' => $this->_('POST request required.')], 405);
		}

		$payload = $this->extractRequestPayload();
		if ($this->lastPayloadError !== null) {
			return $this->jsonResponse(
				['ok' => false, 'error' => $this->lastPayloadError['message']],
				$this->lastPayloadError['status'],
			);
		}
		if (!$this->verifyActionCsrf($payload)) {
			return $this->jsonResponse(['ok' => false, 'error' => $this->_('Invalid or missing CSRF token.')], 403);
		}

		$repo = $runtime->repository();
		$repo->ensureDirectories();
		$repo->pruneStaleArtifacts();
		$uploadsDir = $repo->getUploadsPath();
		$files = $this->wire()->files;

		$uploader = new class('screenshot') extends WireUpload {
			/**
			 * Allow non-HTTP CLI test fixtures to use safe file copy while HTTP requests
			 * strictly enforce native `move_uploaded_file()` through `WireUpload`.
			 *
			 * @param string $tmp_name
			 * @param string $filename
			 * @param bool $ajax
			 * @return string|array<mixed>|bool
			 */
			protected function saveUpload($tmp_name, $filename, $ajax = false)
			{
				if (PHP_SAPI === 'cli' && !$ajax && !is_uploaded_file($tmp_name)) {
					if ($tmp_name === '' || !is_file($tmp_name) || is_link($tmp_name)) {
						return false;
					}

					return parent::saveUpload($tmp_name, $filename, true);
				}

				return parent::saveUpload($tmp_name, $filename, $ajax);
			}
		};
		$this->wire()->wire($uploader);
		$uploader->setMaxFiles(1);
		$uploader->setMaxFileSize(self::MAX_SCREENSHOT_BYTES);
		$uploader->setOverwrite(false);
		$uploader->setDestinationPath($uploadsDir);
		$uploader->setValidExtensions(['png', 'jpg', 'jpeg', 'webp', 'gif']);

		$uploaded = $uploader->execute();
		if (!is_array($uploaded) || $uploaded === []) {
			$errors = $uploader->getErrors(true);
			$detail = is_array($errors) && isset($errors[0]) && is_string($errors[0]) ? trim($errors[0]) : '';

			return $this->jsonResponse([
				'ok' => false,
				'error' => $detail !== '' ? $detail : $this->_('Please select a valid screenshot image.'),
			], 400);
		}

		$uploadedName = basename((string) $uploaded[0]);
		$uploadedPath = $uploadsDir . $uploadedName;
		if (!is_file($uploadedPath) || is_link($uploadedPath)) {
			return $this->jsonResponse(['ok' => false, 'error' => $this->_('Please select a valid screenshot image.')], 400);
		}

		$diskSize = (int) (@filesize($uploadedPath) ?: 0);
		if ($diskSize <= 0 || $diskSize > self::MAX_SCREENSHOT_BYTES) {
			$files->unlink($uploadedPath, $uploadsDir);

			return $this->jsonResponse(['ok' => false, 'error' => $this->_('Screenshot must be under 5 MB.')], 400);
		}

		$imageInfo = @getimagesize($uploadedPath);
		$imageType = is_array($imageInfo) ? (int) $imageInfo[2] : 0;
		$canonicalExt = match ($imageType) {
			IMAGETYPE_PNG => 'png',
			IMAGETYPE_JPEG => 'jpg',
			IMAGETYPE_WEBP => 'webp',
			IMAGETYPE_GIF => 'gif',
			default => '',
		};
		if (!is_array($imageInfo) || $canonicalExt === '') {
			$files->unlink($uploadedPath, $uploadsDir);

			return $this->jsonResponse(['ok' => false, 'error' => $this->_('Uploaded file is not a valid image.')], 400);
		}

		$destFilename = 'shot_' . bin2hex(random_bytes(8)) . '.' . $canonicalExt;
		$destPath = $uploadsDir . $destFilename;
		if (!$files->rename($uploadedPath, $destPath, ['limitPath' => $uploadsDir]) || !is_file($destPath)) {
			$files->unlink($uploadedPath, $uploadsDir);

			return $this->jsonResponse(['ok' => false, 'error' => $this->_('Failed to store uploaded screenshot.')], 500);
		}

		// Validate the persisted image path with a canonical extension; Sanitizer::validateFile() returns
		// null when no FileValidator handles a format (e.g. webp) and false only when a validator rejects it.
		$validationResult = $this->wire()->sanitizer->validateFile($destPath);
		if ($validationResult === false) {
			$files->unlink($destPath, $uploadsDir);
			$runtime->audit('profile.upload_screenshot', 'failed_validation', ['ext' => $canonicalExt]);

			return $this->jsonResponse(['ok' => false, 'error' => $this->_('Screenshot failed file security validation.')], 400);
		}

		$runtime->audit('profile.upload_screenshot', 'ok', ['file' => $destFilename, 'bytes' => $diskSize]);

		return $this->jsonResponse([
			'ok' => true,
			'filename' => $destFilename,
			'width' => (int) $imageInfo[0],
			'height' => (int) $imageInfo[1],
			'previewUrl' => $this->resolveAdminProcessRootUrl() . 'screenshot/?upload=' . rawurlencode($destFilename),
		]);
	}

	/**
	 * Stream an exported ZIP archive securely (`./download/?profile=<slug>` or `./download/<slug>`).
	 *
	 * @throws WirePermissionException
	 * @throws Wire404Exception
	 */
	public function ___executeDownload(): void
	{
		$runtime = $this->runtime();
		if (!$this->userHasAccess(self::PERMISSION_DOWNLOAD)) {
			$runtime->audit('profile.download', 'denied_rbac');
			throw new WirePermissionException($this->_('You do not have permission to download exported site profiles.'));
		}
		if ($this->isDemoMode()) {
			$runtime->audit('profile.download', 'denied_demo');
			throw new WirePermissionException($this->_('Profile downloads are disabled in demo mode.'));
		}

		$input = $this->wire()->input;
		$rawName = self::scalarString($input->get('profile') ?? $input->urlSegment2);
		$slug = ExportPlan::normalizeProfileSlug(basename($rawName, '.zip'));
		if ($slug === '') {
			throw new Wire404Exception($this->_('Profile not specified.'));
		}

		$repo = $runtime->repository();
		$summary = $repo->getProfileSummary($slug, false);
		$zipPath = $repo->resolveZipDownloadPath($slug);
		if ($summary === null || $zipPath === null) {
			$runtime->audit('profile.download', 'not_found', ['slug' => $slug]);
			throw new Wire404Exception($this->_('Requested site profile ZIP archive was not found.'));
		}

		if (!(bool) ($summary['hasManifest'] ?? false) && !$this->isSuperuser()) {
			$runtime->audit('profile.download', 'denied_superuser_missing_manifest', ['slug' => $slug]);
			throw new WirePermissionException($this->_('Superuser access is required to download profiles with missing metadata manifests.'));
		}

		if (
			((bool) ($summary['containsUsers'] ?? false) || (bool) ($summary['containsUnredactedSecrets'] ?? false))
			&& !$this->isSuperuser()
		) {
			$runtime->audit('profile.download', 'denied_superuser_sensitive', ['slug' => $slug]);
			throw new WirePermissionException($this->_('Superuser access is required to download profiles containing user accounts or unredacted secrets.'));
		}

		$runtime->audit('profile.download', 'ok', ['slug' => $slug, 'file' => basename($zipPath)]);
		$this->wire()->files->send($zipPath, [
			'exit' => true,
			'forceDownload' => true,
			'downloadFilename' => basename($zipPath),
			'limitPath' => $repo->getBasePath(),
		], [
			'cache-control' => 'private, no-store, no-cache, must-revalidate',
			'pragma' => 'no-cache',
			'x-content-type-options' => 'nosniff',
		]);
	}

	/**
	 * Stream a saved or freshly uploaded profile screenshot safely (`./screenshot/?profile=<slug>` or `?upload=<file>`).
	 *
	 * @throws WirePermissionException
	 * @throws Wire404Exception
	 */
	public function ___executeScreenshot(): void
	{
		if (!$this->userHasAccess(self::PERMISSION_VIEW)) {
			throw new WirePermissionException($this->_('Access denied.'));
		}

		$input = $this->wire()->input;
		$repo = $this->runtime()->repository();

		$uploadName = self::scalarString($input->get('upload'));
		$profileSlug = ExportPlan::normalizeProfileSlug(self::scalarString($input->get('profile')));

		$resolvedPath = $uploadName !== ''
			? $repo->resolveUploadedScreenshot($uploadName)
			: ($profileSlug !== '' ? $repo->resolveScreenshotPath($profileSlug) : null);

		if ($resolvedPath === null || !is_file($resolvedPath)) {
			throw new Wire404Exception($this->_('Screenshot not found.'));
		}

		$this->wire()->files->send($resolvedPath, [
			'exit' => true,
			'forceDownload' => false,
			'limitPath' => $repo->getBasePath(),
		], [
			'cache-control' => 'private, no-store, no-cache, must-revalidate',
			'pragma' => 'no-cache',
			'x-content-type-options' => 'nosniff',
		]);
	}

	/**
	 * Build categorized `AppShellNavSection[]` descriptors shared by the React sidebar
	 * and `___executeNavJSON()`.
	 *
	 * @return list<array{
	 *   id: string,
	 *   label: string,
	 *   items: list<array<string, mixed>>
	 * }>
	 */
	protected function buildNavSections(
		string $activeTab = '',
		string $baseUrl = '',
		int $profilesCount = 0,
		int $presetsCount = 0,
		int $secretCount = 0,
		int $verifiedCount = 0
	): array {
		$d = static fn(string $text): string => html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$cleanBase = rtrim(trim($baseUrl), '/');
		$base = $cleanBase !== '' ? $cleanBase . '/' : '';

		return [
			[
				'id' => 'export',
				'label' => $d($this->_('Export')),
				'items' => [
					[
						'id' => 'profiles',
						'key' => 'profiles',
						'label' => $d($this->_('Profiles Library')),
						'icon' => 'archive',
						'href' => $base,
						'badge' => $profilesCount > 0 ? $profilesCount : null,
						'badgeVariant' => $verifiedCount > 0 ? 'success' : 'muted',
						'active' => $activeTab === 'profiles',
					],
					[
						'id' => 'builder',
						'key' => 'builder',
						'label' => $d($this->_('Workbench')),
						'icon' => 'package-export',
						'href' => $base . 'builder/',
						'badge' => $secretCount > 0 ? $secretCount : null,
						'badgeVariant' => $secretCount > 0 ? 'warning' : 'muted',
						'active' => $activeTab === 'builder',
					],
				],
			],
			[
				'id' => 'automation',
				'label' => $d($this->_('Automation')),
				'items' => [
					[
						'id' => 'presets',
						'key' => 'presets',
						'label' => $d($this->_('Presets & CLI')),
						'icon' => 'bookmarks',
						'href' => $base . 'presets/',
						'badge' => $presetsCount,
						'badgeVariant' => 'muted',
						'active' => $activeTab === 'presets',
					],
				],
			],
		];
	}

	/**
	 * Render AdminTheme flyout navigation items for `Setup > Export Site Profile`.
	 *
	 * @param array<string, mixed> $options
	 * @return string|array<string, mixed>
	 */
	public function ___executeNavJSON(array $options = []): string|array
	{
		if (!$this->userHasAccess(self::PERMISSION_VIEW)) {
			throw new WirePermissionException($this->_('Access denied.'));
		}

		$runtime = $this->runtime();
		$profilesCount = count($runtime->repository()->listProfiles());
		$presetsCount = count($runtime->presetStore()->listPresets());

		return $this->buildAdminNavJSONFromSections(
			$this->buildNavSections('', '', $profilesCount, $presetsCount),
			array_merge($options, ['add' => null])
		);
	}

	/**
	 * Nested translation strings exposed to React `useTranslations('ProcessReactExportProfile')`
	 * and extracted into `languages/*.csv` by `LanguagePorter`.
	 *
	 * @return array<string, mixed>
	 */
	public function ___translations(): array
	{
		$d = static fn(string $text): string => html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

		return [
			'workspace' => [
				'title' => $d($this->_('Export Site Profile')),
				'subtitle' => $d($this->_('Audit your site, scrub credentials, package distributable profiles, and verify installer readiness.')),
				'demoPill' => $d($this->_('Demo Mode')),
				'refreshAudit' => $d($this->_('Refresh Audit')),
				'confirmLabel' => $d($this->_('Confirm')),
				'cliEquivalent' => $d($this->_('CLI Equivalent')),
				'tabProfiles' => $d($this->_('Profiles Library')),
				'sectionExport' => $d($this->_('Export')),
				'sectionAutomation' => $d($this->_('Automation')),
				'tabProfilesSubtitle' => $d($this->_('Browse, inspect, verify, download, or refresh existing exported site profiles.')),
				'tabBuilder' => $d($this->_('Workbench')),
				'tabBuilderSubtitle' => $d($this->_('Configure profile identity, scope, module packaging, secret scrubbing, and post-install tasks.')),
				'tabPresets' => $d($this->_('Presets & CLI')),
				'tabPresetsSubtitle' => $d($this->_('Apply built-in or saved JSON presets and automate exports from the CLI.')),
				'superuserRequired' => $d($this->_('Superuser only')),
				'readOnlyNotice' => $d($this->_('Read-only access: profile exports, downloads, and deletions are restricted.')),
			],
			'profiles' => [
				'totalProfiles' => $d($this->_('Exported Profiles')),
				'totalFootprint' => $d($this->_('Storage Footprint')),
				'verifiedCount' => $d($this->_('Verified Clean')),
				'activePresets' => $d($this->_('Saved Presets')),
				'emptyTitle' => $d($this->_('No Exported Profiles Yet')),
				'emptyDescription' => $d($this->_('Launch the Export Workbench to audit your site, scrub secrets, and create an installable ProcessWire profile.')),
				'startFirstExport' => $d($this->_('Open Export Workbench')),
				'tableHeading' => $d($this->_('Exported Site Profiles')),
				'tableDescription' => $d($this->_('Stored under site/assets/backups/export-profile/ with SHA-256 checksums and verification manifests.')),
				'colProfile' => $d($this->_('Profile')),
				'colArtifacts' => $d($this->_('Outputs')),
				'colSize' => $d($this->_('Size')),
				'colStatus' => $d($this->_('Verification')),
				'colUpdated' => $d($this->_('Updated')),
				'colActions' => $d($this->_('Actions')),
				'previewInstaller' => $d($this->_('Installer Preview')),
				'updateProfile' => $d($this->_('Quick Update')),
				'verifyProfile' => $d($this->_('Verify')),
				'downloadZip' => $d($this->_('Download ZIP')),
				'deleteProfile' => $d($this->_('Delete')),
				'deleteConfirmTitle' => $d($this->_('Delete Exported Profile "{name}"')),
				'deleteConfirmDesc' => $d($this->_('Permanently remove the directory, ZIP archive, and metadata files for site-{name}.')),
				'updateConfirmTitle' => $d($this->_('Re-export Profile "{name}"')),
				'updateConfirmDesc' => $d($this->_('Rebuild site-{name} using its stored export plan and latest database/asset state.')),
				'badgeVerified' => $d($this->_('Verified')),
				'badgeWarnings' => $d($this->_('Warnings')),
				'badgeFailed' => $d($this->_('Failed')),
				'badgeUnverified' => $d($this->_('Unverified')),
				'badgeSlim' => $d($this->_('Slim')),
				'badgeFull' => $d($this->_('Full Source')),
				'badgeUsersIncluded' => $d($this->_('Contains Users')),
				'badgeSecretsKept' => $d($this->_('Secrets Unscrubbed')),
				'sheetTitle' => $d($this->_('Installer & Verification Preview')),
				'sheetSubtitle' => $d($this->_('ProcessWire 3.x Installer Card & SHA-256 Digest')),
				'installerPreviewCardTitle' => $d($this->_('How This Profile Appears During ProcessWire Installation')),
				'checksumsHeading' => $d($this->_('SHA-256 Integrity Checksums')),
				'noScreenshot' => $d($this->_('No installer screenshot attached')),
				'loadIntoBuilder' => $d($this->_('Edit in Workbench')),
			],
			'builder' => [
				'presetBarLabel' => $d($this->_('Load Preset Recipe')),
				'applyPreset' => $d($this->_('Apply Preset')),
				'savePreset' => $d($this->_('Save as Preset')),
				'presetNamePlaceholder' => $d($this->_('Preset slug (e.g. agency-starter)')),
				'presetLabelPlaceholder' => $d($this->_('Display title')),
				'tabIdentity' => $d($this->_('1. Identity')),
				'tabScope' => $d($this->_('2. Scope')),
				'tabModules' => $d($this->_('3. Modules')),
				'tabDatabase' => $d($this->_('4. Database')),
				'tabConfig' => $d($this->_('5. Config')),
				'secIdentity' => $d($this->_('1. Identity & Installer Preview')),
				'secScope' => $d($this->_('2. Site Scope & Exclusions')),
				'secModules' => $d($this->_('3. Modules & Packaging')),
				'secDatabase' => $d($this->_('4. Database & Secret Scrubber')),
				'secConfigFinish' => $d($this->_('5. Config Diff & finish.php')),
				'fieldName' => $d($this->_('Profile Slug')),
				'fieldNameHint' => $d($this->_('Output directory: {dir}')),
				'fieldTitle' => $d($this->_('Profile Title')),
				'fieldSummary' => $d($this->_('Summary')),
				'fieldVersion' => $d($this->_('Version')),
				'fieldTarget' => $d($this->_('Output Target')),
				'targetBoth' => $d($this->_('Dir + ZIP')),
				'targetDirectory' => $d($this->_('Directory')),
				'targetZip' => $d($this->_('ZIP Only')),
				'screenshotLabel' => $d($this->_('Installer Screenshot (Optional)')),
				'screenshotHint' => $d($this->_('PNG, JPG, WEBP or GIF up to 5 MB. Recommended >= 760px wide.')),
				'uploadScreenshotBtn' => $d($this->_('Choose Screenshot')),
				'uploadingScreenshotBtn' => $d($this->_('Uploading...')),
				'uploadFailed' => $d($this->_('Screenshot upload failed.')),
				'clearScreenshot' => $d($this->_('Remove')),
				'chunkStartFailed' => $d($this->_('Failed to initialize export job.')),
				'chunkStepFailed' => $d($this->_('Export step failed.')),
				'chunkStepLimitExceeded' => $d($this->_('Export did not complete within the chunk step limit.')),
				'chunkExportFailed' => $d($this->_('Export failed.')),
				'chunkExecutionFailed' => $d($this->_('Export execution failed.')),
				'colDirectory' => $d($this->_('Directory')),
				'colFiles' => $d($this->_('Files')),
				'colSize' => $d($this->_('Size')),
				'colInclude' => $d($this->_('Include')),
				'colModule' => $d($this->_('Module')),
				'colMode' => $d($this->_('Mode')),
				'badgeUninstalled' => $d($this->_('Uninstalled')),
				'colLocation' => $d($this->_('Location')),
				'colKey' => $d($this->_('Key')),
				'colMaskedValue' => $d($this->_('Masked Value')),
				'colTable' => $d($this->_('Table')),
				'colCategory' => $d($this->_('Category')),
				'colRows' => $d($this->_('Rows')),
				'colPolicy' => $d($this->_('Policy')),
				'colProperty' => $d($this->_('Property')),
				'colValue' => $d($this->_('Value')),
				'colExport' => $d($this->_('Export')),
				'ariaIncludeDir' => $d($this->_('Include site/{path}/')),
				'ariaIncludeFile' => $d($this->_('Include {file}')),
				'ariaModuleMode' => $d($this->_('Source mode for {module}')),
				'ariaIncludeModule' => $d($this->_('Include module {module}')),
				'ariaKeepSecret' => $d($this->_('Keep raw secret {key}')),
				'ariaTablePolicy' => $d($this->_('Policy for table {table}')),
				'ariaIncludeConfig' => $d($this->_('Include $config->{property}')),
				'packagingModeLabel' => $d($this->_('Production Slim Packaging (omit tests, uncompiled TS/CSS, and dev configs; preserve vendor/ & dist/)')),
				'includeConfigDevExample' => $d($this->_('Generate clean config-dev.php.example template')),
				'includeComposerManifest' => $d($this->_('Generate composer-requirements.json dependency summary')),
				'pruneOrphansLabel' => $d($this->_('Prune orphan asset directories (missing pages and unreferenced UUID media)')),
				'customExclusionsLabel' => $d($this->_('Custom Glob Exclusions (relative to site/)')),
				'devSavingsBadge' => $d($this->_('Dev Junk Excluded: -{size} ({files} items)')),
				'siteDirsHeading' => $d($this->_('Site Directories')),
				'statusFilesHeading' => $d($this->_('Root Status & Bootstrap Files')),
				'modulesHeading' => $d($this->_('Installed & Site Modules')),
				'moduleSlim' => $d($this->_('Slim')),
				'moduleFull' => $d($this->_('Full')),
				'preserveModernEngineLabel' => $d($this->_('Preserve modern InnoDB + utf8mb4 engine & charset (recommended)')),
				'applyRowFiltersLabel' => $d($this->_('Apply module contributor row filters (exclude runtime logs, sessions, and submissions)')),
				'scrubSecretsLabel' => $d($this->_('Automatically scrub detected API keys, passwords, and tokens from install.sql')),
				'extrasHeading' => $d($this->_('Access Control & Users')),
				'extraPermissions' => $d($this->_('Include Permissions')),
				'extraRoles' => $d($this->_('Include Roles')),
				'extraUsers' => $d($this->_('Include Users & Passwords (Superuser only)')),
				'tablesHeading' => $d($this->_('Database Table Policies')),
				'categoryCore' => $d($this->_('Core')),
				'categoryField' => $d($this->_('Field')),
				'categoryModule' => $d($this->_('Module')),
				'categoryOperational' => $d($this->_('Operational')),
				'categoryTestArtifact' => $d($this->_('Test Artifact')),
				'policyData' => $d($this->_('Data')),
				'policySchemaOnly' => $d($this->_('Schema')),
				'policyExclude' => $d($this->_('Exclude')),
				'secretsHeading' => $d($this->_('Detected Secrets & Credentials')),
				'secretsEmpty' => $d($this->_('No exposed secrets detected across config, modules, or contributor records.')),
				'secretKeepLabel' => $d($this->_('Keep raw value')),
				'configDiffsHeading' => $d($this->_('Unique site/config.php Properties')),
				'configDiffsEmpty' => $d($this->_('No custom differences detected between site/config.php and wire/config.php.')),
				'sensitiveMaskedBadge' => $d($this->_('Masked')),
				'finishTasksHeading' => $d($this->_('Post-Install finish.php Tasks')),
				'taskClearCaches' => $d($this->_('Clear exported WireCache entries on install')),
				'taskRefreshModules' => $d($this->_('Refresh ProcessWire module cache on install')),
				'customFinishPhpLabel' => $d($this->_('Custom PHP Post-Install Snippet (Superuser only)')),
				'railTitle' => $d($this->_('Pre-flight Summary')),
				'railPayloadSize' => $d($this->_('Estimated Files Payload')),
				'railJunkSaved' => $d($this->_('Dev Junk Stripped')),
				'railTablesCount' => $d($this->_('Database Tables')),
				'railSecretsStatus' => $d($this->_('Secret Hygiene')),
				'railSecretsScrubbed' => $d($this->_('{count} scrubbed')),
				'railSecretsExposed' => $d($this->_('{count} kept raw')),
				'railWarningsHeading' => $d($this->_('Pre-flight Notices')),
				'startExportBtn' => $d($this->_('Build & Verify Profile')),
				'queueExportBtn' => $d($this->_('Queue Background Export')),
				'runningExportBtn' => $d($this->_('Exporting ({percent}%)...')),
				'progressHeading' => $d($this->_('Export Pipeline Progress')),
				'stepPreflight' => $d($this->_('Pre-flight & Metadata')),
				'stepConfig' => $d($this->_('Config & Manifests')),
				'stepDatabase' => $d($this->_('Database & Secret Scrubbing')),
				'stepFiles' => $d($this->_('Site Files & Orphan Pruning')),
				'stepFinish' => $d($this->_('Post-Install Script')),
				'stepArchiveVerify' => $d($this->_('Archive & Verification Doctor')),
			],
			'presets' => [
				'description' => $d($this->_('Reusable recipes stored in site/profiles/*.json for deterministic admin exports and CI/CD pipelines.')),
				'builtInBadge' => $d($this->_('Built-in')),
				'customBadge' => $d($this->_('Saved JSON')),
				'badgeScrub' => $d($this->_('Scrub')),
				'loadInBuilder' => $d($this->_('Open in Workbench')),
				'deletePreset' => $d($this->_('Delete Preset')),
				'deleteConfirmTitle' => $d($this->_('Delete Preset "{name}"')),
				'deleteConfirmDesc' => $d($this->_('Remove site/profiles/{name}.json from disk.')),
				'cliHeading' => $d($this->_('ProcessWire Console Commands')),
				'cliStepAudit' => $d($this->_('1. Pre-flight Audit')),
				'cliStepExport' => $d($this->_('2. Export Profile')),
				'cliStepVerify' => $d($this->_('3. Verify Integrity & Secrets')),
				'cliStepList' => $d($this->_('4. List Profiles & Presets')),
			],
			'feedback' => [
				'completed' => $d($this->_('Operation Completed')),
				'failed' => $d($this->_('Operation Failed')),
			],
		];
	}

	/**
	 * Ensure permissions and backup directories exist idempotently on install.
	 */
	public function ___install(): void
	{
		parent::___install();

		$this->runtime()->repository()->ensureDirectories();

		$permissions = $this->wire()->permissions;
		$sanitizer = $this->wire()->sanitizer;
		/** @var array<string, mixed> $info */
		$info = require __DIR__ . '/ProcessReactExportProfile.info.php';
		$declared = is_array($info['permissions'] ?? null) ? $info['permissions'] : [];
		foreach ($declared as $permName => $permTitle) {
			$rawName = trim((string) $permName);
			$cleanName = $sanitizer->pageNameUTF8($rawName);
			if ($cleanName === '' || ctype_digit($cleanName)) {
				continue;
			}
			$existing = $permissions->get('name=' . $sanitizer->selectorValue($cleanName));
			if (!$existing || !$existing->id || (string) $existing->name !== $cleanName) {
				$perm = $permissions->add($cleanName);
				$perm->title = (string) $permTitle;
				$permissions->save($perm);
			}
		}
	}

	/**
	 * Remove all module-owned directories, caches, logs, and permissions cleanly on uninstall.
	 */
	public function ___uninstall(): void
	{
		$this->workspaceRegistered = false;
		if ($this->wire()->modules->isInstalled('React')) {
			React::forgetSharedWorkspace('export-profile');
			React::forgetSharedWidget('export-profile-overview');
			React::forgetDeferredRegistrations($this);
		}

		$repo = $this->runtime()->repository();
		$basePath = $repo->getBasePath();
		if (is_dir($basePath)) {
			$repo->recursiveRemoveDir($basePath);
		}

		$this->wire()->log->delete(self::AUDIT_LOG_CHANNEL);
		$this->wire()->cache->delete(ExportProfileRuntime::CACHE_NAMESPACE . '*');

		$permissions = $this->wire()->permissions;
		$sanitizer = $this->wire()->sanitizer;
		/** @var array<string, mixed> $info */
		$info = require __DIR__ . '/ProcessReactExportProfile.info.php';
		$declared = is_array($info['permissions'] ?? null) ? $info['permissions'] : [];
		foreach (array_keys($declared) as $permName) {
			$rawName = trim((string) $permName);
			$cleanName = $sanitizer->pageNameUTF8($rawName);
			if ($cleanName === '' || ctype_digit($cleanName)) {
				continue;
			}
			$safePermName = $sanitizer->selectorValue($cleanName);
			foreach ($permissions->find("name={$safePermName}, include=all") as $perm) {
				if ($perm && $perm->id && (string) $perm->name === $cleanName) {
					$permissions->delete($perm);
				}
			}
		}
		$this->wire()->pages->uncacheAll();

		parent::___uninstall();
	}

	/**
	 * Render the Inertia React workspace for a specific tab, executing any posted mutation first.
	 *
	 * @throws WirePermissionException
	 */
	protected function renderTab(string $tab): string
	{
		$runtime = $this->runtime();
		if (!$this->userHasAccess(self::PERMISSION_VIEW)) {
			$runtime->audit('workspace.view', 'denied_rbac', ['tab' => $tab]);
			throw new WirePermissionException($this->_('Access denied.'));
		}

		$requestPayload = $this->extractRequestPayload();
		$requestedTab = trim(self::scalarString($requestPayload['tab'] ?? $this->wire()->input->get('tab'), $tab));
		if (in_array($requestedTab, ['profiles', 'builder', 'presets'], true)) {
			$tab = $requestedTab;
		}
		$action = trim(self::scalarString($requestPayload['action'] ?? null));
		$feedback = null;

		if ($this->lastPayloadError !== null) {
			$feedback = [
				'ok' => false,
				'action' => 'request',
				'message' => $this->lastPayloadError['message'],
				'timestamp' => date('H:i:s'),
			];
		} elseif ($action !== '') {
			if (!$this->verifyActionCsrf($requestPayload)) {
				$feedback = [
					'ok' => false,
					'action' => $action,
					'message' => $this->_('Invalid or missing CSRF token. Please refresh and try again.'),
					'timestamp' => date('H:i:s'),
				];
			} else {
				$result = $this->handleWorkspaceMutation($action, $requestPayload);
				$feedback = [
					'ok' => (bool) ($result['ok'] ?? false),
					'action' => $action,
					'message' => self::scalarString($result['message'] ?? null),
					'details' => self::scalarString($result['details'] ?? null),
					'timestamp' => date('H:i:s'),
				];
				if (isset($result['tab']) && is_string($result['tab']) && in_array($result['tab'], ['profiles', 'builder', 'presets'], true)) {
					$tab = $result['tab'];
				}
			}
		}

		$forceRefresh = (string) $this->wire()->input->get('refresh') === '1';
		$rules = $this->collectAllRules();
		$auditReport = $runtime->getCachedAudit($forceRefresh, $rules);
		$defaultPlan = $runtime->buildDefaultPlan($auditReport, $rules);

		$isSuperuser = $this->isSuperuser();
		$auditPayload = $runtime->redactPathsForNonSuperuser($auditReport, $isSuperuser);

		$rootUrl = $this->resolveAdminProcessRootUrl();
		$csrf = $this->wire()->session->CSRF;

		$props = [
			'title' => $this->_('Export Site Profile'),
			'activeTab' => $tab,
			'rootUrl' => $rootUrl,
			'actionUrl' => $rootUrl . 'action/',
			'chunkUrl' => $rootUrl . 'chunk/',
			'uploadUrl' => $rootUrl . 'upload/',
			'downloadUrl' => $rootUrl . 'download/',
			'screenshotUrl' => $rootUrl . 'screenshot/',
			'isDemoMode' => $this->isDemoMode(),
			'isSuperuser' => $isSuperuser,
			'canRun' => $this->userHasAccess(self::PERMISSION_RUN) && !$this->isDemoMode(),
			'canDownload' => $this->userHasAccess(self::PERMISSION_DOWNLOAD) && !$this->isDemoMode(),
			'canDelete' => $this->userHasAccess(self::PERMISSION_DELETE) && !$this->isDemoMode(),
			'queueAvailable' => $runtime->isConsoleQueueAvailable(),
			'profiles' => $profiles = $runtime->repository()->listProfiles(),
			'presets' => $presets = $runtime->presetStore()->listPresets(),
			'navSections' => $this->buildNavSections(
				$tab,
				$rootUrl,
				count($profiles),
				count($presets),
				(int) ($auditPayload['metrics']['secretCount'] ?? 0),
				count(array_filter($profiles, static fn(array $p): bool => ($p['verificationStatus'] ?? '') === 'verified'))
			),
			'audit' => $auditPayload,
			'defaultPlan' => $defaultPlan->toArray(),
			'contributorFinishSteps' => $rules->getFinishSteps(),
			'feedback' => $feedback,
			'csrf' => [
				'name' => (string) $csrf->getTokenName(),
				'value' => (string) $csrf->getTokenValue(),
			],
		];

		return (string) $this->inertiaRender('ReactExportProfile/Workspace', $props);
	}

	/**
	 * Handle non-chunked Inertia POST workspace actions.
	 *
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	protected function handleWorkspaceMutation(string $action, array $payload): array
	{
		$runtime = $this->runtime();

		if ($this->isDemoMode()) {
			$runtime->audit('workspace.action', 'denied_demo', ['action' => $action]);

			return [
				'ok' => false,
				'message' => $this->_('Profile mutations are disabled in demo mode.'),
			];
		}

		if ($action === 'delete_profile') {
			if (!$this->userHasAccess(self::PERMISSION_DELETE)) {
				$runtime->audit('profile.delete', 'denied_rbac');

				return ['ok' => false, 'message' => $this->_('You do not have permission to delete exported profiles.')];
			}
			$slug = ExportPlan::normalizeProfileSlug(self::scalarString($payload['slug'] ?? null));
			if ($slug === '' || !$runtime->repository()->deleteProfile($slug)) {
				return ['ok' => false, 'message' => $this->_('Profile could not be deleted or was not found.')];
			}
			$runtime->audit('profile.delete', 'ok', ['slug' => $slug]);

			return ['ok' => true, 'message' => sprintf($this->_('Deleted profile site-%s.'), $slug)];
		}

		if (!$this->userHasAccess(self::PERMISSION_RUN)) {
			$runtime->audit('workspace.action', 'denied_rbac', ['action' => $action]);

			return ['ok' => false, 'message' => $this->_('You do not have permission to run export actions.')];
		}

		if ($action === 'verify_profile') {
			$slug = ExportPlan::normalizeProfileSlug(self::scalarString($payload['slug'] ?? null));
			$existingSummary = $runtime->repository()->getProfileSummary($slug, false);
			$canPersistMetadata = $this->isSuperuser()
				|| (
					$existingSummary !== null
					&& (bool) ($existingSummary['hasManifest'] ?? false)
					&& !(bool) ($existingSummary['containsUsers'] ?? false)
					&& !(bool) ($existingSummary['containsUnredactedSecrets'] ?? false)
				);
			$verified = $runtime->verifyProfile($slug, $canPersistMetadata);
			if ($verified === null) {
				return ['ok' => false, 'message' => $this->_('Exported profile not found.')];
			}
			$verification = $verified['verification'];
			$runtime->audit('profile.verify', $verification['ok'] ? 'ok' : 'failed', ['slug' => $slug]);

			return [
				'ok' => $verification['ok'],
				'message' => $verification['ok']
					? sprintf($this->_('Profile site-%s passed all verification checks.'), $slug)
					: sprintf($this->_('Profile site-%s verification reported issues.'), $slug),
			];
		}

		if ($action === 'quick_update') {
			$slug = ExportPlan::normalizeProfileSlug(self::scalarString($payload['slug'] ?? null));
			$savedPlan = $runtime->repository()->readSavedPlan($slug);
			if ($savedPlan === null) {
				return ['ok' => false, 'message' => $this->_('No saved export plan found for this profile.')];
			}
			$plan = ExportPlan::fromArray($savedPlan);
			$plan->name = $slug;
			$validationErrors = $runtime->validatePlan($plan);
			if ($validationErrors !== []) {
				return ['ok' => false, 'message' => implode(' ', $validationErrors)];
			}
			try {
				$this->assertCanRunPlan($plan);
			} catch (WirePermissionException $e) {
				return ['ok' => false, 'message' => $e->getMessage()];
			}
			$rules = $this->collectAllRules();
			try {
				$result = $runtime->runner()->runAll($plan, $rules, $this->isSuperuser() && trim($plan->customFinishPhp) !== '', basename(__DIR__));
			} catch (\Throwable $e) {
				$runtime->audit('profile.quick_update', 'exception', ['slug' => $slug, 'error' => $e->getMessage()]);
				return ['ok' => false, 'message' => $this->_('Profile update failed.')];
			}
			$ok = ($result['status'] ?? '') === 'completed';
			if ($ok) {
				$runtime->invalidateAuditCache();
			}
			$runtime->audit('profile.quick_update', $ok ? 'ok' : 'failed', ['slug' => $slug]);

			return [
				'ok' => $ok,
				'message' => $ok
					? sprintf($this->_('Updated site-%s successfully.'), $slug)
					: self::scalarString($result['error'] ?? null, $this->_('Profile update failed.')),
			];
		}

		if ($action === 'queue_export') {
			$rawPlan = is_array($payload['plan'] ?? null) ? $payload['plan'] : [];
			$plan = ExportPlan::fromArray($rawPlan);
			try {
				$this->assertCanRunPlan($plan);
			} catch (WirePermissionException $e) {
				return ['ok' => false, 'message' => $e->getMessage()];
			}
			$errors = $runtime->validatePlan($plan);
			if ($errors !== []) {
				return ['ok' => false, 'message' => implode(' ', $errors)];
			}
			$queued = $runtime->dispatchQueueExport($plan, $this->isSuperuser() && trim($plan->customFinishPhp) !== '');

			return [
				'ok' => $queued['ok'],
				'message' => $queued['message'],
				'tab' => 'builder',
			];
		}

		if ($action === 'save_preset') {
			$slug = self::scalarString($payload['preset_slug'] ?? null);
			$label = self::scalarString($payload['preset_label'] ?? null);
			$description = self::scalarString($payload['preset_description'] ?? null);
			$rawPlan = is_array($payload['plan'] ?? null) ? $payload['plan'] : [];
			$planObj = ExportPlan::fromArray($rawPlan);
			try {
				$this->assertCanRunPlan($planObj);
			} catch (WirePermissionException $e) {
				$runtime->audit('preset.save', 'denied_privilege', ['slug' => $slug, 'message' => $e->getMessage()]);

				return ['ok' => false, 'message' => $e->getMessage(), 'tab' => 'presets'];
			}
			$res = $runtime->presetStore()->savePreset($slug, $label, $description, $rawPlan);
			if ($res['ok']) {
				$runtime->audit('preset.save', 'ok', ['slug' => $res['slug']]);
			}

			return [
				'ok' => $res['ok'],
				'message' => $res['ok']
					? sprintf($this->_('Saved preset "%s" to site/profiles/%s.json.'), $res['slug'], $res['slug'])
					: $res['error'],
				'tab' => 'presets',
			];
		}

		if ($action === 'delete_preset') {
			$slug = self::scalarString($payload['slug'] ?? null);
			$deleted = $runtime->presetStore()->deletePreset($slug);
			$runtime->audit('preset.delete', $deleted ? 'ok' : 'failed', ['slug' => $slug]);

			return [
				'ok' => $deleted,
				'message' => $deleted
					? sprintf($this->_('Deleted preset "%s".'), $slug)
					: $this->_('Preset file could not be deleted (built-in presets cannot be deleted).'),
				'tab' => 'presets',
			];
		}

		return ['ok' => false, 'message' => $this->_('Unknown action requested.')];
	}

	/**
	 * Enforce Superuser privileges for sensitive plan operations (`users`, disabling secret scrub, custom finish PHP).
	 *
	 * @throws WirePermissionException
	 */
	protected function assertCanRunPlan(ExportPlan $plan): void
	{
		if ($this->isSuperuser() || !$plan->requiresSuperuser()) {
			return;
		}

		if (in_array('users', $plan->extras, true)) {
			throw new WirePermissionException($this->_('Superuser access is required to export user accounts and password hashes.'));
		}
		if (!$plan->scrubSecrets || $plan->secretKeepAllowlist !== []) {
			throw new WirePermissionException($this->_('Superuser access is required to disable or bypass secret scrubbing.'));
		}

		throw new WirePermissionException($this->_('Superuser access is required to include custom PHP code in install/finish.php.'));
	}

	private function registerWorkspace(): void
	{
		if ($this->workspaceRegistered) {
			return;
		}
		$this->workspaceRegistered = true;

		React::deferModuleRegistration(
			$this,
			function (React $workspace): void {
				$workspace->registerWorkspace([
					'id' => 'export-profile',
					'title' => $this->_('Export Site Profile'),
					'description' => $this->_('Audit, scrub credentials, package, and verify installable ProcessWire site profiles.'),
					'icon' => 'package-export',
					'process' => 'ProcessReactExportProfile',
					'component' => 'ReactExportProfile/Workspace',
					'category' => $this->_('System'),
					'order' => 65,
					'permission' => self::PERMISSION_VIEW,
					'scripts' => $this->getModuleScriptAssets(),
					'styles' => $this->getModuleStyleAssets(),
					'statsCallback' => function (): array {
						$profiles = $this->runtime()->repository()->listProfiles();
						$verified = count(array_filter(
							$profiles,
							static fn(array $p): bool => ($p['verificationStatus'] ?? '') === 'verified',
						));

						return [
							[
								'label' => $this->_('Profiles'),
								'value' => (string) count($profiles),
								'tone' => count($profiles) > 0 ? 'primary' : 'muted',
							],
							[
								'label' => $this->_('Verified'),
								'value' => (string) $verified,
								'tone' => $verified > 0 ? 'success' : 'muted',
							],
						];
					},
				]);
			},
			function (React $workspace): void {
				$workspace->registerWidget([
					'id' => 'export-profile-overview',
					'workspaceId' => 'export-profile',
					'title' => $this->_('Site Profile Exporter'),
					'subtitle' => $this->_('Installable site profile packages and export presets'),
					'icon' => 'package-export',
					'size' => 'md',
					'order' => 65,
					'permission' => self::PERMISSION_VIEW,
					'dataCallback' => function () use ($workspace): array {
						$runtime = $this->runtime();
						$profiles = $runtime->repository()->listProfiles();
						$presets = $runtime->presetStore()->listPresets();
						$baseUrl = rtrim($workspace->workspaces()->resolveUrl('export-profile'), '/') . '/';
						$verified = count(array_filter(
							$profiles,
							static fn(array $p): bool => ($p['verificationStatus'] ?? '') === 'verified',
						));
						$latest = $profiles[0] ?? null;

						$items = [];
						foreach (array_slice($profiles, 0, 3) as $profile) {
							$status = (string) ($profile['verificationStatus'] ?? 'unverified');
							$items[] = [
								'id' => 'prof-' . (string) $profile['slug'],
								'title' => mb_strimwidth((string) $profile['title'], 0, 42, '…'),
								'subtitle' => sprintf('%s • %s', mb_strimwidth((string) $profile['dirName'], 0, 28, '…'), (string) $profile['totalFormatted']),
								'badge' => strtoupper($status),
								'badgeVariant' => $status === 'verified' ? 'success' : ($status === 'failed' ? 'danger' : 'warning'),
								'icon' => 'archive',
								'href' => $baseUrl,
							];
						}

						return [
							'status' => [
								'label' => is_array($latest)
									? sprintf($this->_('Latest: %s'), mb_strimwidth((string) $latest['dirName'], 0, 22, '…'))
									: $this->_('Ready for Export'),
								'tone' => 'primary',
								'detail' => sprintf($this->_('%d preset(s)'), count($presets)),
							],
							'metrics' => [
								['label' => $this->_('Profiles'), 'value' => (string) count($profiles), 'tone' => 'primary'],
								['label' => $this->_('Verified'), 'value' => (string) $verified, 'tone' => 'success'],
								['label' => $this->_('Presets'), 'value' => (string) count($presets), 'tone' => 'muted'],
							],
							'items' => $items,
							'actions' => [
								['label' => $this->_('Open Workbench'), 'href' => $baseUrl . 'builder/', 'icon' => 'package-export', 'variant' => 'primary'],
								['label' => $this->_('Profiles'), 'href' => $baseUrl, 'icon' => 'archive', 'variant' => 'outline'],
							],
						];
					},
				]);
			},
		);
	}

	private function collectAllRules(): MergedContributorRules
	{
		return $this->runtime()->collectRulesWithModuleHook();
	}

	private function userHasAccess(string $permission): bool
	{
		$user = $this->wire()->user;
		if ($user->isGuest() || !$user->isLoggedin()) {
			return false;
		}
		if ($user->isSuperuser()) {
			return true;
		}

		return $user->hasPermission(self::PERMISSION_VIEW) && $user->hasPermission($permission);
	}

	private function isSuperuser(): bool
	{
		$user = $this->wire()->user;

		return $user->isLoggedin() && $user->isSuperuser();
	}

	private function isDemoMode(): bool
	{
		return (bool) $this->wire()->config->demo;
	}

	/**
	 * Verify ProcessWire CSRF token on mutating submissions.
	 *
	 * @param array<string, mixed> $requestPayload
	 */
	protected function verifyActionCsrf(array $requestPayload): bool
	{
		try {
			$csrf = $this->wire()->session->CSRF;
			$expectedName = (string) $csrf->getTokenName();
			$expectedValue = (string) $csrf->getTokenValue();
			if ($expectedValue === '') {
				return false;
			}

			if (array_key_exists('_token', $requestPayload) || ($expectedName !== '' && array_key_exists($expectedName, $requestPayload))) {
				$supplied = self::scalarString($requestPayload['_token'] ?? ($expectedName !== '' ? ($requestPayload[$expectedName] ?? null) : null));

				return $supplied !== '' && hash_equals($expectedValue, $supplied);
			}

			$headerToken = self::scalarString($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
			if ($headerToken !== '') {
				return hash_equals($expectedValue, $headerToken);
			}

			$xsrfToken = self::scalarString($_SERVER['HTTP_X_XSRF_TOKEN'] ?? null);
			if ($xsrfToken !== '') {
				$decodedXsrf = rawurldecode($xsrfToken);

				return hash_equals($expectedValue, $xsrfToken) || hash_equals($expectedValue, $decodedXsrf);
			}

			return (bool) $csrf->hasValidToken('', false);
		} catch (\Throwable) {
			return false;
		}
	}

	protected function readRawJsonBody(): string
	{
		$raw = @file_get_contents('php://input', false, null, 0, self::MAX_JSON_BODY_BYTES + 1);

		return is_string($raw) ? $raw : '';
	}

	/**
	 * @return array<string, mixed>
	 */
	protected function extractRequestPayload(): array
	{
		$this->lastPayloadError = null;
		$method = strtoupper(trim($this->wire()->input->requestMethod()));
		if ($method !== 'POST') {
			return [];
		}

		$payload = [];
		$input = $this->wire()->input;
		if ($input->post->count() > 0) {
			$postArray = $input->post->getArray();
			if (count($postArray, COUNT_RECURSIVE) > self::MAX_JSON_ELEMENTS) {
				$this->lastPayloadError = [
					'code' => 'payload_too_large',
					'status' => 413,
					'message' => sprintf($this->_('Request payload exceeds maximum element limit (%d).'), self::MAX_JSON_ELEMENTS),
				];

				return [];
			}
			foreach ($postArray as $k => $v) {
				$payload[(string) $k] = $v;
			}
		}

		$contentType = self::scalarString($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? null);
		if (stripos($contentType, 'application/json') !== false) {
			$rawBody = $this->readRawJsonBody();
			if (strlen($rawBody) > self::MAX_JSON_BODY_BYTES) {
				$this->lastPayloadError = [
					'code' => 'payload_too_large',
					'status' => 413,
					'message' => sprintf($this->_('JSON request body exceeds maximum size limit (%d bytes).'), self::MAX_JSON_BODY_BYTES),
				];

				return [];
			}
			if (trim($rawBody) !== '') {
				try {
					$decoded = json_decode($rawBody, true, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
				} catch (\JsonException) {
					$this->lastPayloadError = [
						'code' => 'invalid_json',
						'status' => 400,
						'message' => $this->_('Malformed JSON request body.'),
					];

					return [];
				}
				if (!is_array($decoded)) {
					$this->lastPayloadError = [
						'code' => 'invalid_json',
						'status' => 400,
						'message' => $this->_('Malformed JSON request body.'),
					];

					return [];
				}
				if (count($decoded, COUNT_RECURSIVE) > self::MAX_JSON_ELEMENTS) {
					$this->lastPayloadError = [
						'code' => 'payload_too_large',
						'status' => 413,
						'message' => sprintf($this->_('Request payload exceeds maximum element limit (%d).'), self::MAX_JSON_ELEMENTS),
					];

					return [];
				}
				foreach ($decoded as $k => $v) {
					$payload[(string) $k] = $v;
				}
			}
		}

		return $payload;
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function jsonResponse(array $data, int $statusCode = 200): string
	{
		if (!headers_sent()) {
			http_response_code($statusCode);
			header('Content-Type: application/json; charset=utf-8');
			header('X-Content-Type-Options: nosniff');
			header('Cache-Control: private, no-store');
		}

		$encoded = json_encode(
			$data,
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);
		$output = is_string($encoded) ? $encoded : '{"ok":false,"error":"JSON encoding failure"}';

		if (PHP_SAPI !== 'cli' && !$this->wire()->config->ajax) {
			echo $output;
			exit;
		}

		return $output;
	}

	private static function scalarString(mixed $value, string $default = ''): string
	{
		if (is_string($value)) {
			return $value;
		}
		if (is_int($value) || is_float($value)) {
			return (string) $value;
		}
		if (is_bool($value)) {
			return $value ? '1' : '0';
		}

		return $default;
	}
}
