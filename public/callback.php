<?php

/**
 * Withings OAuth2 callback handler.
 *
 * Receives the authorization code from Withings, exchanges it for tokens,
 * stores tokens in mod_withings_sync, and calls getmeas to log raw data.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 *
 * @author    AgentForge <https://github.com/gw/agentforge>
 * @copyright Copyright (c) 2026 AgentForge
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// OAuth callback from external redirect — skip OpenEMR auth check.
// Security is handled via state parameter verification below.
$ignoreAuth = true;
if (empty($_GET['site'])) {
    $_GET['site'] = 'default';
}
require_once "../../../../globals.php";

use OpenEMR\Core\Header;
use OpenEMR\Modules\Withings\GlobalConfig;
use OpenEMR\Modules\Withings\WithingsApi;
use OpenEMR\Modules\Withings\WithingsSync;

// --- 1. Validate state parameter (HMAC-signed, session-independent) ---
$stateParam = $_GET['state'] ?? '';
$stateOuter = json_decode(base64_decode($stateParam), true);
if (empty($stateOuter['p']) || empty($stateOuter['s'])) {
    error_log("Withings callback: malformed state");
    die("OAuth state verification failed. Please try again.");
}

$globalConfig = new GlobalConfig($GLOBALS);
$clientSecret = $globalConfig->getClientSecret() ?? '';
$expectedSig = hash_hmac('sha256', $stateOuter['p'], $clientSecret);
if (!hash_equals($expectedSig, $stateOuter['s'])) {
    error_log("Withings callback: HMAC mismatch");
    die("OAuth state verification failed. Please try again.");
}

$stateData = json_decode($stateOuter['p'], true);
$pid = $stateData['pid'] ?? null;
$stateTs = $stateData['ts'] ?? 0;
if (empty($pid)) {
    die("Invalid OAuth state: missing patient ID.");
}
if (time() - $stateTs > 300) {
    die("OAuth state expired. Please try again.");
}

// --- 2. Check for error response from Withings ---
if (!empty($_GET['error'])) {
    $errorDesc = $_GET['error_description'] ?? $_GET['error'];
    error_log("Withings OAuth error: " . $errorDesc);
    ?>
    <!DOCTYPE html>
    <html>
    <head>
        <?php Header::setupHeader(); ?>
        <title><?php echo xlt("Withings Connection Failed"); ?></title>
    </head>
    <body>
        <div class="container" style="max-width:600px; margin:40px auto; text-align:center;">
            <div class="alert alert-danger">
                <h4><i class="fa fa-times-circle"></i> <?php echo xlt("Withings Authorization Failed"); ?></h4>
                <p><?php echo text($errorDesc); ?></p>
            </div>
            <a href="connect.php" class="btn btn-primary">
                <?php echo xlt("Try Again"); ?>
            </a>
        </div>
    </body>
    </html>
    <?php
    exit;
}

// --- 3. Get the authorization code ---
$code = $_GET['code'] ?? '';
if (empty($code)) {
    die(xlt("No authorization code received from Withings."));
}

// --- 4. Exchange code for tokens ---
$api = new WithingsApi($globalConfig);

$callbackPath = '/interface/modules/custom_modules/oe-module-withings/public/callback.php';
$scheme = $_SERVER['REQUEST_SCHEME'] ?? 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$redirectUri = $scheme . '://' . $host . rtrim($GLOBALS['webroot'], '/') . $callbackPath;

$tokenData = $api->exchangeCodeForTokens($code, $redirectUri);

if ($tokenData === null) {
    error_log("Withings callback: token exchange failed for pid={$pid}");
    ?>
    <!DOCTYPE html>
    <html>
    <head>
        <?php Header::setupHeader(); ?>
        <title><?php echo xlt("Withings Connection Failed"); ?></title>
    </head>
    <body>
        <div class="container" style="max-width:600px; margin:40px auto; text-align:center;">
            <div class="alert alert-danger">
                <h4><i class="fa fa-times-circle"></i> <?php echo xlt("Token Exchange Failed"); ?></h4>
                <p><?php echo xlt("Could not exchange the authorization code for tokens. The code may have expired (valid only 30 seconds). Please try again."); ?></p>
            </div>
            <a href="connect.php" class="btn btn-primary">
                <?php echo xlt("Try Again"); ?>
            </a>
        </div>
    </body>
    </html>
    <?php
    exit;
}

// --- 5. Store tokens ---
WithingsApi::storeTokens(
    (int) $pid,
    $tokenData['access_token'],
    $tokenData['refresh_token'],
    $tokenData['expires_in'],
    $tokenData['userid']
);

error_log("Withings: tokens stored for pid={$pid}, withings_userid={$tokenData['userid']}");

// --- 6. Run initial sync (import measurements into OpenEMR vitals) ---
$sync = new WithingsSync($globalConfig);
$syncResult = $sync->syncPatient((int)$pid);
error_log("Withings initial sync for pid={$pid}: " . json_encode($syncResult));

// --- 7. Show success page (can't redirect to connect.php — auth context lost) ---
?>
<!DOCTYPE html>
<html>
<head>
    <title>Withings Connected</title>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
        .container { max-width: 600px; margin: 60px auto; text-align: center; }
        .alert-success { background: #d4edda; border: 1px solid #c3e6cb; border-radius: 8px; padding: 24px; }
        .alert-success h4 { color: #155724; margin: 0 0 8px; }
        .alert-success p { color: #155724; margin: 4px 0; }
        .btn { display: inline-block; margin-top: 20px; padding: 10px 24px; background: #007bff; color: white; text-decoration: none; border-radius: 4px; }
    </style>
</head>
<body>
    <div class="container">
        <div class="alert-success">
            <h4>Withings Account Connected</h4>
            <p>Withings User ID: <?php echo htmlspecialchars($tokenData['userid']); ?></p>
            <p>Tokens stored for patient PID <?php echo (int) $pid; ?>.</p>
            <?php if (!empty($syncResult)): ?>
                <hr style="border-color: #c3e6cb;">
                <p><strong>Initial Sync:</strong>
                    <?php echo (int)$syncResult['imported']; ?> imported,
                    <?php echo (int)$syncResult['skipped']; ?> skipped,
                    <?php echo (int)$syncResult['errors']; ?> errors
                </p>
            <?php endif; ?>
        </div>
        <a href="<?php echo htmlspecialchars($GLOBALS['webroot']); ?>/interface/login_screen.php?site=default" class="btn">
            Return to OpenEMR
        </a>
    </div>
</body>
</html>
<?php
exit;
