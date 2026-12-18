<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

use Craft;
use craft\i18n\Locale;

/**
 * For the plugin's own pages served on the front end (a shared report, the
 * unsubscribe page): shows them in the language their words are in, rather
 * than the site's. On a French site they otherwise said "60,75 €" and
 * "1 000" next to "33.8%" and English text, in a page marked `lang="fr"`.
 */
final class PluginLanguage
{
    public static function apply(): void
    {
        // On a British or Australian site, its own dates: 1/4/2027 was 4 January there (R22-JU-2)
        if (preg_match('/^en\b/i', Craft::$app->language) === 1) {
            return;
        }
        $language = Craft::$app->sourceLanguage;
        $locale = new Locale($language);
        Craft::$app->language = $language;
        Craft::$app->set('locale', $locale);
        Craft::$app->set('formattingLocale', $locale);
        Craft::$app->set('formatter', fn() => $locale->getFormatter());
    }
}
