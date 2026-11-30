<?php

namespace Jhemmmm\MailRelay\Tests;

use Jhemmmm\MailRelay\MailRelayServiceProvider;
use Orchestra\Testbench\TestCase;

class ConfigDefaultsTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [MailRelayServiceProvider::class];
    }

    private function load(array $app): array
    {
        config($app);

        return require __DIR__.'/../config/mail-relay.php';
    }

    public function test_secret_is_derived_from_app_key(): void
    {
        $config = $this->load(['app.key' => 'base64:abc']);

        $this->assertSame(hash_hmac('sha256', 'mail-relay', 'base64:abc'), $config['secret']);
        $this->assertSame(64, strlen($config['secret']));
    }

    public function test_secret_is_null_without_app_key(): void
    {
        $this->assertNull($this->load(['app.key' => ''])['secret']);
    }

    public function test_worker_name_comes_from_the_app_url_host(): void
    {
        $this->assertSame('example-com-mail-relay', $this->load(['app.url' => 'https://example.com'])['worker']);
    }

    public function test_long_host_is_cut_to_63_characters(): void
    {
        $host = str_repeat('a', 60).'.example.com';
        $worker = $this->load(['app.url' => "https://{$host}"])['worker'];

        $this->assertLessThanOrEqual(63, strlen($worker));
        $this->assertMatchesRegularExpression('/^[a-z0-9-]+-mail-relay$/', $worker);
        $this->assertStringNotContainsString('--', $worker);
    }

    public function test_worker_name_falls_back_to_the_app_name(): void
    {
        $this->assertSame('my-app-mail-relay', $this->load(['app.url' => null, 'app.name' => 'My App'])['worker']);
    }
}
