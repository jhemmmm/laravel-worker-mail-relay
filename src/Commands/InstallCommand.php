<?php

namespace Jhemmmm\MailRelay\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Jhemmmm\MailRelay\Cloudflare;

class InstallCommand extends Command
{
    protected $signature = 'mail-relay:install';

    protected $description = 'Upload the mail relay Worker to Cloudflare';

    public const COMPATIBILITY_DATE = '2026-11-01';

    public function handle(): int
    {
        $config = config('mail-relay');
        $smtp = $config['smtp'];
        $worker = (string) $config['worker'];
        $port = (int) $smtp['port'];

        $error = match (true) {
            blank($config['cloudflare']['token']) => 'CLOUDFLARE_API_TOKEN is not set.',
            ! preg_match('/^[a-z0-9-]{1,63}$/', $worker) => 'MAIL_RELAY_WORKER must be 1-63 lowercase letters, digits or dashes.',
            strlen((string) $config['secret']) < 32 => 'MAIL_RELAY_SECRET must be at least 32 characters (set APP_KEY, or use openssl rand -hex 32).',
            blank($smtp['host']) => 'MAIL_HOST is not set.',
            blank($smtp['username']) || blank($smtp['password']) => 'MAIL_USERNAME and MAIL_PASSWORD must be set.',
            $port === 25 => 'MAIL_PORT 25 is blocked on Workers; use your provider\'s 465 or 587 port.',
            $port < 1 || $port > 65535 => 'MAIL_PORT must be between 1 and 65535.',
            ! in_array($smtp['tls'], ['on', 'starttls'], true) => 'MAIL_RELAY_TLS must be "on" (implicit TLS) or "starttls".',
            ! preg_match('/^[A-Za-z0-9.-]+$/', (string) $smtp['ehlo']) => 'MAIL_EHLO_DOMAIN must be a hostname.',
            default => null,
        };

        if ($error) {
            $this->error($error);

            return self::FAILURE;
        }

        // Look these up first so nothing is uploaded if the URL can't be built.
        try {
            $account = Cloudflare::accountId();
            $subdomain = Cloudflare::subdomain($account);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $metadata = [
            'main_module' => 'relay.js',
            'compatibility_date' => self::COMPATIBILITY_DATE,
            // Every install sends the full set, so changed .env values always reach the Worker.
            'bindings' => [
                ['type' => 'plain_text', 'name' => 'SMTP_HOST', 'text' => (string) $smtp['host']],
                ['type' => 'plain_text', 'name' => 'SMTP_PORT', 'text' => (string) $port],
                ['type' => 'plain_text', 'name' => 'SMTP_TLS', 'text' => $smtp['tls']],
                ['type' => 'plain_text', 'name' => 'EHLO_HOST', 'text' => (string) $smtp['ehlo']],
                ['type' => 'secret_text', 'name' => 'SMTP_USERNAME', 'text' => (string) $smtp['username']],
                ['type' => 'secret_text', 'name' => 'SMTP_PASSWORD', 'text' => (string) $smtp['password']],
                ['type' => 'secret_text', 'name' => 'RELAY_SECRET', 'text' => (string) $config['secret']],
            ],
        ];

        $module = ['Content-Type' => 'application/javascript+module'];
        $dir = __DIR__.'/../../worker/';
        $scripts = "accounts/{$account}/workers/scripts/{$worker}";

        $upload = Cloudflare::request()
            ->attach('metadata', json_encode($metadata, JSON_THROW_ON_ERROR), null, ['Content-Type' => 'application/json'])
            ->attach('relay.js', file_get_contents($dir.'relay.js'), 'relay.js', $module)
            ->attach('handler.js', file_get_contents($dir.'handler.js'), 'handler.js', $module)
            ->put($scripts);

        $error = Cloudflare::error($upload)
            ?? Cloudflare::error(Cloudflare::request()->post("{$scripts}/subdomain", ['enabled' => true]));

        if ($error) {
            $this->error($error);

            return self::FAILURE;
        }

        $url = "https://{$worker}.{$subdomain}.workers.dev";
        Cache::forever("mail-relay.url.{$worker}", $url);

        $this->info("Installed Worker {$worker}.");
        $this->line("URL: {$url}");
        $this->line('Next: set MAIL_MAILER=worker (MAIL_DRIVER=worker for a legacy mail config), reload the config, then run php artisan mail-relay:test you@example.com');
        $this->line('MAIL_RELAY_URL is only needed for a custom domain.');

        return self::SUCCESS;
    }
}
