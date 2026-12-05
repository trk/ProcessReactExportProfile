<?php

declare(strict_types=1);

namespace Totoglu\ProcessReactExportProfile\Contributor;

use ProcessWire\Wire;
use Totoglu\ProcessReactExportProfile\Engine\PreflightAuditor;

/**
 * Discovers declarative `profile-export.json` manifests inside installed site modules
 * and collects programmatic `ProfileContributorInterface` providers via ProcessReactExportProfile hooks.
 */
class ContributorCollector extends Wire
{
	public const int MAX_MANIFEST_BYTES = 131072;
	public const int MAX_JSON_DEPTH = 16;

	/** @var list<ProfileContributorInterface> */
	private array $programmaticContributors = [];

	/** @var list<string> */
	private array $discoveryWarnings = [];

	/**
	 * Register a programmatic contributor (typically invoked inside `ProcessReactExportProfile::collectContributors`).
	 */
	public function add(ProfileContributorInterface $contributor): self
	{
		$this->programmaticContributors[] = $contributor;

		return $this;
	}

	/**
	 * Warnings recorded while parsing malformed or symlinked contributor manifests.
	 *
	 * @return list<string>
	 */
	public function getDiscoveryWarnings(): array
	{
		return $this->discoveryWarnings;
	}

	/**
	 * Collect all active contributor rule sets from installed modules and hook callbacks.
	 *
	 * @param callable(self): void|null $hookInvoker
	 */
	public function collect(?callable $hookInvoker = null): MergedContributorRules
	{
		$this->resetCollectionState();
		$ruleSets = [];

		foreach ($this->discoverModuleManifests() as $set) {
			$ruleSets[] = $set;
		}

		if ($hookInvoker !== null) {
			$hookInvoker($this);
		}

		$wire = $this->wire();
		foreach ($this->programmaticContributors as $contributor) {
			$ruleSets[] = $contributor->contribute($wire);
		}

		return new MergedContributorRules($ruleSets);
	}

	/**
	 * Scan `site/modules/<dir>/profile-export.json` safely with realpath containment and symlink rejection.
	 *
	 * @return list<ContributorRuleSet>
	 */
	public function discoverModuleManifests(?string $modulesDirOverride = null): array
	{
		$wire = $this->wire();
		$siteModulesDir = $modulesDirOverride !== null
			? rtrim($modulesDirOverride, '/\\')
			: rtrim((string) $wire->config->paths->siteModules, '/\\');

		if ($siteModulesDir === '' || !is_dir($siteModulesDir)) {
			return [];
		}

		$realModulesDir = realpath($siteModulesDir);
		if ($realModulesDir === false) {
			return [];
		}
		$containedPrefix = rtrim($realModulesDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

		$entries = scandir($realModulesDir);
		if (!is_array($entries)) {
			return [];
		}
		sort($entries);

		$modules = $wire->modules;
		$sets = [];

		foreach ($entries as $entry) {
			if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
				continue;
			}
			$moduleDir = $realModulesDir . DIRECTORY_SEPARATOR . $entry;
			if (!is_dir($moduleDir) || is_link($moduleDir)) {
				continue;
			}
			$manifestPath = $moduleDir . DIRECTORY_SEPARATOR . 'profile-export.json';
			if (!is_file($manifestPath)) {
				continue;
			}
			if (is_link($manifestPath)) {
				$this->discoveryWarnings[] = sprintf('Skipped symlinked profile-export.json in %s.', $entry);
				continue;
			}
			$realManifest = realpath($manifestPath);
			if ($realManifest === false || !str_starts_with($realManifest, $containedPrefix)) {
				$this->discoveryWarnings[] = sprintf('Skipped out-of-bounds profile-export.json in %s.', $entry);
				continue;
			}

			if ($modulesDirOverride === null && !$this->isDirectoryModuleInstalled($moduleDir, $entry, $modules)) {
				continue;
			}

			$size = filesize($realManifest);
			if ($size === false || $size > self::MAX_MANIFEST_BYTES) {
				$this->discoveryWarnings[] = sprintf('Skipped oversized profile-export.json in %s.', $entry);
				continue;
			}

			$raw = file_get_contents($realManifest);
			if (!is_string($raw) || trim($raw) === '') {
				continue;
			}

			try {
				$decoded = json_decode($raw, true, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
			} catch (\JsonException $e) {
				$this->discoveryWarnings[] = sprintf('Ignored invalid JSON in %s/profile-export.json: %s', $entry, $e->getMessage());
				continue;
			}

			if (!is_array($decoded)) {
				continue;
			}

			$id = strtolower(preg_replace('/[^a-zA-Z0-9_-]/', '-', $entry) ?? $entry);
			try {
				$ruleWarnings = [];
				$sets[] = ContributorRuleSet::fromArray($decoded, $id, $entry, $ruleWarnings);
				foreach ($ruleWarnings as $ruleWarning) {
					$this->discoveryWarnings[] = $ruleWarning;
				}
			} catch (\InvalidArgumentException $e) {
				$this->discoveryWarnings[] = sprintf('Invalid %s/profile-export.json: %s', $entry, $e->getMessage());
			}
		}

		return $sets;
	}

	private function isDirectoryModuleInstalled(string $moduleDir, string $dirName, \ProcessWire\Modules $modules): bool
	{
		if ($modules->isInstalled($dirName)) {
			return true;
		}

		foreach (PreflightAuditor::discoverModuleClassesInDirectory($moduleDir) as $className) {
			if ($modules->isInstalled($className)) {
				return true;
			}
		}

		return false;
	}

	private function resetCollectionState(): void
	{
		$this->discoveryWarnings = [];
		$this->programmaticContributors = [];
	}
}
