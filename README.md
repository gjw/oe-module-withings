# oe-module-withings

OpenEMR custom module that imports patient vitals (blood pressure, weight, heart rate) from Withings smart devices via OAuth2. Data lands in OpenEMR's standard `form_vitals` table and is immediately queryable through the FHIR R4 Observation API.

## What It Does

- **Patient linking** — OAuth2 flow lets patients authorize access to their Withings data directly from the patient chart
- **Vitals sync** — Pulls blood pressure, weight, and heart rate readings from the Withings Measure API, converts units, deduplicates, and inserts into `form_vitals`
- **Native integration** — No custom schema. Synced vitals appear in the standard patient chart, vitals reports, CCD/CCDA exports, and the FHIR R4 API

## Why

Millions of patients own connected blood pressure cuffs and smart scales. Their home readings — often the most clinically relevant data for managing hypertension — are trapped in vendor apps and never reach the EHR. Epic's MyChart supports device integrations for large health systems, but OpenEMR has no built-in integration with consumer health devices. This module fills that gap.

See [BOUNTY.md](BOUNTY.md) for the full problem statement, architecture, and design decisions.

## Installation

See [INSTALL.md](INSTALL.md) for step-by-step setup instructions.

Quick version:

1. Copy this directory into `<openemr>/interface/modules/custom_modules/oe-module-withings/`
2. Install and enable via OpenEMR's module installer
3. Register a Withings developer application and configure credentials in Admin > Config

## Structure

```
oe-module-withings/
  openemr.bootstrap.php    # Module entry point, registers hooks
  moduleConfig.php         # Global settings (client ID, secret, demo mode)
  ModuleManagerListener.php # Install/enable lifecycle hooks
  table.sql                # mod_withings_sync table schema
  src/
    Bootstrap.php          # Menu registration, tab injection
    GlobalConfig.php       # Settings read/write
    WithingsApi.php        # OAuth2 + Measure API client
    WithingsSync.php       # Sync logic, unit conversion, dedup
  public/
    connect.php            # OAuth2 authorization redirect
    callback.php           # OAuth2 callback handler
    sync.php               # Manual sync trigger
```

## Context

This module was built as part of [AgentForge](https://github.com/gjw/agentforge), a healthcare AI agent for OpenEMR. The agent can query Withings-synced vitals via its biometric trends tool, enabling natural language queries like "Show me BP trends for the last three months."

## License

GPL-2.0 — matching OpenEMR's license.
