<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages\own;

/**
 * The one-time code scripts and styles need on a site whose Content Security Policy allows them by it. Page and policy
 * have to agree:
 * - a policy the page sent itself (or has in a <meta> tag): both get a new code each time;
 * - a policy the site had set before the page was made, on every request: the page gets that request's code.
 *
 * Any other stays as it is. If it's a new one each time no page is the same as another, and none is shared.
 */
final class ScriptNonce implements OwnValue
{
    private const NONCE = '/\'nonce-([\w+\/=-]{4,})\'/i';

    /** @var array<string, string> The codes of a stored page's own policy, with this visitor's */
    private array $new = [];

    /**
     * @param string[] $earlier The policies set before the page was made
     * @param string[] $ofPage The ones the page set
     */
    public function __construct(private readonly array $earlier, private readonly array $ofPage = [])
    {
    }

    public function find(string $html): array
    {
        if (preg_match_all('/\snonce\s*=\s*(["\'])([\w+\/=-]{4,})\1/i', $html, $found) < 1) {
            return [];
        }
        preg_match_all('/<meta\b[^>]*\bhttp-equiv\s*=\s*["\']?Content-Security-Policy\b[^>]*>/i', $html, $tags);
        $ofPage = self::nonces([...$this->ofPage, ...array_map('html_entity_decode', $tags[0])]);
        $earlier = self::nonces($this->earlier);

        $marks = [];
        foreach (array_unique($found[2]) as $nonce) {
            $recipe = match (true) {
                in_array($nonce, $ofPage, true) => ['new', $nonce],
                in_array($nonce, $earlier, true) => ['earlier', (int) array_search($nonce, $earlier, true)],
                default => null,
            };
            if ($recipe !== null) {
                $number = $recipe[0] === 'new' ? array_search($nonce, $ofPage, true) : $recipe[1];
                array_push($marks, ...Mark::all($html, $nonce, "$recipe[0] nonce $number", $recipe));
            }
        }

        return $marks;
    }

    public function make(array $recipe): string
    {
        return match ($recipe[0]) {
            'new' => $this->new[$recipe[1]] ??= base64_encode(random_bytes(18)),
            default => self::nonces($this->earlier)[$recipe[1]]
                ?? throw new \RuntimeException('This request has no Content Security Policy with a nonce'),
        };
    }

    /** A stored page's policy with the codes this visitor's page has */
    public function inPolicy(string $policy): string
    {
        return strtr($policy, $this->new);
    }

    /** A policy to compare with others: its codes are new each time */
    public static function withoutNonces(string $policy): string
    {
        return (string) preg_replace(self::NONCE, "'nonce'", $policy);
    }

    /**
     * @param string[] $policies
     * @return list<string>
     */
    private static function nonces(array $policies): array
    {
        preg_match_all(self::NONCE, implode("\n", $policies), $found);

        return array_values(array_unique($found[1]));
    }
}
