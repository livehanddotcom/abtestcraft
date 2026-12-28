<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages\own;

use Craft;
use craft\helpers\Json;
use craft\helpers\StringHelper;

/**
 * Freeform's forms as they are by default: the page carries a code for this showing of the form, and with it,
 * encrypted, the form's own settings and when it was shown (for its spam checks).
 *
 * With the form kept in the session or the database instead, the code is where a visitor's answers are kept: sharing
 * it would mix two people's. It stays as it is, and such a page is never shared.
 */
final class FreeformForm implements OwnValue
{
    private const PLUGIN = 'Solspace\\Freeform\\Freeform';
    private const HASHES = 'Solspace\\Freeform\\Library\\Helpers\\HashHelper';

    /** The form, its page and the code (SessionContext::registerFormHash()) */
    private const HASH = '/\bname="formHash"\s+value="([a-zA-Z0-9]+-[a-zA-Z0-9]+-)([a-zA-Z0-9]{64})"/';
    private const PAYLOAD = '/\bname="freeform_payload"\s+value="([a-zA-Z0-9+\/=]+)"/';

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
        foreach ($forms as [, $form, $code]) {
            $id = self::HASHES::decode(explode('-', $form)[0], Craft::$app->getConfig()->getGeneral()->securityKey);
            $uid = $id === null ? null : self::PLUGIN::getInstance()->forms->getFormById((int) $id)?->getUid();
            foreach ($uid === null ? [] : $payloads[1] as [$payload, $at]) {
                $content = self::decrypt($payload, $uid);
                if (($content['properties']['hash'] ?? null) !== $form . $code) {
                    continue;
                }
                $means = Json::encode(self::renewed($content, '', 0));
                $marks[] = new Mark($at, $payload, "Freeform $means", ['payload', $form, $code, $uid, $payload]);
                array_push($marks, ...Mark::all($html, $code, 'Freeform code', ['code', $code]));
            }
        }

        return $marks;
    }

    public function make(array $recipe): string
    {
        if ($recipe[0] === 'code') {
            return $this->new[$recipe[1]] ??= StringHelper::randomString(64);
        }
        [, $form, $code, $uid, $payload] = $recipe;
        $content = self::decrypt($payload, $uid) ?? throw new \RuntimeException('Freeform\'s form can\'t be read');
        $content = self::renewed($content, $form . $this->make(['code', $code]), time());

        return base64_encode(Craft::$app->getSecurity()->encryptByKey((string) json_encode($content), self::key($uid)));
    }

    /**
     * @param array<string, mixed> $content
     * @return array<string, mixed>
     */
    private static function renewed(array $content, string $hash, int $now): array
    {
        $content['utime'] = $now;
        $content['properties']['hash'] = $hash;
        if (isset($content['properties']['init-time'])) {
            $content['properties']['init-time'] = $now;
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
