<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\StringHelper;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\helpers\UpdateTime;
use livehand\abtestcraft\helpers\VisitorGroups;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\models\Variant;
use livehand\abtestcraft\models\Visitor;
use livehand\abtestcraft\models\VisitorState;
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
        return $this->commit($test, $this->findVisitor($test), $mayJoin, $countLater);
    }

    /**
     * What the request says about the visitor in this test: their cookies, and their row if they have a visitor ID.
     * Writes nothing (a cookie that isn't valid can be logged).
     */
    public function findVisitor(Test $test): VisitorState
    {
        [$version, $code] = $this->splitCookieValue($this->getRawTestCookie($test));
        $visitorId = $this->getVisitorId();
        $row = false;
        if ($visitorId !== null) {
            $row = (new Query())
                ->select(['variant'])
                ->from(VisitorRecord::tableName())
                ->where(['testId' => $test->id, 'visitorId' => $visitorId])
                ->scalar();
        }

        return new VisitorState(
            $version !== null && in_array($version, $test->getVersionKeys(), true) ? $version : null,
            $code,
            $visitorId,
            $row !== false && $row !== null,
            is_string($row) ? $row : null,
        );
    }

    /**
     * The visitor's version, given what findVisitor() read: getOrAssignVariant() in two steps, with its cookies and
     * rows written here, in the same order
     *
     * @param bool $mayJoin Whether someone new to the test joins it now (null for them otherwise)
     * @param bool $countLater A new visitor is recorded, and counted with countNewVisitors() once the page has shown
     */
    public function commit(Test $test, VisitorState $state, bool $mayJoin = true, bool $countLater = false): ?string
    {
        try {
            return $this->commitVisitor($test, $state, $mayJoin, $countLater);
        } finally {
            $this->readRow = null;
        }
    }

    /**
     * @var array{0: int, 1: string, 2: string|null}|null The visitor's row in a test as commit() last read it (test,
     *      visitor ID, version): assignVariant() needn't look again
     */
    private ?array $readRow = null;

    private function commitVisitor(Test $test, VisitorState $state, bool $mayJoin, bool $countLater): ?string
    {
        $this->countLater = $countLater;
        $variant = $state->cookieVersion;
        if ($variant !== null) {
            $variant = $this->checkCookieHasVisitor($test, $variant, $state);
        }
        if ($variant !== null) {
            $this->setVariantCookie($test, $variant);
            $this->setVisitorIdCookie($this->getOrCreateVisitorId());
        }
        $variant ??= $this->getStoredVariant($test, $state);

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
    private function checkCookieHasVisitor(Test $test, string $variant, VisitorState $state): ?string
    {
        $visitorId = $state->visitorId;
        if ($visitorId !== null && $state->hasRow) {
            return $variant;
        }

        // Linked to the version they see only if their cookie is from this test (not an old cookie, or one from a
        // deleted test whose handle was reused) and that version still gets visitors: a version the guardrail
        // switched off gains none (R14-C3). Otherwise they're new to the test.
        $code = $this->getTestCode($test);
        $cookieCode = $state->cookieCode;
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
        $this->linkVisitor($test, $visitorId, $variant);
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
     */
    private function countNewVisitor(Test $test, VisitorRecord $record, string $variant, array $groups): void
    {
        if ($this->countLater) {
            $this->uncounted[] = [$test, $record, $variant, $groups];
            return;
        }
        if (ABTestCraft::getInstance()->tracking->recordNewVisitor($test, $variant)) {
            ABTestCraft::getInstance()->segments->recordNewVisitor($test, $variant, $groups);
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
     */
    private function linkVisitor(Test $test, string $visitorId, string $variant): void
    {
        $record = new VisitorRecord();
        $record->testId = $test->id;
        $record->visitorId = $visitorId;
        $record->variant = $variant;
        $record->converted = false;
        $segments = ABTestCraft::getInstance()->segments;
        $groups = $segments->getCurrentGroupsToStore();
        $segments->applyToRecord($record, $groups);
        $saved = $this->saveVisitor($record);
        if (is_string($saved)) {
            return; // recorded by the visitor's parallel request
        }
        if ($saved) {
            $this->countNewVisitor($test, $record, $variant, $groups);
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
    private function getStoredVariant(Test $test, VisitorState $state): ?string
    {
        $visitorId = $state->visitorId;
        if ($visitorId === null) {
            return null;
        }
        // Without a row when findVisitor() looked, it's looked for again (as before 1.11.0): the visitor's other tab
        // can have saved one since
        $version = $state->hasRow ? $state->rowVersion : $this->findRowVersion($test, $visitorId);
        $this->readRow = [(int) $test->id, $visitorId, $version];
        if ($version === null || !in_array($version, $test->getVersionKeys(), true)) {
            return null;
        }

        $this->setVariantCookie($test, $version);
        // Renewed with it: a test cookie outliving the visitor ID is how a
        // visitor lost their ID (R13-F2)
        $this->setVisitorIdCookie($visitorId);

        return $version;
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
     * The test's cookie as sent: its version, and since 1.10.0 a dot and the
     * test's code
     */
    private function getRawTestCookie(Test $test): ?string
    {
        return $this->getCookieValue($this->getTestCookieName($test));
    }

    /**
     * @return array{0: string|null, 1: string|null} The version and the test's code
     */
    private function splitCookieValue(?string $value): array
    {
        if ($value === null || $value === '') {
            return [null, null];
        }
        $parts = explode('.', $value, 2);

        return [$parts[0], $parts[1] ?? null];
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
     * The version in the visitor's row in a test, if they have one
     */
    private function findRowVersion(Test $test, string $visitorId): ?string
    {
        $version = (new Query())
            ->select(['variant'])
            ->from(VisitorRecord::tableName())
            ->where(['testId' => $test->id, 'visitorId' => $visitorId])
            ->scalar();

        return is_string($version) ? $version : null;
    }

    /**
     * Assign a variant to the current visitor
     */
    public function assignVariant(Test $test): string
    {
        $visitorId = $this->getOrCreateVisitorId();
        // Renewed with each test, so it lasts as long as the newest test's cookie
        $this->setVisitorIdCookie($visitorId);

        // Check database for existing assignment (read just before by commit(), unless the visitor ID is new: one
        // from the visitor's overlapping first visit can have a row)
        $readRow = $this->readRow;
        $existing = $readRow !== null && $readRow[0] === (int) $test->id && $readRow[1] === $visitorId
            ? $readRow[2]
            : $this->findRowVersion($test, $visitorId);

        if (is_string($existing)) {
            // Set cookie and return
            $this->setVariantCookie($test, $existing);
            return $existing;
        }

        // A version picked by the traffic split
        $variant = $this->pickVersion($test);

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

    /**
     * Set the variant cookie
     */
    private function setVariantCookie(Test $test, string $variant): void
    {
        $cookieName = $this->getTestCookieName($test);
        $duration = $this->getCookieDuration();
        $expires = time() + ($duration * 24 * 60 * 60);
        $code = $this->getTestCode($test);
        $value = $code === null ? $variant : $variant . '.' . $code;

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
     * Get cookie duration from settings
     */
    private function getCookieDuration(): int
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

        // Validate test cookies: a version key, then (since 1.10.0) a dot and the test's code
        if (str_starts_with($name, self::VISITOR_COOKIE_PREFIX)) {
            [$version, $code] = $this->splitCookieValue($value);
            if (
                !in_array($version, [Test::VARIANT_CONTROL, ...Variant::KEYS], true)
                || ($code !== null && !preg_match('/^[a-f0-9]{' . self::TEST_CODE_LENGTH . '}$/', $code))
            ) {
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
