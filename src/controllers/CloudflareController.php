<?php

declare(strict_types=1);

namespace livehand\abtestcraft\controllers;

use Craft;
use craft\helpers\App;
use craft\web\Controller;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\edge\CloudflareApi;
use livehand\abtestcraft\edge\CloudflareException;
use livehand\abtestcraft\edge\EdgeSetup;
use yii\log\Target;
use yii\web\Response;

/**
 * The settings page's Cloudflare part: check whether it works, and add or remove the two rules with a token
 *
 * For administrators, also where admin changes aren't allowed: the rules are in Cloudflare, not in the project config.
 */
final class CloudflareController extends Controller
{
    public function beforeAction($action): bool
    {
        // The debug toolbar, for an administrator who has it on, would write the request to disk with the token in it
        $debug = Craft::$app->getLog()->targets['debug'] ?? null;
        if ($debug instanceof Target) {
            $debug->setEnabled(false);
        }
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requirePostRequest();
        $this->requireCpRequest();
        $this->requireAdmin(false);
        App::maxPowerCaptain();

        return true;
    }

    public function actionCheck(): Response
    {
        $passed = ABTestCraft::getInstance()->edgeCheck->runAll(EdgeSetup::hosts());

        return $this->answer(in_array(false, $passed, true) ? 'Checked. See above for what’s wrong.' : 'Checked.');
    }

    public function actionConnect(): Response
    {
        $hosts = EdgeSetup::hosts();
        [$zones, $problems] = $this->withToken(
            $hosts,
            static fn(EdgeSetup $setup, string $host) => $setup->connect($host),
        );
        ABTestCraft::getInstance()->edgeCheck->runAll(array_diff_key($hosts, $problems));

        return $this->answer(self::sentence('Both rules are in Cloudflare for', $zones, $problems), $problems === []);
    }

    public function actionDisconnect(): Response
    {
        [$zones, $problems] = $this->withToken(
            EdgeSetup::hosts(),
            static fn(EdgeSetup $setup, string $host) => $setup->disconnect($host),
        );
        ABTestCraft::getInstance()->edgeCheck->forget();

        return $this->answer(self::sentence('The rules are gone from', $zones, $problems), $problems === []);
    }

    /**
     * @param array<string, string> $hosts
     * @param \Closure(EdgeSetup, string): string $work Returns the zone's name
     * @return array{0: string[], 1: array<string, string>} The zones it worked for, and what went wrong for a host
     */
    private function withToken(array $hosts, \Closure $work): array
    {
        // (Craft keeps a parameter with this name out of its logs)
        $token = trim((string) Craft::$app->getRequest()->getBodyParam('token'));
        $zones = $problems = [];
        foreach (array_keys($hosts) as $host) {
            try {
                if (preg_match('/^[\w.-]{20,}$/D', $token) !== 1) {
                    throw new CloudflareException('Paste the token from Cloudflare first.');
                }
                $zones[] = $work(new EdgeSetup(Craft::createObject(CloudflareApi::class, [$token])), $host);
            } catch (CloudflareException $e) {
                $problems[$host] = $e->getMessage();
            }
        }

        return [array_unique($zones), $problems];
    }

    /**
     * @param string[] $zones
     * @param array<string, string> $problems
     */
    private static function sentence(string $done, array $zones, array $problems): string
    {
        $sentences = $zones === [] ? [] : ["$done " . implode(', ', $zones) . '.'];

        return implode(' ', [...$sentences, ...array_unique($problems)]);
    }

    private function answer(string $message, bool $isDone = true): Response
    {
        return $this->asJson([
            'message' => $message,
            'isDone' => $isDone,
            'status' => $this->getView()->renderTemplate('abtestcraft/_cloudflare/status'),
        ]);
    }
}
