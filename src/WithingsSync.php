<?php

/**
 * Withings measurement sync engine.
 *
 * Fetches measurements from Withings API, converts units, and writes
 * vitals into OpenEMR via direct SQL (following the CDA import pattern).
 * Deduplicates via form_vitals.external_id = 'w:<grpid>'.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 *
 * @author    AgentForge <https://github.com/gw/agentforge>
 * @copyright Copyright (c) 2026 AgentForge
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Modules\Withings;

use OpenEMR\Common\Uuid\UuidMapping;
use OpenEMR\Common\Uuid\UuidRegistry;

class WithingsSync
{
    // Withings measurement type IDs
    private const MEAS_WEIGHT = 1;
    private const MEAS_BPD = 9;
    private const MEAS_BPS = 10;
    private const MEAS_PULSE = 11;
    private const MEAS_TEMP = 12;
    private const MEAS_SPO2 = 54;

    private const KG_TO_LB = 2.20462;

    // FHIR vital-signs LOINC codes for uuid_mapping resource paths.
    // Matches FhirObservationVitalsService::COLUMN_MAPPINGS — each form_vitals
    // row gets one uuid_mapping entry per code so the FHIR layer can serve
    // individual Observation resources (including dataAbsentReason).
    private const VITALS_LOINC_CODES = [
        '85353-1', // Vital signs panel
        '9279-1',  // Respiratory rate
        '8867-4',  // Heart rate
        '2708-6',  // O2 sat (arterial blood)
        '59408-5', // O2 sat (pulse ox)
        '8310-5',  // Body temperature
        '8327-9',  // Temperature location
        '8302-2',  // Body height
        '9843-4',  // Head circumference
        '29463-7', // Body weight
        '39156-5', // BMI
        '85354-9', // Blood pressure (systolic + diastolic)
        '8289-1',  // Head circ percentile
        '59576-9', // BMI percentile
        '77606-2', // Weight-for-length percentile
    ];

    // Meastype IDs we care about
    private const SUPPORTED_TYPES = [
        self::MEAS_WEIGHT,
        self::MEAS_BPD,
        self::MEAS_BPS,
        self::MEAS_PULSE,
        self::MEAS_TEMP,
        self::MEAS_SPO2,
    ];

    private WithingsApi $api;
    private GlobalConfig $config;

    public function __construct(GlobalConfig $config)
    {
        $this->config = $config;
        $this->api = new WithingsApi($config);
    }

    /**
     * Sync Withings measurements for a patient into OpenEMR vitals.
     *
     * @return array{imported: int, skipped: int, errors: int, messages: string[]}
     */
    public function syncPatient(int $pid): array
    {
        $result = [
            'imported' => 0,
            'skipped' => 0,
            'errors' => 0,
            'messages' => [],
        ];

        // 1. Get stored tokens
        $tokens = WithingsApi::getTokensForPatient($pid);
        if ($tokens === null) {
            $result['errors']++;
            $result['messages'][] = 'Patient not linked to Withings.';
            return $result;
        }

        $accessToken = $tokens['access_token'];

        // 2. Refresh token if expired (or within 5-minute buffer)
        $expiresAt = strtotime($tokens['token_expires']);
        if ($expiresAt !== false && $expiresAt < time() + 300) {
            $refreshed = $this->api->refreshAccessToken($tokens['refresh_token']);
            if ($refreshed === null) {
                $result['errors']++;
                $result['messages'][] = 'Token refresh failed. Patient may need to re-authorize.';
                return $result;
            }
            WithingsApi::storeTokens(
                $pid,
                $refreshed['access_token'],
                $refreshed['refresh_token'],
                $refreshed['expires_in'],
                $refreshed['userid']
            );
            $accessToken = $refreshed['access_token'];
        }

        // 3. Fetch measurements (incremental if last_sync set)
        $lastupdate = null;
        if (!empty($tokens['last_sync'])) {
            $lastupdate = strtotime($tokens['last_sync']);
            if ($lastupdate === false) {
                $lastupdate = null;
            }
        }

        $body = $this->api->getMeasurementsDecoded($accessToken, $lastupdate);
        if ($body === null) {
            $result['errors']++;
            $result['messages'][] = 'Failed to fetch measurements from Withings API.';
            return $result;
        }

        $measuregrps = $body->measuregrps ?? [];
        if (empty($measuregrps)) {
            $result['messages'][] = 'No new measurements found.';
            $this->updateLastSync($pid);
            return $result;
        }

        // 4. Group measurements by day
        $dayGroups = $this->groupByDay($measuregrps);

        // 5. Import each day's measurements
        foreach ($dayGroups as $dateStr => $grps) {
            foreach ($grps as $grp) {
                $grpid = $grp->grpid ?? null;
                if ($grpid === null) {
                    continue;
                }

                $externalId = 'w:' . $grpid;

                // Dedup check
                $existing = sqlQuery(
                    "SELECT id FROM form_vitals WHERE external_id = ?",
                    [$externalId]
                );
                if (!empty($existing['id'])) {
                    $result['skipped']++;
                    continue;
                }

                // Parse measures from this group
                $vitals = $this->parseMeasures($grp->measures ?? []);
                if (empty($vitals)) {
                    continue;
                }

                // Find or create encounter for this day
                $encounterId = $this->findOrCreateEncounter($pid, $dateStr);
                if ($encounterId === null) {
                    $result['errors']++;
                    $result['messages'][] = "Failed to create encounter for {$dateStr}.";
                    continue;
                }

                // Insert vitals
                $ok = $this->insertVitals($pid, $encounterId, $dateStr, $vitals, $externalId);
                if ($ok) {
                    $result['imported']++;
                } else {
                    $result['errors']++;
                    $result['messages'][] = "Failed to insert vitals for grpid {$grpid}.";
                }
            }
        }

        // 6. Update last_sync
        $this->updateLastSync($pid);

        if ($result['imported'] > 0) {
            $result['messages'][] = "Imported {$result['imported']} measurement(s).";
        }
        if ($result['skipped'] > 0) {
            $result['messages'][] = "Skipped {$result['skipped']} duplicate(s).";
        }

        return $result;
    }

    /**
     * Group measurement groups by calendar day.
     *
     * @param array $measuregrps Array of Withings measurement group objects
     * @return array<string, array> Map of 'Y-m-d' => [grp objects]
     */
    private function groupByDay(array $measuregrps): array
    {
        $days = [];
        foreach ($measuregrps as $grp) {
            $ts = $grp->date ?? 0;
            $day = date('Y-m-d', $ts);
            $days[$day][] = $grp;
        }
        return $days;
    }

    /**
     * Parse Withings measures into OpenEMR vitals fields.
     *
     * Decodes value encoding (real_value = value * 10^unit) and converts units.
     *
     * @param array $measures Array of {type, value, unit} objects
     * @return array<string, string> OpenEMR vitals field => value
     */
    private function parseMeasures(array $measures): array
    {
        $vitals = [];
        foreach ($measures as $m) {
            $type = $m->type ?? null;
            $rawValue = $m->value ?? 0;
            $unitExp = $m->unit ?? 0;

            if (!in_array($type, self::SUPPORTED_TYPES, true)) {
                continue;
            }

            // Decode: real_value = value * 10^unit
            $realValue = $rawValue * pow(10, $unitExp);

            switch ($type) {
                case self::MEAS_BPS:
                    $vitals['bps'] = (string) round($realValue);
                    break;
                case self::MEAS_BPD:
                    $vitals['bpd'] = (string) round($realValue);
                    break;
                case self::MEAS_PULSE:
                    $vitals['pulse'] = (string) round($realValue);
                    break;
                case self::MEAS_WEIGHT:
                    // kg to lb
                    $vitals['weight'] = (string) round($realValue * self::KG_TO_LB, 1);
                    break;
                case self::MEAS_TEMP:
                    // Celsius to Fahrenheit
                    $vitals['temperature'] = (string) round($realValue * 9 / 5 + 32, 1);
                    break;
                case self::MEAS_SPO2:
                    $vitals['oxygen_saturation'] = (string) round($realValue);
                    break;
            }
        }
        return $vitals;
    }

    /**
     * Find or create a single Withings import encounter for this patient.
     *
     * Uses one encounter for ALL imports (not per-day) to avoid encounter spam.
     * Vitals still get their own form_vitals rows with correct dates.
     *
     * @return int|null Encounter number, or null on failure
     */
    private function findOrCreateEncounter(int $pid, string $dateStr): ?int
    {
        // Reuse a single Withings encounter for all imports
        $existing = sqlQuery(
            "SELECT encounter FROM form_encounter WHERE pid = ? AND reason = 'Withings import' LIMIT 1",
            [$pid]
        );
        if (!empty($existing['encounter'])) {
            return (int) $existing['encounter'];
        }

        // Generate new encounter number
        $maxRow = sqlQuery("SELECT MAX(encounter) + 1 AS next_enc FROM form_encounter");
        $encounterNum = (int) ($maxRow['next_enc'] ?? 1);
        if ($encounterNum < 1) {
            $encounterNum = 1;
        }

        // Get default facility
        $facRow = sqlQuery("SELECT id FROM facility ORDER BY id LIMIT 1");
        $facilityId = (int) ($facRow['id'] ?? 0);

        // Provider: use session user if available, else 0
        $providerId = (int) ($_SESSION['authUserID'] ?? 0);
        $userName = $_SESSION['authUser'] ?? 'withings-import';

        $dateTime = $dateStr . ' 00:00:00';

        // Insert encounter
        sqlStatement(
            "INSERT INTO form_encounter (date, reason, facility_id, pid, encounter, onset_date, provider_id, class_code, pc_catid) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [$dateTime, 'Withings import', $facilityId, $pid, $encounterNum, $dateTime, $providerId, 'AMB', 21]
        );

        // Link encounter in forms table (required for UI visibility)
        sqlStatement(
            "INSERT INTO forms (date, encounter, form_name, form_id, pid, user, groupname, authorized, deleted, formdir) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [$dateTime, $encounterNum, 'New Patient Encounter', $encounterNum, $pid, $userName, 'Default', 1, 0, 'newpatient']
        );

        return $encounterNum;
    }

    /**
     * Insert a vitals record into form_vitals and link it via forms table.
     */
    private function insertVitals(int $pid, int $encounter, string $dateStr, array $vitals, string $externalId): bool
    {
        $dateTime = $dateStr . ' 00:00:00';
        $userName = $_SESSION['authUser'] ?? 'withings-import';

        // Generate UUID for form_vitals
        $uuidRegistry = new UuidRegistry(['table_name' => 'form_vitals']);
        $uuid = $uuidRegistry->createUuid();

        // Build INSERT dynamically based on available vitals fields
        $columns = ['uuid', 'date', 'pid', 'note', 'activity', 'external_id'];
        $placeholders = ['?', '?', '?', '?', '?', '?'];
        $values = [$uuid, $dateTime, $pid, 'Imported from Withings', 1, $externalId];

        $allowedFields = ['bps', 'bpd', 'pulse', 'weight', 'temperature', 'oxygen_saturation'];
        foreach ($allowedFields as $field) {
            if (isset($vitals[$field])) {
                $columns[] = $field;
                $placeholders[] = '?';
                $values[] = $vitals[$field];
            }
        }

        $sql = "INSERT INTO form_vitals (" . implode(', ', $columns) . ") VALUES (" . implode(', ', $placeholders) . ")";

        try {
            $vitalsId = sqlInsert($sql, $values);
        } catch (\Exception $e) {
            error_log("Withings vitals insert failed: " . $e->getMessage());
            return false;
        }

        if (empty($vitalsId)) {
            return false;
        }

        // Generate FHIR uuid_mapping entries so Observations are immediately
        // queryable via the FHIR API. Without this, rows inserted via raw SQL
        // are invisible to FHIR until OpenEMR's lazy-init runs (which only
        // happens on certain admin/upgrade paths, not on normal API queries).
        UuidMapping::createMappingRecordForResourcePaths(
            $uuid,
            'Observation',
            'form_vitals',
            self::getVitalsResourcePaths()
        );

        // Link vitals form in forms table (required for UI/FHIR visibility)
        sqlStatement(
            "INSERT INTO forms (date, encounter, form_name, form_id, pid, user, groupname, authorized, deleted, formdir) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [$dateTime, $encounter, 'Vitals', $vitalsId, $pid, $userName, 'Default', 1, 0, 'vitals']
        );

        return true;
    }

    /**
     * Get FHIR resource_path strings for all vitals LOINC codes.
     *
     * Each path maps to one FHIR Observation resource. Format matches
     * FhirObservationVitalsService::COLUMN_MAPPINGS so the FHIR layer
     * recognizes the uuid_mapping entries.
     *
     * @return string[]
     */
    private static function getVitalsResourcePaths(): array
    {
        static $paths = null;
        if ($paths === null) {
            $paths = [];
            foreach (self::VITALS_LOINC_CODES as $code) {
                $paths[] = 'category=vital-signs&code=' . $code;
            }
        }
        return $paths;
    }

    /**
     * Update last_sync timestamp for this patient.
     */
    private function updateLastSync(int $pid): void
    {
        sqlStatement(
            "UPDATE mod_withings_sync SET last_sync = NOW() WHERE patient_pid = ?",
            [$pid]
        );
    }
}
