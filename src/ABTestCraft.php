<?php

declare(strict_types=1);

namespace livehand\abtestcraft;

use Craft;
use craft\base\Plugin as BasePlugin;
use craft\base\Model;
use craft\console\Request as ConsoleRequest;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\events\TemplateEvent;
use craft\events\ConfigEvent;
use craft\events\ElementEvent;
use craft\events\MoveElementEvent;
use craft\events\ModelEvent;
use craft\events\PluginEvent;
use craft\base\Element;
use craft\services\Elements;
use craft\services\Entries;
use craft\services\Plugins;
use craft\services\ProjectConfig;
use craft\services\Structures;
use craft\services\UserPermissions;
use craft\web\Request as WebRequest;
use craft\web\UrlManager;
use craft\web\View;
use livehand\abtestcraft\cloudflare\Check;
use livehand\abtestcraft\cloudflare\Copies;
use livehand\abtestcraft\cloudflare\FirstCopies;
use livehand\abtestcraft\cloudflare\GivenCopies;
use livehand\abtestcraft\cloudflare\Status;
use livehand\abtestcraft\console\controllers\TestsController as ConsoleTestsController;
use livehand\abtestcraft\helpers\AddedSites;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\helpers\FormAnswer;
use livehand\abtestcraft\helpers\OpenDraftForm;
use livehand\abtestcraft\helpers\RequiredBlocks;
use livehand\abtestcraft\helpers\VisitorRequest;
use livehand\abtestcraft\models\Settings;
use craft\elements\Entry;
use craft\elements\User;
use craft\web\twig\variables\CraftVariable;
use livehand\abtestcraft\services\ActivityService;
use livehand\abtestcraft\services\AssignmentService;
use livehand\abtestcraft\services\AuditService;
use livehand\abtestcraft\services\CascadeService;
use livehand\abtestcraft\services\CommerceService;
use livehand\abtestcraft\services\FormPluginDetectorService;
use livehand\abtestcraft\services\FormSubmissionService;
use livehand\abtestcraft\services\GoalsService;
use livehand\abtestcraft\services\NotificationService;
use livehand\abtestcraft\services\PageCacheService;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\services\PageVisitService;
use livehand\abtestcraft\services\ReadyPagesService;
use livehand\abtestcraft\services\RecipientsService;
use livehand\abtestcraft\services\SegmentsService;
use livehand\abtestcraft\services\VariantsService;
use livehand\abtestcraft\services\VisitorFilterService;
use livehand\abtestcraft\services\ConsentService;
use livehand\abtestcraft\services\TestRulesService;
use livehand\abtestcraft\services\StateService;
use livehand\abtestcraft\services\RoutingService;
use livehand\abtestcraft\services\VersionDecider;
use livehand\abtestcraft\services\SeoService;
use livehand\abtestcraft\services\VariantBlocksService;
use livehand\abtestcraft\services\VariantDraftsService;
use livehand\abtestcraft\services\VariantRepairsService;
use livehand\abtestcraft\services\DiagnosticsService;
use livehand\abtestcraft\helpers\LockWait;
use livehand\abtestcraft\log\RecentProblemsTarget;
use livehand\abtestcraft\services\ShareLinksService;
use livehand\abtestcraft\services\StatsService;
use livehand\abtestcraft\services\TestsService;
use livehand\abtestcraft\services\TrackingService;
use livehand\abtestcraft\services\LicenseService;
use livehand\abtestcraft\variables\ABTestCraftVariable;
use livehand\abtestcraft\widgets\TestsWidget;
use craft\events\RegisterComponentTypesEvent;
use craft\services\Dashboard;
use craft\helpers\Cp;
use craft\helpers\Html;
use craft\helpers\UrlHelper;
use craft\events\RegisterCpAlertsEvent;
use craft\events\DefineHtmlEvent;
use craft\events\DefineMenuItemsEvent;
use yii\base\Event;

/**
 * ABTestCraft plugin for CraftCMS 5
 * A/B testing for CraftCMS - test page variations and track conversions
 *
 * @author LiveHand Inc.
 * @property Settings $settings
 * @property TestsService $tests
 * @property GoalsService $goals
 * @property AssignmentService $assignment
 * @property RoutingService $routing
 * @property VersionDecider $decider
 * @property TrackingService $tracking
 * @property StatsService $stats
 * @property DiagnosticsService $diagnostics
 * @property SeoService $seo
 * @property CascadeService $cascade
 * @property FormPluginDetectorService $formPluginDetector
 * @property FormSubmissionService $formSubmissions
 * @property CommerceService $commerce
 * @property NotificationService $notifications
 * @property AuditService $audit
 * @property LicenseService $license
 * @property PageCacheService $pageCache
 * @property PageVisitService $pageVisits
 * @property ReadyPagesService $readyPages
 * @property SegmentsService $segments
 * @property VariantsService $variants
 * @property VisitorFilterService $visitorFilter
 * @property ConsentService $consent
 * @property TestRulesService $rules
 * @property StateService $state
 * @property ShareLinksService $shareLinks
 * @property ActivityService $activity
 * @property VariantDraftsService $variantDrafts
 * @property VariantBlocksService $variantBlocks
 * @property VariantRepairsService $variantRepairs
 * @property RecipientsService $recipients
 * @property Copies $cloudflareCopies
 * @property FirstCopies $cloudflareFirstCopies
 * @property Check $cloudflareCheck
 */
class ABTestCraft extends BasePlugin
{
    public string $schemaVersion = '1.15.0';
    public bool $hasCpSettings = true;
    public bool $hasCpSection = true;

    /** Whether this request's once-a-minute checks have run (runRequestChecks) */
    private bool $requestChecksRan = false;

    /** Whether the plugin failed while this request's page was rendering: the page is then served without it */
    private bool $renderFailed = false;

    /** Whether it failed before the page was even looked up: then it isn't asked again (leavePageAsItIs()) */
    private bool $requestFailed = false;

    /** Whether the page rendering now is in no test: then there's nothing to ask the database when it has rendered */
    private bool $isInNoTest = false;

    public static function config(): array
    {
        return [
            'components' => [
                'tests' => TestsService::class,
                'goals' => GoalsService::class,
                'assignment' => AssignmentService::class,
                'routing' => RoutingService::class,
                'decider' => VersionDecider::class,
                'tracking' => TrackingService::class,
                'stats' => StatsService::class,
                'seo' => SeoService::class,
                'cascade' => CascadeService::class,
                'formPluginDetector' => FormPluginDetectorService::class,
                'formSubmissions' => FormSubmissionService::class,
                'commerce' => CommerceService::class,
                'notifications' => NotificationService::class,
                'audit' => AuditService::class,
                'license' => LicenseService::class,
                'pageCache' => PageCacheService::class,
                'pageVisits' => PageVisitService::class,
                'readyPages' => ReadyPagesService::class,
                'segments' => SegmentsService::class,
                'variants' => VariantsService::class,
                'visitorFilter' => VisitorFilterService::class,
                'consent' => ConsentService::class,
                'rules' => TestRulesService::class,
                'state' => StateService::class,
                'shareLinks' => ShareLinksService::class,
                'activity' => ActivityService::class,
                'variantDrafts' => VariantDraftsService::class,
                'variantBlocks' => VariantBlocksService::class,
                'variantRepairs' => VariantRepairsService::class,
                'diagnostics' => DiagnosticsService::class,
                'recipients' => RecipientsService::class,
                'cloudflareCopies' => Copies::class,
                'cloudflareFirstCopies' => FirstCopies::class,
                'cloudflareCheck' => Check::class,
            ],
        ];
    }

    public function init(): void
    {
        parent::init();

        $this->registerLogTargets();
        $settings = $this->getSettings();
        if ($settings instanceof Settings) {
            $settings->useDefaultsForInvalidValues();
        }

        // Register console commands
        if (Craft::$app->getRequest()->getIsConsoleRequest()) {
            $this->controllerNamespace = 'livehand\\abtestcraft\\console\\controllers';
            // Commands are abtestcraft/tests/<command>. Before 1.0.2 the console
            // controller was ABTestCraftController, so keep its route working,
            // registered only when used so `./craft help` lists each command once.
            $request = Craft::$app->getRequest();
            $route = $request instanceof ConsoleRequest ? ($request->getParams()[0] ?? '') : '';
            if (is_string($route) && str_starts_with($route, 'abtestcraft/a-b-test-craft')) {
                $this->controllerMap['a-b-test-craft'] = ConsoleTestsController::class;
            }
        }

        // Before Blitz serves a cached page (it decides as the app starts)
        $request = Craft::$app->getRequest();
        if ($request instanceof WebRequest && $request->getIsSiteRequest()) {
            try {
                $this->cloudflareCopies->begin($request);
            } catch (\Throwable $e) {
                FailOpen::log('Reading which copy Cloudflare asks for', $e);
            }
            PageCacheService::registerBlitzRequestHandler();
        }
        ReadyPagesService::listenToQuestions();
        VisitorRequest::registerEventHandlers();

        // Defer most setup tasks until Craft is fully initialized
        Craft::$app->onInit(function () {
            $this->attachEventHandlers();
        });
    }

    /**
     * The plugin's own log, storage/logs/abtestcraft-YYYY-MM-DD.log (or stdout
     * where Craft streams its logs, as on Craft Cloud), and its last warnings
     * and errors kept for "Copy diagnostics"
     */
    public function registerLogTargets(?\yii\log\Dispatcher $dispatcher = null): void
    {
        $dispatcher ??= Craft::getLogger()->dispatcher;
        if ($dispatcher === null) {
            return;
        }
        try {
            // Where Craft streams its logs (Craft Cloud), they already include the plugin's: a second stream
            // would print every line twice
            if (\craft\helpers\App::parseBooleanEnv('$CRAFT_STREAM_LOG') !== true) {
                $dispatcher->targets['abtestcraft'] = new \craft\log\MonologTarget([
                    'name' => 'abtestcraft',
                    'categories' => ['abtestcraft', 'abtestcraft*', 'livehand\\abtestcraft\\*'],
                    'level' => \Psr\Log\LogLevel::INFO,
                    'logContext' => false,
                    'allowLineBreaks' => true,
                ]);
            }
            $dispatcher->targets['abtestcraft-recent'] = new RecentProblemsTarget();
        } catch (\Throwable $e) {
            Craft::warning('ABTestCraft could not set up its log: ' . $e->getMessage(), __METHOD__);
        }
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }

    /**
     * The saved settings before the settings page saves, see afterSaveSettings()
     *
     * @var array<string, mixed>|null
     */
    private ?array $settingsBeforeSave = null;

    public function beforeSaveSettings(): bool
    {
        $saved = Craft::$app->getProjectConfig()->get("plugins.{$this->handle}.settings");
        $this->settingsBeforeSave = is_array($saved) ? $saved : [];

        return parent::beforeSaveSettings();
    }

    /**
     * Pages cached before it was installed have no page script, so goals counted on any page miss them (R16-D2)
     */
    protected function afterInstall(): void
    {
        parent::afterInstall();
        $this->pageCache->clearEverything();
    }

    /**
     * With its tables gone, there's nowhere to note what changes from here on, and no ready page that could show it
     */
    protected function beforeUninstall(): void
    {
        parent::beforeUninstall();
        $settings = $this->getSettings();
        if ($settings instanceof Settings) {
            $settings->versionCache = false;
        }
    }

    /**
     * Cached pages keep its page script (which posts to actions that are gone) and a winner shown at the original's
     * address (R16-D2)
     */
    protected function afterUninstall(): void
    {
        parent::afterUninstall();
        $this->pageCache->clearEverything();
    }

    /**
     * Consent settings change the script on every page: refresh Blitz's
     * cache so cached pages get it
     */
    public function afterSaveSettings(): void
    {
        parent::afterSaveSettings();
        $this->keepSavedValuesOfFileSettings();
        $this->pageCache->clearAllIfPageScriptChanged();
    }

    /**
     * A setting set in config/abtestcraft.php can't be changed on the page,
     * so saving must leave its saved value (which other environments, where
     * the file doesn't set it, still use) as it was. Craft doesn't: newer
     * Craft saves only the settings the page sent and drops the rest; older
     * Craft 5 saves every setting, so the file's value was saved for all
     * environments.
     */
    private function keepSavedValuesOfFileSettings(): void
    {
        $before = $this->settingsBeforeSave;
        $this->settingsBeforeSave = null;
        $settings = $this->getSettings();
        if ($before === null || !$settings instanceof Settings) {
            return;
        }

        $projectConfig = Craft::$app->getProjectConfig();
        $path = "plugins.{$this->handle}.settings";
        $now = $projectConfig->get($path);
        $now = is_array($now) ? $now : [];
        $kept = $now;
        foreach ($settings->configFileSettings() as $name) {
            if (array_key_exists($name, $before)) {
                $kept[$name] = $before[$name];
            } else {
                unset($kept[$name]);
            }
        }
        if ($kept !== $now) {
            $message = "Keep settings for plugin “{$this->handle}” set in its config file";
            $projectConfig->set($path, $kept, $message);
        }
    }

    /**
     * The settings page with admin changes off (production): read-only as Craft shows it, except Get help and the
     * Help dialogs, which Craft disabled with every other button, and whose script it dropped (R16-D3)
     */
    public function getReadOnlySettingsResponse(): mixed
    {
        $settingsHtml = Craft::$app->getView()->namespaceInputs(
            fn() => self::keepUsable((string) Html::disableInputs((string) $this->settingsHtml())),
            'settings',
        );
        /** @var \craft\web\Controller $controller */
        $controller = Craft::$app->controller;

        return $controller->renderTemplate('settings/plugins/_settings.twig', [
            'plugin' => $this,
            'settingsHtml' => $settingsHtml,
            'readOnly' => true,
        ]);
    }

    /**
     * Takes `disabled` off the elements marked `data-abtc-usable` (disableInputs() put it on every one)
     */
    public static function keepUsable(string $html): string
    {
        return (string) preg_replace_callback(
            '/<(?:button|input|textarea)\b[^>]*\bdata-abtc-usable\b[^>]*>/i',
            fn(array $m) => (string) preg_replace('/\sdisabled(?:=(?:""|\'\'|"disabled"))?(?=[\s>\/])/i', '', $m[0]),
            $html,
        );
    }

    protected function settingsHtml(): ?string
    {
        return Craft::$app->view->renderTemplate('abtestcraft/_settings', [
            'plugin' => $this,
            'settings' => $this->getSettings(),
            'licenseInfo' => $this->license->getStatusInfo(),
            'cloudflare' => Status::forSettings(),
        ]);
    }

    public function getCpNavItem(): ?array
    {
        // "Access ABTestCraft" alone (neither results nor managing tests): every page would be a 403
        $user = Craft::$app->getUser()->getIdentity();
        if (!self::canViewResults($user)) {
            return null;
        }

        $item = parent::getCpNavItem();
        $item['label'] = 'ABTestCraft';
        $item['subnav'] = [
            'tests' => ['label' => 'Tests', 'url' => 'abtestcraft/tests'],
        ];
        if (self::canManageEmails($user)) {
            $item['subnav']['emails'] = ['label' => 'Emails', 'url' => 'abtestcraft/emails'];
        }
        // Craft only lets admins open plugin settings: others would get a 403
        if ($user instanceof \craft\elements\User && $user->admin) {
            $item['subnav']['settings'] = ['label' => 'Settings', 'url' => 'settings/plugins/abtestcraft'];
        }
        return $item;
    }

    private function attachEventHandlers(): void
    {
        // Switched on or off: its pages' cached copies would be served as they were cached (see
        // PageCacheService::clearLiveTestPages())
        Event::on(Plugins::class, Plugins::EVENT_AFTER_ENABLE_PLUGIN, function (PluginEvent $event): void {
            if ($event->plugin === $this) {
                // Craft has switched it on already: a failure here mustn't show the admin an error (R14-F6)
                $isCaughtUp = FailOpen::run('Updating variant drafts', function (): bool {
                    $this->variantDrafts->catchUpWithPages();

                    return true;
                }, false);
                // (if that failed, it stays marked as switched off, and the next scheduled check does both)
                FailOpen::run(
                    'Clearing tested pages',
                    fn() => ($isCaughtUp && $this->pageCache->clearIfSwitchedBackOn())
                        || $this->pageCache->clearLiveTestPages()
                );
            } elseif ($event->plugin->handle === 'blitz') {
                // It still has the pages it had when it was switched off: a test started, or a winner shown, since
                // then couldn't clear its pages (R18-B7). Once Blitz has finished starting up.
                Craft::$app->onAfterRequest(
                    fn() => FailOpen::run('Clearing tested pages', fn() => $this->pageCache->clearLiveTestPages())
                );
            }
        });
        Event::on(Plugins::class, Plugins::EVENT_BEFORE_DISABLE_PLUGIN, function (PluginEvent $event): void {
            if ($event->plugin === $this) {
                FailOpen::run('Clearing tested pages', fn() => $this->pageCache->markSwitchedOff());
            }
        });
        // Switched off by a project config deploy (no plugin events fire then): the plugin is still loaded while
        // it's applied. Switched back on the same way, it isn't, so the next check clears (R13-B3). Craft reports
        // the change for the whole plugin (`plugins.abtestcraft`), not for its `enabled` key (R15-P1).
        $switchedOff = function (ConfigEvent $event): void {
            $enabled = is_array($event->newValue) ? ($event->newValue['enabled'] ?? null) : $event->newValue;
            if ($enabled === false || $enabled === 'false' || $enabled === 0 || $enabled === '0') {
                FailOpen::run('Clearing tested pages', fn() => $this->pageCache->markSwitchedOff());
            }
        };
        $projectConfig = Craft::$app->getProjectConfig();
        $projectConfig->onUpdate(ProjectConfig::PATH_PLUGINS . '.' . $this->handle, $switchedOff);
        $projectConfig->onUpdate(ProjectConfig::PATH_PLUGINS . '.' . $this->handle . '.enabled', $switchedOff);

        // "Don't count orders with these statuses" changed, on the settings page or by a deploy (reported for the
        // plugin, its settings or the setting itself): orders already in tests follow (R16-G1). Rechecking twice
        // changes nothing.
        $statusesChanged = function (ConfigEvent $event): void {
            $statuses = function (mixed $value) use ($event): array {
                $depth = substr_count($event->path, '.');
                $value = match (true) {
                    $depth === 1 => is_array($value) ? ($value['settings']['excludedOrderStatuses'] ?? []) : [],
                    $depth === 2 => is_array($value) ? ($value['excludedOrderStatuses'] ?? []) : [],
                    default => $value,
                };
                return is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
            };
            // Uninstalled: there's no test left to recheck, and no table to note it in (R21-JR-F11)
            if ($event->newValue === null && $event->path === ProjectConfig::PATH_PLUGINS . '.' . $this->handle) {
                return;
            }
            $before = $statuses($event->oldValue);
            $after = $statuses($event->newValue);
            // A list in config/abtestcraft.php is what the site runs with, whatever the project config says (R17-R1)
            $file = Craft::$app->getConfig()->getConfigFromFile('abtestcraft');
            if (array_key_exists('excludedOrderStatuses', $file)) {
                return;
            }
            if (array_diff($before, $after) !== [] || array_diff($after, $before) !== []) {
                // In the background: thousands of orders can take longer than the settings save should (R17-R4)
                FailOpen::run(
                    'Queueing the recheck of orders after the excluded statuses changed',
                    fn() => $this->commerce->queueExcludedStatusesRecheck(true, $before),
                );
            }
        };
        // (set for the first time, it's added; emptied, Craft may report it removed)
        foreach (['', '.settings', '.settings.excludedOrderStatuses'] as $suffix) {
            $path = ProjectConfig::PATH_PLUGINS . '.' . $this->handle . $suffix;
            $projectConfig->onAdd($path, $statusesChanged);
            $projectConfig->onUpdate($path, $statusesChanged);
            $projectConfig->onRemove($path, $statusesChanged);
        }

        // Register license alerts in CP
        if (Craft::$app->getRequest()->getIsCpRequest()) {
            Event::on(
                Cp::class,
                Cp::EVENT_REGISTER_ALERTS,
                function (RegisterCpAlertsEvent $event) {
                    // On every control panel page: a failure here mustn't lock admins out of the control panel
                    FailOpen::run('Adding the control panel alerts', function () use ($event) {
                        $this->registerLicenseAlert($event);
                        $this->registerEmailAlert($event);
                    });
                }
            );
        }

        // Register user permissions
        Event::on(
            UserPermissions::class,
            UserPermissions::EVENT_REGISTER_PERMISSIONS,
            function (RegisterUserPermissionsEvent $event) {
                $event->permissions[] = [
                    'heading' => 'ABTestCraft',
                    'permissions' => [
                        'abtestcraft:manageTests' => [
                            'label' => 'Manage A/B tests',
                        ],
                        'abtestcraft:viewResults' => [
                            'label' => 'View test results',
                            'info' => 'People who can manage A/B tests can view results too.',
                            'nested' => [
                                // Nested: the emails carry results, so choosing who gets
                                // them needs results access too
                                'abtestcraft:manageEmails' => [
                                    'label' => 'Choose who gets ABTestCraft emails',
                                    'info' => 'Add and remove addresses on the Emails page, and switch the weekly '
                                        . 'summary on or off. Anyone who can view results can add themselves '
                                        . 'with "Email me".',
                                ],
                                'abtestcraft:shareTests' => [
                                    'label' => 'Share tests with clients',
                                    'info' => 'Create and revoke links that let people without control panel access '
                                        . 'preview a test or read its results',
                                ],
                            ],
                        ],
                    ],
                ];
            }
        );

        // Dashboard widget: running tests and new winners
        Event::on(
            Dashboard::class,
            Dashboard::EVENT_REGISTER_WIDGET_TYPES,
            function (RegisterComponentTypesEvent $event) {
                $event->types[] = TestsWidget::class;
            }
        );

        // Register Twig variable
        Event::on(
            CraftVariable::class,
            CraftVariable::EVENT_INIT,
            function (Event $event) {
                $event->sender->set('abtestcraft', ABTestCraftVariable::class);
            }
        );

        // Register CP routes
        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_CP_URL_RULES,
            function (RegisterUrlRulesEvent $event) {
                $event->rules['abtestcraft'] = 'abtestcraft/tests/index';
                $event->rules['abtestcraft/tests'] = 'abtestcraft/tests/index';
                $event->rules['abtestcraft/tests/new'] = 'abtestcraft/tests/new';
                $event->rules['abtestcraft/tests/<testId:\d+>'] = 'abtestcraft/tests/edit';
                $event->rules['abtestcraft/tests/<testId:\d+>/results'] = 'abtestcraft/tests/results';
                $event->rules['abtestcraft/emails'] = 'abtestcraft/emails/index';
            }
        );

        $this->readyPages->listenToChanges();

        // Only register front-end handlers for site requests
        if (Craft::$app->getRequest()->getIsSiteRequest()) {
            $this->readyPages->registerEvents();
            // Choose the page's version before render, add the tracking script after
            Event::on(View::class, View::EVENT_BEFORE_RENDER_PAGE_TEMPLATE, [$this, 'beforeRenderPage']);
            Event::on(View::class, View::EVENT_AFTER_RENDER_PAGE_TEMPLATE, [$this, 'afterRenderPage']);
            FormAnswer::registerEvents();
        }

        // Scheduled starts/ends, guardrails, auto-stop and the weekly summary:
        // checked at most once a minute during web requests (or from cron with
        // `./craft abtestcraft/tests/run-scheduled`). Run when the request's
        // action finishes, not after the request: Craft runs its after-request
        // callbacks before any after-request handler, and Craft Cloud sends
        // its cache purges from one, so pages a scheduled start invalidated
        // after that stayed in Cloud's cache. After the request only for one
        // that ended without its action finishing.
        if (!Craft::$app->getRequest()->getIsConsoleRequest()) {
            $this->registerRequestChecks();
        }

        // Count smart-mode form goals when Freeform/Formie accept a submission
        $this->formSubmissions->registerEventHandlers();

        // Commerce goals: Purchases (with each order's value) and Added to cart
        $this->commerce->registerEventHandlers();

        // Garbage collection: cart links of abandoned carts, what's remembered about deleted tests, and copies at
        // Cloudflare that are long gone
        Event::on(\craft\services\Gc::class, \craft\services\Gc::EVENT_RUN, function () {
            try {
                $this->commerce->deleteStaleCartLinks();
            } catch (\Throwable $e) {
                Craft::warning('Removing old cart links failed: ' . $e->getMessage(), __METHOD__);
            }
            try {
                $this->state->deleteForDeletedTests();
                $this->state->deleteOld(GivenCopies::KEY, 86400);
            } catch (\Throwable $e) {
                Craft::warning('Removing the state of deleted tests failed: ' . $e->getMessage(), __METHOD__);
            }
        });

        // Register structure change handlers for cascade synchronization
        $this->registerCascadeEventHandlers();

        // Edits to a running or paused test's pages go in its history
        Event::on(Entry::class, Element::EVENT_AFTER_SAVE, function (ModelEvent $event) {
            if (!ActivityService::isPageEdit($event)) {
                return;
            }
            // After the save: inside it, a colleague saving the test at that moment could undo it (R18-D1)
            FailOpen::afterCommit(
                'Recording an edit in a test\'s history',
                fn() => $this->activity->handleEntrySaved($event)
            );
        });

        // Variant drafts: merging, safeguards, and what the entry editor says about tests
        $this->variantDrafts->registerEvents();
        $this->variantBlocks->registerEvents();
        RequiredBlocks::registerEvents();
        AddedSites::registerEvents();

        // Variant entries of running tests stay out of SEOmatic's sitemaps (built by queue jobs and console too)
        $this->seo->registerSitemapEvents();
        if (Craft::$app->getRequest()->getIsCpRequest()) {
            OpenDraftForm::registerEvents();
            $this->registerEntryEditorUi();
        }
    }

    /**
     * The entry editor: a notice on a test's variant draft and on a tested
     * page (and its other drafts), and "Create A/B test" in the action menu
     */
    private function registerEntryEditorUi(): void
    {
        Event::on(Entry::class, Element::EVENT_DEFINE_SIDEBAR_HTML, function (DefineHtmlEvent $event) {
            /** @var Entry $entry */
            $entry = $event->sender;
            try {
                $context = $this->variantDrafts->getEditorContext($entry);
                if (($context['kind'] ?? '') !== 'variantDraft') {
                    $event->html .= OpenDraftForm::inputFor($entry);
                }
                if ($context === null) {
                    return;
                }
                $user = Craft::$app->getUser()->getIdentity();
                $notice = Craft::$app->getView()->renderTemplate('abtestcraft/_editor/notice', $context + [
                    'canView' => self::canViewResults($user),
                    'canManage' => self::canManageTests($user),
                ], View::TEMPLATE_MODE_CP);
                $event->html = $notice . $event->html;
            } catch (\Throwable $e) {
                Craft::error('ABTestCraft: Could not add the entry editor notice: ' . $e->getMessage(), __METHOD__);
            }
        });

        Event::on(Entry::class, Element::EVENT_DEFINE_ACTION_MENU_ITEMS, function (DefineMenuItemsEvent $event) {
            /** @var Entry $entry */
            $entry = $event->sender;
            // Pages only (entries with a URL), in the editor of the page itself
            if (
                $entry->getIsRevision()
                || ($entry->getIsDraft() && !$entry->isProvisionalDraft)
                || !$entry->id
                || $entry->getUrl() === null
                || !self::canManageTests(Craft::$app->getUser()->getIdentity())
            ) {
                return;
            }

            $site = Craft::$app->getSites()->getSiteById((int) $entry->siteId);
            $event->items[] = [
                'icon' => 'flask',
                'label' => Craft::t('abtestcraft', 'Create A/B test'),
                'url' => UrlHelper::cpUrl('abtestcraft/tests/new', array_filter([
                    'site' => Craft::$app->getIsMultiSite() ? $site?->handle : null,
                    'controlEntryId' => $entry->getCanonicalId(),
                ])),
            ];
        });
    }

    /**
     * Register event handlers for keeping cascade mappings in sync with entry structure changes
     */
    private function registerCascadeEventHandlers(): void
    {
        // Handle entries being moved in structure. From Craft 5.9 a move
        // fires EVENT_AFTER_UPDATE_ELEMENT, and EVENT_AFTER_MOVE_ELEMENT is
        // never triggered (R13-A1); Craft 5.0-5.8 have only the latter.
        $moveEvent = defined(Structures::class . '::EVENT_AFTER_UPDATE_ELEMENT')
            ? constant(Structures::class . '::EVENT_AFTER_UPDATE_ELEMENT')
            : Structures::EVENT_AFTER_MOVE_ELEMENT;
        Event::on(
            Structures::class,
            $moveEvent,
            function (MoveElementEvent $event) {
                if ($event->element instanceof Entry) {
                    $entry = $event->element;
                    FailOpen::run('Updating a test\'s pages below', fn() => $this->cascade->handleEntryMoved($entry));
                }
            }
        );

        // Handle entries being inserted into structure
        Event::on(
            Structures::class,
            Structures::EVENT_AFTER_INSERT_ELEMENT,
            function (MoveElementEvent $event) {
                if ($event->element instanceof Entry) {
                    $entry = $event->element;
                    FailOpen::run('Updating a test\'s pages below', fn() => $this->cascade->handleEntryMoved($entry));
                }
            }
        );

        // A page saved for the first time: a child page created in the
        // control panel was in the structure only as an unpublished draft.
        // Any other save of a page below a tested one that isn't mapped yet:
        // it was just added to the test's site (R14-P5)
        Event::on(
            Elements::class,
            Elements::EVENT_AFTER_SAVE_ELEMENT,
            function (ElementEvent $event) {
                $entry = $event->element;
                if (
                    !$entry instanceof Entry
                    || $entry->propagating
                    || !$entry->structureId
                    // (a page being written is a draft too, saved every few seconds)
                    || $entry->getIsDraft()
                    || $entry->getIsRevision()
                ) {
                    return;
                }
                FailOpen::run('Updating a test\'s pages below', fn() => $entry->firstSave
                    ? $this->cascade->handleEntryMoved($entry)
                    : $this->cascade->handleUnmappedEntrySaved($entry));
            }
        );

        // A page moved to another section (Craft 5.3+): out of the tested page's structure, or into another's
        // (R14-P7)
        if (defined(Entries::class . '::EVENT_AFTER_MOVE_TO_SECTION')) {
            Event::on(
                Entries::class,
                constant(Entries::class . '::EVENT_AFTER_MOVE_TO_SECTION'),
                function (\yii\base\Event $event) {
                    $entry = $event->entry ?? null;
                    if ($entry instanceof Entry) {
                        FailOpen::run(
                            'Updating a test\'s pages below',
                            fn() => $this->cascade->handleEntryMoved($entry)
                        );
                    }
                }
            );
        }

        // A page restored from the trash: the tests it's the original or
        // variant of, or is below, get their child pages back (R13-A5)
        Event::on(
            Elements::class,
            Elements::EVENT_AFTER_RESTORE_ELEMENT,
            function (ElementEvent $event) {
                $entry = $event->element;
                if ($entry instanceof Entry && !$entry->propagating) {
                    FailOpen::run(
                        'Updating a test\'s pages below',
                        fn() => $this->cascade->handleEntryRestored($entry)
                    );
                }
            }
        );

        // Handle entry deletions
        Event::on(
            Elements::class,
            Elements::EVENT_AFTER_DELETE_ELEMENT,
            function (ElementEvent $event) {
                $entry = $event->element;
                // (With every save goes what Craft kept while someone edited the page, and maybe an old revision)
                if ($entry instanceof Entry && !$entry->isProvisionalDraft && !$entry->getIsRevision()) {
                    FailOpen::run(
                        'Updating a test\'s pages below',
                        fn() => $this->cascade->handleEntryDeleted($entry->id, isset($entry->fieldId))
                    );
                }
            }
        );
    }

    /**
     * Inject the page-visit beacon into every front-end page, and the full
     * tracking script into pages with a running test
     */
    private function injectTrackingScript(TemplateEvent $event): void
    {
        // Editors previewing entries aren't visitors
        if (Craft::$app->getRequest()->getIsPreview()) {
            return;
        }

        // Consent mode script (empty unless consent is required) and the
        // page-visit beacon: both identical for every visitor, so cache-safe.
        // Not the beacon for someone previewing (a preview link, ?abtestcraft=): it would count their own
        // visit in whichever version they're really in (R13-C10). Those pages are never cached.
        $previewing = $this->routing->isEditorPreview() || PageCacheService::isPreviewLinkRequest();
        $script = $this->consent->getConsentScript() . ($previewing ? '' : $this->pageVisits->getBeaconScript()) . "\n";

        // An editor previewing a variant (?abtestcraft=variant) or someone
        // using a preview link isn't tracked
        if ($this->routing->hasActiveTest() && !$this->routing->isEditorPreview()) {
            $script .= $this->getTrackingScript() ?? '';
        }

        // Preview links show a small bar to switch versions
        $script .= $this->routing->getClientPreviewBar();

        $nonce = self::scriptNonce($event->output);
        $tag = $nonce !== null ? '<script nonce="' . $nonce . '">' : '<script>';
        $script = str_replace('<script>', $tag, $script);

        // Inject before </body> - use strrpos to only replace the last occurrence
        $pos = strrpos($event->output, '</body>');
        if ($pos !== false) {
            $event->output = substr_replace($event->output, $script . '</body>', $pos, 7);
        }

        // The trackConversion() queue first thing in <head>, so the page's own
        // scripts can call it before the beacon (above) has run
        if (preg_match('/<head(?:\s[^>]*)?>/i', $event->output, $m, PREG_OFFSET_CAPTURE)) {
            $at = $m[0][1] + strlen($m[0][0]);
            $first = $this->routing->getTurboReloadTags()
                . str_replace('<script>', $tag, $this->pageVisits->getQueueScript());
            $event->output = substr_replace($event->output, $first, $at, 0);
        }
    }

    /**
     * On a site whose Content Security Policy allows scripts by nonce, ours need it too, or the browser blocks them:
     * visitors were counted and their goals weren't (R19-B4). It's the one the page's own scripts have, or the
     * policy's (sent by the page so far, or in its <meta> tag).
     */
    private static function scriptNonce(string $html): ?string
    {
        if (preg_match('/<script\b[^>]*?\snonce=(["\'])([\w+\/=-]+)\1/i', $html, $m) === 1) {
            return $m[2];
        }
        $headers = Craft::$app->getResponse()->getHeaders();
        $policies = array_merge(
            (array) $headers->get('Content-Security-Policy', [], false),
            array_filter(headers_list(), fn(string $header) => stripos($header, 'Content-Security-Policy:') === 0)
        );
        if (preg_match_all('/<meta\b[^>]*\shttp-equiv\s*=\s*["\']?Content-Security-Policy\b[^>]*>/i', $html, $m) > 0) {
            array_push($policies, ...array_map('html_entity_decode', $m[0]));
        }
        foreach ($policies as $policy) {
            foreach (['script-src-elem', 'script-src', 'default-src'] as $directive) {
                $pattern = '/(?:^|[\s;:"\'])' . $directive . '\s[^;]*\'nonce-([\w+\/=-]+)\'/i';
                if (preg_match($pattern, (string) $policy, $m) === 1) {
                    return $m[1];
                }
            }
        }

        return null;
    }

    /**
     * The tracking script and its configuration for the page's running test
     */
    private function getTrackingScript(): ?string
    {
        $test = $this->routing->getActiveTest();
        if ($test === null) {
            return null;
        }

        $config = $this->getTrackingConfig($test, (string) $this->routing->getActiveVariant());

        // Use safe JSON encoding to prevent XSS
        $configJson = json_encode($config, JSON_HEX_TAG | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_APOS);

        $trackingJs = $this->getTrackingJs();
        if ($trackingJs === null) {
            return null;
        }

        return "<script>window.ABTestCraftConfig = {$configJson};</script>\n"
            . "<script>{$trackingJs}</script>\n";
    }

    /**
     * The tracking script's settings for one test and version: on its tested
     * page, and (for tests whose goals count on any page) on other pages too,
     * handed to the page script by the page-visit endpoint
     *
     * @param models\Goal[]|null $goals The test's enabled goals, when they're loaded already
     */
    public function getTrackingConfig(Test $test, string $variant, ?array $goals = null): array
    {
        $settings = $this->getSettings();

        return [
            'testHandle' => $test->handle,
            'variant' => $variant,
            // No CSRF token: a token baked into the page goes stale under any
            // page cache, and the endpoint doesn't need one (see TrackController).
            // Built by Craft: "/actions/..." misses a subfolder install or a custom actionTrigger
            'trackingEndpoint' => $this->pageVisits->actionPath('abtestcraft/track/convert'),
            'trackPhoneClicks' => $settings->trackPhoneClicks,
            'trackEmailClicks' => $settings->trackEmailClicks,
            'trackFormSubmissions' => $settings->trackFormSubmissions,
            'trackFileDownloads' => $settings->trackFileDownloads,
            'enableDataLayer' => $settings->enableDataLayer,
            'countEveryConversion' => $settings->conversionCountingMode === Settings::COUNTING_UNLIMITED,
            // For analytics tools: "Original", "Variant" or "Variant B"; the test's name only when the dataLayer is
            // on (it's in the page source); and GA4's experience string, "ABTestCraft-<handle>-VariantB"
            'variantLabel' => $test->getVersionLabel($variant),
            'testName' => $settings->enableDataLayer ? $test->name : null,
            'experienceVariant' => self::experienceVariant($test, $variant),
            // New multi-goal configuration
            'goals' => $test->getGoalsJsConfig($goals),
            // Keep legacy fields for backward compatibility
            'goalType' => $test->goalType,
            'goalValue' => $test->goalValue,
        ];
    }

    /**
     * GA4's exp_variant_string for a test's version (the experience_impression
     * event): the platform, the test and the version, e.g.
     * "ABTestCraft-homeHero-VariantB"
     */
    public static function experienceVariant(Test $test, string $variant): string
    {
        return 'ABTestCraft-' . $test->handle . '-' . str_replace(' ', '', $test->getVersionLabel($variant));
    }

    /**
     * The tracking script's source, or null if it can't be read
     */
    public function getTrackingJs(): ?string
    {
        $trackingJsPath = __DIR__ . '/web/assets/tracking/tracking.js';
        try {
            if (!file_exists($trackingJsPath)) {
                throw new \RuntimeException("tracking.js not found at: {$trackingJsPath}");
            }
            $trackingJs = file_get_contents($trackingJsPath);
            if ($trackingJs === false) {
                throw new \RuntimeException("Failed to read tracking.js");
            }
        } catch (\Throwable $e) {
            Craft::error('ABTestCraft tracking script error: ' . $e->getMessage(), __METHOD__);
            return null;
        }

        return self::compactJs($trackingJs);
    }

    /**
     * A script without its comment lines, blank lines and indentation (about half the size, as it's sent inline
     * on every tested page). Line breaks stay, so the code runs exactly as written. Only for scripts with no
     * multi-line strings or template literals, and no comment after code that opens a block comment.
     */
    public static function compactJs(string $js): string
    {
        $lines = [];
        $inBlockComment = false;
        foreach (preg_split('/\R/', $js) ?: [] as $line) {
            $line = trim($line);
            if ($inBlockComment) {
                $inBlockComment = !str_contains($line, '*/');
                continue;
            }
            if (str_starts_with($line, '/*')) {
                $inBlockComment = !str_contains($line, '*/');
                continue;
            }
            if ($line === '' || str_starts_with($line, '//')) {
                continue;
            }
            $lines[] = $line;
        }

        return implode("\n", $lines);
    }

    /**
     * Register license alert in the control panel
     */
    private function registerLicenseAlert(RegisterCpAlertsEvent $event): void
    {
        // Only nag on the plugin's own pages, not across the whole CP
        if (!$this->isPluginCpPage()) {
            return;
        }

        $licenseInfo = $this->license->getStatusInfo();

        // Only show alert for trial or issue states
        if ($licenseInfo['message'] === null) {
            return;
        }

        $message = $licenseInfo['message'];

        // Add link to Plugin Store for trial
        if ($this->license->isTrial()) {
            $buyUrl = UrlHelper::url('plugin-store/abtestcraft');
            $message .= ' <a class="go" href="' . $buyUrl . '">' .
                Craft::t('abtestcraft', 'Buy now') . '</a>';
        } elseif ($this->license->hasIssues()) {
            $message .= ' <a class="go" href="https://console.craftcms.com" target="_blank" rel="noopener">' .
                Craft::t('abtestcraft', 'Manage license') . '</a>';
        }

        $event->alerts[] = $message;
    }

    /**
     * Warn when emails are switched on but there's no address to send them
     * to (guardrail and schedule emails use the same addresses)
     */
    private function registerEmailAlert(RegisterCpAlertsEvent $event): void
    {
        if (!$this->isPluginCpPage()) {
            return;
        }
        $this->registerDeliveryAlert($event);
        $alert = $this->noRecipientsAlert();
        if ($alert !== null) {
            $event->alerts[] = $alert;
        }
    }

    /**
     * The alert for emails that go to no one, or null
     */
    private function noRecipientsAlert(): ?string
    {
        if ($this->notifications->hasRecipients()) {
            return null;
        }

        // With both optional emails off, still when a test's guardrail or schedule would email no one
        $settings = $this->getSettings();
        $optionalOn = $settings->sendSignificanceEmail || $this->recipients->weeklySummaryOn();
        if (!$optionalOn && !$this->hasTestThatEmails()) {
            return null;
        }

        $user = Craft::$app->getUser()->getIdentity();
        $listHere = $this->recipients->usesListHere()
            || array_filter($this->recipients->getListEntries(), fn(array $entry) => $entry['sends']) === [];
        $alert = match (true) {
            $listHere && $optionalOn => Craft::t(
                'abtestcraft',
                'ABTestCraft emails are switched on, but no one gets them yet, so none are being sent '
                . '(including safety guardrail and schedule emails).'
            ),
            $listHere => Craft::t(
                'abtestcraft',
                'A test has a safety guardrail or a schedule, but no one gets ABTestCraft emails yet, '
                . 'so their emails aren’t being sent.'
            ),
            // A copy of the live database: the list is there, but not emailed from here
            default => Craft::t(
                'abtestcraft',
                'No one gets ABTestCraft emails from this site: it counts as a development or staging site, '
                . 'so the email list isn’t emailed from here.'
            ),
        };
        if (self::canManageEmails($user)) {
            $alert .= ' <a class="go" href="' . UrlHelper::cpUrl('abtestcraft/emails') . '">'
                . Craft::t('abtestcraft', 'Choose who gets them') . '</a>';
        } elseif ($listHere && self::canViewResults($user) && !$this->recipients->hasUser((int) $user?->id)) {
            // (not where the list isn't emailed from, and not for someone on it already)
            $alert .= ' ' . Craft::t('abtestcraft', 'Use “Email me” on the Tests page to get them yourself.');
        }

        return $alert;
    }

    /**
     * What stops a user testing this page, keyed by the form field
     * it's shown under: the plugin's permission covers every test, so Craft's
     * own entry permissions decide which pages. A test puts its variant in
     * front of visitors, so the original page needs saving (publishing) rights
     * on the test's site: in Craft 5 anyone who can view an entry can make
     * drafts of it (R16-Z1). An entry used as a variant needs viewing rights,
     * and saving rights too if it isn't live; a variant draft needs both
     * to be shown (R17-P2), not to save the test's settings ($showing false).
     * Admins can do anything.
     *
     * @return array<string, string>
     */
    public static function pageAccessProblems(Test $test, ?User $user, bool $showing = true): array
    {
        if (!$user || $user->admin) {
            return [];
        }

        $elements = Craft::$app->getElements();
        $problems = [];
        $page = $test->controlEntryId
            ? Entry::find()->id($test->controlEntryId)->siteId($test->siteId)->status(null)->one()
            : null;
        if ($page) {
            if (!$elements->canView($page, $user) || !$elements->canSave($page, $user)) {
                $problems['controlEntryId'] = 'You can’t edit this page (on this site), so you can’t test it.';
            }
        }

        if ($test->isDraftVariant()) {
            // Showing a draft to visitors is publishing it: someone else's draft needs rights to view and save it,
            // as publishing it does (R17-P2). Saving the test's settings keeps the draft it has (R13).
            $refused = [];
            foreach ($showing ? $test->getVariants() : [] as $variant) {
                $draft = $test->getVariantEntry($variant->key);
                if ($draft && (!$elements->canView($draft, $user) || !$elements->canSave($draft, $user))) {
                    $refused[] = $test->getVersionLabel($variant->key);
                }
            }
            if ($refused !== []) {
                $problems['variantDraftIds'] = count($refused) === 1
                    ? "{$refused[0]} is someone else’s draft you can’t edit, so it can’t be shown to visitors."
                    : implode(', ', array_slice($refused, 0, -1)) . ' and ' . end($refused)
                        . ' are someone else’s drafts you can’t edit, so they can’t be shown to visitors.';
            }
        } else {
            foreach ($test->getVariants() as $variant) {
                $entry = $variant->entryId
                    ? Entry::find()->id($variant->entryId)->siteId($test->siteId)->status(null)->one()
                    : null;
                if ($entry && !$elements->canView($entry, $user)) {
                    $problems['variantEntries_' . $variant->key] = $test->getVersionLabel($variant->key)
                        . ' is an entry you can’t view, so it can’t be used as a variant.';
                } elseif (
                    $entry && $entry->getStatus() !== Entry::STATUS_LIVE && !$elements->canSave($entry, $user)
                ) {
                    // Showing an entry that isn't live is publishing it
                    $problems['variantEntries_' . $variant->key] = $test->getVersionLabel($variant->key)
                        . ' isn’t live, and you can’t publish it, so it can’t be used as a variant.';
                }
            }
        }

        return $problems;
    }

    /**
     * Whether a test that hasn't ended has a safety guardrail on or a schedule (their emails are always sent)
     */
    private function hasTestThatEmails(): bool
    {
        foreach ($this->tests->getAllTests() as $test) {
            if ($test->isCompleted()) {
                continue;
            }
            $scheduled = $test->scheduledStartAt !== null || $test->scheduledEndAt !== null;
            if ($test->getGuardrail()['enabled'] || $scheduled) {
                return true;
            }
        }

        return false;
    }

    /**
     * Before a site page renders: which version the visitor sees, and SEO protection for variant entries.
     *
     * Visitors never get an error page because of the plugin: if its database work fails (a lock wait timeout or
     * deadlock on its tables, a table lost in a partial restore), the page renders as it would without the plugin.
     */
    public function beforeRenderPage(TemplateEvent $event): void
    {
        $this->isInNoTest = false;
        // Craft's error page for a tested page that ended in an error (`{% exit 404 %}`): it renders as it is, and
        // the visit was counted already (R15-A1)
        if (Craft::$app->getErrorHandler()->exception !== null) {
            return;
        }
        if ($this->requestFailed) {
            $this->renderFailed = true;
            return;
        }
        $template = $event->template;
        $variables = $event->variables;
        try {
            $this->readyPages->pageBegins();
            $element = Craft::$app->getUrlManager()->getMatchedElement();
            $page = $element instanceof Entry && !Craft::$app->getRequest()->getIsCpRequest() ? $element : null;
            $choose = fn() => $this->chooseVersion($event, $page);
            // (Only entries can be in tests: for other pages there's nothing to ask the database)
            $page === null && !PageCacheService::isPreviewLinkRequest() ? $choose() : LockWait::bounded($choose);
        } catch (\Throwable $e) {
            $event->template = $template;
            $event->variables = $variables;
            $this->renderFailed = true;
            $this->logRenderFailure($e);
        }
    }

    /** @param Entry|null $page The page, when it's one that can be in a test */
    private function chooseVersion(TemplateEvent $event, ?Entry $page): void
    {
        // How the page takes part in live tests, in one query: most pages are in none. (Asked each time, not kept in
        // Craft's cache: servers and commands can have a cache of their own, and a page that's served as in no test
        // because one of them hasn't heard of a new test yet stays in page caches long after)
        $roles = $page === null ? null : $this->tests->getLiveRolesForEntry((int) $page->id, (int) $page->siteId);
        $this->isInNoTest = !PageCacheService::isPreviewLinkRequest() && !in_array(true, $roles ?? [], true);
        $this->routing->handleBeforeRender($event, $roles);

        // Inject SEO protection for variant entries
        if ($page !== null && $roles['variant']) {
            $this->seo->injectSeoProtection($page);
        }
    }

    /**
     * After a site page renders: the tracking script. The page as rendered, without it, if the plugin failed
     * before render or fails here.
     */
    public function afterRenderPage(TemplateEvent $event): void
    {
        // (Another page in the same request may have been in a test)
        if ($this->isInNoTest && !$this->routing->hasActiveTest()) {
            $this->addPageScript($event);
        } else {
            LockWait::bounded(fn() => $this->addPageScript($event));
        }
    }

    private function addPageScript(TemplateEvent $event): void
    {
        if ($this->renderFailed) {
            $this->routing->leaveViewUncounted();
            return;
        }
        $output = $event->output;
        try {
            $this->routing->countView();
            $event->output = $this->seo->protectHtml($event->output);
            $this->injectTrackingScript($event);
        } catch (\Throwable $e) {
            $event->output = $output;
            $this->logRenderFailure($e);
        }
    }

    /**
     * The plugin failed before the page was looked up: the page is served as it would be without it
     */
    public function leavePageAsItIs(\Throwable $e): void
    {
        $this->requestFailed = true;
        $this->logRenderFailure($e);
    }

    /**
     * An error while a page rendered: the page is served as it would be without the plugin, kept out of page
     * caches, and the error goes in Craft's log and the plugin's recent problems (Copy diagnostics)
     */
    private function logRenderFailure(\Throwable $e): void
    {
        $this->readyPages->cancel();
        // It may be a tested page: no page cache (Blitz, a CDN) may keep this copy without the test, or visitors
        // would go on getting it after the plugin works again
        try {
            $this->pageCache->excludeCurrentRequest();
        } catch (\Throwable) {
        }
        try {
            Craft::error(sprintf(
                'ABTestCraft left this page as it is, without testing or tracking, because it failed: %s (%s:%d)',
                $e->getMessage(),
                basename($e->getFile()),
                $e->getLine(),
            ), 'abtestcraft');
        } catch (\Throwable) {
        }
    }

    /**
     * Run the once-a-minute checks when this request's action finishes, or
     * after the request if it ends without one finishing (see attachEventHandlers)
     */
    public function registerRequestChecks(): void
    {
        Craft::$app->on(\yii\base\Application::EVENT_AFTER_ACTION, [$this, 'runRequestChecks']);
        Craft::$app->on(\yii\base\Application::EVENT_AFTER_REQUEST, [$this, 'runRequestChecks']);
    }

    /**
     * The once-a-minute checks, for a web request (once per request, however
     * many actions it runs)
     */
    public function runRequestChecks(): void
    {
        if ($this->requestChecksRan) {
            return;
        }
        $this->requestChecksRan = true;
        // (Each catches what goes wrong in it. But while the plugin's files are being replaced, there may be none.)
        try {
            $this->readyPages->besidesThePage(function () {
                // The site's address for the links in emails, from signed-in control panel users' requests
                // (first, so this request's checks already use it)
                $this->notifications->rememberWebUrl();
                $this->rules->maybeTick();
            });
        } catch (\Throwable $e) {
            FailOpen::log('The checks once a minute', $e);
        }
    }

    /**
     * The last email couldn't be delivered to anyone (Craft's email settings
     * failed): for the people who can fix that or choose who gets emails
     */
    private function registerDeliveryAlert(RegisterCpAlertsEvent $event): void
    {
        $failure = $this->notifications->lastDeliveryFailure();
        $user = Craft::$app->getUser()->getIdentity();
        $isAdmin = $user instanceof \craft\elements\User && $user->admin;
        if ($failure === null || (!$isAdmin && !self::canManageEmails($user))) {
            return;
        }

        $when = Craft::$app->getFormatter()->asDate($failure['at'], 'short');
        $alert = Craft::t(
            'abtestcraft',
            'ABTestCraft couldn’t send its last email (the {email} email, on {date}): Craft’s email settings '
            . 'couldn’t deliver it, so no one is getting ABTestCraft emails. Craft Cloud needs a mail adapter '
            . 'such as SMTP: its default Sendmail doesn’t work there.',
            ['email' => $failure['email'], 'date' => $when]
        );
        if ($isAdmin) {
            $alert .= ' <a class="go" href="' . UrlHelper::cpUrl('settings/email') . '">'
                . Craft::t('abtestcraft', 'Check the email settings') . '</a>';
        }
        $event->alerts[] = $alert;
    }

    /**
     * Whether the CP page being viewed belongs to this plugin (abtestcraft/*).
     *
     * Craft builds alerts either while rendering the page, or via an
     * `app/get-cp-alerts` action request that posts the page's `path`, so
     * the path has to come from whichever of the two this request is.
     */
    private function isPluginCpPage(): bool
    {
        $request = Craft::$app->getRequest();

        // Only Craft's background alerts fetch carries the page path in the
        // body; other action requests (e.g. a form re-rendered after a failed
        // save) are on the page they were posted to
        $isAlertsFetch = $request->getIsActionRequest()
            && $request->getActionSegments() === ['app', 'get-cp-alerts'];

        $path = $isAlertsFetch
            ? $request->getBodyParam('path')
            : $request->getPathInfo();

        if (!is_string($path)) {
            return false;
        }

        $path = trim($path, '/');

        return $path === $this->handle || str_starts_with($path, $this->handle . '/');
    }

    /**
     * Whether a user can choose who gets ABTestCraft emails. The emails carry
     * results, so it takes results access as well as the permission (which is
     * nested under it, but could be granted on its own another way).
     */
    public static function canManageEmails(?\yii\web\IdentityInterface $user): bool
    {
        return self::canViewResults($user) && $user instanceof \craft\elements\User
            && $user->can('abtestcraft:manageEmails');
    }

    /**
     * Whether a user can create and revoke preview and results links. A
     * results link shows the results, so like the emails it takes results
     * access as well as the permission nested under it.
     */
    public static function canShareTests(?\yii\web\IdentityInterface $user): bool
    {
        return self::canViewResults($user) && $user instanceof \craft\elements\User
            && $user->can('abtestcraft:shareTests');
    }

    /**
     * Whether a user can see results: with "View test results", or "Manage
     * A/B tests" (someone who runs tests needs to see how they're doing)
     */
    public static function canViewResults(?\yii\web\IdentityInterface $user): bool
    {
        return $user instanceof \craft\elements\User && self::canAccessPlugin($user)
            && ($user->can('abtestcraft:viewResults') || $user->can('abtestcraft:manageTests'));
    }

    /**
     * Whether a user can manage tests (and has the plugin's control panel
     * section to do it in)
     */
    public static function canManageTests(?\yii\web\IdentityInterface $user): bool
    {
        return $user instanceof \craft\elements\User && self::canAccessPlugin($user)
            && $user->can('abtestcraft:manageTests');
    }

    /**
     * Whether a user can open ABTestCraft at all: an admin, or someone with
     * Craft's "Access the control panel" and "Access ABTestCraft". The
     * plugin's own permissions count only with these: Craft checks them on
     * the plugin's pages but not on action requests, so taking away someone's
     * control panel access must also stop them using the plugin's actions,
     * widget and emails.
     */
    public static function canAccessPlugin(?\yii\web\IdentityInterface $user): bool
    {
        return $user instanceof \craft\elements\User
            && ($user->admin || ($user->can('accessCp') && $user->can('accessPlugin-abtestcraft')));
    }
}
