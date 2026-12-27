<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\Support;

use craft\base\ElementInterface;
use craft\base\NestedElementInterface;
use craft\elements\Entry;
use craft\elements\User;

/**
 * A block that a form shows as it is, not as a card. What's inside it can be cards (see EntryForm)
 */
final class OpenBlock extends EntryForm
{
    private bool $isSent = false;

    protected function __construct(
        private EntryForm $form,
        private string $field,
        NestedElementInterface $block,
        User $user,
    ) {
        parent::__construct($block, $user);
    }

    /** The form is saved with the block in it, so the draft has its own copy of that from then on */
    protected function touch(string $field): void
    {
        if ($this->isSent || !$this->entry instanceof Entry) {
            return;
        }
        $this->isSent = true;
        $data = ['type' => $this->entry->getType()->handle, 'title' => $this->entry->title, 'enabled' => '1', 'fields' => [$field => '*']];
        $this->form->type(null, [$this->field => [
            'sortOrder' => array_values($this->form->blocks($this->field)),
            'entries' => ["uid:{$this->entry->uid}" => $data],
        ]]);
        $isThis = fn(ElementInterface $block) => $block->getCanonicalId() === $this->entry->getCanonicalId();
        $this->elementId = (int) current(array_filter($this->form->nested($this->field), $isThis))->id;
    }

    protected function hasDraft(): bool
    {
        return $this->form->hasDraft();
    }
}
