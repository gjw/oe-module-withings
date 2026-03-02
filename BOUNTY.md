# BOUNTY.md — Withings Health Device Integration for OpenEMR

## Customer

Primary care clinicians and care teams managing patients with cardiovascular conditions (hypertension, heart failure, obesity). Secondary: patients who own Withings smart devices (blood pressure monitors, scales) and want their home readings visible to their care team inside the EHR.

## Problem

Millions of patients own connected blood pressure cuffs and smart scales. Their home readings — often the most clinically relevant data for managing hypertension and cardiovascular risk — are trapped in vendor apps and never reach the electronic health record. Clinicians either ask patients to bring handwritten logs or simply go without the data. This gap leads to medication titration delays, missed hypertension diagnoses, and reactive rather than proactive care.

Epic's MyChart supports device integrations like this for large health systems,
but OpenEMR — the most widely deployed open source EHR — has no built-in
integration with consumer health devices.

## Feature: oe-module-withings

A standalone OpenEMR module that connects patients to their Withings accounts via OAuth2 and imports blood pressure (systolic, diastolic, pulse) and weight readings into OpenEMR's native vitals system.

### What It Does

1. **Patient linking** — A "Withings" tab appears on the patient chart. The clinician clicks "Connect to Withings" and hands the device to the patient, who completes the OAuth2 authorization with their own Withings credentials right there in the office. The module stores per-patient tokens for future syncs.

2. **Data sync** — The clinician can click "Sync Now" at any time to pull new readings — during a visit, after receiving a portal message from the patient, or proactively before an appointment. The module calls the Withings Measure API, fetches new readings since the last sync, converts units (kg to lb), deduplicates by measurement group ID, and inserts rows into OpenEMR's `form_vitals` table.

3. **Native integration** — Vitals land in the standard `form_vitals` table. All imports for a patient share a single "Withings import" encounter (no encounter spam), with each reading retaining its original recorded date. Every existing OpenEMR feature that reads vitals works automatically: the patient chart, vitals reports, CCD/CCDA exports, and the FHIR R4 Observation API. No custom schema, no parallel data store.

### Architecture

```
Withings Cloud ──OAuth2──> oe-module-withings ──SQL──> form_vitals
                                                          │
                           OpenEMR UI  <── reads vitals ──┤
                           FHIR R4 API <── reads vitals ──┤
                           AgentForge  <── FHIR queries ──┘
```

The module uses OpenEMR's native module system (`custom_modules/` directory, `openemr.bootstrap.php` entry point, `PatientMenuEvent` for UI, `GlobalsInitializedEvent` for configuration). It does not modify any OpenEMR core file. Installation is: copy the directory, click Install and Enable in the module manager, enter Withings API credentials in Admin > Config.

### Technical Details

- **Language:** PHP (matches OpenEMR's stack)
- **Namespace:** `OpenEMR\Modules\Withings`
- **OpenEMR version:** 7.0+ (tested on 7.0.4)
- **OAuth2 flow:** Authorization code grant with HMAC-SHA256 signed requests (Withings API v2)
- **Token management:** Per-patient storage in `mod_withings_sync` table, automatic refresh on expiry
- **Deduplication:** Each Withings measurement group gets an `external_id` (`w:<grpid>`) preventing duplicate imports on re-sync
- **FHIR visibility:** The sync engine generates `uuid_mapping` entries for all LOINC vital-signs codes at insert time, so new vitals are immediately queryable via the FHIR R4 Observation endpoint
- **Demo mode:** A single config toggle switches between Withings' demo environment (synthetic data) and production (real patient devices)

### Scope

The module intentionally imports only blood pressure and weight. The Withings API returns many more measurement types (SpO2, temperature, sleep, body composition), and the sync engine's architecture supports them — adding a type is one constant and one `case` statement. The narrow scope is a clinical design choice: the motivating use case is cardiovascular monitoring, and importing every available metric would create noise in the patient chart without clear clinical value.

## Data Source

**Withings Health API** (https://developer.withings.com)

- OAuth2 authorization code flow
- `Measure - Getmeas` endpoint returns timestamped biometric readings from all linked devices
- Supported device categories: blood pressure monitors (BPM Connect, BPM Core), smart scales (Body, Body+, Body Comp)
- Data is stored with full provenance: Withings measurement group ID as external reference, import timestamp, encounter linkage

## Impact

**For clinicians:** Home BP and weight data appears in the same place as in-office vitals — the patient chart, vitals reports, and FHIR API. No new workflow to learn, no separate dashboard to check. Longitudinal trends that were previously invisible become part of the clinical record.

**For patients:** Readings from devices they already own flow into their health record automatically. They no longer need to remember to bring logs to appointments or manually transcribe numbers.

**For OpenEMR:** This is the first consumer health device integration available as a drop-in module. The architecture (OAuth2 provider, unit conversion, `form_vitals` writer, FHIR UUID mapping) is reusable for other device platforms — Apple Health, Google Fit, Fitbit — with a different OAuth provider and the same vitals write path.

**For the AI agent:** Device-sourced vitals enable trend analysis that was not possible with sporadic in-office measurements. The agent can identify patterns ("BP has been consistently elevated for 3 weeks despite lisinopril"), flag thresholds, and provide clinicians with actionable summaries grounded in real longitudinal data.

## Setup

See [INSTALL.md](oe-module-withings/INSTALL.md) for full installation and configuration instructions.

**Quick start (Docker dev environment):**

1. Mount `oe-module-withings/` into the OpenEMR container's `custom_modules/` directory
2. Install and enable via OpenEMR's module manager
3. Enter Withings Client ID and Secret in Admin > Config > Withings Health Data Integration
4. Enable demo mode for testing with synthetic data
5. Open a patient chart, click the Withings tab, click "Connect to Withings"
6. After authorization, click "Sync Now" to import vitals

## License

GPL-3.0 — matching OpenEMR's license. The module has no dependency on AgentForge and can be used by any OpenEMR installation independently.

## Repository

Module source: [`oe-module-withings/`](oe-module-withings/) in this repository.
