<?php

namespace Jhemmmm\MailRelay\Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use Jhemmmm\MailRelay\MailRelayServiceProvider;
use Jhemmmm\MailRelay\WorkerTransport;
use Orchestra\Testbench\TestCase;
use Symfony\Component\Mailer\Exception\TransportException;

class TransportTest extends TestCase
{
    private const SECRET = 'test-secret-that-is-at-least-32-chars';

    private const URL = 'https://my-app-mail-relay.example.workers.dev';

    protected function getPackageProviders($app): array
    {
        return [MailRelayServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('mail.default', 'worker');
        $app['config']->set('mail.from', ['address' => 'app@example.com', 'name' => 'App']);
        $app['config']->set('mail-relay.url', self::URL);
        $app['config']->set('mail-relay.secret', self::SECRET);
    }

    private function send(): void
    {
        Mail::raw('Hello', fn ($message) => $message->to('to@example.com')
            ->cc('cc@example.com')
            ->bcc('bcc@example.com')
            ->subject('Relay subject'));
    }

    public function test_request_is_signed_over_the_exact_body(): void
    {
        Http::fake(['*' => Http::response('250 ok')]);

        $this->send();

        Http::assertSent(function (Request $request) {
            [$expires, $mac] = explode('.', $request->header('X-Signature')[0]);

            return $request->url() === self::URL
                && $request->method() === 'POST'
                && hash_equals(hash_hmac('sha256', "{$expires}.{$request->body()}", self::SECRET), $mac)
                && $expires > time() && $expires <= time() + 300;
        });
    }

    public function test_payload_has_all_envelope_recipients_and_no_bcc_header(): void
    {
        Http::fake(['*' => Http::response('250 ok')]);

        $this->send();

        Http::assertSent(function (Request $request) {
            $payload = json_decode($request->body(), true);
            $raw = base64_decode($payload['raw'], true);

            $this->assertSame('app@example.com', $payload['from']);
            $this->assertSame(['to@example.com', 'cc@example.com', 'bcc@example.com'], $payload['to']);
            $this->assertStringContainsString('Subject: Relay subject', $raw);
            $this->assertStringNotContainsStringIgnoringCase('bcc:', $raw);

            return true;
        });
    }

    public function test_worker_error_becomes_transport_exception(): void
    {
        Http::fake(['*' => Http::response('SMTP auth: 535 5.7.8 Authentication failed', 502)]);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('535 5.7.8');

        $this->send();
    }

    public function test_connection_failure_becomes_transport_exception(): void
    {
        Http::fake(['*' => Http::failedConnection('timed out')]);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Mail relay unreachable');

        $this->send();
    }

    public function test_legacy_flat_mail_config_uses_the_worker_transport(): void
    {
        config(['mail' => ['driver' => 'worker', 'from' => ['address' => 'app@example.com', 'name' => 'App']]]);

        $this->assertInstanceOf(WorkerTransport::class, Mail::mailer()->getSymfonyTransport());
    }

    public function test_invalid_url_or_short_secret_is_rejected(): void
    {
        $this->assertInstanceOf(WorkerTransport::class, new WorkerTransport(self::URL, self::SECRET));

        foreach ([['http://insecure.example.com', self::SECRET], [self::URL, 'too-short'], [null, null]] as [$url, $secret]) {
            try {
                new WorkerTransport($url, $secret);
                $this->fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_explicit_url_wins_without_calling_cloudflare(): void
    {
        Http::fake(['*' => Http::response('250 ok')]);

        $this->send();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === self::URL);
    }

    public function test_cached_url_is_used_without_calling_cloudflare(): void
    {
        config(['mail-relay.url' => null, 'mail-relay.worker' => 'my-app-mail-relay']);
        Cache::forever('mail-relay.url.my-app-mail-relay', self::URL);
        Http::fake(['*' => Http::response('250 ok')]);

        $this->send();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === self::URL);
    }

    public function test_url_is_looked_up_once_and_then_cached(): void
    {
        config([
            'mail-relay.url' => null,
            'mail-relay.worker' => 'my-app-mail-relay',
            'mail-relay.cloudflare.token' => 'cf-token',
            'mail-relay.cloudflare.account_id' => 'acc123',
        ]);
        Http::fake([
            '*/workers/subdomain' => Http::response(['success' => true, 'result' => ['subdomain' => 'example']]),
            '*' => Http::response('250 ok'),
        ]);

        $this->send();
        $this->send();

        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/workers/subdomain'));
        Http::assertSent(fn (Request $request) => $request->url() === self::URL);
    }

    public function test_missing_url_and_token_is_an_error(): void
    {
        config(['mail-relay.url' => null, 'mail-relay.worker' => 'my-app-mail-relay', 'mail-relay.cloudflare.token' => null]);
        Http::fake();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('MAIL_RELAY_URL');

        $this->send();
    }
}
