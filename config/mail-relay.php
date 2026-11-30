<?php

use Illuminate\Support\Str;

$port = (int) (env('MAIL_PORT') ?: 587);

// Worker names are at most 63 characters, so the slug is cut to leave room for the suffix.
$name = Str::slug(str_replace('.', '-', parse_url((string) config('app.url'), PHP_URL_HOST) ?: (string) config('app.name'))) ?: 'app';
$worker = rtrim(substr($name, 0, 52), '-').'-mail-relay';

return [

    // Optional. Looked up from Cloudflare when empty. Set it if the Worker is behind a custom domain.
    'url' => env('MAIL_RELAY_URL'),

    // Shared HMAC secret, at least 32 characters. Derived from APP_KEY when not set, so after
    // rotating APP_KEY run mail-relay:install again to give the Worker the new value.
    'secret' => env('MAIL_RELAY_SECRET') ?: (config('app.key') ? hash_hmac('sha256', 'mail-relay', (string) config('app.key')) : null),

    // Seconds the app waits for the Worker to finish the SMTP conversation.
    'timeout' => (int) env('MAIL_RELAY_TIMEOUT', 30),

    // Worker script name. Defaults to the APP_URL host, e.g. example-com-mail-relay.
    'worker' => env('MAIL_RELAY_WORKER') ?: $worker,

    'cloudflare' => [
        'token' => env('CLOUDFLARE_API_TOKEN'),
        // Optional when the token can see exactly one account.
        'account_id' => env('CLOUDFLARE_ACCOUNT_ID'),
    ],

    // The SMTP login the Worker uses. Only read by mail-relay:install.
    'smtp' => [
        'host' => env('MAIL_HOST'),
        'port' => $port,
        // "on" = implicit TLS, "starttls" = upgrade after connecting. Plain text is never allowed.
        'tls' => env('MAIL_RELAY_TLS') ?: (in_array($port, [465, 2465], true) ? 'on' : 'starttls'),
        'username' => env('MAIL_USERNAME'),
        'password' => env('MAIL_PASSWORD'),
        'ehlo' => env('MAIL_EHLO_DOMAIN') ?: (parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost'),
    ],

];
