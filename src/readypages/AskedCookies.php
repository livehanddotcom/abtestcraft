<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use yii\web\Cookie;
use yii\web\CookieCollection;

/**
 * The request's cookies, telling Questions which of them are looked at
 */
final class AskedCookies extends CookieCollection
{
    /**
     * @var (\Closure(): array<string, Cookie>)|null Looks them up once someone asks for one, as Craft does: until then
     *      code can add to them (`$_COOKIE`)
     */
    public ?\Closure $source = null;

    public function get($name)
    {
        $this->asked($name);

        return parent::get($name);
    }

    public function getValue($name, $defaultValue = null)
    {
        $this->asked($name);

        return parent::getValue($name, $defaultValue);
    }

    public function has($name)
    {
        $this->asked($name);

        return parent::has($name);
    }

    public function toArray()
    {
        $this->asked();

        return parent::toArray();
    }

    #[\ReturnTypeWillChange]
    public function getIterator()
    {
        $this->asked();

        return parent::getIterator();
    }

    #[\ReturnTypeWillChange]
    public function getCount()
    {
        $this->asked();

        return parent::getCount();
    }

    /** @param mixed $name Null when all of them were looked at */
    private function asked(mixed $name = null): void
    {
        Questions::note('cookie', $name);
        if ($this->source !== null) {
            [$source, $this->source] = [$this->source, null];
            $this->fromArray($source());
        }
    }
}
