<?php

declare(strict_types=1);

namespace Totoglu\ProcessReactExportProfile\Queue;

use ProcessWire\ProcessWire;
use Totoglu\Console\Queue\Queue;
use Totoglu\ProcessReactExportProfile\ExportProfileRuntime;
use Totoglu\ProcessReactExportProfile\Plan\ExportPlan;

/**
 * Optional background queue handler (`trk/processwire-console`) for exporting large sites asynchronously.
 */
class ExportProfileQueue extends Queue
{
	/**
	 * Execute a queued site profile export job.
	 *
	 * @param array<string, mixed> $payload
	 */
	public function handle(array $payload): void
	{
		$pw = ProcessWire::getCurrentInstance();
		if (!$pw instanceof ProcessWire) {
			throw new \RuntimeException('ProcessWire runtime is not booted for ExportProfileQueue.');
		}
		if ((bool) $pw->config->demo) {
			return;
		}
		if ($pw->modules->isInstalled('ProcessReactExportProfile')) {
			$pw->modules->getModule('ProcessReactExportProfile', ['noPermissionCheck' => true]);
		}

		$planData = is_array($payload['plan'] ?? null) ? $payload['plan'] : [];
		$plan = ExportPlan::fromArray($planData);
		$allowCustomFinishPhp = (bool) ($payload['allowCustomFinishPhp'] ?? false);

		$runtime = ExportProfileRuntime::make($pw);
		$rules = $runtime->collectRulesWithModuleHook();
		$result = $runtime->runner()->runAll($plan, $rules, $allowCustomFinishPhp);

		if (($result['status'] ?? '') !== 'completed') {
			throw new \RuntimeException((string) ($result['error'] ?? 'Queued site profile export failed.'));
		}

		$runtime->invalidateAuditCache();
		$runtime->audit('profile.queue.completed', 'ok', [
			'slug' => $plan->name,
			'requestedBy' => (string) ($payload['requestedBy'] ?? 'queue'),
		]);
	}
}
