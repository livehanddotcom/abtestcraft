<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

use Craft;
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\behaviors\DraftBehavior;
use craft\controllers\ElementsController;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\events\DefineElementEditorHtmlEvent;
use craft\fields\Matrix;
use craft\helpers\DateTimeHelper;
use craft\helpers\ElementHelper;
use craft\helpers\Html;
use craft\helpers\StringHelper;
use craft\web\Request;
use livehand\abtestcraft\ABTestCraft;
use yii\base\ActionEvent;
use yii\base\Controller;
use yii\base\Event;

/**
 * A variant draft that's open in the entry editor while its page changes.
 *
 * The page's change is merged into the draft at once, but the open form still has the title, slug, status, entry type,
 * parent, authors and dates from before, and Craft posts those with every autosave, changed or not (custom fields are
 * posted only when edited). They were saved as the variant's own changes, and publishing the variant put the page's
 * old title, address or status back (R20-V1). A plain Craft draft doesn't have this: it's only merged when opened.
 *
 * So the form carries what it had when it opened. A posted value that's still that one, where the draft has a newer
 * one that came from the page, is left out of the post.
 *
 * A Matrix field's blocks are posted as one list once any block is added, removed or moved. A block the page got after
 * the form opened isn't in it, so Craft took it out of the variant, and publishing the variant then deleted it from the
 * page (R22-R-1). It's put back into the list. Neo's fields do the same.
 *
 * Each block that's edited is posted with its title, slug and status too, changed or not. Those are treated like the
 * entry's own: a block someone disabled on the page was switched back on by the open form (R23-E-F1).
 *
 * Opening Preview posts every CKEditor field that has entries in it, as the editor takes the cards' HTML out of it.
 * Craft took the same text for a change of the variant's: the page's later edits of that field no longer reached it,
 * and publishing it put the page's old text back (R25-E-F1). Text that's the same as before is left out of the post.
 *
 * All of this goes for the slideout of a block in a variant too, but for the texts (it has no Preview): the first thing
 * typed in it makes a draft of the block as it is by then, and the block's old title, status and list of blocks were
 * saved in that as the variant's changes (R44-O-3).
 */
final class OpenDraftForm
{
    public const PARAM = 'abtestcraftOpened';

    /** How Craft's script names Preview's form, before a number */
    public const PREVIEW_CONTAINER = 'lp-editor-';

    private const BLOCKS = 'blocks';
    private const BLOCK_ATTRIBUTES = ['title', 'slug', 'enabled'];
    private const BLOCK_KEYS = ['type', 'fields', 'siteId', 'collapsed', ...self::BLOCK_ATTRIBUTES];
    private const TEXTS = 'texts';

    /** CKEditor's and Redactor's, and the tag CKEditor has for an entry in its text */
    private const HTML_FIELD = 'craft\\htmlfield\\HtmlField';
    private const ENTRY_TAG = '<craft-entry';

    /** Craft 5.8 and up */
    private const CONTENT_BLOCK = 'craft\\fields\\ContentBlock';
    private const CONTENT_BLOCKS = '{{%contentblocks}}';

    private const ATTRIBUTES = [
        'title', 'slug', 'typeId', 'parentId', 'authorIds', 'enabledForSite', 'postDate', 'expiryDate',
    ];

    public static function registerEvents(): void
    {
        // Before the controller reads the post
        Event::on(ElementsController::class, Controller::EVENT_BEFORE_ACTION, static function (ActionEvent $event) {
            FailOpen::run('Keeping the page\'s newer values in an open variant draft', static function () {
                $request = Craft::$app->getRequest();
                if ($request instanceof Request && $request->getIsPost()) {
                    self::dropStaleValues($request);
                }
            });
        });
        // Preview has a form of its own: the fields in the middle of the editor, without the sidebar where the input is
        // otherwise. So what the page got while a variant's Preview was open was undone (R47-C-5)
        Event::on(
            ElementsController::class,
            ElementsController::EVENT_DEFINE_EDITOR_CONTENT,
            static function (DefineElementEditorHtmlEvent $event) {
                $entry = $event->element;
                if ($entry instanceof Entry && self::isPreview()) {
                    FailOpen::run('Noting what Preview opened with', static function () use ($event, $entry) {
                        $event->html .= self::inputFor($entry);
                    });
                }
            }
        );
    }

    /** Whether Craft's script asks for Preview's form. (In the first versions of Craft 5, that's the editor's) */
    private static function isPreview(): bool
    {
        $container = Craft::$app->getRequest()->getHeaders()->get('X-Craft-Container-Id');

        return is_string($container) && str_starts_with($container, self::PREVIEW_CONTAINER);
    }

    /**
     * What the form has now, for its hidden input
     */
    public static function opened(Entry $draft): string
    {
        // Shown again after a save that failed, the form has what was typed, which isn't what it opened with: the next
        // save took it for untouched and left it out (R21-R-E)
        if ($draft->hasErrors() && $draft->draftId) {
            $draft = Entry::find()->draftId($draft->draftId)->siteId($draft->siteId)->status(null)->one() ?? $draft;
        }

        return (string) json_encode([
            ...self::valuesOf($draft),
            self::BLOCKS => array_map(
                fn(array $block) => array_intersect_key($block, array_flip(self::BLOCK_ATTRIBUTES)),
                self::allBlocksOf((int) $draft->id, (int) $draft->siteId)
            ),
            self::TEXTS => self::textsOf($draft),
        ]);
    }

    /**
     * The hidden input for a draft that isn't a variant (yet): its form can be open when it becomes one, and had
     * nothing to compare with (R23-E-F4). And for the slideout of a block in a variant. Empty for anything else.
     */
    public static function inputFor(Entry $entry): string
    {
        $needsInput = !$entry->getIsUnpublishedDraft() && ($entry->fieldId === null
            ? $entry->getIsDraft() && !$entry->isProvisionalDraft
            : self::pageOfVariantWith((int) $entry->getOwnerId()) !== null);

        return $needsInput ? Html::hiddenInput(self::PARAM, self::opened($entry)) : '';
    }

    private static function pageOfVariantWith(int $ownerId): ?int
    {
        return ABTestCraft::getInstance()->variantBlocks->pageOfVariantWith($ownerId);
    }

    private static function dropStaleValues(Request $request): void
    {
        $params = $request->getBodyParams();
        $opened = is_string($params[self::PARAM] ?? null)
            ? json_decode($params[self::PARAM], true)
            : null;
        $draftId = (int) ($params['draftId'] ?? 0);
        // (a form that was opened before an update may not say what it had)
        if (!is_array($opened) && (!$draftId || !self::hasEntriesInText($params))) {
            return;
        }
        unset($params[self::PARAM]);

        $siteId = (int) ($params['siteId'] ?? $request->getQueryParam('siteId') ?? 0);
        $query = Entry::find()->siteId($siteId ?: '*')->status(null)->drafts(null)->provisionalDrafts(null);
        $draft = $draftId ? (clone $query)->draftId($draftId)->one() : null;
        // (every draft's form says what it had, as it may have become a variant since: R23-E-F4. Others are Craft's)
        if ($draft && ABTestCraft::getInstance()->variantDrafts->getTestUsingDraft($draftId)) {
            if (is_array($opened)) {
                $params = self::withoutStaleValues($params, $opened, $draft);
                $params = self::withNewBlocks($params, $opened, $draft);
            }
            $params = self::withoutUntouchedTexts($params, $opened ?? [], $draft);
        } elseif (is_array($opened) && !empty($params['ownerId'])) {
            // A slideout: the block, or the draft of it that what's typed goes to. As it's saved, what it's in may have
            // become the variant's own, and Craft says which that is. What it was in is the page's only then (R47-C-6)
            $pageId = self::pageOfVariantWith((int) (($params['newOwnerId'] ?? null) ?: $params['ownerId']));
            $block = $draft ?? $query->id((int) ($params['elementId'] ?? 0))->one();
            if ($pageId !== null && $block !== null) {
                $params = self::withoutStaleValues($params, $opened, $block);
                $params = self::withNewBlocks($params, $opened, $block, $pageId);
            }
        }

        // (Craft takes the editor's namespace off again the next time the parameters are read)
        $namespace = $request->getHeaders()->get('X-Craft-Namespace');
        $request->setBodyParams($namespace ? [$namespace => $params] : $params);
    }

    /**
     * @param array<string, mixed> $params What the form posted
     * @param array<string, mixed> $opened What it had when it opened
     * @param Entry $draft Or a block in it
     * @return array<string, mixed>
     */
    public static function withoutStaleValues(array $params, array $opened, Entry $draft): array
    {
        $current = self::valuesOf($draft);
        // (the page's own block has no changes of the draft's)
        $own = $draft->getIsDerivative() ? self::ownAttributes((int) $draft->id) : [];

        // A tab from while the draft was a test's variant puts the test's name and notes back on it (R23-E-F3)
        foreach (['draftName', 'notes'] as $name) {
            if (isset($params[$name], $opened[$name]) && $params[$name] === $opened[$name]) {
                $params[$name] = $current[$name];
            }
        }
        // (a status that isn't posted counts as on)
        $isOldStatus = isset($params['enabled'], $opened['enabled']) && !is_array($params['enabled'])
            && (bool) $params['enabled'] === $opened['enabled']
            && !isset($own['enabled'][(int) $draft->siteId]);
        if ($isOldStatus) {
            $params['enabled'] = $current['enabled'] ? '1' : '';
        }

        // Switched off altogether, not on one of its sites: with several, the form only has the status for each. As it
        // was when it opened, that would switch it on again, or be a change of the draft's own
        $statuses = $params['enabledForSite'] ?? null;
        $statuses = is_array($statuses) || $statuses === null ? $statuses : [(int) $draft->siteId => $statuses];
        $isUntouched = $statuses !== null && is_array($opened['enabledForSite'] ?? null)
            && array_map('boolval', $statuses) == array_intersect_key($opened['enabledForSite'], $statuses);
        if ($isUntouched && !$current['enabled'] && !isset($own['enabled'][(int) $draft->siteId])) {
            unset($params['enabledForSite']);
            $params['enabled'] = '';
        }

        foreach (self::ATTRIBUTES as $name) {
            if (!array_key_exists($name, $params) || !array_key_exists($name, $opened)) {
                continue;
            }
            if ($name === 'enabledForSite') {
                $params[$name] = self::currentStatuses($params[$name], $opened[$name], $current[$name], $own, $draft);
                continue;
            }
            // (Craft moves a page's drafts along with it, so a draft that's under another parent chose that itself)
            $isOwn = $name === 'parentId'
                ? $current[$name] !== (int) $draft->getCanonical()->getParentId()
                : isset($own[$name][(int) $draft->siteId]);
            $isUntouched = self::normalize($name, $params[$name]) === $opened[$name];
            if ($isUntouched && !$isOwn && $opened[$name] !== $current[$name]) {
                unset($params[$name]);
            }
        }

        return $params;
    }

    /**
     * @param array<string, mixed> $params What the form posted
     * @param array<string, mixed> $opened What it had when it opened
     * @param Entry $draft Or a block in it
     * @param int|null $pageId The page, for a block
     * @return array<string, mixed>
     */
    public static function withNewBlocks(array $params, array $opened, Entry $draft, ?int $pageId = null): array
    {
        $location = $params['fieldsLocation'] ?? 'fields';
        $known = $opened[self::BLOCKS] ?? null;
        if (is_array($known) && is_string($location) && is_array($params[$location] ?? null)) {
            $pageId ??= (int) $draft->getCanonicalId();
            $fields = self::withoutStaleBlockValues($params[$location], $known, $draft, $pageId);
            $params[$location] = self::fieldsWithNewBlocks($fields, $known, $draft, $pageId);
        }

        return $params;
    }

    /**
     * @param array<string, mixed> $params What the form posted
     * @param array<string, mixed> $opened What it had when it opened, if known
     * @return array<string, mixed>
     */
    public static function withoutUntouchedTexts(array $params, array $opened, Entry $draft): array
    {
        $location = $params['fieldsLocation'] ?? 'fields';
        $fields = is_string($location) ? ($params[$location] ?? null) : null;
        if (is_array($fields) && self::hasEntriesInText($fields)) {
            $texts = is_array($opened[self::TEXTS] ?? null) ? $opened[self::TEXTS] : [];
            $params[$location] = self::fieldsWithoutUntouchedTexts($fields, $draft, $draft, $texts);
        }

        return $params;
    }

    /**
     * @param array<array-key, mixed> $values An element's posted fields
     * @param array<int, array<string, string>> $texts See textsOf()
     * @return array<array-key, mixed>
     */
    private static function fieldsWithoutUntouchedTexts(
        array $values,
        ElementInterface $owner,
        Entry $draft,
        array $texts,
        int $depth = 0,
    ): array {
        foreach ($values as $handle => $value) {
            $field = $owner->getFieldLayout()?->getFieldByHandle((string) $handle);
            if (!$field || $depth > 10 || !self::hasEntriesInText($value)) {
                continue;
            }
            if (is_string($value)) {
                if (self::isHtmlField($field) && self::isUntouchedText($value, $field, $owner, $draft, $texts)) {
                    unset($values[$handle]);
                }
            } elseif (get_class($field) === self::CONTENT_BLOCK && is_array($value['fields'] ?? null)) {
                $block = self::contentBlock($owner, (int) $field->id);
                if ($block) {
                    $value['fields'] =
                        self::fieldsWithoutUntouchedTexts($value['fields'], $block, $draft, $texts, $depth + 1);
                    $values[$handle] = $value;
                }
                if ($value['fields'] === []) {
                    unset($values[$handle]);
                }
            } elseif ($field instanceof Matrix && is_array($value['entries'] ?? null)) {
                $value = self::blocksWithoutUntouchedTexts($value, $field, $owner, $draft, $texts, $depth);
                $values[$handle] = $value;
                if ($value === []) {
                    unset($values[$handle]);
                }
            }
        }

        return $values;
    }

    /**
     * @param array<array-key, mixed> $value A Matrix field's posted value
     * @param array<int, array<string, string>> $texts
     * @return array<array-key, mixed> Empty when nothing in it was changed
     */
    private static function blocksWithoutUntouchedTexts(
        array $value,
        Matrix $field,
        ElementInterface $owner,
        Entry $draft,
        array $texts,
        int $depth,
    ): array {
        $blocks = self::blocksOf($owner, (int) $field->id);
        foreach ($value['entries'] as $key => $data) {
            $id = self::blockId($blocks, StringHelper::removeLeft((string) $key, 'uid:'));
            if ($id === null || !is_array($data['fields'] ?? null) || !self::hasEntriesInText($data['fields'])) {
                continue;
            }
            $block = Entry::find()->id($id)->siteId($owner->siteId)->drafts(null)->status(null)->one();
            if (!$block) {
                continue;
            }
            $data['fields'] = self::fieldsWithoutUntouchedTexts($data['fields'], $block, $draft, $texts, $depth + 1);
            $value['entries'][$key] = $data;

            // Nothing else in the block was changed: posting it would still make the variant a copy of its own
            $isSame = $data['fields'] === []
                && array_diff(array_keys($data), self::BLOCK_KEYS) === []
                && (string) ($data['title'] ?? $block->title) === (string) $block->title
                && (string) ($data['slug'] ?? $block->slug) === (string) $block->slug
                && (bool) ($data['enabled'] ?? $block->enabled) === (bool) $block->enabled;
            if ($isSame) {
                unset($value['entries'][$key]);
            }
        }
        if ($value['entries'] !== []) {
            return $value;
        }
        unset($value['entries']);
        // Closing the preview posts the list of blocks too, as it is
        $list = is_array($value['sortOrder'] ?? null) ? array_values($value['sortOrder']) : [];
        $listed = array_map(fn($key) => self::blockId($blocks, (string) $key), $list);

        return $listed === array_column($blocks, 'id') ? [] : $value;
    }

    /**
     * Whether a posted text is the one the draft has, or the one it had when the form opened and that came from the
     * page (which may have a newer one by now)
     *
     * @param array<int, array<string, string>> $texts
     */
    private static function isUntouchedText(
        string $posted,
        FieldInterface $field,
        ElementInterface $owner,
        Entry $draft,
        array $texts,
    ): bool {
        // (the page's own block, shared with the draft until it's edited there, can have changes of the page's)
        $isOwn = $owner->getIsDerivative() && (new Query())
            ->from(Table::CHANGEDFIELDS)
            ->where(['elementId' => $owner->id, 'siteId' => $owner->siteId, 'fieldId' => $field->id])
            ->exists();
        if ($isOwn) {
            return false;
        }
        $text = self::textHash($field->normalizeValueFromRequest($posted, $owner), $field, $owner);
        if ($text === self::textHash($owner->getFieldValue($field->handle), $field, $owner)) {
            return true;
        }
        $isDraft = $owner->id === $draft->id;
        $pageBlockId = $isDraft ? 0 : (int) $owner->getCanonicalId();

        return $text === ($texts[$pageBlockId][$field->handle] ?? null)
            && ($isDraft || self::isOfPage($pageBlockId, (int) $draft->getCanonicalId()));
    }

    /**
     * The texts with entries in them, hashed, by the page's block (0 for the entry itself) and field
     *
     * @return array<int, array<string, string>>
     */
    private static function textsOf(Entry $draft): array
    {
        $blocks = self::allBlocksOf((int) $draft->id, (int) $draft->siteId);
        $ids = [0 => (int) $draft->id] + array_map(fn(array $block) => $block['id'], $blocks);
        $contents = (new Query())
            ->select(['elementId', 'content'])
            ->from(Table::ELEMENTS_SITES)
            ->where(['elementId' => array_values($ids), 'siteId' => $draft->siteId])
            ->pairs();
        $texts = [];
        foreach ($ids as $pageBlockId => $id) {
            if (!str_contains((string) ($contents[$id] ?? ''), 'craft-entry')) {
                continue;
            }
            $element = $pageBlockId === 0
                ? $draft
                : Craft::$app->getElements()->getElementById($id, null, $draft->siteId);
            foreach ($element?->getFieldLayout()?->getCustomFields() ?? [] as $field) {
                if (self::isHtmlField($field)) {
                    $value = $element->getFieldValue($field->handle);
                    $texts[$pageBlockId][$field->handle] = self::textHash($value, $field, $element);
                }
            }
        }

        return $texts;
    }

    /**
     * Without what the editor writes differently for the same text: line breaks between tags, and what's in an entry's
     * tag besides its ID (its site, its card, a space: Craft shows the entry whatever is there)
     */
    private static function textHash(mixed $value, FieldInterface $field, ElementInterface $element): string
    {
        $text = str_replace('&nbsp;', "\u{A0}", (string) $field->serializeValue($value, $element));
        $entry = '#<craft-entry\b[^>]*?\bdata-entry-id="(\d+)"[^>]*>.*?</craft-entry>#s';
        $text = (string) preg_replace($entry, '<craft-entry $1>', $text);

        return md5((string) preg_replace('#>\s*\n\s*<#', '><', trim($text)));
    }

    private static function isHtmlField(FieldInterface $field): bool
    {
        return is_a($field, self::HTML_FIELD);
    }

    private static function hasEntriesInText(mixed $value): bool
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if (self::hasEntriesInText($item)) {
                    return true;
                }
            }
            return false;
        }

        return is_string($value) && str_contains($value, self::ENTRY_TAG);
    }

    /**
     * The posted fields, with the title, slug and status of each block as the page has them by now where the form
     * still has the ones from when it opened, and the variant never changed them itself
     *
     * @param array<array-key, mixed> $fields
     * @param array<int, array<string, mixed>> $old What the form's blocks had when it opened
     * @return array<array-key, mixed>
     */
    private static function withoutStaleBlockValues(array $fields, array $old, Entry $draft, int $pageId): array
    {
        if ($old === []) {
            return $fields;
        }
        $blocks = self::allBlocksOf((int) $draft->id, (int) $draft->siteId);
        $byKey = [];
        foreach ($blocks as $pageBlockId => $block) {
            $byKey += array_fill_keys($block['keys'], $pageBlockId);
        }

        $update = function (array $values) use (&$update, $old, $blocks, $byKey, $draft, $pageId): array {
            foreach ($values as $key => $value) {
                if (!is_array($value)) {
                    continue;
                }
                $value = $update($value);
                $pageBlockId = $byKey[StringHelper::removeLeft((string) $key, 'uid:')] ?? null;
                // (posted blocks say their type; another key that happens to be a block's ID doesn't)
                // A block the variant made itself is only ever changed here: all of it is the editor's (R24-R-1)
                $isPages = $pageBlockId !== null && isset($value['type'], $old[$pageBlockId])
                    && self::isOfPage($pageBlockId, $pageId);
                if ($isPages) {
                    $value = self::currentBlockValues($value, $old[$pageBlockId], $blocks[$pageBlockId], $draft);
                }
                $values[$key] = $value;
            }

            return $values;
        };

        return $update($fields);
    }

    /**
     * @param array<string, mixed> $posted One block
     * @param array<string, mixed> $old What it had when the form opened
     * @param array<string, mixed> $block What it has now
     * @return array<string, mixed>
     */
    private static function currentBlockValues(array $posted, array $old, array $block, Entry $draft): array
    {
        // The page's own block, shared with the draft until it's edited there, has no changes of the variant's
        $own = $block['isCopy'] ? self::ownAttributes($block['id']) : [];
        foreach (self::BLOCK_ATTRIBUTES as $name) {
            if (!isset($posted[$name]) || !array_key_exists($name, $old) || $old[$name] === $block[$name]) {
                continue;
            }
            $isUntouched = $name === 'enabled'
                ? (bool) $posted[$name] === $old[$name]
                : (string) $posted[$name] === $old[$name];
            if ($isUntouched && !isset($own[$name][(int) $draft->siteId])) {
                $posted[$name] = $name === 'enabled' ? ($block[$name] ? '1' : '') : $block[$name];
            }
        }

        return $posted;
    }

    /**
     * The attributes an element in a draft has changed itself, with the sites
     *
     * @return array<string, array<int, true>>
     */
    private static function ownAttributes(int $elementId): array
    {
        $rows = (new Query())
            ->select(['attribute', 'siteId'])
            ->from(Table::CHANGEDATTRIBUTES)
            ->where(['elementId' => $elementId])
            ->all();
        $own = [];
        foreach ($rows as $row) {
            $own[(string) $row['attribute']][(int) $row['siteId']] = true;
        }

        return $own;
    }

    /**
     * Every block in a draft, at any depth, by the ID of the page's block. Keys: keysOf()
     *
     * @return array<int, array{
     *     id: int, keys: list<string>, isCopy: bool, title: string, slug: string, enabled: bool
     * }>
     */
    private static function allBlocksOf(int $draftId, int $siteId): array
    {
        $blocks = [];
        $owners = [$draftId];
        for ($depth = 0; $owners !== [] && $depth < 10; $depth++) {
            $rows = (new Query())
                ->select(['e.id', 'e.canonicalId', 'e.enabled', 's.title', 's.slug'])
                ->from(['o' => Table::ELEMENTS_OWNERS])
                ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[o.elementId]]')
                ->innerJoin(['s' => Table::ELEMENTS_SITES], '[[s.elementId]] = [[e.id]]')
                // (nor what was typed in a block's slideout and isn't saved)
                ->where([
                    'o.ownerId' => $owners,
                    'e.draftId' => null,
                    'e.dateDeleted' => null,
                    's.siteId' => $siteId,
                ])
                ->all();
            $originals = NestedElements::originals(array_map('intval', array_column($rows, 'id')));
            $owners = [];
            foreach ($rows as $row) {
                $id = (int) $row['id'];
                $pageBlockId = (int) array_key_last($originals[$id]);
                if (isset($blocks[$pageBlockId])) {
                    continue;
                }
                $owners[] = $id;
                $blocks[$pageBlockId] = [
                    'id' => $id,
                    'keys' => self::keysOf($originals[$id]),
                    'isCopy' => $row['canonicalId'] !== null,
                    'title' => (string) $row['title'],
                    'slug' => (string) $row['slug'],
                    'enabled' => (bool) $row['enabled'],
                ];
            }
        }

        return $blocks;
    }

    /**
     * @param array<array-key, mixed> $values An element's posted fields
     * @param array<int, mixed> $known By the page's block, the blocks the form had when it opened
     * @return array<array-key, mixed>
     */
    private static function fieldsWithNewBlocks(
        array $values,
        array $known,
        ElementInterface $owner,
        int $pageId,
        int $depth = 0,
    ): array {
        foreach ($values as $handle => $value) {
            $field = $owner->getFieldLayout()?->getFieldByHandle((string) $handle);
            if ($field && get_class($field) === self::CONTENT_BLOCK && $depth <= 10) {
                $block = is_array($value) && is_array($value['fields'] ?? null)
                    ? self::contentBlock($owner, (int) $field->id)
                    : null;
                if ($block) {
                    $values[$handle]['fields'] =
                        self::fieldsWithNewBlocks($value['fields'], $known, $block, $pageId, $depth + 1);
                }
                continue;
            }
            $isNeo = $field && NeoBlocks::isField($field);
            $hasBlocks = $isNeo || $field instanceof Matrix;
            if (!$field || !$hasBlocks || ($value !== '' && !is_array($value)) || $depth > 10) {
                continue;
            }
            $blocks = self::blocksOf($owner, (int) $field->id, $isNeo ? NeoBlocks::TABLE : Table::ENTRIES);
            if ($blocks === []) {
                continue;
            }

            // Blocks inside a block that's edited in the same form
            $in = $isNeo ? 'blocks' : 'entries';
            $posted = is_array($value) && is_array($value[$in] ?? null) ? $value[$in] : [];
            foreach ($posted as $key => $data) {
                $id = self::blockId($blocks, StringHelper::removeLeft((string) $key, 'uid:'));
                if ($id === null || !is_array($data) || !is_array($data['fields'] ?? null)) {
                    continue;
                }
                $block = Craft::$app->getElements()->getElementById($id, null, $owner->siteId);
                if ($block) {
                    $value[$in][$key]['fields'] =
                        self::fieldsWithNewBlocks($data['fields'], $known, $block, $pageId, $depth + 1);
                }
            }
            if ($isNeo) {
                $values[$handle] = NeoBlocks::withNewOnes($value, $known, $owner, (int) $field->id);
                continue;
            }

            // An empty list (its last block was removed) is posted as an empty value
            $list = $value === '' ? [] : ($value['sortOrder'] ?? null);
            if (is_array($list)) {
                $all = self::listWithNewBlocks(array_values($list), $known, $blocks, $pageId);
                if ($all !== array_values($list)) {
                    $value = ['sortOrder' => $all] + (is_array($value) ? $value : []);
                }
            }
            $values[$handle] = $value;
        }

        return $values;
    }

    /**
     * @param list<mixed> $list The posted blocks, by UID (or ID)
     * @param array<int, mixed> $known See fieldsWithNewBlocks(). One that isn't among them can be older than the form:
     *     someone had deleted it from the page, and it came back
     * @param list<array{id: int, uid: string, pageBlockId: int, keys: list<string>}> $blocks What the draft has
     * @return list<mixed>
     */
    private static function listWithNewBlocks(array $list, array $known, array $blocks, int $pageId): array
    {
        $usesIds = $list !== [] && !array_filter($list, fn($key) => StringHelper::isUUID((string) $key));
        $position = 0;
        foreach ($blocks as $block) {
            $at = array_filter($list, fn($key) => in_array((string) $key, $block['keys'], true));
            $isKnown = array_intersect_key($known, array_flip($block['keys'])) !== [];
            if ($at !== []) {
                $position = (int) array_key_first($at) + 1;
            } elseif (!$isKnown && self::isOfPage($block['pageBlockId'], $pageId)) {
                // After the block it follows in the draft
                array_splice($list, $position++, 0, [$usesIds ? (string) $block['id'] : $block['uid']]);
            }
        }

        return $list;
    }

    /**
     * An owner's blocks in one field, on its site, in order, each with the page's block it's a copy of (or itself).
     * Keys: keysOf()
     *
     * @param string $table Where they are: entries, or Neo's
     * @return list<array{id: int, uid: string, pageBlockId: int, keys: list<string>}>
     */
    private static function blocksOf(ElementInterface $owner, int $fieldId, string $table = Table::ENTRIES): array
    {
        $ids = array_map('intval', (new Query())
            ->select(['e.id'])
            ->from(['o' => Table::ELEMENTS_OWNERS])
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[o.elementId]]')
            ->innerJoin(['n' => $table], '[[n.id]] = [[e.id]]')
            ->innerJoin(['s' => Table::ELEMENTS_SITES], '[[s.elementId]] = [[e.id]]')
            ->where([
                'o.ownerId' => $owner->id,
                'n.fieldId' => $fieldId,
                's.siteId' => $owner->siteId,
                'e.draftId' => null,
                'e.dateDeleted' => null,
            ])
            ->orderBy(['o.sortOrder' => SORT_ASC, 'e.id' => SORT_ASC])
            ->column());
        $originals = NestedElements::originals($ids);

        return array_map(fn(int $id) => [
            'id' => $id,
            'uid' => $originals[$id][$id],
            'pageBlockId' => (int) array_key_last($originals[$id]),
            'keys' => self::keysOf($originals[$id]),
        ], $ids);
    }

    /**
     * What a form can call a block: its ID or UID, or those of one it's a copy of, which it had when the form opened
     *
     * @param array<int, string> $uids See NestedElements::originals()
     * @return list<string>
     */
    private static function keysOf(array $uids): array
    {
        return [...array_map('strval', array_keys($uids)), ...array_values($uids)];
    }

    /**
     * @param list<array{id: int, uid: string, pageBlockId: int, keys: list<string>}> $blocks
     */
    private static function blockId(array $blocks, string $key): ?int
    {
        foreach ($blocks as $block) {
            if (in_array($key, $block['keys'], true)) {
                return $block['id'];
            }
        }

        return null;
    }

    /** An element's one block in a Content Block field, where lists of blocks can be too (R23-R-F1) */
    private static function contentBlock(ElementInterface $owner, int $fieldId): ?ElementInterface
    {
        $id = (new Query())
            ->select(['e.id'])
            ->from(['o' => Table::ELEMENTS_OWNERS])
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[o.elementId]]')
            ->innerJoin(['b' => self::CONTENT_BLOCKS], '[[b.id]] = [[e.id]]')
            ->where(['o.ownerId' => $owner->id, 'b.fieldId' => $fieldId, 'e.dateDeleted' => null])
            ->orderBy(['e.id' => SORT_DESC])
            ->scalar();

        return $id ? Craft::$app->getElements()->getElementById((int) $id, null, $owner->siteId) : null;
    }

    /**
     * Whether a block was made on the page, at any depth, not in the draft (which the form may have removed itself).
     * Nor in a slideout that isn't saved yet: its draft of the page's block belongs to the page until then.
     */
    private static function isOfPage(int $blockId, int $pageId): bool
    {
        $id = $blockId;
        for ($depth = 0; $depth < NestedElements::MAX_DEPTH; $depth++) {
            $ownerId = NestedElements::primaryOwners([$id])[$id][1] ?? null;
            // (what's in a block of Neo's. That block itself isn't meant: Neo has a list of its own, and doesn't
            // record that someone has hidden one)
            $id = $ownerId ?? ($depth > 0 ? NeoBlocks::ownerOf($id) : null) ?? 0;
            if ($id === $pageId) {
                return true;
            }
            $isCanonical = (new Query())
                ->from(Table::ELEMENTS)
                ->where(['id' => $id, 'draftId' => null])
                ->exists();
            if (!$isCanonical) {
                return false;
            }
        }

        return false;
    }

    /**
     * Statuses are posted for each of the entry's sites together (or as one value for the form's own site)
     *
     * @param array<string, array<int, true>> $own
     */
    private static function currentStatuses(
        mixed $posted,
        mixed $opened,
        mixed $current,
        array $own,
        Entry $draft,
    ): mixed {
        if (!is_array($opened) || !is_array($current)) {
            return $posted;
        }
        $isList = is_array($posted);
        $statuses = $isList ? $posted : [(int) $draft->siteId => $posted];
        foreach ($statuses as $siteId => $status) {
            $isStale = isset($opened[$siteId], $current[$siteId])
                && (bool) $status === $opened[$siteId]
                && $opened[$siteId] !== $current[$siteId]
                && !isset($own['enabledForSite'][(int) $siteId]);
            if ($isStale) {
                $statuses[$siteId] = $current[$siteId] ? '1' : '';
            }
        }

        return $isList ? $statuses : $statuses[(int) $draft->siteId];
    }

    /**
     * @return array<string, mixed>
     */
    private static function valuesOf(Entry $draft): array
    {
        $behavior = $draft->getBehavior('draft');
        $behavior = $behavior instanceof DraftBehavior ? $behavior : null;

        return [
            'title' => (string) $draft->title,
            'slug' => (string) $draft->slug,
            'typeId' => $draft->getTypeId(),
            'parentId' => (int) $draft->getParentId(),
            'authorIds' => array_map('intval', $draft->getAuthorIds()),
            'enabledForSite' => array_map('boolval', ElementHelper::siteStatusesForElement($draft)),
            'postDate' => self::date($draft->postDate),
            'expiryDate' => self::date($draft->expiryDate),
            'enabled' => (bool) $draft->enabled,
            'draftName' => (string) $behavior?->draftName,
            'notes' => (string) $behavior?->draftNotes,
        ];
    }

    private static function normalize(string $name, mixed $value): mixed
    {
        return match ($name) {
            'typeId' => (int) $value,
            'parentId' => (int) (is_array($value) ? (array_values($value)[0] ?? 0) : $value),
            'authorIds' => array_values(array_map('intval', array_filter((array) $value))),
            'postDate', 'expiryDate' => self::date(DateTimeHelper::toDateTime($value) ?: null),
            default => is_scalar($value) ? (string) $value : $value,
        };
    }

    /** To the minute, as the form has it */
    private static function date(?\DateTimeInterface $date): string
    {
        return $date === null ? '' : gmdate('Y-m-d H:i', $date->getTimestamp());
    }
}
