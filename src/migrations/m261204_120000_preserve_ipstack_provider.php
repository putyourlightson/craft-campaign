<?php

namespace putyourlightson\campaign\migrations;

use Craft;
use craft\db\Migration;
use putyourlightson\campaign\Campaign;

class m261204_120000_preserve_ipstack_provider extends Migration
{
    public function safeUp(): bool
    {
        if (!Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            return true;
        }

        $projectConfig = Craft::$app->getProjectConfig();
        $providerPath = 'plugins.campaign.settings.geoIpProvider';
        $config = Craft::$app->getConfig()->getConfigFromFile('campaign');

        if (
            isset($config['geoIpProvider']) ||
            $projectConfig->get($providerPath) !== null ||
            $projectConfig->get($providerPath, true) !== null ||
            !Campaign::$plugin->settings->geoIp
        ) {
            return true;
        }

        $projectConfig->set($providerPath, 'ipstack', 'Preserve Campaign’s existing GeoIP provider');

        return true;
    }

    public function safeDown(): bool
    {
        echo self::class . " cannot be reverted.\n";

        return false;
    }
}
