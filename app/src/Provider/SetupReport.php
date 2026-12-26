<?php // app/src/Provider/SetupReport.php
namespace App\Provider;

/**
 * Turns the provider settings and what Amazon or Azure have told us into a
 * plain checklist. Pure: give it the config, the provider_status notes and a
 * stuck-message count, and it returns one row per check. Text is plain; the
 * view escapes it.
 */
final class SetupReport
{
    /**
     * @param array<string,array{value:string,updated_at:string}> $status ProviderStore::all()
     * @return list<array{ok:bool,title:string,fix:string}> empty in postfix mode
     */
    public static function build(ProviderConfig $c, array $status, ?int $acceptedStuck, ?int $now = null, ?string $host = null): array
    {
        if (!$c->isRelay()) return [];
        $now ??= time();
        return $c->name === 'acs'
            ? self::acs($c, $status, $acceptedStuck, $now, $host)
            : self::ses($c, $status, $acceptedStuck, $now, $host);
    }

    private static function ses(ProviderConfig $c, array $status, ?int $acceptedStuck, int $now, ?string $host): array
    {
        $out = [];

        $out[] = ['ok' => true, 'title' => 'Amazon SES Sends Your Mail', 'fix' => 'Postfix hands each message to SES, and SES reports what happened.'];

        $topic = trim((string) $c->topicArn);
        if ($topic === '') {
            $out[] = ['ok' => false, 'title' => 'SNS Topic Is Set', 'fix' => 'Set KIPSEND_SES_TOPIC_ARN to the ARN of the SNS topic that receives your SES events, then reload the app.'];
        } else {
            $out[] = ['ok' => true, 'title' => 'SNS Topic Is Set', 'fix' => 'Events are accepted only from ' . $topic . '.'];
            $topicRegion = explode(':', $topic)[3] ?? '';
            $region = trim((string) $c->region);
            if ($region === '') {
                $out[] = ['ok' => false, 'title' => 'Topic Region Matches SES Region', 'fix' => 'Set KIPSEND_SES_REGION to the region you send from, for example us-east-1.'];
            } elseif ($topicRegion === '') {
                $out[] = ['ok' => false, 'title' => 'Topic Region Matches SES Region', 'fix' => 'The topic does not look like an Amazon ARN, so its region cannot be read. Copy the full ARN from the SNS topic page (it starts with arn:aws:sns:).'];
            } elseif ($topicRegion !== $region) {
                $out[] = ['ok' => false, 'title' => 'Topic Region Matches SES Region', 'fix' => "The topic is in $topicRegion but you said $region. SES and SNS must be in the same region."];
            } else {
                $out[] = ['ok' => true, 'title' => 'Topic Region Matches SES Region', 'fix' => "Both are in $region."];
            }
        }

        $sub = $status['subscription']['value'] ?? null;
        if ($sub === 'confirmed') {
            $out[] = ['ok' => true, 'title' => 'Amazon Has Confirmed the Subscription', 'fix' => 'Amazon asked to subscribe and we confirmed it.'];
        } elseif ($sub === 'confirm_failed') {
            $out[] = ['ok' => false, 'title' => 'Amazon Has Confirmed the Subscription', 'fix' => 'Amazon asked to subscribe but we could not confirm it. Check that this server can reach the internet over HTTPS, then delete the subscription in SNS and subscribe again.'];
        } else {
            $where = self::eventsAddress($host, '/events/ses');
            $out[] = ['ok' => false, 'title' => 'Amazon Has Confirmed the Subscription', 'fix' => 'Amazon has not contacted this server yet. In SNS, subscribe ' . $where . ' over HTTPS. If you use Cloudflare, allow the path /events/ses through any bot or challenge rule.'];
        }

        foreach (self::eventsArriving($status, $sub === 'confirmed',
            'Subscribed but no events yet. Check the SES configuration set sends events to this topic, and that it is named "' . $c->configurationSet . '".',
            'No events yet. Finish the subscription step first.', $now) as $row) $out[] = $row;

        foreach (self::lastError($status, 'Amazon') as $row) $out[] = $row;
        foreach (self::stuck($acceptedStuck, 'SES') as $row) $out[] = $row;
        return $out;
    }

    private static function acs(ProviderConfig $c, array $status, ?int $acceptedStuck, int $now, ?string $host): array
    {
        $out = [];

        $out[] = ['ok' => true, 'title' => 'Azure Communication Services Sends Your Mail', 'fix' => 'The REST API takes each message, and Azure Event Grid reports what happened to it.'];

        $endpoint = trim((string) $c->acsEndpoint);
        if ($endpoint === '') {
            $out[] = ['ok' => false, 'title' => 'Endpoint Is Set', 'fix' => 'Set KIPSEND_ACS_ENDPOINT to your resource address, for example https://your-resource.communication.azure.com, then reload the app.'];
        } else {
            $out[] = ['ok' => true, 'title' => 'Endpoint Is Set', 'fix' => 'Sends go to ' . $endpoint . '.'];
        }

        if (trim((string) $c->acsAccessKey) === '') {
            $out[] = ['ok' => false, 'title' => 'Access Key Is Set', 'fix' => "Set KIPSEND_ACS_ACCESS_KEY to a key from your resource's Keys page, then reload the app."];
        } else {
            $out[] = ['ok' => true, 'title' => 'Access Key Is Set', 'fix' => "A key from the resource's Keys page signs every request. It is never shown here."];
        }

        if (strlen((string) $c->acsEventsSecret) < 16) {
            $out[] = ['ok' => false, 'title' => 'Events Secret Is Set', 'fix' => 'Set KIPSEND_ACS_EVENTS_SECRET to a long random string (at least 16 characters). The Event Grid subscription must send the same value in an X-Kipsend-Events-Key header.'];
        } else {
            $out[] = ['ok' => true, 'title' => 'Events Secret Is Set', 'fix' => 'Reports are accepted only with a matching X-Kipsend-Events-Key header. The secret itself is never shown here.'];
        }

        $last = $status['last_event_at']['value'] ?? null;
        $where = self::eventsAddress($host, '/events/acs');
        if ($last === null) {
            $out[] = ['ok' => false, 'title' => 'Event Grid Is Sending Reports', 'fix' => 'Azure has not sent a report yet. In the Azure portal, create an Event Grid system topic subscription on the Communication Services resource for event type EmailDeliveryReportReceived, pointed at ' . $where . ', and add a custom delivery header named X-Kipsend-Events-Key whose value is the string in KIPSEND_ACS_EVENTS_SECRET. Azure validates the endpoint first; the handshake is answered without the header.'];
        } else {
            $out[] = ['ok' => true, 'title' => 'Event Grid Is Sending Reports', 'fix' => 'Reports are arriving.'];
        }

        foreach (self::eventsArriving($status, false, '', 'No events yet. Finish the Event Grid subscription first.', $now) as $row) $out[] = $row;
        foreach (self::lastError($status, 'Azure') as $row) $out[] = $row;
        foreach (self::stuck($acceptedStuck, 'Azure') as $row) $out[] = $row;
        return $out;
    }

    /** Where the provider should post, spelled out when the request's host name is safe to repeat. */
    private static function eventsAddress(?string $host, string $path): string
    {
        return $host !== null && preg_match('/^[A-Za-z0-9.-]+(:\d+)?$/D', $host) === 1
            ? 'https://' . $host . $path
            : 'the address of this site followed by ' . $path . ', starting with https://';
    }

    /** @return list<array{ok:bool,title:string,fix:string}> */
    private static function eventsArriving(array $status, bool $subscribed, string $subscribedFix, string $noneFix, int $now): array
    {
        $last = $status['last_event_at']['value'] ?? null;
        if ($last !== null) {
            return [['ok' => true, 'title' => 'Events Are Arriving', 'fix' => 'The last event came ' . self::ago($last, $now) . ' (' . $last . ' UTC).']];
        }
        if ($subscribed) {
            return [['ok' => false, 'title' => 'Events Are Arriving', 'fix' => $subscribedFix]];
        }
        return [['ok' => false, 'title' => 'Events Are Arriving', 'fix' => $noneFix]];
    }

    /** @return list<array{ok:bool,title:string,fix:string}> */
    private static function lastError(array $status, string $who): array
    {
        if (!isset($status['last_error'])) return [];
        $err = $status['last_error'];
        $last = $status['last_event_at']['value'] ?? null;
        $text = $err['value'] . ' (' . $err['updated_at'] . ' UTC)';
        // A good event that arrived after the error means the problem has since cleared.
        $resolved = $last !== null && $err['updated_at'] <= $last;
        return [$resolved
            ? ['ok' => true, 'title' => 'Last Error from ' . $who, 'fix' => 'Earlier error, since resolved: ' . $text]
            : ['ok' => false, 'title' => 'Last Error from ' . $who, 'fix' => $text]];
    }

    /** @return list<array{ok:bool,title:string,fix:string}> */
    private static function stuck(?int $acceptedStuck, string $who): array
    {
        if ($acceptedStuck === null) return [];
        return [$acceptedStuck > 0
            ? ['ok' => false, 'title' => 'No Messages Are Stuck', 'fix' => $acceptedStuck . ($acceptedStuck === 1 ? ' message was' : ' messages were') . ' accepted by ' . $who . ' over an hour ago and have no outcome. Events are probably not arriving.']
            : ['ok' => true, 'title' => 'No Messages Are Stuck', 'fix' => 'Every message ' . $who . ' accepted has an outcome, or is less than an hour old.']];
    }

    private static function ago(string $utc, int $now): string
    {
        $t = strtotime($utc . ' UTC');
        if ($t === false) return 'at an unknown time';
        $s = max(0, $now - $t);
        if ($s < 60) return 'less than a minute ago';
        if ($s < 3600) { $m = intdiv($s, 60); return $m . ($m === 1 ? ' minute' : ' minutes') . ' ago'; }
        if ($s < 86400) { $h = intdiv($s, 3600); return $h . ($h === 1 ? ' hour' : ' hours') . ' ago'; }
        $d = intdiv($s, 86400);
        return $d . ($d === 1 ? ' day' : ' days') . ' ago';
    }
}
