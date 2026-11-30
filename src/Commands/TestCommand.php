<?php

namespace Jhemmmm\MailRelay\Commands;

use Illuminate\Console\Command;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use Jhemmmm\MailRelay\Cloudflare;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class TestCommand extends Command
{
    protected $signature = 'mail-relay:test {to : Recipient address}';

    protected $description = 'Send a test email through the mail relay Worker';

    public function handle(): int
    {
        $to = $this->argument('to');

        try {
            // build() works before the default mailer is switched, and with legacy flat mail configs.
            Mail::build(['transport' => 'worker'])->raw(
                'This message was sent through the mail relay Worker.',
                fn (Message $message) => $message->to($to)
                    ->from(config('mail.from.address'), config('mail.from.name'))
                    ->subject('Mail relay test'),
            );
        } catch (TransportExceptionInterface|InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Sent to {$to} through ".Cloudflare::url().'.');

        return self::SUCCESS;
    }
}
