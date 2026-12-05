<?php

declare(strict_types=1);

namespace Totoglu\ProcessReactExportProfile\Engine;

use ProcessWire\Wire;
use Totoglu\ProcessReactExportProfile\Contributor\ContributorRuleSet;
use Totoglu\ProcessReactExportProfile\Contributor\MergedContributorRules;

/**
 * Scans `$config`, `modules.data` JSON payloads, and contributor-declared table JSON columns
 * for secrets, credentials, API keys, and tokens, producing masked findings and performing
 * non-destructive in-memory redaction during export.
 *
 * @phpstan-import-type TableJsonSecretRule from ContributorRuleSet
 * @phpstan-type SecretFinding array{
 *   id: string,
 *   source: 'config'|'module'|'table_json',
 *   location: string,
 *   key: string,
 *   maskedPreview: string,
 *   reason: string,
 *   defaultScrub: bool
 * }
 */
class SecretScanner extends Wire
{
	public const string KEY_PATTERN = '/(secret|password|passwd|passphrase|token|api[_-]?key|apikey|private[_-]?key|client[_-]?secret|signing[_-]?key|webhook[_-]?secret|auth[_-]?key|^dsn$|userAuthSalt)/i';

	/**
	 * Scan live configuration, installed module settings, and contributor-flagged table JSON columns.
	 *
	 * @param array<string, array{property: string, statement: string, valueSource: string, preview: string, isCustom: bool}> $configDiffs
	 * @return list<SecretFinding>
	 */
	public function scan(MergedContributorRules $rules, array $configDiffs = []): array
	{
		$findings = [];

		// 1. Scan custom $config->* diffs
		foreach ($configDiffs as $property => $diff) {
			if (ConfigCompiler::containsSensitiveKey($property, $diff['valueSource'])) {
				$findings[] = [
					'id' => 'config:' . $property,
					'source' => 'config',
					'location' => 'site/config.php',
					'key' => '$config->' . $property,
					'maskedPreview' => self::maskScalar($diff['valueSource']),
					'reason' => 'Sensitive configuration property detected in site/config.php.',
					'defaultScrub' => true,
				];
			}
		}

		// 2. Scan modules.data JSON rows
		$findings = array_merge($findings, $this->scanModulesTable($rules));

		// 3. Scan contributor-declared table JSON secret fields
		$findings = array_merge($findings, $this->scanContributorTableJson($rules));

		return $findings;
	}

	/**
	 * Collect redacted secret literal strings (`strlen >= 8`) targeted for redaction by a given ExportPlan.
	 *
	 * @return list<string>
	 */
	public function collectRedactedSecretValuesForPlan(
		\Totoglu\ProcessReactExportProfile\Plan\ExportPlan $plan,
		MergedContributorRules $rules,
		ConfigCompiler $configCompiler,
	): array {
		if (!$plan->scrubSecrets) {
			return [];
		}

		$configDiffs = $configCompiler->findConfigDifferences($plan->extras);

		return $this->collectRedactedSecretValues(
			$rules,
			$configDiffs,
			$plan->secretKeepAllowlist,
			$plan->extras,
		);
	}

	/**
	 * Collect raw secret literal strings (`strlen >= 8`) that were targeted for redaction,
	 * so `ProfileVerifier` can verify zero unintended leaks in `config.php` and `install/install.sql`.
	 *
	 * @param array<string, array{property: string, statement: string, valueSource: string, preview: string, isCustom: bool}> $configDiffs
	 * @param list<string> $keepAllowlist
	 * @param list<string> $extras
	 * @return list<string>
	 */
	public function collectRedactedSecretValues(
		MergedContributorRules $rules,
		array $configDiffs = [],
		array $keepAllowlist = [],
		array $extras = [],
	): array {
		$values = [];

		// 1. Collect redacted $config->* values
		foreach ($configDiffs as $property => $diff) {
			if (!ConfigCompiler::containsSensitiveKey($property, $diff['valueSource'])) {
				continue;
			}
			if (in_array('config:' . $property, $keepAllowlist, true)) {
				continue;
			}
			if ($property === 'userAuthSalt' && in_array('users', $extras, true)) {
				continue;
			}
			$topSensitive = preg_match(self::KEY_PATTERN, $property) === 1;
			foreach ($this->extractStringLiteralsFromPhpExpr($diff['valueSource'], !$topSensitive) as $literal) {
				if (strlen($literal) >= 8) {
					$values[] = $literal;
				}
			}
		}

		// 2. Collect redacted modules.data secret values
		$declaredByModule = $rules->getModuleSecretKeys();
		$this->eachModuleConfigRow(function (string $class, array $decoded) use ($declaredByModule, $keepAllowlist, &$values): void {
			$this->collectRedactedRecursive(
				$decoded,
				'module:' . $class . ':',
				$declaredByModule[$class] ?? [],
				$keepAllowlist,
				$values,
			);
		});

		// 3. Collect redacted contributor table JSON secret values
		$this->eachContributorSecretRow($rules, function (array $rule, array $decoded) use ($keepAllowlist, &$values): void {
			$table = $rule['table'];
			foreach ($rule['fields'] as $fieldKey) {
				$findingId = 'table:' . $table . ':' . $rule['typeValue'] . ':' . $fieldKey;
				if (in_array($findingId, $keepAllowlist, true)) {
					continue;
				}
				$val = $this->extractNestedValue($decoded, $fieldKey);
				if ($this->isEmptySecretValue($val)) {
					continue;
				}
				$this->collectStructuredSecretStrings($val, $values);
			}
		});

		return array_values(array_unique($values));
	}

	/**
	 * Scrub sensitive keys from a `modules.data` JSON string according to active rules and keep allowlist.
	 *
	 * @param list<string> $keepAllowlist Finding IDs explicitly kept (superuser-only)
	 */
	public function scrubModuleDataJson(
		string $moduleClass,
		string $rawJson,
		MergedContributorRules $rules,
		bool $scrubSecrets,
		array $keepAllowlist = [],
	): string {
		if (!$scrubSecrets || self::isInternalModuleCacheClass($moduleClass) || trim($rawJson) === '') {
			return $rawJson;
		}

		$decoded = json_decode($rawJson, true);
		if (!is_array($decoded)) {
			return $rawJson;
		}

		$declaredKeys = $rules->getModuleSecretKeys()[$moduleClass] ?? [];
		$changed = false;

		$scrubbed = $this->scrubAssocRecursive(
			$decoded,
			'module:' . $moduleClass . ':',
			$declaredKeys,
			$keepAllowlist,
			$changed,
		);

		if (!$changed) {
			return $rawJson;
		}

		$encoded = json_encode($scrubbed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

		return is_string($encoded) ? $encoded : $rawJson;
	}

	/**
	 * Scrub contributor-declared JSON fields inside a single database row in memory.
	 *
	 * @param array<string, mixed> $row
	 * @param list<string> $keepAllowlist
	 * @return array<string, mixed>
	 */
	public function scrubContributorTableRow(
		string $tableName,
		array $row,
		MergedContributorRules $rules,
		bool $scrubSecrets,
		array $keepAllowlist = [],
	): array {
		if (!$scrubSecrets) {
			return $row;
		}

		$tableRules = [];
		foreach ($rules->getTableJsonSecretFields() as $rule) {
			if ($rule['table'] === $tableName) {
				$tableRules[] = $rule;
			}
		}

		if ($tableRules === []) {
			return $row;
		}

		foreach ($tableRules as $rule) {
			$typeCol = $rule['typeColumn'];
			$jsonCol = $rule['jsonColumn'];
			if ((string) ($row[$typeCol] ?? '') !== $rule['typeValue']) {
				continue;
			}
			$rawJson = $row[$jsonCol] ?? null;
			if (!is_string($rawJson) || trim($rawJson) === '') {
				continue;
			}
			$decoded = json_decode($rawJson, true);
			if (!is_array($decoded)) {
				continue;
			}

			$changed = false;
			$prefix = 'table:' . $tableName . ':' . $rule['typeValue'] . ':';
			$decoded = $this->scrubFlaggedJsonObject($decoded, $rule['fields'], $prefix, $keepAllowlist, $changed);
			if ($changed) {
				$encoded = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
				if (is_string($encoded)) {
					$row[$jsonCol] = $encoded;
				}
			}
		}

		return $row;
	}

	/**
	 * Produce a safely masked preview string without leaking full credentials.
	 */
	public static function maskScalar(mixed $value): string
	{
		if (is_array($value)) {
			return '[redacted ' . count($value) . ' item(s)]';
		}

		$str = trim((string) $value);
		if ($str === '' || $str === '[]' || $str === '{}') {
			return '';
		}

		$len = strlen($str);
		if ($len <= 8) {
			return str_repeat('•', max(4, $len));
		}

		return substr($str, 0, 3) . '••••' . substr($str, -3);
	}

	/**
	 * @return list<SecretFinding>
	 */
	private function scanModulesTable(MergedContributorRules $rules): array
	{
		$findings = [];
		$declaredByModule = $rules->getModuleSecretKeys();

		$this->eachModuleConfigRow(function (string $class, array $decoded) use ($declaredByModule, &$findings): void {
			$this->collectFindingsRecursive(
				$decoded,
				"modules.data ({$class})",
				'module:' . $class . ':',
				$declaredByModule[$class] ?? [],
				$findings,
			);
		});

		return $findings;
	}

	/**
	 * @return list<SecretFinding>
	 */
	private function scanContributorTableJson(MergedContributorRules $rules): array
	{
		$findings = [];

		$this->eachContributorSecretRow($rules, function (array $rule, array $decoded) use (&$findings): void {
			$table = $rule['table'];
			$jsonCol = $rule['jsonColumn'];
			foreach ($rule['fields'] as $fieldKey) {
				$val = $this->extractNestedValue($decoded, $fieldKey);
				if ($this->isEmptySecretValue($val)) {
					continue;
				}
				$findingId = 'table:' . $table . ':' . $rule['typeValue'] . ':' . $fieldKey;
				if (isset($findings[$findingId])) {
					continue;
				}
				$findings[$findingId] = [
					'id' => $findingId,
					'source' => 'table_json',
					'location' => "{$table}.{$jsonCol} [{$rule['typeValue']}]",
					'key' => $fieldKey,
					'maskedPreview' => self::maskScalar($val),
					'reason' => $rule['reason'] !== '' ? $rule['reason'] : 'Contributor-declared secret field.',
					'defaultScrub' => true,
				];
			}
		});

		return array_values($findings);
	}

	/**
	 * @param callable(string, array<mixed>): void $callback
	 */
	private function eachModuleConfigRow(callable $callback): void
	{
		$database = $this->wire()->database;
		if (!$database->tableExists('modules')) {
			return;
		}

		$stmt = $database->prepare('SELECT `class`, `data` FROM `modules` WHERE `data` IS NOT NULL AND `data` != :empty');
		$stmt->bindValue(':empty', '', \PDO::PARAM_STR);
		$database->execute($stmt);

		while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
			if (!is_array($row)) {
				continue;
			}
			$class = (string) ($row['class'] ?? '');
			$rawData = (string) ($row['data'] ?? '');
			if (self::isInternalModuleCacheClass($class) || trim($rawData) === '') {
				continue;
			}

			$decoded = json_decode($rawData, true);
			if (is_array($decoded)) {
				$callback($class, $decoded);
			}
		}
		$stmt->closeCursor();
	}

	/**
	 * @param callable(TableJsonSecretRule, array<mixed>): void $callback
	 */
	private function eachContributorSecretRow(MergedContributorRules $rules, callable $callback): void
	{
		$database = $this->wire()->database;
		$allTables = $database->getTables();

		foreach ($rules->getTableJsonSecretFields() as $rule) {
			$table = $rule['table'];
			if (!in_array($table, $allTables, true)) {
				continue;
			}
			$jsonCol = $rule['jsonColumn'];
			$typeCol = $rule['typeColumn'];
			if (!$database->columnExists($table, $jsonCol) || !$database->columnExists($table, $typeCol)) {
				continue;
			}

			$safeTable = $database->escapeTable($table);
			$safeJsonCol = $database->escapeCol($jsonCol);
			$safeTypeCol = $database->escapeCol($typeCol);

			$stmt = $database->prepare("SELECT `{$safeJsonCol}` FROM `{$safeTable}` WHERE `{$safeTypeCol}` = :typeVal");
			$stmt->bindValue(':typeVal', $rule['typeValue'], \PDO::PARAM_STR);
			$database->execute($stmt);

			while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
				if (!is_array($row)) {
					continue;
				}
				$raw = $row[$jsonCol] ?? null;
				if (!is_string($raw) || trim($raw) === '') {
					continue;
				}
				$decoded = json_decode($raw, true);
				if (is_array($decoded)) {
					$callback($rule, $decoded);
				}
			}
			$stmt->closeCursor();
		}
	}

	/**
	 * @param array<mixed> $data
	 * @param list<string> $declaredKeys
	 * @param list<SecretFinding> $findings
	 */
	private function collectFindingsRecursive(
		array $data,
		string $location,
		string $idPrefix,
		array $declaredKeys,
		array &$findings,
		string $keyPath = '',
	): void {
		foreach ($data as $key => $value) {
			$keyStr = (string) $key;
			$fullPath = $keyPath === '' ? $keyStr : $keyPath . '.' . $keyStr;
			$isDeclared = in_array($keyStr, $declaredKeys, true) || in_array($fullPath, $declaredKeys, true);
			$isHeuristic = preg_match(self::KEY_PATTERN, $keyStr) === 1;

			if ($isDeclared || $isHeuristic) {
				if (!$this->isEmptySecretValue($value)) {
					$findingId = $idPrefix . $fullPath;
					$findings[] = [
						'id' => $findingId,
						'source' => 'module',
						'location' => $location,
						'key' => $fullPath,
						'maskedPreview' => self::maskScalar($value),
						'reason' => $isDeclared
							? 'Declared sensitive setting in module manifest.'
							: 'Credential pattern detected by secret scanner.',
						'defaultScrub' => true,
					];
				}
				continue;
			}

			if (is_array($value)) {
				$this->collectFindingsRecursive($value, $location, $idPrefix, $declaredKeys, $findings, $fullPath);
			}
		}
	}

	/**
	 * @param array<mixed> $data
	 * @param list<string> $declaredKeys
	 * @param list<string> $keepAllowlist
	 * @return array<mixed>
	 */
	private function scrubAssocRecursive(
		array $data,
		string $idPrefix,
		array $declaredKeys,
		array $keepAllowlist,
		bool &$changed,
		string $keyPath = '',
	): array {
		foreach ($data as $key => $value) {
			$keyStr = (string) $key;
			$fullPath = $keyPath === '' ? $keyStr : $keyPath . '.' . $keyStr;
			$isDeclared = in_array($keyStr, $declaredKeys, true) || in_array($fullPath, $declaredKeys, true);
			$isHeuristic = preg_match(self::KEY_PATTERN, $keyStr) === 1;

			if ($isDeclared || $isHeuristic) {
				$findingId = $idPrefix . $fullPath;
				if (!in_array($findingId, $keepAllowlist, true) && !$this->isEmptySecretValue($value)) {
					$data[$key] = is_array($value) ? [] : '';
					$changed = true;
				}
				continue;
			}

			if (is_array($value)) {
				$data[$key] = $this->scrubAssocRecursive($value, $idPrefix, $declaredKeys, $keepAllowlist, $changed, $fullPath);
			}
		}

		return $data;
	}

	/**
	 * @param array<mixed> $decoded
	 * @param list<string> $flaggedFields
	 * @param list<string> $keepAllowlist
	 * @return array<mixed>
	 */
	private function scrubFlaggedJsonObject(
		array $decoded,
		array $flaggedFields,
		string $idPrefix,
		array $keepAllowlist,
		bool &$changed,
	): array {
		foreach ($flaggedFields as $fieldKey) {
			$findingId = $idPrefix . $fieldKey;
			if (in_array($findingId, $keepAllowlist, true)) {
				continue;
			}

			if (array_key_exists($fieldKey, $decoded)) {
				$val = $decoded[$fieldKey];
				if (!$this->isEmptySecretValue($val)) {
					$decoded[$fieldKey] = $this->redactStructuredFieldValue($val);
					$changed = true;
				}
			} elseif (isset($decoded['data']) && is_array($decoded['data']) && array_key_exists($fieldKey, $decoded['data'])) {
				// Support multi-language or nested `data.<field>` containers
				$val = $decoded['data'][$fieldKey];
				if (!$this->isEmptySecretValue($val)) {
					$decoded['data'][$fieldKey] = $this->redactStructuredFieldValue($val);
					$changed = true;
				}
			}
		}

		return $decoded;
	}

	/**
	 * Redact a flagged JSON field while preserving empty JSON shapes when the value holds serialized JSON.
	 */
	private function redactStructuredFieldValue(mixed $value): mixed
	{
		if (is_array($value)) {
			// Check if KV array where values are JSON config objects (e.g. oauth_providers_kv)
			$scrubbed = [];
			foreach ($value as $k => $v) {
				if (is_string($v)) {
					$inner = json_decode($v, true);
					if (is_array($inner)) {
						$dummyChanged = false;
						$redactedInner = $this->scrubAssocRecursive($inner, '__unused:', [], [], $dummyChanged);
						$encodedInner = json_encode($redactedInner, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
						$scrubbed[$k] = is_string($encodedInner) ? $encodedInner : '';
						continue;
					}
				}
				$scrubbed[$k] = is_array($v) ? [] : '';
			}

			return $scrubbed;
		}

		if (is_string($value)) {
			$trim = trim($value);
			if (str_starts_with($trim, '[') && str_ends_with($trim, ']')) {
				return '[]';
			}
			if (str_starts_with($trim, '{') && str_ends_with($trim, '}')) {
				return '{}';
			}

			return '';
		}

		return '';
	}

	/**
	 * @param array<mixed> $decoded
	 */
	private function extractNestedValue(array $decoded, string $fieldKey): mixed
	{
		if (array_key_exists($fieldKey, $decoded)) {
			return $decoded[$fieldKey];
		}
		if (isset($decoded['data']) && is_array($decoded['data']) && array_key_exists($fieldKey, $decoded['data'])) {
			return $decoded['data'][$fieldKey];
		}

		return null;
	}

	private function isEmptySecretValue(mixed $value): bool
	{
		if ($value === null || $value === '' || $value === [] || $value === false) {
			return true;
		}
		if (is_string($value)) {
			$trim = trim($value);

			return $trim === '' || $trim === '[]' || $trim === '{}' || $trim === 'null';
		}

		return false;
	}

	/**
	 * Safely tokenize a PHP value expression and extract unquoted string literals without eval().
	 *
	 * @return list<string>
	 */
	private function extractStringLiteralsFromPhpExpr(string $phpExpr, bool $sensitiveAssocValuesOnly = false): array
	{
		if (trim($phpExpr) === '') {
			return [];
		}

		$strings = [];
		try {
			$tokens = token_get_all('<?php ' . $phpExpr);
		} catch (\Throwable) {
			return [];
		}

		$count = count($tokens);
		$currentAssocKey = null;
		for ($i = 0; $i < $count; $i++) {
			$token = $tokens[$i];
			if ($token === ',' || $token === '[' || $token === ']' || $token === ';') {
				$currentAssocKey = null;
				continue;
			}
			if (!is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING) {
				continue;
			}
			$raw = $token[1];
			if (strlen($raw) < 2) {
				continue;
			}
			$quote = $raw[0];
			$inner = substr($raw, 1, -1);
			$decoded = $quote === "'"
				? str_replace(["\\'", "\\\\"], ["'", "\\"], $inner)
				: stripcslashes($inner);
			if ($decoded === '') {
				continue;
			}

			// Detect array key followed by `=>`
			$isArrayKey = false;
			for ($j = $i + 1; $j < $count; $j++) {
				$next = $tokens[$j];
				if (is_array($next) && in_array($next[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
					continue;
				}
				if (is_array($next) && $next[0] === T_DOUBLE_ARROW) {
					$isArrayKey = true;
				}
				break;
			}

			if ($isArrayKey) {
				$currentAssocKey = $decoded;
				continue;
			}

			if (!$sensitiveAssocValuesOnly || ($currentAssocKey !== null && preg_match(self::KEY_PATTERN, $currentAssocKey) === 1)) {
				$strings[] = $decoded;
			}
			$currentAssocKey = null;
		}

		return $strings;
	}

	/**
	 * @param array<mixed> $data
	 * @param list<string> $declaredKeys
	 * @param list<string> $keepAllowlist
	 * @param list<string> $values
	 */
	private function collectRedactedRecursive(
		array $data,
		string $idPrefix,
		array $declaredKeys,
		array $keepAllowlist,
		array &$values,
		string $keyPath = '',
	): void {
		foreach ($data as $key => $value) {
			$keyStr = (string) $key;
			$fullPath = $keyPath === '' ? $keyStr : $keyPath . '.' . $keyStr;
			$isDeclared = in_array($keyStr, $declaredKeys, true) || in_array($fullPath, $declaredKeys, true);
			$isHeuristic = preg_match(self::KEY_PATTERN, $keyStr) === 1;

			if ($isDeclared || $isHeuristic) {
				$findingId = $idPrefix . $fullPath;
				if (!in_array($findingId, $keepAllowlist, true) && !$this->isEmptySecretValue($value)) {
					$this->collectLeafStringsRecursive($value, $values);
				}
				continue;
			}

			if (is_array($value)) {
				$this->collectRedactedRecursive($value, $idPrefix, $declaredKeys, $keepAllowlist, $values, $fullPath);
			}
		}
	}

	/**
	 * Extract leaf secret strings from contributor-flagged structured values while matching
	 * the exact fields redacted by `redactStructuredFieldValue()`.
	 *
	 * @param list<string> $values
	 */
	private function collectStructuredSecretStrings(mixed $value, array &$values): void
	{
		if (is_array($value)) {
			foreach ($value as $item) {
				if (is_string($item)) {
					$inner = json_decode($item, true);
					if (is_array($inner)) {
						$this->collectRedactedRecursive($inner, '__unused:', [], [], $values);
						continue;
					}
				}
				$this->collectLeafStringsRecursive($item, $values);
			}

			return;
		}

		if (is_string($value)) {
			$trim = trim($value);
			if ((str_starts_with($trim, '[') && str_ends_with($trim, ']')) || (str_starts_with($trim, '{') && str_ends_with($trim, '}'))) {
				$decoded = json_decode($trim, true);
				if (is_array($decoded)) {
					$this->collectStructuredJsonSecrets($decoded, $values);

					return;
				}
			}
			if (strlen($value) >= 8) {
				$values[] = $value;
			}
		}
	}

	/**
	 * @param array<mixed> $decoded
	 * @param list<string> $values
	 */
	private function collectStructuredJsonSecrets(array $decoded, array &$values): void
	{
		foreach ($decoded as $k => $v) {
			if (is_array($v)) {
				$this->collectStructuredJsonSecrets($v, $values);
				continue;
			}
			if (!is_string($v) || strlen($v) < 8) {
				continue;
			}
			if (
				is_int($k)
				|| preg_match('/^(?:key|secret|password|token)$/i', (string) $k) === 1
				|| preg_match(self::KEY_PATTERN, (string) $k) === 1
			) {
				$values[] = $v;
			}
		}
	}

	private static function isInternalModuleCacheClass(string $moduleClass): bool
	{
		return $moduleClass === '' || str_starts_with($moduleClass, '.');
	}

	/**
	 * @param list<string> $values
	 */
	private function collectLeafStringsRecursive(mixed $value, array &$values): void
	{
		if (is_string($value)) {
			if (strlen($value) >= 8) {
				$values[] = $value;
			}

			return;
		}
		if (is_array($value)) {
			foreach ($value as $item) {
				$this->collectLeafStringsRecursive($item, $values);
			}
		}
	}
}
