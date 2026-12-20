<?php

declare(strict_types=1);

namespace livehand\abtestcraft\controllers;

use Craft;
use craft\web\Controller;
use craft\web\Response;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\edge\EdgeMap;
use livehand\abtestcraft\edge\EdgePolicy;
use livehand\abtestcraft\edge\EdgeProtocol;

final class EdgeController extends Controller
{
    protected array|int|bool $allowAnonymous = ['map'];

    public function actionMap(): Response
    {
        /** @var Response $response */
        $response = Craft::$app->getResponse();
        $response->format = Response::FORMAT_RAW;
        $response->headers->set('Cache-Control', 'private, no-cache, no-store');
        $response->setStatusCode(404);
        $response->data = '';
        try {
            $plugin = ABTestCraft::getInstance();
            $site = EdgeProtocol::site();
            /** @var \craft\web\Request $request */
            $request = Craft::$app->getRequest();
            if (!$site) {
                return $response;
            }
            $path = $site['base'] . Craft::$app->getConfig()->getGeneral()->actionTrigger . '/abtestcraft/edge/map';
            if (!EdgeProtocol::verify($request, 'map', $path) || !EdgePolicy::effective($plugin)) {
                return $response;
            }
            $body = EdgeMap::body($plugin, $site);
            if (!$body || Craft::$app->getSession()->getIsActive() || $response->cookies->count()) {
                return $response;
            }
            $nonce = explode('.', $request->headers->get(EdgeProtocol::HEADER))[3];
            $response->headers->set('X-ABTestCraft-Proof', EdgeProtocol::mac([
                'ABTC1/map-result', $nonce, $site['host'], $site['id'], $site['base'],
                EdgeProtocol::BUILD, EdgeProtocol::KID, hash('sha256', $body),
            ]));
            $response->headers->set('Content-Type', 'application/json');
            $response->data = $body;
            $response->setStatusCode(200);
        } catch (\Throwable) {
            $response->setStatusCode(404);
            $response->data = '';
        }
        return $response;
    }
}
