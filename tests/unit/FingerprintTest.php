<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use livehand\abtestcraft\readypages\Fingerprint;
use PHPUnit\Framework\TestCase;

/**
 * Two pages count as the same when only the random IDs of their elements differ, and for nothing else.
 */
class FingerprintTest extends TestCase
{
    /**
     * What templates and plugins write with a new ID each time: `%s` is the ID
     */
    public function randomIds(): array
    {
        return [
            'a label and its field' => ['<label for="email-%s">Email</label><input id="email-%s" type="email">'],
            'an accordion' => [
                '<button aria-controls="panel-%s" data-bs-target="#panel-%s" aria-expanded="false">More</button>'
                . '<div id="panel-%s" class="panel">Text</div>',
            ],
            'a slider with its script' => [
                '<div id="slider-%s"></div><script>new Swiper("#slider-%s", {loop: true});</script>',
            ],
            'a style of its own' => ['<style>#hero-%s { color: red }</style><div id=\'hero-%s\'>Hello</div>'],
            'a link in the page' => ['<a href="#part-%s">Go</a><h2 id="part-%s">Part</h2>'],
            'a drawing' => ['<svg><defs><g id="shape-%s"></g></defs><use xlink:href="#shape-%s"></use></svg>'],
            'Alpine and htmx' => [
                '<div id="box-%s" x-data="box(\'box-%s\')" @click="open(\'box-%s\')" :aria-owns="\'box-%s\'"'
                . ' hx-target="#box-%s"></div>',
            ],
        ];
    }

    /**
     * @dataProvider randomIds
     */
    public function testRandomIdsDontMakeAPageAnotherOne(string $html): void
    {
        foreach ([['4821', '90377'], ['a8f3k2', 'zz19qx'], ['0f2b6c81d3', '9b77aa01cc']] as [$one, $two]) {
            $this->assertSame(
                Fingerprint::of(str_replace('%s', $one, $html)),
                Fingerprint::of(str_replace('%s', $two, $html)),
                "$one and $two",
            );
        }
    }

    public function testFormiesFormsAreTheSame(): void
    {
        $form = '<form id="fui-contact-%s" data-fui-form="{&quot;formId&quot;:&quot;fui-contact-%s&quot;}">'
            . '<div id="fui-contact-%s-p-1"><label for="fui-contact-%s-fields-yourName">Name</label>'
            . '<input id="fui-contact-%s-fields-yourName" name="fields[yourName]"></div></form>';

        // (Six letters, without a digit)
        $this->assertSame(
            Fingerprint::of(str_replace('%s', 'qwerty', $form)),
            Fingerprint::of(str_replace('%s', 'asdfgh', $form)),
        );
    }

    /** `{{ svg(asset) }}`: Craft puts ten letters before every name in the drawing, others each time */
    public function testCraftsDrawingsAreTheSame(): void
    {
        foreach ([
            '<svg id="%s-Layer_1" viewBox="0 0 9 9"><path d="M0 0"/></svg>',
            '<svg class="icon" id="%s-Layer_1"><path d="M0 0"/></svg><svg class="icon"><path d="M1 1"/></svg>',
            '<svg><defs><style>.%s-cls-1{fill:url(#%s-a)}</style><linearGradient id="%s-a"/></defs>'
                . '<path class="%s-cls-1 %s-b"/><use xlink:href="#%s-a"/></svg>',
        ] as $drawing) {
            $page = "<p>One</p>$drawing<p>Two</p>";
            $this->assertSame(
                Fingerprint::of(str_replace('%s', 'qwertyuiop', $page)),
                Fingerprint::of(str_replace('%s', 'asdfghjklz', $page)),
                $drawing,
            );
        }
        // Each has its own
        $this->assertSame(
            Fingerprint::of('<svg id="aaaaaaaaaa-x"></svg><svg id="bbbbbbbbbb-x"></svg>'),
            Fingerprint::of('<svg id="cccccccccc-x"></svg><svg id="dddddddddd-x"></svg>'),
        );
    }

    public function testEverythingElseCounts(): void
    {
        $pages = [
            // A drawing's own names that happen to have ten letters, and names outside of one
            '<svg><path class="background-a"/><path class="line"/></svg>'
                => '<svg><path class="foreground-a"/><path class="line"/></svg>',
            '<svg class="background-a"><path/></svg>' => '<svg class="foreground-a"><path/></svg>',
            '<svg id="qwertyuiop-a"></svg>qwertyuiop-a' => '<svg id="asdfghjklz-a"></svg>asdfghjklz-a',
            '<svg id="qwertyuiop-a"></svg>' => '<svg id="asdfghjklz-b"></svg>',
            '<p>Hello</p>' => '<p>Hallo</p>',
            '<p>Order 4821</p>' => '<p>Order 4822</p>',
            // A plain ID can choose a style or be what a script looks for
            '<div id="light"></div>' => '<div id="dark"></div>',
            '<div id="v1"></div>' => '<div id="v2"></div>',
            '<div id="1234"></div>' => '<div id="5678"></div>',
            '<div class="a-4821"></div>' => '<div class="a-9037"></div>',
            // Not tied to an element
            '<div data-user="u-4821"></div>' => '<div data-user="u-9037"></div>',
            '<script>user = "u-4821"</script>' => '<script>user = "u-9037"</script>',
            // The ID is sent somewhere: something may be kept under it
            '<form id="f-4821"><input name="form" value="f-4821"></form>'
                => '<form id="f-9037"><input name="form" value="f-9037"></form>',
            '<form id="f-4821"><input name="f-4821[mail]"></form>' => '<form id="f-9037"><input name="f-9037[mail]"></form>',
            '<div id="b-4821"><a href="/basket?box=b-4821"></a></div>'
                => '<div id="b-9037"><a href="/basket?box=b-9037"></a></div>',
            '<div id="n-4821">Your number: n-4821</div>' => '<div id="n-9037">Your number: n-9037</div>',
        ];
        foreach ($pages as $one => $two) {
            $this->assertFalse(Fingerprint::of($one) === Fingerprint::of($two), "$one\n$two");
        }
    }

    public function testRandomIdsKeepTheirPlaces(): void
    {
        $page = '<i id="a-%s"></i><i id="b-%s"></i><label for="%s"></label>';

        // The label belongs to the first, then to the second
        $this->assertFalse(
            Fingerprint::of(sprintf($page, 1111, 2222, 'a-1111')) === Fingerprint::of(sprintf($page, 3333, 4444, 'b-4444'))
        );
        $this->assertSame(
            Fingerprint::of(sprintf($page, 1111, 2222, 'b-2222')),
            Fingerprint::of(sprintf($page, 3333, 4444, 'b-4444')),
        );
        // One ID twice isn't the same as two
        $this->assertFalse(Fingerprint::of('<i id="a-1111"></i><i id="a-1111"></i>')
            === Fingerprint::of('<i id="a-1111"></i><i id="a-2222"></i>'));
    }

    /**
     * Whether what was drawn while a page was made can all be IDs like these
     */
    public function testRandomIdsAreCounted(): void
    {
        $this->assertSame(0, Fingerprint::countRandomIds('<p id="intro">4821</p><i id="v2"></i>'));
        $this->assertSame(2, Fingerprint::countRandomIds(
            '<label for="mail-4821"></label><input id="mail-4821"><i id=\'box-a8f3k2\'></i><p id="mail-4821"></p>'
        ));
    }

    public function testNoContentPassesForANumberedId(): void
    {
        $this->assertFalse(Fingerprint::of('<i id="a-1111"></i>') === Fingerprint::of("<i id=\"\0" . "0\0\"></i>")
            && Fingerprint::difference('<i id="a-1111"></i>', "<i id=\"\0" . "0\0\"></i>") !== null);
    }

    /** What differs can be the visitor's own (their name, say) */
    public function testWhatsBeforeTheDifferenceIsShown(): void
    {
        $head = str_repeat('<p>The same text on both pages.</p>', 20);

        $this->assertNull(Fingerprint::difference("$head<i id=\"a-1111\"></i>", "$head<i id=\"a-2222\"></i>"));
        $shown = Fingerprint::difference(
            "$head<p>\n  Good   morning, Ann</p>$head",
            "$head<p>\n  Good   morning, Bob</p>$head",
        );
        $this->assertStringEndsWith('on both pages.</p><p> Good morning,', $shown);
        $this->assertLessThanOrEqual(100, strlen($shown));

        // One page is the other's beginning
        $this->assertSame('a', Fingerprint::difference('a', 'ab'));
        $this->assertSame('', Fingerprint::difference('a', 'b'));
        // Cut inside a letter
        $shown = Fingerprint::difference(str_repeat('ä', 100) . 'ä', str_repeat('ä', 100) . 'ö');
        $this->assertTrue(mb_check_encoding($shown, 'UTF-8'));
    }

    public function testALongPageIsQuick(): void
    {
        $page = '';
        for ($i = 1000; $i < 3000; $i++) {
            $page .= "<li id=\"item-$i\" data-target=\"#item-$i\"><a href=\"/p/$i\">Item</a> <b>text</b></li>\n";
        }
        $page .= '<script>' . str_repeat('var a = 1 < 2; ', 20000) . '</script>';
        $start = microtime(true);
        $this->assertSame(32, strlen(Fingerprint::of($page)));
        $this->assertLessThan(1.0, microtime(true) - $start);

        // Unclosed quotes and tags, as broken pages have them
        $start = microtime(true);
        Fingerprint::of('<i id="a-1111"></i>' . str_repeat('<div data-x="', 20000));
        Fingerprint::of('<i id="a-1111"></i>' . str_repeat('<script ', 20000));
        Fingerprint::of('<i id="a-1111"></i>' . str_repeat('<script>x ', 20000));
        $this->assertLessThan(1.0, microtime(true) - $start);
    }
}
