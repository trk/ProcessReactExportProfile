<?php

declare(strict_types=1);

namespace Totoglu\ProcessReactExportProfile\Commands;

use Laravel\Prompts\Prompt;
use ProcessWire\ProcessWire;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Totoglu\Console\Traits\InteractWithProcessWire;
use Totoglu\ProcessReactExportProfile\ExportProfileRuntime;
use Totoglu\ProcessReactExportProfile\Plan\ExportPlan;
use function Laravel\Prompts\info;

/**
 * Verify an exported site profile for installer layout, SQL validity, secret hygiene, and SHA-256 checksums.
 */
final class ProfileVerifyCommand extends Command
{
	use InteractWithProcessWire;

	protected function configure(): void
	{
		$this
			->setName('profile:verify')
			->setDescription('Verify an exported site profile directory or ZIP archive (CI-ready exit status).')
			->addArgument('name', InputArgument::REQUIRED, 'Profile slug name (with or without site- prefix)')
			->addOption('json', null, InputOption::VALUE_NONE, 'Output result as JSON');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		Prompt::setOutput($output);
		$asJson = (bool) $input->getOption('json');

		$pw = ProcessWire::getCurrentInstance();
		if (!$pw instanceof ProcessWire) {
			return $this->failCommand($output, $asJson, 'PW_NOT_BOOTED', 'ProcessWire runtime is not booted.');
		}
		if ($pw->modules->isInstalled('ProcessReactExportProfile')) {
			$pw->modules->getModule('ProcessReactExportProfile', ['noPermissionCheck' => true]);
		}

		$rawName = (string) $input->getArgument('name');
		$slug = ExportPlan::normalizeProfileSlug($rawName);
		if ($slug === '') {
			return $this->failCommand($output, $asJson, 'INVALID_PROFILE_NAME', 'Invalid profile name.');
		}

		$runtime = ExportProfileRuntime::make($pw);
		$result = $runtime->verifyProfile($slug, false);
		if ($result === null) {
			return $this->failCommand($output, $asJson, 'PROFILE_NOT_FOUND', "Exported profile '{$slug}' was not found.");
		}

		$dirName = $result['dirName'];
		$verification = $result['verification'];

		if ($asJson) {
			if ($verification['ok']) {
				return $this->outputJsonSuccess($output, ['slug' => $slug, 'verification' => $verification]);
			}

			$output->writeln((string) json_encode([
				'ok' => false,
				'error' => [
					'code' => 'VERIFICATION_FAILED',
					'message' => 'Profile verification failed.',
				],
				'data' => [
					'slug' => $slug,
					'verification' => $verification,
				],
				'details' => $verification,
			], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

			return Command::FAILURE;
		}

		foreach ($verification['checks'] as $check) {
			$prefix = $check['passed'] ? '[PASS]' : '[FAIL]';
			$output->writeln("{$prefix} {$check['label']}: {$check['detail']}");
		}

		if (!$verification['ok']) {
			return Command::FAILURE;
		}

		info("Profile '{$dirName}' passed all verification checks.");

		return Command::SUCCESS;
	}
}
