<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\Support;

use craft\db\Migration;
use craft\db\Table;

/**
 * A site's own migration: it gives an entry another title in the database, as developers do when there's much to change
 */
final class ContentMigration extends Migration
{
    public function __construct(private readonly int $entryId, private readonly string $title)
    {
        parent::__construct();
    }

    public function safeUp(): bool
    {
        $this->update(Table::ELEMENTS_SITES, ['title' => $this->title], ['elementId' => $this->entryId]);

        return true;
    }
}
