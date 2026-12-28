<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

use craft\elements\db\EntryQuery;

/**
 * Looks up a variant's draft by its draft ID. For such a query Craft's cache tags say that any entry could be in it, so
 * what's kept with them (a ready page) would go whenever someone saves another entry, or a draft of one. This one says
 * nothing: a page with the draft on it has the draft's own tag.
 */
final class DraftQuery extends EntryQuery
{
    public function getCacheTags(): array
    {
        return ['element', "element::$this->elementType"];
    }
}
