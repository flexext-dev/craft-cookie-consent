<?php
declare(strict_types=1);

namespace flexext\cookieconsent\migrations;

use craft\db\Migration;

class Install extends Migration
{
    public const TABLE = '{{%flexext_cookie_consent_logs}}';

    public function safeUp(): bool
    {
        if (!$this->db->tableExists(self::TABLE)) {
            $this->createTable(self::TABLE, [
                'id'            => $this->primaryKey(),
                'consentHash'   => $this->string(64)->notNull(),
                'policyVersion' => $this->string(24)->notNull()->defaultValue('1.0'),
                'preferences'   => $this->boolean()->notNull()->defaultValue(false),
                'analytics'     => $this->boolean()->notNull()->defaultValue(false),
                'marketing'     => $this->boolean()->notNull()->defaultValue(false),
                'dateCreated'   => $this->dateTime()->notNull(),
                'dateUpdated'   => $this->dateTime()->notNull(),
                'uid'           => $this->uid(),
            ]);
            $this->createIndex(null, self::TABLE, ['dateCreated']);
            $this->createIndex(null, self::TABLE, ['policyVersion']);
        }
        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(self::TABLE);
        return true;
    }
}
