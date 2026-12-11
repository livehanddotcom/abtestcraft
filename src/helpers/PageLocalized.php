<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

use craft\elements\db\ElementQueryInterface;
use craft\elements\ElementCollection;
use craft\elements\Entry;

/**
 * `entry.localized` for a variant shown in a page's place: the page's versions on its other sites. A collection
 * (Craft's own type for eager-loaded elements), which also takes the element query methods templates call on
 * `entry.localized` (`.siteId()`, `.site()`, `.exists()`, `.status()`, ...): those run on a query for the page's
 * other sites, so `entry.localized.siteId(2).one()` works as it does on the page (R14-A1).
 *
 * @extends ElementCollection<int, Entry>
 */
class PageLocalized extends ElementCollection
{
    private ?Entry $page = null;

    public static function of(Entry $page): self
    {
        // (an element query's results are elements, unless it was asked for arrays)
        $localized = new self(array_values(array_filter(
            $page->getLocalized()->all(),
            fn($element) => $element instanceof Entry,
        )));
        $localized->page = $page;

        return $localized;
    }

    /**
     * @param string $method
     * @param array<int, mixed> $parameters
     */
    public function __call($method, $parameters): mixed
    {
        if ($this->page !== null && !static::hasMacro($method)) {
            $query = $this->page->getLocalized();
            if ($query instanceof ElementQueryInterface && $query->hasMethod($method)) {
                return $query->$method(...$parameters);
            }
        }

        return parent::__call($method, $parameters);
    }
}
