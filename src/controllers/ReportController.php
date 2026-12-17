<?php

declare(strict_types=1);

namespace livehand\abtestcraft\controllers;

use Craft;
use craft\web\Controller;
use craft\web\View;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\PluginLanguage;
use livehand\abtestcraft\helpers\PrivatePage;
use livehand\abtestcraft\models\ShareLink;
use livehand\abtestcraft\services\ShareLinksService;
use yii\web\Response;

/**
 * The read-only results page shared with clients through a results link
 * (`/actions/abtestcraft/report?link=...`). Anyone with an unexpired link
 * can open it, without logging in.
 */
class ReportController extends Controller
{
    protected array|int|bool $allowAnonymous = ['index'];

    public function actionIndex(): Response
    {
        $plugin = ABTestCraft::getInstance();

        // Never stored by a browser, CDN or Blitz, kept out of search engines,
        // and the token isn't sent to other sites in the Referer header
        $plugin->pageCache->excludeCurrentRequest();
        $headers = Craft::$app->getResponse()->getHeaders();
        $headers->set('Cache-Control', 'private, no-store');
        $headers->set('X-Robots-Tag', 'noindex, nofollow');
        $headers->set('Referrer-Policy', 'no-referrer');
        PrivatePage::protect(true);
        PluginLanguage::apply();

        $token = $this->request->getQueryParam(ShareLinksService::REPORT_PARAM);
        $found = $plugin->shareLinks->findValid($token, ShareLink::TYPE_REPORT);
        if ($found === null) {
            Craft::$app->getResponse()->setStatusCode(404);

            return $this->renderTemplate('abtestcraft/report/_expired', [], View::TEMPLATE_MODE_CP);
        }

        [$link, $test] = $found;
        $plugin->shareLinks->markUsed($link);
        $stats = $plugin->stats->getTestStats($test);
        $stats['earlierPages'] = $plugin->stats->hasEarlierPages($test, $stats);

        return $this->renderTemplate('abtestcraft/report/_index', [
            'test' => $test,
            'stats' => $stats,
            'timeEstimate' => ABTestCraft::getInstance()->commerce->cantReachResult($test)
                ? null
                : $stats['timeEstimate'],
            // The name the control panel shows for the whole install
            'siteName' => Craft::$app->getSystemName(),
        ], View::TEMPLATE_MODE_CP);
    }
}
