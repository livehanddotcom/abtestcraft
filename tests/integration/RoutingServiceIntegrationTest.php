<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\elements\Entry;
use craft\events\TemplateEvent;
use craft\models\Section;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\services\RoutingService;

/**
 * What a page's template is given for a variant's visitors (the pages themselves: FrontEndIntegrationTest)
 */
class RoutingServiceIntegrationTest extends Unit
{
    private Entry $page;
    private Entry $variant;

    protected function _before(): void
    {
        foreach (['page' => 'original-page', 'variant' => 'variant-page'] as $property => $slug) {
            $entry = Entry::find()->section('pages')->slug($slug)->status(null)->one();
            if (!$entry) {
                $this->markTestSkipped('Needs the Pages section from tests/ci/seed.php');
            }
            $this->$property = $entry;
        }
    }

    /**
     * R20-P1: a Single's template reading the page from the variable Craft names after its section got the original
     */
    public function testASinglesOwnVariableIsTheVariant(): void
    {
        $section = $this->page->getSection();
        $general = Craft::$app->getConfig()->getGeneral();
        [$type, $preload] = [$section->type, $general->preloadSingles];
        try {
            $general->preloadSingles = true;
            $this->assertSame(['entry'], array_keys($this->swapped()->variables), 'A Channel has no such variable');

            $section->type = Section::TYPE_SINGLE;
            $variables = $this->swapped()->variables;
            $this->assertSame([$this->variant->id, $this->variant->id], [$variables['entry']->id, $variables['pages']->id ?? null]);

            // The site's own variable with that name stays, and without the setting there's none
            $own = $this->swapped(['entry' => $this->page, 'pages' => 'the site\'s own']);
            $this->assertSame('the site\'s own', $own->variables['pages']);
            $general->preloadSingles = false;
            $this->assertSame(['entry'], array_keys($this->swapped()->variables));
        } finally {
            $section->type = $type;
            $general->preloadSingles = $preload;
        }
    }

    /**
     * R20-P2: a template a module chose for the page was replaced with the section's, for the variant's visitors only
     */
    public function testATemplateChosenForThePageStays(): void
    {
        $this->assertSame('_module/chosen', $this->swapped()->template);

        // A variant entry from a section with another template has its own
        $settings = $this->variant->getSection()->getSiteSettings()[$this->variant->siteId];
        $section = Craft::$app->getEntries()->getSectionByHandle('guides');
        $this->assertNotNull($section);
        $guides = $section->getSiteSettings()[$this->variant->siteId];
        $guide = new Entry([
            'id' => 2000000001,
            'sectionId' => $section->id,
            'typeId' => $section->getEntryTypes()[0]->id,
            'siteId' => $this->variant->siteId,
        ]);
        $before = $guides->template;
        try {
            $guides->template = '_guides/other';
            $this->assertNotSame($settings->template, $guides->template);
            $this->variant = $guide;
            $this->assertSame('_guides/other', $this->swapped()->template);
        } finally {
            $guides->template = $before;
        }
    }

    /** The page's template event, after the variant took the page's place */
    private function swapped(?array $variables = null): TemplateEvent
    {
        $routing = new RoutingService();
        (new \ReflectionProperty($routing, 'controlEntry'))->setValue($routing, $this->page);
        $test = new Test();
        $test->id = 2000000000;
        $test->siteId = (int) $this->page->siteId;
        $test->controlEntryId = (int) $this->page->id;
        // (The page's variant entries are the decider's since 1.11.0: emptied again after the swap)
        $decider = ABTestCraft::getInstance()->decider;
        (new \ReflectionProperty($decider, 'variantEntries'))
            ->setValue($decider, ["{$test->id}:" . Test::VARIANT_VARIANT => clone $this->variant]);

        $event = new TemplateEvent(['template' => '_module/chosen', 'variables' => $variables ?? ['entry' => $this->page]]);
        try {
            (new \ReflectionMethod($routing, 'swapToVariant'))->invoke($routing, $event, $test, Test::VARIANT_VARIANT);
        } finally {
            $decider->forgetVariantEntries();
        }

        return $event;
    }
}
