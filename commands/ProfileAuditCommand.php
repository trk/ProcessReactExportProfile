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
use function Laravel\Prompts\warning;

/**
 * Run pre-export audit ("Export Doctor") reporting site directories, dev-junk savings,
 * orphan asset directories, database tables, and detected secrets.
 */
final class ProfileAuditCommand extends Command
{
	use InteractWithProcessWire;

	protected function configure(): void
	{
		$this
			->setName('profile:audit')
			->setDescription('Audit site directories, database tables, orphan assets, and secret findings before profile export.')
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
		$report = $runtime->getCachedAudit(true);

		if ($asJson) {
			return $this->outputJsonSuccess($output, $report);
		}

		$metrics = is_array($report['metrics'] ?? null) ? $report['metrics'] : [];
		info(sprintf(
			'Pre-flight Audit: payload ~%s | dev junk saved %s (%d files) | %d tables | %d secrets | %d warnings',
			(string) ($metrics['estimatedPayloadFormatted'] ?? '0 B'),
			(string) ($metrics['junkSavedFormatted'] ?? '0 B'),
			(int) ($metrics['junkSavedFiles'] ?? 0),
			(int) ($metrics['tableCount'] ?? 0),
			(int) ($metrics['secretCount'] ?? 0),
			(int) ($metrics['warningCount'] ?? 0),
		));

		$printedMessages = [];
		foreach ((array) ($report['warnings'] ?? []) as $warn) {
			if (is_array($warn) && is_string($warn['message'] ?? null)) {
				$printedMessages[$warn['message']] = true;
				warning('[' . (string) ($warn['code'] ?? 'WARN') . '] ' . $warn['message']);
			}
		}

		foreach ((array) ($report['contributorDiscoveryWarnings'] ?? []) as $discoveryWarn) {
			if (is_string($discoveryWarn) && $discoveryWarn !== '' && !isset($printedMessages[$discoveryWarn])) {
				warning('[CONTRIBUTOR_DISCOVERY_WARNING] ' . $discoveryWarn);
			}
		}

		return Command::SUCCESS;
	}
}
