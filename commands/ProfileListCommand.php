<?php

declare(strict_types=1);

namespace Totoglu\ProcessReactExportProfile\Commands;

use Laravel\Prompts\Prompt;
use ProcessWire\ProcessWire;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Totoglu\Console\Traits\InteractWithProcessWire;
use Totoglu\ProcessReactExportProfile\ExportProfileRuntime;
use function Laravel\Prompts\info;

/**
 * List exported site profiles and available export presets.
 */
final class ProfileListCommand extends Command
{
	use InteractWithProcessWire;

	protected function configure(): void
	{
		$this
			->setName('profile:list')
			->setDescription('List all exported site profiles and available export presets.')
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

		$runtime = ExportProfileRuntime::make($pw);
		$profiles = $runtime->repository()->listProfiles();
		$presets = $runtime->presetStore()->listPresets();

		if ($asJson) {
			return $this->outputJsonSuccess($output, [
				'profiles' => $profiles,
				'presets' => $presets,
			]);
		}

		info(sprintf('Profiles (%d) | Presets (%d)', count($profiles), count($presets)));
		foreach ($profiles as $p) {
			$output->writeln(sprintf(
				' - %s (%s) [%s] %s',
				(string) $p['dirName'],
				(string) $p['totalFormatted'],
				strtoupper((string) $p['verificationStatus']),
				(string) $p['updatedAt'],
			));
		}

		return Command::SUCCESS;
	}
}
