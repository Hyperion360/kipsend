<?php // app/src/Ops/Notifier.php
namespace App\Ops;
use App\Mail\{MessageBuilder, Sendmail};

/**
 * Two independent ways to reach the operator, so one being down never hides a
 * problem: an email through the local sendmail, and a plain-text HTTP POST
 * (the shape ntfy-style endpoints take). Each is tried on its own; a failure in
 * one is recorded and never stops the other. Callers pass only text they have
 * already kept free of API keys and message bodies.
 */
final class Notifier
{
    public const HTTP_TIMEOUT = 5;

    /** @var \Closure(string, string, array<string,string>, int): int */
    private \Closure $http;

    /**
     * @param ?callable $http (url, body, headers, timeoutSeconds) => HTTP status; null uses a real POST
     * @param ?callable $clock () => unix time
     */
    public function __construct(
        private Sendmail $sendmail,
        private string $email,
        private string $from,
        private string $webhookUrl,
        ?callable $http = null,
        private ?\Closure $clock = null,
    ) {
        $this->http = $http !== null ? \Closure::fromCallable($http) : self::realPost(...);
    }

    /**
     * Sends to every configured channel.
     *
     * @return array{email:?bool,webhook:?bool,errors:list<string>} true sent, false failed, null not configured
     */
    public function send(string $subject, string $body): array
    {
        $r = $this->email($subject, $body);
        $r['webhook'] = $this->webhook($subject, $body, $r['errors']);
        return $r;
    }

    /** The email channel alone (the daily digest). */
    public function email(string $subject, string $body): array
    {
        $errors = [];
        $sent = null;
        if ($this->email !== '' && $this->from !== '') {
            try {
                $domain = substr($this->from, strrpos($this->from, '@') + 1);
                $raw = MessageBuilder::build([
                    'from_email' => $this->from, 'from_name' => 'Kipsend alerts', 'to' => $this->email,
                    'subject' => '[Kipsend] ' . $subject, 'text' => $body, 'html' => null, 'reply_to' => null, 'headers' => [],
                    'message_id' => 'alert-' . bin2hex(random_bytes(8)) . '@' . $domain,
                    'date' => ($this->clock ?? time(...))(),
                    'feedback_id' => MessageBuilder::feedbackId('ops', $domain),
                ]);
                $this->sendmail->deliver($this->from, [$this->email], $raw);
                $sent = true;
            } catch (\Throwable $e) {
                $sent = false;
                $errors[] = 'email: ' . $e->getMessage();
            }
        }
        return ['email' => $sent, 'webhook' => null, 'errors' => $errors];
    }

    /** @param list<string> $errors */
    private function webhook(string $subject, string $body, array &$errors): ?bool
    {
        if ($this->webhookUrl === '') return null;
        try {
            // Title is ASCII-only: header values must stay on one line.
            $title = preg_replace('/[^\x20-\x7e]/', '?', '[Kipsend] ' . $subject);
            $status = ($this->http)($this->webhookUrl, $body, ['Content-Type' => 'text/plain; charset=utf-8', 'Title' => $title], self::HTTP_TIMEOUT);
            if ($status < 200 || $status > 299) throw new \RuntimeException("HTTP $status");
            return true;
        } catch (\Throwable $e) {
            $errors[] = 'webhook: ' . $e->getMessage();
            return false;
        }
    }

    /** True when at least one channel got the message out. */
    public static function delivered(array $result): bool
    {
        return $result['email'] === true || $result['webhook'] === true;
    }

    /** @param array<string,string> $headers */
    private static function realPost(string $url, string $body, array $headers, int $timeout): int
    {
        $lines = [];
        foreach ($headers as $k => $v) $lines[] = "$k: $v";
        $ctx = stream_context_create(['http' => [
            'method' => 'POST', 'header' => implode("\r\n", $lines), 'content' => $body,
            'timeout' => $timeout, 'ignore_errors' => true, 'follow_location' => 0,
        ]]);
        $res = @file_get_contents($url, false, $ctx);
        $status = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m) === 1) $status = (int) $m[1];
        }
        if ($res === false && $status === 0) throw new \RuntimeException('no response');
        return $status;
    }
}
