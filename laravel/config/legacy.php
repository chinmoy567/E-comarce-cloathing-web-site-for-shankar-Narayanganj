<?php

/*
| Settings for the one-off Supabase -> MySQL data move (spec 23 §5).
| Used only by the legacy:import and legacy:verify Artisan commands.
*/

return [

    // The AES-256-GCM key (32 bytes, base64) the old Node backend used to encrypt Meta
    // access tokens. Only needed while importing meta_pixels; pass it in the environment
    // for that one run and remove it afterwards. Never commit it.
    'meta_token_encryption_key' => env('META_TOKEN_ENCRYPTION_KEY'),

    // storage_objects.bucket is rewritten from the legacy Supabase bucket to a short
    // disk label (spec 23 §5.3), chosen by the row's visibility.
    'bucket_labels' => [
        'PUBLIC' => 'public',
        'PRIVATE' => 'private',
    ],

    // Disk label -> Laravel filesystem disk that holds the files (config/filesystems.php).
    'disks' => [
        'public' => 'public',
        'private' => 'local',
    ],

    // Rows sampled per table by legacy:verify (spec 23 §5.4 step 3).
    'sample_size' => 25,
];
