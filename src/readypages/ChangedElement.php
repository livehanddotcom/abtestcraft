<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\base\NestedElementInterface;
use craft\elements\User;
use craft\events\InvalidateElementCachesEvent;
use livehand\abtestcraft\helpers\ShoppingCart;

/**
 * An element that Craft told its cache of, and what else is another one because of it. (Before Craft 5.2 it doesn't say
 * which element it was.)
 */
final class ChangedElement
{
    /** Whether it's a draft or in one, or in a revision: no list shows visitors those */
    public readonly bool $isDraft;
    public readonly bool $isRevision;

    /** Whether it's a visitor's order or cart, or in one, as its addresses are */
    public readonly bool $isOrder;

    /** Whether it's as it was, and there are only more or fewer of it (OtherTables::IN_STOCK) */
    private readonly bool $isOfStock;

    private readonly ?ElementInterface $element;

    /** @var ElementInterface[] What it's in, from the inside out */
    private readonly array $owners;

    public function __construct(InvalidateElementCachesEvent $event)
    {
        $this->element = $event->element ?? null;
        $this->owners = self::ownersOf($this->element);
        $this->isDraft = preg_grep('/::drafts$/', $event->tags) !== [];
        $this->isRevision = preg_grep('/::revisions$/', $event->tags) !== [];
        $kinds = array_map(static fn(ElementInterface $owner): string => self::anyLike($owner), $this->owners);
        $this->isOrder = in_array(ShoppingCart::TAG, [...$event->tags, ...$kinds], true);
        $this->isOfStock = Sender::isOfStock();
    }

    /** The draft it is or is in. Null when that can't be told. */
    public function draftId(): ?int
    {
        $root = $this->owners === [] ? $this->element : $this->owners[count($this->owners) - 1];

        return $this->isDraft ? $root->draftId ?? null : null;
    }

    /**
     * What Craft doesn't tell of: lists that go by other elements than those in them (OtherTables::ANOTHER), and
     * whatever this one is in. (That was changed just now too, as Craft writes down from 5.12 on. A list with the last
     * changed first is in another order.)
     *
     * @return string[] Cache tags
     */
    public function alsoChanged(): array
    {
        if ($this->isDraft || $this->isRevision || $this->isOrder || $this->isOfStock) {
            return [];
        }
        $tags = $this->isSentIn() ? [] : OtherTables::tags([OtherTables::ANOTHER]);
        foreach ($this->owners as $owner) {
            // (They can be given without the first part)
            $lists = array_map(
                static fn(string $tag): string => str_starts_with($tag, 'element::')
                    ? $tag
                    : 'element::' . $owner::class . "::$tag",
                $owner->getCacheTags(),
            );
            array_push($tags, "element::$owner->id", self::anyLike($owner), ...$lists);
        }

        return array_values(array_unique($tags));
    }

    /** Whether a visitor made it just now, by registering or with a form: nothing can go by it yet */
    private function isSentIn(): bool
    {
        $element = $this->element;

        return $element instanceof Element
            && $element->firstSave
            && $this->owners === []
            && ($element instanceof User || !str_starts_with($element::class, 'craft\\elements\\'))
            && Craft::$app->getRequest()->getIsSiteRequest();
    }

    /** Craft's cache tag for any element of its kind */
    private static function anyLike(ElementInterface $element): string
    {
        return 'element::' . $element::class . '::*';
    }

    /** @return ElementInterface[] */
    private static function ownersOf(?ElementInterface $element): array
    {
        $owners = [];
        try {
            while ($element instanceof NestedElementInterface && ($element = $element->getOwner()) !== null) {
                $owners[] = $element;
            }
        } catch (\Throwable) {
            // (One is gone)
        }

        return $owners;
    }
}
