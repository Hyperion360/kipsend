<?php // app/src/Provider/SetupReport.php
namespace App\Provider;

/**
 * Turns the provider settings and what Amazon has told us into a plain checklist.
 * Pure: give it the config, the provider_status notes and a stuck-message count,
 * and it returns one row per check. Text is plain; the view escapes it.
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
            $where = $host !== null && preg_match('/^[A-Za-z0-9.-]+(:\d+)?$/D', $host) === 1
                ? 'https://' . $host . '/events/ses'
                : 'the address of this site followed by /events/ses, starting with https://';
            $out[] = ['ok' => false, 'title' => 'Amazon Has Confirmed the Subscription', 'fix' => 'Amazon has not contacted this server yet. In SNS, subscribe ' . $where . ' over HTTPS. If you use Cloudflare, allow the path /events/ses through any bot or challenge rule.'];
        }

        $last = $status['last_event_at']['value'] ?? null;
        if ($last !== null) {
            $out[] = ['ok' => true, 'title' => 'Events Are Arriving', 'fix' => 'The last event came ' . self::ago($last, $now) . ' (' . $last . ' UTC).'];
        } elseif ($sub === 'confirmed') {
            $out[] = ['ok' => false, 'title' => 'Events Are Arriving', 'fix' => 'Subscribed but no events yet. Check the SES configuration set sends events to this topic, and that it is named "' . $c->configurationSet . '".'];
        } else {
            $out[] = ['ok' => false, 'title' => 'Events Are Arriving', 'fix' => 'No events yet. Finish the subscription step first.'];
        }

        if (isset($status['last_error'])) {
            $err = $status['last_error'];
            $text = $err['value'] . ' (' . $err['updated_at'] . ' UTC)';
            // A good event that arrived after the error means the problem has since cleared.
            $resolved = $last !== null && $err['updated_at'] <= $last;
            $out[] = $resolved
                ? ['ok' => true, 'title' => 'Last Error from Amazon', 'fix' => 'Earlier error, since resolved: ' . $text]
                : ['ok' => false, 'title' => 'Last Error from Amazon', 'fix' => $text];
        }

        if ($acceptedStuck !== null) {
            $out[] = $acceptedStuck > 0
                ? ['ok' => false, 'title' => 'No Messages Are Stuck', 'fix' => $acceptedStuck . ($acceptedStuck === 1 ? ' message was' : ' messages were') . ' accepted by SES over an hour ago and have no outcome. Events are probably not arriving.']
                : ['ok' => true, 'title' => 'No Messages Are Stuck', 'fix' => 'Every message SES accepted has an outcome, or is less than an hour old.'];
        }
        return $out;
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
