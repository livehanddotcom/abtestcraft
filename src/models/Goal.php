<?php

declare(strict_types=1);

namespace livehand\abtestcraft\models;

use Craft;
use craft\base\Model;
use DateTime;

/**
 * Goal model - represents a conversion goal for a split test
 */
class Goal extends Model
{
    public ?int $id = null;
    public ?int $testId = null;
    public string $goalType = 'form';
    public bool $isEnabled = true;
    public ?array $config = null;
    public ?int $sortOrder = null;
    public ?DateTime $dateCreated = null;
    public ?DateTime $dateUpdated = null;
    public ?string $uid = null;

    // Goal type constants
    public const TYPE_FORM = 'form';
    public const TYPE_PHONE = 'phone';
    public const TYPE_EMAIL = 'email';
    public const TYPE_DOWNLOAD = 'download';
    public const TYPE_PAGE = 'page';
    public const TYPE_CUSTOM = 'custom';
    /** A completed Craft Commerce order (counted on the server, with its value) */
    public const TYPE_PURCHASE = 'purchase';
    /** An item added to a Craft Commerce cart (counted on the server) */
    public const TYPE_ADD_TO_CART = 'addToCart';

    /**
     * Goals counted only on the server, from Commerce's own events: the
     * tracking script never reports them, and the tracking endpoint refuses them
     */
    public const SERVER_SIDE_TYPES = [self::TYPE_PURCHASE, self::TYPE_ADD_TO_CART];

    /** What a Purchases goal judges the test on */
    public const JUDGE_REVENUE = 'revenue';
    public const JUDGE_RATE = 'rate';

    // Form success detection methods
    public const SUCCESS_REDIRECT = 'redirect';
    public const SUCCESS_ELEMENT = 'element';
    public const SUCCESS_ANY = 'any';

    // Form configuration modes
    public const MODE_SMART = 'smart';
    public const MODE_ADVANCED = 'advanced';

    /** File Downloads goal: the extensions counted unless the goal lists its own */
    public const DEFAULT_EXTENSIONS = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'zip'];

    // Page match types
    public const MATCH_EXACT = 'exact';
    public const MATCH_STARTS_WITH = 'startsWith';
    public const MATCH_CONTAINS = 'contains';

    public function defineRules(): array
    {
        return [
            [['testId', 'goalType'], 'required'],
            [['goalType'], 'in', 'range' => [
                self::TYPE_FORM,
                self::TYPE_PHONE,
                self::TYPE_EMAIL,
                self::TYPE_DOWNLOAD,
                self::TYPE_PAGE,
                self::TYPE_CUSTOM,
                self::TYPE_PURCHASE,
                self::TYPE_ADD_TO_CART,
            ]],
            [['isEnabled'], 'boolean'],
            [['config'], 'validateConfig', 'skipOnEmpty' => false],
        ];
    }

    /**
     * An enabled goal needs what it counts: a Page Visits goal its URL, a Custom Event goal an event name, a form goal
     * that waits for the thank-you page that page's address
     */
    public function validateConfig(string $attribute): void
    {
        $problem = $this->isEnabled ? self::configProblem($this->goalType, $this->config ?? []) : null;
        if ($problem !== null) {
            $this->addError($attribute, $problem);
        }
    }

    /**
     * What's missing from a goal's settings for it to ever count a conversion, or null
     */
    public static function configProblem(string $goalType, array $config): ?string
    {
        $goal = new self(['goalType' => $goalType, 'config' => $config]);

        return match ($goalType) {
            self::TYPE_FORM => !$goal->isSmartMode() && $goal->getSuccessMethod() === self::SUCCESS_REDIRECT
                && trim((string) $goal->getSuccessSelector()) === ''
                ? 'Enter the thank-you page the Form Submissions goal waits for, or choose another success detection.'
                : null,
            self::TYPE_PAGE => trim((string) ($config['pageUrl'] ?? '')) === ''
                ? 'Enter the URL path the Page Visits goal counts, or switch the goal off.'
                : null,
            self::TYPE_DOWNLOAD => self::normalizeExtensions($config['extensions'] ?? self::DEFAULT_EXTENSIONS) === []
                ? 'Enter at least one file extension for the File Downloads goal, or switch the goal off.'
                : null,
            self::TYPE_CUSTOM => $goal->getEventNames() === []
                ? 'Enter at least one event name for the Custom Event goal, or switch the goal off.'
                : null,
            default => null,
        };
    }

    /**
     * Get goal type options for UI
     */
    public static function getGoalTypeOptions(): array
    {
        return [
            self::TYPE_FORM => [
                'label' => 'Form Submissions',
                'description' => 'Track specific form submissions (contact forms, lead forms, etc.)',
                'hasConfig' => true,
            ],
            self::TYPE_PHONE => [
                'label' => 'Phone Clicks',
                'description' => 'Automatically track clicks on tel: links',
                'hasConfig' => false,
            ],
            self::TYPE_EMAIL => [
                'label' => 'Email Clicks',
                'description' => 'Automatically track clicks on mailto: links',
                'hasConfig' => false,
            ],
            self::TYPE_DOWNLOAD => [
                'label' => 'File Downloads',
                'description' => 'Track downloads of specific file types',
                'hasConfig' => true,
            ],
            self::TYPE_PAGE => [
                'label' => 'Page Visits',
                'description' => 'Track visits to a specific URL',
                'hasConfig' => true,
            ],
            self::TYPE_CUSTOM => [
                'label' => 'Custom Event',
                'description' => 'Track custom JavaScript events',
                'hasConfig' => true,
            ],
            self::TYPE_PURCHASE => [
                'label' => 'Purchases',
                'description' => 'Completed Craft Commerce orders, with their value',
                'hasConfig' => true,
            ],
            self::TYPE_ADD_TO_CART => [
                'label' => 'Added to Cart',
                'description' => 'Items added to a Craft Commerce cart',
                'hasConfig' => false,
            ],
        ];
    }

    /**
     * Whether this goal is counted only on the server (Commerce goals)
     */
    public function isServerSide(): bool
    {
        return in_array($this->goalType, self::SERVER_SIDE_TYPES, true);
    }

    /**
     * What a Purchases goal judges the test on: revenue per visitor (the
     * default) or purchase rate
     */
    public function getJudgeOn(): string
    {
        return ($this->config['judgeOn'] ?? null) === self::JUDGE_RATE ? self::JUDGE_RATE : self::JUDGE_REVENUE;
    }

    /**
     * Get the form configuration mode (smart or advanced)
     */
    public function getFormMode(): string
    {
        return $this->config['mode'] ?? self::MODE_ADVANCED;
    }

    /**
     * Check if using smart form detection mode
     */
    public function isSmartMode(): bool
    {
        return $this->getFormMode() === self::MODE_SMART;
    }

    /**
     * Get the plugin handle for smart mode (e.g., 'freeform', 'formie')
     */
    public function getPluginHandle(): ?string
    {
        return $this->config['pluginHandle'] ?? null;
    }

    /**
     * Get the form handle for smart mode (single form, legacy)
     */
    public function getFormHandle(): ?string
    {
        return $this->config['formHandle'] ?? null;
    }

    /**
     * Get selected forms for smart mode (array of 'plugin:handle' strings)
     */
    public function getSelectedForms(): array
    {
        return $this->config['forms'] ?? [];
    }

    /**
     * Whether this (smart mode) form goal covers a form. No forms selected
     * means any Freeform or Formie form, but only when it's submitted on a
     * tested page (see FormSubmissionService).
     */
    public function coversForm(string $pluginHandle, string $formHandle): bool
    {
        $selected = $this->getSelectedForms();

        return $selected === [] || in_array("{$pluginHandle}:{$formHandle}", $selected, true);
    }

    /**
     * Whether specific forms are selected. Selected forms count wherever the
     * visitor submits them after being assigned; with none selected, only
     * submissions on a tested page count.
     */
    public function hasSelectedForms(): bool
    {
        return $this->getSelectedForms() !== [];
    }

    /**
     * Get the form selector from config
     */
    public function getFormSelector(): ?string
    {
        return $this->config['formSelector'] ?? null;
    }

    /**
     * Get the success detection method from config
     */
    public function getSuccessMethod(): string
    {
        return $this->config['successMethod'] ?? self::SUCCESS_ANY;
    }

    /**
     * Get the success selector (URL for redirect, CSS selector for element)
     */
    public function getSuccessSelector(): ?string
    {
        return $this->config['successSelector'] ?? null;
    }

    /**
     * Get file extensions for download tracking
     */
    public function getFileExtensions(): array
    {
        if (!isset($this->config['extensions'])) {
            return self::DEFAULT_EXTENSIONS;
        }

        return self::normalizeExtensions($this->config['extensions']);
    }

    /**
     * File extensions as the tracking script compares them: lowercase, without dots ("PDF", ".pdf" and "*.pdf"
     * are all "pdf"), no blanks or repeats
     *
     * @param string[]|string $extensions A list, or comma-separated
     * @return string[]
     */
    public static function normalizeExtensions(array|string $extensions): array
    {
        $list = is_array($extensions) ? $extensions : explode(',', $extensions);
        $clean = array_map(fn($ext) => ltrim(strtolower(trim((string) $ext)), '*.'), $list);

        return array_values(array_unique(array_filter($clean, fn(string $ext) => $ext !== '')));
    }

    /**
     * Get page URL for page visit tracking
     */
    public function getPageUrl(): ?string
    {
        $url = $this->config['pageUrl'] ?? null;

        return is_string($url) ? self::completeAddress($url) : null;
    }

    /**
     * An address entered without its scheme ("partner.example/landing", "www.example.com/thank-you"), completed.
     * Taken for a path on this site, it was accepted and never counted (R23-JW-1). A page whose own name has a dot
     * ("about.html", "index.php/thank-you") stays a path.
     */
    public static function completeAddress(string $address): string
    {
        $address = trim($address);
        if (preg_match('#^//[^/?\#]+\.[^/?\#]+#', $address) === 1) {
            return 'https:' . $address;
        }
        $label = '[\p{L}\p{N}](?:[\p{L}\p{N}-]*[\p{L}\p{N}])?';
        $host = "#^(?:{$label}\.)+(\p{L}{2,}|xn--[a-z0-9-]+)(:\d+)?(/|\?|\#|$)#iu";
        if (preg_match($host, $address, $m) !== 1 || preg_match('/^(php|html?|aspx?|jsp|cgi|pdf)$/i', $m[1]) === 1) {
            return $address;
        }
        $isAddress = $m[3] === '/' || $m[2] !== '' || stripos($address, 'www.') === 0;

        return $isAddress ? 'https://' . $address : $address;
    }

    /**
     * Get page match type
     */
    public function getMatchType(): string
    {
        return $this->config['matchType'] ?? self::MATCH_EXACT;
    }

    /**
     * Whether a URL is this form goal's thank-you page (advanced mode,
     * "Thank You Page Redirect"), by the same rules as a Page Visits goal
     */
    public function matchesThankYouPage(string $url, ?string $sitePath = null): bool
    {
        $thankYou = trim((string) $this->getSuccessSelector());
        if ($thankYou === '') {
            return false;
        }

        // The same rules as a Page Visits goal for that page, exact match
        $page = new self([
            'goalType' => self::TYPE_PAGE,
            'config' => ['pageUrl' => $thankYou, 'matchType' => self::MATCH_EXACT],
        ]);

        if (!$page->matchesPageUrl($url, $sitePath)) {
            return false;
        }

        // A thank-you page on the form's own address with a query string (/contact?sent=1): those parameters
        // too, or a submission the form rejected (shown again at /contact) would count (R13-C6)
        parse_str((string) parse_url($thankYou, PHP_URL_QUERY), $wanted);
        if ($wanted === []) {
            return true;
        }
        parse_str((string) parse_url($url, PHP_URL_QUERY), $actual);
        foreach ($wanted as $name => $value) {
            if (!array_key_exists($name, $actual) || $actual[$name] != $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a URL matches this page-visit goal. Same rules as the tracking
     * script's urlMatchesPath(): case-insensitive, compares paths only
     * (scheme, host, query string and fragment are ignored). Craft's URLs
     * with the script name (omitScriptNameInUrls off: /index.php?p=thank-you,
     * or /index.php/thank-you) are compared as the page's path, and an exact
     * match ignores a trailing slash (addTrailingSlashesToUrls).
     */
    public function matchesPageUrl(string $url, ?string $sitePath = null): bool
    {
        $goalUrl = $this->getPageUrl();
        if ($goalUrl === null || trim($goalUrl) === '') {
            return false;
        }

        // Craft's path parameter ("p" unless configured); unit tests run without Craft
        $app = class_exists(Craft::class, false) ? Craft::$app : null;
        $pathParam = strtolower((string) ($app?->getConfig()->getGeneral()->pathParam ?: 'p'));
        $normalize = static function (string $value) use ($pathParam): string {
            $value = strtolower(trim($value));
            $value = explode('#', $value, 2)[0];
            [$path, $query] = array_pad(explode('?', $value, 2), 2, '');
            $path = (string) preg_replace('#^(?:https?:)?//[^/]+#', '', $path);

            if (preg_match('#^(.*?)/index\.php(/.*)?$#', $path, $m)) {
                if (isset($m[2])) {
                    $path = $m[1] . $m[2];
                } else {
                    parse_str($query, $params);
                    $page = $params[$pathParam] ?? '';
                    $path = $m[1] . '/' . (is_string($page) ? ltrim($page, '/') : '');
                }
            }

            // Browsers send /%C3%BCber-uns where the goal may say /über-uns (as typed, or copied from Craft)
            return mb_strtolower(rawurldecode($path));
        };

        $path = $normalize($url);
        $goal = $normalize(trim($goalUrl));
        // "thank-you" is the page /thank-you (it never matched: R13-C2); "contains" means any part of the path
        if ($goal !== '' && $goal[0] !== '/' && $this->getMatchType() !== self::MATCH_CONTAINS) {
            $goal = '/' . $goal;
        }
        $paths = [$path];

        // On a site under a path (e.g. /fr/), "/thank-you" also matches
        // /fr/thank-you, so a goal can be entered as the site's own path
        $sitePath = $sitePath !== null ? trim(strtolower($sitePath), '/') : '';
        if ($sitePath !== '' && str_starts_with($path, "/{$sitePath}/")) {
            $paths[] = substr($path, strlen($sitePath) + 1);
        } elseif ($sitePath !== '' && $path === "/{$sitePath}") {
            $paths[] = '/';
        }

        foreach ($paths as $candidate) {
            $matches = match ($this->getMatchType()) {
                self::MATCH_STARTS_WITH => str_starts_with($candidate, $goal),
                self::MATCH_CONTAINS => str_contains($candidate, $goal),
                default => (rtrim($candidate, '/') ?: '/') === (rtrim($goal, '/') ?: '/'),
            };
            if ($matches) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get custom event name (single, for backward compatibility)
     */
    public function getEventName(): ?string
    {
        $names = $this->getEventNames();

        return $names !== [] ? implode(', ', $names) : null;
    }

    /**
     * Get custom event names as array (supports comma-separated)
     */
    public function getEventNames(): array
    {
        // Comma-separated in `eventName` (the test form), or a list in `eventNames` (as the tracking script takes it)
        $names = $this->config['eventName'] ?? null;
        if (!is_string($names) || trim($names) === '') {
            $names = $this->config['eventNames'] ?? [];
        }
        $names = is_array($names) ? $names : explode(',', (string) $names);

        return array_values(array_filter(
            array_map(fn($name) => trim((string) $name), $names),
            fn(string $name) => $name !== ''
        ));
    }

    /**
     * Set form goal configuration
     */
    public function setFormConfig(string $formSelector, string $successMethod, ?string $successSelector = null): void
    {
        $this->config = [
            'formSelector' => $formSelector,
            'successMethod' => $successMethod,
            'successSelector' => $successSelector,
        ];
    }

    /**
     * Set download goal configuration
     */
    public function setDownloadConfig(array $extensions): void
    {
        $this->config = [
            'extensions' => $extensions,
        ];
    }

    /**
     * Set page visit goal configuration
     */
    public function setPageConfig(string $pageUrl, string $matchType = self::MATCH_EXACT): void
    {
        $this->config = [
            'pageUrl' => $pageUrl,
            'matchType' => $matchType,
        ];
    }

    /**
     * Set custom event goal configuration
     */
    public function setCustomConfig(string $eventName): void
    {
        $this->config = [
            'eventName' => $eventName,
        ];
    }

    /**
     * Convert to array for JavaScript config
     */
    public function toJsConfig(): array
    {
        $config = $this->config ?? [];

        // For custom events, add eventNames array for JavaScript to use
        if ($this->goalType === self::TYPE_CUSTOM) {
            $config['eventNames'] = $this->getEventNames();
        }

        // The script tells a page on another site by its full address
        if ($this->goalType === self::TYPE_PAGE && $this->getPageUrl() !== null) {
            $config['pageUrl'] = $this->getPageUrl();
        }

        // Downloads: the extensions as the script compares them (lowercase, no dots)
        if ($this->goalType === self::TYPE_DOWNLOAD) {
            $config['extensions'] = $this->getFileExtensions();
        }

        // For form goals in smart mode, build parsedForms array for JavaScript
        if ($this->goalType === self::TYPE_FORM && $this->isSmartMode()) {
            $config['mode'] = self::MODE_SMART;

            // Parse the forms array into structured format for JS
            $parsedForms = [];
            foreach ($this->getSelectedForms() as $formId) {
                if (!empty($formId) && str_contains($formId, ':')) {
                    [$pluginHandle, $formHandle] = explode(':', $formId, 2);
                    $parsedForms[] = [
                        'plugin' => $pluginHandle,
                        'handle' => $formHandle,
                    ];
                }
            }
            $config['parsedForms'] = $parsedForms;

            // Legacy single form fields (for backward compatibility)
            $config['pluginHandle'] = $this->getPluginHandle();
            $config['formHandle'] = $this->getFormHandle();
        }

        return [
            'id' => $this->id,
            'type' => $this->goalType,
            'enabled' => $this->isEnabled,
            'config' => $config,
        ];
    }
}
