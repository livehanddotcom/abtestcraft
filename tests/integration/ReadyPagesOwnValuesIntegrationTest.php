<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\db\Query;
use craft\helpers\Db;
use livehand\abtestcraft\tests\Support\ReadyVisits;

/**
 * Tested pages kept ready (ReadyPagesService): what in a page belongs to one visitor (form tokens, a script's one-time
 * code, what form plugins put in their forms) is that visitor's own in a stored page too, and works
 */
final class ReadyPagesOwnValuesIntegrationTest extends Unit
{
    use ReadyVisits;

    private const LOGIN = <<<'TWIG'
        <form method="post">{{ csrfInput() }}{{ actionInput('users/login') }}
        <input type="text" name="loginName"><input type="password" name="password"></form>
        <script>var token = "{{ craft.app.request.csrfToken|e('js') }}";</script>
        <p id="extra">?token={{ craft.app.request.csrfToken|url_encode }}</p>
        TWIG;

    public function testEachVisitorGetsTheirOwnFormToken(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage(self::LOGIN);
        $made = $this->makeReady();
        $ready = $this->visit(1);
        $this->assertTrue(self::isReady($ready));

        // The same token wherever the page has it, and nobody else's
        $token = $this->inputs($ready)['CRAFT_CSRF_TOKEN'];
        $this->assertNotSame($this->inputs($made)['CRAFT_CSRF_TOKEN'], $token);
        $this->assertStringContainsString(rawurldecode(explode('=', $this->extra($ready), 2)[1]), $token);
        preg_match('/var token = (".*?");/', $ready['body'], $found);
        $this->assertSame($token, json_decode($found[1]));
        $without = fn(array $response): string => str_replace(
            [$this->inputs($response)['CRAFT_CSRF_TOKEN'], substr($this->extra($response), 7)],
            '',
            (string) preg_replace('/var token = ".*?";/', '', $response['body']),
        );
        $this->assertSame($without($made), $without($ready), 'Nothing else is another');
        $this->assertSame($made['headers']['cache-control'], $ready['headers']['cache-control']);
        $this->assertSame(array_keys($made['newCookies']), array_keys($ready['newCookies']));

        // It's right for their cookie, and wrong for anyone else's
        $answers = ['loginName' => 'nobody', 'password' => 'wrong-password'];
        $sent = $this->sendForm($ready, $answers);
        $this->assertStringContainsString('Invalid username or password', $sent['body']);
        $sent = $this->sendForm(['cookies' => $made['cookies']] + $ready, $answers);
        $this->assertStringContainsString('Unable to verify your data submission', $sent['body']);

        // Someone who has the cookie keeps it, and gets a token for it
        $again = $this->visit(1, $ready['cookies']);
        $this->assertTrue(self::isReady($again));
        $this->assertArrayNotHasKey('CRAFT_CSRF_TOKEN', $again['newCookies']);
        $this->assertStringContainsString('Invalid username or password', $this->sendForm($again, $answers)['body']);
    }

    /** The page's script asks for the token: nothing on the page is anyone's own */
    public function testAFormThatGetsItsTokenLaterIsTheSameForEveryone(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage('<form method="post">{{ csrfInput({async: true}) }}</form>');
        $made = $this->makeReady();
        $ready = $this->visit(1);
        $this->assertTrue(self::isReady($ready));
        if (property_exists(Craft::$app->getConfig()->getGeneral(), 'asyncCsrfInputs')) {
            $this->assertStringContainsString('users/session-info', stripslashes($ready['body']));
            $this->assertSame($made['body'], $ready['body']);
        } else {
            // (Older versions of Craft put the token in the page all the same)
            $tokens = array_map(fn(array $page) => $this->inputs($page)['CRAFT_CSRF_TOKEN'], [$made, $ready]);
            $this->assertCount(2, array_unique($tokens));
        }
    }

    /** `{{ svg(entry.icon.one()) }}`: Craft gives the drawing's parts other names each time */
    public function testAPageWithADrawingIsReady(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage(<<<'TWIG'
            {{ svg('<svg id="Layer_1" viewBox="0 0 9 9"><defs><style>.a{fill:red}</style></defs><path class="a" d="M0 0"/></svg>') }}
            TWIG);
        $names = [];
        foreach ([$this->makeReady(), $this->visit(1)] as $i => $response) {
            $this->assertSame($i > 0, self::isReady($response));
            $this->assertSame(1, preg_match('/<svg id="([a-z]{10})-Layer_1"/i', $response['body'], $found), $response['body']);
            $names[] = $found[1];
        }
        $this->assertCount(2, array_unique($names));
    }

    public function testAPageWithItsOwnContentSecurityPolicyGetsNewCodesEachTime(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage(<<<'TWIG'
            {% set code = craft.app.security.generateRandomString(20) %}
            {% header "Content-Security-Policy: script-src 'self' 'nonce-#{code}'" %}
            <script nonce="{{ code }}">var a;</script><script nonce="{{ code }}">var b;</script>
            TWIG);
        $codes = [];
        foreach ([$this->makeReady(), $this->visit(1), $this->visit(2)] as $i => $response) {
            $this->assertSame($i > 0, self::isReady($response));
            $policy = $response['headers']['content-security-policy'];
            $this->assertSame(1, preg_match("/^script-src 'self' 'nonce-([^']+)'$/", $policy, $found), $policy);
            preg_match_all('/<script nonce="([^"]+)">var [ab];/', $response['body'], $scripts);
            $this->assertSame([$found[1], $found[1]], $scripts[1]);
            $codes[] = $found[1];
        }
        $this->assertCount(3, array_unique($codes));
    }

    /**
     * A module that sends the policy with every response, and gives its code to the templates
     */
    public function testAPageUnderTheSitesContentSecurityPolicyHasThatRequestsCode(): void
    {
        $this->keepReady([], <<<'PHP'
            $code = Craft::$app->getSecurity()->generateRandomString(20);
            Craft::$app->getResponse()->getHeaders()->set('Content-Security-Policy', "script-src 'nonce-$code'");
            Craft::$app->params['code'] = $code;
            PHP);
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage('<script nonce="{{ craft.app.params.code }}">var a;</script>');
        $codes = [];
        foreach ([$this->makeReady(), $this->visit(1), $this->visit(2)] as $i => $response) {
            $this->assertSame($i > 0, self::isReady($response));
            preg_match('/<script nonce="([^"]+)">var a;/', $response['body'], $script);
            $this->assertSame("script-src 'nonce-$script[1]'", $response['headers']['content-security-policy']);
            $codes[] = $script[1];
        }
        $this->assertCount(3, array_unique($codes));
    }

    /**
     * @dataProvider forms
     * @group needs-forms
     * @param array<string, string> $answers
     * @param class-string<\craft\base\Element> $submission
     * @param string[] $own The fields with something of this visitor's in them
     */
    public function testFormPluginsFormsCanBeSentFromAStoredPage(
        string $twig,
        array $answers,
        string $submission,
        array $own,
    ): void {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        // (With a list that goes by other elements than those in it, which could be any)
        $this->addToPage($twig . "{{ craft.entries.section('articles').blocks(':notempty:').count() }}");
        $made = $this->makeReady();
        $first = $this->visit(1);
        $second = $this->visit(2);
        $count = static fn(): int => (int) $submission::find()->status(null)->count();
        $before = $count();
        foreach ([1 => $first, 2 => $second] as $who => $ready) {
            $this->assertTrue(self::isReady($ready));
            $sent = $this->sendForm($ready, $answers);
            $this->assertTrue($sent['json']['success'] ?? false, substr($sent['body'], 0, 500));
            $this->assertSame($before + $who, $count());
        }
        $this->assertTrue(self::isReady($this->visit(3)), 'Others\' answers aren\'t on the page');

        [$ofFirst, $ofSecond] = [$this->inputs($first), $this->inputs($second)];
        $this->assertSame(array_keys($this->inputs($made)), array_keys($ofFirst));
        foreach ($ofFirst as $name => $value) {
            $isOwn = $name === 'CRAFT_CSRF_TOKEN' || in_array($name, $own, true);
            $this->assertSame($isOwn, $value !== $ofSecond[$name], $name);
        }
    }

    /**
     * Form plugins keep their forms in tables of their own
     *
     * @dataProvider labels
     * @group needs-forms
     */
    public function testAFormEditedInItsBuilderIsSeenAtOnce(string $twig, string $table, string $column, string $label): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage($twig);
        $this->assertStringContainsString($label, $this->makeReady()['body']);
        $this->assertTrue(self::isReady($this->visit(1)));
        $row = (new Query())->from($table)->where(['like', $column, $label])->orderBy('id')->one();
        $save = static fn(string $value) => Db::update($table, [$column => $value], ['id' => $row['id']]);
        try {
            $save(str_replace($label, 'Another label', $row[$column]));
            $response = $this->visit(2);
            $this->assertFalse(self::isReady($response));
            $this->assertStringContainsString('Another label', $response['body']);
        } finally {
            $save($row[$column]);
        }
    }

    /** @return array<string, string[]> */
    public static function labels(): array
    {
        $forms = self::forms();

        return [
            'Freeform' => [$forms['Freeform'][0], '{{%freeform_forms_fields}}', 'metadata', 'Question'],
            'Formie' => [$forms['Formie'][0], '{{%formie_fields}}', 'label', 'Your name'],
        ];
    }

    /** @return array<string, array{string, array<string, string>, string, string[]}> */
    public static function forms(): array
    {
        return [
            'Freeform' => [
                '{{ freeform.form("question").render() }}',
                ['email' => 'visitor@example.com', 'question' => 'Is it open on Sundays?'],
                'Solspace\Freeform\Elements\Submission',
                ['formHash', 'freeform_payload'],
            ],
            'Formie' => [
                '{{ craft.formie.renderForm("contact") }}',
                ['fields[yourName]' => 'A visitor', 'fields[emailAddress]' => 'visitor@example.com'],
                'verbb\formie\elements\Submission',
                ['requestToken'],
            ],
        ];
    }
}
