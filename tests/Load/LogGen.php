<?php // tests/Load/LogGen.php
namespace App\Tests\Load;

/**
 * Writes a synthetic Postfix mail.log in the shapes of tests/fixtures/postfix-mail.log
 * (classic and ISO timestamps; sent, deferred, bounced and expired outcomes; a little
 * unrelated noise). Every message points at a row Seed::pid($i) / Seed::rcpt($i) describe.
 */
final class LogGen
{
    /**
     * @return array{lines:int,messages:int,bytes:int} written to $path, ending on a message boundary
     */
    public static function write(string $path, int $targetLines): array
    {
        $h = fopen($path, 'wb');
        $lines = 0;
        $i = 0;
        $start = time() - 7200;
        $step = 7000 / max(1, intdiv($targetLines, 4));
        while ($lines < $targetLines) {
            $lines += self::message($h, $i, $start + (int) ($i * $step));
            if ($i % 25 === 0) $lines += self::noise($h, $start + (int) ($i * $step));
            $i++;
        }
        fclose($h);
        return ['lines' => $lines, 'messages' => $i, 'bytes' => (int) filesize($path)];
    }

    private static function stamp(int $t, int $i): string
    {
        // Mix both formats Postfix hosts use. Classic stamps pad the day to two columns.
        return $i % 10 < 3 ? sprintf('%s %2d %s', gmdate('M', $t), (int) gmdate('j', $t), gmdate('H:i:s', $t))
            : gmdate('Y-m-d\TH:i:s', $t) . sprintf('.%06d+00:00', $i % 1000000);
    }

    private static function message($h, int $i, int $t): int
    {
        $pid = Seed::pid($i);
        $qid = sprintf('%010X', $i);
        $to = Seed::rcpt($i);
        $relay = 'mx' . ($i % 7) . '.dest.test[203.0.113.' . (1 + $i % 200) . ']:25';
        $line = fn (int $dt, string $proc, string $msg) => self::stamp($t + $dt, $i) . " mail1 postfix/{$proc}[" . (800 + $i % 90) . "]: $qid: $msg\n";
        fwrite($h, $line(0, 'qmgr', "from=<bounce+$pid@bounces.loadtest.example>, size=" . (1500 + $i % 700) . ', nrcpt=1 (queue active)'));
        fwrite($h, $line(0, 'cleanup', "message-id=<$pid@loadtest.example>"));
        $r = $i % 100;
        $n = 2;
        if ($r < 70) {
            fwrite($h, $line(2, 'smtp', "to=<$to>, relay=$relay, delay=1.9, delays=0.1/0.02/0.9/0.88, dsn=2.0.0, status=sent (250 2.0.0 OK 1762506003 d9443c01a7336-29b5c8f1a2esi123456plb.12 - gsmtp)"));
            $n++;
        } elseif ($r < 80) {
            fwrite($h, $line(2, 'smtp', "to=<$to>, relay=$relay, delay=2.1, delays=0.1/0.02/1/1, dsn=5.1.1, status=bounced (host mx.dest.test[203.0.113.9] said: 550-5.1.1 The email account that you tried to reach does not exist. 550 5.1.1 https://support.example.net/NoSuchUser gsmtp (in reply to RCPT TO command))"));
            $n++;
        } elseif ($r < 95) {
            fwrite($h, $line(2, 'smtp', "to=<$to>, relay=$relay, delay=2.2, delays=0.1/0.02/1.1/1, dsn=4.2.2, status=deferred (host mx.dest.test[203.0.113.9] said: 452-4.2.2 The email account that you tried to reach is over quota. 452 4.2.2 gsmtp (in reply to RCPT TO command))"));
            fwrite($h, $line(900, 'smtp', "to=<$to>, relay=$relay, delay=902, delays=0.1/0.02/900/2, dsn=2.0.0, status=sent (250 2.0.0 OK 1762506903 gsmtp)"));
            $n += 2;
        } else {
            fwrite($h, $line(30, 'smtp', "to=<$to>, relay=none, delay=30, delays=0.1/0.02/30/0, dsn=4.4.1, status=deferred (connect to mx.slow-mx.test[203.0.113.7]:25: Connection timed out)"));
            $n++;
            if ($r < 98) { fwrite($h, $line(3000, 'qmgr', "from=<bounce+$pid@bounces.loadtest.example>, status=expired, returned to sender")); $n++; }
        }
        fwrite($h, $line(3, 'qmgr', 'removed'));
        return $n + 1;
    }

    private static function noise($h, int $t): int
    {
        fwrite($h, gmdate('M', $t) . sprintf(' %2d ', (int) gmdate('j', $t)) . gmdate('H:i:s', $t) . " mail1 postfix/smtpd[900]: connect from unknown[198.51.100.9]\n");
        fwrite($h, gmdate('M', $t) . sprintf(' %2d ', (int) gmdate('j', $t)) . gmdate('H:i:s', $t) . " mail1 dovecot: imap-login: Login: user=<jack>, method=PLAIN, rip=198.51.100.9, lip=203.0.113.10\n");
        return 2;
    }
}
