<?php

namespace putyourlightson\campaign\migrations;

use craft\db\Migration;
use putyourlightson\campaign\records\CampaignTypeRecord;

class m261202_120000_add_campaign_type_settings extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        if (!$this->db->columnExists(CampaignTypeRecord::tableName(), 'enabledByDefault')) {
            $this->addColumn(CampaignTypeRecord::tableName(), 'enabledByDefault', $this->boolean()->defaultValue(true)->notNull());
        }

        if (!$this->db->columnExists(CampaignTypeRecord::tableName(), 'enableVersioning')) {
            $this->addColumn(CampaignTypeRecord::tableName(), 'enableVersioning', $this->boolean()->defaultValue(true)->notNull());
        }

        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
        echo self::class . " cannot be reverted.\n";

        return false;
    }
}
