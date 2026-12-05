<?php // __(file-not-translatable)

declare(strict_types=1);

use Totoglu\ProcessReactExportProfile\Contributor\ContributorRuleSet;
use Totoglu\ProcessReactExportProfile\Contributor\MergedContributorRules;
use Totoglu\ProcessReactExportProfile\Engine\ExclusionMatcher;
use Totoglu\ProcessReactExportProfile\Engine\SecretScanner;
use Totoglu\ProcessReactExportProfile\Plan\ExportPlan;

require_once __DIR__ . '/../bootstrap.php';

test('ExclusionMatcher excludes dev artifacts while strictly preserving module vendor/ and dist/', function (): void {
	$slimMatcher = new ExclusionMatcher(['assets/ai/vectors.sqlite', 'templates/**/*.map'], ExportPlan::MODE_SLIM, [
		'CustomFullMod' => ExportPlan::MODE_FULL,
	]);

	// Base security & hygiene exclusions
	expect($slimMatcher->isExcluded('down.json'))->toBeTrue()
		->and($slimMatcher->isExcluded('config-dev.php'))->toBeTrue()
		->and($slimMatcher->isExcluded('assets/sessions/sess_123'))->toBeTrue()
		->and($slimMatcher->isExcluded('assets/backups/db.sql'))->toBeTrue()
		->and($slimMatcher->isExcluded('templates/node_modules/pkg/index.js'))->toBeTrue()
		->and($slimMatcher->isExcluded('modules/MyMod/.git/HEAD'))->toBeTrue()
		->and($slimMatcher->isExcluded('assets/ai/vectors.sqlite'))->toBeTrue()
		->and($slimMatcher->isExcluded('templates/assets/app.js.map'))->toBeTrue();

	// Slim exclusions on default modules
	expect($slimMatcher->isExcluded('modules/MyMod/tests/Unit/FooTest.php'))->toBeTrue()
		->and($slimMatcher->isExcluded('modules/MyMod/resources/ts/app.tsx'))->toBeTrue()
		->and($slimMatcher->isExcluded('modules/MyMod/phpstan.neon'))->toBeTrue()
		->and($slimMatcher->isExcluded('modules/MyMod/package.json'))->toBeTrue();

	// Critical: vendor/ and dist/ MUST remain included in slim mode!
	expect($slimMatcher->isExcluded('modules/MyMod/vendor/autoload.php'))->toBeFalse()
		->and($slimMatcher->isExcluded('modules/MyMod/dist/MyMod.js'))->toBeFalse()
		->and($slimMatcher->isExcluded('modules/MyMod/MyMod.module.php'))->toBeFalse()
		->and($slimMatcher->isExcluded('templates/assets/app.js'))->toBeFalse();

	// Per-module override to full keeps tests & resources/ts
	expect($slimMatcher->isExcluded('modules/CustomFullMod/tests/Unit/FooTest.php'))->toBeFalse()
		->and($slimMatcher->isExcluded('modules/CustomFullMod/resources/ts/app.tsx'))->toBeFalse()
		->and($slimMatcher->isExcluded('modules/CustomFullMod/node_modules/foo/bar.js'))->toBeTrue();
});

test('SecretScanner scrubs module data JSON and contributor JSON fields in memory cleanly', function (): void {
	$rules = new MergedContributorRules([
		new ContributorRuleSet(
			id: 'sample-mod',
			moduleName: 'SampleMod',
			label: 'Sample',
			moduleSecretKeys: ['SampleMailer' => ['Password', 'OAuthClientSecret']],
			tableJsonSecretFields: [
				[
					'table' => 'custom_items',
					'jsonColumn' => 'data',
					'typeColumn' => 'type',
					'typeValue' => 'sample-connections',
					'fields' => ['keys_json', 'api_secret'],
					'reason' => 'API connection credentials',
				],
			],
		),
	]);

	$scanner = new SecretScanner();

	// Module data scrubbing
	$rawModuleJson = json_encode([
		'Host' => 'smtp.example.com',
		'Password' => 'super-secret-smtp-pass',
		'OAuthClientSecret' => 'oauth-secret-xyz',
		'nested' => ['webhookToken' => 'tok_123456789'],
	], JSON_THROW_ON_ERROR);

	$scrubbed = $scanner->scrubModuleDataJson('SampleMailer', $rawModuleJson, $rules, true, []);
	$decoded = json_decode($scrubbed, true);
	expect($decoded['Host'])->toBe('smtp.example.com')
		->and($decoded['Password'])->toBe('')
		->and($decoded['OAuthClientSecret'])->toBe('')
		->and($decoded['nested']['webhookToken'])->toBe('');

	// Allowlist keep (superuser override)
	$kept = $scanner->scrubModuleDataJson('SampleMailer', $rawModuleJson, $rules, true, ['module:SampleMailer:Password']);
	$decodedKept = json_decode($kept, true);
	expect($decodedKept['Password'])->toBe('super-secret-smtp-pass')
		->and($decodedKept['OAuthClientSecret'])->toBe('');

	// Contributor table JSON row scrubbing preserves JSON array wrapper on keys_json
	$row = [
		'id' => 'uuid-1',
		'type' => 'sample-connections',
		'data' => json_encode([
			'title' => 'Primary OpenAI',
			'keys_json' => '[{"label":"Key 1","key":"sk-secret-999"}]',
			'api_secret' => 'sec_12345',
		], JSON_THROW_ON_ERROR),
	];
	$scrubbedRow = $scanner->scrubContributorTableRow('custom_items', $row, $rules, true, []);
	$decodedRow = json_decode((string) $scrubbedRow['data'], true);
	expect($decodedRow['title'])->toBe('Primary OpenAI')
		->and($decodedRow['keys_json'])->toBe('[]')
		->and($decodedRow['api_secret'])->toBe('');

	// Dot-prefixed ProcessWire internal cache rows in `modules` must never be scrubbed or flagged
	$internalCacheJson = json_encode([
		'ProcessForgotPassword' => [
			'title' => 'Forgot Password',
			'permission' => 'page-view',
		],
	], JSON_THROW_ON_ERROR);
	expect($scanner->scrubModuleDataJson('.ModulesUninstalled.info', $internalCacheJson, $rules, true, []))->toBe($internalCacheJson)
		->and($scanner->scrubModuleDataJson('.moduleFileSnapshot', $internalCacheJson, $rules, true, []))->toBe($internalCacheJson);

	$pw = \ProcessWire\ProcessWire::getCurrentInstance();
	if ($pw !== null) {
		$pw->wire($scanner);
		$liveFindings = $scanner->scan($rules);
		$dotFindings = array_values(array_filter(
			$liveFindings,
			static fn(array $finding): bool => str_starts_with($finding['id'], 'module:.'),
		));
		expect($dotFindings)->toBe([]);
	}
});

test('ExclusionMatcher evaluates pathological globs without PCRE backtracking and ExportPlan bounds customExclusions', function (): void {
	$start = microtime(true);
	$matcher = new ExclusionMatcher([
		'**/**/**/**/**/**/**/x',
		'**/a/**/b/**/c/**/x',
		'templates/sub/**/**/**/**/**/**/**/*.map',
	]);
	$deepMiss = 'a/b/c/d/e/f/g/h/i/j/k/l/m/n/o/p/q/y';
	$deepHit = 'a/b/c/d/e/x';

	expect($matcher->isExcluded($deepMiss))->toBeFalse()
		->and($matcher->isExcluded($deepHit))->toBeTrue()
		->and($matcher->isExcluded('templates/sub/deep/folder/app.js.map'))->toBeTrue()
		->and(preg_last_error())->toBe(PREG_NO_ERROR);
	expect(microtime(true) - $start)->toBeLessThan(0.25);

	// Oversized customExclusions array and pattern lengths are bounded by ExportPlan::validate() and fromArray()
	$tooMany = [];
	for ($i = 0; $i < ExportPlan::MAX_CUSTOM_EXCLUSIONS + 5; $i++) {
		$tooMany[] = "dir/pattern_{$i}.log";
	}
	$directOverCount = new ExportPlan(name: 'bounds-check', customExclusions: $tooMany);
	expect(implode(' ', $directOverCount->validate()))->toContain((string) ExportPlan::MAX_CUSTOM_EXCLUSIONS);

	$directOverLen = new ExportPlan(name: 'len-check', customExclusions: [str_repeat('a', ExportPlan::MAX_EXCLUSION_PATTERN_LENGTH + 10)]);
	expect(implode(' ', $directOverLen->validate()))->toContain((string) ExportPlan::MAX_EXCLUSION_PATTERN_LENGTH);

	$hydrated = ExportPlan::fromArray([
		'name' => 'hydrated-bounds',
		'customExclusions' => array_merge($tooMany, [str_repeat('b', ExportPlan::MAX_EXCLUSION_PATTERN_LENGTH + 20)]),
	]);
	expect(count($hydrated->customExclusions))->toBe(ExportPlan::MAX_CUSTOM_EXCLUSIONS);
	foreach ($hydrated->customExclusions as $pat) {
		expect(strlen($pat))->toBeLessThanOrEqual(ExportPlan::MAX_EXCLUSION_PATTERN_LENGTH);
	}
});
