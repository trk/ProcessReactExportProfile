<?php

declare(strict_types=1);

namespace Totoglu\ProcessReactExportProfile\Contributor;

use ProcessWire\ProcessWire;

/**
 * Programmatic extension point allowing external modules or site hooks
 * to contribute profile export rules without reverse dependencies.
 */
interface ProfileContributorInterface
{
	public function contribute(ProcessWire $wire): ContributorRuleSet;
}
