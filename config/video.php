<?php

return [
    // A relay forwards to a hub. Only a hub accepts imports and worker requests.
    'mode' => env('VIDEO_MODE', 'hub'),
    'hub_url' => env('VIDEO_HUB_URL', 'https://vsg.playground.computer'),
    'relay_token' => env('VIDEO_RELAY_TOKEN'),
    'cost_per_second_micro_usd' => 50000,
    'max_upload_kb' => 524288,
    'bucket_folder' => env('AWS_BUCKET_FOLDER'),
    'cloudfront_url' => env('CLOUDFRONT_URL'),
    'engines_file' => base_path('comfyui/engines.json'),
];
