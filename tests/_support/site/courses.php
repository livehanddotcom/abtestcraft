<?php

/**
 * A plugin's own elements, as events or forms are: entries here, with a table about them that its query joins
 */

declare(strict_types=1);

use craft\elements\db\EntryQuery;
use craft\elements\Entry;

final class CourseQuery extends EntryQuery
{
    protected function beforePrepare(): bool
    {
        $this->joinElementTable('opening_hours');

        return parent::beforePrepare();
    }
}

Craft::$app->params['courses'] = new CourseQuery(Entry::class);
