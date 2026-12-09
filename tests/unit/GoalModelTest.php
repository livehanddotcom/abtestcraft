<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;
use livehand\abtestcraft\models\Goal;

/**
 * Goal matching used by server-side counting (form and page-visit goals)
 */
class GoalModelTest extends Unit
{
    public function testConfigProblemNamesWhatsMissing(): void
    {
        $this->assertNotNull(Goal::configProblem(Goal::TYPE_PAGE, []));
        $this->assertNotNull(Goal::configProblem(Goal::TYPE_PAGE, ['pageUrl' => ' ']));
        $this->assertNull(Goal::configProblem(Goal::TYPE_PAGE, ['pageUrl' => '/thank-you']));
        $this->assertNotNull(Goal::configProblem(Goal::TYPE_CUSTOM, ['eventName' => '']));
        $this->assertNotNull(Goal::configProblem(Goal::TYPE_CUSTOM, ['eventName' => ' , ']));
        $this->assertNull(Goal::configProblem(Goal::TYPE_CUSTOM, ['eventName' => 'signup, demo']));
        $this->assertNull(Goal::configProblem(Goal::TYPE_CUSTOM, ['eventNames' => ['signup']]));
        $this->assertNotNull(Goal::configProblem(Goal::TYPE_CUSTOM, ['eventNames' => ['', ' ']]));

        // Either way, the same names (the form shows them, the tracking script gets them)
        $listed = new Goal(['goalType' => Goal::TYPE_CUSTOM, 'config' => ['eventNames' => ['signup', 'demo']]]);
        $this->assertSame('signup, demo', $listed->getEventName());
        $this->assertSame(['signup', 'demo'], $listed->toJsConfig()['config']['eventNames']);
        $typed = new Goal(['goalType' => Goal::TYPE_CUSTOM, 'config' => ['eventName' => 'signup, ,demo']]);
        $this->assertSame(['signup', 'demo'], $typed->getEventNames());
        $this->assertNull(Goal::configProblem(Goal::TYPE_PHONE, []));

        $this->assertNotNull(Goal::configProblem(Goal::TYPE_DOWNLOAD, ['extensions' => '']));
        $this->assertNotNull(Goal::configProblem(Goal::TYPE_DOWNLOAD, ['extensions' => [' ', '.']]));
        $this->assertNull(Goal::configProblem(Goal::TYPE_DOWNLOAD, ['extensions' => ['pdf']]));
        $this->assertNull(Goal::configProblem(Goal::TYPE_DOWNLOAD, []), 'No list: the default extensions');

        // Only an enabled goal needs it
        $goal = new Goal(['testId' => 1, 'goalType' => Goal::TYPE_PAGE, 'isEnabled' => true, 'config' => []]);
        $this->assertFalse($goal->validate());
        $goal->isEnabled = false;
        $this->assertTrue($goal->validate());
    }

    public function testDownloadExtensionsAreComparedLowercaseWithoutDots(): void
    {
        $this->assertSame(['pdf', 'docx', 'zip'], Goal::normalizeExtensions('PDF, .docx, *.zip, , pdf'));
        $this->assertSame(['pdf'], Goal::normalizeExtensions([' .PDF ']));

        // Saved before this: the script still gets them lowercase
        $goal = new Goal(['goalType' => Goal::TYPE_DOWNLOAD, 'config' => ['extensions' => ['PDF', '.Zip']]]);
        $this->assertSame(['pdf', 'zip'], $goal->toJsConfig()['config']['extensions']);
        $this->assertSame(Goal::DEFAULT_EXTENSIONS, (new Goal(['goalType' => Goal::TYPE_DOWNLOAD]))->getFileExtensions());
    }

    public function testCoversFormWithSelectedForms(): void
    {
        $goal = $this->formGoal(['freeform:contact', 'formie:quote']);

        $this->assertTrue($goal->hasSelectedForms());
        $this->assertTrue($goal->coversForm('freeform', 'contact'));
        $this->assertTrue($goal->coversForm('formie', 'quote'));
        $this->assertFalse($goal->coversForm('formie', 'contact'));
        $this->assertFalse($goal->coversForm('freeform', 'newsletter'));
    }

    public function testCoversAnyFormWhenNoneSelected(): void
    {
        $goal = $this->formGoal([]);

        $this->assertFalse($goal->hasSelectedForms());
        $this->assertTrue($goal->coversForm('freeform', 'anything'));
        $this->assertTrue($goal->coversForm('formie', 'anything'));
    }

    /**
     * Same rules as the tracking script's urlMatchesPath()
     */
    public function testMatchesPageUrlExact(): void
    {
        $goal = $this->pageGoal('/thank-you', Goal::MATCH_EXACT);

        $this->assertTrue($goal->matchesPageUrl('https://example.com/thank-you'));
        $this->assertTrue($goal->matchesPageUrl('https://example.com/Thank-You?ref=form#top'));
        $this->assertTrue($goal->matchesPageUrl('/thank-you'));
        $this->assertFalse($goal->matchesPageUrl('https://example.com/thank-you/extra'));
        $this->assertFalse($goal->matchesPageUrl('https://example.com/contact'));
    }

    /**
     * Craft's own URLs with omitScriptNameInUrls off, and with addTrailingSlashesToUrls on, are the same page
     */
    public function testCraftsScriptNameAndTrailingSlashUrlsMatch(): void
    {
        $goal = $this->pageGoal('/thank-you', Goal::MATCH_EXACT);

        $this->assertTrue($goal->matchesPageUrl('https://example.com/index.php?p=thank-you'));
        $this->assertTrue($goal->matchesPageUrl('https://example.com/index.php?ref=x&p=thank-you'));
        $this->assertTrue($goal->matchesPageUrl('https://example.com/index.php/thank-you'));
        $this->assertTrue($goal->matchesPageUrl('https://example.com/thank-you/'));
        $this->assertTrue($goal->matchesPageUrl('https://example.com/fr/index.php?p=thank-you', '/fr/'));
        $this->assertTrue($this->pageGoal('/thank-you/', Goal::MATCH_EXACT)->matchesPageUrl('https://example.com/thank-you'));
        $this->assertFalse($goal->matchesPageUrl('https://example.com/index.php?p=contact'));
        $this->assertFalse($goal->matchesPageUrl('https://example.com/index.php'));
        $this->assertTrue($this->pageGoal('/', Goal::MATCH_EXACT)->matchesPageUrl('https://example.com/index.php'));
        $this->assertTrue($this->pageGoal('/shop/checkout', Goal::MATCH_STARTS_WITH)->matchesPageUrl('https://example.com/index.php?p=shop/checkout/complete'));
    }

    public function testMatchesPageUrlStartsWithAndContains(): void
    {
        $startsWith = $this->pageGoal('/shop/checkout', Goal::MATCH_STARTS_WITH);
        $this->assertTrue($startsWith->matchesPageUrl('https://example.com/shop/checkout/complete'));
        $this->assertFalse($startsWith->matchesPageUrl('https://example.com/en/shop/checkout'));

        $contains = $this->pageGoal('confirmed', Goal::MATCH_CONTAINS);
        $this->assertTrue($contains->matchesPageUrl('https://example.com/booking/confirmed/123'));
        $this->assertFalse($contains->matchesPageUrl('https://example.com/booking?status=confirmed'));
    }

    public function testGoalUrlWithHostIsComparedByPath(): void
    {
        $goal = $this->pageGoal('https://example.com/thank-you', Goal::MATCH_EXACT);

        $this->assertTrue($goal->matchesPageUrl('https://www.example.org/thank-you'));
    }

    /**
     * A test on a site under a path (/fr/) can use the site's own paths
     */
    public function testGoalMatchesRelativeToTheSitePath(): void
    {
        $goal = $this->pageGoal('/thank-you', Goal::MATCH_EXACT);
        $this->assertTrue($goal->matchesPageUrl('https://example.com/fr/thank-you', 'fr'));
        $this->assertTrue($goal->matchesPageUrl('https://example.com/fr/thank-you', '/fr/'));
        $this->assertFalse($goal->matchesPageUrl('https://example.com/fr/thank-you'), 'Without the site path');
        $this->assertFalse($goal->matchesPageUrl('https://example.com/de/thank-you', 'fr'));
        $this->assertFalse($goal->matchesPageUrl('https://example.com/french/thank-you', 'fr'));

        $prefixed = $this->pageGoal('/fr/thank-you', Goal::MATCH_EXACT);
        $this->assertTrue($prefixed->matchesPageUrl('https://example.com/fr/thank-you', 'fr'), 'Full path still works');

        $home = $this->pageGoal('/', Goal::MATCH_EXACT);
        $this->assertTrue($home->matchesPageUrl('https://example.com/fr', 'fr'));
    }

    public function testEmptyGoalUrlMatchesNothing(): void
    {
        $this->assertFalse($this->pageGoal('', Goal::MATCH_CONTAINS)->matchesPageUrl('https://example.com/'));
        $this->assertFalse((new Goal(['goalType' => Goal::TYPE_PAGE]))->matchesPageUrl('https://example.com/'));
    }

    /**
     * @param string[] $forms
     */
    private function formGoal(array $forms): Goal
    {
        return new Goal([
            'goalType' => Goal::TYPE_FORM,
            'config' => ['mode' => Goal::MODE_SMART, 'forms' => $forms],
        ]);
    }

    private function pageGoal(string $url, string $matchType): Goal
    {
        $goal = new Goal(['goalType' => Goal::TYPE_PAGE]);
        $goal->setPageConfig($url, $matchType);

        return $goal;
    }
}
