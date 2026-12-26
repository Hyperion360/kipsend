<?php // app/src/Dns/Records.php
namespace App\Dns;

use App\Mail\MtaSts;
use App\Provider\ProviderConfig;

/**
 * The DNS records an operator must publish for one domain, spelled out. It
 * mirrors the values the checkers expect, so what the page shows is what the
 * checks then look for. Pure: no lookups, no database.
 */
final class Records
{
    /**
     * @param array{name:string,bounce_domain:string} $domain
     * @param list<array{selector:string,public_key:string,status:string}> $keys the domain's dkim_keys rows
     * @param ?string $mtaStsMode the MTA-STS policy mode, null when the feature is off
     * @return list<array{check:string,title:string,host:string,type:string,value:string,note:string,chunks:list<string>}>
     */
    public static function for(array $domain, array $keys, string $serverIp, string $heloName, ?ProviderConfig $provider = null, ?string $mtaStsMode = null): array
    {
        $p = $provider ?? new ProviderConfig();
        $relay = $p->isRelay();
        $acs = $p->name === 'acs';
        $name = strtolower($domain['name']);
        $bounce = strtolower($domain['bounce_domain']);
        $ready = $serverIp !== '' && $heloName !== '';
        $v6 = str_contains($serverIp, ':');
        $out = [];
        $row = fn(string $check, string $title, string $host, string $type, string $value, string $note = ''): array => [
            'check' => $check, 'title' => $title, 'host' => $host, 'type' => $type, 'value' => $value, 'note' => $note,
            // DNS strings stop at 255 characters; hosts that cannot split a long value on their own need the pieces.
            'chunks' => strlen($value) > 255 ? DkimKeys::chunks($value) : [],
        ];

        if ($ready) {
            $out[] = $row('forward_dns', 'Server Address (A)', $heloName, $v6 ? 'AAAA' : 'A', $serverIp, 'The name this server announces must point at its own address.');
            $out[] = $relay
                ? $row('ptr', 'Reverse DNS (PTR)', self::reverseName($serverIp), 'PTR', $acs ? 'Not needed with Azure' : 'Not needed with SES',
                    $acs
                        ? 'Not needed with Azure. Azure sends the mail from its own servers, so this server\'s reverse DNS does not matter.'
                        : 'Not needed with SES. Amazon sends the mail from its own servers, so this server\'s reverse DNS does not matter.')
                : $row('ptr', 'Reverse DNS (PTR)', self::reverseName($serverIp), 'PTR', $heloName . '.', 'Set this at your hosting provider, not in your own DNS zone. It must match the server name above.');
        }

        if ($relay) {
            // Azure and SES sign with their own keys, which kipsend cannot generate. The local OpenDKIM key goes unused.
            $out[] = $acs
                ? $row('dkim', 'DKIM (Azure Domain Verification)', '<selector>._domainkey.' . $name, 'CNAME', '<from the Azure portal>', 'Not needed with Azure for the local OpenDKIM key. Instead, publish the DKIM CNAME records the Azure portal shows for this domain during custom domain verification. kipsend cannot generate them.')
                : $row('dkim', 'DKIM (Easy DKIM)', '<token>._domainkey.' . $name, 'CNAME', '<token>.dkim.amazonses.com', 'Not needed with SES for the local OpenDKIM key. Instead, publish the three Easy DKIM CNAME records SES shows for this domain in its console. kipsend cannot generate them.');
            $keys = [];
        }
        $active = null;
        $pending = null;
        $retired = null;
        foreach ($keys as $k) {
            if ($k['status'] === 'active') $active = $k;
            elseif ($k['status'] === 'pending') $pending = $k;
            elseif ($k['status'] === 'retired') $retired = $k;
        }
        $dkim = fn(string $check, string $title, array $k, string $note) => $row($check, $title, $k['selector'] . '._domainkey.' . $name, 'TXT', DkimKeys::txtValue($k['public_key']), $note);
        if ($active !== null) $out[] = $dkim('dkim', 'DKIM (Current Key)', $active, 'Mail is signed with this key.');
        if ($pending !== null) {
            $out[] = $active === null
                ? $dkim('dkim', 'DKIM (First Key)', $pending, 'Publish this, then activate the key once the check passes.')
                : $dkim('dkim_next', 'DKIM (New Key, Not Signing Yet)', $pending, 'Publish this next to the current record. Do not remove the current one.');
        }
        if ($retired !== null && $active !== null) {
            $out[] = $dkim('', 'DKIM (Old Key)', $retired, 'No longer signs. Leave it published for a few days so mail still in flight can be verified, then delete it.');
        }

        if ($relay) {
            $include = 'include:' . $p->spfInclude();
            $out[] = $row('spf', 'SPF', $name, 'TXT', "v=spf1 $include ~all", 'If this name already has an SPF record, add ' . $include . ' to it instead of creating a second one.');
        } elseif ($ready) {
            $ours = self::spfTerm($serverIp);
            $out[] = $row('spf', 'SPF', $name, 'TXT', "v=spf1 $ours -all", 'If this name already has an SPF record, add ' . $ours . ' to it instead of creating a second one.');
        }
        $out[] = $row('dmarc', 'DMARC', '_dmarc.' . $name, 'TXT', DmarcPolicy::suggest(DmarcPolicy::reportAddress($name, $bounce, $relay)), 'Start in monitor mode (p=none). Move to p=quarantine once the reports look clean. If a parent domain already enforces p=quarantine or p=reject, publish that policy here instead of p=none. A subdomain with no record of its own uses its parent domain\'s record.');
        // RFC 7489 section 7.1: a domain outside the one reported on has to say it takes the reports.
        if (!$relay && !self::isAligned($bounce, $name)) {
            $out[] = $row('', 'DMARC Report Permission', "$name._report._dmarc.$bounce", 'TXT', 'v=DMARC1', "Publish this in the zone of $bounce. Receivers send reports to another domain only if that domain publishes this record.");
        }
        if ($ready) {
            if ($relay) {
                $out[] = $row('bounce_mx', 'Bounce MX', $bounce, 'MX', $acs ? 'Not needed with Azure' : 'Not needed with SES',
                    $acs
                        ? 'Not needed with Azure. Azure owns the bounce address for your verified domain.'
                        : 'Not needed with SES. Bounces return to Amazon, unless you set a custom MAIL FROM domain in SES.');
                $out[] = $row('spf_bounce', 'Bounce SPF', $bounce, 'TXT', $acs ? 'Not needed with Azure' : 'Not needed with SES',
                    $acs
                        ? 'Not needed with Azure. Azure owns the bounce address for your verified domain.'
                        : 'Not needed with SES. Bounces return to Amazon, unless you set a custom MAIL FROM domain in SES.');
                return $out;
            }
            $out[] = $row('bounce_mx', 'Bounce MX', $bounce, 'MX', "10 $heloName.", 'Bounces for this domain are delivered to this server.');
            $out[] = $row('spf_bounce', 'Bounce SPF', $bounce, 'TXT', 'v=spf1 ' . self::spfTerm($serverIp) . ' -all', 'Receivers check SPF on the bounce address, so it needs its own record.');
            if (MtaSts::enabled($mtaStsMode, $p)) {
                $out[] = $row('mta_sts', 'MTA-STS Record', '_mta-sts.' . $bounce, 'TXT', MtaSts::txtValue($mtaStsMode, $heloName), 'Tells senders that a TLS policy exists for bounce mail. The id changes when the policy does, so update this record when the check says so.');
                $out[] = $row('mta_sts', 'MTA-STS Policy Host', 'mta-sts.' . $bounce, $v6 ? 'AAAA' : 'A', $serverIp, 'Senders fetch the policy from this name over HTTPS, so it must point at this server.');
            }
        }
        return $out;
    }

    /** The SPF mechanism that names one address: "ip4:192.0.2.10" or "ip6:2001:db8::1". */
    public static function spfTerm(string $ip): string
    {
        return (str_contains($ip, ':') ? 'ip6:' : 'ip4:') . $ip;
    }

    /** Relaxed SPF alignment: the bounce domain must be the From domain or live under it. */
    public static function isAligned(string $bounce, string $from): bool
    {
        return $bounce === $from || str_ends_with($bounce, '.' . $from);
    }

    /** in-addr.arpa or ip6.arpa name for a PTR lookup. */
    public static function reverseName(string $ip): string
    {
        $bin = @inet_pton($ip);
        if ($bin === false) return $ip;
        if (strlen($bin) === 4) return implode('.', array_reverse(explode('.', $ip))) . '.in-addr.arpa';
        return implode('.', array_reverse(str_split(bin2hex($bin)))) . '.ip6.arpa';
    }
}
