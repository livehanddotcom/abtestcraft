<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

use Craft;
use craft\elements\Entry;
use craft\events\TemplateEvent;
use craft\helpers\DateTimeHelper;
use craft\helpers\StringHelper;
use craft\services\TemplateCaches;
use craft\web\Request;
use DateTime;
use livehand\abtestcraft\models\Decision;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\models\Variant;

/**
 * The `{% cache %}` blocks of a tested page: a set for each version. Craft keeps blocks by address, or by a key for the
 * whole site, and every version of a page has the same address, so one visitor's version would be shown to everyone.
 * Without blocks, a tested page takes longer than any other: they hold what a site takes longest to make.
 *
 * This takes the place of Craft's service while such a page renders. The blocks are Craft's, with the version in their
 * keys. `enableTemplateCaching` is off all the same, for whatever else goes by it: another plugin's blocks have no
 * versions.
 */
final class VersionBlocks extends TemplateCaches
{
    /** Goes with Craft's cache tag of all orders on a block that has it: a page can't tell what the block looked for */
    public const ORDERS = 'abtestcraft.orders';

    /**
     * How long what has a block in it is right once the block's time is up, in seconds. (Craft says nothing of a time
     * that's here by the time it looks: with one second, that could be.)
     */
    private const OVER = 2;

    /** What the keys end in */
    private string $version = '';

    /** @var string[] The cache tags each block has, whatever it says it's made from */
    private array $tags = [];

    /** What was in this one's place, as Yii was told of it */
    private mixed $craftsOwn = null;

    /** The page that renders, as Craft was told of it */
    private ?TemplateEvent $render = null;

    /** @var array<string, Entry> The entries it was given for this version, by the variables they're in */
    private array $entries = [];

    /**
     * Whether blocks can be kept by version on the page that's about to render: when Craft's own service would keep
     * them. (Asked before the page is kept out of page caches: that switches them off.)
     */
    public static function areOn(): bool
    {
        $request = Craft::$app->getRequest();
        // (An answer to a form may have the visitor's own input in it, and got it from every block so far)
        if (!$request instanceof Request || !$request->getIsGet()) {
            return false;
        }
        $service = Craft::$app->getTemplateCaches();

        return Craft::$app->getConfig()->getGeneral()->enableTemplateCaching
            && $service::class === TemplateCaches::class
            && $service->getBehaviors() === []
            // How it's told once that blocks are on (blocksFor())
            && (new \ReflectionClass(TemplateCaches::class))->hasMethod('_isTemplateCachingEnabled');
    }

    /**
     * No blocks for the rest of this request, and nobody gets one that's being made just now. (Changing Craft's setting
     * isn't enough: its service looks at that once, the first time it's asked for a block.)
     */
    public static function switchOff(): void
    {
        $app = Craft::$app;
        $app->getConfig()->getGeneral()->enableTemplateCaching = false;
        $service = $app->has('templateCaches', true) ? $app->get('templateCaches') : null;
        if ($service instanceof self) {
            $service->version = '::' . StringHelper::randomString();
            $app->set('templateCaches', $service->craftsOwn);
        } elseif ($service !== null) {
            $definition = $app->getComponents()['templateCaches'] ?? null;
            // (An object can't be made again)
            if (!is_object($definition) || $definition instanceof \Closure) {
                $app->set('templateCaches', $definition);
            }
        }
    }

    /**
     * The page that's about to render was kept out of page caches: keep its blocks for whoever gets the same version
     *
     * @param TemplateEvent $render What the version was put into
     * @param \Closure(Test, string): ?Entry $variantEntry Finds a variant's entry
     */
    public static function keepFor(
        Decision $decision,
        Entry $page,
        TemplateEvent $render,
        \Closure $variantEntry,
    ): void {
        try {
            $blocks = self::blocksFor($decision, $page, $variantEntry);
            if ($blocks !== null) {
                $blocks->render = $render;
                $blocks->entries = self::entriesOf($render);
                $blocks->craftsOwn = Craft::$app->getComponents()['templateCaches'];
                Craft::$app->set('templateCaches', $blocks);
            }
        } catch (\Throwable $e) {
            FailOpen::log('Keeping the blocks of a tested page', $e);
        }
    }

    /** @param \Closure(Test, string): ?Entry $variantEntry */
    private static function blocksFor(Decision $decision, Entry $page, \Closure $variantEntry): ?self
    {
        $test = $decision->test;
        $version = self::versionOf($decision);
        $general = Craft::$app->getConfig()->getGeneral();
        // (Still on: a page like any other, as one that shows its test's winner to everyone)
        if ($test === null || $version === null || $general->enableTemplateCaching) {
            return null;
        }
        // Another one after every change to a test. (None when Craft's cache was just emptied.)
        $generation = TestedPages::generation((int) $page->siteId);
        if ($generation === null) {
            return null;
        }

        // The variant's page, when it's shown or stands above this one
        $variant = Variant::isVariantKey($decision->version) ? $variantEntry($test, (string) $decision->version) : null;
        $blocks = new self();
        $blocks->version = '::abtestcraft:' . implode(':', [
            $test->id,
            $decision->isCascaded() ? 'below' : 'page',
            $version,
            $variant?->id,
            // (Where servers don't share Craft's cache, one hears nothing of changes made on another)
            $test->dateUpdated?->getTimestamp(),
            $generation,
        ]);
        $ids = [$test->controlEntryId, $page->id, $variant?->id];
        $blocks->tags = array_map(static fn(int $id) => "element::$id", array_unique(array_filter($ids)));
        try {
            $general->enableTemplateCaching = true;
            // (Not in a preview, say)
            $isOn = \Closure::bind(
                fn(): bool => $this->_isTemplateCachingEnabled(false),
                $blocks,
                TemplateCaches::class,
            )();
        } finally {
            $general->enableTemplateCaching = false;
        }

        return $isOn ? $blocks : null;
    }

    private static function versionOf(Decision $decision): ?string
    {
        return $decision->sharedAs() ?? match (true) {
            $decision->previewLink !== null => null,
            // A winner that only its group gets. (One for everyone has Craft's own blocks.)
            $decision->kind === Decision::WINNER, $decision->kind === Decision::WINNER_NOT_FOR_VISITOR
                => $decision->kind,
            default => null,
        };
    }

    // Craft's own methods. (Declared to take anything: PHP stops at a class whose method takes less than the one it
    // stands in for, so a parameter that's new in some version of Craft would take down every tested page.)

    public function getTemplateCache(mixed ...$arguments): ?string
    {
        if (!$this->isAsDecided()) {
            return null;
        }
        $elements = Craft::$app->getElements();
        if (!$elements->getIsCollectingCacheInfo()) {
            return parent::getTemplateCache(...$this->withVersion($arguments));
        }

        // The block's tags, by themselves, before they go to what it's in
        $html = null;
        $elements->startCollectingCacheInfo();
        try {
            return $html = parent::getTemplateCache(...$this->withVersion($arguments));
        } finally {
            [$dependency, $seconds] = $elements->stopCollectingCacheInfo();
            if (in_array(ShoppingCart::TAG, $dependency->tags ?? [], true)) {
                $elements->collectCacheTags([self::ORDERS]);
            }
            if ($html !== null) {
                // A cache can have a block a moment longer than it's right: Redis counts from when it got it. Every
                // block says until when that is (startTemplateCache()), and Craft passes nothing on once that's over.
                $isOver = $seconds === null || $seconds >= self::longest();
                self::isRightFor($isOver ? self::OVER : max(self::OVER, $seconds));
            }
        }
    }

    public function startTemplateCache(mixed ...$arguments): void
    {
        if (!$this->isAsDecided()) {
            return;
        }
        // (Craft passes on how long a block is right only to what has a longer time already)
        self::isRightFor(self::longest() - 1);
        parent::startTemplateCache(...$arguments);
        self::isRightFor(self::longest() - 1);
        Craft::$app->getElements()->collectCacheTags($this->tags);
    }

    public function endTemplateCache(mixed ...$arguments): void
    {
        if (!$this->isAsDecided()) {
            return;
        }
        // `for 5 minutes` or `until`: also for a ready page the block is on, which Craft wouldn't tell
        $duration = $arguments['duration'] ?? $arguments[2] ?? null;
        $expiration = $arguments['expiration'] ?? $arguments[3] ?? null;
        $until = $duration !== null ? new DateTime($duration) : DateTimeHelper::toDateTime($expiration);
        if ($until instanceof DateTime) {
            Craft::$app->getElements()->setCacheExpiryDate($until);
        }
        parent::endTemplateCache(...$this->withVersion($arguments));
    }

    /** The block that's being made, or else what it's in, is right for this many seconds at most */
    private static function isRightFor(int $seconds): void
    {
        Craft::$app->getElements()->setCacheExpiryDate(new DateTime("+$seconds seconds"));
    }

    /** How long Craft keeps a block that says nothing else, in seconds (a year on a site without a limit) */
    private static function longest(): int
    {
        return (int) Craft::$app->getConfig()->getGeneral()->cacheDuration ?: 365 * 86400;
    }

    /**
     * Whether the page still shows what was decided. When the plugin fails after that, the original is put back in its
     * place: its blocks would be kept as the variant's. (While an update's files replace the old ones, PHP runs some of
     * both for seconds, and that's when it fails.)
     */
    private function isAsDecided(): bool
    {
        return $this->render !== null
            && array_intersect_key(self::entriesOf($this->render), $this->entries) === $this->entries;
    }

    /** @return array<string, Entry> */
    private static function entriesOf(TemplateEvent $render): array
    {
        return array_filter($render->variables, static fn(mixed $variable) => $variable instanceof Entry);
    }

    /**
     * @param array<int|string, mixed> $arguments As they were given to Craft's method, by position or by name
     * @return array<int|string, mixed>
     */
    private function withVersion(array $arguments): array
    {
        $arguments[array_key_exists('key', $arguments) ? 'key' : 0] .= $this->version;

        return $arguments;
    }
}
