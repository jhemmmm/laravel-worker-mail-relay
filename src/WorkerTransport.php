<?php

namespace Jhemmmm\MailRelay;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;

class WorkerTransport extends AbstractTransport
{
    public function __construct(
        private ?string $url,
        #[\SensitiveParameter] private ?string $secret,
        private int $timeout = 30,
    ) {
        if (! str_starts_with((string) $url, 'https://')) {
            throw new InvalidArgumentException('The mail relay URL must be an https:// URL.');
        }

        if (strlen((string) $secret) < 32) {
            throw new InvalidArgumentException('MAIL_RELAY_SECRET must be at least 32 characters.');
        }

        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        $envelope = $message->getEnvelope();

        // The envelope has to, cc and bcc; the message headers have no Bcc. raw is base64 so 8bit bodies survive JSON.
        $body = json_encode([
            'from' => $envelope->getSender()->getEncodedAddress(),
            'to' => array_map(fn (Address $address) => $address->getEncodedAddress(), $envelope->getRecipients()),
            'raw' => base64_encode($message->toString()),
        ], JSON_THROW_ON_ERROR);

        $expires = time() + 300;

        try {
            $response = Http::timeout($this->timeout)
                ->withHeaders(['X-Signature' => $expires.'.'.hash_hmac('sha256', "{$expires}.{$body}", $this->secret)])
                ->withBody($body, 'application/json')
                ->post($this->url);
        } catch (ConnectionException $e) {
            throw new TransportException('Mail relay unreachable: '.$e->getMessage(), 0, $e);
        }

        if (! $response->successful()) {
            throw new TransportException("Mail relay failed ({$response->status()}): ".trim($response->body()));
        }
    }

    public function __toString(): string
    {
        return 'worker';
    }
}
