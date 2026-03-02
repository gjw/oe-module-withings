# Withings Health Data Integration — Installation Guide

OpenEMR custom module that imports vitals (blood pressure, weight, heart rate)
from Withings smart devices via OAuth2. Data flows into OpenEMR's standard
form_vitals table and is queryable via the FHIR R4 Observation API.

## Prerequisites

- OpenEMR 7.x (tested on 7.0.4 and flex builds)
- PHP 8.1+
- Withings Developer account with registered application

## Step 1: Place the Module

Copy or mount `oe-module-withings/` into OpenEMR's custom modules directory:

```
<openemr-root>/interface/modules/custom_modules/oe-module-withings/
```

**Docker (volume mount):**

Add to your `docker-compose.yml` under the `openemr` service volumes:

```yaml
openemr:
  volumes:
    - ./oe-module-withings:/var/www/localhost/htdocs/openemr/interface/modules/custom_modules/oe-module-withings:ro
```

Then recreate the container (stop, rm, up — `--force-recreate` is unreliable):

```bash
docker compose stop openemr
docker compose rm -f openemr
docker compose up -d openemr
```

## Step 2: Install and Enable the Module

1. Log in to OpenEMR as an administrator
2. Navigate to the module installer:
   `https://<your-host>/interface/modules/zend_modules/public/Installer`
3. Find **"oe-module-withings"** in the Custom Module Listings
4. Click **Install**, then **Enable**

This creates the `mod_withings_sync` database table for storing OAuth tokens
and sync state.

## Step 3: Register a Withings Developer Application

This is an IT administrator task — not performed by clinicians or the module author.

1. Go to [developer.withings.com](https://developer.withings.com)
2. Create a developer account (or log in)
3. Create a new application:
   - **Application name:** Your clinic/organization name
   - **Description:** Patient vitals import for OpenEMR
   - **Callback URL:** `https://<your-openemr-domain>/interface/modules/custom_modules/oe-module-withings/public/callback.php`
   - **Requested scopes:** `user.info`, `user.metrics`, `user.activity`
4. Note the **Client ID** and **Client Secret**

**Important:** The callback URL must exactly match your OpenEMR instance's
public address. If using a reverse proxy or non-standard port, use the
externally-reachable URL.

## Step 4: Configure the Module

1. In OpenEMR, go to **Admin > Config** (Globals)
2. Scroll to **Withings Health Data Integration**
3. Enter your **Withings Client ID** and **Withings Client Secret**
4. **Demo mode** — check this box to use Withings' demo environment (pre-populated
   test data, no real patient login required). Uncheck for production use with
   real patient devices.
5. **Enable Withings patient menu tab** — controls whether the "Withings" tab
   appears on the patient dashboard. Enabled by default.
6. Click **Save**

## Step 5: Patient Portal Setup (per patient)

Each patient who will link their Withings account needs:

1. Patient portal enabled globally: Admin > Config > Portal > `portal_onsite_two_enable = 1`
2. Per-patient setup (via SQL or the patient edit form):
   - `allow_patient_portal = 'YES'`
   - Valid email address
   - Portal password (bcrypt hashed in `patient_access_onsite` table)

## Step 6: Linking a Patient

1. Open a patient's chart
2. Click the **Withings** tab (in the patient menu)
3. Click **Connect to Withings**
4. The patient (or clinician acting on their behalf) authorizes access
5. On success, tokens are stored and sync is available

## Step 7: Syncing Data

**Manual sync:** Click the **Sync Now** button on the Withings patient tab.

**What happens during sync:**

1. Fetches new measurements from Withings API (incremental after first sync)
2. Converts units (kg → lb, °C → °F)
3. Inserts into `form_vitals` with deduplication via `external_id`
4. Creates FHIR `uuid_mapping` entries so data is immediately queryable via
   the FHIR R4 Observation API
5. Links vitals to a single "Withings import" encounter per patient

## Troubleshooting

**Module not appearing in installer:**

- Verify the directory exists inside the container:
  `docker exec <container> ls /var/www/localhost/htdocs/openemr/interface/modules/custom_modules/oe-module-withings/`
- If using Docker, confirm the volume mount is in your compose file and the
  container was fully recreated (stop → rm → up, not just restart)

**Sync returns no data:**

- Check that the patient's Withings account has measurement data
- In demo mode, data is pre-populated but uses old timestamps
- Check OpenEMR error log for API errors: Admin > Config > Logging

**FHIR API doesn't return synced vitals:**

- Verify `uuid_mapping` entries exist for the form_vitals rows
- The module generates these automatically during sync as of v1.0
- For data imported before this fix, run the demo_shift_data.py script
  or manually trigger `UuidMapping::createAllMissingResourceUuids()`
