<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

use craft\web\View;
use yii\base\Event;

/**
 * Keeps a page whose URL carries a secret token (a shared report, a client
 * preview, an unsubscribe link) from sending that URL to other pages and
 * sites in the Referer header.
 *
 * The Referrer-Policy header alone isn't enough: a `<meta name="referrer">`
 * tag in the page takes priority over it, and SEO plugins add one (SEOmatic
 * adds "no-referrer-when-downgrade", which sends the full URL to any HTTPS site).
 */
final class PrivatePage
{
    /**
     * Must be called before the page finishes rendering
     *
     * @param bool $ownPage The plugin's own page (not one of the site's), so SEO
     *                      plugins shouldn't add their title, social and hreflang tags to it
     */
    public static function protect(bool $ownPage): void
    {
        if ($ownPage) {
            self::turnOffSeomatic();
        }

        // Added now, so it runs after the SEO plugins' own end-of-page handlers
        Event::on(View::class, View::EVENT_END_PAGE, static function (Event $event): void {
            $view = $event->sender;
            if (!$view instanceof View) {
                return;
            }
            $view->metaTags = self::withoutReferrerTags($view->metaTags);
            $view->registerMetaTag(['name' => 'referrer', 'content' => 'no-referrer'], 'abtestcraft-referrer');
        });
    }

    /**
     * The registered meta tags minus any that set a referrer policy
     *
     * @param array<int|string, string>|null $tags
     * @return array<int|string, string>
     */
    public static function withoutReferrerTags(?array $tags): array
    {
        // name="referrer", name='referrer' or name=referrer (not name="referrer-something")
        $pattern = '/\bname\s*=\s*(["\']?)referrer\1(?=[\s>\/]|$)/i';

        return array_filter(
            $tags ?? [],
            static fn($tag): bool => !is_string($tag) || !preg_match($pattern, $tag),
        );
    }

    /**
     * Stops SEOmatic adding its meta to this response (its own setting, for this request only)
     */
    private static function turnOffSeomatic(): void
    {
        $class = 'nystudio107\\seomatic\\Seomatic';
        if (!class_exists($class, false)) {
            return;
        }
        $settings = $class::$settings ?? null;
        if (is_object($settings) && property_exists($settings, 'renderEnabled')) {
            $settings->renderEnabled = false;
        }
    }
}
