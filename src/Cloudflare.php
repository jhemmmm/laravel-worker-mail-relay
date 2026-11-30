<?php

namespace Jhemmmm\MailRelay;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

class Cloudflare
{
    public static function request(): PendingRequest
    {
        return Http::withToken(config('mail-relay.cloudflare.token'))
            ->acceptJson()
            ->baseUrl('https://api.cloudflare.com/client/v4/');
    }

    /** Returns null when the call worked, otherwise a message to show. */
    public static function error(Response $response): ?string
    {
        if ($response->json('success') === true) {
            return null;
        }

        $errors = collect($response->json('errors') ?: [])
            ->map(fn ($e) => ($e['code'] ?? '?').': '.($e['message'] ?? ''))
            ->implode(PHP_EOL);

        return $errors ?: "Cloudflare API returned HTTP {$response->status()}.";
    }

    public static function accountId(): string
    {
        if (filled($id = config('mail-relay.cloudflare.account_id'))) {
            return $id;
        }

        $response = self::request()->get('accounts');
        $accounts = self::error($response) ? [] : $response->json('result') ?? [];

        if (count($accounts) === 1) {
            return $accounts[0]['id'];
        }

        $found = collect($accounts)->map(fn ($a) => "{$a['name']} ({$a['id']})")->implode(', ');

        throw new InvalidArgumentException('Set CLOUDFLARE_ACCOUNT_ID.'.($found ? " Accounts found: {$found}." : ''));
    }

    public static function subdomain(string $account): string
    {
        $response = self::request()->get("accounts/{$account}/workers/subdomain");

        if ($error = self::error($response)) {
            throw new InvalidArgumentException($error);
        }

        return $response->json('result.subdomain')
            ?: throw new InvalidArgumentException('This account has no workers.dev subdomain yet. Open Workers & Pages in the Cloudflare dashboard once to create it.');
    }

    public static function url(): string
    {
        if (filled($url = config('mail-relay.url'))) {
            return $url;
        }

        $key = 'mail-relay.url.'.config('mail-relay.worker');

        if (filled($url = Cache::get($key))) {
            return $url;
        }

        $message = 'MAIL_RELAY_URL is not set and the Worker URL could not be looked up. Run php artisan mail-relay:install, or set MAIL_RELAY_URL.';

        if (blank(config('mail-relay.cloudflare.token'))) {
            throw new InvalidArgumentException($message);
        }

        try {
            $url = 'https://'.config('mail-relay.worker').'.'.self::subdomain(self::accountId()).'.workers.dev';
        } catch (InvalidArgumentException $e) {
            throw new InvalidArgumentException("{$message} {$e->getMessage()}", 0, $e);
        }

        Cache::forever($key, $url);

        return $url;
    }
}
