<?php

/*
| Website identity (01-overview.md §1.0). Read with config('site.*'); never re-type it.
| The canonical origin comes from APP_URL so a staging copy canonicalizes to itself.
*/

return [
    'name' => 'Frabrilike',
    'domain' => 'frabrilike.com',
    'url' => rtrim((string) env('APP_URL', 'https://frabrilike.com'), '/'),
    'email_from_name' => env('MAIL_FROM_NAME', 'Frabrilike'),
    'email_from_address' => env('MAIL_FROM_ADDRESS', 'no-reply@frabrilike.com'),
    'whatsapp_number' => env('WHATSAPP_NUMBER', env('SITE_WHATSAPP_NUMBER')),
];
