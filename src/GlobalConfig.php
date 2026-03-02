<?php

/**
 * Global configuration for Withings module.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 *
 * @author    AgentForge <https://github.com/gw/agentforge>
 * @copyright Copyright (c) 2026 AgentForge
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Modules\Withings;

use OpenEMR\Common\Crypto\CryptoGen;
use OpenEMR\Services\Globals\GlobalSetting;

class GlobalConfig
{
    public const CONFIG_OPTION_CLIENT_ID = 'oe_withings_client_id';
    public const CONFIG_OPTION_CLIENT_SECRET = 'oe_withings_client_secret';
    public const CONFIG_ENABLE_MENU = 'oe_withings_enable_menu';
    public const CONFIG_DEMO_MODE = 'oe_withings_demo_mode';

    /**
     * @var CryptoGen
     */
    private $cryptoGen;

    public function __construct(private array $globalsArray)
    {
        $this->cryptoGen = new CryptoGen();
    }

    /**
     * Returns true if all required settings have been configured.
     *
     * @return bool
     */
    public function isConfigured(): bool
    {
        $clientId = $this->getGlobalSetting(self::CONFIG_OPTION_CLIENT_ID);
        $clientSecret = $this->getGlobalSetting(self::CONFIG_OPTION_CLIENT_SECRET);
        return !empty($clientId) && !empty($clientSecret);
    }

    public function getClientId(): ?string
    {
        return $this->getGlobalSetting(self::CONFIG_OPTION_CLIENT_ID);
    }

    public function isDemoMode(): bool
    {
        return !empty($this->getGlobalSetting(self::CONFIG_DEMO_MODE));
    }

    public function getClientSecret(): ?string
    {
        $encryptedValue = $this->getGlobalSetting(self::CONFIG_OPTION_CLIENT_SECRET);
        if (empty($encryptedValue)) {
            return null;
        }
        return $this->cryptoGen->decryptStandard($encryptedValue);
    }

    public function getGlobalSetting(string $settingKey): mixed
    {
        return $this->globalsArray[$settingKey] ?? null;
    }

    /**
     * Returns the configuration schema for the module's global settings section.
     *
     * @return array<string, array{title: string, description: string, type: string, default: string}>
     */
    public function getGlobalSettingSectionConfiguration(): array
    {
        return [
            self::CONFIG_OPTION_CLIENT_ID => [
                'title' => 'Withings Client ID',
                'description' => 'OAuth2 Client ID from Withings Developer Portal',
                'type' => GlobalSetting::DATA_TYPE_TEXT,
                'default' => '',
            ],
            self::CONFIG_OPTION_CLIENT_SECRET => [
                'title' => 'Withings Client Secret',
                'description' => 'OAuth2 Client Secret from Withings Developer Portal',
                'type' => GlobalSetting::DATA_TYPE_ENCRYPTED,
                'default' => '',
            ],
            self::CONFIG_DEMO_MODE => [
                'title' => 'Demo mode',
                'description' => 'Use Withings demo environment (no real patient data, pre-populated test account)',
                'type' => GlobalSetting::DATA_TYPE_BOOL,
                'default' => '',
            ],
            self::CONFIG_ENABLE_MENU => [
                'title' => 'Enable Withings patient menu tab',
                'description' => 'Show the Withings tab on the patient dashboard (requires re-login)',
                'type' => GlobalSetting::DATA_TYPE_BOOL,
                'default' => '1',
            ],
        ];
    }
}
