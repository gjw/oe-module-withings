<?php

/**
 * Withings API helper for OAuth and data retrieval.
 *
 * Handles HMAC-SHA256 request signing, token exchange, refresh, and
 * measurement fetching. Follows the DORN ConnectorApi pattern (curl,
 * error_log for diagnostics).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 *
 * @author    AgentForge <https://github.com/gw/agentforge>
 * @copyright Copyright (c) 2026 AgentForge
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Modules\Withings;

class WithingsApi
{
    private const AUTH_URL = 'https://account.withings.com/oauth2_user/authorize2';
    private const TOKEN_URL = 'https://wbsapi.withings.net/v2/oauth2';
    private const SIGNATURE_URL = 'https://wbsapi.withings.net/v2/signature';
    private const MEASURE_URL = 'https://wbsapi.withings.net/measure';

    private string $clientId;
    private string $clientSecret;
    private bool $demoMode;

    public function __construct(GlobalConfig $config)
    {
        $this->clientId = $config->getClientId() ?? '';
        $this->clientSecret = $config->getClientSecret() ?? '';
        $this->demoMode = $config->isDemoMode();
    }

    /**
     * Build the Withings OAuth authorization URL.
     */
    public function buildAuthUrl(string $redirectUri, string $state): string
    {
        $params = [
            'response_type' => 'code',
            'client_id' => $this->clientId,
            'scope' => 'user.info,user.metrics,user.activity',
            'redirect_uri' => $redirectUri,
            'state' => $state,
        ];
        if ($this->demoMode) {
            $params['mode'] = 'demo';
        }
        return self::AUTH_URL . '?' . http_build_query($params);
    }

    /**
     * Exchange an authorization code for access + refresh tokens.
     *
     * @return array{access_token: string, refresh_token: string, expires_in: int, userid: string}|null
     */
    public function exchangeCodeForTokens(string $code, string $redirectUri): ?array
    {
        $nonce = $this->getNonce();
        if ($nonce === null) {
            return null;
        }

        $params = [
            'action' => 'requesttoken',
            'client_id' => $this->clientId,
            'code' => $code,
            'grant_type' => 'authorization_code',
            'nonce' => $nonce,
            'redirect_uri' => $redirectUri,
            'signature' => $this->computeRequestSignature('requesttoken', $nonce),
        ];

        $response = $this->curlPost(self::TOKEN_URL, $params);
        if ($response === null || ($response->status ?? -1) !== 0) {
            error_log("Withings token exchange failed: " . json_encode($response));
            return null;
        }

        $body = $response->body;
        return [
            'access_token' => $body->access_token,
            'refresh_token' => $body->refresh_token,
            'expires_in' => $body->expires_in,
            'userid' => (string) $body->userid,
        ];
    }

    /**
     * Refresh an expired access token.
     *
     * @return array{access_token: string, refresh_token: string, expires_in: int, userid: string}|null
     */
    public function refreshAccessToken(string $refreshToken): ?array
    {
        $nonce = $this->getNonce();
        if ($nonce === null) {
            return null;
        }

        $params = [
            'action' => 'requesttoken',
            'client_id' => $this->clientId,
            'grant_type' => 'refresh_token',
            'nonce' => $nonce,
            'refresh_token' => $refreshToken,
            'signature' => $this->computeRequestSignature('requesttoken', $nonce),
        ];

        $response = $this->curlPost(self::TOKEN_URL, $params);
        if ($response === null || ($response->status ?? -1) !== 0) {
            error_log("Withings token refresh failed: " . json_encode($response));
            return null;
        }

        $body = $response->body;
        return [
            'access_token' => $body->access_token,
            'refresh_token' => $body->refresh_token,
            'expires_in' => $body->expires_in,
            'userid' => (string) $body->userid,
        ];
    }

    /**
     * Fetch measurements via getmeas. Returns raw JSON string for logging.
     */
    public function getMeasurements(string $accessToken, int $startdate, int $enddate): ?string
    {
        $params = [
            'action' => 'getmeas',
            'category' => '1',
            'startdate' => (string) $startdate,
            'enddate' => (string) $enddate,
        ];
        $headers = ['Authorization: Bearer ' . $accessToken];

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, self::MEASURE_URL);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($params));
        curl_setopt($ch, CURLOPT_HTTPHEADER, array_merge(['Content-Type: application/x-www-form-urlencoded'], $headers));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);

        $result = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($result === false) {
            error_log('Withings getmeas cURL error: ' . curl_error($ch));
            curl_close($ch);
            return null;
        }
        curl_close($ch);

        error_log("Withings getmeas HTTP {$httpCode}");
        return $result;
    }

    /**
     * Fetch measurements with decoded response for programmatic use.
     *
     * Uses lastupdate for incremental sync, or startdate/enddate for initial fetch.
     * Handles pagination (Withings 'more' + 'offset' pattern).
     *
     * @return object|null Decoded Withings response body, or null on error
     */
    public function getMeasurementsDecoded(string $accessToken, ?int $lastupdate = null): ?object
    {
        $params = [
            'action' => 'getmeas',
            'category' => '1',
        ];

        if ($lastupdate !== null) {
            $params['lastupdate'] = (string) $lastupdate;
        } else {
            // Initial fetch: use lastupdate=0 to get ALL historical data.
            // Demo accounts have old timestamps that fall outside any recent window.
            $params['lastupdate'] = '0';
        }

        $headers = ['Authorization: Bearer ' . $accessToken];
        $allGroups = [];

        do {
            $response = $this->curlPost(self::MEASURE_URL, $params, $headers);
            if ($response === null || ($response->status ?? -1) !== 0) {
                error_log("Withings getMeasurementsDecoded failed: " . json_encode($response));
                return null;
            }

            $body = $response->body;
            if (!empty($body->measuregrps)) {
                foreach ($body->measuregrps as $grp) {
                    $allGroups[] = $grp;
                }
            }

            $more = $body->more ?? 0;
            if ($more === 1) {
                $params['offset'] = $body->offset ?? 0;
            }
        } while ($more === 1);

        $body->measuregrps = $allGroups;
        return $body;
    }

    /**
     * Store OAuth tokens for a patient. Inserts or updates.
     */
    public static function storeTokens(int $pid, string $accessToken, string $refreshToken, int $expiresIn, string $withingsUserId): void
    {
        $expires = date('Y-m-d H:i:s', time() + $expiresIn);
        $existing = sqlQuery(
            "SELECT id FROM mod_withings_sync WHERE patient_pid = ?",
            [$pid]
        );
        if (!empty($existing['id'])) {
            sqlStatement(
                "UPDATE mod_withings_sync SET access_token = ?, refresh_token = ?, token_expires = ?, withings_userid = ? WHERE patient_pid = ?",
                [$accessToken, $refreshToken, $expires, $withingsUserId, $pid]
            );
        } else {
            sqlStatement(
                "INSERT INTO mod_withings_sync (patient_pid, access_token, refresh_token, token_expires, withings_userid) VALUES (?, ?, ?, ?, ?)",
                [$pid, $accessToken, $refreshToken, $expires, $withingsUserId]
            );
        }
    }

    /**
     * Look up token row for a patient.
     *
     * @return array{access_token: string, refresh_token: string, token_expires: string, withings_userid: string, last_sync: ?string}|null
     */
    public static function getTokensForPatient(int $pid): ?array
    {
        $row = sqlQuery(
            "SELECT access_token, refresh_token, token_expires, withings_userid, last_sync FROM mod_withings_sync WHERE patient_pid = ?",
            [$pid]
        );
        if (empty($row['access_token'])) {
            return null;
        }
        return $row;
    }

    /**
     * Compute HMAC-SHA256 signature for Withings API requests.
     * Format: HMAC-SHA256(action,client_id,nonce, client_secret)
     */
    private function computeRequestSignature(string $action, string $nonce): string
    {
        $data = implode(',', [$action, $this->clientId, $nonce]);
        return hash_hmac('sha256', $data, $this->clientSecret);
    }

    /**
     * Request a nonce from Withings (required for signed requests).
     */
    private function getNonce(): ?string
    {
        $action = 'getnonce';
        $timestamp = (string) time();
        // Getnonce signature uses fixed order: action,client_id,timestamp
        $sigData = implode(',', [$action, $this->clientId, $timestamp]);
        $signature = hash_hmac('sha256', $sigData, $this->clientSecret);

        $params = [
            'action' => $action,
            'client_id' => $this->clientId,
            'timestamp' => $timestamp,
            'signature' => $signature,
        ];

        $response = $this->curlPost(self::SIGNATURE_URL, $params);
        if ($response === null || ($response->status ?? -1) !== 0) {
            error_log("Withings getnonce failed: " . json_encode($response));
            return null;
        }
        return $response->body->nonce ?? null;
    }

    /**
     * Execute a curl POST and return decoded JSON.
     */
    private function curlPost(string $url, array $postFields, array $headers = []): ?object
    {
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postFields));
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);

        $result = curl_exec($ch);

        if ($result === false) {
            error_log('Withings cURL error: ' . curl_error($ch));
            curl_close($ch);
            return null;
        }
        curl_close($ch);

        $decoded = json_decode($result);
        if ($decoded === null) {
            error_log("Withings API: invalid JSON: " . substr($result, 0, 500));
            return null;
        }
        return $decoded;
    }
}
