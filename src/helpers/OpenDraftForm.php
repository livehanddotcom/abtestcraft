<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

use Craft;
use craft\controllers\ElementsController;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\helpers\DateTimeHelper;
use craft\helpers\ElementHelper;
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
 */
final class OpenDraftForm
{
    public const PARAM = 'abtestcraftOpened';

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

        return (string) json_encode(self::valuesOf($draft));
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
