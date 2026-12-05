<?php

declare(strict_types=1);

namespace Totoglu\ProcessReactExportProfile\Contributor;

/**
 * Aggregated collection of active ContributorRuleSet rules across installed modules.
 *
 * @phpstan-import-type SiteDirRule from ContributorRuleSet
 * @phpstan-import-type AssetDirRule from ContributorRuleSet
 * @phpstan-import-type RowFilterRule from ContributorRuleSet
 * @phpstan-import-type TableJsonSecretRule from ContributorRuleSet
 * @phpstan-import-type FinishStepRule from ContributorRuleSet
 * @phpstan-import-type WarningRule from ContributorRuleSet
 */
final class MergedContributorRules
{
	/**
	 * @param list<ContributorRuleSet> $ruleSets
	 */
	public function __construct(
		public readonly array $ruleSets = [],
	) {
	}

	/**
	 * @return list<ContributorRuleSet>
	 */
	public function all(): array
	{
		return $this->ruleSets;
	}

	/**
	 * @return array<string, SiteDirRule> Keyed by relative site directory path
	 */
	public function getSiteDirectories(): array
	{
		$result = [];
		foreach ($this->ruleSets as $set) {
			foreach ($set->siteDirectories as $dir) {
				$result[$dir['path']] = $dir;
			}
		}

		return $result;
	}

	/**
	 * @return list<AssetDirRule>
	 */
	public function getAssetDirectories(): array
	{
		$result = [];
		foreach ($this->ruleSets as $set) {
			foreach ($set->assetDirectories as $dir) {
				$result[] = $dir;
			}
		}

		return $result;
	}

	/**
	 * @return list<string>
	 */
	public function getExcludePaths(): array
	{
		$paths = [];
		foreach ($this->ruleSets as $set) {
			foreach ($set->excludePaths as $path) {
				$paths[] = $path;
			}
		}

		return array_values(array_unique($paths));
	}

	/**
	 * @return array<string, 'data'|'schema_only'|'exclude'>
	 */
	public function getTablePolicies(): array
	{
		$policies = [];
		foreach ($this->ruleSets as $set) {
			foreach ($set->tablePolicies as $table => $policy) {
				$policies[$table] = $policy;
			}
		}

		return $policies;
	}

	/**
	 * @return list<RowFilterRule>
	 */
	public function getRowFilters(): array
	{
		$filters = [];
		foreach ($this->ruleSets as $set) {
			foreach ($set->rowFilters as $filter) {
				$filters[] = $filter;
			}
		}

		return $filters;
	}

	/**
	 * @return array<string, list<string>>
	 */
	public function getUserIdColumns(): array
	{
		$columns = [];
		foreach ($this->ruleSets as $set) {
			foreach ($set->userIdColumns as $table => $cols) {
				$existing = $columns[$table] ?? [];
				$columns[$table] = array_values(array_unique(array_merge($existing, $cols)));
			}
		}

		return $columns;
	}

	/**
	 * @return array<string, list<string>>
	 */
	public function getModuleSecretKeys(): array
	{
		$keys = [];
		foreach ($this->ruleSets as $set) {
			foreach ($set->moduleSecretKeys as $modClass => $modKeys) {
				$existing = $keys[$modClass] ?? [];
				$keys[$modClass] = array_values(array_unique(array_merge($existing, $modKeys)));
			}
		}

		return $keys;
	}

	/**
	 * @return list<TableJsonSecretRule>
	 */
	public function getTableJsonSecretFields(): array
	{
		$rules = [];
		foreach ($this->ruleSets as $set) {
			foreach ($set->tableJsonSecretFields as $rule) {
				$rules[] = $rule;
			}
		}

		return $rules;
	}

	/**
	 * @return list<FinishStepRule>
	 */
	public function getFinishSteps(): array
	{
		$steps = [];
		$seen = [];
		foreach ($this->ruleSets as $set) {
			foreach ($set->finishSteps as $step) {
				if (isset($seen[$step['id']])) {
					continue;
				}
				$seen[$step['id']] = true;
				$steps[] = $step;
			}
		}

		return $steps;
	}

	/**
	 * @return list<array{module: string, severity: 'info'|'warning', message: string}>
	 */
	public function getWarnings(): array
	{
		$warnings = [];
		foreach ($this->ruleSets as $set) {
			foreach ($set->warnings as $warning) {
				$warnings[] = [
					'module' => $set->moduleName,
					'severity' => $warning['severity'],
					'message' => $warning['message'],
				];
			}
		}

		return $warnings;
	}

	/**
	 * @return list<array{id: string, moduleName: string, label: string, tablePoliciesCount: int, rowFiltersCount: int, secretRulesCount: int, finishStepsCount: int}>
	 */
	public function getSummaries(): array
	{
		$summaries = [];
		foreach ($this->ruleSets as $set) {
			$summaries[] = [
				'id' => $set->id,
				'moduleName' => $set->moduleName,
				'label' => $set->label,
				'tablePoliciesCount' => count($set->tablePolicies),
				'rowFiltersCount' => count($set->rowFilters),
				'secretRulesCount' => count($set->moduleSecretKeys) + count($set->tableJsonSecretFields),
				'finishStepsCount' => count($set->finishSteps),
			];
		}

		return $summaries;
	}
}
