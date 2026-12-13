<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\UrlHelper;
use DateTime;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\models\ShareLink;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\ShareLinkRecord;

/**
 * Links for people without control panel access (table abtestcraft_share_links):
 *
 * - Preview links show a test's original or variant on the real page, without
 *   logging in. Those views are never assigned, tracked or counted.
 * - Report links show a read-only results page.
 *
 * A link is a long random token in the URL. Links can expire, and revoking
 * one deletes it, so it stops working at once.
 */
class ShareLinksService extends Component
{
    /** Query parameter a preview link adds to the original page's URL */
    public const PREVIEW_PARAM = 'abtestcraft-preview';

    /** Query parameter choosing the version a preview link shows */
    public const VERSION_PARAM = 'abtestcraft-version';

    /**
     * Query parameter carrying a results link's token. Not `token`: Craft
     * reserves that for its own tokens and rejects any it didn't issue.
     */
    public const REPORT_PARAM = 'link';

    /** How often "last opened" is updated, so busy links don't write on every view */
    private const LAST_USED_INTERVAL = 300;

    /**
     * Create a link. $days null means it never expires.
     */
    public function create(Test $test, string $type, ?int $days, ?string $label = null): ShareLink
    {
        if (!in_array($type, [ShareLink::TYPE_PREVIEW, ShareLink::TYPE_REPORT], true)) {
            throw new \InvalidArgumentException("Unknown share link type: {$type}");
        }
        if ($days !== null && !in_array($days, ShareLink::EXPIRY_OPTIONS, true)) {
            throw new \InvalidArgumentException("Unsupported expiry: {$days} days");
        }

        $record = new ShareLinkRecord();
        $record->testId = (int) $test->id;
        $record->type = $type;
        // 43 URL-safe characters, about 256 bits: can't be guessed
        $record->token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $label = $label !== null ? trim((string) Test::withoutDirectionOverrides($label)) : null;
        $record->label = $label !== '' && $label !== null ? mb_substr($label, 0, 255) : null;
        $record->expiresAt = $days !== null ? Db::prepareDateForDb(new DateTime("+{$days} days")) : null;
        $record->createdById = Craft::$app->getUser()->getId();
        $record->save(false);

        return $this->createModel($record);
    }

    /**
     * A test's links, newest first (expired ones included, so they can be
     * seen and removed)
     *
     * @return ShareLink[]
     */
    public function getLinksForTest(int $testId): array
    {
        /** @var ShareLinkRecord[] $records */
        $records = ShareLinkRecord::find()
            ->where(['testId' => $testId])
            ->orderBy(['dateCreated' => SORT_DESC, 'id' => SORT_DESC])
            ->all();

        return array_map(fn(ShareLinkRecord $record) => $this->createModel($record), $records);
    }

    public function getLinkById(int $id): ?ShareLink
    {
        $record = ShareLinkRecord::findOne($id);

        return $record ? $this->createModel($record) : null;
    }

    /**
     * Revoke a link: it stops working immediately
     */
    public function revoke(ShareLink $link): bool
    {
        return ShareLinkRecord::deleteAll(['id' => $link->id]) > 0;
    }

    /**
     * The link and its test for a token, if the link exists, hasn't expired,
     * and its test isn't in the trash
     *
     * @return array{0: ShareLink, 1: Test}|null
     */
    public function findValid(mixed $token, string $type): ?array
    {
        if (!is_string($token) || !preg_match('/^[A-Za-z0-9_-]{20,64}$/', $token)) {
            return null;
        }

        $record = ShareLinkRecord::findOne(['token' => $token, 'type' => $type]);
        // MySQL compares text case-insensitively by default: the token must match exactly
        if (!$record || !hash_equals((string) $record->token, $token)) {
            return null;
        }
        $link = $this->createModel($record);
        if ($link->isExpired()) {
            return null;
        }

        $test = ABTestCraft::getInstance()->tests->getTestById((int) $link->testId);
        if (!$test || $test->isTrashed()) {
            return null;
        }

        return [$link, $test];
    }

    /**
     * Record that a link was just opened
     */
    public function markUsed(ShareLink $link): void
    {
        $now = new DateTime();
        $sinceLastUse = $link->lastUsedAt !== null ? $now->getTimestamp() - $link->lastUsedAt->getTimestamp() : null;
        if ($sinceLastUse !== null && $sinceLastUse < self::LAST_USED_INTERVAL) {
            return;
        }

        // Straight to the table: no need to touch dateUpdated or load the record
        $columns = ['lastUsedAt' => Db::prepareDateForDb($now)];
        Db::update(ShareLinkRecord::tableName(), $columns, ['id' => $link->id], [], false);
        $link->lastUsedAt = $now;
    }

    /**
     * The URL to give out, or null when it can't be built (a preview link
     * for a test whose original page has no URL, or a deleted site's test)
     */
    public function getUrl(ShareLink $link, Test $test, ?string $version = null): ?string
    {
        // A deleted site's tests stay until Craft removes the site for good: their results still open (R19-JG-1)
        if (Craft::$app->getSites()->getSiteById((int) $test->siteId) === null) {
            return null;
        }

        if ($link->isReport()) {
            $actionTrigger = Craft::$app->getConfig()->getGeneral()->actionTrigger;

            $path = "{$actionTrigger}/abtestcraft/report";

            return UrlHelper::siteUrl($path, [self::REPORT_PARAM => $link->token], null, $test->siteId);
        }

        $pageUrl = $test->getControlEntry()?->getUrl();
        if (!$pageUrl) {
            return null;
        }

        $params = [self::PREVIEW_PARAM => $link->token];
        if ($version !== null) {
            $params[self::VERSION_PARAM] = $version;
        }

        return UrlHelper::urlWithParams($pageUrl, $params);
    }

    private function createModel(ShareLinkRecord $record): ShareLink
    {
        return new ShareLink([
            'id' => (int) $record->id,
            'testId' => (int) $record->testId,
            'type' => $record->type,
            'token' => $record->token,
            'label' => $record->label,
            'expiresAt' => self::toDate($record->expiresAt),
            'lastUsedAt' => self::toDate($record->lastUsedAt),
            'createdById' => $record->createdById !== null ? (int) $record->createdById : null,
            'dateCreated' => self::toDate($record->dateCreated),
        ]);
    }

    private static function toDate(mixed $value): ?DateTime
    {
        if ($value instanceof DateTime) {
            return $value;
        }

        return $value ? (DateTimeHelper::toDateTime($value) ?: null) : null;
    }
}
