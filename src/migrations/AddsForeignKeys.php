<?php

declare(strict_types=1);

namespace livehand\abtestcraft\migrations;

use craft\helpers\Db;

/**
 * For updates that create a table: MySQL keeps each step of an update as it's made, so one that was killed after
 * creating a table, and then run again, has to finish it. It went by the table alone and reported the update as done,
 * with unique indexes and foreign keys missing (R20-P3). (For indexes Craft has `createIndexIfMissing()`.)
 */
trait AddsForeignKeys
{
    /**
     * @param string[] $columns
     */
    private function addForeignKeyIfMissing(string $table, array $columns, string $refTable, string $delete): void
    {
        if (Db::findForeignKey($table, $columns, $this->db) === null) {
            $this->addForeignKey(null, $table, $columns, $refTable, ['id'], $delete, 'CASCADE');
        }
    }
}
