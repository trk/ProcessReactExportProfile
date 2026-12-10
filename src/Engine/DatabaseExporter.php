<?php

declare(strict_types=1);

namespace Totoglu\ProcessReactExportProfile\Engine;

use ProcessWire\Page;
use ProcessWire\Wire;
use ProcessWire\WireDatabaseBackup;
use Totoglu\ProcessReactExportProfile\Contributor\MergedContributorRules;
use Totoglu\ProcessReactExportProfile\Plan\ExportPlan;

/**
 * Generates clean, installer-compatible `install/install.sql` dumps with:
 * - Fixed InnoDB + utf8mb4 preservation (or explicit legacy conversion when toggled)
 * - Table-level policies (`data`, `schema_only`, `exclude`)
 * - Non-destructive in-memory secret scrubbing for `modules.data` and contributor JSON columns
 * - Validated contributor row filters and user-ID normalization
 */
class DatabaseExporter extends Wire
{
	public function __construct(
		private readonly SecretScanner $secretScanner = new SecretScanner(),
	) {
		parent::__construct();
	}

	/**
	 * Dump the ProcessWire database into `$installDir/install.sql`.
	 *
	 * @return array{file: string, bytes: int, scrubbedTables: list<string>, filteredTables: list<string>, errors: list<string>}
	 */
	public function export(
		string $installDir,
		ExportPlan $plan,
		MergedContributorRules $rules,
		?string $ownModuleClass = 'ProcessReactExportProfile',
	): array {
		$wire = $this->wire();
		$config = $wire->config;
		$database = $wire->database;
		$modulesApi = $wire->modules;

		if (!$this->secretScanner->wire()) {
			$wire->wire($this->secretScanner);
		}

		$installDir = rtrim($installDir, '/\\') . '/';
		$sqlFile = $installDir . 'install.sql';
		if (is_file($sqlFile) && !is_link($sqlFile)) {
			$wire->files->unlink($sqlFile, $installDir);
		}

		$extras = $plan->extras;
		if (in_array('users', $extras, true)) {
			$extras = array_values(array_unique(array_merge($extras, ['roles', 'permissions'])));
		}
		$excludingUsers = !in_array('users', $extras, true);

		// Determine excluded module classes and IDs
		$excludedModuleIds = [];
		if ($ownModuleClass !== null && $ownModuleClass !== '') {
			$ownId = (int) $modulesApi->getModuleID($ownModuleClass);
			if ($ownId > 0) {
				$excludedModuleIds[] = $ownId;
			}
		}

		foreach ($this->resolveExcludedModuleIds($plan, $modulesApi) as $id) {
			$excludedModuleIds[] = $id;
		}
		$excludedModuleIds = array_values(array_unique($excludedModuleIds));

		// Determine pages to skip (exporter admin pages + excluded module admin pages + non-system users)
		$skipPageIds = [];
		$currentPage = $wire->page;
		if ($currentPage instanceof Page && $currentPage->id > 0 && $ownModuleClass !== null) {
			$ownModId = (int) $modulesApi->getModuleID($ownModuleClass);
			if ($ownModId > 0 && (int) $currentPage->getUnformatted('process') === $ownModId) {
				$skipPageIds[] = (int) $currentPage->id;
			}
		}

		if ($excludedModuleIds !== []) {
			foreach ($wire->pages->findMany('template=admin, include=all') as $adminPage) {
				$procRaw = $adminPage->getUnformatted('process');
				$procId = is_object($procRaw)
					? (int) $modulesApi->getModuleID($procRaw)
					: (int) $procRaw;
				if ($procId > 0 && in_array($procId, $excludedModuleIds, true)) {
					$skipPageIds[] = (int) $adminPage->id;
				}
			}
		}

		if ($excludingUsers) {
			foreach (SiteScopeHelper::resolveExcludedUserIds($wire) as $uid) {
				$skipPageIds[] = $uid;
			}
		}
		$skipPageIds = array_values(array_unique(array_filter($skipPageIds, static fn(int $id): bool => $id > 0)));

		// Build table policy map (defaults -> contributors -> explicit plan overrides)
		$allTables = $database->getTables(false);
		$knownFieldTables = [];
		foreach ($wire->fields as $field) {
			$knownFieldTables[$field->getTable()] = true;
		}

		$contributorPolicies = $rules->getTablePolicies();
		$effectivePolicies = [];
		foreach ($allTables as $table) {
			$classified = PreflightAuditor::classifyTable($table, $knownFieldTables, $contributorPolicies);
			$effectivePolicies[$table] = $classified['defaultPolicy'];
		}

		foreach ($plan->tablePolicies as $table => $policy) {
			if (isset($effectivePolicies[$table])) {
				$effectivePolicies[$table] = $policy;
			}
		}

		if (!in_array('permissions', $extras, true) && isset($effectivePolicies['field_permissions'])) {
			$effectivePolicies['field_permissions'] = 'schema_only';
		}
		if (!in_array('roles', $extras, true) && isset($effectivePolicies['field_roles'])) {
			$effectivePolicies['field_roles'] = 'schema_only';
		}
		if ($excludingUsers) {
			if (isset($effectivePolicies['field_email'])) {
				$effectivePolicies['field_email'] = 'schema_only';
			}
			if (isset($effectivePolicies['field_pass'])) {
				$effectivePolicies['field_pass'] = 'schema_only';
			}
		}

		$excludeTables = [];
		$excludeExportTables = [];
		foreach ($effectivePolicies as $table => $policy) {
			if ($policy === 'exclude') {
				$excludeTables[] = $table;
			} elseif ($policy === 'schema_only') {
				$excludeExportTables[] = $table;
			}
		}

		// Determine tables requiring in-memory JSON scrubbing (exported manually after DDL dump)
		$scrubbedTables = [];
		if ($plan->scrubSecrets) {
			if (($effectivePolicies['modules'] ?? '') === 'data') {
				$scrubbedTables[] = 'modules';
			}
			foreach ($rules->getTableJsonSecretFields() as $rule) {
				if (($effectivePolicies[$rule['table']] ?? '') === 'data' && !in_array($rule['table'], $scrubbedTables, true)) {
					$scrubbedTables[] = $rule['table'];
				}
			}
		}

		$backupExcludeExportTables = array_values(array_unique(array_merge($excludeExportTables, $scrubbedTables)));

		// Build validated WHERE SQL clauses
		$whereSQL = [];
		if ($skipPageIds !== []) {
			$skipCsv = implode(',', $skipPageIds);
			$whereSQL['/^(pages_access|pages_parents)$/'] = ["pages_id NOT IN({$skipCsv})"];
			$fieldTables = $this->getFieldTablesWithPagesId($database);
			if ($fieldTables !== []) {
				$whereSQL['/^(' . implode('|', array_map(static fn(string $t): string => preg_quote($t, '/'), $fieldTables)) . ')$/'] = [
					"pages_id NOT IN({$skipCsv})",
				];
			}
			$whereSQL['pages'] = ["id NOT IN({$skipCsv})"];
			$whereSQL['pages_parents'] = ["parents_id NOT IN({$skipCsv})", "pages_id NOT IN({$skipCsv})"];
			if ($database->tableExists('pages_meta') && $database->columnExists('pages_meta', 'source_id')) {
				$whereSQL['pages_meta'] = ["source_id NOT IN({$skipCsv})"];
			}
			if ($database->tableExists('pages_sortfields') && $database->columnExists('pages_sortfields', 'pages_id')) {
				$whereSQL['pages_sortfields'] = ["pages_id NOT IN({$skipCsv})"];
			}
		}

		if ($excludedModuleIds !== []) {
			$whereSQL['modules'] = ['id NOT IN(' . implode(',', $excludedModuleIds) . ')'];
		}

		$filteredTables = [];
		if ($plan->applyContributorRowFilters) {
			foreach ($rules->getRowFilters() as $filter) {
				if ($filter['onlyWhenExcludingUsers'] && !$excludingUsers) {
					continue;
				}
				$table = $filter['table'];
				if (($effectivePolicies[$table] ?? '') !== 'data') {
					continue;
				}
				$condition = $this->compileExclusionCondition($database, $table, $filter['column'], $filter['operator'], $filter['values']);
				if ($condition === null) {
					continue;
				}
				$whereSQL[$table] = array_merge($whereSQL[$table] ?? [], [$condition]);
				$filteredTables[] = $table;
			}
		}
		$filteredTables = array_values(array_unique($filteredTables));

		// Build WireDatabaseBackup options
		$findReplaceCreateTable = [];
		if (!$plan->preserveModernEngine) {
			if ((string) $config->dbCharset === 'utf8mb4') {
				$findReplaceCreateTable['DEFAULT CHARSET=utf8mb4'] = 'DEFAULT CHARSET=utf8';
			}
			if ((string) $config->dbEngine === 'InnoDB') {
				$findReplaceCreateTable['ENGINE=InnoDB'] = 'ENGINE=MyISAM';
			}
		}

		$backup = new WireDatabaseBackup($installDir);
		$backup->setDatabase($database);
		$backup->setDatabaseConfig($config);

		$backupWhereSql = $whereSQL;
		// When modules/scrubbed tables are exported via our in-memory scrubber, pass extraSQL separately afterwards
		$resultFile = $backup->backup([
			'filename' => 'install.sql',
			'exec' => false,
			'findReplaceCreateTable' => $findReplaceCreateTable,
			'excludeTables' => $excludeTables,
			'excludeExportTables' => $backupExcludeExportTables,
			'whereSQL' => $backupWhereSql,
			'extraSQL' => [],
		]);

		$errors = $backup->errors();
		if (!is_string($resultFile) || !is_file($resultFile)) {
			return [
				'file' => '',
				'bytes' => 0,
				'scrubbedTables' => [],
				'filteredTables' => $filteredTables,
				'errors' => $errors !== [] ? array_values(array_map('strval', $errors)) : ['WireDatabaseBackup failed to create install.sql.'],
			];
		}

		// Build post-insert SQL statements (user ID normalization across pages + contributor tables)
		$extraSQL = [];
		if ($excludingUsers) {
			$superId = (int) $config->superUserPageID;
			if (($effectivePolicies['pages'] ?? '') === 'data') {
				$extraSQL[] = "UPDATE `pages` SET `created_users_id`={$superId}, `modified_users_id`={$superId}, `created`=NOW(), `modified`=NOW();";
			}
			foreach ($rules->getUserIdColumns() as $table => $cols) {
				if (($effectivePolicies[$table] ?? '') !== 'data') {
					continue;
				}
				if (!$database->tableExists($table)) {
					continue;
				}
				$sets = [];
				foreach ($cols as $col) {
					if ($database->columnExists($table, $col)) {
						$safeCol = $database->escapeCol($col);
						$sets[] = "`{$safeCol}`={$superId}";
					}
				}
				if ($sets !== []) {
					$safeTable = $database->escapeTable($table);
					$extraSQL[] = "UPDATE `{$safeTable}` SET " . implode(', ', $sets) . ';';
				}
			}
		}

		if ($scrubbedTables !== [] || $extraSQL !== []) {
			$this->appendScrubbedTablesAndExtraSql(
				$resultFile,
				$scrubbedTables,
				$whereSQL,
				$extraSQL,
				$plan,
				$rules,
				$database,
			);
		}

		return [
			'file' => $resultFile,
			'bytes' => (int) (filesize($resultFile) ?: 0),
			'scrubbedTables' => $scrubbedTables,
			'filteredTables' => $filteredTables,
			'errors' => array_values(array_map('strval', $errors)),
		];
	}

	/**
	 * Append scrubbed table INSERT statements and extraSQL right before the `# --- /WireDatabaseBackup` footer.
	 *
	 * @param list<string> $scrubbedTables
	 * @param array<string, list<string>> $whereSQL
	 * @param list<string> $extraSQL
	 */
	private function appendScrubbedTablesAndExtraSql(
		string $sqlFile,
		array $scrubbedTables,
		array $whereSQL,
		array $extraSQL,
		ExportPlan $plan,
		MergedContributorRules $rules,
		\ProcessWire\WireDatabasePDO $database,
	): void {
		$fp = fopen($sqlFile, 'r+b');
		if ($fp === false) {
			return;
		}

		$stat = fstat($fp);
		$fileSize = is_array($stat) ? max(0, (int) $stat['size']) : 0;
		$tailReadLen = min(4096, $fileSize);
		$tailOffset = max(0, $fileSize - $tailReadLen);
		$tail = '';
		if ($tailReadLen > 0) {
			fseek($fp, $tailOffset);
			$read = fread($fp, $tailReadLen);
			$tail = is_string($read) ? $read : '';
		}

		$footerMarker = '# ' . WireDatabaseBackup::fileFooter;
		$footerRelPos = strrpos($tail, $footerMarker);
		if ($footerRelPos !== false) {
			$footerStart = max(0, $tailOffset + $footerRelPos);
			$footerLine = substr($tail, $footerRelPos);
			fseek($fp, $footerStart);
			ftruncate($fp, $footerStart);
		} else {
			$footerLine = $footerMarker;
			fseek($fp, $fileSize);
		}

		foreach ($scrubbedTables as $table) {
			$conditions = $this->resolveWhereConditionsForTable($table, $whereSQL);
			$this->streamScrubbedTableInserts($fp, $table, $conditions, $plan, $rules, $database);
		}

		foreach ($extraSQL as $sql) {
			fwrite($fp, "\n" . rtrim($sql, '; ') . ";\n");
		}

		fwrite($fp, "\n" . ltrim($footerLine) . "\n");
		fclose($fp);
	}

	/**
	 * @param resource $fp
	 * @param list<string> $conditions
	 */
	private function streamScrubbedTableInserts(
		$fp,
		string $table,
		array $conditions,
		ExportPlan $plan,
		MergedContributorRules $rules,
		\ProcessWire\WireDatabasePDO $database,
	): void {
		if (!$database->tableExists($table)) {
			return;
		}

		$safeTable = $database->escapeTable($table);
		$colStmt = $database->query("SHOW COLUMNS FROM `{$safeTable}`");
		if ($colStmt === false) {
			return;
		}

		$columns = [];
		$columnTypes = [];
		while ($colRow = $colStmt->fetch(\PDO::FETCH_NUM)) {
			if (!is_array($colRow)) {
				continue;
			}
			$columns[] = (string) $colRow[0];
			$columnTypes[] = (string) $colRow[1];
		}
		$colStmt->closeCursor();

		if ($columns === []) {
			return;
		}

		$columnsSql = '`' . implode('`, `', array_map(static fn(string $c): string => $database->escapeCol($c), $columns)) . '`';
		$selectSql = "SELECT {$columnsSql} FROM `{$safeTable}`";
		if ($conditions !== []) {
			$selectSql .= ' WHERE (' . implode(') AND (', $conditions) . ')';
		}

		$stmt = $database->prepare($selectSql);
		$bufferedAttr = \Pdo\Mysql::ATTR_USE_BUFFERED_QUERY;
		$prevBuffered = null;
		try {
			$prevBuffered = $database->getAttribute($bufferedAttr);
			if ($prevBuffered !== false) {
				$database->setAttribute($bufferedAttr, false);
			}
		} catch (\Throwable) {
			$prevBuffered = null;
		}

		$wroteRows = false;
		try {
			$database->execute($stmt);

			while ($assocRow = $stmt->fetch(\PDO::FETCH_ASSOC)) {
				if (!is_array($assocRow)) {
					continue;
				}

				if ($table === 'modules' && isset($assocRow['data']) && is_string($assocRow['data'])) {
					$modClass = (string) ($assocRow['class'] ?? '');
					$assocRow['data'] = $this->secretScanner->scrubModuleDataJson(
						$modClass,
						$assocRow['data'],
						$rules,
						$plan->scrubSecrets,
						$plan->secretKeepAllowlist,
					);
				} else {
					$assocRow = $this->secretScanner->scrubContributorTableRow(
						$table,
						$assocRow,
						$rules,
						$plan->scrubSecrets,
						$plan->secretKeepAllowlist,
					);
				}

				$values = [];
				foreach ($columns as $idx => $colName) {
					$val = $assocRow[$colName] ?? null;
					$colType = $columnTypes[$idx];
					if ($val === null) {
						$values[] = 'NULL';
					} elseif (stripos($colType, 'bit') === 0 && ctype_digit((string) $val)) {
						$values[] = (string) $val;
					} else {
						$values[] = $database->quote((string) $val);
					}
				}

				fwrite($fp, "\nINSERT INTO `{$safeTable}` ({$columnsSql}) VALUES(" . implode(', ', $values) . ');');
				$wroteRows = true;
			}
		} finally {
			$stmt->closeCursor();
			if ($prevBuffered !== null && $prevBuffered !== false) {
				try {
					$database->setAttribute($bufferedAttr, $prevBuffered);
				} catch (\Throwable) {
					// Ignore attribute restoration failure on disconnect
				}
			}
		}

		if ($wroteRows) {
			fwrite($fp, "\n");
		}
	}

	/**
	 * Match exact and regex keys in `$whereSQL` using the same semantics as `WireDatabaseBackup::backupPDO()`.
	 *
	 * @param array<string, list<string>> $whereSQL
	 * @return list<string>
	 */
	private function resolveWhereConditionsForTable(string $table, array $whereSQL): array
	{
		$conditions = [];
		foreach ($whereSQL as $pattern => $clauses) {
			if ($pattern === $table || (str_starts_with($pattern, '/') && preg_match($pattern, $table) === 1)) {
				foreach ($clauses as $clause) {
					$conditions[] = $clause;
				}
			}
		}

		return array_values(array_unique($conditions));
	}

	/**
	 * @param list<string> $values
	 */
	private function compileExclusionCondition(
		\ProcessWire\WireDatabasePDO $database,
		string $table,
		string $column,
		string $operator,
		array $values,
	): ?string {
		if ($values === [] || !$database->tableExists($table) || !$database->columnExists($table, $column)) {
			return null;
		}
		$safeCol = $database->escapeCol($column);

		if ($operator === 'equals') {
			$quoted = array_map(static fn(string $v): string => $database->quote($v), $values);

			return "(`{$safeCol}` IS NULL OR `{$safeCol}` NOT IN(" . implode(', ', $quoted) . '))';
		}

		if ($operator === 'prefix') {
			$clauses = [];
			foreach ($values as $prefix) {
				$escaped = addcslashes($prefix, '\\%_');
				$clauses[] = "`{$safeCol}` NOT LIKE " . $database->quote($escaped . '%');
			}

			return "(`{$safeCol}` IS NULL OR (" . implode(' AND ', $clauses) . '))';
		}

		return null;
	}

	/**
	 * @return list<int>
	 */
	private function resolveExcludedModuleIds(ExportPlan $plan, \ProcessWire\Modules $modulesApi): array
	{
		$siteModulesPath = rtrim((string) $this->wire()->config->paths->siteModules, '/\\');
		if ($siteModulesPath === '' || !is_dir($siteModulesPath)) {
			return [];
		}

		$includeAllModulesDir = $plan->siteDirectories['modules'] ?? true;
		$defaultExcludedModules = PreflightAuditor::DEV_RECOMMENDED_EXCLUDES;
		$entries = scandir($siteModulesPath);
		if (!is_array($entries)) {
			return [];
		}

		$excludedIds = [];
		foreach ($entries as $entry) {
			if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
				continue;
			}
			$dir = $siteModulesPath . DIRECTORY_SEPARATOR . $entry;
			if (!is_dir($dir) || is_link($dir)) {
				continue;
			}

			$isExcluded = !$includeAllModulesDir
				|| (in_array($entry, $defaultExcludedModules, true) && !($plan->includedModules[$entry] ?? false))
				|| (array_key_exists($entry, $plan->includedModules) && !$plan->includedModules[$entry]);

			if (!$isExcluded) {
				continue;
			}

			foreach (PreflightAuditor::discoverModuleClassesInDirectory($dir) as $class) {
				$id = (int) $modulesApi->getModuleID($class);
				if ($id > 0) {
					$excludedIds[] = $id;
				}
			}
		}

		return array_values(array_unique($excludedIds));
	}

	/**
	 * @return list<string>
	 */
	private function getFieldTablesWithPagesId(\ProcessWire\WireDatabasePDO $database): array
	{
		$tables = [];
		foreach ($database->getTables(false) as $table) {
			if (str_starts_with($table, 'field_') && $database->columnExists($table, 'pages_id')) {
				$tables[] = $table;
			}
		}

		return $tables;
	}
}
