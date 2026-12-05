---
description: "Architecture and development reference for ProcessReactExportProfile (Totoglu\\ProcessReactExportProfile) in ProcessWire 3.0.271+."
---

# ProcessReactExportProfile (`Totoglu\ProcessReactExportProfile`) Agent Guidelines

`ProcessReactExportProfile` (`site/modules/ProcessReactExportProfile`) provides a modern React 19 + Inertia v3 + Tailwind CSS v4 admin workbench (`Setup > Export Site Profile`), CLI suite, and optional queue runner for auditing, packaging, scrubbing, and verifying installable ProcessWire 3 site profiles.

## Architectural Invariants

1. **Strict Layering & Zero Reverse Coupling:**
   - Sits in the React-Dependent layer (`requires: ['PHP>=8.4', 'ProcessWire>=3.0.271', 'Inertia', 'React>=30']`), with optional `ProcessReactWorkspace` and `trk/processwire-console` integration.
   - Contains zero hardcoded references, class names, table names, blueprint handles, or CSS prefixes belonging to upper-layer domain or peer modules (enforced by `tests/Unit/LayeringTest.php`). See [docs/ARCHITECTURE.md](./docs/ARCHITECTURE.md) for architecture and export-pipeline boundaries.
   - Integrates with upper-layer or third-party modules strictly via generic `site/modules/*/profile-export.json` declarative manifests (`ContributorCollector`) and the hookable `ProcessReactExportProfile::collectContributors` method (`ProfileContributorInterface`).
2. **Single-Point `WireClassLoader` & Lazy Pull-Discovery Boot:**
   - Registers `Totoglu\ProcessReactExportProfile` (`src/`), `Totoglu\ProcessReactExportProfile\Commands` (`commands/`), and `Totoglu\ProcessReactExportProfile\Queue` (`queue/`) cleanly via `__construct()` and `wired()`.
   - `static getModuleInfo()` uses literal constants only with `'autoload' => false` and `'reactCapabilities' => ['workspace', 'icons']` so `React` lazily pulls the module on demand while workspace/widget registration attaches via `React::deferModuleRegistration()`.
3. **Asset & Runtime Isolation:**
   - Frontend TypeScript/TSX modules import from typed `@pw/react/*` SDK subpaths (`@pw/react/core`, `@pw/react/ui`, `@pw/react/layout`, `@pw/react/hooks`), compiled by `vite.module.ts` into a self-contained `dist/ProcessReactExportProfile.js` bundle without duplicating React or Inertia.
   - Module-specific Tailwind CSS v4 utilities compile from `resources/css/entries/ExportProfile.css` (extending `React`'s `module-delta.css`) into `dist/ExportProfile.css` (partitioned into 32 ordered cascade sub-layers) and load on demand via `getModuleStyleAssets()`.
   - Custom DOM/CSS hooks are scoped with `rpe-`. Icon identifiers must exist in `React/dist/vector-icons.json`.
4. **Safe-by-Default Export & Security Guarantees:**
   - Preserves modern `InnoDB` + `utf8mb4` by default (never corrupting table engines/charsets unless explicitly requested).
   - Never mutates live database tables during secret scrubbing; redactions occur strictly in memory while serializing `config.php` and `install/install.sql`, and `ProfileVerifier` streams SQL/ZIP verification (bounding file sizes and detecting SQL/JSON-escaped secret literals) across both files in Directory and ZIP modes. `audit.configDiffs` projects only `property`, `preview` (masked when sensitive), `isCustom`, and `sensitive` (never exposing raw `statement` or `valueSource`).
   - Enforces HTTP `POST`, CSRF validation, `$config->demo` blocking, strict `realpath()` + `!is_link()` containment, per-job/per-slug `flock()` locks + atomic swap promotion, RBAC permissions (`react-export-profile*`), and Superuser-only locks for user exports, unredacted secrets, and custom `install/finish.php` snippets.
5. **6-Locale Parity & Non-Translatable Tests:**
   - Keep `languages/{en,tr,de,fr,es,ru}.csv` synchronized with `LanguagePorter::exportCsv` (`tests/Unit/LanguagePacksTest.php`).
   - Every PHP file under `tests/` starts with `<?php // __(file-not-translatable)` on line 1.

## Verification Commands

- **Cold CLI Boot & Audit:** `php vendor/bin/wire version --json && php vendor/bin/wire profile:audit --json`
- **PHPStan Level 8:** `./vendor/bin/phpstan analyse -c site/modules/ProcessReactExportProfile/phpstan.neon --no-progress --memory-limit=1G`
- **Frontend Build & TS Unit Tests:** `npm --prefix site/modules/ProcessReactExportProfile run build && npm --prefix site/modules/ProcessReactExportProfile run test:unit`
- **Backend Pest Suite:** `php vendor/bin/wire test site/modules/ProcessReactExportProfile/tests --json`
- **Playwright E2E & WCAG 2.1 AA:** `php vendor/bin/wire test:e2e --module=ProcessReactExportProfile --json`
