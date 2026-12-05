<?php

declare(strict_types=1);

namespace Totoglu\ProcessReactExportProfile\Contributor;

/**
 * Immutable value object describing declarative or programmatic profile export rules
 * contributed by a ProcessWire module.
 *
 * @phpstan-type SiteDirRule array{path: string, label: string, description: string, defaultIncluded: bool}
 * @phpstan-type OrphanPruningRule array{type: string, table: string, column: string}
 * @phpstan-type AssetDirRule array{path: string, label: string, orphanPruning?: OrphanPruningRule}
 * @phpstan-type RowFilterRule array{table: string, column: string, operator: 'equals'|'prefix', values: list<string>, onlyWhenExcludingUsers: bool, reason: string}
 * @phpstan-type TableJsonSecretRule array{table: string, jsonColumn: string, typeColumn: string, typeValue: string, fields: list<string>, reason: string}
 * @phpstan-type FinishStepRule array{id: string, label: string, module: string, method: string, defaultEnabled: bool}
 * @phpstan-type WarningRule array{severity: 'info'|'warning', message: string}
 */
final readonly class ContributorRuleSet
{
	/**
	 * Canonical top-level keys accepted in `profile-export.json` manifests.
	 *
	 * @var list<string>
	 */
	public const array CANONICAL_KEYS = [
		'label',
		'siteDirectories',
		'assetDirectories',
		'excludePaths',
		'tablePolicies',
		'rowFilters',
		'userIdColumns',
		'moduleSecretKeys',
		'tableJsonSecretFields',
		'finishSteps',
		'warnings',
	];

	/**
	 * @param list<SiteDirRule> $siteDirectories
	 * @param list<AssetDirRule> $assetDirectories
	 * @param list<string> $excludePaths
	 * @param array<string, 'data'|'schema_only'|'exclude'> $tablePolicies
	 * @param list<RowFilterRule> $rowFilters
	 * @param array<string, list<string>> $userIdColumns
	 * @param array<string, list<string>> $moduleSecretKeys
	 * @param list<TableJsonSecretRule> $tableJsonSecretFields
	 * @param list<FinishStepRule> $finishSteps
	 * @param list<WarningRule> $warnings
	 */
	public function __construct(
		public string $id,
		public string $moduleName,
		public string $label,
		public array $siteDirectories = [],
		public array $assetDirectories = [],
		public array $excludePaths = [],
		public array $tablePolicies = [],
		public array $rowFilters = [],
		public array $userIdColumns = [],
		public array $moduleSecretKeys = [],
		public array $tableJsonSecretFields = [],
		public array $finishSteps = [],
		public array $warnings = [],
	) {
	}

	/**
	 * Build a sanitized ContributorRuleSet from decoded `profile-export.json` data.
	 *
	 * @param array<string, mixed> $data
	 * @param list<string> $validationWarnings Collected structured validation warnings for malformed entries
	 * @throws \InvalidArgumentException When unknown top-level keys are present.
	 */
	public static function fromArray(
		array $data,
		string $id,
		string $moduleName,
		array &$validationWarnings = [],
	): self {
		$unknownKeys = array_values(array_diff(array_keys($data), self::CANONICAL_KEYS));
		if ($unknownKeys !== []) {
			throw new \InvalidArgumentException(sprintf(
				'Unknown profile-export.json top-level key(s) in %s: %s. Use canonical keys (%s) including "tablePolicies".',
				$moduleName,
				implode(', ', $unknownKeys),
				implode(', ', self::CANONICAL_KEYS),
			));
		}

		$manifestRef = "{$moduleName}/profile-export.json";
		$label = is_string($data['label'] ?? null) && trim($data['label']) !== ''
			? trim($data['label'])
			: $moduleName;

		$siteDirectories = [];
		if (isset($data['siteDirectories'])) {
			if (!is_array($data['siteDirectories'])) {
				$validationWarnings[] = sprintf('%s: "siteDirectories" must be a list of directory rules.', $manifestRef);
			} else {
				foreach ($data['siteDirectories'] as $idx => $entry) {
					if (!is_array($entry)) {
						$validationWarnings[] = sprintf('%s: siteDirectories[%s] must be an object.', $manifestRef, (string) $idx);
						continue;
					}
					$rawPath = (string) ($entry['path'] ?? '');
					$path = self::sanitizeRelativePath($rawPath);
					if ($path === '') {
						$validationWarnings[] = sprintf('%s: siteDirectories[%s] has invalid or empty "path" (%s).', $manifestRef, (string) $idx, $rawPath);
						continue;
					}
					$siteDirectories[] = [
						'path' => $path,
						'label' => is_string($entry['label'] ?? null) && trim($entry['label']) !== ''
							? trim($entry['label'])
							: $path,
						'description' => is_string($entry['description'] ?? null)
							? trim($entry['description'])
							: '',
						'defaultIncluded' => (bool) ($entry['defaultIncluded'] ?? true),
					];
				}
			}
		}

		$assetDirectories = [];
		if (isset($data['assetDirectories'])) {
			if (!is_array($data['assetDirectories'])) {
				$validationWarnings[] = sprintf('%s: "assetDirectories" must be a list of directory rules.', $manifestRef);
			} else {
				foreach ($data['assetDirectories'] as $idx => $entry) {
					if (!is_array($entry)) {
						$validationWarnings[] = sprintf('%s: assetDirectories[%s] must be an object.', $manifestRef, (string) $idx);
						continue;
					}
					$rawPath = (string) ($entry['path'] ?? '');
					$path = self::sanitizeRelativePath($rawPath);
					if ($path === '') {
						$validationWarnings[] = sprintf('%s: assetDirectories[%s] has invalid or empty "path" (%s).', $manifestRef, (string) $idx, $rawPath);
						continue;
					}
					$item = [
						'path' => $path,
						'label' => is_string($entry['label'] ?? null) && trim($entry['label']) !== ''
							? trim($entry['label'])
							: $path,
					];
					if (isset($entry['orphanPruning'])) {
						if (!is_array($entry['orphanPruning'])) {
							$validationWarnings[] = sprintf('%s: assetDirectories[%s].orphanPruning must be an object.', $manifestRef, (string) $idx);
						} else {
							$pruning = $entry['orphanPruning'];
							$pruneType = trim((string) ($pruning['type'] ?? ''));
							$table = self::sanitizeIdentifier((string) ($pruning['table'] ?? ''));
							$column = self::sanitizeIdentifier((string) ($pruning['column'] ?? ''));
							if ($pruneType === 'table_uuid' && $table !== '' && $column !== '') {
								$item['orphanPruning'] = [
									'type' => $pruneType,
									'table' => $table,
									'column' => $column,
								];
							} else {
								$validationWarnings[] = sprintf('%s: assetDirectories[%s].orphanPruning is malformed (expected type "table_uuid" with valid table and column).', $manifestRef, (string) $idx);
							}
						}
					}
					$assetDirectories[] = $item;
				}
			}
		}

		$excludePaths = [];
		if (isset($data['excludePaths'])) {
			if (!is_array($data['excludePaths'])) {
				$validationWarnings[] = sprintf('%s: "excludePaths" must be a list of relative glob strings.', $manifestRef);
			} else {
				foreach ($data['excludePaths'] as $idx => $rawPath) {
					if (!is_string($rawPath)) {
						$validationWarnings[] = sprintf('%s: excludePaths[%s] must be a string.', $manifestRef, (string) $idx);
						continue;
					}
					$clean = self::sanitizeRelativeGlob($rawPath);
					if ($clean === '') {
						$validationWarnings[] = sprintf('%s: excludePaths[%s] has invalid path (%s).', $manifestRef, (string) $idx, $rawPath);
						continue;
					}
					$excludePaths[] = $clean;
				}
			}
		}

		$tablePolicies = [];
		if (isset($data['tablePolicies'])) {
			if (!is_array($data['tablePolicies'])) {
				$validationWarnings[] = sprintf('%s: "tablePolicies" must be a map of table => policy.', $manifestRef);
			} else {
				foreach ($data['tablePolicies'] as $tableName => $policy) {
					if (!is_string($tableName) || !is_string($policy)) {
						$validationWarnings[] = sprintf('%s: tablePolicies entry "%s" must map a string table name to a string policy.', $manifestRef, (string) $tableName);
						continue;
					}
					$safeTable = self::sanitizeIdentifier($tableName);
					if ($safeTable === '') {
						$validationWarnings[] = sprintf('%s: tablePolicies contains invalid table identifier "%s".', $manifestRef, $tableName);
						continue;
					}
					if (!in_array($policy, ['data', 'schema_only', 'exclude'], true)) {
						$validationWarnings[] = sprintf('%s: tablePolicies["%s"] has unsupported policy "%s" (expected data|schema_only|exclude).', $manifestRef, $tableName, $policy);
						continue;
					}
					$tablePolicies[$safeTable] = $policy;
				}
			}
		}

		$rowFilters = [];
		if (isset($data['rowFilters'])) {
			if (!is_array($data['rowFilters'])) {
				$validationWarnings[] = sprintf('%s: "rowFilters" must be a list of filter rules.', $manifestRef);
			} else {
				foreach ($data['rowFilters'] as $idx => $filter) {
					if (!is_array($filter)) {
						$validationWarnings[] = sprintf('%s: rowFilters[%s] must be an object.', $manifestRef, (string) $idx);
						continue;
					}
					$rawTable = (string) ($filter['table'] ?? '');
					$rawColumn = (string) ($filter['column'] ?? '');
					$table = self::sanitizeIdentifier($rawTable);
					$column = self::sanitizeIdentifier($rawColumn);
					$operator = (string) ($filter['operator'] ?? 'equals');
					if ($table === '' || $column === '') {
						$validationWarnings[] = sprintf('%s: rowFilters[%s] requires valid "table" and "column" identifiers.', $manifestRef, (string) $idx);
						continue;
					}
					if (!in_array($operator, ['equals', 'prefix'], true)) {
						$validationWarnings[] = sprintf('%s: rowFilters[%s] on %s.%s uses unsupported operator "%s" (expected "equals" or "prefix").', $manifestRef, (string) $idx, $table, $column, $operator);
						continue;
					}
					$values = [];
					if (is_array($filter['values'] ?? null)) {
						foreach ($filter['values'] as $val) {
							if (is_string($val) && $val !== '') {
								$values[] = $val;
							}
						}
					}
					if ($values === []) {
						$validationWarnings[] = sprintf('%s: rowFilters[%s] on %s.%s must declare non-empty string "values".', $manifestRef, (string) $idx, $table, $column);
						continue;
					}
					$rowFilters[] = [
						'table' => $table,
						'column' => $column,
						'operator' => $operator,
						'values' => array_values(array_unique($values)),
						'onlyWhenExcludingUsers' => (bool) ($filter['onlyWhenExcludingUsers'] ?? false),
						'reason' => is_string($filter['reason'] ?? null) ? trim($filter['reason']) : '',
					];
				}
			}
		}

		$userIdColumns = [];
		if (is_array($data['userIdColumns'] ?? null)) {
			foreach ($data['userIdColumns'] as $tableName => $cols) {
				if (!is_string($tableName) || !is_array($cols)) {
					$validationWarnings[] = sprintf('%s: userIdColumns["%s"] must map to a list of columns.', $manifestRef, (string) $tableName);
					continue;
				}
				$safeTable = self::sanitizeIdentifier($tableName);
				if ($safeTable === '') {
					$validationWarnings[] = sprintf('%s: userIdColumns contains invalid table identifier "%s".', $manifestRef, $tableName);
					continue;
				}
				$validCols = [];
				foreach ($cols as $col) {
					if (!is_string($col)) {
						continue;
					}
					$safeCol = self::sanitizeIdentifier($col);
					if ($safeCol !== '') {
						$validCols[] = $safeCol;
					}
				}
				if ($validCols !== []) {
					$userIdColumns[$safeTable] = array_values(array_unique($validCols));
				} else {
					$validationWarnings[] = sprintf('%s: userIdColumns["%s"] has no valid column identifiers.', $manifestRef, $tableName);
				}
			}
		}

		$moduleSecretKeys = [];
		if (is_array($data['moduleSecretKeys'] ?? null)) {
			foreach ($data['moduleSecretKeys'] as $modClass => $keys) {
				if (!is_string($modClass) || !is_array($keys)) {
					$validationWarnings[] = sprintf('%s: moduleSecretKeys["%s"] must map to a list of key names.', $manifestRef, (string) $modClass);
					continue;
				}
				$safeMod = self::sanitizeIdentifier($modClass);
				if ($safeMod === '') {
					$validationWarnings[] = sprintf('%s: moduleSecretKeys contains invalid module identifier "%s".', $manifestRef, $modClass);
					continue;
				}
				$validKeys = [];
				foreach ($keys as $key) {
					if (is_string($key) && trim($key) !== '') {
						$validKeys[] = trim($key);
					}
				}
				if ($validKeys !== []) {
					$moduleSecretKeys[$safeMod] = array_values(array_unique($validKeys));
				} else {
					$validationWarnings[] = sprintf('%s: moduleSecretKeys["%s"] has no non-empty key names.', $manifestRef, $modClass);
				}
			}
		}

		$tableJsonSecretFields = [];
		if (isset($data['tableJsonSecretFields'])) {
			if (!is_array($data['tableJsonSecretFields'])) {
				$validationWarnings[] = sprintf('%s: "tableJsonSecretFields" must be a list of JSON secret field rules.', $manifestRef);
			} else {
				foreach ($data['tableJsonSecretFields'] as $idx => $rule) {
					if (!is_array($rule)) {
						$validationWarnings[] = sprintf('%s: tableJsonSecretFields[%s] must be an object.', $manifestRef, (string) $idx);
						continue;
					}
					$table = self::sanitizeIdentifier((string) ($rule['table'] ?? ''));
					$jsonColumn = self::sanitizeIdentifier((string) ($rule['jsonColumn'] ?? ''));
					$typeColumn = self::sanitizeIdentifier((string) ($rule['typeColumn'] ?? ''));
					$typeValue = trim((string) ($rule['typeValue'] ?? ''));
					if ($table === '' || $jsonColumn === '' || $typeColumn === '' || $typeValue === '') {
						$validationWarnings[] = sprintf('%s: tableJsonSecretFields[%s] requires valid table, jsonColumn, typeColumn, and non-empty typeValue.', $manifestRef, (string) $idx);
						continue;
					}
					$fields = [];
					if (is_array($rule['fields'] ?? null)) {
						foreach ($rule['fields'] as $fieldName) {
							if (is_string($fieldName) && trim($fieldName) !== '') {
								$fields[] = trim($fieldName);
							}
						}
					}
					if ($fields === []) {
						$validationWarnings[] = sprintf('%s: tableJsonSecretFields[%s] on %s (%s) must declare at least one field name.', $manifestRef, (string) $idx, $table, $typeValue);
						continue;
					}
					$tableJsonSecretFields[] = [
						'table' => $table,
						'jsonColumn' => $jsonColumn,
						'typeColumn' => $typeColumn,
						'typeValue' => $typeValue,
						'fields' => array_values(array_unique($fields)),
						'reason' => is_string($rule['reason'] ?? null) ? trim($rule['reason']) : '',
					];
				}
			}
		}

		$finishSteps = [];
		if (isset($data['finishSteps'])) {
			if (!is_array($data['finishSteps'])) {
				$validationWarnings[] = sprintf('%s: "finishSteps" must be a list of post-install step definitions.', $manifestRef);
			} else {
				foreach ($data['finishSteps'] as $idx => $step) {
					if (!is_array($step)) {
						$validationWarnings[] = sprintf('%s: finishSteps[%s] must be an object.', $manifestRef, (string) $idx);
						continue;
					}
					$stepId = self::sanitizeSlug((string) ($step['id'] ?? ''));
					$stepModule = self::sanitizeIdentifier((string) ($step['module'] ?? ''));
					$stepMethod = self::sanitizeIdentifier((string) ($step['method'] ?? ''));
					if ($stepId === '' || $stepModule === '' || $stepMethod === '') {
						$validationWarnings[] = sprintf('%s: finishSteps[%s] requires valid slug "id" and identifier "module" and "method".', $manifestRef, (string) $idx);
						continue;
					}
					$finishSteps[] = [
						'id' => $stepId,
						'label' => is_string($step['label'] ?? null) && trim($step['label']) !== ''
							? trim($step['label'])
							: "{$stepModule}::{$stepMethod}()",
						'module' => $stepModule,
						'method' => $stepMethod,
						'defaultEnabled' => (bool) ($step['defaultEnabled'] ?? true),
					];
				}
			}
		}

		$warnings = [];
		if (is_array($data['warnings'] ?? null)) {
			foreach ($data['warnings'] as $warning) {
				if (!is_array($warning)) {
					continue;
				}
				$severity = ($warning['severity'] ?? 'warning') === 'info' ? 'info' : 'warning';
				$message = is_string($warning['message'] ?? null) ? trim($warning['message']) : '';
				if ($message !== '') {
					$warnings[] = [
						'severity' => $severity,
						'message' => $message,
					];
				}
			}
		}

		return new self(
			id: $id,
			moduleName: $moduleName,
			label: $label,
			siteDirectories: $siteDirectories,
			assetDirectories: $assetDirectories,
			excludePaths: array_values(array_unique($excludePaths)),
			tablePolicies: $tablePolicies,
			rowFilters: $rowFilters,
			userIdColumns: $userIdColumns,
			moduleSecretKeys: $moduleSecretKeys,
			tableJsonSecretFields: $tableJsonSecretFields,
			finishSteps: $finishSteps,
			warnings: $warnings,
		);
	}

	/**
	 * Convert to array representation suitable for API serialization.
	 *
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'moduleName' => $this->moduleName,
			'label' => $this->label,
			'siteDirectories' => $this->siteDirectories,
			'assetDirectories' => $this->assetDirectories,
			'excludePaths' => $this->excludePaths,
			'tablePolicies' => $this->tablePolicies,
			'rowFilters' => $this->rowFilters,
			'userIdColumns' => $this->userIdColumns,
			'moduleSecretKeys' => $this->moduleSecretKeys,
			'tableJsonSecretFields' => $this->tableJsonSecretFields,
			'finishSteps' => $this->finishSteps,
			'warnings' => $this->warnings,
		];
	}

	private static function sanitizeRelativePath(string $raw): string
	{
		$clean = str_replace('\\', '/', trim($raw));
		$clean = trim($clean, '/');
		if ($clean === '' || str_contains($clean, '..') || str_contains($clean, "\0")) {
			return '';
		}
		if (preg_match('#^[a-zA-Z0-9._/-]+$#', $clean) !== 1) {
			return '';
		}

		return $clean;
	}

	private static function sanitizeRelativeGlob(string $raw): string
	{
		$clean = str_replace('\\', '/', trim($raw));
		$clean = trim($clean, '/');
		if ($clean === '' || strlen($clean) > 256 || str_contains($clean, '..') || str_contains($clean, "\0")) {
			return '';
		}
		if (preg_match('#^[a-zA-Z0-9._/*-]+$#', $clean) !== 1) {
			return '';
		}

		return $clean;
	}

	private static function sanitizeIdentifier(string $raw): string
	{
		$clean = trim($raw);
		if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $clean) !== 1) {
			return '';
		}

		return $clean;
	}

	private static function sanitizeSlug(string $raw): string
	{
		$clean = trim($raw);
		if (preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $clean) !== 1) {
			return '';
		}

		return $clean;
	}
}
