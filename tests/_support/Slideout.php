<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\Support;

use Craft;
use craft\base\NestedElementInterface;
use craft\elements\Entry;
use craft\elements\User;
use craft\helpers\ElementHelper;
use livehand\abtestcraft\helpers\OpenDraftForm;

/**
 * A block opened from its card, in the form of what it's in (see EntryForm)
 */
final class Slideout extends EntryForm
{
    /** What the block was in as it was opened: the page (or a block), or the draft of it */
    private int $openedIn;

    /** Whether that's still the page's own block, not a draft's own copy */
    private bool $isThePages;

    /** @var array<string, string> The plugin's own input in the form, as it was when that opened */
    private array $input = [];

    protected function __construct(
        private EntryForm $parent,
        private string $field,
        NestedElementInterface $card,
        User $user,
    ) {
        parent::__construct($card, $user);
        $this->openedIn = $parent->elementId;
        $this->isThePages = self::isThePages($card);
        $input = $card instanceof Entry ? OpenDraftForm::inputFor($card) : '';
        if (preg_match('/value="([^"]*)"/', $input, $match)) {
            $this->input = [OpenDraftForm::PARAM => html_entity_decode($match[1])];
        }
        // (someone who has typed in it before goes on with that, brought up to date as Craft does it)
        $draft = $card::find()->draftOf($card->id)->provisionalDrafts()->draftCreator($user->id)
            ->siteId($card->siteId)->status(null)->one();
        if ($draft) {
            if (ElementHelper::isOutdated($draft)) {
                Craft::$app->getElements()->mergeCanonicalChanges($draft);
            }
            [$this->elementId, $this->draftId] = [(int) $draft->id, (int) $draft->draftId];
            [$card->title, $card->enabled] = [$draft->title, $draft->enabled];
            $card->setEnabledForSite($draft->getEnabledForSite());
        }
    }

    public function save(array $fields = []): void
    {
        if ($this->isThePages) {
            if (!$this->hasDraft()) {
                $this->type(null);
            }
            $this->parent->touch($this->field);
            if ($this->parent->hasDraft()) {
                $this->send('save-nested-element-for-derivative', [
                    'newOwnerId' => $this->parent->elementId,
                ] + self::changed($fields));
                Clock::nextSecond();

                return;
            }
        }
        parent::save($fields);
    }

    /** (also a copy of the page's) */
    protected function openedId(): int
    {
        return (int) $this->entry->id;
    }

    protected function data(): array
    {
        return parent::data() + $this->input + ['fieldId' => $this->entry->fieldId, 'ownerId' => $this->openedIn];
    }

    /** (Craft's Cp::elementOwnerIsCanonical()) */
    private static function isThePages(NestedElementInterface $block): bool
    {
        while (($owner = $block->getPrimaryOwner()) !== null) {
            if (!$owner->getIsCanonical()) {
                return false;
            }
            if (!$owner instanceof NestedElementInterface) {
                break;
            }
            $block = $owner;
        }

        return true;
    }
}
