<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Craft;
use livehand\abtestcraft\tests\Support\EdgeCase;
use craft\records\Site;
use livehand\abtestcraft\edge\EdgeGrant;
use livehand\abtestcraft\edge\EdgeOutput;
use livehand\abtestcraft\edge\EdgePolicy;
use livehand\abtestcraft\edge\EdgeProtocol;
use livehand\abtestcraft\models\Decision;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\records\VisitorRecord;
use livehand\abtestcraft\versioncache\Generations;
use livehand\abtestcraft\versioncache\VersionKey;
use yii\base\Event;

final class EdgeGrantIntegrationTest extends EdgeCase
{
    public function testExactMembershipOnly(): void
    {
        $test = $this->experiment();
        $item = $this->member($test);
        self::assertSame($item, EdgeGrant::membership($test, 'control'));
        $name = $this->assignment($test);
        $good = $_COOKIE[$name];
        foreach (['control', $good . '.', $good . '.extra', ' ' . $good, strtoupper($good),
            substr($good, 0, -1), str_replace('control', 'variant', $good), [$good]] as $bad) {
            $_COOKIE[$name] = $bad;
            self::assertNull(EdgeGrant::membership($test, 'control'));
        }
    }

    /** @group needs-blitz */
    public function testGrantBindsSortedLocalRowsRawConsentAndCookieOptions(): void
    {
        $this->requireBlitz();
        $this->settings->requireConsent = true;
        $first = $this->experiment();
        $second = $this->experiment(2);
        $other = $this->experiment(4);
        // Add a site record inside the rollback, even on the single-site CI seed.
        $site = new Site();
        $site->groupId = $this->site->groupId;
        $site->name = $site->handle = 'edge' . bin2hex(random_bytes(6));
        $site->language = 'en';
        $site->primary = false;
        $site->sortOrder = 99;
        self::assertTrue($site->save(false));
        $other->siteId = (int)$site->id;
        TestRecord::updateAll(['siteId' => $other->siteId], ['id' => $other->id]);
        $this->member($other);
        $b = $this->member($second, 'variant');
        $a = $this->member($first);
        $id = $_COOKIE['_abtestcraft_vid'];
        self::assertCount(3, $this->plugin->tests->getRunningTestsOfVisitor($id));
        $meta = EdgePolicy::metadata($this->plugin, EdgeProtocol::site());
        $this->request->headers->set('Cookie', 'CookieConsent=example%2Cbanner; _abtestcraft_consent=1');
        EdgeOutput::$cookies = [];
        $start = time();
        EdgeGrant::settle($this->plugin, new Decision(Decision::IN_TEST, $first, 'control', true), $this->response);
        self::assertCount(1, EdgeOutput::$cookies);
        [$name, $token, $options] = EdgeOutput::$cookies[0];
        self::assertSame('_abtestcraft_vk', $name);
        $expiry = $options['expires'];
        self::assertGreaterThanOrEqual($start + 1800, $expiry);
        self::assertLessThanOrEqual(time() + 1800, $expiry);
        self::assertSame(['expires' => $expiry, 'path' => '/', 'secure' => true, 'httponly' => true,
            'samesite' => 'Lax'], $options);
        $prefix = "1.1.$this->siteId.$expiry.$a.$b";
        $fields = [$prefix, $this->host, $this->base, 'abtc1.1', $meta['policy'], $id, 'Mozilla/5.0 EdgeFixture'];
        foreach ($meta['cookies']['consent'] as $cookie) {
            $fields[] = $cookie;
            $fields[] = match ($cookie) {
                'CookieConsent' => '1example%2Cbanner', '_abtestcraft_consent' => '11', default => '0',
            };
        }
        self::assertSame($prefix . '.' . $this->mac(['ABTC1/grant', ...array_map(self::encoded(...), $fields)]), $token);
        self::assertStringContainsString('private', $this->response->headers->get('Cache-Control'));
    }

    /** @group needs-blitz */
    public function testUnsettledOrIneligibleNavigationAndMismatchExpiry(): void
    {
        $this->requireBlitz();
        $test = $this->experiment();
        $this->settings->requireConsent = true;
        $this->member($test);
        $choice = new Decision(Decision::IN_TEST, $test, 'control', true);
        $policy = EdgePolicy::metadata($this->plugin, EdgeProtocol::site())['cookies'];
        $settle = function() use ($choice) {
            EdgeOutput::$cookies = [];
            EdgeGrant::settle($this->plugin, $choice, $this->response);
            return EdgeOutput::$cookies;
        };
        self::assertCount(1, $settle());
        foreach (['Purpose', 'Sec-Purpose', 'X-Purpose', 'X-Moz', 'Turbo-Visit', 'Turbo-Referrer',
            'Sec-Fetch-Mode', 'Sec-Fetch-Dest'] as $header) {
            $this->web('/fr/page');
            $this->request->headers->set($header, 'prefetch');
            self::assertSame([], $settle(), $header);
        }
        $this->web('/fr/page?utm_source=x');
        self::assertSame([], $settle());
        $this->web('/fr/page');
        $cookies = $_COOKIE;
        foreach (['_abtestcraft_vid', '_abtestcraft_on', '_abtestcraft_consent', $this->assignment($test)] as $name) {
            unset($_COOKIE[$name]);
            self::assertSame([], $settle(), $name);
            $_COOKIE = $cookies;
        }
        foreach ([$policy['session'], $policy['identity']] as $name) {
            $_COOKIE[$name] = 'present';
            self::assertSame([], $settle(), $name);
            $_COOKIE = $cookies;
        }
        $_COOKIE[$this->assignment($test)] = 'control.000000000000';
        self::assertSame([], $settle());
        $_COOKIE[EdgeGrant::NAME] = 'prior';
        [[$name, $value, $options]] = $settle();
        self::assertSame([EdgeGrant::NAME, '', 1], [$name, $value, $options['expires']]);
        $_COOKIE = $cookies;
        self::assertCount(1, $settle());
        VisitorRecord::deleteAll(['testId' => $test->id]);
        self::assertSame([], $settle());
    }

    /** @group needs-blitz */
    public function testReportOnlyGrantsForSuccessfulCountedVisitsWithSwitchOn(): void
    {
        $this->requireBlitz();
        $test = $this->experiment();
        $this->member($test);
        $choice = new Decision(Decision::IN_TEST, $test, 'control', true);
        $key = VersionKey::fromDecision($choice, $this->siteId, $this->page()->uri, Generations::read($test->id));
        foreach (['hit', 'miss', 'off', 'bypass', 'form', 'targeting'] as $case) {
            $this->settings->edgeMode = $case !== 'off';
            $decision = $case === 'targeting' ? new Decision(Decision::NOT_JOINING, $test, 'control') : $choice;
            if ($case === 'form') {
                $decision = $choice->with(['isFormAnswer' => true]);
            }
            $this->web('/fr/page');
            $cache = $this->cacheAttempt(['decision' => $decision, 'protected' => true,
                'key' => VersionKey::fromDecision($decision, $this->siteId, $this->page()->uri, Generations::read($test->id))]);
            if ($case === 'bypass') {
                $cache->cancel('uri-policy');
            }
            $cache->hit = $case === 'miss' ? null : 'layer one';
            $cache->settle($this->response);
            EdgeOutput::$cookies = [];
            $cache->report(new Event(['sender' => $this->response]));
            self::assertCount(in_array($case, ['hit', 'miss'], true) ? 1 : 0, EdgeOutput::$cookies, $case);
            if ($case === 'off') {
                self::assertSame('layer one', $cache->hit);
                self::assertStringContainsString('private', $this->response->headers->get('Cache-Control'));
                self::assertSame('control', $key->label);
            }
        }
    }
}
