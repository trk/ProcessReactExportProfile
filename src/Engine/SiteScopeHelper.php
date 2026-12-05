<?php

declare(strict_types=1);

namespace Totoglu\ProcessReactExportProfile\Engine;

use ProcessWire\ProcessWire;
use ProcessWire\WireDatabasePDO;
use Totoglu\ProcessReactExportProfile\Contributor\MergedContributorRules;

/**
 * Shared discovery and scoping helpers for custom user template resolution,
 * valid page/contributor asset IDs, and non-`files/` contributor asset paths.
 *
 * @internal
 */
final class SiteScopeHelper
{
	private const array RESERVED_ASSET_DIRS = ['cache', 'logs', 'sessions', 'backups'];

	/**
	 * Resolve non-system user page IDs across `$config->userTemplateIDs` (falling back to `template=user`),
	 * preserving built-in `guest` and primary `superuser` accounts.
	 *
	 * @return list<int>
	 */
	public static function resolveExcludedUserIds(ProcessWire $wire): array
	{
		$config = $wire->config;
		$guestId = (int) $config->guestUserPageID;
		$superId = (int) $config->superUserPageID;

		$templateIds = [];
		$rawTplIds = $config->userTemplateIDs;
		if (is_array($rawTplIds)) {
			foreach ($rawTplIds as $tplId) {
				$id = (int) $tplId;
				if ($id > 0) {
					$templateIds[] = $id;
				}
			}
		}
		$templateIds = array_values(array_unique($templateIds));

		$selector = $templateIds !== []
			? 'templates_id=' . implode('|', $templateIds) . ', include=all'
			: 'template=user, include=all';

		$excluded = [];
		foreach ($wire->pages->findIDs($selector) as $userId) {
			$id = (int) $userId;
			if ($id <= 0 || in_array($id, [$guestId, $superId], true)) {
				continue;
			}
			$excluded[] = $id;
		}
		$excluded = array_values(array_unique($excluded));
		sort($excluded);

		return $excluded;
	}

	/**
	 * Load all existing ProcessWire page IDs indexed by string ID.
	 *
	 * @return array<string, true>
	 */
	public static function loadValidPageIds(WireDatabasePDO $database): array
	{
		$ids = [];
		$stmt = $database->query('SELECT `id` FROM `pages`');
		if ($stmt !== false) {
			while ($id = $stmt->fetchColumn()) {
				$ids[(string) $id] = true;
			}
			$stmt->closeCursor();
		}

		return $ids;
	}

	/**
	 * Load valid lowercase UUID/identifier keys per contributor-managed asset directory path.
	 *
	 * @return array<string, array<string, true>>
	 */
	public static function loadContributorValidAssetIds(WireDatabasePDO $database, MergedContributorRules $rules): array
	{
		$allTables = $database->getTables();
		$map = [];

		foreach ($rules->getAssetDirectories() as $rule) {
			$pruning = $rule['orphanPruning'] ?? null;
			if (!is_array($pruning) || $pruning['type'] !== 'table_uuid') {
				continue;
			}
			$table = $pruning['table'];
			$col = $pruning['column'];
			if (!in_array($table, $allTables, true) || !$database->columnExists($table, $col)) {
				continue;
			}
			$safeTable = $database->escapeTable($table);
			$safeCol = $database->escapeCol($col);
			$stmt = $database->query("SELECT `{$safeCol}` FROM `{$safeTable}`");
			$valid = [];
			if ($stmt !== false) {
				while (($val = $stmt->fetchColumn()) !== false) {
					if (is_string($val) && $val !== '') {
						$valid[strtolower($val)] = true;
					}
				}
				$stmt->closeCursor();
			}
			$map[trim($rule['path'], '/')] = $valid;
		}

		return $map;
	}

	/**
	 * Resolve normalized, safe non-`files/` contributor asset paths under `site/assets/`.
	 *
	 * @return list<string>
	 */
	public static function resolveExtraAssetPaths(MergedContributorRules $rules): array
	{
		$paths = [];
		$seen = [];

		foreach ($rules->getAssetDirectories() as $assetDirRule) {
			$cleanAssetPath = trim(str_replace('\\', '/', $assetDirRule['path']), '/');
			if ($cleanAssetPath === '' || str_contains($cleanAssetPath, '..') || str_contains($cleanAssetPath, "\0")) {
				continue;
			}
			if ($cleanAssetPath === 'files' || str_starts_with($cleanAssetPath, 'files/')) {
				continue;
			}
			$topSegment = explode('/', $cleanAssetPath)[0];
			if (in_array($topSegment, self::RESERVED_ASSET_DIRS, true)) {
				continue;
			}
			if (isset($seen[$cleanAssetPath])) {
				continue;
			}
			$seen[$cleanAssetPath] = true;
			$paths[] = $cleanAssetPath;
		}

		return $paths;
	}
}
