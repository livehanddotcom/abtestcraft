<?php

declare(strict_types=1);

namespace livehand\abtestcraft\edge;

use craft\base\Element;
use craft\elements\Entry;
use livehand\abtestcraft\ABTestCraft;

final class EdgeImpression
{
    /** Called only after the existing page goal, exclusion and rate checks. No assignment or repair. */
    public static function accept(ABTestCraft $plugin, string $url): void
    {
        if (!EdgePolicy::effective($plugin)) {
            return;
        }
        $site = EdgeProtocol::site();
        $origin = $site['scheme'] . '://' . $site['host'];
        $page = explode('#', $url, 2)[0];
        if (!str_starts_with($page, $origin . $site['base'])) {
            return;
        }
        $path = substr($page, strlen($origin . $site['base']));
        $uri = $path === '' ? Element::HOMEPAGE_URI : rtrim($path, '/');
        if ($page !== $origin . EdgeMap::path($site, $uri)) {
            return;
        }
        $entry = Entry::find()->siteId($site['id'])->uri($uri)->status(Entry::STATUS_LIVE)->one();
        if (!$entry || $entry->uri !== $uri) {
            return;
        }
        $test = EdgeMap::owner($plugin, (int)$entry->id, $site['id']);
        if (!$test) {
            return;
        }
        $record = $plugin->assignment->getVisitorRecord($test);
        if ($record && EdgeGrant::membership($test, $record->variant)) {
            $plugin->tracking->recordImpression($test, $record->variant);
        }
    }
}
