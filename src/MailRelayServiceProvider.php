<?php

namespace Jhemmmm\MailRelay;

use Illuminate\Support\Facades\Mail;
use Illuminate\Support\ServiceProvider;

class MailRelayServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/mail-relay.php', 'mail-relay');

        // Lets modern mail configs use MAIL_MAILER=worker without editing config/mail.php.
        if ($this->app['config']->get('mail.mailers.worker') === null) {
            $this->app['config']->set('mail.mailers.worker', ['transport' => 'worker']);
        }
    }

    public function boot(): void
    {
        $this->publishes([__DIR__.'/../config/mail-relay.php' => config_path('mail-relay.php')], 'mail-relay-config');

        Mail::extend('worker', fn () => new WorkerTransport(
            Cloudflare::url(),
            config('mail-relay.secret'),
            (int) config('mail-relay.timeout'),
        ));

        if ($this->app->runningInConsole()) {
            $this->commands([Commands\InstallCommand::class, Commands\TestCommand::class]);
        }
    }
}
