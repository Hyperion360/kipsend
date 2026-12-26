<?php // app/src/Provider/Acs/AcsPayload.php
namespace App\Provider\Acs;

/**
 * Turns the MessageBuilder input (already validated and header-guarded there)
 * into the ACS REST body. Pure: no IO, no clocks.
 */
final class AcsPayload
{
    /** @param array<string,mixed> $m the MessageBuilder input
     *  @return array<string,mixed> the REST request body */
    public static function fromInput(array $m): array
    {
        // Extras are app-chosen headers; SES-specific ones have no meaning on Azure.
        $extra = [];
        foreach (($m['extra'] ?? []) as $name => $value) {
            if (!is_string($name) || str_starts_with($name, 'X-SES-')) continue;
            $extra[$name] = $value;
        }
        $headers = [];
        foreach (is_array($m['headers'] ?? null) ? $m['headers'] : [] as $name => $value) {
            $headers[\App\Mail\MessageBuilder::canonical((string) $name)] = $value;
        }
        foreach ($extra as $name => $value) {
            $headers[$name] = $value;
        }
        if (is_array($m['unsubscribe'] ?? null) && isset($m['unsubscribe']['url'])) {
            $mailto = $m['unsubscribe']['mailto'] ?? null;
            $headers['List-Unsubscribe'] = '<' . $m['unsubscribe']['url'] . '>' . ($mailto === null ? '' : ', <mailto:' . $mailto . '>');
            $headers['List-Unsubscribe-Post'] = 'List-Unsubscribe=One-Click';
        }
        if (isset($m['feedback_id']) && is_string($m['feedback_id']) && $m['feedback_id'] !== '') {
            $headers['Feedback-ID'] = $m['feedback_id'];
        }
        // An empty PHP array would encode as [], but ACS wants a JSON object here.
        $headers = $headers === [] ? (object) [] : $headers;

        $content = ['subject' => (string) $m['subject']];
        if (isset($m['text']) && is_string($m['text']) && $m['text'] !== '') $content['plainText'] = $m['text'];
        if (isset($m['html']) && is_string($m['html']) && $m['html'] !== '') $content['html'] = $m['html'];

        $body = [
            'senderAddress' => (string) $m['from_email'],
            'content' => $content,
            'recipients' => ['to' => [['address' => (string) $m['to']]]],
            'headers' => $headers,
            'userEngagementTrackingDisabled' => true,
        ];
        if (isset($m['reply_to']) && is_string($m['reply_to']) && $m['reply_to'] !== '') {
            $body['replyTo'] = [['address' => $m['reply_to']]];
        }
        foreach ($m['attachments'] ?? [] as $a) {
            $body['attachments'][] = ['name' => $a['filename'], 'contentType' => $a['content_type'], 'contentInBase64' => base64_encode($a['content'])];
        }
        return $body;
    }
}
