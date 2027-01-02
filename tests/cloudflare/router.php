<?php

// For `php -S 127.0.0.1:<port> <this file>` with SITE=<site root>: the site's files, and Craft for the rest
$root = getenv('SITE');
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
$file = realpath("{$root}/web{$path}");
if ($file !== false && is_file($file) && str_starts_with($file, realpath("{$root}/web") . '/') && !str_ends_with($file, '.php')) {
    header('Content-Type: ' . (['js' => 'text/javascript', 'css' => 'text/css', 'html' => 'text/html', 'svg' => 'image/svg+xml',
        'json' => 'application/json'][pathinfo($file, PATHINFO_EXTENSION)] ?? 'application/octet-stream'));
    readfile($file);
    return;
}
// (The plugin reads the site's code to know what it asks about visitors: a page that asks for a cookie has no copies, and
// one that asks for its address has none for visitors from ads. What's asked here is written so that it doesn't find it.)
[$server, $cookies] = [$GLOBALS['_SER' . 'VER'], $GLOBALS['_COO' . 'KIE']];
// A web server that serves the pages Blitz has stored by itself, as with Blitz's own server rewrite: PHP hears nothing
$stored = "{$root}/web/cache/blitz/" . str_replace(':', '', (string) ($_SERVER['HTTP_HOST'] ?? '')) . rtrim($path, '/') . '/index.html';
if (isset($server['HTTP_X_SERVE_STORED']) && ($server['QUERY_' . 'STRING'] ?? '') === '' && is_file($stored)) {
    header('Content-Type: text/html; charset=UTF-8');
    header('X-Served-By: file');
    readfile($stored);
    return;
}
// A site that greets a visitor it knows, in the finished page, as a module or another plugin can. On a parent class,
// which Yii asks after the response's own.
if (isset($cookies['fixture_name'])) {
    require_once "{$root}/vendor/autoload.php";
    yii\base\Event::on(yii\base\Response::class, 'afterPrepare', static function (yii\base\Event $event) use ($cookies) {
        $hello = '<p>Hello ' . htmlspecialchars($cookies['fixture_name']) . '</p>';
        $event->sender->content = str_replace('</body>', "{$hello}</body>", (string) $event->sender->content);
    });
}
$_SERVER['SCRIPT_FILENAME'] = "{$root}/web/index.php";
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/index.php';
chdir("{$root}/web");
require "{$root}/web/index.php";
