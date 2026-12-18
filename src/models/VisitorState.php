<?php

declare(strict_types=1);

namespace livehand\abtestcraft\models;

/**
 * What the request says about one visitor in one test, read without writing anything
 * (AssignmentService::findVisitor()). AssignmentService::commit() then acts on it, so the visitor's row is looked up
 * once per view.
 */
final class VisitorState
{
    /**
     * @param string|null $cookieVersion The version in the test's cookie, when it's one of the test's versions
     * @param string|null $cookieCode The test's code in that cookie (null for a cookie from before 1.10.0)
     * @param string|null $visitorId The visitor ID cookie
     * @param bool $hasRow Whether the visitor ID has a row in this test
     * @param string|null $rowVersion That row's version
     */
    public function __construct(
        public readonly ?string $cookieVersion,
        public readonly ?string $cookieCode,
        public readonly ?string $visitorId,
        public readonly bool $hasRow,
        public readonly ?string $rowVersion,
    ) {
    }
}
