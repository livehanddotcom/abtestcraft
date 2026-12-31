<?php

declare(strict_types=1);

namespace livehand\abtestcraft\cloudflare;

use craft\helpers\Json;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\services\AssignmentService;

/**
 * The script that puts someone new in a test, in the copy Cloudflare gave them (FirstCopies). The server hasn't heard
 * of them: their browser takes the version the page shows, with the cookies the server would have given them, and
 * reports it. That's what counts them (Copies::reported()).
 *
 * - It makes their visitor ID as well. So whatever else they do is theirs from the start, also what reaches the server
 *   before the report does. If the report is lost, their next page from the server counts them.
 * - It's the first thing in the page. A script at the end of a slow or broken version reports less often than the
 *   other version's, and then that one would seem to have more visitors.
 * - Without cookies it does nothing: they'd be someone new on every page.
 */
final class JoinScript
{
    /** What only this script has in it */
    public const REPORTS = 'A._first=A._joining=';

    /** Where a page has room for it: after the script that's first in its head. Null if that isn't there as it was made. */
    public static function placeIn(string $html): ?int
    {
        $script = ABTestCraft::getInstance()->pageVisits->getQueueScript();
        $at = strpos($html, $script);

        return $at === false || strrpos($html, $script) !== $at ? null : $at + strlen($script);
    }

    /**
     * @param array<string, mixed> $page Its HTML (`html`) and the place in it (`join`), as PageStore has a page
     * @param string $address The page's own
     * @param bool $isCopy Whether it's for Cloudflare to keep, or for one visitor
     * @return array<string, mixed>
     */
    public static function putIn(array $page, Test $test, string $label, string $address, bool $isCopy = true): array
    {
        $mark = new Mark(Mark::FIRST, "$test->id.$label" . ($isCopy ? '' : '.' . Mark::FROM_HERE), $address);

        return ['html' => substr_replace($page['html'], self::script($test, $label, $mark), $page['join'], 0)] + $page;
    }

    public static function isIn(string $html): bool
    {
        return str_contains($html, self::REPORTS);
    }

    /**
     * Whether browsers run a script that's written in a page like this one: a Content-Security-Policy can rule that out
     *
     * @param string[] $policies What the page's headers have of it
     */
    public static function canRunIn(string $html, array $policies): bool
    {
        // (A policy can also be in the page: `<meta http-equiv="Content-Security-Policy" content="...">`)
        preg_match_all('/<meta\b[^>]*\bcontent-security-policy\b[^>]*>/i', $html, $tags);
        foreach ($tags[0] as $tag) {
            $policies[] = preg_match('/\bcontent\s*=\s*(["\'])(.*?)\1/is', $tag, $match) === 1
                ? html_entity_decode($match[2], ENT_QUOTES)
                : '';
        }
        foreach (explode(',', implode(',', $policies)) as $policy) {
            $sources = [];
            foreach (explode(';', strtolower($policy)) as $directive) {
                [$name, $list] = explode(' ', trim((string) preg_replace('/\s+/', ' ', $directive)), 2) + [1 => ''];
                $sources[$name] ??= $list;
            }
            $ofScripts = $sources['script-src-elem'] ?? $sources['script-src'] ?? $sources['default-src'] ?? null;
            // (With one of the others in it, 'unsafe-inline' counts for nothing)
            $isAllowed = $ofScripts === null || (str_contains($ofScripts, "'unsafe-inline'")
                && preg_match("/'(?:nonce-|sha\d+-|strict-dynamic')/", $ofScripts) !== 1);
            if (!$isAllowed) {
                return false;
            }
        }

        return true;
    }

    private static function script(Test $test, string $label, Mark $mark): string
    {
        $plugin = ABTestCraft::getInstance();
        $json = static fn(mixed $value): string => Json::encode(
            $value,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES,
        );
        $cookies = $json($plugin->assignment->cookiesOf($test, $label));
        [$visitorId, $isIn] = [AssignmentService::VISITOR_ID_COOKIE, AssignmentService::MARKER_COOKIE];
        $maxAge = $plugin->assignment->getCookieDuration() * 86400;
        $endpoint = $json($plugin->pageVisits->actionPath('abtestcraft/track/page'));
        $mark = $json($mark->sealed());
        $reports = self::REPORTS;

        // `A._first`: the page-visit script at the end of the page goes on with this answer, and sends no report of its
        // own. `A._joining`: conversions wait for it (tracking.js). A page that's rendered ahead of a possible visit
        // waits until it's shown.
        return <<<JS
<script data-cfasync="false">(function(){
var A=window.ABTestCraft=window.ABTestCraft||{},D=document,isIn=function(){
return /(?:^|;\\s*){$isIn}=1(?:;|$)/.test(D.cookie);},go=function(){
if(isIn()||!window.fetch||!window.crypto||!crypto.getRandomValues)return;
var c={$cookies},end=';path=/;max-age={$maxAge};SameSite=Lax'+(location.protocol==='https:'?';Secure':''),k;
c['{$visitorId}']='10000000-1000-4000-8000-100000000000'.replace(/[018]/g,function(n){
return (n^crypto.getRandomValues(new Uint8Array(1))[0]&15>>n/4).toString(16);});
for(k in c){D.cookie=k+'='+c[k]+end;}
if(!isIn())return;
var d=new FormData();d.append('url',location.href);d.append('view','1');d.append('mark',{$mark});
{$reports}fetch({$endpoint},{method:'POST',body:d,credentials:'same-origin',keepalive:true})
.then(function(r){return r.json();}).catch(function(){});
A._joining.then(function(){A._joining=0;});};
if(D.prerendering){D.addEventListener('prerenderingchange',go,{once:true});}else{go();}
})();</script>
JS;
    }
}
