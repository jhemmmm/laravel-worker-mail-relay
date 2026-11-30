<?php

namespace Jhemmmm\MailRelay\Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Jhemmmm\MailRelay\Commands\InstallCommand;
use Jhemmmm\MailRelay\MailRelayServiceProvider;
use Orchestra\Testbench\TestCase;

class InstallCommandTest extends TestCase
{
    private const SECRET = 'test-secret-that-is-at-least-32-chars';

    private const API = 'https://api.cloudflare.com/client/v4/accounts/acc123/workers/';

    protected function getPackageProviders($app): array
    {
        return [MailRelayServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('mail.from', ['address' => 'app@example.com', 'name' => 'App']);
        $app['config']->set('mail-relay', array_replace_recursive($app['config']['mail-relay'], [
            'url' => 'https://my-app-mail-relay.example.workers.dev',
            'secret' => self::SECRET,
            'worker' => 'my-app-mail-relay',
            'cloudflare' => ['token' => 'cf-token', 'account_id' => 'acc123'],
            'smtp' => [
                'host' => 'smtp.example.com',
                'port' => 465,
                'tls' => 'on',
                'username' => 'user@example.com',
                'password' => 'smtp-password',
                'ehlo' => 'app.example.com',
            ],
        ]));
    }

    private function fakeCloudflare(array $upload = ['success' => true, 'result' => []]): void
    {
        Http::fake([
            self::API.'subdomain' => Http::response(['success' => true, 'result' => ['subdomain' => 'example']]),
            self::API.'scripts/my-app-mail-relay' => Http::response($upload, $upload['success'] ? 200 : 400),
            self::API.'scripts/my-app-mail-relay/subdomain' => Http::response(['success' => true, 'result' => ['enabled' => true]]),
        ]);
    }

    public function test_install_uploads_the_worker_and_prints_the_url(): void
    {
        $this->fakeCloudflare();

        $this->artisan('mail-relay:install')
            ->expectsOutputToContain('URL: https://my-app-mail-relay.example.workers.dev')
            ->expectsOutputToContain('MAIL_MAILER=worker')
            ->assertSuccessful();

        $this->assertSame('https://my-app-mail-relay.example.workers.dev', Cache::get('mail-relay.url.my-app-mail-relay'));

        Http::assertSent(function (Request $request) {
            if ($request->method() !== 'PUT') {
                return false;
            }

            $parts = collect($request->data())->keyBy('name');
            $metadata = json_decode($parts['metadata']['contents'], true);

            $this->assertSame(self::API.'scripts/my-app-mail-relay', $request->url());
            $this->assertSame('Bearer cf-token', $request->header('Authorization')[0]);
            $this->assertTrue($request->isMultipart());
            $this->assertSame('relay.js', $metadata['main_module']);
            $this->assertSame(InstallCommand::COMPATIBILITY_DATE, $metadata['compatibility_date']);
            $this->assertSame([
                ['type' => 'plain_text', 'name' => 'SMTP_HOST', 'text' => 'smtp.example.com'],
                ['type' => 'plain_text', 'name' => 'SMTP_PORT', 'text' => '465'],
                ['type' => 'plain_text', 'name' => 'SMTP_TLS', 'text' => 'on'],
                ['type' => 'plain_text', 'name' => 'EHLO_HOST', 'text' => 'app.example.com'],
                ['type' => 'secret_text', 'name' => 'SMTP_USERNAME', 'text' => 'user@example.com'],
                ['type' => 'secret_text', 'name' => 'SMTP_PASSWORD', 'text' => 'smtp-password'],
                ['type' => 'secret_text', 'name' => 'RELAY_SECRET', 'text' => self::SECRET],
            ], $metadata['bindings']);
            $this->assertSame('application/json', $parts['metadata']['headers']['Content-Type']);

            foreach (['relay.js', 'handler.js'] as $module) {
                $this->assertSame($module, $parts[$module]['filename']);
                $this->assertSame('application/javascript+module', $parts[$module]['headers']['Content-Type']);
                $this->assertSame(file_get_contents(__DIR__.'/../worker/'.$module), $parts[$module]['contents']);
            }

            // The wire format, not just Laravel's recorded parts.
            $this->assertStringContainsString("Content-Type: application/javascript+module\r\nContent-Disposition: form-data; name=\"relay.js\"; filename=\"relay.js\"\r\n", $request->body());
            $this->assertStringContainsString("Content-Type: application/json\r\nContent-Disposition: form-data; name=\"metadata\"\r\n", $request->body());

            return true;
        });

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === self::API.'scripts/my-app-mail-relay/subdomain'
            && $request->data() === ['enabled' => true]);
    }

    public function test_cloudflare_error_stops_the_install(): void
    {
        $this->fakeCloudflare(['success' => false, 'errors' => [['code' => 10000, 'message' => 'Authentication error']]]);

        $this->artisan('mail-relay:install')
            ->expectsOutputToContain('10000: Authentication error')
            ->assertFailed();

        Http::assertSentCount(2);
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
    }

    public function test_missing_subdomain_is_explained(): void
    {
        Http::fake([self::API.'subdomain' => Http::response(['success' => true, 'result' => ['subdomain' => null]])]);

        $this->artisan('mail-relay:install')
            ->expectsOutputToContain('Open Workers & Pages')
            ->assertFailed();

        Http::assertSentCount(1);
    }

    public function test_single_account_is_detected(): void
    {
        config(['mail-relay.cloudflare.account_id' => null]);
        Http::fake([
            'https://api.cloudflare.com/client/v4/accounts' => Http::response(['success' => true, 'result' => [['id' => 'acc123', 'name' => 'Main']]]),
            self::API.'subdomain' => Http::response(['success' => true, 'result' => ['subdomain' => 'example']]),
            self::API.'scripts/my-app-mail-relay*' => Http::response(['success' => true, 'result' => []]),
        ]);

        $this->artisan('mail-relay:install')->assertSuccessful();

        Http::assertSent(fn (Request $request) => $request->method() === 'PUT' && $request->url() === self::API.'scripts/my-app-mail-relay');
    }

    public function test_several_accounts_are_listed_and_nothing_is_uploaded(): void
    {
        config(['mail-relay.cloudflare.account_id' => null]);
        Http::fake(['*' => Http::response(['success' => true, 'result' => [
            ['id' => 'acc111', 'name' => 'One'],
            ['id' => 'acc222', 'name' => 'Two'],
        ]])]);

        $this->artisan('mail-relay:install')
            ->expectsOutputToContain('One (acc111), Two (acc222)')
            ->assertFailed();

        Http::assertSentCount(1);
    }

    public function test_forbidden_or_empty_account_list_asks_for_the_account_id(): void
    {
        config(['mail-relay.cloudflare.account_id' => null]);

        Http::fake(['*' => Http::response(['success' => false, 'errors' => [['code' => 9109, 'message' => 'Forbidden']]], 403)]);
        $this->artisan('mail-relay:install')->expectsOutputToContain('CLOUDFLARE_ACCOUNT_ID')->assertFailed();

        Http::fake(['*' => Http::response(['success' => true, 'result' => []])]);
        $this->artisan('mail-relay:install')->expectsOutputToContain('CLOUDFLARE_ACCOUNT_ID')->assertFailed();
    }

    public function test_invalid_config_is_refused_before_any_api_call(): void
    {
        Http::fake();

        config(['mail-relay.smtp.port' => 25]);
        $this->artisan('mail-relay:install')->expectsOutputToContain('blocked on Workers')->assertFailed();

        config(['mail-relay.smtp.port' => 587, 'mail-relay.smtp.tls' => 'off']);
        $this->artisan('mail-relay:install')->expectsOutputToContain('MAIL_RELAY_TLS')->assertFailed();

        config(['mail-relay.smtp.tls' => 'starttls', 'mail-relay.cloudflare.token' => null]);
        $this->artisan('mail-relay:install')->expectsOutputToContain('CLOUDFLARE_API_TOKEN')->assertFailed();

        Http::assertNothingSent();
    }

    public function test_test_command_sends_to_the_recipient(): void
    {
        Http::fake(['*' => Http::response('250 ok')]);

        $this->artisan('mail-relay:test', ['to' => 'me@example.com'])
            ->expectsOutputToContain('Sent to me@example.com through https://my-app-mail-relay.example.workers.dev.')
            ->assertSuccessful();

        Http::assertSent(fn (Request $request) => json_decode($request->body(), true)['to'] === ['me@example.com']);
    }

    public function test_test_command_reports_worker_errors(): void
    {
        Http::fake(['*' => Http::response('SMTP auth: 535 5.7.8 Authentication failed', 502)]);

        $this->artisan('mail-relay:test', ['to' => 'me@example.com'])
            ->expectsOutputToContain('535 5.7.8')
            ->assertFailed();
    }
}
