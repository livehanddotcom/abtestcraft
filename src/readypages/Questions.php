<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use Craft;
use craft\web\Request;
use yii\web\Request as BaseRequest;

/**
 * What's asked about a visitor while their page is made: which of their headers and cookies. Two visitors who'd
 * answer all of it alike get the same page, as it has nothing else to choose by (SeenPages).
 *
 * Craft's request keeps headers and cookies in collections. Those are replaced by ones that tell when they're looked
 * into. What code asks PHP itself (`$_SERVER['HTTP_DNT']`) is found by AskingCode.
 */
final class Questions
{
    /** When it can't be told what was asked */
    public const ALL = ['mobile', 'header *', 'server *', 'cookie *', 'parameter *'];

    /** A question nobody has an answer to: a page asked more than is kept (SeenPages) */
    public const TOO_MANY = 'too many';

    /** What a page can look at without that being noticed, so that it always counts as asked (Traits) */
    public const UNNOTICED = 'unnoticed';

    /**
     * Code looks at a parameter that ads add to an address, and could choose something by it: `ad utm_source`, `ad *`.
     * For copies at Cloudflare, where nobody looks at the address again. For ready pages, `parameter utm_source`
     * counts, which is there as well: also where the name is only mentioned, and where a package asks that doesn't
     * choose anything by it (AskingCode).
     */
    public const AD = 'ad';

    /** A name longer than this counts as all of them */
    private const MAX_NAME = 60;

    /** Files that only pass a question on: it's their caller's */
    private const PASSING_ON = '~/(?:readypages/Asked\w+|web/(?:Request|\w+Collection)|base/(?:Component|BaseObject))'
        . '\.php$~';

    /**
     * Whoever's signed in gets no ready page, nor does anyone with a cart: what these look for doesn't matter for
     * the others (PageRequest, ShoppingCart)
     */
    private const NOT_FOR_THE_PAGE = '~/(?:cms/src|yii2)/web/User\.php$|/commerce/src/services/Carts\.php$~';

    /** The same for the visitor's IP address (VisitorIp) and for the form token (CsrfToken) */
    private const HANDLED = ['getUserIP', 'getCsrfToken', 'validateCsrfToken'];

    /** What Craft's request remembers once it was asked, and won't look up again */
    private const REMEMBERED = [
        '_languages' => 'header accept-language', '_contentTypes' => 'header accept', '_isMobileBrowser' => 'mobile',
        '_isMobileOrTabletBrowser' => 'mobile',
    ];

    /** Whoever wants to know now */
    public static ?self $listener = null;

    /** @var array<string, true> */
    private array $asked = [];

    /** How many files PHP had loaded before: what was asked in those isn't known */
    private int $loadedBefore;

    private function __construct(private readonly Request $request)
    {
        $this->loadedBefore = count(get_included_files());
        try {
            $this->replaceCollections();
        } catch (\Throwable) {
            // (Another request than Craft's own)
            $this->asked = array_fill_keys(self::ALL, true);
        }
    }

    /** From now on, for this request */
    public static function listen(Request $request): self
    {
        self::$listener = null;

        return self::$listener = new self($request);
    }

    public function isAbout(Request $request): bool
    {
        return $this->request === $request;
    }

    /** @param string|null $name Null when all of them were looked at */
    public static function note(string $of, mixed $name = null): void
    {
        $listener = self::$listener;
        if ($listener === null) {
            return;
        }
        $isKept = is_scalar($name) && strlen((string) $name) <= self::MAX_NAME;
        $name = $isKept ? (string) $name : '*';
        $question = "$of " . ($of === 'header' ? strtolower($name) : $name);
        if (!isset($listener->asked[$question])) {
            $question = self::askedByThePage($question);
            if ($question !== null) {
                $listener->asked[$question] = true;
            }
        }
    }

    /** @return string[] */
    public function asked(): array
    {
        return array_map('strval', array_keys($this->asked));
    }

    /** @return string[] PHP files that ran before anyone listened */
    public function filesBefore(): array
    {
        return array_slice(get_included_files(), 0, $this->loadedBefore);
    }

    /**
     * What Craft takes the visitor's browser for: as a phone, and as a phone or tablet. It's made to forget that it
     * was asked, or it wouldn't be noticed when a page asks.
     */
    public static function isMobile(Request $request): string
    {
        $answer = (int) $request->isMobileBrowser() . (int) $request->isMobileBrowser(true);
        foreach (['_isMobileBrowser', '_isMobileOrTabletBrowser'] as $memory) {
            $property = self::memory($memory);
            $property?->setValue($request, null);
            if ($property === null && self::$listener !== null) {
                self::$listener->asked['mobile'] = true;
            }
        }

        return $answer;
    }

    /** The question as it's kept, or null when it wasn't asked for the page */
    private static function askedByThePage(string $question): ?string
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 16) as $call) {
            if (in_array($call['function'], self::HANDLED, true)) {
                return null;
            }
            if ($call['function'] === 'isMobileBrowser') {
                $question = 'mobile';
            }
            $file = strtr($call['file'] ?? '', '\\', '/');
            if ($file !== '' && $file !== strtr(__FILE__, '\\', '/') && preg_match(self::PASSING_ON, $file) !== 1) {
                $isOurs = str_starts_with($file, strtr(dirname(__DIR__), '\\', '/') . '/');

                return $isOurs || preg_match(self::NOT_FOR_THE_PAGE, $file) === 1 ? null : $question;
            }
        }

        return $question;
    }

    private function replaceCollections(): void
    {
        $request = $this->request;
        foreach (self::REMEMBERED as $memory => $question) {
            if (self::memory($memory)?->getValue($request) !== null) {
                $this->asked[$question] = true;
            }
        }
        $headers = new AskedHeaders();
        $headers->fromArray($request->getHeaders()->toOriginalArray());
        $cookies = new AskedCookies($request->getCookies()->toArray(), ['readOnly' => true]);
        $raw = new \ReflectionProperty(Request::class, '_rawCookies');
        $lookUp = new \ReflectionMethod($request, 'loadRawCookies');
        $rawCookies = $raw->isInitialized($request)
            ? new AskedCookies($raw->getValue($request)->toArray(), ['readOnly' => true])
            : new AskedCookies([], ['readOnly' => true, 'source' => static fn(): array => $lookUp->invoke($request)]);
        (new \ReflectionProperty(BaseRequest::class, '_headers'))->setValue($request, $headers);
        (new \ReflectionProperty(BaseRequest::class, '_cookies'))->setValue($request, $cookies);
        $raw->setValue($request, $rawCookies);
        $isReplaced = $request->getHeaders() === $headers && $request->getCookies() === $cookies
            && $request->getRawCookies() === $rawCookies;
        if (!$isReplaced) {
            throw new \LogicException('The request keeps its headers and cookies elsewhere.');
        }
    }

    private static function memory(string $name): ?\ReflectionProperty
    {
        foreach ([Request::class, BaseRequest::class] as $class) {
            if ((new \ReflectionClass($class))->hasProperty($name)) {
                return new \ReflectionProperty($class, $name);
            }
        }

        return null;
    }
}
