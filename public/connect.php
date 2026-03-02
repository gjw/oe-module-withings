<?php

/**
 * Withings patient connection page (dual-duty).
 *
 * Shows "Connect Withings Account" button when unlinked, or connection
 * status when linked. Handles POST to initiate OAuth redirect.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 *
 * @author    AgentForge <https://github.com/gw/agentforge>
 * @copyright Copyright (c) 2026 AgentForge
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once "../../../../globals.php";

use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Core\Header;
use OpenEMR\Modules\Withings\GlobalConfig;
use OpenEMR\Modules\Withings\WithingsApi;

$pid = $_SESSION['pid'] ?? null;
if (empty($pid)) {
    die(xlt("No patient selected."));
}

$globalConfig = new GlobalConfig($GLOBALS);
$isConfigured = $globalConfig->isConfigured();

$tokens = null;
$isLinked = false;
if ($isConfigured) {
    $tokens = WithingsApi::getTokensForPatient((int)$pid);
    $isLinked = ($tokens !== null);
}

// Build the redirect URI (same construction used in callback.php)
$callbackPath = '/interface/modules/custom_modules/oe-module-withings/public/callback.php';
$scheme = $_SERVER['REQUEST_SCHEME'] ?? 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$redirectUri = $scheme . '://' . $host . rtrim($GLOBALS['webroot'], '/') . $callbackPath;

// Handle POST: initiate OAuth redirect
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $isConfigured && !$isLinked) {
    if (!CsrfUtils::verifyCsrfToken($_POST['csrf_token_form'] ?? '')) {
        CsrfUtils::csrfNotVerified();
    }

    // HMAC-signed state — session-independent, survives external OAuth redirect
    $clientSecret = $globalConfig->getClientSecret() ?? '';
    $payload = json_encode(['pid' => (int) $pid, 'ts' => time()]);
    $sig = hash_hmac('sha256', $payload, $clientSecret);
    $state = base64_encode(json_encode(['p' => $payload, 's' => $sig]));

    $api = new WithingsApi($globalConfig);
    $authUrl = $api->buildAuthUrl($redirectUri, $state);
    header("Location: " . $authUrl);
    exit;
}

// Check for success message from callback
$success = $_GET['success'] ?? null;

?>
<!DOCTYPE html>
<html>
<head>
    <?php Header::setupHeader(); ?>
    <title><?php echo xlt("Withings Health Data"); ?></title>
    <style>
        .withings-container {
            max-width: 600px;
            margin: 40px auto;
            text-align: center;
            padding: 20px;
        }
        .withings-container h2 {
            margin-bottom: 20px;
        }
        .withings-container p {
            margin-bottom: 30px;
            color: #666;
        }
        .btn-withings {
            background-color: #00b0a0;
            border-color: #00b0a0;
            color: white;
            padding: 12px 32px;
            font-size: 16px;
        }
        .btn-withings:hover {
            background-color: #009688;
            border-color: #009688;
            color: white;
        }
        .status-card {
            margin-top: 30px;
            padding: 20px;
            border-radius: 8px;
            background-color: #f8f9fa;
            border: 1px solid #dee2e6;
            text-align: left;
        }
        .status-connected {
            background-color: #d4edda;
            border-color: #c3e6cb;
        }
    </style>
</head>
<body>
    <div class="withings-container">
        <h2><?php echo xlt("Withings Health Data"); ?></h2>

        <?php if ($success): ?>
            <div class="alert alert-success">
                <i class="fa fa-check-circle"></i>
                <?php echo xlt("Withings account connected successfully."); ?>
            </div>
        <?php endif; ?>

        <?php if (!$isConfigured): ?>
            <!-- Not configured state -->
            <p><?php echo xlt("Connect this patient's Withings account to automatically import health data such as weight, blood pressure, heart rate, and sleep metrics."); ?></p>
            <div class="status-card">
                <p class="mb-0">
                    <i class="fa fa-info-circle text-info"></i>
                    <?php echo xlt("Withings OAuth integration is not yet configured. This feature will be available once the Withings API credentials are set up in Admin > Globals > Withings Health Data Integration."); ?>
                </p>
            </div>

        <?php elseif ($isLinked): ?>
            <!-- Connected state -->
            <div class="status-card status-connected">
                <h5><i class="fa fa-check-circle text-success"></i> <?php echo xlt("Withings Account Connected"); ?></h5>
                <table class="table table-sm table-borderless mt-3 mb-0">
                    <tr>
                        <td><strong><?php echo xlt("Withings User ID"); ?></strong></td>
                        <td><?php echo text($tokens['withings_userid']); ?></td>
                    </tr>
                    <tr>
                        <td><strong><?php echo xlt("Token Expires"); ?></strong></td>
                        <td><?php echo text($tokens['token_expires']); ?></td>
                    </tr>
                    <tr>
                        <td><strong><?php echo xlt("Last Sync"); ?></strong></td>
                        <td><?php echo text($tokens['last_sync'] ?? 'Never'); ?></td>
                    </tr>
                </table>
            </div>
            <div class="text-center mt-3">
                <a href="sync.php" class="btn btn-lg btn-withings">
                    <i class="fa fa-refresh"></i> <?php echo xlt("Sync Now"); ?>
                </a>
            </div>

        <?php else: ?>
            <!-- Not linked state -->
            <p><?php echo xlt("Connect this patient's Withings account to automatically import health data such as weight, blood pressure, heart rate, and sleep metrics."); ?></p>
            <form method="POST" action="" target="_top">
                <input type="hidden" name="csrf_token_form" value="<?php echo attr(CsrfUtils::collectCsrfToken()); ?>">
                <button type="submit" class="btn btn-lg btn-withings">
                    <i class="fa fa-link"></i> <?php echo xlt("Connect Withings Account"); ?>
                </button>
            </form>
            <div class="status-card mt-4">
                <p class="mb-0">
                    <i class="fa fa-info-circle text-muted"></i>
                    <?php echo xlt("Clicking Connect will redirect you to Withings to authorize access to this patient's health data. Demo mode is enabled for development."); ?>
                </p>
            </div>
        <?php endif; ?>
    </div>
</body>
</html>
