<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use livehand\abtestcraft\readypages\ConsentAnswers;
use PHPUnit\Framework\TestCase;

/**
 * What visitors told a consent banner: two who said the same are alike, two who didn't never are.
 */
class ConsentAnswersTest extends TestCase
{
    /**
     * Banners' cookies as they come, with `ID` and `TIME` for what's another one each time: twice the same answers,
     * then other ones
     */
    public function banners(): array
    {
        $json = static fn(array $data) => (string) json_encode($data);

        return [
            'Cookiebot' => [
                "{stamp:'ID',necessary:true,preferences:false,statistics:true,marketing:false,method:'explicit',ver:1,utc:TIME}",
                "{stamp:'ID',necessary:true,preferences:false,statistics:false,marketing:false,method:'explicit',ver:1,utc:TIME}",
            ],
            'OneTrust' => [
                'isGpcEnabled=0&datestamp=Sun Dec 27 2026 10:00:00 GMT+0100 (Mitteleuropäische Normalzeit)&version=202401.1.0'
                    . '&consentId=ID&interactionCount=1&landingPath=https://www.example.com/a?b=c1234'
                    . '&groups=C0001:1,C0002:0,C0003:1&AwaitingReconsent=false',
                'isGpcEnabled=0&datestamp=Sun Dec 27 2026 10:00:00 GMT+0100 (Mitteleuropäische Normalzeit)&version=202401.1.0'
                    . '&consentId=ID&interactionCount=1&landingPath=https://www.example.com/a?b=c1234'
                    . '&groups=C0001:1,C0002:1,C0003:1&AwaitingReconsent=false',
            ],
            'CookieYes' => [
                'consentid:ID,consent:yes,action:yes,necessary:yes,functional:no,analytics:yes,advertisement:no',
                'consentid:ID,consent:yes,action:yes,necessary:yes,functional:no,analytics:no,advertisement:no',
            ],
            'cookieconsent' => [
                $json(['categories' => ['necessary', 'analytics'], 'revision' => 0, 'consentId' => 'ID', 'expirationTime' => 'TIME']),
                $json(['categories' => ['necessary'], 'revision' => 0, 'consentId' => 'ID', 'expirationTime' => 'TIME']),
            ],
            'CookieLawInfo, in base64' => [
                base64_encode($json(['necessary' => true, 'analytics' => true, 'ad' => false])),
                base64_encode($json(['necessary' => true, 'analytics' => false, 'ad' => false])),
            ],
            'Borlabs' => [
                rawurlencode($json(['consents' => ['essential' => ['borlabs-cookie'], 'statistics' => ['matomo']], 'uid' => 'ID', 'version' => '1'])),
                rawurlencode($json(['consents' => ['essential' => ['borlabs-cookie']], 'uid' => 'ID', 'version' => '1'])),
            ],
            'Klaro' => [
                rawurlencode($json(['matomo' => true, 'youtube' => false])),
                rawurlencode($json(['matomo' => true, 'youtube' => true])),
            ],
            'tarteaucitron' => ['!gtag=true!youtube=wait', '!gtag=false!youtube=wait'],
            'Civic' => [
                $json(['necessaryCookies' => [], 'optionalCookies' => ['analytics' => 'accepted', 'marketing' => 'revoked'], 'consentDate' => 'TIME', 'consentExpiry' => 90, 'user' => 'ID']),
                $json(['necessaryCookies' => [], 'optionalCookies' => ['analytics' => 'accepted', 'marketing' => 'accepted'], 'consentDate' => 'TIME', 'consentExpiry' => 90, 'user' => 'ID']),
            ],
            'HubSpot' => ['1:true,2:false,3:false', '1:true,2:true,3:false'],
            'Zaraz' => [
                $json(['hHdd' => true, 'rHgN' => false, 'dqVY' => true, 'QKlR' => false, 'cdtf' => false]),
                $json(['hHdd' => true, 'rHgN' => false, 'dqVY' => false, 'QKlR' => false, 'cdtf' => false]),
            ],
            'Cookie Information' => [
                $json(['timestamp' => 'TIME', 'consents_approved' => ['cookie_cat_necessary', 'cookie_cat_statistic'], 'consents_denied' => ['cookie_cat_marketing'], 'user_uid' => 'ID']),
                $json(['timestamp' => 'TIME', 'consents_approved' => ['cookie_cat_necessary'], 'consents_denied' => ['cookie_cat_statistic', 'cookie_cat_marketing'], 'user_uid' => 'ID']),
            ],
        ];
    }

    /**
     * @dataProvider banners
     */
    public function testOnlyWhatWasSaidCounts(string $said, string $other): void
    {
        $someone = static fn(string $cookie, string $id, string $time) => new ConsentAnswers(
            strtr($cookie, ['ID' => $id, 'TIME' => $time]),
        );
        $ann = $someone($said, '8f3b21c9-d0e1-4f2a-8b3c-1234567890ab', '1767000000000');
        $bob = $someone($said, '9a4c32d0-e1f2-4a3b-9c4d-ba0987654321', '1767999999999');
        $eve = $someone($other, '8f3b21c9-d0e1-4f2a-8b3c-1234567890ab', '1767000000000');
        $this->assertNotSame('', $ann->short);
        $this->assertSame($ann->short, $bob->short);
        $this->assertNotSame($ann->short, $eve->short);
        $this->assertIsString($ann->exact);
        $this->assertSame($ann->exact, $bob->exact);
        $this->assertNotSame($ann->exact, $eve->exact);
        $this->assertStringNotContainsString('1234567890ab', $ann->short . $ann->exact);
        $hasId = str_contains($said, 'ID');
        $this->assertSame($hasId, in_array('8f3b21c9-d0e1-4f2a-8b3c-1234567890ab', $ann->leftOut, true));
    }

    /** ... but nothing that says something is left out: the version it was given for, an empty ID */
    public function testOnlyIdsAndTimesAreLeftOut(): void
    {
        $times = [
            '2026-12-27T10:00:00.000Z', '2026-12-27', '2026-12-27 10:00:00', '1767000000', 'Sun, 27 Dec 2026 10:00:00 GMT',
            'Sun Dec 27 2026 10:00:00 GMT-0600 (Central Standard Time)', '2026-12-27T10:00:00+01:00',
        ];
        foreach ($times as $time) {
            $answers = new ConsentAnswers('{"marketing":true,"closed":"' . $time . '"}');
            $this->assertSame([$time], $answers->leftOut);
            $this->assertStringEndsWith('{"marketing":true,"closed":"' . "\0" . '"}', (string) $answers->exact);
        }
        $kept = [
            '"consentId":""', '"consentId":null', '"utc":0', '"stamp":"-1"', '"version":"6.26.0"', '"revision":1767000000',
            '"consentId":false', '"closed":"27 Dec"', '"consentId":"1234567"', '"expires":365',
        ];
        foreach ($kept as $pair) {
            $answers = new ConsentAnswers('{"marketing":true,' . $pair . '}');
            $this->assertSame([], $answers->leftOut);
            $this->assertStringEndsWith('{"marketing":true,' . $pair . '}', (string) $answers->exact);
        }
        // Their own, but not the way an ID or a time is written
        foreach (['"consentId":"<b>12345</b>"', '"closed":"27/12/2026 at 10"'] as $pair) {
            $this->assertNull((new ConsentAnswers('{"marketing":true,' . $pair . '}'))->exact, $pair);
        }
    }

    /** The answers are in it, but only the banner knows how: a page that reads it is for one visitor */
    public function testWhatCanNotBeReadIsTheirsAlone(): void
    {
        foreach ([
            'CPXxRfAPXxRfAAfKABENB-CgAAAAAAAAAAYgAAAAAAAA.YAAAAAAAAAAA',
            'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.dozjgNryP4J3jVmNHl0w5N_XgL0n3I9PlFUP0THsR8U',
        ] as $cookie) {
            $this->assertNull((new ConsentAnswers($cookie))->exact, $cookie);
        }
    }
}
