<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use yii\web\HeaderCollection;

/**
 * The request's headers, telling Questions which of them are looked at
 */
final class AskedHeaders extends HeaderCollection
{
    public function get($name, $default = null, $first = true)
    {
        Questions::note('header', $name);

        return parent::get($name, $default, $first);
    }

    public function has($name)
    {
        Questions::note('header', $name);

        return parent::has($name);
    }

    public function remove($name)
    {
        Questions::note('header', $name);

        return parent::remove($name);
    }

    public function toArray()
    {
        Questions::note('header');

        return parent::toArray();
    }

    public function toOriginalArray()
    {
        Questions::note('header');

        return parent::toOriginalArray();
    }

    #[\ReturnTypeWillChange]
    public function getIterator()
    {
        Questions::note('header');

        return parent::getIterator();
    }

    #[\ReturnTypeWillChange]
    public function getCount()
    {
        Questions::note('header');

        return parent::getCount();
    }
}
