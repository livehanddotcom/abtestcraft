<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages\own;

use Craft;
use craft\helpers\Json;
use craft\helpers\StringHelper;

/**
 * Freeform's forms as they are by default: the page carries a code for this showing of the form, and with it,
 * encrypted, the form's own settings, when it was shown (for its spam checks) and a secret (for uploaded files).
 *
 * With the form kept in the session or the database instead, the code is where a visitor's answers are kept: sharing
 * it would mix two people's. It stays as it is, and such a page is never shared.
 */
final class FreeformForm implements OwnValue
{
    private const PLUGIN = 'Solspace\\Freeform\\Freeform';
    private const HASHES = 'Solspace\\Freeform\\Library\\Helpers\\HashHelper';

    /** The form, its page and the code (SessionContext::registerFormHash()) */
    private const HASH = '/\bname="formHash"\s+value="([a-zA-Z0-9]+-[a-zA-Z0-9]+-)([a-zA-Z0-9]{20,})"/';
    private const PAYLOAD = '/\bname="freeform_payload"\s+value="([a-zA-Z0-9+\/=]+)"/';
    /** What its JavaScript test puts in a field, for the script to take out: Freeform only looks whether it's gone */
    private const CHECK = '/\bdata-ff-check\b[^>]*>[^<]*<\/label>\s*<input\b[^>]*?\svalue="([a-zA-Z0-9]{20,})"/';

    /** @var array<string, string> Each code in the stored page, with this visitor's */
    private array $new = [];

    public function find(string $html): array
    {
        preg_match_all(self::HASH, $html, $forms, PREG_SET_ORDER);
        preg_match_all(self::PAYLOAD, $html, $payloads, PREG_OFFSET_CAPTURE);
        $isThere = $forms !== [] && $payloads[1] !== [];
        if (!$isThere || !class_exists(self::PLUGIN) || !class_exists(self::HASHES)) {
            return [];
        }

        $marks = [];
        preg_match_all(self::CHECK, $html, $checks, PREG_OFFSET_CAPTURE);
        foreach ($checks[1] as [$value, $at]) {
            $marks[] = new Mark($at, $value, 'Freeform check');
        }
        foreach ($forms as [, $form, $code]) {
            $id = self::HASHES::decode(explode('-', $form)[0], Craft::$app->getConfig()->getGeneral()->securityKey);
            $uid = $id === null ? null : self::PLUGIN::getInstance()->forms->getFormById((int) $id)?->getUid();
            foreach ($uid === null ? [] : $payloads[1] as [$payload, $at]) {
                $content = self::decrypt($payload, $uid);
                if (($content['properties']['hash'] ?? null) !== $form . $code) {
                    continue;
                }
                $means = Json::encode(self::renewed($content, $code));
                $marks[] = new Mark($at, $payload, "Freeform $means", ['payload', $code, $uid, $payload]);
                array_push($marks, ...Mark::all($html, $code, 'Freeform code', ['code', $code]));
            }
        }

        return $marks;
    }

    public function make(array $recipe): string
    {
        if ($recipe[0] === 'code') {
            return $this->new[$recipe[1]] ??= StringHelper::randomString(strlen($recipe[1]));
        }
        [, $code, $uid, $payload] = $recipe;
        $content = self::decrypt($payload, $uid) ?? throw new \RuntimeException('Freeform\'s form can\'t be read');
        $content = self::renewed($content, $code, $this->make(['code', $code]));

        return base64_encode(Craft::$app->getSecurity()->encryptByKey((string) json_encode($content), self::key($uid)));
    }

    /**
     * What differs each time a form is shown: new for this visitor, or left empty to see what the rest of it says.
     *
     * @param array<string, mixed> $content
     * @return array<string, mixed>
     */
    private static function renewed(array $content, string $code, ?string $newCode = null): array
    {
        // The code stands in several places, also among the form's attributes
        array_walk_recursive($content, static function (mixed &$value) use ($code, $newCode): void {
            $value = is_string($value) ? str_replace($code, (string) $newCode, $value) : $value;
        });
        $now = $newCode === null ? 0 : time();
        $content['utime'] = $now;
        if (isset($content['properties']['init-time'])) {
            $content['properties']['init-time'] = $now;
        }
        // Freeform tells by it whose files were uploaded before the form is sent (FormSecret)
        $secret = $content['properties']['secret'] ?? null;
        if (is_string($secret)) {
            $content['properties']['secret'] = $newCode === null ? '' : StringHelper::randomString(strlen($secret));
        }

        return $content;
    }

    /** @return array<string, mixed>|null */
    private static function decrypt(string $payload, string $uid): ?array
    {
        $json = Craft::$app->getSecurity()->decryptByKey((string) base64_decode($payload), self::key($uid));
        $content = is_string($json) ? json_decode($json, true) : null;

        return is_array($content) ? $content : null;
    }

    /** As Freeform's PayloadStorage has it */
    private static function key(string $uid): string
    {
        $secret = self::PLUGIN::getInstance()->getSettings()->getSessionContextSecret();

        return ($secret ?: Craft::$app->getConfig()->getGeneral()->securityKey) . $uid;
    }
}
