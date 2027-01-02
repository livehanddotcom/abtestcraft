<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;
use livehand\abtestcraft\readypages\Fingerprint;
use livehand\abtestcraft\readypages\Questions;
use livehand\abtestcraft\readypages\SeenPages;
use livehand\abtestcraft\readypages\Traits;
use livehand\abtestcraft\readypages\Visitor;

/**
 * When a page made for one visitor is sent to another: only if everything about them was seen to give that page.
 */
final class SeenPagesTest extends Unit
{
    private const NOW = 1_800_000_000;
    private const MAC = ['device' => 'Mac', 'referrer' => ''];
    private const PHONE = ['device' => 'iPhone', 'referrer' => ''];

    private function seen(array $state = []): SeenPages
    {
        return new SeenPages($state, 'salt');
    }

    /** Where the page of a visitor is, someone from a network that wasn't seen yet */
    private function placeFor(SeenPages $seen, array $traits, string $network = 'elsewhere'): ?int
    {
        return $seen->placeFor(self::visitor($traits, 'someone', $network));
    }

    /** Someone without a cookie is new to the site, and opened the page in a browser */
    private static function visitor(array $traits, string $id, string $network): Visitor
    {
        $isNew = isset($traits['cookies']) && $traits['cookies'] === (new Traits([], [], ''))->values['cookies'];

        return new Visitor($traits, [$id], $network, new: $isNew ? $traits['link'] : '');
    }

    /** One render: what a visitor got, and who they were (each in a network of their own, by default) */
    private function render(
        SeenPages $seen,
        string $page,
        array $traits,
        string $id,
        int $after = 0,
        ?string $network = null,
        bool $hasErrors = false,
    ): ?int {
        $visitor = self::visitor($traits, $id, $network ?? $id);
        $place = $seen->learn(new Fingerprint($page), $visitor, self::NOW + $after, hasErrors: $hasErrors);
        if ($place !== null) {
            $seen->keepUntil($place, self::NOW + $after + 1800, self::NOW + $after);
        }

        return $place;
    }

    /** Three visitors get a page, the first a minute earlier: others get it from then on */
    private function share(SeenPages $seen, string $page, array $traits, int $after = 0): ?int
    {
        $this->render($seen, $page, $traits, 'ann', $after - 60);
        $place = $this->render($seen, $page, $traits, 'bob', $after);
        $this->render($seen, $page, $traits, 'eve', $after);

        return $place;
    }

    /**
     * Someone new to the site
     *
     * @param array<string, string> $more
     * @return array<string, string>
     */
    private static function newcomer(string $device, string $query = '', array $more = []): array
    {
        return (new Traits(['user-agent' => $device], [], $query, isMobile: $device))->values + $more;
    }

    /** Whoever is new gets the same page: on computers and phones, and wherever they are */
    public function testWhereThePageOfEveryoneNewIs(): void
    {
        $seen = $this->seen();
        $at = static fn(bool $isFromAd = false, ?array $traits = null, int $after = 0): ?int => $seen->placeForNew(
            $isFromAd,
            self::NOW + $after,
            $traits === null ? null : self::visitor($traits, 'someone', 'elsewhere'),
        );
        [$computer, $phone] = [self::newcomer(Traits::COMPUTER), self::newcomer(Traits::PHONE)];
        $this->share($seen, 'page', $computer);
        $this->assertNull($at(), 'Phones may have another page');
        $this->render($seen, 'page', $phone, 'kim');
        $this->assertSame(0, $at());
        $this->assertSame(0, $at(traits: $phone));
        $german = self::newcomer(Traits::PHONE, more: ['language' => 'de']);
        $this->assertNull($at(traits: $german), 'Nobody like them has been seen');
        $this->render($seen, 'page', $german, 'uwe');
        $this->assertSame(0, $at(traits: $german));

        // Those from ads come to another address
        $this->assertNull($at(isFromAd: true));
        $this->render($seen, 'page', self::newcomer(Traits::PHONE, 'utm_source=mail'), 'ann');
        $this->assertSame(0, $at(isFromAd: true));
        $this->assertSame(0, $at(true, self::newcomer(Traits::COMPUTER, 'utm_term=shoes&utm_source=mail')));
        $this->assertNull($at(true, self::newcomer(Traits::COMPUTER, 'utm_source=google')), 'Another campaign');

        // Someone else who's new is made another one: that's no page for all of them. For an hour, if nobody else is.
        $this->render($seen, 'other', self::newcomer(Traits::PHONE, more: ['language' => 'fr']), 'zoe');
        $this->assertNull($at());
        $this->assertNull($at(after: 3500));
        $this->assertSame(0, $at(after: 3700));
        $this->render($seen, 'other', self::newcomer(Traits::PHONE, more: ['language' => 'fr']), 'lea', 3700);
        $this->assertNull($at(after: 9999));
    }

    /** Someone with a cookie can get another page than people who are new, without changing anything for those */
    public function testPeopleWhoComeBackSayNothingAboutNewOnes(): void
    {
        $seen = $this->seen();
        $known = (new Traits(['user-agent' => Traits::PHONE], ['popup' => 'closed'], isMobile: Traits::PHONE))->values;
        $this->share($seen, 'page', $known);
        $this->assertNull($seen->placeForNew(false, self::NOW));
        $this->share($seen, 'page for new ones', self::newcomer(Traits::PHONE));
        $this->render($seen, 'page for new ones', self::newcomer(Traits::COMPUTER), 'kim');
        $this->assertSame(1, $seen->placeForNew(false, self::NOW));
    }

    /** ... and neither does somebody without cookies who sent the request by hand */
    public function testRequestsSentByHandSayNothingAboutNewOnes(): void
    {
        $byHand = static fn(string $id, string $device) => new Visitor(
            self::newcomer($device, more: ['header hx-request' => 'true']),
            [$id],
            $id,
        );
        $come = function (SeenPages $seen, string $page) use ($byHand): void {
            foreach ([Traits::COMPUTER, Traits::PHONE, Traits::COMPUTER, Traits::PHONE] as $i => $device) {
                $place = $seen->learn(new Fingerprint($page), $byHand("person $i", $device), self::NOW + 60 * $i);
                if ($place !== null) {
                    $seen->keepUntil($place, self::NOW + 1800, self::NOW);
                }
            }
        };
        $seen = $this->seen();
        $come($seen, 'a part');
        $this->assertNull($seen->placeForNew(false, self::NOW));

        $seen = $this->seen();
        $this->share($seen, 'page', self::newcomer(Traits::PHONE));
        $this->render($seen, 'page', self::newcomer(Traits::COMPUTER), 'kim');
        $come($seen, 'a part');
        $this->assertSame(0, $seen->placeForNew(false, self::NOW));
        $this->assertNull($seen->placeForNew(false, self::NOW, $byHand('someone', Traits::PHONE)));
    }

    /** Three networks: what only an office gets to see is the same page for two colleagues too */
    public function testAPageForEveryoneNewIsKnownInThreeNetworks(): void
    {
        $seen = $this->seen();
        foreach ([Traits::COMPUTER, Traits::PHONE, Traits::COMPUTER] as $i => $device) {
            $this->render($seen, 'page', self::newcomer($device), "person $i", 60 * $i, "network " . $i % 2);
        }
        $this->assertNull($seen->placeForNew(false, self::NOW + 120));
        $this->render($seen, 'page', self::newcomer(Traits::PHONE), 'person 3', 180, 'network 2');
        $this->assertSame(0, $seen->placeForNew(false, self::NOW + 180));
    }

    /** The check opens the page with all that ads can add: is it still the one that others get? */
    public function testWhetherAPageUsesWhatAdsAdd(): void
    {
        $names = ['gclid', 'utm_source'];
        $check = self::newcomer(Traits::COMPUTER, 'gclid=Cj0KCQiA7t3rBhCJARIsA&utm_source=somebody');
        $seen = $this->seen();
        $this->share($seen, 'page', self::newcomer(Traits::PHONE));
        $this->assertFalse($seen->isSameWith(0, $names));

        $this->render($seen, 'page with somebody in a field', $check, 'the check');
        $this->assertFalse($seen->isSameWith(0, $names));
        $this->assertTrue($seen->isSameWith(1, $names), 'That one is only the check’s');
        $this->assertFalse($seen->isSameWith(1, ['utm_source', 'gclid']));

        $seen->forget();
        $this->share($seen, 'page without a field', self::newcomer(Traits::PHONE));
        $this->assertFalse($seen->isSameWith(0, $names), 'What was known goes with the page');
        $this->render($seen, 'page without a field', $check, 'the check');
        $this->assertTrue($seen->isSameWith(0, $names));
    }

    public function testAPageIsSharedOnceTwoVisitorsGotIt(): void
    {
        $seen = $this->seen();
        $this->assertNull($this->placeFor($seen, self::MAC));
        $this->assertNull($this->render($seen, 'page', self::MAC, 'ann'), 'Not stored: it could be theirs alone');
        $this->assertNull($this->placeFor($seen, self::MAC));
        $this->assertNull($this->render($seen, 'page', self::MAC, 'ann', 100));
        $this->assertNull($this->placeFor($seen, self::MAC), 'Twice the same visitor proves nothing either');
        $this->assertSame(0, $this->render($seen, 'page', self::MAC, 'bob', 101), 'Stored');
        $this->assertSame(0, $this->placeFor($seen, self::MAC, 'bob'));
        $this->assertNull($this->render($seen, 'page', self::MAC, 'cid', 102), 'Once');
        $this->assertSame(0, $this->placeFor($seen, self::MAC));

        // ... and what's known survives the cache
        $this->assertSame(0, $this->placeFor($this->seen(unserialize(serialize($seen->toArray()))), self::MAC));
    }

    /**
     * What a site shows only to its office, by its IP address: two colleagues get the same page
     */
    public function testAPageStaysWhereItWasSeenUntilThreeNetworksGotIt(): void
    {
        $seen = $this->seen();
        $this->render($seen, 'with the bar', self::MAC, 'ann', 0, 'office');
        $this->assertSame(0, $this->render($seen, 'with the bar', self::MAC, 'bob', 60, 'office'));
        $this->assertSame(0, $this->placeFor($seen, self::MAC, 'office'));
        $this->assertNull($this->placeFor($seen, self::MAC));

        // Someone at home gets another page: the first one was the office's, or is old
        $this->assertNull($this->render($seen, 'without', self::MAC, 'cid', 61, 'home'));
        $this->assertNull($this->placeFor($seen, self::MAC, 'office'));

        $seen = $this->seen();
        foreach (['ann' => 'office', 'bob' => 'office', 'cid' => 'home', 'dan' => 'home'] as $by => $network) {
            $this->render($seen, 'page', self::MAC, $by, $by === 'ann' ? 0 : 60, $network);
        }
        $this->assertSame(0, $this->placeFor($seen, self::MAC, 'home'));
        $this->assertNull($this->placeFor($seen, self::MAC), 'Two could both be the site\'s own');
        $this->render($seen, 'page', self::MAC, 'eve', 61, 'cafe');
        $this->assertSame(0, $this->placeFor($seen, self::MAC));
    }

    /**
     * A clock, "5 minutes ago": the same for everyone who comes within a minute
     */
    public function testVisitorsWithinAMinuteProveNothing(): void
    {
        $seen = $this->seen();
        foreach (['ann' => 0, 'bob' => 20, 'cid' => 59] as $by => $after) {
            $this->assertNull($this->render($seen, 'It is 14:37', self::MAC, $by, $after));
        }
        $this->assertNull($this->placeFor($seen, self::MAC));
        $this->assertNull($this->render($seen, 'It is 14:38', self::MAC, 'dan', 61));
        $this->assertNull($this->placeFor($seen, self::MAC));

        $seen = $this->seen();
        foreach (['ann' => 0, 'bob' => 20] as $by => $after) {
            $this->render($seen, 'page', self::MAC, $by, $after);
        }
        $this->assertSame(0, $this->render($seen, 'page', self::MAC, 'ann', 60), 'The first one again will do');
    }

    /**
     * A picture that can't be made just then is missing for everyone who comes within these minutes. What fails at
     * each visit is how the page is: many a site has an error of long ago in its log every time.
     */
    public function testAPageOnWhichSomethingFailedHasToStayTheSameForLonger(): void
    {
        $seen = $this->seen();
        foreach (['ann' => 0, 'bob' => 61, 'cid' => 599] as $by => $after) {
            $this->assertNull($this->render($seen, 'page', self::MAC, $by, $after, hasErrors: true));
        }
        $this->assertNull($this->placeFor($seen, self::MAC));
        $this->assertSame(0, $this->render($seen, 'page', self::MAC, 'dan', 600, hasErrors: true));
        $this->assertSame(0, $this->placeFor($seen, self::MAC));

        // The picture is there again: that's another page
        $seen = $this->seen();
        $this->render($seen, 'page without a picture', self::MAC, 'ann', 0, hasErrors: true);
        $this->assertNull($this->render($seen, 'page', self::MAC, 'bob', 120));
        $this->assertCount(1, $seen->pages());
        $this->assertNotNull($this->render($seen, 'page', self::MAC, 'cid', 180));

        // The same page without the failure: nothing was missing on it
        $seen = $this->seen();
        $this->render($seen, 'page', self::MAC, 'ann', 0, hasErrors: true);
        $this->assertSame(0, $this->render($seen, 'page', self::MAC, 'bob', 60));
    }

    /**
     * A page with a visitor's own address in it could be theirs alone, but not once someone else got the same
     */
    public function testWhetherSomeoneElseGotAPage(): void
    {
        $seen = $this->seen();
        [$ann, $bob] = [new Visitor(self::MAC, ['ann'], 'home'), new Visitor(self::MAC, ['bob'], 'office')];
        $this->assertFalse($seen->isFromOthers(new Fingerprint('page'), $ann));
        $this->render($seen, 'page', self::MAC, 'ann');
        $this->assertFalse($seen->isFromOthers(new Fingerprint('page'), $ann), 'Only they did');
        $this->assertTrue($seen->isFromOthers(new Fingerprint('page'), $bob));
        $this->assertFalse($seen->isFromOthers(new Fingerprint('another'), $bob));
        $this->render($seen, 'page', self::MAC, 'bob', 60);
        $this->assertTrue($seen->isFromOthers(new Fingerprint('page'), $ann), 'It\'s shared');
    }

    /**
     * A name from their profile on the page, found by an analytics ID: Ann at home and in the train is one person
     */
    public function testOnePersonInTwoPlacesIsOne(): void
    {
        $seen = $this->seen();
        $visit = fn(array $ids, string $network, int $after) => $seen->learn(
            new Fingerprint('Hello Ann'),
            new Visitor(self::MAC, $ids, $network),
            self::NOW + $after,
        );
        $this->assertNull($visit(['ann at home', '_ga=1'], 'home', 0));
        $this->assertNull($visit(['ann in the train', '_ga=1', 'mc_eid=7'], 'train', 60));
        $this->assertNull($visit(['ann at work', 'mc_eid=7'], 'work', 120), 'From the newsletter, in another browser');
        $this->assertFalse($seen->isFromOthers(new Fingerprint('Hello Ann'), new Visitor(self::MAC, ['ann at work'], 'work')));
        $this->assertCount(1, $seen->pages()[0]['by']);

        $this->assertSame(0, $visit(['bob', '_ga=2'], 'cafe', 180));
    }

    /** Two seen as two people, until a third visit shows that they're one */
    public function testPeopleTurnOutToBeOne(): void
    {
        $seen = $this->seen();
        foreach ([['a'], ['b'], ['a', 'b'], ['c', 'b']] as $i => $ids) {
            $seen->learn(new Fingerprint('page'), new Visitor(self::MAC, $ids, 'home'), self::NOW + $i);
        }
        $this->assertCount(1, $seen->pages()[0]['by']);
        $this->assertNull($seen->learn(new Fingerprint('page'), new Visitor(self::MAC, ['c'], 'home'), self::NOW + 99));
    }

    /**
     * `{% if fromAd and not popupClosed %}`: each half was seen without the popup, both together never
     */
    public function testWhatAPageAsksIsAnsweredAlikeTogether(): void
    {
        $visitor = static fn(string $id, string $from, ?string $popup) => new Visitor(
            ['campaign' => $from] + ($popup === null ? [] : ['cookies' => $popup]),
            [$id],
            $id,
            [Questions::UNNOTICED => $from, 'cookie popup' => $popup ?? ''],
        );
        $seen = $this->seen();
        $visit = function (string $id, string $from, ?string $popup, int $after) use ($seen, $visitor): ?int {
            $isShown = $from === 'ad' && $popup === null;
            $seen->ask(['cookie popup']);
            $place = $seen->learn(new Fingerprint($isShown ? 'with it' : 'without'), $visitor($id, $from, $popup), self::NOW + $after);
            if ($place !== null) {
                $seen->keepUntil($place, self::NOW + 5000, self::NOW + $after);
            }

            return $place;
        };
        $visit('ann', 'home', null, 0);
        $visit('bob', 'home', null, 60);
        $visit('cid', 'ad', 'closed', 61);
        $visit('dan', 'home', 'closed', 62);
        $this->assertSame(0, $seen->placeFor($visitor('eve', 'home', null)));
        $this->assertSame(0, $seen->placeFor($visitor('eve', 'ad', 'closed')));
        $this->assertNull($seen->placeFor($visitor('eve', 'ad', null)), 'She\'d get the popup');

        $visit('fay', 'ad', null, 63);
        $visit('gus', 'ad', null, 123);
        $visit('hal', 'ad', null, 124);
        $this->assertSame(1, $seen->placeFor($visitor('eve', 'ad', null)));
        $this->assertSame(0, $seen->placeFor($visitor('eve', 'home', null)));
    }

    /** What a page asks is found out while it's made: whoever got it before wasn't asked that */
    public function testANewQuestionTakesAnotherVisitorWithTheSameAnswer(): void
    {
        $visitor = static fn(string $id, string $referrer) => new Visitor(self::MAC, [$id], 'home', ['header referer' => $referrer]);
        $seen = $this->seen();
        foreach (['ann' => 0, 'bob' => 60] as $id => $after) {
            $place = $seen->learn(new Fingerprint('page'), $visitor($id, 'https://partner.example/'), self::NOW + $after);
        }
        $seen->keepUntil((int) $place, self::NOW + 5000, self::NOW + 60);
        $this->assertSame(0, $seen->placeFor($visitor('eve', '')));

        $seen->ask(['header referer']);
        $this->assertNull($seen->placeFor($visitor('eve', '')));
        $seen->learn(new Fingerprint('page'), $visitor('cid', ''), self::NOW + 61);
        $this->assertSame(0, $seen->placeFor($visitor('eve', '')));
        $this->assertNull($seen->placeFor($visitor('eve', 'https://partner.example/')));

        // An edit of its text doesn't change what it asks
        $seen->forget();
        $this->assertSame([Questions::UNNOTICED, 'header referer'], $seen->asked());
        $seen->forget(isNewCode: true);
        $this->assertSame([Questions::UNNOTICED], $seen->asked());
    }

    /** `{{ craft.app.request.cookies.getValue('_ga') }}`: whoever has one gets a page of their own, others share */
    public function testAPageThatAsksForAnIdIsForOneVisitor(): void
    {
        $seen = $this->seen();
        $seen->ask(['cookie _ga']);
        $with = new Visitor(self::MAC, ['ann'], 'home', ['cookie _ga' => null]);
        $without = new Visitor(self::MAC, ['bob'], 'home');
        $this->assertSame('cookie _ga', $seen->secretAskedOf($with));
        $this->assertFalse($seen->isWorthWatching($with, self::NOW));
        $this->assertTrue($seen->isWorthWatching($without, self::NOW));

        $this->share($seen, 'page', self::MAC);
        $this->assertSame(0, $seen->placeFor($without));
        $this->assertNull($seen->placeFor($with));

        // More than can be kept: for nobody else
        $seen->ask(array_map(static fn(int $i) => "header x-$i", range(1, 250)));
        $this->assertCount(1, $seen->asked());
        $this->assertNotNull($seen->secretAskedOf(new Visitor(self::MAC, ['bob'], 'home', [Questions::TOO_MANY => null])));
    }

    /** One visit to a page of an accordion, whose ID is $id */
    private function visitWithId(SeenPages $seen, string $id, string $who, string $kind, int $after, string $text = 'page'): ?int
    {
        $visitor = new Visitor(['campaign' => $kind], [$who], $who, kind: $kind);
        $place = $seen->learn(new Fingerprint($text, ['accordion- 1' => $id]), $visitor, self::NOW + $after);
        if ($place !== null) {
            $seen->keepUntil($place, self::NOW + $after + 5000, self::NOW + $after);
        }

        return $place;
    }

    public function testRandomIdsAreFoundOut(): void
    {
        $seen = $this->seen();
        $this->assertNull($this->visitWithId($seen, 'a', 'ann', 'home', 0));
        $this->assertNull($this->visitWithId($seen, 'b', 'bob', 'ad', 10), 'It could be the ad\'s');
        $this->assertCount(2, $seen->pages());
        $this->assertNull($this->visitWithId($seen, 'c', 'cid', 'home', 20), 'Another one for the same kind of visitor: once');
        $this->assertCount(2, $seen->pages());
        $this->assertSame(0, $this->visitWithId($seen, 'd', 'dan', 'home', 60), 'Twice');
        $this->assertCount(1, $seen->pages(), 'So the ad\'s was the same page');
        $this->assertSame(0, $seen->placeFor(new Visitor(['campaign' => 'home'], ['eve'], 'dan')));
        $this->assertSame(0, $seen->placeFor(new Visitor(['campaign' => 'ad'], ['eve'], 'dan')));
        $this->assertSame(0, $seen->missed());

        // It's known from now on, whatever the page says
        $seen->forget();
        $this->assertNull($this->visitWithId($seen, 'e', 'fay', 'home', 100, 'edited'));
        $this->assertSame(0, $this->visitWithId($seen, 'f', 'gus', 'ad', 160, 'edited'));
    }

    /** `<div id="hs-form-{{ form }}">`: the form for one campaign, though everything else is the same */
    public function testAnIdThatOnlyLooksRandomMakesAnotherPage(): void
    {
        $seen = $this->seen();
        $forms = ['home' => 'a', 'ad' => 'b'];
        foreach (['ann' => 'home', 'bob' => 'ad', 'cid' => 'home', 'dan' => 'ad', 'eve' => 'ad'] as $who => $kind) {
            $this->visitWithId($seen, $forms[$kind], $who, $kind, $who === 'ann' ? 0 : 60 + ord($who));
        }
        $this->visitWithId($seen, 'b', 'fay', 'ad', 300);
        $places = array_map(
            static fn(string $kind) => $seen->placeFor(new Visitor(['campaign' => $kind], ['guy'], 'cid')),
            ['home', 'mail'],
        );
        $this->assertSame([0, null], $places);
        $this->assertSame(1, $seen->placeFor(new Visitor(['campaign' => 'ad'], ['guy'], 'dan')));
        $this->assertSame(['a', 'b'], array_column(array_column($seen->pages(), 'ids'), 'accordion- 1'));

        // The home page's form is another one from now on: that says nothing about the ad's
        $this->visitWithId($seen, 'c', 'hal', 'home', 400);
        $this->visitWithId($seen, 'c', 'ian', 'home', 410);
        $this->assertSame(1, $seen->placeFor(new Visitor(['campaign' => 'ad'], ['guy'], 'dan')));
        $this->assertNull($seen->placeFor(new Visitor(['campaign' => 'home'], ['guy'], 'cid')));
    }

    public function testAPageMadeWithChanceTakesMoreVisitors(): void
    {
        $seen = $this->seen();
        $byChance = fn(string $page, int $i) => $seen->learn(
            new Fingerprint($page),
            new Visitor(self::MAC, ["visitor $i"], "network $i"),
            self::NOW + $i * 60,
            static fn() => true,
        );
        foreach (['a', 'a', 'a', 'a', 'a', 'b', 'a', 'a', 'a', 'a', 'a'] as $i => $quote) {
            $this->assertNull($byChance($quote, $i));
        }
        $this->assertNull($this->placeFor($seen, self::MAC), 'Five in a row, twice');
        $this->assertSame(0, $byChance('a', 11));
        $this->assertSame(0, $this->placeFor($seen, self::MAC));
    }

    public function testOnlyVisitorsWhoseEveryTraitWasSeenGetIt(): void
    {
        $seen = $this->seen();
        $this->share($seen, 'page', self::MAC);
        $this->assertNull($this->placeFor($seen, self::PHONE), 'No phone has been seen');
        $this->assertNull($this->placeFor($seen, ['referrer' => 'https://partner.example/'] + self::MAC));

        $this->render($seen, 'page', self::PHONE, 'cid');
        $this->assertSame(0, $this->placeFor($seen, self::PHONE));
        $this->render($seen, 'page', ['referrer' => 'https://partner.example/'] + self::MAC, 'dan');
        $this->assertSame(0, $this->placeFor($seen, ['device' => 'iPhone', 'referrer' => 'https://partner.example/']));
    }

    public function testANewTraitCountsForEveryoneWhoLacksItToo(): void
    {
        $seen = $this->seen();
        $this->share($seen, 'with the popup', self::MAC);
        $closed = self::MAC + ['cookie popup' => 'closed'];
        $this->assertNull($this->placeFor($seen, $closed), 'Nobody with that cookie has been seen');

        $this->share($seen, 'without it', $closed);
        $this->assertSame(1, $this->placeFor($seen, $closed));
        $this->assertSame(0, $this->placeFor($seen, self::MAC), 'Everyone before lacked it, so nothing changes for them');
        $this->assertNull($this->placeFor($seen, self::MAC + ['cookie popup' => 'later']));

        // A page first seen with the cookie isn't for those without it
        $seen = $this->seen();
        $this->share($seen, 'without it', $closed);
        $this->assertSame(0, $this->placeFor($seen, $closed));
        $this->assertNull($this->placeFor($seen, self::MAC));
    }

    public function testPhonesCanHaveTheirOwnPage(): void
    {
        $seen = $this->seen();
        $this->share($seen, 'wide', self::MAC);
        $this->share($seen, 'narrow', self::PHONE);
        $this->assertSame(0, $this->placeFor($seen, self::MAC));
        $this->assertSame(1, $this->placeFor($seen, self::PHONE));
        $this->assertNull($seen->pausedAt(self::NOW));
    }

    public function testAPageFoundWrongGoesAtOnce(): void
    {
        $seen = $this->seen();
        $this->share($seen, 'before', self::MAC);
        $this->assertNull($this->render($seen, 'after', self::MAC, 'cid', 60));
        $this->assertNull($this->placeFor($seen, self::MAC));
        $this->assertSame(['after'], array_column($seen->pages(), 'hash'));
        $this->assertSame(0, $this->render($seen, 'after', self::MAC, 'dan', 120), 'In the place that became free');
        $this->assertSame(0, $this->placeFor($seen, self::MAC, 'dan'));
        $this->assertNull($seen->pausedAt(self::NOW + 120), 'Once is an edit nothing told about');
    }

    /**
     * A random quote, a clock: two visitors can get the same one by chance, so it's told by what comes after
     */
    public function testAPageThatDiffersByItselfIsLeftAlone(): void
    {
        $seen = $this->seen();
        $quotes = ['a', 'a', 'b', 'a', 'a', 'c', 'b', 'b', 'a', 'a'];
        foreach ($quotes as $i => $quote) {
            $this->render($seen, $quote, self::MAC, "visitor $i", $i * 60);
        }
        $this->assertSame(SeenPages::PAUSED_VARIES, $seen->pausedAt(self::NOW + 600)['why'] ?? null);
        $this->assertNull($this->placeFor($seen, self::MAC));
        $this->assertFalse($seen->isWorthWatching(new Visitor(self::MAC, ['someone'], 'elsewhere'), self::NOW + 600), 'No work for it meanwhile');
        $this->assertTrue($seen->isWorthWatching(new Visitor(self::MAC, ['someone'], 'elsewhere'), self::NOW + 4600), 'Then it gets another chance');
    }

    public function testAPageOnlyOnePersonGetsIsNeverShared(): void
    {
        $seen = $this->seen();
        foreach (range(1, 12) as $i) {
            $this->render($seen, "Hello visitor $i", self::MAC, "visitor $i", $i);
            $this->assertNull($this->placeFor($seen, self::MAC));
        }
        $this->assertSame(SeenPages::PAUSED_DIFFERS, $seen->pausedAt(self::NOW + 12)['why'] ?? null);
    }

    /**
     * A page that sends some visitors elsewhere, or counts its views in the database: a stored page would do neither
     */
    public function testAPageThatDoesMoreThanShowSomethingIsNotForThatVisitor(): void
    {
        $seen = $this->seen();
        $this->share($seen, 'page', self::MAC);
        $this->render($seen, 'page', self::PHONE, 'cid');
        $this->assertSame(0, $this->placeFor($seen, self::PHONE));

        // Phones are sent to another page from now on
        $seen->refuse('redirect', new Visitor(self::PHONE, ['cid'], 'cid'), self::NOW + 1);
        $this->assertNull($this->placeFor($seen, self::PHONE));
        $this->assertNull($this->placeFor($seen, self::MAC), 'And whatever else that page was thought to be for');
        foreach (range(2, 7) as $i) {
            $seen->refuse('redirect', new Visitor(self::PHONE, ['cid'], 'cid'), self::NOW + $i);
        }
        $this->assertNull($seen->pausedAt(self::NOW + 8));
        $seen->refuse('redirect', new Visitor(self::PHONE, ['cid'], 'cid'), self::NOW + 8);
        $this->assertSame('redirect', $seen->pausedAt(self::NOW + 8)['why'] ?? null);
    }

    /** Craft's queue makes images in a minute or so, and nothing tells when it's done */
    public function testAPageWithImagesStillToBeMadeIsTriedAgainSooner(): void
    {
        foreach (['cookie seen' => 3600, SeenPages::PAUSED_FOR_IMAGES => 300] as $why => $seconds) {
            $seen = $this->seen();
            foreach (range(1, 8) as $i) {
                $this->assertNull($seen->pausedAt(self::NOW));
                $seen->refuse($why, new Visitor(self::MAC, ["visitor $i"], 'cid'), self::NOW);
            }
            $this->assertSame($why, $seen->pausedAt(self::NOW + $seconds - 1)['why'] ?? null);
            $this->assertNull($seen->pausedAt(self::NOW + $seconds), $why);
        }
    }

    public function testOnlyPagesSentToOthersCountAsFoundWrong(): void
    {
        $seen = $this->seen();
        // Every visitor another page, never one twice: nobody ever got a wrong one
        foreach (range(1, 8) as $i) {
            $this->render($seen, "page $i", self::MAC, "visitor $i", $i);
            $this->assertNull($seen->pausedAt(self::NOW + $i));
            $this->assertCount(1, $seen->pages());
        }
    }

    public function testManyDifferentPagesDontDriveOutTheOneMostGet(): void
    {
        $seen = $this->seen();
        $this->share($seen, 'page', self::MAC);
        $this->render($seen, 'page', self::PHONE, 'cid');
        // An address printed in the page, with each newsletter's campaign in it
        foreach (range(1, 7) as $i) {
            $this->render($seen, "page from campaign $i", self::MAC + ['campaign' => "c$i"], "visitor $i", $i);
        }
        $this->assertNull($seen->pausedAt(self::NOW + 8));
        $this->render($seen, 'page from campaign 8', self::MAC + ['campaign' => 'c8'], 'visitor 8', 8);
        $this->assertSame(SeenPages::PAUSED_DIFFERS, $seen->pausedAt(self::NOW + 8)['why'] ?? null);
        $this->assertCount(SeenPages::MAX_PAGES, $seen->pages());
        $this->assertSame('page', $seen->pages()[$this->placeFor($seen, self::MAC)]['hash'], 'Still sent to everyone else');
        $this->assertTrue($seen->isWorthWatching(new Visitor(self::MAC, ['someone'], 'elsewhere'), self::NOW + 9), 'And made again when it is time');
        $this->assertFalse($seen->isWorthWatching(new Visitor(self::MAC + ['campaign' => 'c9'], ['someone'], 'elsewhere'), self::NOW + 9));
    }

    public function testAPageIsMadeAgainInTimeAndKeptLongerWhenItIsTheSame(): void
    {
        $seen = $this->seen();
        $this->share($seen, 'page', self::MAC, 10);
        $this->assertSame(self::NOW + 310, $seen->pages()[0]['until']);
        $id = $seen->pages()[0]['id'];

        $this->assertSame(0, $this->render($seen, 'page', self::MAC, 'bob', 400), 'Stored again');
        $this->assertSame(self::NOW + 400 + 1800, $seen->pages()[0]['until']);
        $this->assertSame($id, $seen->pages()[0]['id'], 'The same page');
        $this->assertSame(0, $this->placeFor($seen, self::MAC), 'What was proven stays proven');

        // Another page by then (opening hours, a post that went live): no fault of the old one
        foreach (range(1, 5) as $i) {
            $this->render($seen, "hour $i", self::MAC, "visitor $i", $i * 4000);
        }
        $this->assertNull($seen->pausedAt(self::NOW + 20_000));
        $this->assertSame(['hour 5'], array_column($seen->pages(), 'hash'));
    }

    public function testAVisitorWhoComesBackMuchLaterStillCountsAsTheSecondOne(): void
    {
        $seen = $this->seen();
        $this->render($seen, 'page', self::MAC, 'ann');
        $this->assertSame(0, $this->render($seen, 'page', self::MAC, 'bob', 50_000));
        $this->assertSame(0, $this->placeFor($seen, self::MAC, 'ann'), 'A quiet site');
    }

    public function testAnEditStartsOver(): void
    {
        $seen = $this->seen();
        $this->share($seen, 'page', self::MAC);
        $seen->forget();
        $this->assertSame([], $seen->pages());
        $this->assertNull($this->placeFor($seen, self::MAC));
    }

    /**
     * A page with a random quote, on a site where an import saves entries all day: no work for it after each one
     */
    public function testAnEditDoesNotEndAPauseButANewTemplateDoes(): void
    {
        $seen = $this->seen();
        foreach (range(1, 9) as $i) {
            $this->render($seen, "quote $i", self::MAC, "visitor $i", $i);
        }
        $seen->forget();
        $this->assertNotNull($seen->pausedAt(self::NOW + 9));
        $seen->forget(isNewCode: true);
        $this->assertNull($seen->pausedAt(self::NOW + 9));
    }

    public function testAPageMissingFromTheCacheIsStoredAgain(): void
    {
        $seen = $this->seen();
        $this->share($seen, 'page', self::MAC);
        $seen->lost($seen->pages()[0]['id']);
        $this->assertSame(0, $this->render($seen, 'page', self::MAC, 'cid', 5));
        $this->assertNull($this->render($seen, 'page', self::MAC, 'dan', 6));
    }

    public function testTheOldestTraitsGoWhenThereAreTooMany(): void
    {
        $seen = $this->seen();
        $this->render($seen, 'page', self::MAC, 'ann');
        foreach (range(1, 2100) as $i) {
            $this->render($seen, 'page', ['referrer' => "https://example.com/$i"] + self::MAC, "visitor $i", 60);
        }
        $this->assertLessThan(13_000, strlen($seen->pages()[0]['same']));
        $this->assertNotNull($this->placeFor($seen, ['referrer' => 'https://example.com/2100'] + self::MAC));
        $this->assertNull($this->placeFor($seen, ['referrer' => 'https://example.com/1'] + self::MAC));
    }
}
