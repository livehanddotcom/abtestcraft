<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;
use livehand\abtestcraft\readypages\Questions;
use livehand\abtestcraft\readypages\Secrets;
use livehand\abtestcraft\readypages\Traits;

/**
 * Someone who makes up a cookie, a header or a parameter mustn't pass for another visitor: they'd get that one's page,
 * or worse, the page made for them would be sent to everyone like that one.
 */
final class ForgedVisitsTest extends Unit
{
    private const UUID = '8f3b21c9-d0e1-4f2a-8b3c-1234567890ab';

    /**
     * What each of the two sends, and what a page would ask
     *
     * @return array<string, array{array<string, mixed>, array<string, mixed>, string}>
     */
    public static function forgeries(): array
    {
        $cookie = static fn(string $name, string $value, bool $isSigned = false): array => [
            'cookies' => [$name => $value], 'signed' => $isSigned ? [$name] : [],
        ];
        $consent = static fn(string $value) => $cookie('cc_cookie', $value);
        $from = static fn(string $address) => ['headers' => ['referer' => $address]];
        $id = self::UUID;
        $yes = '{"categories":["necessary","marketing"],"consentId":"' . $id . '"}';

        $cases = [
            'signed by Craft' => [$cookie('access', 'granted', true), $cookie('access', 'signed granted')],
            '... with the mark itself' => [$cookie('access', 'granted', true), $cookie('access', "signed\0granted")],
            '... a consent cookie' => [
                $cookie('cc_cookie', $yes, true),
                $cookie('cc_cookie', $yes),
            ],
            'consent as text, not a yes or no' => [
                $consent('{"marketing":false,"consentId":"' . $id . '"}'),
                $consent('{"marketing":"false","consentId":"' . $id . '"}'),
            ],
            'consent with two answers in one' => [
                $consent('{"a":"x","b":"y","consentId":"' . $id . '"}'),
                $consent('{"a":"x\nb:y","consentId":"' . $id . '"}'),
            ],
            'consent under a name that says where it is' => [
                $consent('{"a":{"b":true},"consentId":"' . $id . '"}'),
                $consent('{"a/b":true,"consentId":"' . $id . '"}'),
            ],
            'consent as names instead of a list' => [$consent($yes), $consent(strtr($yes, [
                '["necessary","marketing"]' => '{"0":"necessary","1":"marketing"}',
            ]))],
            'consent that can\'t be read as JSON' => [$consent($yes), $consent(str_replace("\"$id\"", $id, $yes))],
            'consent encoded once more' => [$consent($yes), $consent(rawurlencode($yes))],
            '... in an unusual way' => [$consent($yes), $consent(strtolower(rawurlencode($yes)))],
            'consent in base64' => [$consent($yes), $consent(base64_encode($yes))],
            'consent with an ID too short to be found in a page' => [
                $consent('{"marketing":true,"consentId":"12345"}'), $consent('{"marketing":true,"consentId":"67890"}'),
            ],
            'consent given for an older version' => [
                $consent('{"marketing":true,"revision":2,"consentId":"' . $id . '"}'),
                $consent('{"marketing":true,"revision":1,"consentId":"' . $id . '"}'),
            ],
        ];
        $all = [];
        foreach ($cases as $name => [$real, $forged]) {
            $all[$name] = [$real, $forged, 'cookie ' . array_key_first($real['cookies'])];
            $all["$name, asked for all"] = [$real, $forged, 'cookie *'];
        }

        return $all + [
            'an ad\'s ID that says it is one' => [
                ['query' => 'gclid=Cj0KCQiA1234567890'], ['query' => 'gclid=%2B'], 'parameter gclid',
            ],
            '... with the mark itself' => [
                ['query' => 'gclid=Cj0KCQiA1234567890'], ['query' => 'gclid=%00'], 'parameter gclid',
            ],
            // (A page that cleans it up before it shows it doesn't have it in it as it was sent)
            '... with something in it no ID has' => [
                ['query' => 'gclid=Cj0KCQiA1234567890'], ['query' => 'gclid=Cj0KCQiA%3Cb%3E1234567890'], Questions::UNNOTICED,
            ],
            '... to be decoded once more' => [
                ['query' => 'gclid=Cj0KCQiA1234567890'], ['query' => 'gclid=Cj0K%2543QiA1234567890'], 'parameter gclid',
            ],
            '... too short to be found in a page' => [
                ['query' => 'gclid=Cj0KCQiA1234567890'], ['query' => 'gclid=a.1.2.3.4.5'], 'parameter *',
            ],
            'an ID in the address they came from' => [
                $from('https://example.com/?gclid=Cj0KCQiA1234567890'), $from('https://example.com/?gclid'), 'header referer',
            ],
            '... an empty one' => [
                $from('https://example.com/?gclid=Cj0KCQiA1234567890'), $from('https://example.com/?gclid='), 'header referer',
            ],
            'the address they came from, with a part no browser sends' => [
                $from('https://example.com/'), $from('https://example.com/#<b>'), 'header referer',
            ],
            '... with more characters' => [
                $from('https://example.com/?a=b'), $from('https://example.com/?&a=b'), 'header referer',
            ],
            'a site that asks for the page, seen by code that looks at all headers' => [
                [], ['headers' => ['origin' => 'https://evil.example']], 'header *',
            ],
            '... and at all of PHP\'s variables' => [
                [], ['headers' => ['origin' => 'https://evil.example']], 'server *',
            ],
            'a header browsers seldom send' => [[], ['headers' => ['te' => 'cheap pills']], 'header *'],
            '... seen in PHP\'s variables' => [[], ['headers' => ['te' => 'cheap pills']], 'server *'],
            'a proxy\'s number, too short to be found in a page' => [
                ['headers' => ['x-forwarded-port' => '443']], ['headers' => ['x-forwarded-port' => '81234']], 'header *',
            ],
            '... asked for by its name' => [
                ['headers' => ['x-forwarded-port' => '443']], ['headers' => ['x-forwarded-port' => '81234']],
                'header x-forwarded-port',
            ],
            'the name of an analytics tool\'s cookie' => [
                $cookie('_ga_B7K2', 'GS1.1.1234567890.1'), $cookie('_ga_cheap-pills', 'GS1.1.1234567890.1'), 'cookie *',
            ],
            // (Craft's request doesn't look into its headers for these)
            'who signed in at the web server' => [
                [], ['server' => ['PHP_AUTH_USER' => 'jane', 'PHP_AUTH_PW' => 'x']], Questions::UNNOTICED,
            ],
            'a page view with a content type' => [
                [], ['server' => ['CONTENT_TYPE' => 'application/json']], Questions::UNNOTICED,
            ],
        ];
    }

    /**
     * @dataProvider forgeries
     * @param array<string, mixed> $real
     * @param array<string, mixed> $forged
     */
    public function testNobodyPassesForAnother(array $real, array $forged, string $question): void
    {
        [$theirs, $made] = array_map($this->traits(...), [$real, $forged]);

        $this->assertNull($theirs->refusal);
        $isTold = $made->refusal !== null || $made->answers[$question] === null
            || $made->answers[$question] !== $theirs->answers[$question];
        $this->assertTrue($isTold, "$question: " . json_encode($theirs->answers[$question]));
    }

    /** ... but who only has another ID still gets the same page */
    public function testAnotherIdIsNoDifference(): void
    {
        $consent = static fn(string $id): array => [
            'cookies' => ['cc_cookie' => '{"categories":["necessary"],"consentId":"' . $id . '"}'],
        ];
        $pairs = [
            'cookie cc_cookie' => [$consent(self::UUID), $consent('9a4c32d0-e1f2-4a3b-9c4d-ba0987654321')],
            'cookie *' => [$consent(self::UUID), $consent('9a4c32d0-e1f2-4a3b-9c4d-ba0987654321')],
            'cookie * of analytics tools' => [
                ['cookies' => ['_ga' => 'GA1.1.1234567890.1703700000', '_ga_B7K2' => 'GS2.1.s1703700000$o1$g1$t1703700100$j60']],
                ['cookies' => ['_ga' => 'GA1.1.9876543210.1703711111', '_ga_B7K2' => 'GS2.1.s1703711111$o7$g0$t1703799999$j9']],
            ],
            'header *' => [
                ['headers' => ['cf-ray' => '8f3b21c9d0e1-IAD', 'x-forwarded-for' => '203.0.113.7, 10.0.0.1', 'cf-visitor' => '{"scheme":"https"}']],
                ['headers' => ['cf-ray' => '9a4c32d0e1f2-FRA', 'x-forwarded-for' => '198.51.100.23', 'cf-visitor' => '{"scheme":"https"}']],
            ],
            'parameter gclid' => [['query' => 'gclid=Cj0KCQiA1234567890'], ['query' => 'gclid=EAIaIQobChMI4L7b_8-GuP2w9xAB']],
            'parameter _gl' => [
                ['query' => '_gl=1*1h9x3ab*_ga*MTk4NzY1NDMyMS4xNzAz'], ['query' => '_gl=1*8k2m4cd*_ga*MTIzNDU2Nzg5MC4xNjAy'],
            ],
            'parameter igsh' => [['query' => 'igsh=MzRlODBiNWFlZA%3D%3D'], ['query' => 'igsh=NTc4MTIwNjQ2YQ%3D%3D']],
            'header referer' => [
                ['headers' => ['referer' => 'https://example.com/?gclid=Cj0KCQiA1234567890&x=1']],
                ['headers' => ['referer' => 'https://example.com/?gclid=EAIaIQob0987654321&x=1']],
            ],
        ];
        foreach ($pairs as $question => $visits) {
            $question = explode(' of ', $question)[0];
            [$one, $other] = array_map($this->traits(...), $visits);
            $this->assertNull($one->refusal, $question);
            $this->assertIsString($one->answers[$question], $question);
            $this->assertSame($one->answers[$question], $other->answers[$question], $question);
            $this->assertSame($one->values, $other->values, $question);
        }
    }

    /** What's left out is looked for in the page, however it's written there */
    public function testAPageWithAnIdInItIsNoticed(): void
    {
        $visit = $this->traits([
            'cookies' => ['cc_cookie' => '{"categories":["necessary"],"consentId":"' . self::UUID . '"}'],
            'query' => 'gclid=Cj0KCQiA-7b8GuP_2w9x',
        ]);
        $pages = [
            'as it is' => 'value="Cj0KCQiA-7b8GuP_2w9x"',
            'in lower case' => 'value="cj0kcqia-7b8gup_2w9x"',
            'cut off' => 'value="Cj0KCQiA-7b8Gu..."',
            'only its letters and digits' => 'value="Cj0KCQiA7b8GuP2w9x"',
            'a banner\'s' => '<p>Your ID: ' . self::UUID . '</p>',
            '... in capitals' => '<p>Your ID: ' . strtoupper(self::UUID) . '</p>',
            '... its first part' => '<p>Your ID: 8f3b21c9</p>',
        ];
        $written = $this->traits(['query' => 'gclid=Cj0K%43QiA-7b8GuP_2w9x']);
        $this->assertTrue(Secrets::areIn('<a href="?gclid=Cj0K%43QiA-7b8GuP_2w9x">', $written->secrets), 'Its own address');
        foreach ($pages as $how => $page) {
            $this->assertTrue(Secrets::areIn($page, $visit->secrets), $how);
        }
        $this->assertFalse(Secrets::areIn('<p>Our shoes, from 1234 to 5678</p>', $visit->secrets));
        // Letters alone can be a word
        $this->assertFalse(Secrets::areIn('A compatible Macintosh', ['Mozilla/5.0 (Macintosh; compatible; Mac OS X)']));
        foreach (['a&b <c> "d"', 'Jörg Müller', '203.0.113.7'] as $own) {
            foreach ([$own, htmlspecialchars($own), rawurlencode($own), urlencode($own), json_encode($own)] as $written) {
                $this->assertTrue(Secrets::areIn("<p>$written</p>", [$own]), $written);
            }
        }
    }

    /** @param array<string, mixed> $visit */
    private function traits(array $visit): Traits
    {
        $headers = ($visit['headers'] ?? []) + ['user-agent' => 'Mozilla/5.0', 'accept' => 'text/html'];
        $names = array_map(static fn(string $name) => 'HTTP_' . strtoupper(strtr($name, '-', '_')), array_keys($headers));

        return new Traits(
            $headers,
            $visit['cookies'] ?? [],
            $visit['query'] ?? '',
            array_combine($names, $headers) + ($visit['server'] ?? []),
            signed: $visit['signed'] ?? [],
        );
    }
}
