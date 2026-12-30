<?php

declare(strict_types=1);

namespace livehand\abtestcraft\models;

use Craft;
use craft\base\Model;
use craft\helpers\App;

/**
 * Split Test plugin settings
 */
class Settings extends Model
{
    /** @var bool Keep each version of a tested page ready in Craft's cache (ReadyPagesService) */
    public bool $versionCache = false;

    /**
     * @var string[] Cookies, address parameters and request headers that change nothing on the site's pages (only in
     * config/abtestcraft.php). Visitors with one that's new each time would get their pages the ordinary way; with it
     * here they get ready ones too. `*` stands for anything, and `ip` for the visitor's IP address: say so if the
     * site's code uses it, but not for what a page shows.
     */
    public array $versionCacheIgnore = [];

    /** @var int Cookie duration in days */
    public int $cookieDuration = 30;

    /** @var bool Track phone link clicks */
    public bool $trackPhoneClicks = true;

    /** @var bool Track email link clicks */
    public bool $trackEmailClicks = true;

    /** @var bool Track form submissions */
    public bool $trackFormSubmissions = true;

    /** @var bool Track file downloads */
    public bool $trackFileDownloads = true;

    /** @var bool Send email when test reaches significance */
    public bool $sendSignificanceEmail = true;

    /**
     * @var string Comma-separated email addresses for notifications, set by a developer (or an environment
     * variable). Everyone on the Emails page's list gets the emails too.
     */
    public string $notificationEmails = '';

    /**
     * @var bool|null Whether this is the live site, for the email list (config/abtestcraft.php). Null: worked
     * out from dev mode and CRAFT_ENVIRONMENT. The list is only used on development and staging sites when
     * switched on there.
     */
    public ?bool $productionSite = null;

    /** @var float Significance threshold (0.95 = 95% confidence) */
    public float $significanceThreshold = 0.95;

    /** @var float Minimum detectable effect (0.10 = 10% relative improvement) */
    public float $minimumDetectableEffect = 0.10;

    /** @var bool Enable GA4 dataLayer integration */
    public bool $enableDataLayer = false;

    /** @var int Maximum conversions per minute from one visitor in one test */
    public int $conversionRateLimit = 10;

    /** @var bool Known bots and crawlers see the control and aren't counted */
    public bool $excludeBots = true;

    /**
     * @var bool People logged in with control panel access see the control and
     * aren't counted (they can preview a variant with ?abtestcraft=variant)
     */
    public bool $excludeControlPanelUsers = true;

    /**
     * @var int Days a test must run before a winner can be called, so weekday
     * and weekend visitors are both represented
     */
    public int $minimumTestDays = 7;

    /**
     * @var bool Send a weekly summary of running tests (off until switched on). Used until the switch on the
     * Emails page is saved, which can be changed on a live site. Set in config/abtestcraft.php, it wins over
     * the switch (per environment, on a copy of the live database).
     */
    public bool $sendWeeklySummary = false;

    /**
     * @var bool Only include visitors who've given consent. Without consent
     * they see the control, get no cookies and aren't counted.
     */
    public bool $requireConsent = false;

    /**
     * @var string Google Consent Mode signal that means consent, or '' not to
     * use Consent Mode
     */
    public string $consentModeSignal = 'analytics_storage';

    /**
     * @var string Consent banner cookie to check: 'auto' (any known banner),
     * a preset (cookiebot, cookieyes, complianz, onetrust), 'custom' or 'none'
     */
    public string $consentCookie = 'auto';

    /** @var string OneTrust group ID for performance/analytics cookies (C0002 by default; varies per account) */
    public string $consentOneTrustGroup = 'C0002';

    /** @var string Custom consent cookie name */
    public string $consentCookieName = '';

    /** @var string Text the custom consent cookie's value must contain (empty: the cookie existing is enough) */
    public string $consentCookieValue = '';

    public const CONSENT_SIGNALS = ['analytics_storage', 'personalization_storage', 'functionality_storage', ''];
    public const CONSENT_COOKIES = [
        'auto',
        'cookiebot',
        'cookieyes',
        'complianz',
        'onetrust',
        'cookieconsent',
        'custom',
        'none',
    ];

    /**
     * Conversion counting mode:
     * - 'first_only': Count only the first conversion (any goal type) per visitor
     * - 'per_goal_type': Count one conversion per goal type per visitor (default, recommended)
     * - 'unlimited': Count all conversions
     */
    public string $conversionCountingMode = 'per_goal_type';

    /**
     * @var string What a Commerce order's revenue counts: products after
     * discounts, without tax and shipping ('net'), or the order total ('total')
     */
    public string $revenueCounts = self::REVENUE_NET;

    public const REVENUE_NET = 'net';
    public const REVENUE_TOTAL = 'total';

    /**
     * @var string[] UIDs of Commerce order statuses whose orders don't count
     * (for example Cancelled, or Awaiting payment), across all stores
     */
    public array $excludedOrderStatuses = [];

    // Conversion counting mode constants
    public const COUNTING_FIRST_ONLY = 'first_only';
    public const COUNTING_PER_GOAL_TYPE = 'per_goal_type';
    public const COUNTING_UNLIMITED = 'unlimited';

    /**
     * Settings sent as a list where a single value belongs (only a hand-made request does that). They're
     * left unchanged and reported by validation, instead of failing with a type error.
     *
     * @var string[]
     */
    private array $listsSent = [];

    /**
     * Settings whose value can't be used (from config/abtestcraft.php, or saved in project config by hand), with
     * why and where it came from ('file' or 'saved'). The default is used for them instead, except where it's 'kept'.
     *
     * @var array<string, array{reason: string, source: string, kept?: bool}>
     */
    private array $invalidSettings = [];

    /** Why, for a setting config/abtestcraft.php gives no value */
    private const NO_VALUE = 'no value';

    /**
     * Settings that can't work with an invalid value (a number out of range, or a choice that doesn't exist),
     * so the default is used instead. Their rules haven't changed since they were added, so a value an earlier
     * release saved is still valid.
     */
    private const FALLBACK_SETTINGS = [
        'cookieDuration',
        'significanceThreshold',
        'minimumDetectableEffect',
        'conversionRateLimit',
        'minimumTestDays',
        'consentModeSignal',
        'consentCookie',
        'revenueCounts',
        'conversionCountingMode',
    ];

    /**
     * Settings whose value is kept when it isn't valid, and reported (R18-A10). Their checks are newer than they are,
     * so one that fails may have worked for years, and the default could count visitors who didn't agree to it.
     */
    private const REPORTED_SETTINGS = ['consentOneTrustGroup', 'consentCookieName', 'excludedOrderStatuses'];

    public function setAttributes($values, $safeOnly = true): void
    {
        foreach (['excludedOrderStatuses', 'versionCacheIgnore'] as $name) {
            if (is_array($values) && array_key_exists($name, $values)) {
                $list = $values[$name];
                if (is_string($list)) {
                    // From an environment variable, or one status without the list around it (it was ignored: R18)
                    $list = preg_split('/[\s,]+/', $list) ?: [];
                }
                $values[$name] = is_array($list)
                    ? array_values(array_filter($list, fn($item) => is_string($item) && $item !== ''))
                    : [];
            }
        }
        // An emptied field became 0, which means no minimum here: the other numbers refuse 0 (R21-JR-F1)
        $this->isMinimumDaysEmpty = is_array($values) && ($values['minimumTestDays'] ?? null) === '';
        $this->listsSent = [];
        if (is_array($values)) {
            foreach ($values as $name => $value) {
                if (is_array($value) && is_string($name) && $this->takesSingleValue($name)) {
                    $this->listsSent[] = $name;
                    unset($values[$name]);
                }
            }
        }

        parent::setAttributes($values, $safeOnly);
    }

    private bool $isMinimumDaysEmpty = false;

    public function afterValidate(): void
    {
        if ($this->isMinimumDaysEmpty) {
            $this->addError('minimumTestDays', Craft::t('abtestcraft', 'Enter a number of days, or 0 for no minimum.'));
        }
        foreach (array_unique($this->listsSent) as $name) {
            $this->addError($name, Craft::t('abtestcraft', '{attribute} must be a single value.', [
                'attribute' => $this->getAttributeLabel($name),
            ]));
        }

        parent::afterValidate();
    }

    /** Whether a setting holds one value (text, a number or on/off) rather than a list */
    private function takesSingleValue(string $name): bool
    {
        if (!property_exists($this, $name)) {
            return false;
        }
        $type = (new \ReflectionProperty($this, $name))->getType();

        return $type instanceof \ReflectionNamedType
            && in_array($type->getName(), ['int', 'float', 'bool', 'string'], true);
    }

    public function defineRules(): array
    {
        return [
            [['cookieDuration'], 'integer', 'min' => 1, 'max' => 365],
            [['significanceThreshold'], 'number', 'min' => 0.8, 'max' => 0.99],
            [['minimumDetectableEffect'], 'number', 'min' => 0.05, 'max' => 0.50],
            [['conversionRateLimit'], 'integer', 'min' => 1, 'max' => 100],
            [['minimumTestDays'], 'integer', 'min' => 0, 'max' => 90],
            [
                [
                    'trackPhoneClicks',
                    'versionCache',
                    'trackEmailClicks',
                    'trackFormSubmissions',
                    'trackFileDownloads',
                    'sendSignificanceEmail',
                    'enableDataLayer',
                    'excludeBots',
                    'excludeControlPanelUsers',
                    'sendWeeklySummary',
                    'requireConsent',
                ],
                'boolean',
            ],
            [['productionSite'], 'boolean', 'skipOnEmpty' => true],
            [['consentModeSignal'], 'in', 'range' => self::CONSENT_SIGNALS],
            [['consentCookie'], 'in', 'range' => self::CONSENT_COOKIES],
            [['consentCookieName', 'consentCookieValue'], 'string', 'max' => 255],
            [
                ['consentOneTrustGroup'],
                'match',
                'pattern' => '/^[A-Za-z0-9_]{1,20}$/',
                'message' => 'Use the group ID exactly as OneTrust shows it, such as C0002.',
            ],
            [
                ['consentCookieName'],
                'match',
                'pattern' => '/^[A-Za-z0-9_.\-]*$/',
                'message' => 'Use the cookie\'s exact name.',
            ],
            [
                ['consentCookieName'],
                'required',
                'when' => fn(self $model) => $model->requireConsent && $model->consentCookie === 'custom',
            ],
            [['notificationEmails'], 'string'],
            [['notificationEmails'], 'validateEmailList'],
            [['revenueCounts'], 'in', 'range' => [self::REVENUE_NET, self::REVENUE_TOTAL]],
            [['excludedOrderStatuses'], 'each', 'rule' => ['match', 'pattern' => '/^[0-9a-f\-]{36}$/i']],
            [['versionCacheIgnore'], 'each', 'rule' => ['string']],
            [
                ['conversionCountingMode'],
                'in',
                'range' => [self::COUNTING_FIRST_ONLY, self::COUNTING_PER_GOAL_TYPE, self::COUNTING_UNLIMITED],
            ],
        ];
    }

    /**
     * Validates that notificationEmails contains valid email addresses.
     * The setting can also be an environment variable (`$ABTESTCRAFT_EMAILS`) or an alias; its value is
     * checked when it is set, and an unset variable is allowed (no emails are sent where it isn't set).
     *
     * @param string $attribute The attribute being validated
     */
    public function validateEmailList(string $attribute): void
    {
        $raw = trim((string) $this->$attribute);
        if ($raw === '') {
            return;
        }

        foreach ($this->splitEmails($this->resolvedNotificationEmails()) as $email) {
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $this->addError($attribute, $this->usesEnvironmentVariable()
                    // The value isn't repeated: the variable could hold something secret
                    ? "The environment variable {$raw} contains something that isn't an email address."
                    : "Invalid email address: {$email}");
                return;
            }
        }
    }

    /**
     * The settings config/abtestcraft.php sets on this environment. The settings page can't change them.
     *
     * @return string[]
     */
    public function configFileSettings(): array
    {
        $file = Craft::$app->getConfig()->getConfigFromFile('abtestcraft');

        return is_array($file) ? array_values(array_intersect(array_keys($file), $this->attributes())) : [];
    }

    public function isSetInConfigFile(string $name): bool
    {
        return in_array($name, $this->configFileSettings(), true);
    }

    /**
     * Use the default for a setting whose value can't be used. Craft applies config/abtestcraft.php and project
     * config without checking them, so a typo, an environment variable that isn't set (`App::env()` gives null)
     * or a hand-edited project.yaml was used as it was: a cookie duration of 0 made every page view a new
     * visitor. The settings page shows which, and so does Diagnostics.
     */
    public function useDefaultsForInvalidValues(): void
    {
        $this->invalidSettings = [];
        $file = Craft::$app->getConfig()->getConfigFromFile('abtestcraft');
        // Nearly always they're all fine: checked together, as this runs in every request
        $hasNoValue = is_array($file) && in_array(null, $file, true);
        if (!$hasNoValue && $this->validate([...self::FALLBACK_SETTINGS, ...self::REPORTED_SETTINGS])) {
            return;
        }
        $fromFile = $this->configFileSettings();
        $defaults = null;
        foreach (array_unique([...$fromFile, ...self::FALLBACK_SETTINGS]) as $name) {
            // Empty in the file for a setting that can't be: an environment variable that isn't set, almost
            // always (Craft would make it 0, false or '', which can be valid but isn't what was meant)
            $type = (new \ReflectionProperty($this, $name))->getType();
            $empty = in_array($name, $fromFile, true) && is_array($file) && $file[$name] === null
                && $type !== null && !$type->allowsNull();
            if (!$empty) {
                if (!in_array($name, self::FALLBACK_SETTINGS, true)) {
                    continue;
                }
                $this->validate([$name]);
                if (!$this->hasErrors($name)) {
                    continue;
                }
            }
            $defaults ??= new self();
            $source = in_array($name, $fromFile, true) ? 'file' : 'saved';
            $reason = $empty ? self::NO_VALUE : (string) $this->getFirstError($name);
            $this->invalidSettings[$name] = ['reason' => $reason, 'source' => $source];
            $this->$name = $defaults->$name;
            Craft::warning(match (true) {
                $empty => "config/abtestcraft.php gives {$name} no value (is its environment variable set?); "
                    . 'the default is used',
                $source === 'file' => "config/abtestcraft.php sets {$name} to a value that isn't valid ({$reason}); "
                    . 'the default is used',
                default => "The saved {$name} isn't valid ({$reason}); the default is used until the settings "
                    . 'are saved',
            }, __METHOD__);
        }
        foreach (self::REPORTED_SETTINGS as $name) {
            $this->validate([$name]);
            if (isset($this->invalidSettings[$name]) || !$this->hasErrors($name)) {
                continue;
            }
            $source = in_array($name, $fromFile, true) ? 'file' : 'saved';
            $reason = (string) $this->getFirstError($name);
            $this->invalidSettings[$name] = ['reason' => $reason, 'source' => $source, 'kept' => true];
            Craft::warning(
                ($source === 'file' ? "config/abtestcraft.php sets {$name}" : "The saved {$name} is set")
                    . " to a value that isn't valid ({$reason})",
                __METHOD__
            );
        }
        $this->clearErrors();
    }

    /** @return array<string, array{reason: string, source: string, kept?: bool}> Settings whose value isn't valid */
    public function getInvalidSettings(): array
    {
        return $this->invalidSettings;
    }

    /**
     * What the settings page says under a setting set in config/abtestcraft.php, or whose value couldn't be used
     */
    public function settingWarning(string $name): ?string
    {
        $invalid = $this->invalidSettings[$name] ?? null;
        $file = '`config/abtestcraft.php`';
        if ($invalid && $invalid['reason'] === self::NO_VALUE) {
            return Craft::t(
                'abtestcraft',
                'Set in {file} without a value (is its environment variable set?), so the default is used.',
                ['file' => $file]
            );
        }
        if ($invalid && !empty($invalid['kept'])) {
            $message = $invalid['source'] === 'file'
                ? 'Set in {file} to a value that isn’t valid ({error}).'
                : 'The saved value isn’t valid ({error}).';

            return Craft::t('abtestcraft', $message, [
                'file' => $file,
                'error' => rtrim($invalid['reason'], '.'),
            ]);
        }
        if ($invalid && $invalid['source'] === 'file') {
            $message = 'Set in {file} to a value that isn’t valid ({error}), so the default is used.';

            return Craft::t('abtestcraft', $message, [
                'file' => $file,
                'error' => rtrim($invalid['reason'], '.'),
            ]);
        }
        if ($invalid) {
            // On an environment without admin changes (production), saving happens where the settings are deployed
            // from (R16-D4)
            $message = Craft::$app->getConfig()->getGeneral()->allowAdminChanges
                ? 'The saved value isn’t valid ({error}), so the default is used until you save the settings.'
                : 'The saved value isn’t valid ({error}), so the default is used until the settings are saved where '
                    . 'admin changes are allowed and deployed.';

            return Craft::t('abtestcraft', $message, [
                'error' => rtrim($invalid['reason'], '.'),
            ]);
        }
        if ($this->isSetInConfigFile($name)) {
            return Craft::t(
                'abtestcraft',
                'Set in {file} on this environment, so it can’t be changed here.',
                ['file' => $file]
            );
        }

        return null;
    }

    /**
     * Get notification emails as an array (an environment variable or alias is resolved first)
     *
     * @return array<string>
     */
    public function getNotificationEmailsArray(): array
    {
        return array_values(array_filter(
            $this->splitEmails($this->resolvedNotificationEmails()),
            fn($email) => (bool) filter_var($email, FILTER_VALIDATE_EMAIL)
        ));
    }

    /**
     * Whether the Notification Emails setting refers to an environment variable or alias
     */
    public function usesEnvironmentVariable(): bool
    {
        return (bool) preg_match('/^\s*[$@]/', $this->notificationEmails)
            || str_contains($this->notificationEmails, '${');
    }

    /**
     * The Notification Emails setting with any environment variable or alias resolved
     */
    private function resolvedNotificationEmails(): string
    {
        $value = App::parseEnv(trim($this->notificationEmails));

        return is_string($value) ? $value : '';
    }

    /**
     * @return array<string> The non-empty, trimmed parts of a comma-separated list
     */
    private function splitEmails(string $value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $value)), fn($email) => $email !== ''));
    }
}
