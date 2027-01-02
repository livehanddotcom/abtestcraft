<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;
use livehand\abtestcraft\readypages\RunningCode;

/**
 * When a page counts as made by the site's files as they are now, whatever PHP keeps in its OPcache
 */
class RunningCodeTest extends Unit
{
    private string $code;
    private string $template;

    protected function _before(): void
    {
        $this->code = (string) tempnam(sys_get_temp_dir(), 'code') . '.php';
        $this->template = (string) tempnam(sys_get_temp_dir(), 'template') . '.twig';
        file_put_contents($this->code, '<?php return 1;');
        file_put_contents($this->template, '{{ hours }}');
    }

    protected function _after(): void
    {
        foreach ([$this->code, $this->template] as $file) {
            unlink($file);
            unlink(substr($file, 0, (int) strrpos($file, '.')));
        }
    }

    /**
     * @dataProvider servers
     * @param int|null $startedAfter Seconds from the change to the start of PHP
     * @param array<int, bool|null> $expected By the seconds from the change to the request
     */
    public function testNewCodeCountsOncePhpHasReadIt(?int $looksEvery, ?int $startedAfter, array $expected): void
    {
        $changedAt = (int) filectime($this->code);
        $running = new RunningCode($looksEvery, $startedAfter === null ? null : $changedAt + $startedAfter);
        foreach ($expected as $madeAfter => $isRunning) {
            $since = (float) ($changedAt + $madeAfter);
            $this->assertSame($isRunning, $running->isOf([$this->code], $since), "$madeAfter seconds later");
        }
    }

    /** @return array<string, array{int|null, int|null, array<int, bool|null>}> */
    public static function servers(): array
    {
        return [
            'looks each time, or has no OPcache' => [0, null, [-5 => null, 0 => null, 1 => true]],
            'looks every two seconds' => [2, -9000, [0 => null, 2 => null, 3 => true]],
            'looks every minute' => [60, -9000, [1 => null, 60 => null, 61 => true]],
            'looks every hour, but was started since' => [3600, 1, [1 => true, 5 => true]],
            'never looks' => [null, -1, [0 => null, 1 => false, 90_000 => false]],
            'never looks, and was started since' => [null, 30, [0 => null, 31 => true]],
            'never looks, and was started in the same second' => [null, 0, [0 => null, 1 => true]],
            'never looks, and doesn\'t tell' => [null, null, [0 => null, 1 => false, 3600 => false, 3601 => true]],
        ];
    }

    public function testATemplateCountsAtOnceWhereTwigCanTellPhp(): void
    {
        $since = filectime($this->template) + 1.0;
        $startedAt = (int) $since - 9000;
        $this->assertTrue((new RunningCode(null, $startedAt))->isOf([$this->template], $since));
        $this->assertTrue((new RunningCode(3600, $startedAt))->isOf([$this->template], $since));
        $this->assertFalse((new RunningCode(null, null))->isOf([$this->template], $since));
        $this->assertFalse((new RunningCode(null, $startedAt))->isOf([$this->template, $this->code], $since));
    }

    public function testCodeThatIsntThereAnyMoreRanAsItWasBefore(): void
    {
        $since = filectime($this->code) + 9000.0;
        $startedAt = (int) $since - 100;
        foreach ([[null, $startedAt, false], [null, null, false], [2, $startedAt, null], [0, null, null]] as $server) {
            [$looksEvery, $started, $expected] = $server;
            $running = new RunningCode($looksEvery, $started);
            $this->assertSame($expected, $running->isOf(['/gone/Geo.php', $this->code], $since), json_encode($server));
            // (A site needn't have all the folders it could have)
            $this->assertTrue($running->isOf([$this->code, '/gone/translations'], $since), json_encode($server));
        }
    }

    public function testTheTimeACopyBroughtAlongDoesntCount(): void
    {
        touch($this->code, strtotime('2020-01-01'));
        $since = filectime($this->code) + 1.0;
        $startedAt = (int) $since - 9000;
        $this->assertFalse((new RunningCode(null, $startedAt))->isOf([$this->code], $since), 'An old file, put here now');

        touch($this->code, (int) $since + 5000);
        $this->assertTrue((new RunningCode(0, null))->isOf([$this->code], $since + 1), 'A file from the future');
    }
}
