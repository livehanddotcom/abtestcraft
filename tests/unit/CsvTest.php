<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;
use livehand\abtestcraft\helpers\Csv;

/**
 * The CSV export can't carry a spreadsheet formula from a visitor's link
 */
class CsvTest extends Unit
{
    public function testFormulasAreShownAsText(): void
    {
        $this->assertSame("'=hyperlink(\"http://x\")", Csv::cell('=hyperlink("http://x")'));
        $this->assertSame("'+cmd", Csv::cell('+cmd'));
        $this->assertSame("'-2+3", Csv::cell('-2+3'));
        $this->assertSame("'@sum(a1)", Csv::cell('@sum(a1)'));
        $this->assertSame("'\tx", Csv::cell("\tx"));
    }

    public function testEverythingElseIsUnchanged(): void
    {
        $this->assertSame(-12.5, Csv::cell(-12.5));
        $this->assertSame(3, Csv::cell(3));
        $this->assertSame('-12.5', Csv::cell('-12.5'));
        $this->assertSame('spring-sale', Csv::cell('spring-sale'));
        $this->assertSame('', Csv::cell(''));
        $this->assertNull(Csv::cell(null));
        $this->assertSame(['Campaign', "'=1+1", 4], Csv::row(['Campaign', '=1+1', 4]));
    }
}
