<?php

/**
 * Withings sync trigger page.
 *
 * Shows sync status and a "Sync Now" button. On POST, triggers
 * measurement import and displays results.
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
use OpenEMR\Modules\Withings\WithingsSync;

$pid = $_SESSION['pid'] ?? null;
if (empty($pid)) {
    die(xlt("No patient selected."));
}

// Verify patient is linked
$tokens = WithingsApi::getTokensForPatient((int)$pid);
if ($tokens === null) {
    header("Location: connect.php");
    exit;
}

$syncResult = null;

// Handle POST: trigger sync
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CsrfUtils::verifyCsrfToken($_POST['csrf_token_form'] ?? '')) {
        CsrfUtils::csrfNotVerified();
    }

    $globalConfig = new GlobalConfig($GLOBALS);
    $sync = new WithingsSync($globalConfig);
    $syncResult = $sync->syncPatient((int)$pid);

    // Refresh token data (last_sync may have updated)
    $tokens = WithingsApi::getTokensForPatient((int)$pid);
}

?>
<!DOCTYPE html>
<html>
<head>
    <?php Header::setupHeader(); ?>
    <title><?php echo xlt("Withings Sync"); ?></title>
    <style>
        .sync-container {
            max-width: 600px;
            margin: 40px auto;
            padding: 20px;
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
            padding: 20px;
            border-radius: 8px;
            background-color: #f8f9fa;
            border: 1px solid #dee2e6;
        }
        .result-card {
            padding: 20px;
            border-radius: 8px;
            margin-top: 20px;
        }
        .result-success {
            background-color: #d4edda;
            border: 1px solid #c3e6cb;
        }
        .result-warning {
            background-color: #fff3cd;
            border: 1px solid #ffeeba;
        }
        .result-error {
            background-color: #f8d7da;
            border: 1px solid #f5c6cb;
        }
        .stat-row {
            display: flex;
            gap: 20px;
            margin-top: 12px;
        }
        .stat-item {
            text-align: center;
            flex: 1;
            padding: 10px;
            border-radius: 6px;
            background: rgba(255,255,255,0.7);
        }
        .stat-item .num {
            font-size: 28px;
            font-weight: bold;
        }
        .stat-item .label {
            font-size: 12px;
            text-transform: uppercase;
            color: #666;
        }
    </style>
</head>
<body>
    <div class="sync-container">
        <h2><?php echo xlt("Withings Data Sync"); ?></h2>

        <!-- Connection status -->
        <div class="status-card mb-3">
            <table class="table table-sm table-borderless mb-0">
                <tr>
                    <td><strong><?php echo xlt("Withings User ID"); ?></strong></td>
                    <td><?php echo text($tokens['withings_userid'] ?? ''); ?></td>
                </tr>
                <tr>
                    <td><strong><?php echo xlt("Last Sync"); ?></strong></td>
                    <td><?php echo text($tokens['last_sync'] ?? 'Never'); ?></td>
                </tr>
                <tr>
                    <td><strong><?php echo xlt("Token Expires"); ?></strong></td>
                    <td><?php echo text($tokens['token_expires'] ?? ''); ?></td>
                </tr>
            </table>
        </div>

        <?php if ($syncResult !== null): ?>
            <!-- Sync results -->
            <?php
            $hasErrors = $syncResult['errors'] > 0;
            $hasImports = $syncResult['imported'] > 0;
            $cardClass = $hasErrors ? 'result-error' : ($hasImports ? 'result-success' : 'result-warning');
            ?>
            <div class="result-card <?php echo $cardClass; ?>">
                <h5>
                    <?php if ($hasErrors): ?>
                        <i class="fa fa-exclamation-triangle"></i> <?php echo xlt("Sync completed with errors"); ?>
                    <?php elseif ($hasImports): ?>
                        <i class="fa fa-check-circle"></i> <?php echo xlt("Sync completed successfully"); ?>
                    <?php else: ?>
                        <i class="fa fa-info-circle"></i> <?php echo xlt("No new data to import"); ?>
                    <?php endif; ?>
                </h5>
                <div class="stat-row">
                    <div class="stat-item">
                        <div class="num text-success"><?php echo (int) $syncResult['imported']; ?></div>
                        <div class="label"><?php echo xlt("Imported"); ?></div>
                    </div>
                    <div class="stat-item">
                        <div class="num text-muted"><?php echo (int) $syncResult['skipped']; ?></div>
                        <div class="label"><?php echo xlt("Skipped"); ?></div>
                    </div>
                    <div class="stat-item">
                        <div class="num text-danger"><?php echo (int) $syncResult['errors']; ?></div>
                        <div class="label"><?php echo xlt("Errors"); ?></div>
                    </div>
                </div>
                <?php if (!empty($syncResult['messages'])): ?>
                    <ul class="mt-3 mb-0">
                        <?php foreach ($syncResult['messages'] as $msg): ?>
                            <li><?php echo text($msg); ?></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <!-- Sync button -->
        <div class="text-center mt-4">
            <form method="POST" action="">
                <input type="hidden" name="csrf_token_form" value="<?php echo attr(CsrfUtils::collectCsrfToken()); ?>">
                <button type="submit" class="btn btn-lg btn-withings">
                    <i class="fa fa-refresh"></i> <?php echo xlt("Sync Now"); ?>
                </button>
            </form>
        </div>

        <div class="text-center mt-3">
            <a href="connect.php" class="btn btn-sm btn-outline-secondary">
                <i class="fa fa-arrow-left"></i> <?php echo xlt("Back to Connection Status"); ?>
            </a>
        </div>
    </div>
</body>
</html>
