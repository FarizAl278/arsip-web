<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Synology DSM File Station REST API Configuration
    |--------------------------------------------------------------------------
    |
    | Digunakan untuk integrasi storage dokumen/arsip langsung ke Synology NAS
    | SDM IPB via File Station REST API.
    |
    */

    'url'          => rtrim(env('SYNOLOGY_NAS_URL', 'https://nas-sdm.ipb.ac.id:5001'), '/'),
    'username'     => env('SYNOLOGY_NAS_USERNAME'),
    'password'     => env('SYNOLOGY_NAS_PASSWORD'),
    'root_folder'  => '/' . trim(env('SYNOLOGY_NAS_ROOT_FOLDER', '/DSDM'), '/'),
    'ssl_verify'   => (bool) env('SYNOLOGY_NAS_SSL_VERIFY', false),
    'session_name' => env('SYNOLOGY_NAS_SESSION_NAME', 'FileStation'),
    'timeout'      => (int) env('SYNOLOGY_NAS_TIMEOUT', 30),

    /*
    | Cache duration for DSM session ID (_sid) in minutes
    */
    'session_cache_ttl' => 60,
];
