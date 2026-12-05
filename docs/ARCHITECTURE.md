# ProcessReactExportProfile Architecture

`ProcessReactExportProfile` (`site/modules/ProcessReactExportProfile`) exports installable ProcessWire 3 site profiles from the Admin backend (`Setup > Export Site Profile`, `{admin}/setup/react-export-profile/`), via Symfony Console CLI commands (`profile:*`), and optionally over `trk/processwire-console` background queue jobs (`ExportProfileQueue`).

---

## 1. Layering & Contributor Inversion of Control

`ProcessReactExportProfile` resides in the **React-Dependent Layer** and contains zero hardcoded knowledge of upper-layer or peer modules (verified by `tests/Unit/LayeringTest.php` allowing only `['ProcessReactExportProfile', 'React', 'Inertia']` and `rpe-` / `rw-` prefixes):

```mermaid
flowchart TD
    ui["Export Profile UI (ProfilesPanel, BuilderPanel, PresetsPanel)"] --> mod["ProcessReactExportProfile (Setup > Export Site Profile)"]
    cli["CLI Commands (profile:audit, export, verify, list)"] --> runtime["ExportProfileRuntime"]
    queue["ExportProfileQueue (Optional trk/processwire-console)"] --> runtime
    mod --> runtime
    mod --> react["React (ProcessReact / AppShell / Deferral)"]
    mod --> inertia["Inertia (ProcessInertia)"]
    runtime --> collector["ContributorCollector"]
    collector -. "profile-export.json manifests" .-> ext["External Modules"]
    collector -. "collectContributors hook" .-> extHook["Custom Site / Module Hooks"]
    runtime --> engine["Engine Services (Auditor, ConfigCompiler, DatabaseExporter, Runner, Verifier)"]
```

- **Declarative Discovery (`profile-export.json`):** `ContributorCollector` scans `site/modules/*/profile-export.json` for `siteDirectories`, `assetDirectories` (including `table_uuid` orphan pruning rules), `excludePaths`, `tablePolicies`, `rowFilters`, `userIdColumns`, `moduleSecretKeys`, `tableJsonSecretFields`, `finishSteps`, and `warnings`.
- **Programmatic Discovery (`ProcessReactExportProfile::collectContributors`):** Modules or site hooks register `ProfileContributorInterface` implementations returning `ContributorRuleSet` DTOs merged deterministically into `MergedContributorRules`.

---

## 2. Boot, Deferral & Uninstall Lifecycle

1. **Single-Point Namespace Boot:** `__construct()` and `wired()` register `Totoglu\ProcessReactExportProfile` (`src/`), `Totoglu\ProcessReactExportProfile\Commands` (`commands/`), and `Totoglu\ProcessReactExportProfile\Queue` (`queue/`) once via `WireClassLoader::addNamespace()`.
2. **Side-Effect-Free Pull-Discovery:** `static getModuleInfo()` uses literal constants only with `'autoload' => false` and `'reactCapabilities' => ['workspace', 'icons']`, so module scanning never autoloads `src/` and frontend requests never instantiate `ProcessReactExportProfile`.
3. **Lazy Workspace & Icon Registration:** When `React` pulls `'workspace'` or `'icons'` capabilities (or the admin page is executed), `init()` registers admin icons via `IconManager::registerAdminIcons(...)` and attaches the `'export-profile'` workspace and `'export-profile-overview'` Bento widget via `React::deferModuleRegistration($this, ...)`.
4. **Uninstall Cleanup (`___uninstall()`):** Calls `React::forgetSharedWorkspace('export-profile')`, `React::forgetSharedWidget('export-profile-overview')`, and `React::forgetDeferredRegistrations($this)`, recursively deletes `site/assets/backups/export-profile/`, clears the `ProcessReactExportProfile_audit` `WireCache` key, deletes the `react-export-profile-audit` log file, and removes `react-export-profile*` permissions cleanly (while intentionally preserving user-authored recipes in `site/profiles/*.json`).

---

## 3. Export Pipeline & Verification Architecture

`ExportProfileRuntime::runner()` orchestrates resumable exports through `ChunkedExportRunner` (`runAll()` for CLI/sync/queue, or HTTP `./chunk/` step execution) across six ordered stages:

| Stage | Engine Service | Responsibility |
|---|---|---|
| `1. preflight` | `PreflightAuditor`, `ExclusionMatcher`, `FileArchiver` | Evaluates source trees (`slim` vs `full`), operational tables, contributor filters, and writes job state `.jobs/<jobId>.json` under staging `.jobs/stage-<jobId>/` |
| `2. config` | `ConfigCompiler`, `SecretScanner` | Compiles `site/config.php` (`stubs/config.php.stub`), writes `config-dev.php.example` and `install/info.php`, and scrubs config secrets in memory |
| `3. database` | `DatabaseExporter`, `SecretScanner` | Exports modern `InnoDB` + `utf8mb4` schema and row inserts into `install/install.sql`, scrubbing `modules.data` and declared JSON columns in memory |
| `4. files` | `FileArchiver` | Copies manifest file entries in bounded batches (`copyChunk()`, default `250` files per step) into `site-<slug>/` |
| `5. finish` | `FinishScriptGenerator` | Emits optional `install/finish.php` calling contributor `finishSteps` or superuser-approved custom snippets |
| `6. archive_verify` | `FileArchiver`, `ProfileVerifier` | Builds optional `site-<slug>.zip`, writes `export-plan.json` + `manifest.json`, and verifies layout, syntax, SQL integrity, zero secret leakage, and ZIP readability |

- **Production Slim Preservation:** `ExclusionMatcher` removes development clutter (`node_modules/`, `.git/`, `tests/`, `.turbo/`, `resources/ts/`, `resources/css/`, build configs) while explicitly retaining runtime `vendor/` and prebuilt `dist/` directories inside modules.
- **Resumable Storage Hygiene:** `ProfileRepository::pruneStaleArtifacts(86400)` prunes expired `.jobs/*.json` manifests, `.jobs/stage-*` staging directories, unlocked `.jobs/.locks/job-*.lock` files, and `.uploads/shot_*` screenshots older than 24 hours.

---

## 4. Security Architecture

- **4-Permission RBAC Model:**
  - `react-export-profile` — View Profiles Library, Presets, and path-redacted pre-flight audits.
  - `react-export-profile-run` — Start/step exports, run `ProfileVerifier`, upload installer screenshots, and manage custom `site/profiles/*.json` presets.
  - `react-export-profile-download` — Stream ZIP downloads from `./download/`.
  - `react-export-profile-delete` — Delete exported profiles and archives.
- **Superuser-Only Sensitive Escalations (`ExportPlan::requiresSuperuser()`):** Exporting non-system users (`extras: ['users']`), disabling secret scrubbing, allowing specific keys in `secretKeepAllowlist`, writing raw custom `install/finish.php` code, saving presets containing sensitive overrides, and downloading sensitive archives all require **Superuser** verification.
- **Endpoint & Job Ownership Controls:** State-changing routes enforce `POST`, `$session->CSRF` validation, `$config->demo` blocking, bounded JSON parsing (`512 KB`, depth `16`, `8192` elements), `5 MB` screenshot upload limits, cross-user actor verification on `./chunk/` jobs (`ChunkedExportRunner::getJobActorId()`), per-job and per-slug `flock()` locks with atomic swap promotion/rollback, `realpath()` + `!is_link()` containment, and structured logging to `react-export-profile-audit`.

---

## 5. Frontend Workbench & Asset Isolation

`ProcessReactExportProfile` renders `ReactExportProfile/Workspace` through `React`'s `AppShell` (`dist/ProcessReactExportProfile.js` + `dist/ExportProfile.css` delta utilities, preloading `ReactIcons.js`):

- **`ProfilesPanel` (`./`):** Inventory of exported `site-*` directories and ZIP archives with verify, download, and delete actions.
- **`BuilderPanel` (`./builder/`):** Five-tab workbench (`ScopeTab`, `ModulesTab`, `DatabaseTab`, `IdentityTab`, `ConfigFinishTab`) paired with a sticky `SummaryRail` and chunked progress runner.
- **`PresetsPanel` (`./presets/`):** Read-only built-in recipes (`public-starter`, `client-handoff`, `internal-clone`) and editable custom recipes stored in `site/profiles/*.json`.
