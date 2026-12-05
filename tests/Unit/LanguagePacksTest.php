<?php // __(file-not-translatable)

declare(strict_types=1);

use function ProcessWire\wire;

require_once __DIR__ . '/../bootstrap.php';

test('ProcessReactExportProfile 6-locale CSV packs match LanguagePorter exportCsv row-for-row with intact placeholders', function (): void {
	$moduleRoot = dirname(__DIR__, 2);
	$languagesDir = $moduleRoot . '/languages';

	$module = rpeTestModule();
	$enTranslations = $module->translations();

	expect($enTranslations)->toBeArray()
		->toHaveKeys(['workspace', 'profiles', 'builder', 'presets', 'feedback']);

	$react = \ProcessWire\React::instance($module);
	$resolved = $react->resolveModuleTranslations($module);
	expect($resolved)->toBeArray()
		->and($resolved['workspace.title'] ?? null)->toBe('Export Site Profile')
		->and($resolved['builder.fieldNameHint'] ?? null)->toContain('{dir}')
		->and($resolved['builder.runningExportBtn'] ?? null)->toContain('{percent}');

	$defaultLang = wire('languages')->getDefault();
	$exportedCsv = (string) $defaultLang->porter->exportCsv([
		'source' => 'site/modules/ProcessReactExportProfile/',
		'scope' => 'all',
		'exportTo' => 'string',
	]);

	$fp = fopen('php://temp', 'r+');
	fwrite($fp, $exportedCsv);
	rewind($fp);
	$exportHeader = fgetcsv($fp, 0, ',', '"', '\\');
	$expectedRows = [];
	while (($row = fgetcsv($fp, 0, ',', '"', '\\')) !== false) {
		$expectedRows[] = [
			'original' => $row[0],
			'file' => $row[3],
			'hash' => $row[4],
		];
	}
	fclose($fp);

	expect($exportHeader)->toBeArray()->and($expectedRows)->not->toBeEmpty();

	foreach (['en', 'tr', 'de', 'fr', 'es', 'ru'] as $locale) {
		$csvPath = $languagesDir . '/' . $locale . '.csv';
		expect(is_file($csvPath))->toBeTrue();

		$handle = fopen($csvPath, 'r');
		$header = fgetcsv($handle, 0, ',', '"', '\\');
		$expectedFirstCol = $locale === 'en' ? 'default' : 'en';
		expect($header)->toBe([$expectedFirstCol, $locale, 'description', 'file', 'hash']);

		$rows = [];
		while (($row = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
			$source = (string) $row[0];
			$translated = trim((string) $row[1]);
			expect($translated)->not->toBe('');

			// Verify placeholders match source 1:1
			preg_match_all('/\{[a-zA-Z0-9_]+\}|%[sd]/', $source, $srcPh);
			preg_match_all('/\{[a-zA-Z0-9_]+\}|%[sd]/', $translated, $dstPh);
			$sList = $srcPh[0];
			$dList = $dstPh[0];
			sort($sList);
			sort($dList);
			expect($dList)->toBe($sList, "Placeholder mismatch in {$locale}.csv for '{$source}'");

			$rows[] = [
				'original' => $row[0],
				'file' => $row[3],
				'hash' => $row[4],
			];
		}
		fclose($handle);

		expect($rows)->toBe($expectedRows);
	}
});
