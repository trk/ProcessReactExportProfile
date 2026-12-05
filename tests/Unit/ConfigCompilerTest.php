<?php // __(file-not-translatable)

declare(strict_types=1);

use Totoglu\ProcessReactExportProfile\Contributor\ContributorRuleSet;
use Totoglu\ProcessReactExportProfile\Contributor\MergedContributorRules;
use Totoglu\ProcessReactExportProfile\Engine\ConfigCompiler;
use Totoglu\ProcessReactExportProfile\Engine\FinishScriptGenerator;
use Totoglu\ProcessReactExportProfile\Plan\ExportPlan;

require_once __DIR__ . '/../bootstrap.php';

test('ConfigCompiler parses multi-line PHP config assignments accurately via token_get_all()', function (): void {
	$tmpDir = sys_get_temp_dir() . '/rpe-cfg-' . bin2hex(random_bytes(4));
	mkdir($tmpDir, 0755, true);

	try {
		$wireCfg = $tmpDir . '/wire-config.php';
		$siteCfg = $tmpDir . '/site-config.php';

		file_put_contents($wireCfg, <<<'PHP'
<?php namespace ProcessWire;
$config->useFunctionsAPI = false;
$config->timezone = 'America/New_York';
$config->AdminThemeUikit = [
	'themeName' => 'default',
];
PHP);

		file_put_contents($siteCfg, <<<'PHP'
<?php
declare(strict_types=1);
namespace ProcessWire;
if (!defined('PROCESSWIRE')) { die(); }
$config->dbName = 'secret_db';
$config->dbPass = 'super_secret_pw';
$config->useFunctionsAPI = true;
$config->timezone = 'Europe/Istanbul';
$config->AdminThemeUikit = array_merge(
	is_array($config->AdminThemeUikit) ? $config->AdminThemeUikit : [],
	['themeName' => 'custom-dark']
);
$config->customApiSecret = 'sk-live-secret-123';
$config->userAuthSalt = 'auth-salt-xyz';
PHP);

		$compiler = new ConfigCompiler();
		$diffsNoUsers = $compiler->findConfigDifferences([], $siteCfg, $wireCfg);

		// dbName, dbPass, timezone (environment) and userAuthSalt (when users excluded) must be omitted
		expect($diffsNoUsers)->not->toHaveKey('dbName')
			->not->toHaveKey('dbPass')
			->not->toHaveKey('timezone')
			->not->toHaveKey('userAuthSalt')
			->toHaveKey('useFunctionsAPI')
			->toHaveKey('AdminThemeUikit')
			->toHaveKey('customApiSecret');

		expect($diffsNoUsers['AdminThemeUikit']['statement'])->toContain('array_merge(')
			->toContain('custom-dark');

		// When users ARE included, userAuthSalt appears
		$diffsWithUsers = $compiler->findConfigDifferences(['users'], $siteCfg, $wireCfg);
		expect($diffsWithUsers)->toHaveKey('userAuthSalt');

		// Compiled output includes selected properties and skips credentials
		$compiled = $compiler->compileSiteConfig(['useFunctionsAPI', 'AdminThemeUikit'], [], $siteCfg, $wireCfg);
		expect($compiled)->toContain('$config->useFunctionsAPI = true;')
			->toContain('custom-dark')
			->not->toContain('secret_db')
			->not->toContain('sk-live-secret-123');
	} finally {
		@unlink($tmpDir . '/wire-config.php');
		@unlink($tmpDir . '/site-config.php');
		@rmdir($tmpDir);
	}
});

test('ConfigCompiler prevents PHP variable injection in compiled install/info.php via var_export()', function (): void {
	$compiler = new ConfigCompiler();
	$evilTitle = 'My "Profile" {$GLOBALS["hack"]} \\ test';
	$evilSummary = "Line 1'; unlink('/etc/passwd'); //";
	$phpCode = $compiler->compileInfoPhp($evilTitle, $evilSummary, '../evil/shot.png');

	expect($phpCode)->toContain("if (!defined('PROCESSWIRE_INSTALL'))")
		->toContain("'screenshot' => 'shot.png'");

	// Execute safely in isolated closure after defining PROCESSWIRE_INSTALL
	$tokens = token_get_all($phpCode, TOKEN_PARSE);
	expect($tokens)->not->toBeEmpty();

	$tmp = sys_get_temp_dir() . '/rpe-info-' . bin2hex(random_bytes(4)) . '.php';
	file_put_contents($tmp, $phpCode);
	try {
		if (!defined('PROCESSWIRE_INSTALL')) {
			define('PROCESSWIRE_INSTALL', 1);
		}
		$info = [];
		include $tmp;
		expect($info['title'])->toBe($evilTitle)
			->and($info['summary'])->toBe($evilSummary)
			->and($info['screenshot'])->toBe('shot.png');
	} finally {
		@unlink($tmp);
	}
});

test('ConfigCompiler scrubs sensitive config properties unless explicitly allowlisted or users enabled for userAuthSalt', function (): void {
	$tmpDir = sys_get_temp_dir() . '/rpe-cfg-scrub-' . bin2hex(random_bytes(4));
	mkdir($tmpDir, 0755, true);

	try {
		$wireCfg = $tmpDir . '/wire-config.php';
		$siteCfg = $tmpDir . '/site-config.php';

		file_put_contents($wireCfg, "<?php namespace ProcessWire;\n\$config->useFunctionsAPI = false;\n");
		file_put_contents($siteCfg, <<<'PHP'
<?php
namespace ProcessWire;
$config->useFunctionsAPI = true;
$config->customApiSecret = 'sk_live_super_secret_12345';
$config->oauthTokenMap = ['google' => 'tok_live_987654321'];
$config->userAuthSalt = 'salt_live_abcdef_999';
PHP);

		$compiler = new ConfigCompiler();
		$selected = ['useFunctionsAPI', 'customApiSecret', 'oauthTokenMap', 'userAuthSalt'];

		// Default scrub enabled, empty allowlist: string secrets become '', array secrets become []
		$scrubbed = $compiler->compileSiteConfig($selected, [], $siteCfg, $wireCfg, true, []);
		expect($scrubbed)->toContain('$config->useFunctionsAPI = true;')
			->toContain("\$config->customApiSecret = ''; // scrubbed by ProcessReactExportProfile")
			->toContain('$config->oauthTokenMap = []; // scrubbed by ProcessReactExportProfile')
			->not->toContain('sk_live_super_secret_12345')
			->not->toContain('tok_live_987654321');

		// Allowlist preserves specifically approved secret and users extra preserves userAuthSalt
		$kept = $compiler->compileSiteConfig($selected, ['users'], $siteCfg, $wireCfg, true, ['config:customApiSecret']);
		expect($kept)->toContain('sk_live_super_secret_12345')
			->toContain('salt_live_abcdef_999')
			->not->toContain('tok_live_987654321');

		// Disabling scrub preserves everything verbatim
		$raw = $compiler->compileSiteConfig($selected, [], $siteCfg, $wireCfg, false, []);
		expect($raw)->toContain('sk_live_super_secret_12345')
			->toContain('tok_live_987654321');
	} finally {
		@unlink($tmpDir . '/wire-config.php');
		@unlink($tmpDir . '/site-config.php');
		@rmdir($tmpDir);
	}
});

test('FinishScriptGenerator checks both direct method and ProcessWire ___hookable method fallback', function (): void {
	$generator = new FinishScriptGenerator();
	$rules = new MergedContributorRules([
		new ContributorRuleSet(
			id: 'mod-a',
			moduleName: 'ModA',
			label: 'ModA',
			finishSteps: [
				[
					'id' => 'mod-a-reindex',
					'label' => 'Rebuild ModA Index',
					'module' => 'ModA',
					'method' => 'reindex',
					'defaultEnabled' => true,
				],
				[
					'id' => 'mod-b-explicit-hook',
					'label' => 'Run Explicit Hook Method',
					'module' => 'ModB',
					'method' => '___syncAll',
					'defaultEnabled' => true,
				],
			],
		),
	]);

	$plan = new ExportPlan(
		name: 'finish-hook-check',
		finishTasks: ['mod-a-reindex', 'mod-b-explicit-hook'],
	);

	$php = $generator->generate($plan, $rules, false);
	expect($php)->toContain("method_exists(\$modInstance, 'reindex') || method_exists(\$modInstance, '___reindex')")
		->toContain('$modInstance->reindex();')
		->toContain("method_exists(\$modInstance, '___syncAll')")
		->toContain('$modInstance->___syncAll();');
});

test('ConfigCompiler tracks top-level brace depth, detects nested array secret keys, and FinishScriptGenerator validates PHP syntax', function (): void {
	$tmpDir = sys_get_temp_dir() . '/rpe-cfg-depth-' . bin2hex(random_bytes(4));
	mkdir($tmpDir, 0755, true);

	try {
		$wireCfg = $tmpDir . '/wire-config.php';
		$siteCfg = $tmpDir . '/site-config.php';

		file_put_contents($wireCfg, "<?php namespace ProcessWire;\n\$config->debug = false;\n");
		file_put_contents($siteCfg, <<<'PHP'
<?php
namespace ProcessWire;
if (!defined('PROCESSWIRE')) { die(); }
if (getenv('APP_ENV') === 'local') {
	$config->localOnlySecret = 'should-be-ignored-inside-block';
	$config->debug = true;
}
$config->webhooks = [
	'provider' => 'stripe',
	'signingSecret' => 'whsec_nested_secret_987654',
];
$config->publicBrand = 'Acme Studio';
PHP);

		$compiler = new ConfigCompiler();
		$diffs = $compiler->findConfigDifferences([], $siteCfg, $wireCfg);

		expect($diffs)->not->toHaveKey('localOnlySecret')
			->not->toHaveKey('debug')
			->toHaveKey('webhooks')
			->toHaveKey('publicBrand');

		expect(ConfigCompiler::containsSensitiveKey('webhooks', $diffs['webhooks']['valueSource']))->toBeTrue()
			->and(ConfigCompiler::containsSensitiveKey('publicBrand', $diffs['publicBrand']['valueSource']))->toBeFalse();

		$compiled = $compiler->compileSiteConfig(['webhooks', 'publicBrand'], [], $siteCfg, $wireCfg, true, []);
		expect($compiled)->toContain('$config->webhooks = []; // scrubbed by ProcessReactExportProfile')
			->toContain("\$config->publicBrand = 'Acme Studio';")
			->not->toContain('whsec_nested_secret_987654');
	} finally {
		@unlink($tmpDir . '/wire-config.php');
		@unlink($tmpDir . '/site-config.php');
		@rmdir($tmpDir);
	}

	$generator = new FinishScriptGenerator();
	$badPlan = new ExportPlan(name: 'bad-php', customFinishPhp: 'if (unclosed { $x = ;');
	expect(static fn(): string => $generator->generate($badPlan, new MergedContributorRules(), true))
		->toThrow(\InvalidArgumentException::class, 'syntax');
	expect(FinishScriptGenerator::validatePhpSyntax("<?php\n\$x = 1;"))->toBeNull()
		->and(FinishScriptGenerator::validatePhpSyntax("<?php\nif ("))->not->toBeNull();
});
