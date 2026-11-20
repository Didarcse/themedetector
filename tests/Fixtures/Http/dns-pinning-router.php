<?php

declare(strict_types=1);

$hitLog = getenv('DNSPIN_HIT_LOG');

$serverPort = is_string($_SERVER['SERVER_PORT'] ?? null) ? $_SERVER['SERVER_PORT'] : '';
$requestUri = is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/';

if (is_string($hitLog) && $hitLog !== '') {
    file_put_contents($hitLog, $requestUri . "\n", FILE_APPEND);
}

$path = parse_url($requestUri, PHP_URL_PATH) ?? '/';

if ($path === '/redirect-pinned') {
    header('Location: http://second-pinned.invalid:' . $serverPort . '/host', true, 302);

    exit;
}

if ($path === '/redirect-same-host') {
    $host = $_SERVER['HTTP_HOST'] ?? '';
    $locationHost = is_string($host) && $host !== '' ? $host : 'same-pinned.invalid:' . $serverPort;

    header('Location: http://' . $locationHost . '/host', true, 302);

    exit;
}

if ($path === '/redirect-unsafe') {
    header('Location: http://unsafe-pinned.invalid:' . $serverPort . '/secret', true, 302);

    exit;
}

header('Content-Type: text/plain; charset=UTF-8');

if ($path === '/host') {
    $host = $_SERVER['HTTP_HOST'] ?? '';
    echo is_string($host) ? $host : '';

    exit;
}

if ($path === '/secret') {
    echo 'SECRET';

    exit;
}

echo 'OK';
