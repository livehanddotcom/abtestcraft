<?php

declare(strict_types=1);

namespace livehand\abtestcraft\cloudflare;

use craft\web\Request;
use craft\web\Response;
use livehand\abtestcraft\helpers\LastHandler;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\services\ReadyPagesService;
use yii\base\Event;

/**
 * A request of the plugin's own check (Probe) as the site sees it. It's answered with the page, as any bot's or in one
 * of the test's versions, and with a header that says what the site saw. It's nobody's visit: nothing is assigned or
 * counted, and no cookie is set.
 */
final class ProbeVisit
{
    /**
     * On the check's requests, signed for the page they're for. On the answers: the copy that was asked for, a number
     * that's new in each, and what else the site saw (IS_PRIVATE, HAS_QUERY, which version it was)
     */
    public const HEADER = 'X-ABTestCraft-Check';

    /** The site says that the page is only for one visitor */
    public const IS_PRIVATE = 'private';

    /** What was added to the page's address got to the site */
    public const HAS_QUERY = 'query';

    /** How long Cloudflare may keep an answer: for the check, and then it's gone from wherever a zone has put it */
    private const KEPT = 'public, max-age=30, stale-if-error=0';

    /**
     * @param string $asked The copy it asks for, by what the rules made of its address: '' for none
     * @param int|null $version Which of the test's versions it wants to see, counted from 0. Null for what bots get.
     * @param array<array-key, string> $says What the site saw of the request
     */
    private function __construct(
        private readonly string $asked,
        private readonly ?int $version,
        private array $says,
    ) {
    }

    /**
     * What the check seals for a request: it only holds for this page
     *
     * @param string $query What the request adds to the page's address, with its question mark
     */
    public static function seal(string $address, string $query = '', ?int $version = null): string
    {
        return Seal::on(self::pageOf($address) . $query . ($version === null ? '' : "#$version"));
    }

    /**
     * Null for anyone else's request. Asked before anything reads it, so that nothing on the page can depend on it.
     */
    public static function of(Request $request): ?self
    {
        $seal = $request->getHeaders()->get(self::HEADER);
        [$for, $version] = explode('#', is_string($seal) ? (string) Seal::open($seal) : '', 2) + [1 => null];
        [$page, $query] = explode('?', $for, 2) + [1 => ''];
        if ($page === '' || $page !== self::pageOf($request->getHostInfo() . $request->getUrl())) {
            return null;
        }
        $request->getHeaders()->remove(self::HEADER);
        unset($_SERVER['HTTP_' . strtoupper(strtr(self::HEADER, '-', '_'))]);
        $asked = $_GET[Rules::PARAM] ?? '';
        $isName = is_string($asked) && preg_match('/^(?:[ef][a-f0-9]{19}|ra?\d)$/D', $asked) === 1;
        $hasQuery = $request->getHeaders()->get(NewVisitorRules::QUERY_HEADER) === "?$query";
        $visit = new self(
            $isName ? $asked : '',
            $version === null ? null : (int) $version,
            $hasQuery ? [self::HAS_QUERY] : [],
        );
        Event::on(Response::class, Response::EVENT_AFTER_PREPARE, static function (Event $event) use ($visit): void {
            $response = $event->sender;
            if ($response instanceof Response) {
                LastHandler::add($response, 'Answering the Cloudflare check', static fn() => $visit->answer($response));
            }
        });

        return $visit;
    }

    /** Whether it wants to see a version, and not what any bot gets */
    public function isOfVersion(): bool
    {
        return $this->version !== null;
    }

    /** The version it wants to see on a page of this test, if there are that many */
    public function versionOf(Test $test): ?string
    {
        $versions = $this->version === null ? [] : ReadyPagesService::versionsOf($test);
        $version = $versions[$this->version] ?? null;
        if ($version !== null) {
            // (A page can be decided twice in a request)
            $this->says['version'] = $this->version + 1 . '/' . count($versions);
        }

        return $version;
    }

    /** The page, for the check. What it says about caching is only changed at the address of a copy. */
    private function answer(Response $response): void
    {
        $headers = $response->getHeaders();
        if (self::isPrivate(implode(',', (array) $headers->get('Cache-Control', [], false)))) {
            $this->says[] = self::IS_PRIVATE;
        }
        if (str_starts_with($this->asked, 'e') && $response->getStatusCode() === 200) {
            Caching::allow($response, self::KEPT);
        } elseif ($this->asked !== '') {
            $headers->set('Cache-Control', 'private, no-cache')->set(Caching::HEADER, 'no-store');
        }
        $says = array_values($this->says);
        $headers->set(self::HEADER, implode('.', [$this->asked, bin2hex(random_bytes(8)), ...$says]));
    }

    /** Whether a page's Cache-Control says it's only for one visitor */
    public static function isPrivate(string $caching): bool
    {
        return preg_match('/\b(private|no-store)\b/i', $caching) === 1;
    }

    private static function pageOf(string $url): string
    {
        return Address::host($url) . Address::path($url);
    }
}
