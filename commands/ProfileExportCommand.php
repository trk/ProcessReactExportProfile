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
 * Export an installable ProcessWire site profile via CLI or CI/CD pipelines.
 */
final class ProfileExportCommand extends Command
{
	use InteractWithProcessWire;

	protected function configure(): void
	{
		$this
			->setName('profile:export')
			->setDescription('Export a verified ProcessWire site profile (directory, ZIP, or both).')
			->addArgument('name', InputArgument::OPTIONAL, 'Profile slug name (without site- prefix)', 'starter-profile')
			->addOption('preset', null, InputOption::VALUE_REQUIRED, 'Load configuration from a saved or built-in preset slug')
			->addOption('target', null, InputOption::VALUE_REQUIRED, 'Output target: directory, zip, or both')
			->addOption('mode', null, InputOption::VALUE_REQUIRED, 'Module packaging mode: slim or full')
			->addOption('title', null, InputOption::VALUE_REQUIRED, 'Human-readable profile title')
			->addOption('summary', null, InputOption::VALUE_REQUIRED, 'Short profile summary')
			->addOption('queue', null, InputOption::VALUE_NONE, 'Dispatch export onto the background processwire-console queue')
			->addOption('include-users', null, InputOption::VALUE_NONE, 'Include non-system user accounts and passwords (sensitive)')
			->addOption('no-scrub-secrets', null, InputOption::VALUE_NONE, 'Disable automatic secret scrubbing (sensitive)')
			->addOption('dry-run', null, InputOption::VALUE_NONE, 'Preview resolved plan, target, estimated size, and secret summary without writing files')
			->addOption('force', null, InputOption::VALUE_NONE, 'Allow overwriting an existing profile in non-interactive or JSON mode')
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
		if ((bool) $pw->config->demo && !(bool) $input->getOption('dry-run')) {
			return $this->failCommand($output, $asJson, 'DEMO_MODE', 'Profile export is disabled in demo mode.');
		}
		if ($pw->modules->isInstalled('ProcessReactExportProfile')) {
			$pw->modules->getModule('ProcessReactExportProfile', ['noPermissionCheck' => true]);
		}

		$runtime = ExportProfileRuntime::make($pw);
		$rules = $runtime->collectRulesWithModuleHook();
		$audit = $runtime->auditor()->audit($rules, null, $runtime->collector()->getDiscoveryWarnings());
		$plan = $runtime->buildDefaultPlan($audit, $rules);

		$presetOpt = $input->getOption('preset');
		if (is_string($presetOpt) && trim($presetOpt) !== '') {
			$preset = $runtime->presetStore()->getPreset(trim($presetOpt));
			if ($preset === null) {
				return $this->failCommand($output, $asJson, 'PRESET_NOT_FOUND', "Preset '{$presetOpt}' was not found.");
			}
			$plan = ExportPlan::fromArray($preset['plan'])->mergeWithDefaults($plan);
		}

		$nameArg = $input->getArgument('name');
		if (is_string($nameArg) && trim($nameArg) !== '') {
			$slug = ExportPlan::normalizeProfileSlug($nameArg);
			if ($slug === '') {
				return $this->failCommand($output, $asJson, 'INVALID_PROFILE_NAME', 'Invalid profile name slug.');
			}
			$plan->name = $slug;
		}

		$targetOpt = $input->getOption('target');
		if (is_string($targetOpt) && trim($targetOpt) !== '') {
			if (!in_array($targetOpt, [ExportPlan::TARGET_DIRECTORY, ExportPlan::TARGET_ZIP, ExportPlan::TARGET_BOTH], true)) {
				return $this->failCommand($output, $asJson, 'INVALID_TARGET', 'Target must be directory, zip, or both.');
			}
			$plan->target = $targetOpt;
		}

		$modeOpt = $input->getOption('mode');
		if (is_string($modeOpt) && trim($modeOpt) !== '') {
			if (!in_array($modeOpt, [ExportPlan::MODE_SLIM, ExportPlan::MODE_FULL], true)) {
				return $this->failCommand($output, $asJson, 'INVALID_MODE', 'Mode must be slim or full.');
			}
			$plan->packagingMode = $modeOpt;
		}

		$titleOpt = $input->getOption('title');
		if (is_string($titleOpt) && trim($titleOpt) !== '') {
			$plan->title = trim($titleOpt);
		}
		$summaryOpt = $input->getOption('summary');
		if (is_string($summaryOpt) && trim($summaryOpt) !== '') {
			$plan->summary = trim($summaryOpt);
		}

		if ((bool) $input->getOption('include-users')) {
			$plan->extras = array_values(array_unique(array_merge($plan->extras, ['permissions', 'roles', 'users'])));
		}
		if ((bool) $input->getOption('no-scrub-secrets')) {
			$plan->scrubSecrets = false;
		}

		$errors = $plan->validate();
		if ($errors !== []) {
			return $this->failCommand($output, $asJson, 'INVALID_PLAN', implode(' ', $errors));
		}

		if ((bool) $input->getOption('dry-run')) {
			$metrics = is_array($audit['metrics'] ?? null) ? $audit['metrics'] : [];
			$secrets = is_array($audit['secrets'] ?? null) ? $audit['secrets'] : [];
			$dryRunPayload = [
				'dryRun' => true,
				'slug' => $plan->name,
				'dirName' => $plan->profileDirectoryName(),
				'target' => $plan->target,
				'packagingMode' => $plan->packagingMode,
				'estimatedPayloadBytes' => (int) ($metrics['estimatedPayloadBytes'] ?? 0),
				'estimatedPayloadFormatted' => (string) ($metrics['estimatedPayloadFormatted'] ?? '0 B'),
				'secretsSummary' => [
					'totalDetected' => count($secrets),
					'scrubSecrets' => $plan->scrubSecrets,
					'allowlistedCount' => count($plan->secretKeepAllowlist),
				],
				'plan' => $plan->toArray(),
			];

			if ($asJson) {
				return $this->outputJsonSuccess($output, $dryRunPayload);
			}

			info(sprintf(
				'Dry-run for %s (target: %s, mode: %s, est. payload: %s, secrets detected: %d, scrub: %s)',
				$plan->profileDirectoryName(),
				$plan->target,
				$plan->packagingMode,
				$dryRunPayload['estimatedPayloadFormatted'],
				count($secrets),
				$plan->scrubSecrets ? 'on' : 'off',
			));

			return Command::SUCCESS;
		}

		$isNonInteractive = $asJson || !$input->isInteractive();
		$existingProfile = $runtime->repository()->getProfileSummary($plan->name);
		if ($existingProfile !== null && $isNonInteractive && !(bool) $input->getOption('force')) {
			return $this->failCommand(
				$output,
				$asJson,
				'PROFILE_EXISTS',
				sprintf("Profile '%s' already exists. Pass --force to overwrite.", (string) ($existingProfile['dirName'] ?? $plan->profileDirectoryName())),
			);
		}

		if ((bool) $input->getOption('queue')) {
			$queued = $runtime->dispatchQueueExport($plan, false);
			if (!$queued['ok']) {
				return $this->failCommand($output, $asJson, 'QUEUE_UNAVAILABLE', $queued['message']);
			}
			if ($asJson) {
				return $this->outputJsonSuccess($output, $queued);
			}
			info($queued['message']);

			return Command::SUCCESS;
		}

		$result = $runtime->runner()->runAll($plan, $rules, false);
		if (($result['status'] ?? '') !== 'completed') {
			return $this->failCommand($output, $asJson, 'EXPORT_FAILED', (string) ($result['error'] ?? 'Export failed.'));
		}

		$runtime->invalidateAuditCache();
		$runtime->audit('profile.export.cli', 'completed', ['slug' => $plan->name, 'target' => $plan->target]);

		if ($asJson) {
			return $this->outputJsonSuccess($output, $result);
		}

		$verification = is_array($result['verification'] ?? null) ? $result['verification'] : [];
		info(sprintf(
			'Exported %s (%s) — verification: %s',
			$plan->profileDirectoryName(),
			$plan->target,
			strtoupper((string) ($verification['status'] ?? 'unknown')),
		));

		return Command::SUCCESS;
	}
}
