<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;

/**
 * A server's PHP can compile methods that run often (opcache.jit). When PHP 8.2 or 8.3 is set to 1235 or 1215 and does
 * so while a method is called through `self::name(...)`, every direct call from then on frees memory that isn't the
 * method's: PHP crashes, then or later. So a method that's handed on like that isn't called in any other way.
 */
class OwnCallablesTest extends Unit
{
    public function testNoMethodIsBothHandedOnAndCalled(): void
    {
        $code = '';
        $folder = new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src', \FilesystemIterator::SKIP_DOTS);
        foreach (new \RecursiveIteratorIterator($folder) as $file) {
            $code .= $file->getExtension() === 'php' ? php_strip_whitespace($file->getPathname()) : '';
        }
        preg_match_all('/(?:::|->)(\w+)\(\.\.\.\)/', $code, $handedOn);
        $this->assertContains('cell', $handedOn[1], 'There are some');

        preg_match_all('/(?:::|->)(\w+)\((?!\.\.\.\))/', $code, $called);
        $this->assertSame(
            [],
            array_values(array_intersect(array_unique($handedOn[1]), $called[1])),
            'Hand on a function that calls it instead: static fn(string $name) => self::part($name)',
        );
    }
}
