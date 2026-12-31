<?php

// What a site's config/guzzle.php returns for tests: whatever the site asks for, at Cloudflare or at its own address,
// the stand-in answers (proxy.mjs)

use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Uri;
use Psr\Http\Message\RequestInterface;

return static function (string $address): array {
    $standIn = new Uri($address);
    $stack = HandlerStack::create();
    $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use ($standIn): RequestInterface {
        $uri = $request->getUri()->withScheme($standIn->getScheme())->withHost($standIn->getHost())->withPort($standIn->getPort());

        // (It's still told which host it was for)
        return $request->withUri($uri, true);
    }));

    return ['handler' => $stack, 'verify' => false];
};
