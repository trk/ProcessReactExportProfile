<?php

declare(strict_types=1);

namespace ProcessWire;

use Totoglu\ProcessReactExportProfile\Contributor\ContributorCollector;
use Totoglu\ProcessReactExportProfile\Contributor\ContributorRuleSet;
use Totoglu\ProcessReactExportProfile\Contributor\ProfileContributorInterface;

/**
 * Aegean Voyages (aegeanvoyages.example)
 * Register custom export rules in site/ready.php so booking secrets are always scrubbed.
 */
final class AegeanProfileContributor implements ProfileContributorInterface
{
	public function contribute(ProcessWire $wire): ContributorRuleSet
	{
		return ContributorRuleSet::fromArray([
			'tables' => [
				'aegean_webhook_logs' => 'schema-only',
			],
			'secretKeys' => [
				'marina_api_token',
				'ais_vessel_secret',
			],
			'excludePaths' => [
				'site/assets/cache/ais-feed/',
			],
		], 'aegean-voyages', 'AegeanCharter');
	}
}

$wire->addHookAfter('ProcessReactExportProfile::collectContributors', static function (HookEvent $event): void {
	/** @var ContributorCollector $collector */
	$collector = $event->arguments(0);
	$collector->add(new AegeanProfileContributor());
});
