<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use livehand\abtestcraft\readypages\own\CsrfToken;
use livehand\abtestcraft\readypages\own\FormieForm;
use livehand\abtestcraft\readypages\own\FreeformForm;
use livehand\abtestcraft\readypages\own\Mark;
use livehand\abtestcraft\readypages\own\OwnValue;
use livehand\abtestcraft\readypages\own\ScriptNonce;

/**
 * Takes what belongs to one visitor out of a page before it's stored, and puts the next visitor's in when it's sent.
 *
 * What's kept is where each value goes and how to make it. Nothing marks the places in the stored page itself, so no
 * content on the site can pass for one and get a visitor's token.
 */
final class OwnValues
{
    /** @var array<string, OwnValue> */
    private readonly array $kinds;

    public function __construct(public readonly ScriptNonce $nonces)
    {
        $this->kinds = [
            'token' => new CsrfToken(),
            'nonce' => $nonces,
            'freeform' => new FreeformForm(),
            'formie' => new FormieForm(),
        ];
    }

    /**
     * @return array{html: string, values: list<array{int, string, array<int, mixed>}>, same: string} The page without
     *         them; where they go, their kind and recipe; and the page to compare with others
     */
    public function takeOut(string $html): array
    {
        /** @var array<int, array{string, Mark}> $marks */
        $marks = [];
        foreach ($this->kinds as $kind => $value) {
            foreach ($value->find($html) as $mark) {
                $marks[$mark->at] = [$kind, $mark];
            }
        }
        ksort($marks);

        $kept = '';
        $same = '';
        $values = [];
        $from = 0;
        foreach ($marks as $at => [$kind, $mark]) {
            if ($at < $from) {
                throw new \LogicException('Two values in one place of the page');
            }
            $between = substr($html, $from, $at - $from);
            $from = $at + strlen($mark->text);
            $kept .= $between;
            $same .= "$between\0$mark->means\0";
            if ($mark->recipe === null) {
                $kept .= $mark->text;
            } else {
                $values[] = [strlen($kept), $kind, $mark->recipe];
            }
        }
        $rest = substr($html, $from);

        return ['html' => $kept . $rest, 'values' => $values, 'same' => $same . $rest];
    }

    /** @param list<array{int, string, array<int, mixed>}> $values */
    public function putIn(string $html, array $values): string
    {
        $page = '';
        $from = 0;
        foreach ($values as [$at, $kind, $recipe]) {
            $page .= substr($html, $from, $at - $from) . $this->kinds[$kind]->make($recipe);
            $from = $at;
        }

        return $page . substr($html, $from);
    }
}
