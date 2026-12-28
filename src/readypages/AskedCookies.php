<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use yii\web\CookieCollection;

/**
 * The request's cookies, telling Questions which of them are looked at
 */
final class AskedCookies extends CookieCollection
{
    public function get($name)
    {
        Questions::note('cookie', $name);

        return parent::get($name);
    }

    public function getValue($name, $defaultValue = null)
    {
        Questions::note('cookie', $name);

        return parent::getValue($name, $defaultValue);
    }

    public function has($name)
    {
        Questions::note('cookie', $name);

        return parent::has($name);
    }

    public function toArray()
    {
        Questions::note('cookie');

        return parent::toArray();
    }

    #[\ReturnTypeWillChange]
    public function getIterator()
    {
        Questions::note('cookie');

        return parent::getIterator();
    }

    #[\ReturnTypeWillChange]
    public function getCount()
    {
        Questions::note('cookie');

        return parent::getCount();
    }
}
