<?php

declare(strict_types=1);

namespace Totoglu\ProcessReactExportProfile\Storage;

use ProcessWire\Wire;
use Totoglu\ProcessReactExportProfile\Plan\ExportPlan;

/**
 * Manages reusable profile export presets stored in `site/profiles/*.json`
 * alongside built-in starter recipes (`public-starter`, `client-handoff`, `internal-clone`).
 */
class PresetStore extends Wire
{
	/** @var list<string> */
	public const array BUILT_IN_SLUGS = [
		'public-starter',
		'client-handoff',
		'internal-clone',
	];

	private ?string $dirOverride;

	public function __construct(?string $dirOverride = null)
	{
		parent::__construct();
		$this->dirOverride = $dirOverride !== null ? rtrim($dirOverride, '/\\') . '/' : null;
	}

	public function getProfilesDir(): string
	{
		if ($this->dirOverride !== null) {
			return $this->dirOverride;
		}

		return rtrim((string) $this->wire()->config->paths->site, '/\\') . '/profiles/';
	}

	/**
	 * List all built-in and user-saved presets.
	 *
	 * @return list<array{slug: string, label: string, description: string, builtIn: bool, updatedAt: string, plan: array<string, mixed>}>
	 */
	public function listPresets(): array
	{
		$presets = $this->builtInPresets();
		$bySlug = [];
		foreach ($presets as $preset) {
			$bySlug[$preset['slug']] = $preset;
		}

		$dir = $this->getProfilesDir();
		if (is_dir($dir) && !is_link($dir)) {
			$realDir = realpath($dir);
			if ($realDir !== false) {
				$prefix = rtrim($realDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
				$files = scandir($realDir);
				if (is_array($files)) {
					sort($files);
					foreach ($files as $file) {
						if (!str_ends_with($file, '.json') || str_starts_with($file, '.')) {
							continue;
						}
						$slug = substr($file, 0, -5);
						if (!self::isValidSlug($slug) || in_array($slug, self::BUILT_IN_SLUGS, true)) {
							continue;
						}
						$full = $realDir . DIRECTORY_SEPARATOR . $file;
						if (!is_file($full) || is_link($full)) {
							continue;
						}
						$realFile = realpath($full);
						if ($realFile === false || !str_starts_with($realFile, $prefix)) {
							continue;
						}
						$decoded = json_decode((string) file_get_contents($realFile), true);
						if (!is_array($decoded) || !is_array($decoded['plan'] ?? null)) {
							continue;
						}
						$plan = ExportPlan::fromArray($decoded['plan']);
						$bySlug[$slug] = [
							'slug' => $slug,
							'label' => is_string($decoded['label'] ?? null) && trim($decoded['label']) !== ''
								? trim($decoded['label'])
								: $slug,
							'description' => is_string($decoded['description'] ?? null) ? trim($decoded['description']) : '',
							'builtIn' => false,
							'updatedAt' => is_string($decoded['updatedAt'] ?? null)
								? $decoded['updatedAt']
								: gmdate('Y-m-d H:i:s', (int) (@filemtime($realFile) ?: time())) . ' UTC',
							'plan' => $plan->toArray(),
						];
					}
				}
			}
		}

		return array_values($bySlug);
	}

	/**
	 * Load a single preset by slug (checking disk first, then built-in recipes).
	 *
	 * @return array{slug: string, label: string, description: string, builtIn: bool, updatedAt: string, plan: array<string, mixed>}|null
	 */
	public function getPreset(string $slug): ?array
	{
		$clean = self::normalizeSlug($slug);
		if ($clean === '') {
			return null;
		}
		foreach ($this->listPresets() as $preset) {
			if ($preset['slug'] === $clean) {
				return $preset;
			}
		}

		return null;
	}

	/**
	 * Save a preset JSON file into `site/profiles/<slug>.json`.
	 *
	 * @param array<string, mixed> $planData
	 * @return array{ok: bool, slug: string, path: string, error: string}
	 */
	public function savePreset(string $slug, string $label, string $description, array $planData): array
	{
		$clean = self::normalizeSlug($slug);
		if ((bool) $this->wire()->config->demo) {
			return ['ok' => false, 'slug' => $clean, 'path' => '', 'error' => 'Preset mutations are disabled in demo mode.'];
		}
		if (!self::isValidSlug($clean)) {
			return ['ok' => false, 'slug' => '', 'path' => '', 'error' => $this->_('Invalid preset slug. Use lowercase alphanumeric characters and hyphens.')];
		}
		if (in_array($clean, self::BUILT_IN_SLUGS, true)) {
			return ['ok' => false, 'slug' => $clean, 'path' => '', 'error' => $this->_('Built-in preset slugs cannot be overwritten. Choose a custom slug.')];
		}

		$dir = $this->getProfilesDir();
		if (!is_dir($dir) && !$this->wire()->files->mkdir($dir, true) && !is_dir($dir)) {
			return ['ok' => false, 'slug' => $clean, 'path' => '', 'error' => $this->_('Unable to create site/profiles directory.')];
		}

		$realDir = realpath($dir);
		if ($realDir === false || is_link($dir)) {
			return ['ok' => false, 'slug' => $clean, 'path' => '', 'error' => $this->_('Invalid site/profiles directory path.')];
		}

		$targetPath = $realDir . DIRECTORY_SEPARATOR . $clean . '.json';
		if (is_link($targetPath)) {
			return ['ok' => false, 'slug' => $clean, 'path' => '', 'error' => $this->_('Target preset path cannot be a symlink.')];
		}

		$plan = ExportPlan::fromArray($planData);
		$payload = [
			'slug' => $clean,
			'label' => trim($label) !== '' ? trim($label) : ucwords(str_replace('-', ' ', $clean)),
			'description' => trim($description),
			'updatedAt' => gmdate('Y-m-d H:i:s') . ' UTC',
			'plan' => $plan->toArray(),
		];

		$encoded = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		if (!is_string($encoded) || !ProfileRepository::writeFileAtomically($targetPath, $encoded . "\n", $this->wire()->files)) {
			return ['ok' => false, 'slug' => $clean, 'path' => '', 'error' => $this->_('Failed to write preset file.')];
		}

		return ['ok' => true, 'slug' => $clean, 'path' => $targetPath, 'error' => ''];
	}

	/**
	 * Delete a user-saved preset from `site/profiles/`. Built-in presets cannot be deleted.
	 */
	public function deletePreset(string $slug): bool
	{
		if ((bool) $this->wire()->config->demo) {
			return false;
		}
		$clean = self::normalizeSlug($slug);
		if (!self::isValidSlug($clean) || in_array($clean, self::BUILT_IN_SLUGS, true)) {
			return false;
		}
		$dir = $this->getProfilesDir();
		$realDir = realpath($dir);
		if ($realDir === false || is_link($dir)) {
			return false;
		}
		$prefix = rtrim($realDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
		$candidate = $realDir . DIRECTORY_SEPARATOR . $clean . '.json';
		if (!is_file($candidate) || is_link($candidate)) {
			return false;
		}
		$realFile = realpath($candidate);
		if ($realFile === false || !str_starts_with($realFile, $prefix)) {
			return false;
		}

		return $this->wire()->files->unlink($realFile, $realDir);
	}

	public static function normalizeSlug(string $raw): string
	{
		$clean = strtolower(trim($raw));
		$clean = preg_replace('/[^a-z0-9-]+/', '-', $clean) ?? '';

		return trim(preg_replace('/-+/', '-', $clean) ?? '', '-');
	}

	public static function isValidSlug(string $slug): bool
	{
		return preg_match('/^[a-z0-9][a-z0-9-]{1,62}$/', $slug) === 1;
	}

	/**
	 * @return list<array{slug: string, label: string, description: string, builtIn: bool, updatedAt: string, plan: array<string, mixed>}>
	 */
	private function builtInPresets(): array
	{
		$starter = new ExportPlan(
			name: 'starter-profile',
			title: 'Public Starter Profile',
			summary: 'Clean, distributable ProcessWire site profile with scrubbed secrets, pruned orphan assets, and Production Slim modules.',
			target: ExportPlan::TARGET_BOTH,
			packagingMode: ExportPlan::MODE_SLIM,
			includeConfigDevExample: true,
			includeComposerManifest: true,
			preserveModernEngine: true,
			extras: [],
			scrubSecrets: true,
			applyContributorRowFilters: true,
			pruneOrphanAssets: true,
		);

		$handoff = new ExportPlan(
			name: 'client-handoff',
			title: 'Client Handoff Profile',
			summary: 'Full-source archive including roles/permissions, developer starter config, and composer dependency manifest (secrets scrubbed).',
			target: ExportPlan::TARGET_ZIP,
			packagingMode: ExportPlan::MODE_FULL,
			includeConfigDevExample: true,
			includeComposerManifest: true,
			preserveModernEngine: true,
			extras: ['permissions', 'roles'],
			scrubSecrets: true,
			applyContributorRowFilters: true,
			pruneOrphanAssets: true,
		);

		$clone = new ExportPlan(
			name: 'internal-clone',
			title: 'Internal Staging Profile',
			summary: 'Server-directory export preserving full sources and current asset tree with automatic secret scrubbing.',
			target: ExportPlan::TARGET_DIRECTORY,
			packagingMode: ExportPlan::MODE_FULL,
			includeConfigDevExample: false,
			includeComposerManifest: true,
			preserveModernEngine: true,
			extras: ['permissions', 'roles'],
			scrubSecrets: true,
			applyContributorRowFilters: true,
			pruneOrphanAssets: false,
		);

		return [
			[
				'slug' => 'public-starter',
				'label' => 'Public Starter',
				'description' => 'Slim modules, scrubbed secrets, pruned orphans, DIR + ZIP output.',
				'builtIn' => true,
				'updatedAt' => 'Built-in',
				'plan' => $starter->toArray(),
			],
			[
				'slug' => 'client-handoff',
				'label' => 'Client Handoff',
				'description' => 'Full module sources, roles & permissions, scrubbed secrets, ZIP archive.',
				'builtIn' => true,
				'updatedAt' => 'Built-in',
				'plan' => $handoff->toArray(),
			],
			[
				'slug' => 'internal-clone',
				'label' => 'Internal Clone',
				'description' => 'Full sources exported to server directory for rapid environment cloning.',
				'builtIn' => true,
				'updatedAt' => 'Built-in',
				'plan' => $clone->toArray(),
			],
		];
	}
}
