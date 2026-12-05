# Aegean Voyages Real-World Example Pack (ProcessReactExportProfile)

Site profile export automation and contributor hook examples for **Aegean Voyages** (`aegeanvoyages.example`).

## Files

- `custom-profile-contributor.php`: Registers a custom `ProfileContributorInterface` via `ProcessReactExportProfile::collectContributors` to declare custom table policies and secret redaction keys.
- `ci-export-and-verify.sh`: Runs pre-flight audit (`profile:audit`), exports a scrubbed `client-handoff` profile (`profile:export`), and verifies zero leaked secrets (`profile:verify`).
