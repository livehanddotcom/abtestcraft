<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;
use livehand\abtestcraft\readypages\ReadyPage;

final class ReadyPageTest extends Unit
{
    /** Where each visitor's own goes, a form's token, moves along: the server would refuse the form otherwise */
    public function testSomethingMoreInAPageMovesWhatComesAfterIt(): void
    {
        $html = '<html class=""><script>a</script><input value=""><script src="b"></script>';
        $after = static fn(string $what): int => strpos($html, $what) + strlen($what);
        $page = [
            'html' => $html,
            'headers' => ['content-type' => ['text/html']],
            'values' => [[$after('class="'), 'id', ['x']], [$after('value="'), 'token', [7, 8]]],
            'mark' => strpos($html, ' src="b"'),
            'join' => $after('a</script>'),
            'until' => 99,
        ];
        $before = static fn(array $of, int $place): string => substr($of['html'], 0, $place);

        $more = ReadyPage::withMore($page, $page['join'], '<b>four</b>');
        $more = ReadyPage::withMore($more, $more['mark'], ' data-x="1"');

        $this->assertSame(
            '<html class=""><script>a</script><b>four</b><input value=""><script data-x="1" src="b"></script>',
            $more['html'],
        );
        $this->assertStringEndsWith('class="', $before($more, $more['values'][0][0]));
        $this->assertStringEndsWith('<input value="', $before($more, $more['values'][1][0]));
        $this->assertStringEndsWith('<b>four</b>', $before($more, $more['join']));
        $this->assertStringEndsWith('<script data-x="1"', $before($more, $more['mark']));
        $this->assertSame([['id', ['x']], ['token', [7, 8]]], array_map(
            static fn(array $value) => array_slice($value, 1),
            $more['values'],
        ));
        $this->assertSame([99, $page['headers']], [$more['until'], $more['headers']]);

        // A page that's being made has no more than its HTML, and one can have no room for a script
        $this->assertSame('a-b', ReadyPage::withMore(['html' => 'ab'], 1, '-')['html']);
        $this->assertNull(ReadyPage::withMore(['mark' => null] + $page, 1, '-')['mark']);
    }
}
