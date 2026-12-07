<?php // __(file-not-translatable)

declare(strict_types=1);

use ProcessWire\ProcessWire;
use Totoglu\ProcessReactExportProfile\Engine\FileArchiver;
use Totoglu\ProcessReactExportProfile\Engine\ProfileVerifier;
use Totoglu\ProcessReactExportProfile\Storage\ProfileRepository;

require_once __DIR__ . '/../bootstrap.php';

test('P1-4 & P1-5: ProfileVerifier rejects Zip-Slip entries, FileArchiver rejects traversal dir names, and resolveUploadedScreenshot rejects dotfiles/html', function (): void {
	$pw = ProcessWire::getCurrentInstance();
	expect($pw)->not->toBeNull();

	$tmpDir = sys_get_temp_dir() . '/rpe_aw1_' . bin2hex(random_bytes(4));
	mkdir($tmpDir, 0755, true);
	$zipPath = $tmpDir . '/evil.zip';

	try {
		if (extension_loaded('zip')) {
			$zip = new \ZipArchive();
			expect($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE))->toBeTrue();
			$zip->addFromString('site-bad/config.php', '<?php');
			$zip->addFromString('site-bad/../../zipslip.php', '<?php echo 1;');
			$zip->close();

			$verifier = new ProfileVerifier();
			$pw->wire($verifier);
			$res = $verifier->verify('', $zipPath, []);
			expect($res['ok'])->toBeFalse();
		}

		$archiver = new FileArchiver();
		$pw->wire($archiver);
		$badArchive = $archiver->archiveDirectoryToZip($tmpDir, '../escape', $tmpDir . '/out.zip');
		expect($badArchive['ok'])->toBeFalse();

		$repo = new ProfileRepository();
		$pw->wire($repo);
		expect($repo->resolveUploadedScreenshot('.htaccess'))->toBeNull()
			->and($repo->resolveUploadedScreenshot('evil.html'))->toBeNull();
	} finally {
		@unlink($zipPath);
		@rmdir($tmpDir);
	}
});
