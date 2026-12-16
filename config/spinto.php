<?php

return [
    'path' => env('SPINTO_PATH', 'spinto'),
    'runtime' => env('SPINTO_RUNTIME', 'v2'),
    'middleware' => ['web'],
    'show_payloads' => (bool) env('SPINTO_SHOW_PAYLOADS', false),
    'show_errors' => (bool) env('SPINTO_SHOW_ERRORS', false),
    'show_queues' => (bool) env('SPINTO_SHOW_QUEUES', false),
    'expectations' => [],
    'redact_keys' => [],
    'poll_seconds' => 10,
];
