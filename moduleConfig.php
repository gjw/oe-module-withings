<?php

/**
 * Module configuration for Withings Health Data Integration.
 *
 * @package   OpenEMR Modules
 * @link      https://www.open-emr.org
 *
 * @author    AgentForge <https://github.com/gw/agentforge>
 * @copyright Copyright (c) 2026 AgentForge
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

return [
    'name' => 'Withings Health Data Integration',
    'description' => 'Imports patient health data (vitals, weight, blood pressure, sleep) from Withings connected devices into OpenEMR via OAuth2 patient linking.',
    'version' => '1.0.0',
    'author' => 'AgentForge',
    'license' => 'GPL-3.0',
    'acl_category' => 'admin',
    'acl_section' => 'users',

    'require' => [
        'openemr' => '>=7.0.0',
    ],

    'tables' => [
        'mod_withings_sync',
    ],
];
