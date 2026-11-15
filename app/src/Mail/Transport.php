<?php // app/src/Mail/Transport.php
namespace App\Mail;

/** How one finished message leaves this install. */
interface Transport
{
    /**
     * @param list<string> $recipients
     * @param array<string,mixed> $meta provider-specific extras: 'input' (the MessageBuilder input) and 'operation_id'
     * @return string|null the provider's own id for the message, when it returns one
     * @throws \RuntimeException when the message was not handed off
     */
    public function deliver(string $envelopeFrom, array $recipients, string $raw, array $meta = []): ?string;
}
