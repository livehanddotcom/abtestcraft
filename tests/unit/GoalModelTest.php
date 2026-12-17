<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\services\PageVisitService;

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

    public function testPagePathsInLinksWithoutAScheme(): void
    {
        $link = '//partner.example/contact/thanks/?from=here#top';
        $this->assertTrue($this->pageGoal('https://partner.example/contact/thanks', Goal::MATCH_EXACT)->matchesPageUrl($link));
        $this->assertTrue($this->pageGoal('/contact', Goal::MATCH_STARTS_WITH)->matchesPageUrl($link));
        $this->assertTrue($this->pageGoal('thanks', Goal::MATCH_CONTAINS)->matchesPageUrl($link));
        $this->assertFalse($this->pageGoal('partner', Goal::MATCH_CONTAINS)->matchesPageUrl($link));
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

    /**
     * R13-C2: a goal entered without its leading slash is that page (it never matched)
     */
    public function testAGoalWithoutItsLeadingSlashMatches(): void
    {
        $this->assertTrue($this->pageGoal('thank-you', Goal::MATCH_EXACT)->matchesPageUrl('https://example.com/thank-you/'));
        $this->assertFalse($this->pageGoal('thank-you', Goal::MATCH_EXACT)->matchesPageUrl('https://example.com/shop/thank-you'));
        $this->assertTrue($this->pageGoal('shop/checkout', Goal::MATCH_STARTS_WITH)->matchesPageUrl('https://example.com/shop/checkout/done'));
        $this->assertTrue($this->pageGoal('thank-you', Goal::MATCH_EXACT)->matchesPageUrl('https://example.com/fr/thank-you', '/fr/'));
    }

    /**
     * R13-C6: a thank-you page on the form's own address, told apart by its query string
     */
    public function testAThankYouPageWithAQueryStringNeedsIt(): void
    {
        $goal = new Goal(['goalType' => Goal::TYPE_FORM, 'config' => ['mode' => Goal::MODE_ADVANCED, 'successMethod' => Goal::SUCCESS_REDIRECT, 'successSelector' => '/contact?sent=1']]);
        $this->assertTrue($goal->matchesThankYouPage('https://example.com/contact?sent=1&utm_source=x'));
        $this->assertFalse($goal->matchesThankYouPage('https://example.com/contact'), 'The form shown again');
        $this->assertFalse($goal->matchesThankYouPage('https://example.com/contact?sent=0'));

        $plain = new Goal(['goalType' => Goal::TYPE_FORM, 'config' => ['mode' => Goal::MODE_ADVANCED, 'successMethod' => Goal::SUCCESS_REDIRECT, 'successSelector' => '/thanks']]);
        $this->assertTrue($plain->matchesThankYouPage('https://example.com/thanks?ref=1'));
    }

    public function testMatchesPageUrlWithCharactersOutsideAscii(): void
    {
        // Typed, or copied from Craft (which shows the address unencoded)
        $typed = $this->pageGoal('/über-uns', Goal::MATCH_EXACT);
        $this->assertTrue($typed->matchesPageUrl('https://example.com/%C3%BCber-uns'));
        $this->assertTrue($typed->matchesPageUrl('https://example.com/über-uns/'));
        $this->assertTrue($typed->matchesPageUrl('https://example.com/%C3%9Cber-uns'), 'Ü is ü, as A is a');
        // Copied from the browser's address bar
        $copied = $this->pageGoal('/%C3%BCber-uns', Goal::MATCH_EXACT);
        $this->assertTrue($copied->matchesPageUrl('https://example.com/%c3%bcber-uns'));
        $this->assertTrue($copied->matchesPageUrl('https://example.com/über-uns'));
        $this->assertFalse($copied->matchesPageUrl('https://example.com/uber-uns'));
        $this->assertTrue($this->pageGoal('/café', Goal::MATCH_STARTS_WITH)->matchesPageUrl('https://example.com/caf%C3%A9/menu'));
        $this->assertTrue($this->pageGoal('/a b', Goal::MATCH_EXACT)->matchesPageUrl('https://example.com/index.php?p=a%20b'));
    }

    public function testLongPageVisitAddressesKeepTheirPage(): void
    {
        $this->assertSame(
            'https://example.com/thank-you',
            PageVisitService::withoutQueryString('https://example.com/thank-you?utm_source=' . str_repeat('x', 3000) . '#top')
        );
        $this->assertSame(
            'https://example.com/index.php?p=thank-you',
            PageVisitService::withoutQueryString('https://example.com/index.php?ref=' . str_repeat('x', 3000) . '&p=thank-you')
        );
        $this->assertSame(
            '/index.php?path=a%2Fb',
            PageVisitService::withoutQueryString('/index.php?x=1&path=a/b', 'path')
        );
        $this->assertSame('https://example.com/', PageVisitService::withoutQueryString('https://example.com/'));
    }

    public function testGoalUrlWithHostIsComparedByPath(): void
    {
        $goal = $this->pageGoal('https://example.com/thank-you', Goal::MATCH_EXACT);

        $this->assertTrue($goal->matchesPageUrl('https://www.example.org/thank-you'));
    }

    /**
     * R23-JW-1: "book.partner.example/landing" was taken for a path on this site: accepted, and it never counted
     */
    public function testAnAddressWithoutItsSchemeIsCompleted(): void
    {
        foreach ([
            'book.partner.example:8506/harbour-inn' => 'https://book.partner.example:8506/harbour-inn',
            ' www.example.com/thank-you ' => 'https://www.example.com/thank-you',
            'www.example.com' => 'https://www.example.com',
            'müller.example/danke?x=1' => 'https://müller.example/danke?x=1',
            '//partner.example/landing' => 'https://partner.example/landing',
            // Two leading slashes introduce a host even when its name has no dot.
            '//thank-you' => 'https://thank-you',
            '//booking/contact' => 'https://booking/contact',
            '//localhost:8901/contact' => 'https://localhost:8901/contact',
            'https://partner.example/landing' => 'https://partner.example/landing',
            // Paths on this site
            '/thank-you' => '/thank-you',
            'thank-you' => 'thank-you',
            'contact/thank.you/page' => 'contact/thank.you/page',
            'about.html' => 'about.html',
            'index.php/thank-you' => 'index.php/thank-you',
            'index.php?p=thank-you' => 'index.php?p=thank-you',
            'release-1.10/notes' => 'release-1.10/notes',
            '' => '',
        ] as $entered => $completed) {
            $this->assertSame($completed, Goal::completeAddress($entered), $entered);
        }

        $goal = $this->pageGoal('example.com/thank-you', Goal::MATCH_EXACT);
        $this->assertTrue($goal->matchesPageUrl('https://example.com/thank-you'));
        $this->assertFalse($goal->matchesPageUrl('https://example.com/contact'));
        $this->assertSame('https://example.com/thank-you', $goal->toJsConfig()['config']['pageUrl'], 'For the script');

        $form = new Goal(['goalType' => Goal::TYPE_FORM]);
        $form->setFormConfig('#contact', Goal::SUCCESS_REDIRECT, 'example.com/thank-you');
        $this->assertTrue($form->matchesThankYouPage('https://example.com/thank-you'));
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

        // As the README says: the site's own path also matches the primary
        // site's page of that path, and the full path matches only the site's
        $this->assertTrue($goal->matchesPageUrl('https://example.com/thank-you', 'fr'));
        $this->assertFalse($prefixed->matchesPageUrl('https://example.com/thank-you', 'fr'));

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
