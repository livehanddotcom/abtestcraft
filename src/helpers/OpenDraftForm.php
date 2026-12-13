<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

use Craft;
use craft\base\ElementInterface;
use craft\controllers\ElementsController;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\fields\Matrix;
use craft\helpers\DateTimeHelper;
use craft\helpers\ElementHelper;
use craft\helpers\StringHelper;
use craft\web\Request;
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
 * page (R22-R-1). It's put back into the list.
 */
final class OpenDraftForm
{
    public const PARAM = 'abtestcraftOpened';

    private const LAST_ID = 'lastElementId';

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
            // Every block the form has is older than this
            self::LAST_ID => (int) (new Query())->from(Table::ELEMENTS)->max('[[id]]'),
        ]);
    }

    private static function dropStaleValues(Request $request): void
    {
        $params = $request->getBodyParams();
        $opened = is_string($params[self::PARAM] ?? null)
            ? json_decode($params[self::PARAM], true)
            : null;
        if (!is_array($opened)) {
            return;
        }
        unset($params[self::PARAM]);

        $draftId = (int) ($params['draftId'] ?? 0);
        $siteId = (int) ($params['siteId'] ?? $request->getQueryParam('siteId') ?? 0);
        $draft = $draftId
            ? Entry::find()->draftId($draftId)->siteId($siteId ?: '*')->status(null)->one()
            : null;
        if ($draft) {
            $params = self::withoutStaleValues($params, $opened, $draft);
            $params = self::withNewBlocks($params, $opened, $draft);
        }

        // (Craft takes the editor's namespace off again the next time the parameters are read)
        $namespace = $request->getHeaders()->get('X-Craft-Namespace');
        $request->setBodyParams($namespace ? [$namespace => $params] : $params);
    }

    /**
     * @param array<string, mixed> $params What the form posted
     * @param array<string, mixed> $opened What it had when it opened
     * @return array<string, mixed>
     */
    public static function withoutStaleValues(array $params, array $opened, Entry $draft): array
    {
        $current = self::valuesOf($draft);
        $ownRows = (new Query())
            ->select(['attribute', 'siteId'])
            ->from(Table::CHANGEDATTRIBUTES)
            ->where(['elementId' => $draft->id])
            ->all();
        $own = [];
        foreach ($ownRows as $row) {
            $own[(string) $row['attribute']][(int) $row['siteId']] = true;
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
     * @return array<string, mixed>
     */
    public static function withNewBlocks(array $params, array $opened, Entry $draft): array
    {
        $location = $params['fieldsLocation'] ?? 'fields';
        $lastId = (int) ($opened[self::LAST_ID] ?? 0);
        if ($lastId > 0 && is_string($location) && is_array($params[$location] ?? null)) {
            $pageId = (int) $draft->getCanonicalId();
            $params[$location] = self::fieldsWithNewBlocks($params[$location], $draft, $pageId, $lastId);
        }

        return $params;
    }

    /**
     * @param array<array-key, mixed> $values An element's posted fields
     * @return array<array-key, mixed>
     */
    private static function fieldsWithNewBlocks(
        array $values,
        ElementInterface $owner,
        int $pageId,
        int $lastId,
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
                        self::fieldsWithNewBlocks($value['fields'], $block, $pageId, $lastId, $depth + 1);
                }
                continue;
            }
            if (!$field instanceof Matrix || ($value !== '' && !is_array($value)) || $depth > 10) {
                continue;
            }
            $blocks = self::blocksOf((int) $owner->id, (int) $field->id);
            if ($blocks === []) {
                continue;
            }

            // Blocks inside a block that's edited in the same form
            $posted = is_array($value) && is_array($value['entries'] ?? null) ? $value['entries'] : [];
            foreach ($posted as $key => $data) {
                $id = self::blockId($blocks, StringHelper::removeLeft((string) $key, 'uid:'));
                if ($id === null || !is_array($data) || !is_array($data['fields'] ?? null)) {
                    continue;
                }
                $block = Entry::find()->id($id)->siteId($owner->siteId)->drafts(null)->status(null)->one();
                if ($block) {
                    $value['entries'][$key]['fields'] =
                        self::fieldsWithNewBlocks($data['fields'], $block, $pageId, $lastId, $depth + 1);
                }
            }

            // An empty list (its last block was removed) is posted as an empty value
            $list = $value === '' ? [] : ($value['sortOrder'] ?? null);
            if (is_array($list)) {
                $all = self::listWithNewBlocks(array_values($list), $blocks, $pageId, $lastId);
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
     * @param list<array{id: int, uid: string, pageBlockId: int, pageBlockUid: string}> $blocks What the draft has
     * @return list<mixed>
     */
    private static function listWithNewBlocks(array $list, array $blocks, int $pageId, int $lastId): array
    {
        $usesIds = $list !== [] && !array_filter($list, fn($key) => StringHelper::isUUID((string) $key));
        $position = 0;
        foreach ($blocks as $block) {
            $at = array_filter(
                $list,
                fn($key) => in_array((string) $key, array_map('strval', array_values($block)), true)
            );
            if ($at !== []) {
                $position = (int) array_key_first($at) + 1;
            } elseif ($block['pageBlockId'] > $lastId && self::isOfPage($block['pageBlockId'], $pageId)) {
                // After the block it follows in the draft
                array_splice($list, $position++, 0, [$usesIds ? (string) $block['id'] : $block['uid']]);
            }
        }

        return $list;
    }

    /**
     * An owner's blocks in one field, in order, each with the page's block it's a copy of (or itself)
     *
     * @return list<array{id: int, uid: string, pageBlockId: int, pageBlockUid: string}>
     */
    private static function blocksOf(int $ownerId, int $fieldId): array
    {
        $rows = (new Query())
            ->select(['e.id', 'e.uid', 'pageBlockId' => 'c.id', 'pageBlockUid' => 'c.uid'])
            ->from(['o' => Table::ELEMENTS_OWNERS])
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[o.elementId]]')
            ->innerJoin(['n' => Table::ENTRIES], '[[n.id]] = [[e.id]]')
            ->leftJoin(['c' => Table::ELEMENTS], '[[c.id]] = [[e.canonicalId]]')
            ->where(['o.ownerId' => $ownerId, 'n.fieldId' => $fieldId, 'e.dateDeleted' => null])
            ->orderBy(['o.sortOrder' => SORT_ASC, 'e.id' => SORT_ASC])
            ->all();

        return array_map(fn(array $row) => [
            'id' => (int) $row['id'],
            'uid' => (string) $row['uid'],
            'pageBlockId' => (int) ($row['pageBlockId'] ?? $row['id']),
            'pageBlockUid' => (string) ($row['pageBlockUid'] ?? $row['uid']),
        ], $rows);
    }

    /**
     * @param list<array{id: int, uid: string, pageBlockId: int, pageBlockUid: string}> $blocks
     */
    private static function blockId(array $blocks, string $key): ?int
    {
        foreach ($blocks as $block) {
            if (in_array($key, array_map('strval', array_values($block)), true)) {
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

    /** Whether a block was made on the page, at any depth, not in the draft (which the form may have removed itself) */
    private static function isOfPage(int $blockId, int $pageId): bool
    {
        $hasContentBlocks = class_exists(self::CONTENT_BLOCK);
        $id = $blockId;
        for ($depth = 0; $depth < 10; $depth++) {
            $ownerOf = fn(string $table) => (int) (new Query())
                ->select(['primaryOwnerId'])->from($table)->where(['id' => $id])->scalar();
            $id = $ownerOf(Table::ENTRIES) ?: ($hasContentBlocks ? $ownerOf(self::CONTENT_BLOCKS) : 0);
            if ($id === 0 || $id === $pageId) {
                return $id === $pageId;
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
        return [
            'title' => (string) $draft->title,
            'slug' => (string) $draft->slug,
            'typeId' => $draft->getTypeId(),
            'parentId' => (int) $draft->getParentId(),
            'authorIds' => array_map('intval', $draft->getAuthorIds()),
            'enabledForSite' => array_map('boolval', ElementHelper::siteStatusesForElement($draft)),
            'postDate' => self::date($draft->postDate),
            'expiryDate' => self::date($draft->expiryDate),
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
