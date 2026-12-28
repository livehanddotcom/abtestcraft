<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages\own;

use Craft;
use craft\helpers\Html;
use craft\helpers\Json;
use craft\helpers\StringHelper;

/**
 * Formie's forms. Formie 4 gives each showing of a form a signed token that sends it once: every visitor gets a new
 * one. What else is new each time says the same for everyone: where a draft of the form belongs (encrypted), and
 * Formie 3's name for the form's script.
 */
final class FormieForm implements OwnValue
{
    public function find(string $html): array
    {
        $marks = [];
        preg_match_all('/\bformScriptId&quot;:&quot;([\da-f-]{36})&quot;/', $html, $scripts, PREG_OFFSET_CAPTURE);
        foreach ($scripts[1] as [$text, $at]) {
            $marks[] = new Mark($at, $text, 'Formie script');
        }

        preg_match_all('/\bname="requestToken"\s+value="([^"]+)"/', $html, $tokens, PREG_OFFSET_CAPTURE);
        foreach ($tokens[1] as [$text, $at]) {
            $content = self::content($text);
            $means = $content === null ? null : self::meaning($content);
            if ($means !== null) {
                $marks[] = new Mark($at, $text, "Formie $means", ['request', $text]);
            }
        }

        preg_match_all('/\bname="draftContextToken"\s+value="([^"]+)"/', $html, $drafts, PREG_OFFSET_CAPTURE);
        foreach ($drafts[1] as [$text, $at]) {
            $means = self::decrypt((string) base64_decode($text));
            if ($means !== null) {
                $marks[] = new Mark($at, $text, "Formie draft $means");
            }
        }

        return $marks;
    }

    public function make(array $recipe): string
    {
        $content = self::content($recipe[1]) ?? throw new \RuntimeException('Formie\'s token can\'t be read');
        $content['issued'] = time();
        $content['nonce'] = Craft::$app->getSecurity()->generateRandomString();

        return Html::encode(Craft::$app->getSecurity()->hashData(Json::encode($content), self::key()));
    }

    /** @return array<string, mixed>|null What a token says (SubmissionGuards::issueRequestToken()) */
    private static function content(string $token): ?array
    {
        $json = Craft::$app->getSecurity()->validateData(Html::decode($token), self::key());
        $content = is_string($json) ? json_decode($json, true) : null;

        return is_array($content) && isset($content['issued'], $content['nonce']) ? $content : null;
    }

    /**
     * What a token says apart from its time and number, with the form's own settings and redirect decrypted
     *
     * @param array<string, mixed> $content
     */
    private static function meaning(array $content): ?string
    {
        unset($content['issued'], $content['nonce']);
        foreach (['configData', 'revisionRedirect'] as $name) {
            if (isset($content[$name])) {
                $content[$name] = self::decrypt((string) StringHelper::base64UrlDecode((string) $content[$name]));
                if ($content[$name] === null) {
                    return null;
                }
            }
        }

        return Json::encode($content);
    }

    private static function decrypt(string $data): ?string
    {
        $text = $data === '' ? false : Craft::$app->getSecurity()->decryptByKey($data, self::key());

        return is_string($text) ? $text : null;
    }

    private static function key(): string
    {
        return Craft::$app->getConfig()->getGeneral()->securityKey;
    }
}
