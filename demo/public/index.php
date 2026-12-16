<?php

use Illuminate\Http\Request;

if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    exit;
}

$app = require __DIR__.'/../bootstrap.php';
$app->handleRequest(Request::capture());
