#!/usr/bin/env bash
set -euo pipefail

# Aegean Voyages (aegeanvoyages.example)
# Automated CI site profile audit, export, and secret-leak verification.

php vendor/bin/wire profile:audit --json

php vendor/bin/wire profile:export \
  --preset=client-handoff \
  --target=aegean-voyages-handoff \
  --title="Aegean Voyages Starter" \
  --summary="Sanitized Aegean yacht charter starter profile" \
  --force \
  --json

php vendor/bin/wire profile:verify aegean-voyages-handoff --json
php vendor/bin/wire profile:list --json
