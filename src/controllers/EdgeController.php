<?php

declare(strict_types=1);

namespace livehand\abtestcraft\controllers;

use Craft;
use craft\helpers\App;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use craft\web\Response;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\edge\EdgeBundle;
use livehand\abtestcraft\edge\EdgeMap;
use livehand\abtestcraft\edge\EdgePolicy;
use livehand\abtestcraft\edge\CloudflareException;
use livehand\abtestcraft\edge\CloudflareLogin;
use livehand\abtestcraft\edge\EdgeProtocol;
use livehand\abtestcraft\edge\EdgeSync;

final class EdgeController extends Controller
{
    protected array|int|bool $allowAnonymous = ['map', 'live'];

    public function actionDownload(): \yii\web\Response
    {
        $this->requireCpRequest();
        $this->requireAdmin(false);
        try {
            $bundle = EdgeBundle::render();
        } catch (\yii\base\InvalidConfigException $e) {
            throw new \yii\web\BadRequestHttpException('Cannot download Worker. ' . $e->getMessage());
        }
        return Craft::$app->getResponse()->sendContentAsFile($bundle, 'abtestcraft-worker.mjs', [
            'mimeType' => 'text/javascript',
        ]);
    }

    public function actionCheck(): \yii\web\Response
    {
        $this->requirePostRequest();
        $this->requireCpRequest();
        $this->requireAdmin(false);
        $results = [];
        try {
            foreach (EdgeBundle::addressProblems() as $id => $problem) {
                Craft::$app->getCache()->delete('abtc.check.' . $id);
                $results[] = "Site $id. Edge delivery unavailable for $problem";
            }
            foreach (EdgeBundle::routes(true) as $route) {
                $id = (int)$route['site'];
                try {
                    $message = EdgeBundle::check($id);
                } catch (\Throwable) {
                    $message = 'Check failed. Verify the route, Worker version, shared secret and Blitz settings.';
                    Craft::$app->getCache()->set('abtc.check.' . $id, gmdate('c') . ' ' . $message, 86400);
                }
                $results[] = "Site $id. " . $message;
            }
        } catch (\Throwable) {
            $results[] = 'Check failed. Verify site addresses and cache settings.';
        }
        return $this->asJson(['message' => implode("\n", $results)]);
    }

    public function actionConnect(): \yii\web\Response
    {
        return $this->cloudflare(static fn(EdgeSync $sync) => $sync->connect());
    }

    /** Where to approve ABTestCraft at Cloudflare. It comes back to actionConnected(). */
    public function actionSignIn(): \yii\web\Response
    {
        $this->requirePostRequest();
        $this->requireCpRequest();
        $this->requireAdmin(false);
        try {
            return $this->asJson(['url' => CloudflareLogin::start()]);
        } catch (CloudflareException $e) {
            return $this->asJson(['message' => $e->getMessage()]);
        }
    }

    /**
     * Back from Cloudflare, through the page on our site. A GET that changes something: the state, which only the
     * administrator's own session knows, takes the place of the CSRF token and works once.
     */
    public function actionConnected(string $code = '', string $state = ''): \yii\web\Response
    {
        $this->requireCpRequest();
        $this->requireAdmin(false);
        App::maxPowerCaptain();
        try {
            $verifier = CloudflareLogin::verifier($state);
            $log = (new EdgeSync(ABTestCraft::getInstance()))
                ->connect(static fn(CloudflareLogin $login) => $login->finish($code, $verifier));
            $this->setSuccessFlash('Connected to Cloudflare. ' . end($log));
        } catch (CloudflareException $e) {
            $this->setFailFlash($e->getMessage());
        }
        $response = $this->redirect(UrlHelper::cpUrl('settings/plugins/abtestcraft'));
        $response->headers->set('Referrer-Policy', 'no-referrer');
        return $response;
    }

    public function actionSync(): \yii\web\Response
    {
        return $this->cloudflare(static fn(EdgeSync $sync) => $sync->sync(true));
    }

    public function actionDisconnect(): \yii\web\Response
    {
        return $this->cloudflare(static fn(EdgeSync $sync) => $sync->disconnect());
    }

    /** @param \Closure(EdgeSync): list<string> $work */
    private function cloudflare(\Closure $work): \yii\web\Response
    {
        $this->requirePostRequest();
        $this->requireCpRequest();
        $this->requireAdmin(false);
        App::maxPowerCaptain();
        try {
            $message = implode("\n", $work(new EdgeSync(ABTestCraft::getInstance())));
        } catch (CloudflareException $e) {
            $message = $e->getMessage();
        }
        return $this->asJson(['message' => $message, 'summary' => EdgeSync::summary()]);
    }

    /** Answers EdgeSync's question which install is live: only the install that asked has the value in its database */
    public function actionLive(string $id = ''): Response
    {
        /** @var Response $response */
        $response = Craft::$app->getResponse();
        $response->format = Response::FORMAT_RAW;
        $response->headers->set('Cache-Control', 'private, no-cache, no-store');
        $answer = EdgeSync::answer($id);
        $response->setStatusCode($answer === null ? 404 : 200);
        $response->data = $answer ?? EdgeSync::NOT_ASKED;
        return $response;
    }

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
