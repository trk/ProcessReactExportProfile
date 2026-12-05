# ProcessReactExportProfile

> **Documentation:** [docs.totoglu.com/react-export-profile/](https://docs.totoglu.com/react-export-profile/)

Modern ProcessWire 3 site profile exporter (`Setup > Export Site Profile`) built on `React` + `Inertia` with pre-flight site auditing, in-memory credential scrubbing, modern `InnoDB` + `utf8mb4` SQL generation, reusable JSON presets, verification checks, chunked HTTP execution, and ProcessWire Console CLI commands.

> [!NOTE]
> Architecture details and pipeline invariants are documented in [docs/ARCHITECTURE.md](./docs/ARCHITECTURE.md), and programmatic contracts in [API.md](./API.md).

## Requirements

- PHP `>= 8.4` (`ext-zip` recommended for ZIP archive packaging)
- ProcessWire `>= 3.0.271`
- `Inertia` module installed
- `React>=30` module installed (`ProcessReactWorkspace` optional)
- `trk/processwire-console` optional (`profile:*` CLI commands and `ExportProfileQueue` background jobs)

## Installation

```bash
php vendor/bin/wire module:refresh --json
php vendor/bin/wire module:install --name=ProcessReactExportProfile --json
```

Navigate to **Setup > Export Site Profile** (`{admin}/setup/react-export-profile/`) or open **Export Site Profile** inside `Admin > Workspace`.

## Quick Start

```php
<?php

declare(strict_types=1);

namespace ProcessWire;

use Totoglu\ProcessReactExportProfile\Plan\ExportPlan;

/** @var ProcessReactExportProfile $exporter */
$exporter = $this->wire()->modules->get('ProcessReactExportProfile');
$runtime = $exporter->runtime();

$rules = $runtime->collectRules();
$audit = $runtime->auditor()->audit($rules);
$plan = $runtime->buildDefaultPlan($audit, $rules);
$plan->name = 'starter-profile';
$plan->title = 'Agency Starter Profile';
$plan->target = ExportPlan::TARGET_BOTH;

$result = $runtime->runner()->runAll($plan, $rules);
```

## Configuration, Storage & Uninstall Policy

| Location / Identifier | Purpose | Uninstall Behavior |
|---|---|---|
| `site/assets/backups/export-profile/` | Exported `site-<slug>/` directories, `site-<slug>.zip`, `manifest.json`, and `export-plan.json` | Removed recursively by `___uninstall()` |
| `site/assets/backups/export-profile/.jobs/` | Resumable chunk job manifests and staging directories (auto-pruned after 24h) | Removed with backup root |
| `site/assets/backups/export-profile/.uploads/` | Temporary uploaded installer screenshots (auto-pruned after 24h) | Removed with backup root |
| `site/profiles/*.json` | User-authored custom preset recipes | Preserved intentionally across uninstalls |
| `react-export-profile-audit` | ProcessWire log channel for exports, preset changes, and authorization denials | Deleted by `___uninstall()` |
| `ProcessReactExportProfile_audit` (`WireCache`) | 60-second snapshot cache for Workspace pre-flight audit (`?refresh=1` bypasses) | Cleared on export completion and uninstall |

- **Production Slim** mode (default) excludes development directories (`node_modules/`, `.git/`, `tests/`, `.turbo/`, `resources/ts/`, `resources/css/`, `phpstan.neon`, `tsconfig.json`, `vite.config.*`, `package*.json`) while strictly preserving module runtime `vendor/` and prebuilt `dist/` directories.
- Operational runtime tables (`caches`, `queue_jobs`, `failed_jobs`, `session_login_throttle`, `page_path_history`, `schema_log`, `wire_migrations`) default to `schema_only`.
- Detected secrets across `site/config.php`, `modules.data`, and contributor-declared JSON fields are scrubbed in memory without modifying the live site database, and verified absent from both `config.php` and `install/install.sql`.
- Built-in preset slugs (`public-starter`, `client-handoff`, `internal-clone`) cannot be overwritten on disk.

## Hooks & Contributor Protocol

External modules can customize profile exports with zero downward coupling via two mechanisms:

1. **Declarative `profile-export.json` Manifest:** Place `profile-export.json` at `site/modules/<ModuleDir>/profile-export.json` declaring `siteDirectories`, `assetDirectories`, `excludePaths`, `tablePolicies`, `rowFilters`, `userIdColumns`, `moduleSecretKeys`, `tableJsonSecretFields`, `finishSteps`, and `warnings`.
2. **Programmatic Hook (`ProcessReactExportProfile::collectContributors`):**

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
				id: 'custom-site-rules',
				moduleName: 'SiteHooks',
				label: 'Custom Site Rules',
				excludePaths: ['templates/assets/sourcemap.json'],
			);
		}
	});
});
```

## CLI Commands

| Command | Purpose |
|---|---|
| `php vendor/bin/wire profile:audit --json` | Inspect directories, dev junk savings, tables, orphan assets, and secret findings |
| `php vendor/bin/wire profile:export <name> [options] --json` | Export an installable profile synchronously or with `--queue` |
| `php vendor/bin/wire profile:verify <name> --json` | Verify installer layout, `info.php` syntax, `install.sql`, secret hygiene, and ZIP integrity |
| `php vendor/bin/wire profile:list --json` | List exported profiles and saved/built-in presets |

### `profile:export` Options

| Option / Argument | Description |
|---|---|
| `name` (argument) | Profile slug without `site-` prefix (default: `starter-profile`) |
| `--preset=<slug>` | Load base configuration from a built-in or `site/profiles/<slug>.json` preset |
| `--target=<target>` | Output target: `directory`, `zip`, or `both` |
| `--mode=<mode>` | Module packaging mode: `slim` or `full` |
| `--title=<text>` | Human-readable installer profile title |
| `--summary=<text>` | Short profile summary shown in installer and preview card |
| `--queue` | Dispatch export to the `trk/processwire-console` background queue |
| `--include-users` | Include non-system user accounts and password hashes (sensitive) |
| `--no-scrub-secrets` | Disable automatic secret scrubbing (sensitive) |
| `--dry-run` | Preview resolved plan, target, estimated payload size, and secret summary without writing files |
| `--force` | Allow overwriting an existing profile in `--json` or `--no-interaction` mode |
| `--json` | Output structured JSON result |

## Security & Permissions

| Permission | Scope |
|---|---|
| `react-export-profile` | View Profiles Library, Presets, and path-redacted pre-flight audit reports |
| `react-export-profile-run` | Run profile exports, verifications, screenshot uploads, and save/delete presets |
| `react-export-profile-download` | Download exported profile ZIP archives |
| `react-export-profile-delete` | Delete exported profile directories and ZIP archives |

- Exporting non-system users (`extras: ['users']`), disabling secret scrubbing, keeping raw secrets (`secretKeepAllowlist`), downloading sensitive profiles containing users/unredacted secrets, and writing custom `install/finish.php` PHP code strictly require **Superuser** access.
- All mutating endpoints validate ProcessWire `$session->CSRF`, refuse operations when `$config->demo` is enabled, enforce strict `realpath()` + `!is_link()` path containment, and write structured entries to the `react-export-profile-audit` log channel.
