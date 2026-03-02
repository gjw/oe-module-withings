<?php

/**
 * Withings Health Data Integration Module
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 *
 * @author    AgentForge <https://github.com/gw/agentforge>
 * @copyright Copyright (c) 2026 AgentForge
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Modules\Withings;

use OpenEMR\Core\OEGlobalsBag;

/**
 * @global OpenEMR\Core\ModulesClassLoader $classLoader
 */
$classLoader->registerNamespaceIfNotExists('OpenEMR\\Modules\\Withings\\', __DIR__ . DIRECTORY_SEPARATOR . 'src');

/**
 * @global EventDispatcherInterface $eventDispatcher Injected by the OpenEMR module loader;
 */
$bootstrap = new Bootstrap($eventDispatcher, OEGlobalsBag::getInstance()->getKernel());
$bootstrap->subscribeToEvents();
