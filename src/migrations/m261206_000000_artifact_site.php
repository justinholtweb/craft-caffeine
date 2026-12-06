<?php

namespace justinholtweb\caffeine\migrations;

use craft\db\Migration;

/**
 * Records which site each artifact version was compiled for, for indexes that publish one
 * artifact per site.
 *
 * Existing rows are left null, which is what an artifact holding every site's records is, so
 * nothing already published changes meaning.
 */
class m261206_000000_artifact_site extends Migration
{
    public function safeUp(): bool
    {
        if (!$this->db->columnExists(Install::TABLE_ARTIFACTS, 'siteId')) {
            $this->addColumn(Install::TABLE_ARTIFACTS, 'siteId', $this->integer()->after('indexUid'));
            $this->createIndex(null, Install::TABLE_ARTIFACTS, ['indexUid', 'siteId', 'status']);
        }

        return true;
    }

    public function safeDown(): bool
    {
        if ($this->db->columnExists(Install::TABLE_ARTIFACTS, 'siteId')) {
            $this->dropIndexIfExists(Install::TABLE_ARTIFACTS, ['indexUid', 'siteId', 'status']);
            $this->dropColumn(Install::TABLE_ARTIFACTS, 'siteId');
        }

        return true;
    }
}
