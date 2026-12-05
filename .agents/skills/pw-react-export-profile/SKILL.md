---
name: pw-react-export-profile
description: "Use when auditing, packaging, verifying, or extending ProcessWire site profiles with ProcessReactExportProfile (Totoglu\\ProcessReactExportProfile), authoring module profile-export.json manifests, implementing ProfileContributorInterface hooks, managing site/profiles/*.json presets, or running profile:audit, profile:export, profile:verify, and profile:list CLI commands."
risk: safe
source: processwire-boost
date_added: "2026-11-19"
---

# ProcessReactExportProfile (`ProcessWire\ProcessReactExportProfile`)

Modern site profile exporter (`Setup > Export Site Profile`) with pre-flight auditing, in-memory credential scrubbing, Production Slim vs Full Source packaging, reusable JSON presets (`site/profiles/*.json`), `ProfileVerifier`, chunked execution, and CLI/Queue automation.

For complete method signatures, read `site/modules/ProcessReactExportProfile/API.md`, and for architectural boundaries and pipeline stages, read `site/modules/ProcessReactExportProfile/docs/ARCHITECTURE.md` and `site/modules/ProcessReactExportProfile/AGENTS.md`.

## 1. Quick Workflow

1. **Pre-flight Audit:** Run `php vendor/bin/wire profile:audit --json` or `$exporter->runtime()->runAudit()` to inspect `site/*` sizes, dev-junk exclusions, test/orphan tables, orphan asset directories, and secret findings (`audit.configDiffs` omits raw `statement`/`valueSource` and masks sensitive values).
2. **Configure & Export:** Use built-in or saved `site/profiles/*.json` presets (`public-starter`, `client-handoff`, `internal-clone`) via **Export Workbench** or `php vendor/bin/wire profile:export <slug> --preset=public-starter --json` (supports `--dry-run` preview and requires `--force` to overwrite existing profiles in `--json`/`--no-interaction` mode).
3. **Verify Integrity:** Run `php vendor/bin/wire profile:verify <slug> --json` (exits non-zero on invalid `info.php`/`finish.php`, broken `install.sql`, leaked/escaped secrets, or forbidden dev files, returning detailed check failures in JSON mode).

## 2. Declarative Module Manifest (`profile-export.json`)

Modules integrate with zero downward coupling by placing `profile-export.json` in their module directory:

```json
{
	"label": "Example Module",
	"siteDirectories": [
		{
			"path": "example-data",
			"label": "Example Blueprints",
			"description": "YAML declarations stored in site/example-data/.",
			"defaultIncluded": true
		}
	],
	"assetDirectories": [
		{
			"path": "files/example",
			"label": "Example Isolated Media",
			"orphanPruning": {
				"type": "table_uuid",
				"table": "example_items",
				"column": "id"
			}
		}
	],
	"excludePaths": ["assets/example/cache.sqlite"],
	"tablePolicies": {
		"example_history": "schema_only"
	},
	"rowFilters": [
		{
			"table": "example_items",
			"column": "type",
			"operator": "equals",
			"values": ["example-logs"],
			"onlyWhenExcludingUsers": false,
			"reason": "Exclude runtime log entries from distributed profiles."
		}
	],
	"userIdColumns": {
		"example_items": ["created_users_id", "modified_users_id"]
	},
	"moduleSecretKeys": {
		"ExampleModule": ["apiKey", "webhookSecret"]
	},
	"tableJsonSecretFields": [
		{
			"table": "example_items",
			"jsonColumn": "data",
			"typeColumn": "type",
			"typeValue": "example-settings",
			"fields": ["secret_key"],
			"reason": "Scrub signing key from exported profile."
		}
	],
	"finishSteps": [
		{
			"id": "example-reindex",
			"label": "Rebuild Example indexes",
			"module": "ExampleModule",
			"method": "reindex",
			"defaultEnabled": true
		}
	]
}
```

## 3. Programmatic Contributor Hook

```php
<?php

declare(strict_types=1);

namespace ProcessWire;

use Totoglu\ProcessReactExportProfile\Contributor\ContributorCollector;
use Totoglu\ProcessReactExportProfile\Contributor\ContributorRuleSet;
use Totoglu\ProcessReactExportProfile\Contributor\ProfileContributorInterface;

$wire->addHookAfter('ProcessReactExportProfile::collectContributors', static function (HookEvent $event): void {
	/** @var ContributorCollector $collector */
	$collector = $event->arguments(0);
	$collector->add(new class implements ProfileContributorInterface {
		public function contribute(ProcessWire $wire): ContributorRuleSet
		{
			return new ContributorRuleSet(
				id: 'site-custom',
				moduleName: 'SiteCustom',
				label: 'Site Customizations',
				excludePaths: ['templates/assets/*.map'],
			);
		}
	});
});
```

## 4. Guardrails

- **Never mutate live DB rows** to scrub secrets: `DatabaseExporter` and `ConfigCompiler` scrub `config.php`, `modules.data`, and flagged JSON columns strictly in memory when writing profile artifacts, and `ProfileVerifier` scans both `config.php` and `install/install.sql` (including SQL/JSON-escaped variants) via bounded streaming reads.
- **Canonical manifest operators:** `rowFilters[*].operator` accepts only `'equals'` or `'prefix'` (unsupported operators trigger explicit discovery warnings without dropping valid sibling rules).
- **Never exclude `vendor/` or `dist/`** in `slim` module packaging mode (`ExclusionMatcher` strictly preserves runtime Composer dependencies and compiled JS/CSS bundles).
- **Never expose raw user hashes, unredacted secrets, or custom `finish.php` PHP authoring** to non-superusers (`ProcessReactExportProfile::assertCanRunPlan()` applies to exports, queued jobs, and `save_preset` alike; built-in preset slugs cannot be overwritten).
- **Audit caching & hookable finish methods:** Admin workspace audits use a 60s `WireCache` snapshot (bypassed with `?refresh=1` / `Refresh Audit`), and `FinishScriptGenerator` validates PHP token syntax (`TOKEN_PARSE`) and resolves both direct methods and ProcessWire hookable `___method()` implementations when a manifest declares `"method": "reindex"`.
