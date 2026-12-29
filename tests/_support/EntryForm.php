<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\Support;

use Craft;
use craft\base\ElementInterface;
use craft\base\NestedElementInterface;
use craft\controllers\ElementIndexesController;
use craft\controllers\ElementsController;
use craft\controllers\NestedElementsController;
use craft\elements\actions\Delete;
use craft\elements\Address;
use craft\elements\Entry;
use craft\elements\User;
use craft\events\DefineElementEditorHtmlEvent;
use craft\fields\Addresses;
use craft\helpers\Db;
use craft\helpers\ElementHelper;
use craft\web\Controller;
use livehand\abtestcraft\helpers\NestedElements;
use livehand\abtestcraft\helpers\OpenDraftForm;
use yii\base\Event;

/**
 * Craft's entry editor without a browser, for a page or a draft of it (a variant, say) with blocks shown as cards: it
 * asks of Craft's own controller what the editor's JavaScript asks of it, with the same data. Each request ends as a
 * real one does.
 */
class EntryForm
{
    /** The draft what's typed goes to: the variant, or someone's own, which Craft makes as they start typing */
    protected ?int $draftId = null;

    /** The page (or block), or that draft of it */
    public int $elementId;

    /** @var array<string, bool> Fields of cards that were changed in this form */
    private array $isTouched = [];

    /** Whether the draft is one of its own, not someone's unsaved changes */
    private bool $isSavedDraft = false;

    /** The entry type that was chosen in this form */
    private ?int $typeId = null;

    /** @var array<string, string> The plugin's own input in the form, as it was when that opened */
    private array $input = [];

    protected function __construct(protected ElementInterface $entry, protected User $user)
    {
        $this->elementId = (int) $entry->id;
    }

    public static function of(Entry $entry, User $user): self
    {
        $entry = self::broughtUpToDate($entry);
        $form = new self($entry, $user);
        $form->draftId = $entry->draftId === null ? null : (int) $entry->draftId;
        $form->isSavedDraft = $entry->draftId !== null && !$entry->isProvisionalDraft;

        return $form;
    }

    /** Craft merges the page into a draft that's older as its form opens */
    private static function broughtUpToDate(Entry $entry): Entry
    {
        $read = fn(): ?Entry => Entry::find()->draftId($entry->draftId)->provisionalDrafts(null)
            ->siteId($entry->siteId)->status(null)->one();
        $draft = $entry->draftId === null || $entry->getIsUnpublishedDraft() ? null : $read();
        if ($draft === null || !ElementHelper::isOutdated($draft)) {
            return $entry;
        }
        Craft::$app->getElements()->mergeCanonicalChanges($draft);
        RequestEnd::reach();

        return $read();
    }

    /** Preview's own form for a draft: the fields in the middle of the editor, without the sidebar */
    public static function ofPreview(Entry $draft, User $user): self
    {
        $form = self::of($draft, $user);
        $headers = Craft::$app->getRequest()->getHeaders();
        $headers->set('X-Craft-Container-Id', OpenDraftForm::PREVIEW_CONTAINER . '1');
        try {
            $event = new DefineElementEditorHtmlEvent(['element' => $draft, 'html' => '<div>Fields</div>', 'static' => false]);
            Event::trigger(ElementsController::class, ElementsController::EVENT_DEFINE_EDITOR_CONTENT, $event);
        } finally {
            $headers->remove('X-Craft-Container-Id');
        }
        $form->readInput($event->html);

        return $form;
    }

    protected function readInput(string $html): void
    {
        if (preg_match('/<input[^>]* name="' . OpenDraftForm::PARAM . '" value="([^"]*)"/', $html, $match)) {
            $this->input = [OpenDraftForm::PARAM => html_entity_decode($match[1])];
        }
    }

    /**
     * Type something, without saving it. Craft keeps it as a draft
     *
     * @param array<string, mixed> $fields
     */
    public function type(?string $title, array $fields = []): static
    {
        if ($title !== null) {
            $this->entry->title = $title;
        }
        $draft = $this->send('save-draft', self::changed($fields));
        if ($this->draftId === null) {
            $this->draftId = (int) $draft['draftId'];
            $this->elementId = (int) $draft['elementId'];
        }

        return $this;
    }

    /** Choose another entry type, without saving that */
    public function switchType(int $typeId): static
    {
        $this->typeId = $typeId;

        return $this->type(null);
    }

    /** Switch it off, without saving that */
    public function hide(): static
    {
        $this->entry->enabled = false;
        $this->entry->setEnabledForSite(false);

        return $this->type(null);
    }

    /**
     * The blocks the form shows as they are, not as cards
     *
     * @return array<string, string> By title: the UID it sends them with, which stays the same while it's open
     */
    public function blocks(string $field): array
    {
        return array_column($this->nested($field), 'uid', 'title');
    }

    /** @return string[] The titles of the blocks in a field, as the form shows them */
    public function shown(string $field): array
    {
        return array_map(fn(ElementInterface $block) => (string) $block->title, $this->nested($field));
    }

    /** Open the card of a block in a slideout */
    public function open(string $field, string $title): Slideout
    {
        return new Slideout($this, $field, $this->card($field, $title), $this->user);
    }

    /** A block that the form shows as it is */
    public function block(string $field, string $title): OpenBlock
    {
        return new OpenBlock($this, $field, $this->card($field, $title), $this->user);
    }

    /** "New entry" in a field of cards, with its own slideout, saved */
    public function add(string $field, string $type, string $title): static
    {
        $this->touch($field);
        $matrix = Craft::$app->getFields()->getFieldByHandle($field);
        $typeId = array_column($matrix->getEntryTypes(), 'id', 'handle')[$type];
        $of = ['fieldId' => $matrix->id, 'ownerId' => $this->elementId, 'typeId' => $typeId];
        $none = ['elementId' => null, 'draftId' => null, 'provisional' => null];
        $entry = $this->send('create', $none + $of + ['elementType' => Entry::class])['element'];
        $own = ['elementId' => $entry['id'], 'draftId' => $entry['draftId'], 'provisional' => null, 'fresh' => 1] + $of + [
            'title' => $title,
            'slug' => ElementHelper::generateSlug($title),
            'enabled' => '1',
            'enabledForSite' => [(int) $this->entry->siteId => '1'],
        ];
        $this->send('save-draft', $own + self::changed([]));
        $this->send('apply-draft', $own + self::changed([]));

        return $this->type(null);
    }

    /** Delete a card */
    public function remove(string $field, string $title): static
    {
        $this->touch($field);
        $card = $this->card($field, $title);
        // (Craft's `nested-elements/delete`)
        if ((int) $card->getPrimaryOwnerId() !== $this->elementId) {
            Db::delete('{{%elements_owners}}', ['elementId' => $card->id, 'ownerId' => $this->elementId]);
        } else {
            Craft::$app->getElements()->deleteElement($card);
        }

        return $this->type(null);
    }

    /** Delete a card in an editor that doesn't save the draft after that: Craft's own, up to 5.6.4 */
    public function takeOut(string $field, string $title): void
    {
        // (up to 5.9, whoever sees the cards is noted in their session)
        Craft::$app->getSession()->authorize("manageNestedElements::{$this->elementId}::{$field}");
        $this->send('delete', [
            'ownerElementType' => Entry::class,
            'ownerId' => $this->elementId,
            'ownerSiteId' => (int) $this->entry->siteId,
            'attribute' => $field,
            'elementId' => $this->card($field, $title)->id,
        ], new NestedElementsController('nested-elements', Craft::$app));
    }

    /** The same in a field that's shown as a list */
    public function takeOutOfList(string $field, string $title): void
    {
        $this->send('perform-action', [
            'elementType' => Entry::class,
            'context' => 'embedded-index',
            'source' => '__IMP__',
            'baseCriteria' => [
                'ownerId' => $this->elementId,
                'fieldId' => Craft::$app->getFields()->getFieldByHandle($field)->id,
                'siteId' => (int) $this->entry->siteId,
                'status' => null,
            ],
            'viewState' => ['mode' => 'cards', 'static' => false],
            'elementAction' => Delete::class,
            'elementIds' => [$this->card($field, $title)->id],
        ], new ElementIndexesController('element-indexes', Craft::$app));
    }

    /** Drag the cards into another order */
    public function sort(string $field, array $titles): static
    {
        $this->touch($field);
        foreach ($titles as $i => $title) {
            // (Craft's `nested-elements/reorder`)
            $row = ['elementId' => $this->card($field, $title)->id, 'ownerId' => $this->elementId];
            Db::update('{{%elements_owners}}', ['sortOrder' => $i + 1], $row, [], false);
        }

        return $this->type(null);
    }

    /** @param array<string, mixed> $fields What was typed last, and Craft hasn't kept as a draft yet */
    public function save(array $fields = []): void
    {
        $action = match (true) {
            $this->isSavedDraft => 'save-draft',
            $this->draftId === null => 'save',
            default => 'apply-draft',
        };
        $this->send($action, self::changed($fields));
        Clock::nextSecond();
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed> How the form sends them
     */
    protected static function changed(array $fields): array
    {
        return [
            'fields' => $fields,
            'modifiedDeltaNames' => array_map(fn(string $handle) => "fields[{$handle}]", array_keys($fields)),
        ];
    }

    /**
     * The first change in a field of cards: what's edited has a draft from then on, with the field among its changes.
     * (Not that of an entry in a text: which ones are in it is up to the text)
     */
    protected function touch(string $field): void
    {
        $isText = NestedElements::isText(Craft::$app->getFields()->getFieldByHandle($field));
        if (!isset($this->isTouched[$field]) && !$isText) {
            $this->isTouched[$field] = true;
            $this->type(null, [$field => '*']);
        }
    }

    /** The page a draft is of */
    protected function openedId(): int
    {
        return (int) $this->entry->getCanonicalId();
    }

    protected function hasDraft(): bool
    {
        return $this->draftId !== null;
    }

    /** @return array<string, mixed> What the form sends with every request */
    protected function data(): array
    {
        return array_filter([
            'elementId' => $this->openedId(),
            'draftId' => $this->draftId,
            'provisional' => $this->isSavedDraft ? null : 1,
            'typeId' => $this->typeId,
        ]) + $this->input;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    protected function send(string $action, array $params = [], ?Controller $controller = null): array
    {
        $siteId = (int) $this->entry->siteId;
        $request = Craft::$app->getRequest();
        $response = Craft::$app->getResponse();
        $before = [Craft::$app->getUser()->getIdentity(), Craft::$app->controller, $_SERVER['REQUEST_METHOD'] ?? null];
        $isCpRequest = $request->getIsCpRequest();
        // (which these ask for)
        $request->setIsCpRequest($isCpRequest || $controller !== null);
        // (Craft 5.9 has a CSRF token in its answers to the control panel, and looks at the cookies for it)
        $cookieKey = $request->cookieValidationKey;
        $request->cookieValidationKey = $cookieKey ?: 'abtestcraft-test-cookie-key';

        Craft::$app->getUser()->setIdentity($this->user);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $status = $this->entry->enabled && $this->entry->getEnabledForSite() ? '1' : '';
        $request->setBodyParams($params + $this->data() + [
            'siteId' => $siteId,
            'title' => $this->entry->title,
        ] + (count($this->entry->getSupportedSites()) > 1
            ? ['enabledForSite' => [$siteId => $status]]
            : ['enabled' => $status]));
        $request->getHeaders()->set('Accept', 'application/json');
        // (Yii keeps the Accept header it read first)
        $request->setAcceptableContentTypes(null);
        $response->setStatusCode(200);
        Craft::$app->controller = $controller ??= new ElementsController('elements', Craft::$app);
        $controller->enableCsrfValidation = false;
        try {
            $data = (array) $controller->runAction($action)?->data;
            RequestEnd::reach();
            if ($response->getStatusCode() !== 200) {
                throw new \RuntimeException("{$controller->id}/{$action}: " . json_encode($data));
            }

            return $data;
        } finally {
            [$identity, Craft::$app->controller, $method] = $before;
            $request->setIsCpRequest($isCpRequest);
            $request->cookieValidationKey = $cookieKey;
            Craft::$app->getUser()->setIdentity($identity);
            $request->setBodyParams([]);
            $request->getHeaders()->remove('Accept');
            $request->setAcceptableContentTypes(null);
            $response->setStatusCode(200);
            if ($method === null) {
                unset($_SERVER['REQUEST_METHOD']);
            } else {
                $_SERVER['REQUEST_METHOD'] = $method;
            }
        }
    }

    private function card(string $field, string $title): NestedElementInterface
    {
        $cards = $this->nested($field);
        foreach ($cards as $card) {
            if ($card->title === $title) {
                return $card;
            }
        }
        $titles = array_map(fn(ElementInterface $card) => $card->title, $cards);
        throw new \RuntimeException("No card '{$title}' in {$field}, only " . json_encode($titles));
    }

    /** @return NestedElementInterface[] Entries, or addresses */
    protected function nested(string $handle): array
    {
        $field = Craft::$app->getFields()->getFieldByHandle($handle);

        return ($field instanceof Addresses ? Address::find() : Entry::find())
            ->ownerId($this->elementId)
            ->fieldId($field->id)
            ->siteId($this->entry->siteId)
            ->status(null)
            ->all();
    }
}
