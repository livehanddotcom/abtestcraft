<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\web\Response;
use livehand\abtestcraft\models\Decision;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\versioncache\BlitzCopies;
use livehand\abtestcraft\versioncache\Generations;
use livehand\abtestcraft\versioncache\VersionKey;
use yii\caching\ArrayCache;

final class VersionCacheStorageTest extends Unit
{
    public function testRetiredKeysAndMissingGenerationCannotReachOldFiles(): void
    {
        $original = Craft::$app->getCache();
        Craft::$app->set('cache', new ArrayCache());
        try {
            $first = Generations::read(41);
            $other = Generations::read(42);
            self::assertSame(32, strlen($first));
            self::assertSame($first, Generations::read(41));
            Generations::rotate(41);
            self::assertNotSame($first, Generations::read(41));
            self::assertSame($other, Generations::read(42));
            Generations::rotate();
            self::assertNotSame($other, Generations::read(42));
            $latest = Generations::read(41);
            Craft::$app->getCache()->flush();
            self::assertNotSame($latest, Generations::read(41));
        } finally {
            Craft::$app->set('cache', $original);
        }
    }

    /** @group needs-blitz */
    public function testNoUnchosenReadOrSaveEvenForAnExistingKey(): void
    {
        $blitz = Craft::$app->getPlugins()->getPlugin('blitz');
        if (!$blitz) {
            $this->markTestSkipped('Requires Blitz');
        }
        $copies = new BlitzCopies($blitz);
        $test = new Test([
            'id' => 41, 'siteId' => 1, 'status' => 'running', 'uid' => '6b713d02b1c0',
            'dateUpdated' => new \DateTime(),
        ]);
        $key = VersionKey::fromDecision(new Decision(Decision::EXCLUDED, $test), 1, 'sample', str_repeat('a', 32));
        $event = new \putyourlightson\blitz\events\ResponseEvent(['siteUri' => $key->model(), 'response' => new Response()]);
        $copies->beforeGet($event);
        self::assertFalse($event->isValid);
        $event->isValid = true;
        $copies->beforeSave($event);
        self::assertFalse($event->isValid);
        $event->siteUri->uri = 'sample';
        $event->isValid = true;
        $copies->denyPlain = true;
        $copies->beforeSave($event);
        self::assertFalse($event->isValid);
    }
}
