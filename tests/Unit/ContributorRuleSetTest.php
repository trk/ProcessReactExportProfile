<?php // __(file-not-translatable)

declare(strict_types=1);

use ProcessWire\ProcessWire;
use Totoglu\ProcessReactExportProfile\Contributor\ContributorCollector;
use Totoglu\ProcessReactExportProfile\Contributor\ContributorRuleSet;
use Totoglu\ProcessReactExportProfile\Contributor\MergedContributorRules;
use Totoglu\ProcessReactExportProfile\Engine\PreflightAuditor;

require_once __DIR__ . '/../bootstrap.php';

test('ContributorRuleSet::fromArray accepts all canonical keys and rejects unknown keys including schemaOnlyTables', function (): void {
	$valid = ContributorRuleSet::fromArray([
		'label' => 'Sample Module',
		'siteDirectories' => [
			['path' => 'sample', 'label' => 'Sample Dir', 'description' => 'Sample files', 'defaultIncluded' => true],
		],
		'assetDirectories' => [
			['path' => 'sample-assets', 'label' => 'Sample Assets'],
		],
		'excludePaths' => ['sample/cache/**'],
		'tablePolicies' => ['sample_logs' => 'schema_only'],
		'rowFilters' => [
			[
				'table' => 'entries_items',
				'column' => 'type',
				'operator' => 'equals',
				'values' => ['sample-temp'],
				'onlyWhenExcludingUsers' => true,
				'reason' => 'Exclude transient records',
			],
		],
		'userIdColumns' => ['sample_orders' => ['user_id']],
		'moduleSecretKeys' => ['SampleMod' => ['apiSecret']],
		'tableJsonSecretFields' => [
			[
				'table' => 'sample_items',
				'jsonColumn' => 'data',
				'typeColumn' => 'type',
				'typeValue' => 'sample-conn',
				'fields' => ['token'],
				'reason' => 'API token',
			],
		],
		'finishSteps' => [
			['id' => 'sample-step', 'label' => 'Rebuild', 'module' => 'SampleMod', 'method' => 'rebuild', 'defaultEnabled' => true],
		],
		'warnings' => [
			['severity' => 'info', 'message' => 'Sample notice'],
		],
	], 'sample-mod', 'SampleMod');

	expect($valid->tablePolicies)->toBe(['sample_logs' => 'schema_only'])
		->and($valid->label)->toBe('Sample Module');

	expect(static fn(): ContributorRuleSet => ContributorRuleSet::fromArray([
		'schemaOnlyTables' => ['legacy_table'],
	], 'bad-mod', 'BadMod'))
		->toThrow(\InvalidArgumentException::class, 'tablePolicies');

	expect(static fn(): ContributorRuleSet => ContributorRuleSet::fromArray([
		'unexpectedTopLevelKey' => true,
	], 'other-mod', 'OtherMod'))
		->toThrow(\InvalidArgumentException::class, 'unexpectedTopLevelKey');
});

test('ContributorCollector catches invalid manifests into discoveryWarnings and PreflightAuditor surfaces them', function (): void {
	$pw = ProcessWire::getCurrentInstance();
	expect($pw)->not->toBeNull();

	$tmpModulesDir = sys_get_temp_dir() . '/rpe-contrib-validate-' . bin2hex(random_bytes(4));
	$badModDir = $tmpModulesDir . '/BadManifestMod';
	$goodModDir = $tmpModulesDir . '/GoodManifestMod';
	mkdir($badModDir, 0755, true);
	mkdir($goodModDir, 0755, true);

	try {
		file_put_contents($badModDir . '/profile-export.json', json_encode([
			'label' => 'Bad Manifest',
			'schemaOnlyTables' => ['some_table'],
		], JSON_THROW_ON_ERROR));

		file_put_contents($goodModDir . '/profile-export.json', json_encode([
			'label' => 'Good Manifest',
			'tablePolicies' => ['good_logs' => 'schema_only'],
		], JSON_THROW_ON_ERROR));

		$collector = new ContributorCollector();
		$pw->wire($collector);
		$sets = $collector->discoverModuleManifests($tmpModulesDir);

		expect($sets)->toHaveCount(1)
			->and($sets[0]->moduleName)->toBe('GoodManifestMod')
			->and($sets[0]->tablePolicies)->toBe(['good_logs' => 'schema_only']);

		$discoveryWarnings = $collector->getDiscoveryWarnings();
		expect($discoveryWarnings)->toHaveCount(1)
			->and($discoveryWarnings[0])->toContain('BadManifestMod/profile-export.json')
			->and($discoveryWarnings[0])->toContain('tablePolicies');

		$auditor = new PreflightAuditor();
		$pw->wire($auditor);
		$report = $auditor->audit(new MergedContributorRules($sets), null, $discoveryWarnings);

		$discoveryCodes = array_values(array_filter(
			(array) ($report['warnings'] ?? []),
			static fn(mixed $w): bool => is_array($w) && ($w['code'] ?? '') === 'CONTRIBUTOR_DISCOVERY_WARNING',
		));
		expect($discoveryCodes)->toHaveCount(1)
			->and($discoveryCodes[0]['severity'])->toBe('warning')
			->and($discoveryCodes[0]['message'])->toContain('BadManifestMod/profile-export.json')
			->and((int) ($report['metrics']['warningCount'] ?? 0))->toBe(count((array) ($report['warnings'] ?? [])));
	} finally {
		@unlink($badModDir . '/profile-export.json');
		@unlink($goodModDir . '/profile-export.json');
		@rmdir($badModDir);
		@rmdir($goodModDir);
		@rmdir($tmpModulesDir);
	}
});

test('ContributorRuleSet::fromArray surfaces explicit warnings on unsupported rowFilter operator and malformed entries while keeping valid sibling rules', function (): void {
	$warnings = [];
	$set = ContributorRuleSet::fromArray([
		'label' => 'Mixed Validation Mod',
		'siteDirectories' => [
			['path' => '../escape', 'label' => 'Bad Dir'],
			['path' => 'valid-dir', 'label' => 'Valid Dir'],
		],
		'tablePolicies' => [
			'good_logs' => 'schema_only',
			'bad_table' => 'truncate',
		],
		'rowFilters' => [
			[
				'table' => 'entries_items',
				'column' => 'type',
				'operator' => 'in',
				'values' => ['drafts', 'logs'],
			],
			[
				'table' => 'entries_items',
				'column' => 'type',
				'operator' => 'equals',
				'values' => ['valid-transient'],
			],
		],
		'tableJsonSecretFields' => [
			['table' => 'entries_items', 'jsonColumn' => 'data', 'typeColumn' => 'type', 'typeValue' => '', 'fields' => ['k']],
		],
		'finishSteps' => [
			['id' => 'INVALID_SLUG!', 'module' => 'ModA', 'method' => 'run'],
		],
	], 'mixed-mod', 'MixedMod', $warnings);

	expect($warnings)->toHaveCount(5);
	$joined = implode("\n", $warnings);
	expect($joined)->toContain('rowFilters[0]')
		->toContain('"in"')
		->toContain('tablePolicies["bad_table"]')
		->toContain('siteDirectories[0]')
		->toContain('tableJsonSecretFields[0]')
		->toContain('finishSteps[0]');

	expect($set->siteDirectories)->toHaveCount(1)
		->and($set->siteDirectories[0]['path'])->toBe('valid-dir')
		->and($set->tablePolicies)->toBe(['good_logs' => 'schema_only'])
		->and($set->rowFilters)->toHaveCount(1)
		->and($set->rowFilters[0]['operator'])->toBe('equals')
		->and($set->rowFilters[0]['values'])->toBe(['valid-transient']);
});
