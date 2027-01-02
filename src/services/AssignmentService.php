<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\helpers\UpdateTime;
use livehand\abtestcraft\helpers\VisitorGroups;
use livehand\abtestcraft\helpers\VisitorRequest;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\models\Variant;
use livehand\abtestcraft\models\Visitor;
use livehand\abtestcraft\records\VisitorRecord;
use livehand\abtestcraft\ABTestCraft;

/**
 * Assignment service - handles visitor variant assignment
 */
class AssignmentService extends Component
{
    private const VISITOR_COOKIE_PREFIX = '_abtestcraft_';
    public const VISITOR_ID_COOKIE = '_abtestcraft_vid';
    /** @var array<string, bool> visitor IDs whose cookie this response already sets */
    private array $visitorIdSent = [];

    /**
     * "In a test" marker for the page-visit beacon (see PageVisitService).
     * Readable by JavaScript and holds no data, so the beacon only sends a
     * request for visitors who've been assigned to a test.
     */
    public const MARKER_COOKIE = '_abtestcraft_on';

    /**
     * Characters of the test's UID kept in its cookie
     */
    private const TEST_CODE_LENGTH = 12;

    /**
     * The visitor's version of a test, assigning one if they're new to it.
     *
     * Null when the test is limited to some visitors and this one doesn't
     * match: they see the original, and get no cookie and no count. Targeting
     * is only checked for visitors who aren't in the test yet; once in, a
     * visitor keeps their version even if a later visit doesn't match (they
     * came from the campaign, then came back directly), so the same person
     * never sees both versions and their later conversions still count.
     *
     * Each view renews their cookies, so Cookie Duration runs from their last
     * view: someone who came every week was split again, and counted twice,
     * 30 days after their first (R20-JL-2).
     *
     * @param bool $countLater A new visitor is recorded, and counted with countNewVisitors() once the page has shown
     * @param bool $mayJoin Whether someone new to the test joins it now (null for them otherwise)
     */
    public function getOrAssignVariant(Test $test, bool $countLater = false, bool $mayJoin = true): ?string
    {
        $this->countLater = $countLater;
        $variant = $this->getVisitorVariant($test);
        if ($variant !== null) {
            $variant = $this->checkCookieHasVisitor($test, $variant);
        }
        if ($variant !== null) {
            $this->setVariantCookie($test, $variant);
            $this->setVisitorIdCookie($this->getOrCreateVisitorId());
        }
        $variant ??= $this->getStoredVariant($test);

        if ($variant === null) {
            $groups = $mayJoin ? ABTestCraft::getInstance()->segments->getCurrentGroups() : [];
            if (!$mayJoin || !VisitorGroups::matches($test->targeting, $groups)) {
                return null;
            }
            $variant = $this->assignVariant($test);
        }

        // Also covers visitors assigned before the marker existed. Renewed
        // with the test's cookie, so it lasts as long as that does (R13-C11)
        $this->setMarkerCookie();

        return $variant;
    }

    /**
     * The version getOrAssignVariant() is about to give this visitor, without writing anything: to see whether their
     * page is ready first (ReadyPagesService). Null for someone who doesn't join.
     */
    public function expectedVersion(Test $test, bool $mayJoin): ?string
    {
        $variant = $this->getVisitorVariant($test);
        if ($variant !== null) {
            return $variant;
        }
        $visitorId = $this->getVisitorId();
        $stored = $visitorId === null ? null : (new Query())
            ->select(['variant'])
            ->from(VisitorRecord::tableName())
            ->where(['testId' => $test->id, 'visitorId' => $visitorId])
            ->scalar();
        if (is_string($stored) && in_array($stored, $test->getVersionKeys(), true)) {
            return $stored;
        }
        $groups = $mayJoin ? ABTestCraft::getInstance()->segments->getCurrentGroups() : [];

        return $mayJoin && VisitorGroups::matches($test->targeting, $groups) ? $this->pickAhead($test) : null;
    }

    /** @var array<int, string> The version picked for someone new to a test, by the test's ID */
    private array $picked = [];

    /**
     * Someone new gets the version picked first, whether its page is ready or not: picked again when it isn't, a
     * version whose page is ready more often would get more visitors than its share. The same if Cloudflare picked it.
     */
    private function pickAhead(Test $test): string
    {
        return $this->picked[(int) $test->id] ??=
            ABTestCraft::getInstance()->cloudflareFirstCopies->versionFor($test) ?? $this->pickVersion($test);
    }

    /**
     * The cookie of a visitor who joins the test in a version: for a copy of the page at Cloudflare, whose script
     * gives it to them (cloudflare\JoinScript). It says that they've seen the page, and when the copy was made: the
     * traffic split of then gave them their version, however much later the server hears of them. The server's own
     * doesn't say so: a page that turned someone away after all leaves it too (forgetUncountedVisitors()).
     *
     * @return array{0: string, 1: string} Its name and value
     */
    public function cookieOf(Test $test, string $variant): array
    {
        return [$this->getTestCookieName($test), $this->getTestCookieValue($test, $variant) . '.' . time()];
    }

    /** Whether the visitor's browser says just now that it put them in a test */
    private bool $isReportingJoin = false;

    /**
     * The version of someone whose browser put them in the test, and says so now: that's what counts them
     */
    public function joinReported(Test $test): ?string
    {
        $this->isReportingJoin = true;
        try {
            return $this->getOrAssignVariant($test, false, false);
        } finally {
            $this->isReportingJoin = false;
        }
    }

    /**
     * The visitor as a test has them, for something they're to be counted for. If it hasn't, their cookies are asked:
     * of someone whose browser put them in the test (cloudflare\JoinScript), this can be the first thing that gets
     * here. Its report of that can have been lost or blocked, or still be on its way.
     */
    public function findVisitor(Test $test): ?VisitorRecord
    {
        $found = $this->getVisitorRecord($test);

        return $found === null && $this->joinByCookies([$test]) ? $this->getVisitorRecord($test) : $found;
    }

    /**
     * The running tests someone is in, with the version they see. In their own request, that's also each one that so
     * far only their cookies know of (see findVisitor()).
     *
     * @return array<array{0: Test, 1: string}>
     */
    public function findTests(string $visitorId): array
    {
        $tests = ABTestCraft::getInstance()->tests;
        $found = $tests->getRunningTestsOfVisitor($visitorId);
        $known = array_map(fn(array $in): string => $this->getTestCookieName($in[0]), $found);
        // (Nearly always none: the answer to their browser's report replaces the cookie it made)
        $others = array_diff(array_keys(array_filter(
            $_COOKIE,
            fn(mixed $value, int|string $name): bool => str_starts_with((string) $name, self::VISITOR_COOKIE_PREFIX)
                && is_string($value) && $this->splitCookieValue($value)[2] !== null,
            ARRAY_FILTER_USE_BOTH,
        )), $known);
        if ($others === [] || $visitorId !== $this->getVisitorId()) {
            return $found;
        }
        $isInCookies = fn(Test $test): bool => in_array($this->getTestCookieName($test), $others, true);
        $hasJoined = $this->joinByCookies(array_filter($tests->getActiveTests(), $isInCookies));

        return $hasJoined ? $tests->getRunningTestsOfVisitor($visitorId) : $found;
    }

    /**
     * Only by a cookie that their browser made (cookieOf()). One from the server without a record doesn't say that they
     * ever saw the page: everyone it sent elsewhere by their language, or to log in, was counted in a version they
     * hadn't seen, as soon as they were on the next page (R57-C2-F1).
     *
     * @param Test[] $tests Those the visitor isn't recorded in
     * @return bool Whether they're recorded in any of them now
     */
    private function joinByCookies(array $tests): bool
    {
        if ($this->getVisitorId() === null || !VisitorRequest::isOwn()) {
            return false;
        }
        $hasJoined = false;
        foreach ($tests as $test) {
            $isByBrowser = $test->isRunning() && $this->splitCookieValue($this->getRawTestCookie($test))[2] !== null;
            $variant = $isByBrowser ? $this->getVisitorVariant($test) : null;
            if ($variant !== null && $this->checkCookieHasVisitor($test, $variant) !== null) {
                $hasJoined = true;
            }
        }

        return $hasJoined;
    }

    /**
     * A test's cookie is only half of a visitor: their conversions are
     * recorded against the visitor ID and its row in the test. Without them a
     * visitor kept their version but nothing they did counted.
     * - No visitor ID any more (it expired first, or was cleared), with a
     *   cookie from this test: a new ID, linked to the version they already
     *   see, and counted as a visitor of it. Their first ID's row can't be
     *   found again, so without counting this one a version could have more
     *   converted visitors than visitors (R13-F2)
     * - A visitor ID but no row, with a cookie from this test (a database
     *   restored from a backup made before they came, or their row couldn't
     *   be saved): linked to the version they already see, and counted
     * - Either, with a cookie from another test (a deleted test's handle
     *   reused on the same site), or from before 1.10.0 for a test created
     *   since, or for a version the guardrail switched off: they're new to
     *   this test (R14-C3, R17-JC-1)
     *
     * @return string|null Their version, or null to assign one
     */
    private function checkCookieHasVisitor(Test $test, string $variant): ?string
    {
        $visitorId = $this->getVisitorId();
        if (
            $visitorId !== null
            && VisitorRecord::find()->where(['testId' => $test->id, 'visitorId' => $visitorId])->exists()
        ) {
            if ($this->isReportingJoin) {
                ABTestCraft::getInstance()->tracking->forgetMissedVisitor($test, $variant, $visitorId);
            }
            return $variant;
        }

        // Linked to the version they see only if their cookie is from this test (not an old cookie, or one from a
        // deleted test whose handle was reused) and that version still gets visitors: a version the guardrail
        // switched off gains none (R14-C3). Otherwise they're new to the test.
        $code = $this->getTestCode($test);
        [, $cookieCode, $came] = $this->splitCookieValue($this->getRawTestCookie($test));
        // A cookie from before 1.10.0 has no code. 1.9.0 never renewed the visitor ID, so it often expired first:
        // for a test that was running before the update, the cookie is taken as this test's, or most of its
        // visitors were split again after the update, and many saw the other version (R17-JC-1).
        $fromThisTest = $cookieCode === null ? $this->predatesCookieCodes($test) : $cookieCode === $code;
        if ($code === null || !$fromThisTest || !$test->isVersionActive($variant)) {
            return null;
        }
        if ($visitorId === null) {
            $visitorId = StringHelper::UUID();
            $this->setVisitorIdCookie($visitorId);
        }
        $this->linkVisitor($test, $visitorId, $variant, $came);
        if ($cookieCode === null) {
            // With this test's code from now on
            $this->setVariantCookie($test, $variant);
        }

        return $variant;
    }

    /**
     * Whether the test was created before the site updated to 1.10.0, which came with codes in test cookies (cookies
     * without a code can be its own)
     */
    private function predatesCookieCodes(Test $test): bool
    {
        if ($test->dateCreated === null) {
            return false;
        }
        $applied = UpdateTime::of110();

        return $applied !== null && $test->dateCreated < new \DateTime($applied, new \DateTimeZone('UTC'));
    }

    /**
     * Counts a visitor just saved. If the count fails (today's stats locked), their record goes too, so their next
     * visit links and counts them in the version their cookie shows (checkCookieHasVisitor()). Otherwise the record
     * made them a known visitor who was never counted, and their purchases counted against too few visitors (R16-L2).
     *
     * @param array<string, string> $groups
     * @param bool $wasMissed Whether they weren't counted when they came (TrackingService::recordMissedVisitor()).
     *     They saw the page then, so it doesn't matter whether they're shown this one.
     */
    private function countNewVisitor(
        Test $test,
        VisitorRecord $record,
        string $variant,
        array $groups,
        bool $wasMissed = false,
    ): void {
        if ($this->countLater && !$wasMissed) {
            $this->uncounted[] = [$test, $record, $variant, $groups];
            return;
        }
        $tracking = ABTestCraft::getInstance()->tracking;
        if ($tracking->recordNewVisitor($test, $variant)) {
            ABTestCraft::getInstance()->segments->recordNewVisitor($test, $variant, $groups);
            if ($wasMissed) {
                $tracking->recordMissedVisitor($test, $variant, $record->visitorId);
            }
            return;
        }
        $this->forgetVisitor($test, $record);
    }

    private bool $countLater = false;

    /** @var array<array{0: Test, 1: VisitorRecord, 2: string, 3: array<string, string>}> */
    private array $uncounted = [];

    /**
     * Count the visitors recorded for a page that has now been shown
     */
    public function countNewVisitors(): void
    {
        $this->countLater = false;
        $uncounted = $this->uncounted;
        $this->uncounted = [];
        foreach ($uncounted as $visitor) {
            $this->countNewVisitor(...$visitor);
        }
    }

    /**
     * Take back the visitors recorded for a page that wasn't shown to them after all. Their cookie keeps the
     * version: the next view links and counts them in it (checkCookieHasVisitor()).
     */
    public function forgetUncountedVisitors(): void
    {
        $uncounted = $this->uncounted;
        $this->uncounted = [];
        foreach ($uncounted as [$test, $record]) {
            $this->forgetVisitor($test, $record);
        }
    }

    private function forgetVisitor(Test $test, VisitorRecord $record): void
    {
        try {
            $record->delete();
        } catch (\Throwable $e) {
            Craft::error("Couldn't remove an uncounted visitor for test {$test->id}: " . $e->getMessage(), __METHOD__);
        }
    }

    /**
     * Records a visitor in the version they already see, and counts them
     *
     * @param int|null $came When they came, if their browser put them in the test. That can be long ago: unless it
     *     reports it just now, they were missed then.
     */
    private function linkVisitor(Test $test, string $visitorId, string $variant, ?int $came): void
    {
        $record = new VisitorRecord();
        $record->testId = $test->id;
        $record->visitorId = $visitorId;
        $record->variant = $variant;
        $record->converted = false;
        if ($came !== null) {
            // (Anyone can change their cookies: it's while the test ran in any case)
            $came = min(time(), max($came, $test->startedAt?->getTimestamp() ?? 0));
            $record->dateCreated = Db::prepareDateForDb((new \DateTime())->setTimestamp($came));
        }
        $segments = ABTestCraft::getInstance()->segments;
        $groups = $segments->getCurrentGroupsToStore();
        $segments->applyToRecord($record, $groups);
        $saved = $this->saveVisitor($record);
        if (is_string($saved)) {
            return; // recorded by the visitor's parallel request
        }
        if ($saved) {
            $this->countNewVisitor($test, $record, $variant, $groups, $came !== null && !$this->isReportingJoin);
        } else {
            Craft::warning(
                "Couldn't link a visitor ID for test {$test->id}: " . json_encode($record->getErrors()),
                __METHOD__
            );
        }
    }

    /**
     * Save a new visitor record: true if saved, false if not valid, or the version already stored when the
     * visitor's parallel request recorded them first (R17-K2). That request's insert of the same test and visitor
     * made this one fail, the page then showed without the test, and the failure was logged as an error.
     */
    private function saveVisitor(VisitorRecord $record): bool|string
    {
        $db = Craft::$app->getDb();
        // Inside a transaction, a failed insert on Postgres would abort it: only the savepoint goes
        $savepoint = $db->getTransaction() !== null ? $db->beginTransaction() : null;
        try {
            $saved = $record->save();
            $savepoint?->commit();

            return $saved;
        } catch (\Throwable $e) {
            if ($savepoint?->getIsActive()) {
                $savepoint->rollBack();
            }
            if (!$e instanceof \yii\db\IntegrityException) {
                throw $e;
            }
            $stored = (new Query())
                ->select(['variant'])
                ->from(VisitorRecord::tableName())
                ->where(['testId' => $record->testId, 'visitorId' => $record->visitorId])
                ->scalar();
            if (!is_string($stored)) {
                throw $e;
            }

            return $stored;
        }
    }

    /**
     * The visitor's version from the database, when they have a visitor ID but
     * lost the test's own cookie (restoring the cookie)
     */
    private function getStoredVariant(Test $test): ?string
    {
        $visitorId = $this->getVisitorId();
        if ($visitorId === null) {
            return null;
        }

        $record = VisitorRecord::findOne(['testId' => $test->id, 'visitorId' => $visitorId]);
        if (!$record || !in_array($record->variant, $test->getVersionKeys(), true)) {
            return null;
        }

        $this->setVariantCookie($test, $record->variant);
        // Renewed with it: a test cookie outliving the visitor ID is how a
        // visitor lost their ID (R13-F2)
        $this->setVisitorIdCookie($visitorId);

        return $record->variant;
    }

    /**
     * Get the current visitor's variant for a test (if already assigned)
     */
    public function getVisitorVariant(Test $test): ?string
    {
        $variant = $this->splitCookieValue($this->getRawTestCookie($test))[0];

        if ($variant !== null && in_array($variant, $test->getVersionKeys(), true)) {
            return $variant;
        }

        return null;
    }

    /**
     * The test's cookie as sent: its version, since 1.10.0 a dot and the
     * test's code, and another dot and a time if the server didn't make it
     * (cookieOf())
     */
    private function getRawTestCookie(Test $test): ?string
    {
        return $this->getCookieValue($this->getTestCookieName($test));
    }

    /**
     * @return array{0: string|null, 1: string|null, 2: int|null} The version, the test's code, and when they came, if
     *     the visitor's browser made it
     */
    private function splitCookieValue(?string $value): array
    {
        if ($value === null || $value === '') {
            return [null, null, null];
        }
        $parts = explode('.', $value, 3);

        return [$parts[0], $parts[1] ?? null, isset($parts[2]) ? (int) $parts[2] : null];
    }

    /**
     * A short code for the test itself, kept in its cookie: a test restored
     * from a backup has the same one, a new test with a deleted test's handle
     * doesn't
     */
    private function getTestCode(Test $test): ?string
    {
        if ($test->uid === null || $test->uid === '') {
            return null;
        }

        return substr(str_replace('-', '', strtolower($test->uid)), 0, self::TEST_CODE_LENGTH);
    }

    /**
     * Assign a variant to the current visitor
     */
    public function assignVariant(Test $test): string
    {
        $visitorId = $this->getOrCreateVisitorId();
        // Renewed with each test, so it lasts as long as the newest test's cookie
        $this->setVisitorIdCookie($visitorId);

        // Check database for existing assignment
        $existingRecord = VisitorRecord::findOne([
            'testId' => $test->id,
            'visitorId' => $visitorId,
        ]);

        if ($existingRecord) {
            // Set cookie and return
            $this->setVariantCookie($test, $existingRecord->variant);
            return $existingRecord->variant;
        }

        // A version picked by the traffic split
        $variant = $this->pickAhead($test);
        unset($this->picked[(int) $test->id]);

        // Save to database
        $visitor = new Visitor();
        $visitor->testId = $test->id;
        $visitor->visitorId = $visitorId;
        $visitor->variant = $variant;

        $record = new VisitorRecord();
        $record->testId = $visitor->testId;
        $record->visitorId = $visitor->visitorId;
        $record->variant = $visitor->variant;
        $record->converted = false;

        // The visitor's groups now, for results by group
        $segments = ABTestCraft::getInstance()->segments;
        $groups = $segments->getCurrentGroupsToStore();
        $segments->applyToRecord($record, $groups);

        $saved = $this->saveVisitor($record);
        if (is_string($saved)) {
            // The visitor's parallel request (the page and its images, two tabs) recorded them first: that version
            $this->setVariantCookie($test, $saved);

            return $saved;
        }
        if ($saved) {
            $this->countNewVisitor($test, $record, $variant, $groups);
        } else {
            $errorMsg = "Failed to save visitor assignment for test {$test->id}: " .
                json_encode($record->getErrors());
            Craft::error($errorMsg, __METHOD__);
            // Still set cookie and return variant - the user should see the test
            // even if we couldn't persist their assignment (they're assigned again
            // on their next visit: checkCookieHasVisitor())
            Craft::warning("Visitor assignment not persisted - will be reassigned on next visit", __METHOD__);
        }

        // Set cookie
        $this->setVariantCookie($test, $variant);

        return $variant;
    }

    /**
     * Get or create a visitor ID
     */
    public function getOrCreateVisitorId(): string
    {
        $visitorId = $this->getCookieValue(self::VISITOR_ID_COOKIE);

        if (!$visitorId) {
            $visitorId = FailOpen::run('Joining overlapping first visits', fn() => $this->pendingVisit())
                ?? StringHelper::UUID();
            $this->setVisitorIdCookie($visitorId);
        }

        return $visitorId;
    }

    /**
     * Two tabs can both request their first tested page before either receives the visitor cookie.
     * Only coordinate when Craft already validated the same form cookie and the first visit matches.
     * Never create a form cookie here, store its value, or match people by time alone.
     */
    private function pendingVisit(bool $forget = false): ?string
    {
        $request = Craft::$app->getRequest();
        if (
            !$request instanceof \craft\web\Request || !$request->enableCookieValidation || !$request->enableCsrfCookie
        ) {
            return null;
        }
        $form = $request->getCookies()->getValue($request->csrfParam);
        $first = $_COOKIE[SegmentsService::FIRST_VISIT_COOKIE] ?? null;
        if (!is_string($form) || strlen($form) < 24 || (!$forget && (!is_string($first) || !ctype_digit($first)))) {
            return null;
        }
        $key = 'abtc.join.' . substr(hash('sha256', $request->getHostName() . ':' . $form), 0, 40);
        $mutex = Craft::$app->getMutex();
        if (!$mutex->acquire($key, 1)) {
            return null;
        }
        try {
            $cache = Craft::$app->getCache();
            if ($forget) {
                $cache->delete($key);

                return null;
            }
            $pending = $cache->get($key);
            if (is_array($pending) && $pending[0] === $first) {
                return $pending[1];
            }
            $id = StringHelper::UUID();
            $cache->set($key, [$first, $id], 5);

            return $id;
        } finally {
            $mutex->release($key);
        }
    }

    public function forgetPendingVisit(): void
    {
        FailOpen::run('Forgetting an overlapping visit', fn() => $this->pendingVisit(true));
    }

    /**
     * The current visitor's ID from their cookie, without creating one.
     * Null for visitors who were never assigned to a test.
     */
    public function getVisitorId(): ?string
    {
        return $this->getCookieValue(self::VISITOR_ID_COOKIE);
    }

    /**
     * Get visitor record for a test
     */
    public function getVisitorRecord(Test $test): ?VisitorRecord
    {
        $visitorId = $this->getVisitorId();

        if (!$visitorId) {
            return null;
        }

        return VisitorRecord::findOne([
            'testId' => $test->id,
            'visitorId' => $visitorId,
        ]);
    }

    /**
     * Pick a version by the traffic split: each version's share, among the
     * ones new visitors can still get (a variant the guardrail switched off
     * gets nobody new, and the others share its traffic)
     */
    public function pickVersion(Test $test): string
    {
        $shares = array_intersect_key($test->getTrafficShares(), array_flip($test->getActiveVersionKeys()));

        return self::pickWeighted($shares, random_int(1, max(1, array_sum($shares))));
    }

    /**
     * The key whose cumulative share covers $roll (1 to the sum of the shares)
     *
     * @param array<string, int> $shares
     */
    public static function pickWeighted(array $shares, int $roll): string
    {
        $total = 0;
        foreach ($shares as $key => $share) {
            $total += $share;
            if ($roll <= $total) {
                return (string) $key;
            }
        }

        return Test::VARIANT_CONTROL;
    }

    /**
     * Get the cookie name for a test
     */
    private function getTestCookieName(Test $test): string
    {
        // Include site ID to handle multi-site setups
        return self::VISITOR_COOKIE_PREFIX . $test->siteId . '_' . $test->handle;
    }

    private function getTestCookieValue(Test $test, string $variant): string
    {
        $code = $this->getTestCode($test);

        return $code === null ? $variant : $variant . '.' . $code;
    }

    /**
     * Set the variant cookie
     */
    private function setVariantCookie(Test $test, string $variant): void
    {
        $cookieName = $this->getTestCookieName($test);
        $duration = $this->getCookieDuration();
        $expires = time() + ($duration * 24 * 60 * 60);
        $value = $this->getTestCookieValue($test, $variant);

        setcookie($cookieName, $value, [
            'expires' => $expires,
            'path' => '/',
            'secure' => Craft::$app->getRequest()->getIsSecureConnection(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        // Also set in $_COOKIE for immediate availability
        $_COOKIE[$cookieName] = $value;
    }

    /**
     * Set the visitor ID cookie
     */
    private function setVisitorIdCookie(string $visitorId): void
    {
        // Once per web response (R13 J4: a first assignment sent the same Set-Cookie header twice)
        if (isset($this->visitorIdSent[$visitorId]) && !Craft::$app->getRequest()->getIsConsoleRequest()) {
            return;
        }
        $this->visitorIdSent[$visitorId] = true;
        $duration = $this->getCookieDuration();
        $expires = time() + ($duration * 24 * 60 * 60);

        setcookie(self::VISITOR_ID_COOKIE, $visitorId, [
            'expires' => $expires,
            'path' => '/',
            'secure' => Craft::$app->getRequest()->getIsSecureConnection(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        // Also set in $_COOKIE for immediate availability
        $_COOKIE[self::VISITOR_ID_COOKIE] = $visitorId;
    }

    /**
     * Set or renew the "in a test" marker cookie.
     * Not HttpOnly on purpose: the cache-safe page-visit beacon reads it to
     * decide whether to send anything. Its value is only "1".
     */
    private function setMarkerCookie(): void
    {
        setcookie(self::MARKER_COOKIE, '1', [
            'expires' => time() + ($this->getCookieDuration() * 24 * 60 * 60),
            'path' => '/',
            'secure' => Craft::$app->getRequest()->getIsSecureConnection(),
            'httponly' => false,
            'samesite' => 'Lax',
        ]);

        $_COOKIE[self::MARKER_COOKIE] = '1';
    }

    /**
     * Get cookie duration from settings, in days
     */
    public function getCookieDuration(): int
    {
        $settings = ABTestCraft::getInstance()->getSettings();
        return $settings->cookieDuration ?? 30;
    }

    /**
     * Get a cookie value using Craft's request abstraction
     * Falls back to $_COOKIE for console requests or when request is unavailable
     */
    private function getCookieValue(string $name): ?string
    {
        // Check if we're in a web request context
        if (!Craft::$app->getRequest()->getIsConsoleRequest()) {
            $cookies = Craft::$app->getRequest()->getCookies();
            $cookie = $cookies->get($name);
            if ($cookie !== null && is_string($cookie->value)) {
                return $this->validateCookieValue($name, $cookie->value);
            }
        }

        // Fallback to $_COOKIE for newly set cookies in same request
        // (Craft's cookie collection doesn't include cookies set via setcookie()).
        // A cookie named like `name[]` arrives as an array: ignore it, as if unset
        $value = $_COOKIE[$name] ?? null;

        return is_string($value) ? $this->validateCookieValue($name, $value) : null;
    }

    /**
     * Validate cookie value format to prevent injection attacks
     */
    private function validateCookieValue(string $name, string $value): ?string
    {
        // Validate visitor ID cookie (must be UUID format)
        if ($name === self::VISITOR_ID_COOKIE) {
            // UUID format: xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx (36 chars)
            if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i', $value)) {
                // Info, as anyone can send any cookie (see TrackController)
                Craft::info('Invalid visitor ID cookie format detected', __METHOD__);
                return null;
            }
            return $value;
        }

        if ($name === self::MARKER_COOKIE) {
            return $value === '1' ? $value : null;
        }

        // Validate test cookies: a version key, then (since 1.10.0) a dot and the test's code, then another dot and a
        // time if the visitor's browser made it
        if (str_starts_with($name, self::VISITOR_COOKIE_PREFIX)) {
            $hasForm = preg_match('/^\w+(\.[a-f0-9]{' . self::TEST_CODE_LENGTH . '}(\.\d{10})?)?$/D', $value) === 1;
            $version = $this->splitCookieValue($value)[0];
            if (!$hasForm || !in_array($version, [Test::VARIANT_CONTROL, ...Variant::KEYS], true)) {
                // Info, and without the value: it's whatever the request sent
                Craft::info('Invalid variant cookie value detected', __METHOD__);
                return null;
            }
            return $value;
        }

        // Unknown cookie type - return as-is
        return $value;
    }
}
