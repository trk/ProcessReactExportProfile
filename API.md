# ProcessReactExportProfile API Reference

> Developer reference for `ProcessWire\ProcessReactExportProfile`, `Totoglu\ProcessReactExportProfile\ExportProfileRuntime`, and the profile export engine classes.

## 1. Process Module: `ProcessWire\ProcessReactExportProfile`

Mounted at **Setup > Export Site Profile** (`{admin}/setup/react-export-profile/`). Extends `Totoglu\React\Inertia\ProcessReact`.

### Class Constants

| Constant | Value | Purpose |
|---|---|---|
| `ProcessReactExportProfile::PERMISSION_VIEW` | `'react-export-profile'` | View profiles, presets, and audit reports |
| `ProcessReactExportProfile::PERMISSION_RUN` | `'react-export-profile-run'` | Start/step exports, verify profiles, upload screenshots, manage presets |
| `ProcessReactExportProfile::PERMISSION_DOWNLOAD` | `'react-export-profile-download'` | Download exported profile ZIP archives |
| `ProcessReactExportProfile::PERMISSION_DELETE` | `'react-export-profile-delete'` | Delete exported profile directories and archives |
| `ProcessReactExportProfile::AUDIT_LOG_CHANNEL` | `'react-export-profile-audit'` | Audit log channel name |
| `ProcessReactExportProfile::MAX_JSON_BODY_BYTES` | `524288` | Maximum JSON body bytes accepted (`512 KB`) |
| `ProcessReactExportProfile::MAX_JSON_DEPTH` | `16` | Maximum JSON nesting depth |
| `ProcessReactExportProfile::MAX_JSON_ELEMENTS` | `8192` | Maximum recursive request element count |
| `ProcessReactExportProfile::MAX_SCREENSHOT_BYTES` | `5242880` | Maximum installer screenshot upload size (`5 MB`) |

### Public & Hookable Methods (`*` = hookable `___method`)

| Method | Signature | Description |
|---|---|---|
| `getModuleInfo` | `public static function getModuleInfo(): array` | Module metadata (`autoload => false`, `reactCapabilities => ['workspace', 'icons']`), permissions, and `requires` declaration. |
| `wired` | `public function wired(): void` | Registers namespaces when attached to additional ProcessWire instances. |
| `init` | `public function init(): void` | Registers admin vector icons and deferred Workspace/widget handlers on demand when pulled by `React` or opened in Admin. |
| `inertiaFullPageAdmin` | `public function inertiaFullPageAdmin(): bool` | Opts out on `navjson`, `download`, `screenshot`, `chunk`, and `upload` routes. |
| `getModuleScriptAssets` | `public function getModuleScriptAssets(): array` | Returns `ReactIcons.js` and `dist/ProcessReactExportProfile.js` URLs. |
| `getModuleStyleAssets` | `public function getModuleStyleAssets(): array` | Returns module-specific `dist/ExportProfile.css` delta stylesheet URL when compiled. |
| `runtime` | `public function runtime(): ExportProfileRuntime` | Returns the wired `ExportProfileRuntime` domain coordinator. |
| `*collectContributors` | `public function ___collectContributors(ContributorCollector $collector): void` | Hookable extension point for programmatic `ProfileContributorInterface` registration. |
| `*execute` | `public function ___execute(): string` | Renders the `profiles` tab. |
| `*executeBuilder` | `public function ___executeBuilder(): string` | Renders the `builder` tab (`./builder/`). |
| `*executePresets` | `public function ___executePresets(): string` | Renders the `presets` tab (`./presets/`). |
| `*executeAction` | `public function ___executeAction(): string` | Handles CSRF-validated Inertia POST mutations (`./action/`). |
| `*executeChunk` | `public function ___executeChunk(): string` | Handles CSRF-validated chunked export JSON steps (`./chunk/`). |
| `*executeUpload` | `public function ___executeUpload(): string` | Handles CSRF-validated screenshot image uploads (`./upload/`). |
| `*executeDownload` | `public function ___executeDownload(): void` | Streams path-contained ZIP downloads (`./download/`). |
| `*executeScreenshot` | `public function ___executeScreenshot(): void` | Streams profile or uploaded preview screenshots (`./screenshot/`). |
| `*executeNavJSON` | `public function ___executeNavJSON(array $options = []): string\|array` | Returns admin sub-navigation flyout items. |
| `*translations` | `public function ___translations(): array` | Returns nested UI translations for `useTranslations('ProcessReactExportProfile')`. |
| `*install` | `public function ___install(): void` | Creates backup storage directory and permissions idempotently. |
| `*uninstall` | `public function ___uninstall(): void` | Removes backup storage directory, audit logs, caches, and permissions. |

---

## 2. Domain Runtime: `Totoglu\ProcessReactExportProfile\ExportProfileRuntime`

| Method | Signature | Description |
|---|---|---|
| `make` | `public static function make(ProcessWire $wire): self` | Instantiate and wire a runtime instance. |
| `collector` | `public function collector(): ContributorCollector` | Access contributor manifest & hook collector. |
| `repository` | `public function repository(): ProfileRepository` | Access exported profile directory & ZIP repository. |
| `presetStore` | `public function presetStore(): PresetStore` | Access `site/profiles/*.json` and built-in presets store. |
| `auditor` | `public function auditor(): PreflightAuditor` | Access pre-flight site auditor. |
| `verifier` | `public function verifier(): ProfileVerifier` | Access post-export integrity and security verifier. |
| `runner` | `public function runner(): ChunkedExportRunner` | Access 6-step resumable export runner. |
| `collectRules` | `public function collectRules(?callable $hookInvoker = null): MergedContributorRules` | Collect and merge active contributor rule sets. |
| `collectRulesWithModuleHook` | `public function collectRulesWithModuleHook(): MergedContributorRules` | Collect merged contributor rules while automatically invoking `ProcessReactExportProfile::collectContributors`. |
| `runAudit` | `public function runAudit(?ExportPlan $plan = null, ?callable $hookInvoker = null): array` | Run full pre-flight audit report. |
| `getCachedAudit` | `public function getCachedAudit(bool $forceRefresh = false, ?MergedContributorRules $rules = null): array` | Return cached pre-flight audit report (`AUDIT_CACHE_TTL = 60s`) or recompute when `$forceRefresh` is true. |
| `invalidateAuditCache` | `public function invalidateAuditCache(): void` | Clear the cached pre-flight audit snapshot in `WireCache`. |
| `collectSecretNeedlesForPlan` | `public function collectSecretNeedlesForPlan(ExportPlan $plan, MergedContributorRules $rules): array` | Resolve secret literals redacted under the given plan for post-export leak verification. |
| `verifyProfile` | `public function verifyProfile(string $slug, bool $persistMetadata = false, ?MergedContributorRules $rules = null): ?array` | Verify a saved profile (directory and/or ZIP) with saved-plan secret checks, optionally persisting updated metadata. |
| `isConsoleQueueAvailable` | `public function isConsoleQueueAvailable(): bool` | Check if `trk/processwire-console` queue execution is available. |
| `validatePlan` | `public function validatePlan(ExportPlan $plan): array` | Validate an `ExportPlan` and return localized error messages. |
| `dispatchQueueExport` | `public function dispatchQueueExport(ExportPlan $plan, bool $allowCustomFinishPhp = false): array` | Enqueue `ExportProfileQueue` background export job. |
| `buildDefaultPlan` | `public function buildDefaultPlan(array $auditReport, MergedContributorRules $rules): ExportPlan` | Build safe default export plan from live discovery. |
| `redactPathsForNonSuperuser` | `public function redactPathsForNonSuperuser(array $payload, bool $isSuperuser): array` | Strip host root paths for non-superuser clients. |
| `audit` | `public function audit(string $action, string $outcome, array $context = []): void` | Write structured entry to `react-export-profile-audit` log. |

---

## 3. Contributor Contracts & Plan DTO

- `Totoglu\ProcessReactExportProfile\Contributor\ProfileContributorInterface::contribute(ProcessWire $wire): ContributorRuleSet`
- `Totoglu\ProcessReactExportProfile\Contributor\ContributorRuleSet::fromArray(array $data, string $id, string $moduleName, array &$validationWarnings = []): self`
- `Totoglu\ProcessReactExportProfile\Contributor\ContributorRuleSet::toArray(): array`
- `Totoglu\ProcessReactExportProfile\Plan\ExportPlan::fromArray(array $data): self`
- `Totoglu\ProcessReactExportProfile\Plan\ExportPlan::toArray(): array`
- `Totoglu\ProcessReactExportProfile\Plan\ExportPlan::profileDirectoryName(): string`
- `Totoglu\ProcessReactExportProfile\Plan\ExportPlan::requiresSuperuser(): bool`
- `Totoglu\ProcessReactExportProfile\Plan\ExportPlan::mergeWithDefaults(ExportPlan $defaults): self`
- `Totoglu\ProcessReactExportProfile\Plan\ExportPlan::validate(): array`

---

## 4. Core Engine Services (`Totoglu\ProcessReactExportProfile\Engine\*`)

- `PreflightAuditor::classifyTable(string $table, array $knownFieldTables, array $contributorPolicies = []): array`
- `PreflightAuditor::discoverModuleClassesInDirectory(string $dirPath): array`
- `PreflightAuditor::resolveStatusFileCandidates(Config $config): array`
- `ConfigCompiler::parseConfigAssignments(string $filePath, array $extras = []): array`
- `ConfigCompiler::findConfigDifferences(array $extras = [], ?string $siteConfigPath = null, ?string $wireConfigPath = null): array`
- `ConfigCompiler::compileSiteConfig(array $selectedProperties, array $extras = [], ?string $siteConfigPath = null, ?string $wireConfigPath = null, bool $scrubSecrets = true, array $secretKeepAllowlist = []): string`
- `ConfigCompiler::compileConfigDevExample(): string`
- `ConfigCompiler::compileInfoPhp(string $title, string $summary, string $screenshot = ''): string`
- `ConfigCompiler::containsSensitiveKey(string $property, string $valueSource): bool`
- `SecretScanner::scan(MergedContributorRules $rules, array $configDiffs = []): array`
- `SecretScanner::collectRedactedSecretValues(MergedContributorRules $rules, array $configDiffs = [], array $keepAllowlist = [], array $extras = []): array`
- `SecretScanner::collectRedactedSecretValuesForPlan(ExportPlan $plan, MergedContributorRules $rules, ConfigCompiler $configCompiler): array`
- `SecretScanner::scrubModuleDataJson(string $moduleClass, string $rawJson, MergedContributorRules $rules, bool $scrubSecrets, array $keepAllowlist = []): string`
- `SecretScanner::scrubContributorTableRow(string $tableName, array $row, MergedContributorRules $rules, bool $scrubSecrets, array $keepAllowlist = []): array`
- `DatabaseExporter::export(string $installDir, ExportPlan $plan, MergedContributorRules $rules, ?string $ownModuleClass = 'ProcessReactExportProfile'): array`
- `FileArchiver::buildManifest(ExportPlan $plan, MergedContributorRules $rules, string $ownModuleDir = 'ProcessReactExportProfile'): array`
- `FileArchiver::copyChunk(array $entries, string $targetDir, int $offset, int $batchSize = 250): array`
- `FileArchiver::archiveDirectoryToZip(string $profileDir, string $profileDirName, string $zipFilePath): array`
- `FinishScriptGenerator::generate(ExportPlan $plan, MergedContributorRules $rules, bool $allowCustomPhp = false): string`
- `FinishScriptGenerator::validatePhpSyntax(string $source): ?string`
- `ProfileVerifier::verify(string $profileDir, ?string $zipFilePath = null, array $secretValuesToCheck = []): array`
- `ChunkedExportRunner::startJob(ExportPlan $plan, MergedContributorRules $rules, bool $allowCustomFinishPhp = false, string $ownModuleDir = 'ProcessReactExportProfile', int $actorId = 0): array`
- `ChunkedExportRunner::runStep(string $jobId, MergedContributorRules $rules, int $batchSize = self::DEFAULT_BATCH_SIZE): array`
- `ChunkedExportRunner::getJobActorId(string $jobId): ?int`
- `ChunkedExportRunner::runAll(ExportPlan $plan, MergedContributorRules $rules, bool $allowCustomFinishPhp = false, string $ownModuleDir = 'ProcessReactExportProfile', int $maxSteps = 500): array`
- `ProfileRepository::writeFileAtomically(string $path, string $contents, ?WireFileTools $files = null): bool`
- `ProfileRepository::withLock(string $lockName, callable $callback): mixed`
- `ProfileRepository::withSlugLock(string $slug, callable $callback): mixed`
- `ProfileRepository::withJobLock(string $jobId, callable $callback): mixed`
- `ProfileRepository::pruneStaleArtifacts(int $ttlSeconds = 86400): int`
- `PresetStore::BUILT_IN_SLUGS` (`['public-starter', 'client-handoff', 'internal-clone']`)
