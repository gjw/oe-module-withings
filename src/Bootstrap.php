<?php

/**
 * Bootstrap for Withings Health Data Integration module.
 *
 * Subscribes to OpenEMR events to register global settings and
 * add a "Withings" tab to the patient dashboard menu.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 *
 * @author    AgentForge <https://github.com/gw/agentforge>
 * @copyright Copyright (c) 2026 AgentForge
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Modules\Withings;

use OpenEMR\Common\Logging\SystemLogger;
use OpenEMR\Core\Kernel;
use OpenEMR\Events\Globals\GlobalsInitializedEvent;
use OpenEMR\Menu\PatientMenuEvent;
use OpenEMR\Services\Globals\GlobalSetting;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

class Bootstrap
{
    const MODULE_INSTALLATION_PATH = "/interface/modules/custom_modules/";
    const MODULE_NAME = "oe-module-withings";

    /**
     * @var GlobalConfig
     */
    private $globalsConfig;

    /**
     * @var string
     */
    private $moduleDirectoryName;

    /**
     * @var SystemLogger
     */
    private $logger;

    /**
     * @param EventDispatcherInterface $eventDispatcher
     * @param ?Kernel $kernel
     */
    public function __construct(
        private readonly EventDispatcherInterface $eventDispatcher,
        ?Kernel $kernel = null
    ) {
        global $GLOBALS;

        $this->moduleDirectoryName = basename(dirname(__DIR__));
        $this->globalsConfig = new GlobalConfig($GLOBALS);
        $this->logger = new SystemLogger();
    }

    public function subscribeToEvents(): void
    {
        $this->addGlobalSettings();

        if ($this->globalsConfig->isConfigured()) {
            $this->registerPatientMenuItem();
        }
    }

    /**
     * @return GlobalConfig
     */
    public function getGlobalConfig(): GlobalConfig
    {
        return $this->globalsConfig;
    }

    public function addGlobalSettings(): void
    {
        $this->eventDispatcher->addListener(GlobalsInitializedEvent::EVENT_HANDLE, $this->addGlobalSettingsSection(...));
    }

    public function addGlobalSettingsSection(GlobalsInitializedEvent $event): void
    {
        global $GLOBALS;

        $service = $event->getGlobalsService();
        $section = xlt("Withings Health Data Integration");
        $service->createSection($section, 'Portal');

        $settings = $this->globalsConfig->getGlobalSettingSectionConfiguration();

        foreach ($settings as $key => $config) {
            $value = $GLOBALS[$key] ?? $config['default'];
            $service->appendToSection(
                $section,
                $key,
                new GlobalSetting(
                    xlt($config['title']),
                    $config['type'],
                    $value,
                    xlt($config['description']),
                    false
                )
            );
        }
    }

    public function registerPatientMenuItem(): void
    {
        if ($this->globalsConfig->getGlobalSetting(GlobalConfig::CONFIG_ENABLE_MENU)) {
            $this->eventDispatcher->addListener(PatientMenuEvent::MENU_UPDATE, $this->addPatientMenuItem(...));
        }
    }

    public function addPatientMenuItem(PatientMenuEvent $event): void
    {
        $menu = $event->getMenu();

        $menuItem = new \stdClass();
        $menuItem->label = xlt("Withings");
        $menuItem->url = $GLOBALS['webroot'] . "/interface/modules/custom_modules/oe-module-withings/public/connect.php";
        $menuItem->menu_id = "mod_withings";
        $menuItem->target = "mod";
        $menuItem->acl_req = [];
        $menuItem->global_req = [];

        $menu[] = $menuItem;
        $event->setMenu($menu);
    }

    private function getPublicPath(): string
    {
        return self::MODULE_INSTALLATION_PATH . ($this->moduleDirectoryName ?? '') . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR;
    }
}
