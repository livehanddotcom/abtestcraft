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
                'isGpcEnabled=0&datestamp=Sat+Dec+27+2026+10%3A00%3A00+GMT&version=202401.1.0&consentId=ID&interactionCount=1'
                    . '&groups=C0001%3A1%2CC0002%3A0%2CC0003%3A1&AwaitingReconsent=false',
                'isGpcEnabled=0&datestamp=Sat+Dec+27+2026+10%3A00%3A00+GMT&version=202401.1.0&consentId=ID&interactionCount=1'
                    . '&groups=C0001%3A1%2CC0002%3A1%2CC0003%3A1&AwaitingReconsent=false',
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
        ];
    }

    /**
     * @dataProvider banners
     */
    public function testOnlyWhatWasSaidCounts(string $said, string $other): void
    {
        $someone = static fn(string $cookie, string $id, string $time) => strtr($cookie, ['ID' => $id, 'TIME' => $time]);
        $ann = $someone($said, '8f3b21c9-d0e1-4f2a-8b3c-1234567890ab', '1767000000000');
        $bob = $someone($said, '9a4c32d0-e1f2-4a3b-9c4d-ba0987654321', '1767999999999');
        $eve = $someone($other, '8f3b21c9-d0e1-4f2a-8b3c-1234567890ab', '1767000000000');
        foreach ([ConsentAnswers::in(...), ConsentAnswers::all(...)] as $read) {
            $this->assertNotSame('', (string) $read($ann));
            $this->assertSame($read($ann), $read($bob));
            $this->assertNotSame($read($ann), $read($eve));
        }
        $this->assertStringNotContainsString('1234567890ab', ConsentAnswers::in($ann));
    }

    /** The answers are in it, but only the banner knows how: a page that reads it is for one visitor */
    public function testWhatCanNotBeReadIsTheirsAlone(): void
    {
        foreach ([
            'CPXxRfAPXxRfAAfKABENB-CgAAAAAAAAAAYgAAAAAAAA.YAAAAAAAAAAA',
            'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.dozjgNryP4J3jVmNHl0w5N_XgL0n3I9PlFUP0THsR8U',
        ] as $cookie) {
            $this->assertNull(ConsentAnswers::all($cookie), $cookie);
        }
    }
}
