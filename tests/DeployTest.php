<?php // tests/DeployTest.php
namespace App\Tests;
use PHPUnit\Framework\TestCase;

/** Guards the deploy folder against drift from the app's settings and the house style. */
final class DeployTest extends TestCase
{
    private string $root;

    protected function setUp(): void { $this->root = dirname(__DIR__); }

    /** @return list<string> */
    private function files(): array
    {
        $out = [$this->root . '/docs/deploy.md'];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root . '/deploy', \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile() && $f->getFilename() !== 'env') $out[] = $f->getPathname();
        }
        return $out;
    }

    public function testEnvExampleCoversEveryVariableTheConfigReads(): void
    {
        preg_match_all("/getenv\\('([A-Z0-9_]+)'\\)/", (string) file_get_contents($this->root . '/config.php'), $m);
        $example = (string) file_get_contents($this->root . '/deploy/env.example');
        foreach (array_unique($m[1]) as $name) {
            // Present either as a setting or as a commented-out one.
            $this->assertMatchesRegularExpression('/^#?' . $name . '=/m', $example, "$name is missing from deploy/env.example");
        }
    }

    public function testNoEmDashesAndNoHomePaths(): void
    {
        foreach ($this->files() as $f) {
            $text = (string) file_get_contents($f);
            $this->assertStringNotContainsString("\u{2014}", $text, "$f has an em dash");
            $this->assertStringNotContainsString('/Users/', $text, "$f has a home path");
        }
    }

    public function testNoTemplateKeepsAnUnknownPlaceholder(): void
    {
        $known = ['@HELO_NAME@', '@PUBLIC_HOST@', '@BIND_ADDRESS@', '@API_BODY_MB@', '@MTA_STS_MODE@', '@MTA_STS_MAX_AGE@'];
        foreach ($this->files() as $f) {
            if (str_ends_with($f, '.md') || str_ends_with($f, 'install.sh')) continue;
            preg_match_all('/@[A-Z][A-Z_]+@/', (string) file_get_contents($f), $m);
            foreach ($m[0] as $p) $this->assertContains($p, $known, "$f has placeholder $p");
        }
    }

    public function testSecretsAreNotShippedInTheEnvExample(): void
    {
        $this->assertMatchesRegularExpression('/^KIPSEND_SECRET=CHANGE_ME$/m', (string) file_get_contents($this->root . '/deploy/env.example'));
        $this->assertDoesNotMatchRegularExpression('/^(KIP_TRUSTED_PROXY|KIPSEND_WEBHOOKS_ALLOW_HTTP)=/m', (string) file_get_contents($this->root . '/deploy/env.example'));
    }

    public function testDevOnlySwitchesAreOffInTheExampleAndRefusedByTheInstaller(): void
    {
        $example = $this->read('deploy/env.example');
        $this->assertDoesNotMatchRegularExpression('/^(KIPSEND_SKIP_RECIPIENT_DNS|KIPSEND_ALERT_ALLOW_INTERNAL)=/m', $example);
        $this->assertMatchesRegularExpression('/^#KIPSEND_SKIP_RECIPIENT_DNS=/m', $example);
        $this->assertStringContainsString('KIPSEND_SKIP_RECIPIENT_DNS', $this->read('deploy/install.sh'));
        $this->assertMatchesRegularExpression('/^#KIPSEND_LOG_BATCH_PAUSE_MS=/m', $example);
        $this->assertMatchesRegularExpression('/^#KIPSEND_UNSUBSCRIBE_DAYS=/m', $example);
    }

    /** One reader for the whole installer: what it checks and renders is what the app will see. */
    public function testTheInstallerAndTheCheckScriptReadAQuotedOrIndentedSettingAsTheAppDoes(): void
    {
        $install = $this->read('deploy/install.sh');
        $this->assertSame(1, preg_match('/^HELO_NAME=\$\((\w+) KIPSEND_HELO_NAME\)$/m', $install, $m), 'HELO_NAME is not read from the settings file');
        $env = tempnam(sys_get_temp_dir(), 'ks-env');
        $host = 'mail.example.com';
        $readers = [
            'install.sh' => 'set -euo pipefail; ENV_SRC=' . escapeshellarg($env) . "\n" . $this->shellFunction($m[1]) . 'printf %s "$(' . $m[1] . ' KIPSEND_HELO_NAME)"',
            'verify.sh' => 'set -uo pipefail; ENV_FILE=' . escapeshellarg($env) . "\n" . $this->shellFunction('envval', 'deploy/verify.sh') . 'printf %s "$(envval KIPSEND_HELO_NAME)"',
        ];
        try {
            foreach (["\"$host\"", "'$host'", "  $host \r"] as $value) {
                foreach (["KIPSEND_HELO_NAME=$value\n", "KIPSEND_HELO_NAME=old.example.com\n  KIPSEND_HELO_NAME=$value\n"] as $text) {
                    file_put_contents($env, $text);
                    foreach ($readers as $script => $reader) {
                        $this->assertSame($host, $this->bash($reader), "$script " . json_encode($text));
                    }
                }
            }
        } finally {
            unlink($env);
        }
    }

    /** config.php casts these with (int), which would read "1 year" as 1, so a typo stops the install. */
    public function testASettingThatCountsSomethingMustBeAWholeNumber(): void
    {
        $env = tempnam(sys_get_temp_dir(), 'ks-env');
        $script = 'set -euo pipefail; die() { echo REFUSED; exit 0; }; ENV_SRC=' . escapeshellarg($env) . "\n"
            . $this->shellFunction('env_as_app') . $this->shellFunction('check_whole_numbers') . "check_whole_numbers\necho PASS";
        try {
            foreach (['KIPSEND_UNSUBSCRIBE_DAYS', 'KIPSEND_LOG_BATCH_PAUSE_MS'] as $name) {
                $cases = ["$name=365" => 'PASS', "$name=\"365\"" => 'PASS', "$name=" => 'PASS', "#$name=1 year" => 'PASS',
                    "$name=1 year" => 'REFUSED', "$name=365d" => 'REFUSED', "  $name=-5" => 'REFUSED', "$name=1.5" => 'REFUSED'];
                foreach ($cases as $line => $expected) {
                    file_put_contents($env, "KIP_DATA_DIR=/x\n$line\n");
                    $this->assertSame("$expected\n", $this->bash($script), json_encode($line));
                }
            }
        } finally {
            unlink($env);
        }
        $this->assertMatchesRegularExpression('/^check_whole_numbers$/m', $this->read('deploy/install.sh'), 'the check is run');
    }

    /** The app reads an indented line, so the installer has to refuse one as well. */
    public function testAnIndentedDevOnlySwitchIsRefusedToo(): void
    {
        preg_match_all("/^grep -Eq '.*\\\$ENV_SRC\" && die .*$/m", $this->read('deploy/install.sh'), $guards);
        $this->assertCount(2, $guards[0]);
        $env = tempnam(sys_get_temp_dir(), 'ks-env');
        $script = 'set -euo pipefail; die() { echo REFUSED; exit 0; }; ENV_SRC=' . escapeshellarg($env) . "\n" . implode("\n", $guards[0]) . "\necho PASS";
        try {
            foreach (['KIP_TRUSTED_PROXY', 'KIPSEND_WEBHOOKS_ALLOW_HTTP', 'KIPSEND_SKIP_RECIPIENT_DNS'] as $name) {
                foreach (["$name=1" => 'REFUSED', "  $name=1" => 'REFUSED', "\t$name=1" => 'REFUSED', "#$name=1" => 'PASS', "$name=" => 'PASS'] as $line => $expected) {
                    file_put_contents($env, "KIP_DATA_DIR=/x\n$line\n");
                    $this->assertSame("$expected\n", $this->bash($script), json_encode($line));
                }
            }
        } finally {
            unlink($env);
        }
    }

    private function read(string $rel): string { return (string) file_get_contents($this->root . '/' . $rel); }

    public function testOnlyUbuntu2404IsTargeted(): void
    {
        foreach ($this->files() as $f) {
            $this->assertDoesNotMatchRegularExpression('/\bDebian\b/', (string) file_get_contents($f), "$f mentions Debian");
        }
        $this->assertStringContainsString('ubuntu-24.04', $this->read('deploy/install.sh'));
    }

    public function testTheSignerRunsAsTheAppUserOverAUnixSocketWithSafeKeysOn(): void
    {
        $conf = $this->read('deploy/opendkim/opendkim.conf');
        $this->assertMatchesRegularExpression('#^Socket\s+local:/run/opendkim/opendkim\.sock$#m', $conf);
        $this->assertMatchesRegularExpression('/^RequireSafeKeys\s+true$/m', $conf);
        $this->assertDoesNotMatchRegularExpression('/^UserID/m', $conf);
        $drop = $this->read('deploy/systemd/opendkim-kipsend.conf');
        $this->assertMatchesRegularExpression('/^User=kipsend$/m', $drop);
        $this->assertMatchesRegularExpression('/^Group=postfix$/m', $drop);
        $this->assertStringContainsString('smtpd_milters = unix:/run/opendkim/opendkim.sock', $this->read('deploy/postfix/main.cf'));
        $this->assertStringContainsString('/etc/systemd/system/opendkim.service.d/kipsend.conf', $this->read('deploy/install.sh'));
        $this->assertStringContainsString('chmod 0700 dkim', $this->shellFunction('prepare_data_dir'));
    }

    public function testNoAclStepRemains(): void
    {
        foreach (['deploy/install.sh', 'deploy/bin/kipsend-apply', 'deploy/verify.sh', 'docs/deploy.md'] as $f) {
            $this->assertStringNotContainsString('setfacl', $this->read($f), $f);
        }
        $this->assertDoesNotMatchRegularExpression('/\bacl\b/', $this->read('deploy/install.sh'));
    }

    public function testPostfixStaysPublicOnPort25ButRelaysForLoopbackOnlyAndDocsListTheFirewall(): void
    {
        $main = $this->read('deploy/postfix/main.cf');
        $this->assertMatchesRegularExpression('/^inet_interfaces = all$/m', $main);
        $this->assertMatchesRegularExpression('#^mynetworks = 127\.0\.0\.0/8$#m', $main);
        $doc = $this->read('docs/deploy.md');
        foreach ([22, 25, 80, 443, 587] as $port) $this->assertStringContainsString("ufw allow $port/tcp", $doc);
    }

    /** Both folders belong to the app, so rotating them needs no root. */
    public function testLogrotateRotatesTheAppOwnedLogsAsTheApp(): void
    {
        $this->assertSame(2, preg_match_all('/^(\S+) \{\n(.*?)\n\}$/ms', $this->read('deploy/logrotate/kipsend'), $m));
        foreach ($m[2] as $i => $body) {
            $this->assertMatchesRegularExpression('/^ +su kipsend kipsend$/m', $body, $m[1][$i]);
        }
    }

    /** A bare line feed inside a message is how a second message gets smuggled past a server. ETRN has no use here. */
    public function testPostfixNormalizesBareNewlinesAndRefusesEtrn(): void
    {
        $main = $this->read('deploy/postfix/main.cf');
        $this->assertMatchesRegularExpression('/^smtpd_forbid_bare_newline = normalize$/m', $main);
        $this->assertMatchesRegularExpression('/^smtpd_etrn_restrictions = reject$/m', $main);
    }

    /** Scheduled tasks send alert mail through sendmail, which needs its setgid bit. */
    public function testTheCronUnitIsBoxedInWithoutStoppingAlertMail(): void
    {
        $unit = $this->read('deploy/systemd/kipsend-cron@.service');
        foreach (['ProtectSystem=full', 'ProtectHome=yes', 'PrivateTmp=yes'] as $line) {
            $this->assertMatchesRegularExpression('/^' . $line . '$/m', $unit);
        }
        // Each of these turns on NoNewPrivileges for a unit with User=, and that drops the setgid bit.
        $this->assertDoesNotMatchRegularExpression('/^(NoNewPrivileges|SystemCall|Restrict|PrivateDevices|ProtectKernel|ProtectClock|LockPersonality|MemoryDenyWriteExecute|DynamicUser|ProtectHostname)/m', $unit);
    }

    /** Every /v1 error is JSON with a code, including the one nginx answers itself. */
    public function testNginxAnswersAnOversizedApiRequestInTheApisOwnErrorShape(): void
    {
        $conf = $this->read('deploy/nginx/kipsend.conf');
        $this->assertMatchesRegularExpression('#location \^~ /v1/ \{[^}]*\berror_page 413 = @api_too_large;#', $conf);
        $this->assertSame(1, preg_match('~location @api_too_large \{(.*?)\n    \}~s', $conf, $m), 'no location for the refusal');
        $this->assertStringContainsString('default_type application/json;', $m[1]);
        $this->assertSame(1, preg_match("~return 413 '(.+)\\\\n';~", $m[1], $r), 'no body');
        $error = json_decode(str_replace('@API_BODY_MB@', '8', $r[1]), true)['error'] ?? [];
        $this->assertSame('request_too_large', $error['code'] ?? null);
        $this->assertStringContainsString('8 MB', $error['message']);
        $this->assertStringNotContainsString('add_header', $m[1]);
        $this->assertStringContainsString('`request_too_large`', $this->read('docs/api.md'));
    }

    /** nginx refuses an oversized import before PHP can, so it gives the app's own reason. */
    public function testNginxSaysTheLimitWhenAnImportIsTooBigForIt(): void
    {
        $conf = $this->read('deploy/nginx/kipsend.conf');
        $this->assertMatchesRegularExpression('~location = /suppressions/import \{[^}]*\berror_page 413 = @import_too_large;~', $conf);
        $this->assertSame(1, preg_match('~location @import_too_large \{([^}]*)\}~', $conf, $m), 'no location for the refusal');
        $this->assertStringContainsString('default_type text/plain;', $m[1]);
        $mb = intdiv(\App\Dashboard\SuppressionList::MAX_IMPORT_BYTES, 1_000_000);
        $this->assertStringContainsString("return 413 \"That file is too large. The limit is $mb MB.", $m[1]);
        // The server's security headers reach only a location with none of its own.
        $this->assertStringNotContainsString('add_header', $m[1]);
    }

    /** `expires` rather than add_header: a location with its own add_header loses the server's security headers. */
    public function testNginxCompressesAndCachesTheStylesheetAndKeepsItsSecurityHeaders(): void
    {
        $this->assertSame(1, preg_match('/^    location = \/style\.css \{\n(.*?)^    \}/ms', $this->read('deploy/nginx/kipsend.conf'), $m), 'the stylesheet has its own location');
        foreach (['gzip on;', 'gzip_types text/css;', 'gzip_vary on;', 'expires 1h;'] as $directive) $this->assertStringContainsString($directive, $m[1]);
        $this->assertStringNotContainsString('add_header', $m[1]);
    }

    public function testBounceDomainsComeFromTheAppNotTheEnvFile(): void
    {
        $example = $this->read('deploy/env.example');
        $this->assertDoesNotMatchRegularExpression('/^KIPSEND_BOUNCE_DOMAINS=/m', $example, 'the env var is only an optional, commented-out seed');
        $this->assertStringNotContainsString('die "KIPSEND_BOUNCE_DOMAINS', $this->read('deploy/install.sh'));
        $apply = $this->read('deploy/bin/kipsend-apply');
        $this->assertStringContainsString('kipsend-bounce-domains', $apply);
        $this->assertStringContainsString('postmap "hash:$dst"', $apply);
        $this->assertSame(\App\Mail\BounceDomains::FILE, 'kipsend-bounce-domains');
    }

    /** Root turns both lists into Postfix tables, so each line must be a host name. */
    public function testTheRootHelperTakesOnlyHostNamesInBothDomainLists(): void
    {
        if (trim((string) shell_exec('command -v bash')) === '') $this->markTestSkipped('needs bash');
        $longest = str_repeat('a', 63) . '.' . str_repeat('b', 63) . '.' . str_repeat('c', 63) . '.' . str_repeat('d', 61);
        foreach (['apply_bounce_domains' => 'kipsend-bounce-domains', 'apply_senders' => 'kipsend-sender-domains'] as $function => $file) {
            foreach (['bounces.example.com', 'a-b.example.co.uk', $longest, '', '# a note'] as $ok) {
                $this->assertStringContainsString('rc=0', $this->runListCheck($function, $file, "$ok\n"), "$function refused: $ok");
            }
            foreach (['nodots', 'Upper.example.com', 'a b.com', '-x.example.com', 'x.example.com kipsend-bounce:', 'a..b.com', 'x.example.com;rm', 'x.example.com.', $longest . 'd'] as $bad) {
                $out = $this->runListCheck($function, $file, "$bad\n");
                $this->assertStringContainsString("refusing $file", $out, "$function accepted: $bad");
                $this->assertStringNotContainsString('rc=0', $out, "$function accepted: $bad");
            }
        }
    }

    /** grep exits above 1 when it cannot look. Read as "no bad lines", that would let any line through. */
    public function testTheRootHelperChangesNothingWhenItCannotCheckAFile(): void
    {
        if (trim((string) shell_exec('command -v bash')) === '') $this->markTestSkipped('needs bash');
        $dir = $this->scratch();
        foreach (['kipsend-throttle.cf', 'kipsend-transport', 'KeyTable', 'SigningTable', 'kipsend-bounce-domains', 'kipsend-sender-domains', 'kipsend-suppressed'] as $f) {
            file_put_contents("$dir/$f", "x\n");
        }
        $stubs = 'set -euo pipefail; safe_cat() { cat "$1"; }; short() { echo "$1"; }; log() { echo "L:$*"; }; service_active() { return 1; }; sha256sum() { echo x; }; '
            . 'postconf() { echo CHANGED; }; postmap() { echo CHANGED; }; systemctl() { echo CHANGED; }; install() { echo CHANGED; }; grep() { return 2; }; '
            . "FRAG=$dir; DKIM=$dir; STATE=$dir; work=$dir; GROUPS_RE=x\n" . $this->applyHelpers();
        foreach (['apply_postfix', 'apply_dkim', 'apply_bounce_domains', 'apply_senders', 'apply_suppress'] as $function) {
            $body = str_replace('/etc/postfix/', "$dir/", $this->shellFunction($function, 'deploy/bin/kipsend-apply'));
            $out = $this->bash($stubs . $body . $function . '; echo "rc=$?"');
            $this->assertStringNotContainsString('CHANGED', $out, $function);
            $this->assertStringNotContainsString('rc=0', $out, $function);
        }
        $this->remove($dir);
    }

    /**
     * The helper runs this pattern with grep -P, which macOS lacks; preg is the same PCRE2 engine.
     * With '@' allowed on both sides, one long line of '@' cost a root process quadratic time.
     */
    public function testASuppressionLineHoldsExactlyOneAt(): void
    {
        $this->assertSame(1, preg_match("/stray_lines -Pv '([^']+)' \"\\\$work\/supp\"/", $this->read('deploy/bin/kipsend-apply'), $m));
        $pattern = '~' . $m[1] . '~';
        $action = ' REJECT 5.7.1 Recipient suppressed by policy';
        foreach (['user@example.com', 'a+b.c_d?e!f@sub.example.co', '{x}~y@Example.COM'] as $address) {
            $this->assertSame(1, preg_match($pattern, $address . $action), $address);
        }
        foreach (['a@b@example.com', '@@@', 'a@@example.com', 'no-at.example.com', '@example.com', 'a@'] as $address) {
            $this->assertSame(0, preg_match($pattern, $address . $action), $address);
        }
    }

    /** The root helper's own functions that the apply_* steps call. */
    private function applyHelpers(): string
    {
        return implode("\n", array_map(fn (string $f) => $this->shellFunction($f, 'deploy/bin/kipsend-apply'), ['stray_lines', 'not_hosts', 'reload_postfix'])) . "\n";
    }

    /** One apply_* of the root helper, run on one list with everything it calls stubbed. */
    private function runListCheck(string $function, string $file, string $list): string
    {
        $dir = $this->scratch();
        file_put_contents("$dir/$file", $list);
        $body = $this->applyHelpers()
            . str_replace('/etc/postfix/', "$dir/", $this->shellFunction($function, 'deploy/bin/kipsend-apply'));
        $stubs = 'set -euo pipefail; safe_cat() { cat "$1"; }; short() { echo "$1"; }; log() { echo "L:$*"; }; postmap() { :; }; service_active() { return 1; }; '
            . 'install() { cp "${@: -2:1}" "${@: -1}"; }; FRAG=' . $dir . '; work=' . $dir . "\n";
        $out = $this->bash($stubs . $body . $function . '; echo "rc=$?"');
        $this->remove($dir);
        return $out;
    }

    /**
     * A checkout can hold folders git is told to ignore outside .gitignore (.git/info/exclude,
     * a global ignore file), which the copy does not read. Only the app's own entries ship.
     */
    public function testTheReleaseHoldsOnlyTheAppsOwnFiles(): void
    {
        $dir = sys_get_temp_dir() . '/kipsend-release-' . bin2hex(random_bytes(6));
        $shipped = ['LICENSE', 'README.md', 'app/x.php', 'bin/kipsend', 'composer.json', 'composer.lock',
            'config.php', 'deploy/bin/build-release', 'docs/deploy.md', 'public/index.php'];
        $stray = ['.superpowers/s.md', '.worktrees/w/config.php', 'context/c.md', 'deploy/env', 'drafts/d.md',
            'docs/superpowers/p.md', 'notes/n.md', 'scratch.txt', 'tests/T.php'];
        foreach (array_merge($shipped, $stray, ['composer-stub/composer']) as $f) {
            if (!is_dir(dirname("$dir/src/$f"))) mkdir(dirname("$dir/src/$f"), 0700, true);
            file_put_contents("$dir/src/$f", 'x');
        }
        copy($this->root . '/deploy/bin/build-release', "$dir/src/deploy/bin/build-release");
        // Stands in for Composer, which would need the network.
        rename("$dir/src/composer-stub", "$dir/stub");
        file_put_contents("$dir/stub/composer", "#!/bin/sh\nmkdir -p vendor/composer\necho '{}' >vendor/composer/installed.json\n");
        chmod("$dir/stub/composer", 0700);

        $log = $this->bash('PATH=' . escapeshellarg("$dir/stub:" . dirname(PHP_BINARY)) . ':$PATH bash '
            . escapeshellarg("$dir/src/deploy/bin/build-release") . ' ' . escapeshellarg("$dir/out"));
        $tar = glob("$dir/out/*.tar.gz");
        $this->assertCount(1, $tar, $log);
        $listed = explode("\n", trim($this->bash('tar -tzf ' . escapeshellarg($tar[0]))));
        $this->remove($dir);

        $files = [];
        foreach ($listed as $entry) {
            $entry = preg_replace('#^\./#', '', $entry);
            if ($entry !== '' && !str_ends_with($entry, '/') && !str_starts_with($entry, 'vendor/')) $files[] = $entry;
        }
        $expected = array_merge($shipped, ['RELEASE']);
        sort($expected);
        sort($files);
        $this->assertSame($expected, $files, $log);
    }

    /** The release builder names what ships, so a new top-level folder has to be added there. */
    public function testEveryTrackedTopLevelEntryIsShippedOrDeliberatelyLeftOut(): void
    {
        $tracked = trim($this->bash('git -C ' . escapeshellarg($this->root) . ' ls-tree --name-only HEAD 2>/dev/null'));
        if ($tracked === '' || str_starts_with($tracked, 'fatal:')) $this->markTestSkipped('not a git checkout');
        $build = $this->read('deploy/bin/build-release');
        foreach (array_diff(explode("\n", $tracked), ['.gitignore', 'phpunit.xml', 'tests']) as $name) {
            $this->assertStringContainsString("--include '/$name'", $build, "build-release would leave $name out of the release");
        }
    }

    public function testTheReleaseBuilderExcludesPrivateMaterialAndInstallsWithoutDevPackages(): void
    {
        $b = $this->read('deploy/bin/build-release');
        $this->assertStringContainsString('composer install --no-dev --optimize-autoloader', $b);
        // `.git` without a slash: in a git worktree it is a file that names the local checkout.
        foreach (['.git', 'research/', 'docs/superpowers/', 'tests/', '*.sqlite*', 'node_modules/', 'deploy/env'] as $x) {
            $this->assertStringContainsString("--exclude '$x'", $b, "build-release does not exclude $x");
        }
        // macOS attributes make tar on the server warn once per file.
        $this->assertStringContainsString('tar --no-xattrs -czf', $b);
        $this->assertTrue(is_executable($this->root . '/deploy/bin/build-release'));
        $install = $this->read('deploy/install.sh');
        $this->assertStringContainsString('--release', $install);
        $this->assertStringContainsString("--exclude '.git' ", $install);
        $this->assertStringNotContainsString('composer install', $install);
        $this->assertDoesNotMatchRegularExpression("/--exclude 'vendor\\/'/", $install);
    }

    public function testNoTrackedDeployFileNamesAnAiToolOrAnotherMailProduct(): void
    {
        foreach ($this->files() as $f) {
            $this->assertDoesNotMatchRegularExpression('/\b(claude|anthropic|chatgpt|copilot|codex|sendgrid|mailgun|postmark|mailchimp|laravel|symfony)\b/i', (string) file_get_contents($f), $f);
        }
    }

    public function testTheRootHelperRefusesSymlinksAndNeverEchoesLongLines(): void
    {
        $src = $this->read('deploy/bin/kipsend-apply');
        // Every read of an app-owned file goes through the symlink check.
        $this->assertSame(0, preg_match('/^\s*cat "\$(conf|map|src)"/m', $src), 'no raw cat of an app-owned file');
        $this->assertStringContainsString('safe_cat', $src);

        $dir = sys_get_temp_dir() . '/ks-apply-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/secret', "root-only-secret\n");
        symlink($dir . '/secret', $dir . '/link');
        file_put_contents($dir . '/plain', "fine\n");
        preg_match('/^file_id\(\).*$/m', $src, $fid);
        preg_match('/^safe_cat\(\).*?^}/ms', $src, $a);
        $a[0] = $fid[0] . "\n" . $a[0];
        preg_match('/^short\(\).*$/m', $src, $b);
        $script = 'log() { echo "L:$*"; }; ' . $a[0] . "\n" . $b[0] . "\n"
            . 'safe_cat ' . escapeshellarg($dir . '/link') . '; echo "rc=$?"; safe_cat ' . escapeshellarg($dir . '/plain') . '; short "$(printf "%080d\nnext" 0)"';
        $out = (string) shell_exec('bash -c ' . escapeshellarg($script) . ' 2>&1');
        unlink($dir . '/link'); unlink($dir . '/secret'); unlink($dir . '/plain'); rmdir($dir);
        $this->assertStringContainsString('symbolic link', $out);
        $this->assertStringContainsString('rc=1', $out);
        $this->assertStringNotContainsString('root-only-secret', $out);
        $this->assertStringContainsString("fine\n", $out);
        $this->assertStringContainsString(str_repeat('0', 60), $out);
        $this->assertStringNotContainsString(str_repeat('0', 61), $out);
        $this->assertStringNotContainsString('next', $out);
    }

    public function testAFailedStepInAnApplyFunctionStopsItBeforeTheHashIsRecorded(): void
    {
        if (trim((string) shell_exec('command -v bash')) === '') $this->markTestSkipped('needs bash');
        $src = $this->read('deploy/bin/kipsend-apply');
        $this->assertDoesNotMatchRegularExpression('/^apply_\w+ \|\| rc=1$/m', $src, 'errexit is off inside a function called before ||');
        preg_match('/^run_apply\(\).*?^}/ms', $src, $m);
        $this->assertNotEmpty($m, 'run_apply helper not found');
        // A stand-in for apply_postfix: the install step fails, then the hash would be written.
        $script = 'set -euo pipefail; log() { echo "L:$*"; }; rc=0; ' . $m[0] . "\n"
            . 'bad() { false; echo HASH_WRITTEN; }; good() { echo GOOD_RAN; }' . "\n"
            . 'run_apply bad; run_apply good; echo "rc=$rc"';
        $out = (string) shell_exec('bash -c ' . escapeshellarg($script) . ' 2>&1');
        $this->assertStringNotContainsString('HASH_WRITTEN', $out);
        $this->assertStringContainsString('GOOD_RAN', $out, 'one failure must not stop the other applies');
        $this->assertStringContainsString('rc=1', $out);
    }

    public function testTheRootHelperReadsOnlyThroughOneCheckedDescriptorAndCoversTheDkimTables(): void
    {
        if (trim((string) shell_exec('command -v bash')) === '') $this->markTestSkipped('needs bash');
        $src = $this->read('deploy/bin/kipsend-apply');
        $dkim = (string) substr($src, (int) strpos($src, 'apply_dkim() {'), 1500);
        $this->assertStringContainsString('safe_cat "$DKIM/KeyTable"', $dkim);
        $this->assertStringContainsString('safe_cat "$DKIM/SigningTable"', $dkim);
        $this->assertDoesNotMatchRegularExpression('#(?<!safe_)cat "\$DKIM/#', $dkim, 'no raw cat of the app-owned tables');

        $dir = sys_get_temp_dir() . '/ks-apply-' . bin2hex(random_bytes(4));
        mkdir($dir . '/sub', 0777, true);
        file_put_contents($dir . '/plain', "fine\n");
        symlink($dir . '/plain', $dir . '/link');
        symlink($dir . '/sub', $dir . '/linkdir');
        preg_match('/^file_id\(\).*$/m', $src, $f);
        preg_match('/^safe_cat\(\).*?^}/ms', $src, $s);
        $run = fn (string $path): string => (string) shell_exec('bash -c ' . escapeshellarg(
            'log() { echo "L:$*"; }; ' . $f[0] . "\n" . $s[0] . "\n" . 'safe_cat ' . escapeshellarg($path) . '; echo "rc=$?"'
        ) . ' 2>&1');
        $this->assertStringContainsString("fine\nrc=0", $run($dir . '/plain'));
        $this->assertStringContainsString('rc=1', $run($dir . '/link'));
        $this->assertStringContainsString('rc=1', $run($dir . '/sub'), 'a directory is not a regular file');
        $this->assertStringContainsString('rc=1', $run($dir . '/linkdir/x'));
        $this->assertStringContainsString('rc=1', $run($dir . '/missing'));
        foreach (['plain', 'link', 'linkdir'] as $n) @unlink($dir . '/' . $n);
        rmdir($dir . '/sub'); rmdir($dir);
    }

    public function testARefusedReadSaysWhyAndAFileReplacedMidReadIsOpenedAgain(): void
    {
        if (trim((string) shell_exec('command -v bash')) === '') $this->markTestSkipped('needs bash');
        $src = $this->read('deploy/bin/kipsend-apply');
        preg_match('/^file_id\(\).*$/m', $src, $f);
        preg_match('/^safe_cat\(\).*?^}/ms', $src, $s);
        $dir = sys_get_temp_dir() . '/ks-apply-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/list', "old\n");
        file_put_contents($dir . '/next', "new\n");
        symlink($dir . '/list', $dir . '/link');
        // Every caller redirects safe_cat into a copy: return what was said apart from what was copied.
        $run = function (string $fileId, string $path) use ($dir, $s): array {
            $script = 'log() { echo "L:$*"; }; ' . $fileId . "\n" . $s[0] . "\n"
                . 'safe_cat ' . escapeshellarg($path) . ' >' . escapeshellarg($dir . '/copy') . '; echo "rc=$?"';
            $said = (string) shell_exec('bash -c ' . escapeshellarg($script) . ' 2>&1');
            return [$said, (string) file_get_contents($dir . '/copy')];
        };

        [$said, $copy] = $run($f[0], $dir . '/link');
        $this->assertStringContainsString('symbolic link', $said);
        $this->assertSame('', $copy);

        // The app renames a new list over the old one between the open and the check.
        $next = escapeshellarg($dir . '/next');
        $replaced = str_replace('file_id()', 'real_id()', $f[0]) . "\n"
            . 'file_id() { if [[ $1 != -L && -f ' . $next . ' ]]; then mv ' . $next . ' ' . escapeshellarg($dir . '/list') . '; fi; real_id "$@"; }';
        $this->assertSame(["rc=0\n", "new\n"], $run($replaced, $dir . '/list'));

        // One that never matches is given up on: nothing read, and no endless retry.
        [$said, $copy] = $run('file_id() { if [[ $1 == -L ]]; then echo 1; else echo 2; fi; }', $dir . '/list');
        $this->assertStringContainsString('changed while opening', $said);
        $this->assertStringContainsString('rc=1', $said);
        $this->assertSame('', $copy);

        foreach (['link', 'list', 'next', 'copy'] as $n) @unlink($dir . '/' . $n);
        rmdir($dir);
    }

    public function testTheApplyServiceCannotBeLockedOutByTheAppUserTouchingWatchedFiles(): void
    {
        $unit = $this->read('deploy/systemd/kipsend-apply.service');
        $this->assertMatchesRegularExpression('/^StartLimitIntervalSec=0$/m', $unit);
        $this->assertDoesNotMatchRegularExpression('/^StartLimitBurst=/m', $unit);
        $this->assertStringContainsString('OnCalendar=*-*-* *:12:00', $this->read('deploy/systemd/kipsend-apply.timer'));
    }

    /** The helper adds the provider slow-downs to main.cf only when its saved hash differs. */
    public function testRewritingMainCfMakesTheHelperAddTheProviderSlowDownsAgain(): void
    {
        $this->assertStringContainsString("\nSTATE=/var/lib/kipsend-apply\n", $this->read('deploy/bin/kipsend-apply'));
        $this->assertMatchesRegularExpression(
            // Cleared right after main.cf is rewritten, and the helper runs later in the script.
            '~^render "\$DEPLOY/postfix/main\.cf" .*\n(?:#.*\n)*rm -f /var/lib/kipsend-apply/postfix\.sha\n(?s:.*?)^"\$LIBEXEC/apply" ~m',
            $this->read('deploy/install.sh'),
        );
    }

    /** The installer migrates the database and writes the sender tables through this. */
    public function testACommandTheInstallerRunsGetsTheServersSettingsAndStopsTheInstallWhenItFails(): void
    {
        $dir = sys_get_temp_dir() . '/ks-command-' . bin2hex(random_bytes(4));
        mkdir("$dir/app", 0700, true);
        // Quoted the way env.example says to quote anything with spaces, $ or #.
        file_put_contents("$dir/env", "KIPSEND_HELO_NAME=mail.example.com\nKIPSEND_SECRET='a b;\$c #d'\n");
        file_put_contents("$dir/php", "#!/usr/bin/env bash\nprintf '%s|' \"\$PWD\" \"\$*\" \"\$KIPSEND_HELO_NAME\" \"\$KIPSEND_SECRET\" >&2\necho dropped\n[[ \$2 != boom ]]\n");
        chmod("$dir/php", 0755);
        $out = $this->bash('set -euo pipefail; PATH=' . escapeshellarg($dir) . ':$PATH; ENV_DEST=' . escapeshellarg("$dir/env") . '; APP_DIR=' . escapeshellarg("$dir/app") . "\n"
            . 'runuser() { echo "AS $2"; shift 3; "$@"; }' . "\n"
            . $this->shellFunction('app_command') . "app_command senders:sync\necho\napp_command boom\necho REACHED");
        array_map('unlink', ["$dir/env", "$dir/php"]);
        rmdir("$dir/app");
        rmdir($dir);

        $settings = 'mail.example.com|a b;$c #d|';
        $this->assertSame("AS kipsend\n$dir/app|bin/kipsend senders:sync|$settings\nAS kipsend\n$dir/app|bin/kipsend boom|$settings", $out);
    }

    /** main.cf as a re-run writes it, given the env line, the live relayhost and the live relay lines. */
    private function mainCfAfterRerun(string $envText, string $relayhost, string $live): string
    {
        $dir = sys_get_temp_dir() . '/ks-relay-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents("$dir/env", $envText);
        file_put_contents("$dir/template", "myhostname = @HELO_NAME@\nsmtp_tls_security_level = may\nsmtp_tls_loglevel = 1\n");
        $out = $this->bash('set -euo pipefail; ENV_SRC=' . escapeshellarg("$dir/env") . '; STAMP=1; HELO_NAME=mail.example.com; '
            . 'PUBLIC_HOST=x; BIND_ADDRESS=x; API_BODY_MB=2; MTA_STS_MODE=testing; MTA_STS_MAX_AGE=1; note() { :; }' . "\n"
            . 'install() { cp "${@: -2:1}" "${@: -1}"; }' . "\n"
            . 'postconf() { if [[ $1 == -h ]]; then printf %s ' . escapeshellarg($relayhost) . '; else printf %s ' . escapeshellarg($live) . '; fi; }' . "\n"
            . $this->shellFunction('env_as_app') . $this->shellFunction('relay_lines') . $this->shellFunction('render')
            . 'render ' . escapeshellarg("$dir/template") . ' ' . escapeshellarg("$dir/main.cf") . ' 0644 root:root "$(relay_lines)"');
        $written = (string) @file_get_contents("$dir/main.cf");
        array_map('unlink', glob("$dir/*"));
        rmdir($dir);
        $this->assertNotSame('', $written, $out);
        return $written;
    }

    /** A re-run on an SES server must not leave Postfix delivering on its own (docs/providers.md). */
    public function testRewritingMainCfKeepsTheSesRelayLines(): void
    {
        $live = "relayhost = [email-smtp.eu-west-1.amazonaws.com]:587\nsmtp_sasl_auth_enable = yes\nsmtp_tls_security_level = encrypt";
        foreach (["KIPSEND_PROVIDER=ses\n", "KIPSEND_PROVIDER=\"SES\"\n"] as $env) {
            $this->assertSame(
                "myhostname = mail.example.com\nsmtp_tls_loglevel = 1\n$live\n",
                $this->mainCfAfterRerun($env, '[email-smtp.eu-west-1.amazonaws.com]:587', $live),
                $env,
            );
        }
    }

    /** Removing KIPSEND_PROVIDER is how a server goes back to delivering its own mail. */
    public function testRewritingMainCfKeepsNoRelayLinesWithoutSesOrARelayhost(): void
    {
        $template = "myhostname = mail.example.com\nsmtp_tls_security_level = may\nsmtp_tls_loglevel = 1\n";
        $live = "relayhost = [smtp.example.net]:587\nsmtp_tls_security_level = encrypt";
        foreach (['', "KIPSEND_PROVIDER=postfix\n", "KIPSEND_PROVIDER=acs\n"] as $env) {
            $this->assertSame($template, $this->mainCfAfterRerun($env, '[smtp.example.net]:587', $live), $env);
        }
        // A first install, or SES before the lines were added: nothing to keep.
        $this->assertSame($template, $this->mainCfAfterRerun("KIPSEND_PROVIDER=ses\n", '', 'smtp_tls_security_level = may'));
    }

    /** A smarthost set by hand is not ours to keep, but mail must not change route without a word. */
    public function testTheInstallerSaysWhenItRemovesASmarthost(): void
    {
        $run = fn(string $kept, string $relayhost): string => $this->bash('set -euo pipefail; STAMP=1; note() { printf "%s\\n" "$*"; }; '
            . 'postconf() { printf %s ' . escapeshellarg($relayhost) . '; }' . "\n"
            . $this->shellFunction('note_dropped_relay') . 'note_dropped_relay ' . escapeshellarg($kept));
        $said = $run('', '[smtp.isp.example]:587');
        $this->assertStringContainsString('[smtp.isp.example]:587', $said);
        $this->assertStringContainsString('/etc/postfix/main.cf.kipsend-bak-1.bak', $said);
        $this->assertSame('', $run('', ''));
        $this->assertSame('', $run('relayhost = [smtp.isp.example]:587', '[smtp.isp.example]:587'));
        $this->assertMatchesRegularExpression(
            '~^note_dropped_relay "\$RELAY_LINES"\n(?:.*\n)*?render "\$DEPLOY/postfix/main\.cf" ~m',
            $this->read('deploy/install.sh'),
        );
    }

    public function testTheInstallerHandsTheRelayLinesToTheMainCfItWrites(): void
    {
        $install = $this->read('deploy/install.sh');
        $this->assertMatchesRegularExpression(
            '~^RELAY_LINES=\$\(relay_lines\)\n(?:.*\n)*?render "\$DEPLOY/postfix/main\.cf" /etc/postfix/main\.cf 0644 root:root "\$RELAY_LINES"$~m',
            $install,
        );
        // The documented lines are the ones read back.
        $this->assertSame(1, preg_match('/^relay_lines\(\) \{.*?^\}/ms', $install, $f));
        $this->assertSame(1, preg_match('/^## Postfix Settings\n.*?^```\n(.*?)^```/ms', $this->read('docs/providers.md'), $d));
        preg_match_all('/^(\w+) =/m', $d[1], $names);
        $this->assertNotEmpty($names[1]);
        foreach ($names[1] as $name) $this->assertMatchesRegularExpression('/\b' . $name . '\b/', $f[0], $name);
    }

    public function testSmtpUserNamesAreMatchedLiterallyNotAsARegex(): void
    {
        if (trim((string) shell_exec('command -v bash')) === '') $this->markTestSkipped('needs bash');
        $src = $this->read('deploy/dovecot/kipsend-smtp-user');
        $this->assertStringNotContainsString('grep', $src);
        preg_match('/^has_user\(\).*$/m', $src, $h);
        preg_match('/^drop_user\(\) \{.*?^}/ms', $src, $d);
        $file = tempnam(sys_get_temp_dir(), 'ks-users');
        file_put_contents($file, "alice:{X}1\nabc:{X}2\n");
        // Install is root-only, so swap in a plain copy for the test.
        $drop = str_replace('install -m 0640 -o root -g dovecot "$tmp" "$FILE"', 'cp "$tmp" "$FILE"', $d[0]);
        $script = 'FILE=' . escapeshellarg($file) . '; ' . $h[0] . "\n" . $drop . "\n"
            . 'has_user a.c && echo DOTMATCH; has_user abc && echo EXACT; drop_user a.c; drop_user nobody; cat "$FILE"';
        $out = (string) shell_exec('bash -c ' . escapeshellarg($script) . ' 2>&1');
        unlink($file);
        $this->assertStringNotContainsString('DOTMATCH', $out);
        $this->assertStringContainsString('EXACT', $out);
        $this->assertStringContainsString('abc:{X}2', $out, 'a.c must not drop abc');
        $this->assertStringContainsString('alice:{X}1', $out);
    }

    public function testTheSendApiBodyLimitIsSmallAndCappedPerClientAddress(): void
    {
        $nginx = $this->read('deploy/nginx/kipsend.conf');
        preg_match('#location \^~ /v1/ \{(.*?)\n    \}#s', $nginx, $loc);
        $this->assertNotEmpty($loc, 'no /v1/ location');
        $this->assertStringContainsString('client_max_body_size @API_BODY_MB@m;', $loc[1]);
        $this->assertMatchesRegularExpression('/limit_conn\s+kipsend_conn\s+\d+;/', $loc[1]);
        $this->assertMatchesRegularExpression('/^limit_conn_zone \$binary_remote_addr zone=kipsend_conn:/m', $nginx);
        // php-fpm must not accept more than nginx lets through.
        $this->assertStringContainsString('php_admin_value[post_max_size] = @API_BODY_MB@M', $this->read('deploy/php-fpm/kipsend.conf'));
        $install = $this->read('deploy/install.sh');
        $this->assertStringContainsString('-e "s|@API_BODY_MB@|$API_BODY_MB|g"', $install);
        $this->assertMatchesRegularExpression('/^API_BODY_MB=\$\(api_body_mb\)$/m', $install);
        $api = $this->read('docs/api.md');
        $this->assertStringContainsString('2 MB', $api);
        $this->assertStringContainsString('8 MB', $api);
    }

    /**
     * Env file text, and the value the pool's processes get from it: systemd drops the spaces
     * and quotes around a value, and the last line for a name wins.
     *
     * @return list<array{string,?string}>
     */
    private static function attachmentFlagLines(): array
    {
        $cases = [['', null], ["#KIPSEND_ATTACHMENTS=1\n", null], ["XKIPSEND_ATTACHMENTS=1\n", null]];
        $name = 'KIPSEND_ATTACHMENTS=';
        foreach (['1', 'true', 'yes', 'on', 'TRUE', 'Yes', 'On', 'tRuE', '', '0', 'false', 'no', 'off', '2', '11', 'enabled', 'o n', 'on # note', '*'] as $v) {
            $cases[] = [$name . $v . "\n", $v];
        }
        foreach (['on', 'Yes', '1', 'off', '0'] as $v) {
            $cases[] = ["$name'$v'\n", $v];
            $cases[] = ["$name\"$v\"\n", $v];
            $cases[] = ["$name  $v \t\n", $v];
            $cases[] = ["$name' $v '\n", " $v "];
            $cases[] = ["$name\" $v\t\" \n", " $v\t"];
            $cases[] = [$name . $v . "\r\n", $v];
        }
        $cases[] = [$name . "on\n" . $name . "0\n", '0'];
        $cases[] = [$name . "0\n" . $name . "on\n", 'on'];
        $cases[] = ["  {$name}on\n", 'on'];
        return $cases;
    }

    /** The installer must size the limit for exactly the values that turn the flag on in config.php. */
    public function testTheInstallerReadsTheAttachmentsFlagAsTheAppDoes(): void
    {
        if (trim((string) shell_exec('command -v bash')) === '') $this->markTestSkipped('needs bash');
        $function = $this->shellFunction('env_as_app') . $this->shellFunction('flag_on') . $this->shellFunction('api_body_mb');
        $env = tempnam(sys_get_temp_dir(), 'ks-env');
        $before = getenv('KIPSEND_ATTACHMENTS');
        try {
            foreach (self::attachmentFlagLines() as [$text, $seen]) {
                putenv($seen === null ? 'KIPSEND_ATTACHMENTS' : "KIPSEND_ATTACHMENTS=$seen");
                $expected = (require $this->root . '/config.php')['kipsend']['attachments'] ? '8' : '2';
                file_put_contents($env, "KIPSEND_SECRET=x\n" . $text);
                $script = 'set -euo pipefail; ENV_SRC=' . escapeshellarg($env) . "\n" . $function . 'api_body_mb';
                $this->assertSame("$expected\n", (string) shell_exec('bash -c ' . escapeshellarg($script) . ' 2>&1'), json_encode($text));
            }
        } finally {
            unlink($env);
            putenv($before === false ? 'KIPSEND_ATTACHMENTS' : "KIPSEND_ATTACHMENTS=$before");
        }
    }

    /** The suppression export holds the whole CSV in memory (103 MB at 600,000 addresses), so the pool gets more than the stock 128 MB. */
    public function testThePoolMemoryLimitIs256M(): void
    {
        $this->assertStringContainsString('php_admin_value[memory_limit] = 256M', $this->read('deploy/php-fpm/kipsend.conf'));
    }

    public function testApplyScriptLogsNoControlCharactersFromABadLine(): void
    {
        $src = (string) file_get_contents($this->root . '/deploy/bin/kipsend-apply');
        $this->assertSame(1, preg_match('/^short\(\) \{.*\}$/m', $src, $m), 'short() not found');
        $script = $m[0] . "\nshort \"\$(printf 'ok\\033[2Jx\\rbad\\tend\\nsecond')\"";
        $out = (string) shell_exec('bash -c ' . escapeshellarg($script));
        $this->assertSame('ok[2Jxbadend', $out);
    }

    /** bash trims a pattern in quadratic time, so one long line from the app user could stall the root helper. */
    public function testApplyScriptQuotesAVeryLongBadLineAtOnce(): void
    {
        $src = (string) file_get_contents($this->root . '/deploy/bin/kipsend-apply');
        $this->assertSame(1, preg_match('/^short\(\) \{.*\}$/m', $src, $m), 'short() not found');
        $script = $m[0] . "\nline=\$(head -c 200000 /dev/zero | tr '\\0' '@')\nshort \"\$line\"";
        $start = microtime(true);
        $out = (string) shell_exec('LANG=C.UTF-8 LC_ALL=C.UTF-8 bash -c ' . escapeshellarg($script));
        $this->assertSame(str_repeat('@', 60), $out);
        $this->assertLessThan(3.0, microtime(true) - $start);
    }

    public function testOnlyTheMainSiteIsTheDefaultServer(): void
    {
        $main = $this->read('deploy/nginx/kipsend.conf');
        foreach (['listen 80 default_server;', 'listen [::]:80 default_server;', 'listen 443 ssl http2 default_server;', 'listen [::]:443 ssl http2 default_server;'] as $line) {
            $this->assertStringContainsString("    $line\n", $main);
        }
        $bootstrap = $this->read('deploy/nginx/kipsend-bootstrap.conf');
        $this->assertStringContainsString("    listen 80 default_server;\n    listen [::]:80 default_server;\n", $bootstrap);
        $policy = $this->read('deploy/nginx/kipsend-mta-sts.conf');
        $this->assertDoesNotMatchRegularExpression('/^[^#\n]*default_server/m', $policy);
        // The order nginx reads them in is why the marks above are needed.
        $this->assertLessThan(0, strcmp('kipsend-mta-sts.conf', 'kipsend.conf'));
    }

    public function testThePolicySiteServesOneFileAndNothingElse(): void
    {
        $policy = $this->read('deploy/nginx/kipsend-mta-sts.conf');
        $this->assertStringContainsString("    listen 443 ssl http2;\n    listen [::]:443 ssl http2;\n", $policy);
        $this->assertStringContainsString('server_name ~^mta-sts\\.;', $policy);
        foreach (['fullchain.pem', 'privkey.pem'] as $f) $this->assertStringContainsString("/etc/letsencrypt/live/kipsend-mta-sts/$f;", $policy);
        preg_match_all('/^\s*location\s+(.+?)\s*\{/m', $policy, $m);
        $this->assertSame(['= /.well-known/mta-sts.txt', '/'], $m[1]);
        $this->assertMatchesRegularExpression('#location / \{\s*return 404;\s*\}#', $policy);
        $this->assertStringContainsString('default_type text/plain;', $policy);
        $this->assertStringNotContainsString('limit_req', $policy, 'the zones are defined in a file the bootstrap site lacks');
    }

    /** Env file lines for one setting, and the value the pool's processes get (see attachmentFlagLines). */
    private static function settingLines(string $name, array $values): array
    {
        $cases = [['', null], ["#$name=enforce\n", null], ["X$name=enforce\n", null]];
        foreach ($values as $v) {
            $cases[] = ["$name=$v\n", $v];
            $cases[] = ["$name='$v'\n", $v];
            $cases[] = ["$name=\" $v\t\" \n", " $v\t"];
            $cases[] = ["  $name=$v\r\n", $v];
        }
        $cases[] = ["$name=enforce\n$name=none\n", 'none'];
        $cases[] = ["$name=none\n$name=on\n", 'on'];
        return $cases;
    }

    /** Runs a shell script and returns everything it printed. */
    private function bash(string $script): string
    {
        if (trim((string) shell_exec('command -v bash')) === '') $this->markTestSkipped('needs bash');
        return (string) shell_exec('bash -c ' . escapeshellarg($script) . ' 2>&1');
    }

    /** The settings config.php reads with exactly these variables set, then the old ones restored. */
    private function configWith(array $env): array
    {
        $before = [];
        foreach ($env as $name => $value) {
            $before[$name] = getenv($name);
            putenv($value === null ? $name : "$name=$value");
        }
        try {
            return (require $this->root . '/config.php')['kipsend'];
        } finally {
            foreach ($before as $name => $value) putenv($value === false ? $name : "$name=$value");
        }
    }

    private function mtaStsReaders(string $envText): string
    {
        $env = tempnam(sys_get_temp_dir(), 'ks-env');
        file_put_contents($env, $envText);
        $script = 'set -euo pipefail; ENV_SRC=' . escapeshellarg($env) . "\n";
        foreach (['env_as_app', 'flag_on', 'mta_sts_on', 'mta_sts_mode', 'mta_sts_max_age'] as $f) $script .= $this->shellFunction($f);
        $out = $this->bash($script . 'if mta_sts_on; then echo on; else echo off; fi; m=$(mta_sts_mode); echo "$m $(mta_sts_max_age "$m")"');
        unlink($env);
        return $out;
    }

    /** The served file must agree with the DNS id the app computes, so both read the settings alike. */
    public function testTheInstallerReadsTheMtaStsSettingsAsTheAppDoes(): void
    {
        $flags = ['1', 'true', 'yes', 'on', 'TRUE', 'On', '', '0', 'off', 'false', 'enabled'];
        foreach (self::settingLines('KIPSEND_MTA_STS', $flags) as [$text, $seen]) {
            $on = $this->configWith(['KIPSEND_MTA_STS' => $seen])['mta_sts'];
            $this->assertStringStartsWith($on ? "on\n" : "off\n", $this->mtaStsReaders($text), json_encode($text));
        }
        $modes = ['testing', 'enforce', 'none', 'ENFORCE', 'None', '', '0', 'enforced', 'en force', 'bogus', '*'];
        foreach (self::settingLines('KIPSEND_MTA_STS_MODE', $modes) as [$text, $seen]) {
            $mode = \App\Mail\MtaSts::mode($this->configWith(['KIPSEND_MTA_STS_MODE' => $seen])['mta_sts_mode']);
            $this->assertSame("off\n$mode " . \App\Mail\MtaSts::maxAge($mode) . "\n", $this->mtaStsReaders($text), json_encode($text));
        }
    }

    public function testARelayProviderTurnsTheMtaStsSiteOff(): void
    {
        foreach (['ses' => 'off', 'ACS' => 'off', 'postfix' => 'on', '' => 'on'] as $provider => $expected) {
            $out = $this->mtaStsReaders("KIPSEND_MTA_STS=on\nKIPSEND_PROVIDER=$provider\n");
            $this->assertStringStartsWith("$expected\n", $out, "provider '$provider'");
        }
    }

    public function testTheRenderedPolicyMatchesTheDnsRecord(): void
    {
        foreach (['testing' => 86400, 'enforce' => 604800, 'none' => 86400] as $mode => $age) {
            $out = tempnam(sys_get_temp_dir(), 'ks-sts');
            unlink($out);
            $this->bash('set -euo pipefail; note() { :; }; die() { echo "$*"; exit 1; }; install() { cp "${@: -2:1}" "${@: -1}"; }' . "\n"
                . "HELO_NAME=mail.example.com; PUBLIC_HOST=send.example.com; BIND_ADDRESS=; API_BODY_MB=2; STAMP=x; MTA_STS_MODE=$mode; MTA_STS_MAX_AGE=$age\n"
                . $this->shellFunction('render') . 'render ' . escapeshellarg($this->root . '/deploy/nginx/kipsend-mta-sts.conf') . ' ' . escapeshellarg($out) . ' 0644 root:root');
            $this->assertFileExists($out);
            $conf = (string) file_get_contents($out);
            unlink($out);
            $this->assertSame(1, preg_match('/return 200 "([^"]*)";/', $conf, $m), 'no policy body');
            // nginx turns \r and \n in a quoted string into the control characters.
            $this->assertSame("version: STSv1\r\nmode: $mode\r\nmx: mail.example.com\r\nmax_age: $age\r\n", strtr($m[1], ['\\r' => "\r", '\\n' => "\n"]));
            $this->assertSame(\App\Mail\MtaSts::id($mode, 'mail.example.com'), substr(hash('sha256', "$mode\nmail.example.com\n$age"), 0, 16));
        }
        $install = $this->read('deploy/install.sh');
        $this->assertMatchesRegularExpression('/^MTA_STS_MODE=\$\(mta_sts_mode\)$/m', $install);
        $this->assertMatchesRegularExpression('/^MTA_STS_MAX_AGE=\$\(mta_sts_max_age "\$MTA_STS_MODE"\)$/m', $install);
    }

    /**
     * Runs the installer's own mta_sts_site in a scratch tree.
     *
     * @return array{string,bool} what it printed, and whether the site is enabled afterwards
     */
    private function runMtaStsSite(bool $on, bool $cert, bool $linked, ?string $domains = null, bool $listIsLink = false): array
    {
        $dir = sys_get_temp_dir() . '/ks-sts-' . bin2hex(random_bytes(4));
        foreach (['nginx/sites-available', 'nginx/sites-enabled', 'live/kipsend-mta-sts', 'data/postfix'] as $d) mkdir("$dir/$d", 0755, true);
        $link = "$dir/nginx/sites-enabled/kipsend-mta-sts.conf";
        if ($linked) symlink("$dir/nginx/sites-available/kipsend-mta-sts.conf", $link);
        if ($cert) touch("$dir/live/kipsend-mta-sts/fullchain.pem");
        $list = "$dir/data/postfix/kipsend-bounce-domains";
        if ($domains !== null) {
            file_put_contents($listIsLink ? "$dir/elsewhere" : $list, $domains);
            if ($listIsLink) symlink("$dir/elsewhere", $list);
        }
        $out = $this->bash('set -euo pipefail; note() { echo "NOTE $*"; }; render() { echo "RENDER ${1##*/} ${2#' . $dir . '/}"; : >"$2"; }' . "\n"
            . 'DEPLOY=/x; SEED_BOUNCE_DOMAINS="seed.example.com"; host_re=' . escapeshellarg('^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$') . "\n"
            . "NGINX_DIR=$dir/nginx; LE_LIVE=$dir/live; DATA_DIR=$dir/data\n"
            . 'mta_sts_on() { ' . ($on ? 'true' : 'false') . "; }\n" . $this->shellFunction('mta_sts_site') . 'mta_sts_site; echo END');
        $enabled = is_link($link);
        $this->bash('rm -rf ' . escapeshellarg($dir));
        $this->assertStringContainsString('END', $out);
        return [$out, $enabled];
    }

    public function testTheInstallerLinksThePolicySiteOnlyWithTheFlagAndACertificate(): void
    {
        [$out, $enabled] = $this->runMtaStsSite(on: true, cert: true, linked: false);
        $this->assertStringContainsString('RENDER kipsend-mta-sts.conf nginx/sites-available/kipsend-mta-sts.conf', $out);
        $this->assertTrue($enabled);
        $this->assertStringNotContainsString('certbot', $out);

        // No certificate: a link left from before would make nginx -t fail.
        [$out, $enabled] = $this->runMtaStsSite(on: true, cert: false, linked: true, domains: "bounces.example.com\nb.example.net\n\nbad name; rm\n");
        $this->assertFalse($enabled);
        $this->assertStringNotContainsString('RENDER', $out);
        $this->assertStringContainsString('WARNING', $out);
        $this->assertStringContainsString('certbot certonly --webroot -w /var/www/certbot --cert-name kipsend-mta-sts -d mta-sts.bounces.example.com -d mta-sts.b.example.net --email', $out);
        $this->assertStringNotContainsString('rm', str_replace('--', '', (string) strstr($out, '-d mta-sts')));

        [$out, $enabled] = $this->runMtaStsSite(on: false, cert: true, linked: true);
        $this->assertFalse($enabled);
        $this->assertStringNotContainsString('RENDER', $out);
        $this->assertStringNotContainsString('certbot', $out);
    }

    public function testTheCertificateCommandNeverReadsALinkedListAndFallsBackToTheSeed(): void
    {
        [$out] = $this->runMtaStsSite(on: true, cert: false, linked: false, domains: "private.example.com\n", listIsLink: true);
        $this->assertStringNotContainsString('private.example.com', $out);
        $this->assertStringContainsString('-d mta-sts.seed.example.com', $out);
    }

    public function testTheInstallerRunsTheMtaStsStepAndNeverRunsCertbot(): void
    {
        $install = $this->read('deploy/install.sh');
        $this->assertMatchesRegularExpression('/^mta_sts_site$/m', $install);
        $this->assertDoesNotMatchRegularExpression('/^\s*certbot /m', preg_replace('/^.*<<NEXT$.*?^NEXT$/ms', '', $install));
    }

    public function testTheEnvExampleSaysWhatTurningMtaStsOnNeeds(): void
    {
        $example = $this->read('deploy/env.example');
        foreach (['#KIPSEND_MTA_STS=', '#KIPSEND_MTA_STS_MODE=testing', 'kipsend-mta-sts', 're-run install.sh'] as $text) {
            $this->assertStringContainsString($text, $example);
        }
    }

    public function testVerifyAsksTheAppWhetherAndWhatToCheck(): void
    {
        $this->assertSame(1, preg_match("/^MTA_STS_PHP='([^']+)'$/m", $this->read('deploy/verify.sh'), $m), 'MTA_STS_PHP not found');
        $run = fn (string $env): string => (string) shell_exec('cd ' . escapeshellarg($this->root) . " && env $env " . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($m[1]) . ' 2>&1');
        $this->assertSame('enforce 604800 mail.example.com', $run('KIPSEND_MTA_STS=on KIPSEND_MTA_STS_MODE=Enforce KIPSEND_PROVIDER=postfix KIPSEND_HELO_NAME=mail.example.com'));
        $this->assertSame('', $run('KIPSEND_MTA_STS=off KIPSEND_PROVIDER=postfix'));
        $this->assertSame('', $run('KIPSEND_MTA_STS=on KIPSEND_PROVIDER=ses'));
    }

    /** Runs verify.sh's own policy and STARTTLS check with a fake curl and openssl. */
    private function runVerifyMtaSts(string $answer, int $curlStatus = 0, int $tlsStatus = 0, ?string $domains = "bounces.example.com\n", bool $linked = false): string
    {
        $this->assertSame(1, preg_match('/^check_mta_sts\(\) \{.*?^\}/ms', $this->read('deploy/verify.sh'), $m), 'check_mta_sts() not found');
        [$dir, $list] = $this->bounceList((string) $domains, $linked);
        $out = $this->bash('set -uo pipefail; pass() { echo "PASS $*"; }; warn() { echo "WARN $*"; }; fail() { echo "FAIL $*"; }' . "\n"
            . 'curl() { echo "CURL $*" >&2; printf ' . escapeshellarg($answer) . "; return $curlStatus; }\n"
            . 'timeout() { shift; "$@"; }; openssl() { echo "OPENSSL $*" >>' . escapeshellarg("$list.calls") . "; return $tlsStatus; }\n"
            . 'BOUNCE_LIST=' . escapeshellarg($list) . "\n" . $this->readBounceList() . $m[0] . "\ncheck_mta_sts enforce 604800 mail.example.com");
        $out .= (string) @file_get_contents("$list.calls");
        array_map('unlink', glob("$dir/*"));
        rmdir($dir);
        return $out;
    }

    /** @return array{0:string,1:string} the scratch directory and the list path in it */
    private function bounceList(string $domains, bool $linked): array
    {
        $dir = sys_get_temp_dir() . '/ks-bd-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($linked ? "$dir/target" : "$dir/list", $domains);
        if ($linked) symlink("$dir/target", "$dir/list");
        return [$dir, "$dir/list"];
    }

    /** The reader of verify.sh plus the call the script makes to it. */
    private function readBounceList(): string
    {
        return preg_match('/^read_bounce_list\(\) \{.*?^\}/ms', $this->read('deploy/verify.sh'), $m) === 1 ? $m[0] . "\nread_bounce_list\n" : '';
    }

    private function runVerifyBounceMap(string $domains, bool $linked = false): string
    {
        $this->assertSame(1, preg_match('/^check_bounce_map\(\) \{.*?^\}/ms', $this->read('deploy/verify.sh'), $m), 'check_bounce_map() not found');
        [$dir, $list] = $this->bounceList($domains, $linked);
        $out = $this->bash('set -uo pipefail; pass() { echo "PASS $*"; }; warn() { echo "WARN $*"; }; fail() { echo "FAIL $*"; }' . "\n"
            . 'postmap() { echo "POSTMAP $2" >>' . escapeshellarg("$dir/calls") . "; echo kipsend-bounce:; }\n"
            . 'BOUNCE_LIST=' . escapeshellarg($list) . "\n" . $this->readBounceList() . $m[0] . "\ncheck_bounce_map");
        $out .= (string) @file_get_contents("$dir/calls");
        array_map('unlink', glob("$dir/*"));
        rmdir($dir);
        return $out;
    }

    /** The app owns the list and verify.sh runs as root. */
    public function testVerifyReadsTheBounceListOnlyWhenItIsPlainAndOnlyHostNames(): void
    {
        // The list is read once, before both loops that use it.
        $this->assertMatchesRegularExpression('/^read_bounce_list\ncheck_bounce_map$.*check_mta_sts "\$sts_mode"/ms', $this->read('deploy/verify.sh'));
        $good = 'version: STSv1\r\nmode: enforce\r\nmx: mail.example.com\r\nmax_age: 604800\r\n\n200';
        $domains = "bounces.example.com\n/etc/shadow secret\n-x.example\n";
        $map = $this->runVerifyBounceMap($domains);
        $this->assertStringContainsString('POSTMAP bounces.example.com', $map);
        foreach ([$map, $this->runVerifyMtaSts($good, domains: $domains)] as $out) {
            $this->assertStringContainsString('FAIL', $out);
            $this->assertStringNotContainsString('shadow', $out);
            $this->assertStringNotContainsString('-x.example', $out);
        }
        foreach ([$this->runVerifyBounceMap("bounces.example.com\n", true), $this->runVerifyMtaSts($good, domains: "bounces.example.com\n", linked: true)] as $out) {
            $this->assertStringContainsString('FAIL', $out);
            $this->assertStringNotContainsString('POSTMAP', $out);
            $this->assertStringNotContainsString('CURL', $out);
        }
        // A refused list is reported once. It is not also an empty one.
        foreach ([["bounces.example.com\n", true], ["/etc/shadow secret\n", false]] as [$refused, $linked]) {
            foreach ([$this->runVerifyBounceMap($refused, $linked), $this->runVerifyMtaSts($good, domains: $refused, linked: $linked)] as $out) {
                $this->assertStringContainsString('FAIL', $out);
                $this->assertStringNotContainsString('no bounce domains', $out);
            }
        }
        foreach ([$this->runVerifyBounceMap(''), $this->runVerifyMtaSts($good, domains: '')] as $out) {
            $this->assertStringContainsString('no bounce domains', $out);
        }
    }

    public function testVerifyChecksEveryPolicyUrlAndTheMailServerCertificate(): void
    {
        $good = 'version: STSv1\r\nmode: enforce\r\nmx: mail.example.com\r\nmax_age: 604800\r\n\n200';
        $out = $this->runVerifyMtaSts($good, domains: "bounces.example.com\nb.example.net\n");
        foreach (['bounces.example.com', 'b.example.net'] as $d) {
            $this->assertStringContainsString("--resolve mta-sts.$d:443:127.0.0.1 https://mta-sts.$d/.well-known/mta-sts.txt", $out);
            $this->assertStringContainsString("PASS https://mta-sts.$d/", $out);
        }
        $this->assertDoesNotMatchRegularExpression('/CURL .*(\s-\w*k\w*\s|--insecure)/', $out, 'senders validate the certificate, so must we');
        $this->assertStringContainsString('-starttls smtp -servername mail.example.com -verify_hostname mail.example.com -verify_return_error', $out);
        $this->assertStringNotContainsString('FAIL', $out);

        foreach ([str_replace('mode: enforce', 'mode: testing', $good), str_replace('604800', '86400', $good), str_replace('200', '404', $good)] as $bad) {
            $this->assertStringContainsString('FAIL https://mta-sts.bounces.example.com/', $this->runVerifyMtaSts($bad), $bad);
        }
        $this->assertStringContainsString('FAIL https://mta-sts.', $this->runVerifyMtaSts("\n000", curlStatus: 60));
        $this->assertMatchesRegularExpression('/^FAIL port 25 /m', $this->runVerifyMtaSts($good, tlsStatus: 1));
        $out = $this->runVerifyMtaSts($good, domains: '');
        $this->assertStringContainsString('WARN', $out);
        $this->assertStringContainsString('PASS port 25', $out);
    }

    public function testTheShellScriptsParse(): void
    {
        foreach (['deploy/install.sh', 'deploy/verify.sh'] as $f) {
            $this->assertSame('', $this->bash('bash -n ' . escapeshellarg($this->root . '/' . $f)), $f);
        }
    }

    /** apt-cache writes line by line, so a reader that quits at the first match kills it (SIGPIPE). */
    public function testThePhpPackageCheckReadsAllOfAptsAnswer(): void
    {
        $check = fn (string $candidate): string => $this->bash('set -euo pipefail; apt-cache() { printf "  Candidate: ' . $candidate . '\n"; head -c 200000 /dev/zero | tr "\0" x; }' . "\n"
            . $this->shellFunction('has_candidate') . 'has_candidate php8.3-cli && echo yes || echo no');
        $this->assertSame("yes\n", $check('8.3.6-0ubuntu0.24.04.5'));
        $this->assertSame("no\n", $check('(none)'));
    }

    public function testNoScriptPipesIntoAGrepThatStopsReadingEarly(): void
    {
        foreach (['deploy/install.sh', 'deploy/verify.sh'] as $f) {
            $this->assertDoesNotMatchRegularExpression('/(?<!\|)\|(?!\|)\s*grep\s+-[a-zA-Z]*q/', $this->read($f), "$f: under pipefail the writer can die of SIGPIPE, so a match reads as a failure");
        }
    }

    public function testVerifyFailsWhenPostfixCheckDiesOrWarns(): void
    {
        $run = fn (string $postfix): string => $this->bash('set -uo pipefail; pass() { echo "PASS $*"; }; fail() { echo "FAIL $*"; }' . "\n"
            . "postfix() { $postfix; }\n" . $this->shellFunction('check_postfix', 'deploy/verify.sh') . 'check_postfix');
        $this->assertStringStartsWith('PASS', $run('return 0'));
        foreach (['echo "postfix: fatal: chdir" >&2; return 1', 'echo "postfix: warning: x"', 'return 1'] as $bad) {
            $this->assertStringStartsWith('FAIL', $run($bad), $bad);
        }
    }

    /**
     * Postfix splits master.cf on white space, so a space inside an override makes a second argument
     * and smtpd dies on every connection.
     */
    public function testEverySmtpdOverrideInMasterCfIsOneArgument(): void
    {
        $entries = [];
        foreach (explode("\n", $this->read('deploy/postfix/master.cf')) as $line) {
            if ($line === '' || str_starts_with(ltrim($line), '#')) continue;
            if (ctype_space($line[0])) $entries[array_key_last($entries)] .= " $line";
            else $entries[] = $line;
        }
        $checked = [];
        foreach ($entries as $entry) {
            $words = preg_split('/\s+/', trim($entry));
            if ($words[7] !== 'smtpd') continue;
            foreach (array_chunk(array_slice($words, 8), 2) as $pair) {
                $this->assertSame('-o', $pair[0], "$words[0]: stray argument '$pair[0]'");
                $this->assertMatchesRegularExpression('/^[a-z0-9_]+=/', $pair[1] ?? '', "$words[0]: -o needs name=value");
            }
            $checked[] = $words[0];
        }
        $this->assertSame(['smtp', 'submission'], $checked);
    }

    /** Postfix logs the sender and Message-ID of inbound mail too, and the app reads that log. */
    public function testMailFromOutsideCannotWriteLogLinesAboutOurMessages(): void
    {
        $main = $this->read('deploy/postfix/main.cf');
        // Long ids are never reused, so an old link cannot swallow a new message.
        $this->assertMatchesRegularExpression('/^enable_long_queue_ids = yes$/m', $main);

        $this->assertSame(1, preg_match('#^smtpd_sender_restrictions = permit_mynetworks, permit_sasl_authenticated, check_sender_access regexp:\{\{/(.+)/ REJECT\}\}$#m', $main, $m));
        $ours = '/' . $m[1] . '/i';
        $this->assertMatchesRegularExpression($ours, 'bounce+msg_000000000000000000000001@bounces.example.com');
        $this->assertMatchesRegularExpression($ours, 'BOUNCE+MSG_00000000000000000000000A@bounces.example.com');
        foreach (['', 'bounce@example.com', 'mailer-daemon@example.com', 'x-bounce+msg_01@example.com'] as $other) {
            $this->assertDoesNotMatchRegularExpression($ours, $other);
        }

        $master = $this->read('deploy/postfix/master.cf');
        $this->assertSame(1, preg_match('/^smtp\s+inet\s.*\n((?:\s+-o .*\n)+)/m', $master, $port25));
        $this->assertSame(1, preg_match('/^\s+-o cleanup_service_name=([a-z-]+)$/m', $port25[1], $c), 'port 25 needs its own cleanup service');
        $this->assertSame(1, preg_match('/^' . $c[1] . '\s+unix\s+n\s.*\scleanup\n\s+-o syslog_name=([a-z-]+)$/m', $master, $n));
        $line = "Nov  7 09:00:00 mail1 $n[1]/cleanup[1]: 4YBzK91k2Mz9rPn: message-id=<msg_000000000000000000000001@x.test>";
        $this->assertSame([], (new \App\Mail\Bounce\LogParser(strtotime('2026-11-08 00:00:00 UTC')))->parse($line));
    }

    /** nginx refuses a larger body before PHP sees it, so the upload form's own limit has to fit. */
    public function testTheSuppressionUploadFitsThroughTheWebServer(): void
    {
        $conf = $this->read('deploy/nginx/kipsend.conf');
        $this->assertSame(1, preg_match('#^    location = /suppressions/import \{\n(.*?)^    \}#ms', $conf, $loc), 'the upload needs its own location');
        $this->assertSame(1, preg_match('/client_max_body_size (\d+)m;/', $loc[1], $m));
        $limit = (int) $m[1] * 1024 * 1024;
        // The file plus the multipart envelope and the token.
        $this->assertGreaterThan(\App\Dashboard\SuppressionList::MAX_IMPORT_BYTES + 4096, $limit);
        // post_max_size is never under 2 MB (api_body_mb), and PHP drops the whole form over it.
        $this->assertLessThanOrEqual(2 * 1024 * 1024, $limit);
        $this->assertStringContainsString('include snippets/kipsend-fastcgi.conf;', $loc[1]);
        $this->assertStringContainsString('limit_req zone=kipsend_web', $loc[1]);
    }

    public function testTheRootHelperRefusesAFileThatIsNotPlainText(): void
    {
        if (trim((string) shell_exec('command -v bash')) === '') $this->markTestSkipped('needs bash');
        $src = $this->read('deploy/bin/kipsend-apply');
        preg_match('/^file_id\(\).*$/m', $src, $f);
        preg_match('/^safe_cat\(\).*?^}/ms', $src, $s);
        $path = (string) tempnam(sys_get_temp_dir(), 'ks-apply');
        $run = function (string $body) use ($path, $f, $s): array {
            file_put_contents($path, $body);
            $script = 'log() { echo "L:$*"; }; ' . $f[0] . "\n" . $s[0] . "\n"
                . 'safe_cat ' . escapeshellarg($path) . ' >' . escapeshellarg($path . '.copy') . '; echo "rc=$?"';
            return [$this->bash($script), (string) file_get_contents($path . '.copy')];
        };

        // One NUL or broken byte and grep calls the file binary: it prints no line, so a bad one passes.
        foreach (["#\0\nexample.com BCC x@evil.example\n", "\xff\n*  smtp:[evil.example]\n", "fine\r\n"] as $body) {
            [$said, $copy] = $run($body);
            $this->assertStringContainsString('not plain text', $said, bin2hex($body));
            $this->assertStringContainsString('rc=1', $said);
            $this->assertSame('', $copy);
        }
        $plain = "# a comment\n\tvalue = 1 ~\n";
        [$said, $copy] = $run($plain);
        $this->assertSame("rc=0\n", $said);
        $this->assertSame($plain, $copy);
        unlink($path); unlink($path . '.copy');
    }

    public function testAnEmptyBounceListStillBuildsAnEmptyMap(): void
    {
        if (trim((string) shell_exec('command -v bash')) === '') $this->markTestSkipped('needs bash');
        $dir = sys_get_temp_dir() . '/ks-bounce-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $function = $this->applyHelpers()
            . str_replace('/etc/postfix/bounce_domains', "$dir/map", $this->shellFunction('apply_bounce_domains', 'deploy/bin/kipsend-apply'));
        $stubs = 'set -euo pipefail; safe_cat() { cat "$1"; }; short() { echo "$1"; }; log() { echo "L:$*"; }; postmap() { :; }; service_active() { return 1; }; '
            . 'install() { cp "${@: -2:1}" "${@: -1}"; }; FRAG=' . $dir . '; work=' . $dir . "\n";
        foreach (["# none yet\n" => '', "# one\nx.example.com\n" => "x.example.com kipsend-bounce:\n"] as $list => $rows) {
            file_put_contents("$dir/kipsend-bounce-domains", $list);
            $out = $this->bash($stubs . $function . 'apply_bounce_domains; echo "rc=$?"');
            $this->assertStringContainsString('rc=0', $out, $list);
            $this->assertStringEndsWith("Do not edit.\n$rows", (string) file_get_contents("$dir/map"));
        }
        $this->bash('rm -rf ' . escapeshellarg($dir));
    }

    public function testTheVerifyScriptReadsQuotedSettings(): void
    {
        $verify = $this->read('deploy/verify.sh');
        $env = tempnam(sys_get_temp_dir(), 'ks-env');
        preg_match_all('/^.*(?:pc myhostname|^host=|\|\| host=).*$/m', $verify, $lines);
        $this->assertCount(3, $lines[0]);
        $script = 'set -uo pipefail; pass() { echo PASS; }; fail() { echo "FAIL $*"; }; pc() { echo mail.example.com; }; ENV_FILE=' . escapeshellarg($env) . "\n"
            . $this->shellFunction('envval', 'deploy/verify.sh') . implode("\n", $lines[0]) . "\n" . 'echo "host=$host"';
        foreach (['', "'", '"'] as $q) {
            file_put_contents($env, "KIPSEND_HELO_NAME={$q}mail.example.com{$q}\nKIPSEND_PUBLIC_HOST={$q}send.example.com{$q}\nKIP_BASE_URL={$q}https://base.example.com{$q}\n");
            $this->assertSame("PASS\nhost=send.example.com\n", $this->bash($script), "quote $q");
            file_put_contents($env, "KIPSEND_HELO_NAME=mail.example.com\nKIP_BASE_URL={$q}https://base.example.com/{$q}\n");
            $this->assertSame("PASS\nhost=base.example.com\n", $this->bash($script), "quote $q, no public host");
        }
        // A key set twice: systemd takes the later line, and so must the check.
        file_put_contents($env, "KIPSEND_HELO_NAME=old.example.com\nKIPSEND_PUBLIC_HOST=old.example.com\nKIPSEND_HELO_NAME=mail.example.com\nKIPSEND_PUBLIC_HOST=send.example.com\n");
        $this->assertSame("PASS\nhost=send.example.com\n", $this->bash($script));
        // No script line reads a setting on its own, where a second line would slip through.
        $this->assertDoesNotMatchRegularExpression('/grep -E \'\^KIP/', $verify);
        unlink($env);
    }

    /** A Unix socket made under umask 007 is 0770. Either mode lets the owner and group connect and nobody else. */
    public function testVerifyAcceptsTheSignerSocketAsOpenDkimMakesIt(): void
    {
        preg_match('/^.*socket is kipsend:postfix.*$/m', $this->read('deploy/verify.sh'), $line);
        $run = fn (string $stat): string => $this->bash('pass() { echo PASS; }; fail() { echo FAIL; }; SOCK=/x; stat() { echo ' . escapeshellarg($stat) . "; }\n" . $line[0]);
        foreach (['kipsend:postfix 660', 'kipsend:postfix 770'] as $good) $this->assertSame("PASS\n", $run($good), $good);
        foreach (['kipsend:postfix 666', 'kipsend:postfix 777', 'kipsend:postfix 640', 'kipsend:kipsend 660', ''] as $bad) {
            $this->assertSame("FAIL\n", $run($bad), $bad);
        }
    }

    /** The app owns the data folder. A link it plants must never steer what root creates or changes. */
    public function testTheInstallerWorksInsideTheDataFolderAsTheAppUser(): void
    {
        $dir = $this->scratch();
        $data = "$dir/data";
        mkdir($data);
        mkdir("$dir/outside", 0700);
        $this->stub("$dir/chown", 'echo "$@" >>' . escapeshellarg("$dir/chown.log"));
        $run = fn (): string => $this->bash('set -euo pipefail; die() { echo "DIE $*"; exit 1; }; runuser() { echo "AS $2"; shift 3; "$@"; }' . "\n"
            . 'PATH=' . escapeshellarg($dir) . ':$PATH; DATA_DIR=' . escapeshellarg($data) . "\n"
            . $this->shellFunction('prepare_data_dir') . 'prepare_data_dir');
        $mode = function (string $path): int { clearstatcache(); return fileperms($path) & 0777; };

        $this->assertSame("AS kipsend\n", $run());
        foreach (['data.sqlite', 'logs.sqlite', 'cache.sqlite', 'dkim/KeyTable', 'dkim/SigningTable'] as $f) {
            $this->assertSame(0600, $mode("$data/$f"), $f);
        }
        $this->assertSame(0700, $mode("$data/dkim"));
        $this->assertSame(0750, $mode("$data/postfix"));

        file_put_contents("$data/data.sqlite", 'rows');
        chmod("$data/data.sqlite", 0644);
        $run();
        $this->assertSame('rows', file_get_contents("$data/data.sqlite"));
        $this->assertSame(0600, $mode("$data/data.sqlite"));
        foreach (file("$dir/chown.log") as $call) $this->assertStringStartsWith('-h kipsend:kipsend ', $call, 'root hands back ownership without following links');

        array_map('unlink', glob("$data/dkim/*"));
        rmdir("$data/dkim");
        symlink("$dir/outside", "$data/dkim");
        $out = $run();
        $this->assertStringContainsString('dkim is a symbolic link', $out);
        $this->assertStringNotContainsString('AS ', $out);
        $this->assertSame([], glob("$dir/outside/*"));

        $rest = str_replace($this->shellFunction('prepare_data_dir'), '', $this->read('deploy/install.sh'));
        $this->assertDoesNotMatchRegularExpression('#\b(install|chown|chmod|mkdir|touch)\b[^\n]*\$\{?DATA_DIR\}?"?/#', $rest);
        $this->assertDoesNotMatchRegularExpression('#>\s*"?\$\{?DATA_DIR#', $rest);
        $this->assertMatchesRegularExpression('/mode 0600 and owned by `kipsend`/', $this->read('docs/deploy.md'));
        $this->remove($dir);
    }

    /** `install.sh --release` on a running server has no deploy/env: it keeps the installed settings. */
    public function testAnUpdateFromATarballKeepsTheInstalledSettings(): void
    {
        $dir = $this->scratch();
        mkdir("$dir/with");
        mkdir("$dir/without");
        touch("$dir/with/env");
        touch("$dir/installed");
        $pick = fn (string $deploy, string $installed, string $given = ''): string => $this->bash('set -euo pipefail; DEPLOY=' . escapeshellarg($deploy)
            . '; ENV_DEST=' . escapeshellarg($installed) . '; KIPSEND_ENV_FILE=' . escapeshellarg($given) . "\n" . $this->shellFunction('env_source') . 'env_source');
        $this->assertSame("$dir/with/env\n", $pick("$dir/with", "$dir/installed"));
        $this->assertSame("$dir/installed\n", $pick("$dir/without", "$dir/installed"));
        $this->assertSame("$dir/without/env\n", $pick("$dir/without", "$dir/absent"), 'a first install names the file to create');
        $this->assertSame("/given\n", $pick("$dir/with", "$dir/installed", '/given'));

        $this->assertSame(1, preg_match('/^# --- 4\..*?(?=^# --- 5\.)/ms', $this->read('deploy/install.sh'), $m), 'step 4 not found');
        $write = fn (string $src): string => $this->bash('set -euo pipefail; step() { :; }; note() { :; }; cp() { echo CP; }; install() { echo "INSTALL $*"; }; STAMP=1' . "\n"
            . 'ENV_SRC=' . escapeshellarg($src) . '; ENV_DEST=' . escapeshellarg("$dir/installed") . "\n" . $m[0]);
        $this->assertSame('', $write("$dir/installed"), 'install refuses to copy a file onto itself');
        $this->assertStringContainsString('INSTALL -m 0640 -o root -g kipsend', $write("$dir/with/env"));
        $this->remove($dir);
    }

    /** Without the server's settings bin/kipsend builds a second, empty set of databases in /opt/kipsend. */
    public function testTheOperatorCommandRunsAsTheAppUserWithTheServerSettings(): void
    {
        $this->assertStringContainsString('install -m 0755 "$DEPLOY/bin/kipsend" /usr/local/sbin/kipsend' . "\n", $this->read('deploy/install.sh'));
        $this->assertTrue(is_executable($this->root . '/deploy/bin/kipsend'));
        $dir = $this->scratch();
        mkdir("$dir/app");
        file_put_contents("$dir/env", "KIP_DATA_DIR='/data with space'\n");
        $this->stub("$dir/id", 'echo "$WHO"');
        $this->stub("$dir/runuser", 'echo "RUNUSER $*"');
        $this->stub("$dir/php", 'echo "PHP $PWD|$KIP_DATA_DIR"; printf "[%s]" "$@"');
        $this->stub("$dir/kipsend", '');
        file_put_contents("$dir/kipsend", str_replace(['/etc/kipsend/env', '/opt/kipsend', '/usr/bin/php'], ["$dir/env", "$dir/app", "$dir/php"], $this->read('deploy/bin/kipsend')));
        $run = fn (string $who): string => $this->bash('PATH=' . escapeshellarg($dir) . ':$PATH WHO=' . $who . ' ' . escapeshellarg("$dir/kipsend") . ' key:create "legacy site"');

        $this->assertSame("RUNUSER -u kipsend -- $dir/kipsend key:create legacy site\n", $run('root'));
        $this->assertSame("PHP $dir/app|/data with space\n[bin/kipsend][key:create][legacy site]", $run('kipsend'));
        $this->remove($dir);
    }

    /** bin/kip makes the logins, and run by hand it would miss the server's settings too. */
    public function testTheOperatorCommandMakesDashboardLoginsAndTheGuideSaysSo(): void
    {
        $dir = $this->scratch();
        mkdir("$dir/app");
        file_put_contents("$dir/env", "KIP_DATA_DIR=/data\n");
        $this->stub("$dir/id", 'echo kipsend');
        $this->stub("$dir/php", 'printf "[%s]" "$@"');
        $this->stub("$dir/kipsend", '');
        file_put_contents("$dir/kipsend", str_replace(['/etc/kipsend/env', '/opt/kipsend', '/usr/bin/php'], ["$dir/env", "$dir/app", "$dir/php"], $this->read('deploy/bin/kipsend')));
        $run = fn (string $args): string => $this->bash('PATH=' . escapeshellarg($dir) . ':$PATH ' . escapeshellarg("$dir/kipsend") . " $args");

        $this->assertSame('[bin/kip][user:create][you@example.com][--admin]', $run('user:create you@example.com --admin'));
        // Only that one command: the rest of bin/kip is for development.
        $this->assertSame('[bin/kipsend][migrate]', $run('migrate'));
        $this->assertStringContainsString('kipsend user:create you@example.com --admin', $this->read('docs/deploy.md'));
        $this->assertStringContainsString('kipsend user:create YOU@EXAMPLE.COM --admin', $this->read('deploy/install.sh'));
        $this->remove($dir);
    }

    public function testTheSystemResolvesThroughUnboundAndNotTheResolvedStub(): void
    {
        $dir = $this->scratch();
        try {
            mkdir("$dir/systemd");
            symlink('../run/systemd/resolve/stub-resolv.conf', "$dir/resolv.conf");
            $out = $this->bash('set -euo pipefail; note() { :; }; systemctl() { :; }; getent() { :; }; ' . $this->shellFunction('use_local_resolver')
                . 'use_local_resolver ' . escapeshellarg($dir) . '; echo DONE');
            $this->assertStringContainsString('DONE', $out);
            $this->assertFalse(is_link("$dir/resolv.conf"), 'the stub answers for our own name from the hostname');
            $this->assertStringContainsString("nameserver 127.0.0.1\n", file_get_contents("$dir/resolv.conf"));
            $this->assertStringContainsString('DNS=127.0.0.1', file_get_contents("$dir/systemd/resolved.conf.d/kipsend.conf"));
        } finally {
            $this->remove($dir);
        }

        [$update, $start] = explode('# --- 14. Start', $this->read('deploy/install.sh'), 2);
        $this->assertStringContainsString('use_local_resolver /etc', $start);
        $this->assertStringContainsString('use_local_resolver /etc', explode('# --- 13.', $update, 2)[1], 'a server started by an earlier release is switched on update');
        $this->assertStringContainsString('/etc/resolv.conf', $this->read('deploy/verify.sh'));
    }

    public function testTheServerStillResolvesItsOwnHostnameWithoutTheStub(): void
    {
        $dir = $this->scratch();
        try {
            $run = fn (string $getent): string => $this->bash('set -euo pipefail; note() { :; }; systemctl() { :; }; '
                . "hostname() { echo mail.example.com; }; getent() { $getent; }; " . $this->shellFunction('use_local_resolver')
                . 'use_local_resolver ' . escapeshellarg($dir));
            file_put_contents("$dir/hosts", "127.0.0.1 localhost\n");
            $run('return 0');
            $this->assertSame("127.0.0.1 localhost\n", file_get_contents("$dir/hosts"), 'a name that resolves is left alone');
            $run('return 2');
            $this->assertSame("127.0.0.1 localhost\n127.0.1.1 mail.example.com\n", file_get_contents("$dir/hosts"));
        } finally {
            $this->remove($dir);
        }
    }

    public function testTheDatabaseIsMigratedRightAfterTheNewCodeIsCopied(): void
    {
        // php-fpm serves the new files as soon as they land, and they need the new tables.
        $install = $this->read('deploy/install.sh');
        $migrate = strpos($install, "\napp_command warmup:status\n");
        $this->assertNotFalse($migrate);
        $this->assertGreaterThan(strpos($install, '# --- 4. Environment file'), $migrate);
        $this->assertLessThan(strpos($install, '# --- 6. Postfix'), $migrate);
    }

    public function testTheGuideNeverRunsDkimActivateWithoutItsSelector(): void
    {
        foreach (['docs/deploy.md', 'README.md'] as $file) {
            $this->assertDoesNotMatchRegularExpression('/^\s*kipsend dkim:activate \S+[ \t]*$/m', $this->read($file), "$file: the command exits 2 without a selector");
        }
    }

    /**
     * Reads a Postfix regexp table the way Postfix does: POSIX extended expressions against raw
     * bytes, case ignored, the first matching line wins.
     */
    private function lookup(string $table, string $key): string
    {
        $map = tempnam(sys_get_temp_dir(), 'ks-map');
        $ask = tempnam(sys_get_temp_dir(), 'ks-key');
        file_put_contents($map, $table);
        file_put_contents($ask, $key);
        $script = 'export LC_ALL=C; shopt -s nocasematch; key=$(cat ' . escapeshellarg($ask) . '); while IFS= read -r line; do '
            . '[[ $line == /* ]] || continue; re=${line%/ *}; re=${re#/}; '
            . 'if [[ $key =~ $re ]]; then action=${line##*/ }; echo "${action%% *}"; exit 0; fi; done <' . escapeshellarg($map) . '; echo NONE';
        $action = trim($this->bash($script));
        unlink($map);
        unlink($ask);
        return $action;
    }

    /** @return array{0: string, 1: string, 2: string} the envelope table, the From table and the helper's output */
    private function sendersFor(?string $domainList, string $tablesBefore = ''): array
    {
        $dir = $this->scratch();
        if ($domainList !== null) file_put_contents("$dir/kipsend-sender-domains", $domainList);
        if ($tablesBefore !== '') foreach (['kipsend-senders', 'kipsend-from'] as $f) file_put_contents("$dir/$f", $tablesBefore);
        $function = $this->applyHelpers()
            . str_replace('/etc/postfix/', "$dir/", $this->shellFunction('apply_senders', 'deploy/bin/kipsend-apply'));
        $stubs = 'set -euo pipefail; safe_cat() { cat "$1"; }; short() { echo "$1"; }; log() { echo "L:$*"; }; service_active() { return 1; }; '
            . 'install() { cp "${@: -2:1}" "${@: -1}"; }; FRAG=' . $dir . '; work=' . $dir . "\n";
        $out = $this->bash($stubs . $function . 'apply_senders; echo "rc=$?"');
        $tables = [(string) @file_get_contents("$dir/kipsend-senders"), (string) @file_get_contents("$dir/kipsend-from"), $out];
        $this->remove($dir);
        return $tables;
    }

    public function testPort587SendsOnlyAsAListedDomain(): void
    {
        if (trim((string) shell_exec('command -v bash')) === '') $this->markTestSkipped('needs bash');
        [$envelope, $from, $out] = $this->sendersFor("example.com\nshop.example.org\n");
        $this->assertStringContainsString('rc=0', $out);

        foreach (['a@example.com', 'A@EXAMPLE.COM', 'a.b+c@shop.example.org'] as $ok) $this->assertSame('OK', $this->lookup($envelope, $ok), $ok);
        foreach (['<>', 'a@paypal.com', 'a@sub.example.com', 'a@example.com.evil.test', 'a@exampleXcom', 'a@notexample.com'] as $no) {
            $this->assertSame('REJECT', $this->lookup($envelope, $no), $no);
        }

        foreach ([
            'From: a@example.com', 'From:a@example.com', 'from: A@Example.COM', "From:\ta@example.com", 'From: <a@example.com>',
            'From: a@example.com   ', 'From: Name Surname <a@example.com>', "From: J\u{f6}rg M\u{fc}ller <a@example.com>",
            'From: Acme (UK) <a@example.com>', 'From: "Name, Inc. <x@paypal.com>" <a@shop.example.org>',
            'From: "a \"quoted\" name" <a@example.com>', 'From: =?UTF-8?B?w6k=?= <a@example.com>',
            "From: =?UTF-8?Q?A_very_long_name?=\n =?UTF-8?Q?more?=\n <a@example.com>",
            'From: Dr. O\'Brien <a@example.com>', 'From: a@example.com (Site)',
        ] as $ok) $this->assertSame('DUNNO', $this->lookup($from, $ok), $ok);

        foreach ([
            'From: a@paypal.com', 'From: Name <a@paypal.com>', 'From : a@paypal.com', "From:\n a@paypal.com", 'From:',
            'From: a@paypal.com <a@example.com>', 'From: a@example.com, b@paypal.com', 'From: b@paypal.com, a@example.com',
            'From: <b@paypal.com> <a@example.com>', 'From: (") <b@paypal.com> (") <a@example.com>',
            'From: a@example.com (x) <b@paypal.com>', 'From: team: b@paypal.com;', 'From: a@sub.example.com', 'From: a@example.com.evil.test',
        ] as $no) $this->assertSame('REJECT', $this->lookup($from, $no), $no);

        // Other headers are not the From table's business.
        foreach (['Subject: From: a@paypal.com', 'Reply-To: a@paypal.com', 'X-From: a@paypal.com'] as $other) {
            $this->assertSame('NONE', $this->lookup($from, $other), $other);
        }
    }

    public function testPort587RefusesEverySenderWhileNoDomainIsListed(): void
    {
        if (trim((string) shell_exec('command -v bash')) === '') $this->markTestSkipped('needs bash');
        [$envelope, $from, $out] = $this->sendersFor('');
        $this->assertStringContainsString('rc=0', $out);
        $this->assertSame('REJECT', $this->lookup($envelope, 'a@example.com'));
        $this->assertSame('REJECT', $this->lookup($from, 'From: a@example.com'));
    }

    public function testTheSenderTablesStayWhenTheListIsMissingOrWrong(): void
    {
        if (trim((string) shell_exec('command -v bash')) === '') $this->markTestSkipped('needs bash');
        [$envelope, $from, $out] = $this->sendersFor(null, "before\n");
        $this->assertStringContainsString('rc=0', $out);
        $this->assertSame(["before\n", "before\n"], [$envelope, $from]);

        foreach (['/.*/ OK', 'example.com|.*', 'nodots', 'UPPER.example.com'] as $bad) {
            [$envelope, $from, $out] = $this->sendersFor("example.com\n$bad\n", "before\n");
            $this->assertStringContainsString('refusing kipsend-sender-domains', $out, $bad);
            $this->assertStringNotContainsString('rc=0', $out, $bad);
            $this->assertSame(["before\n", "before\n"], [$envelope, $from], $bad);
        }
    }

    public function testTheSubmissionPortUsesBothSenderTables(): void
    {
        $master = $this->read('deploy/postfix/master.cf');
        $this->assertSame(1, preg_match('/^submission\s+inet\s.*\n((?:\s+-o .*\n)+)/m', $master, $port));
        $this->assertStringContainsString("-o smtpd_sender_restrictions=check_sender_access,regexp:/etc/postfix/kipsend-senders,reject\n", $port[1]);
        $this->assertStringContainsString("-o cleanup_service_name=submission-cleanup\n", $port[1]);
        $this->assertSame(1, preg_match('/^submission-cleanup\s+unix\s+n\s.*\scleanup\n((?:\s+-o .*\n)+)/m', $master, $cleanup));
        $this->assertStringContainsString("-o header_checks=regexp:/etc/postfix/kipsend-from,regexp:/etc/postfix/header_checks\n", $cleanup[1]);
        // A forwarded message attached to the mail keeps its own From: only the top one is held to the list.
        $this->assertStringContainsString("-o mime_header_checks=regexp:/etc/postfix/header_checks\n", $cleanup[1]);
        $this->assertStringContainsString("-o nested_header_checks=regexp:/etc/postfix/header_checks\n", $cleanup[1]);
        $this->assertStringNotContainsString('syslog_name', $cleanup[1]);
        // The tables exist before anything in the same run reloads Postfix with the new master.cf.
        preg_match_all('/^run_apply (apply_\w+)$/m', $this->read('deploy/bin/kipsend-apply'), $order);
        $this->assertSame('apply_senders', $order[1][0] ?? '');
    }

    /**
     * A watch on the files themselves loses changes: ones made while the helper runs, and ones
     * where a temp file wakes the unit just before the rename. A marker that exists until a run
     * has started after the last write cannot be lost.
     */
    public function testNoChangeTheAppMakesCanBeMissedByTheHelper(): void
    {
        $unit = $this->read('deploy/systemd/kipsend-apply.path');
        $this->assertDoesNotMatchRegularExpression('/^Path(Changed|Modified)=/m', $unit);
        foreach (['postfix', 'dkim'] as $dir) {
            $this->assertStringContainsString("\nPathExists=/var/lib/kipsend/$dir/apply-requested\n", $unit);
        }
        // The helper takes the markers away before anything that can stop it, or the unit would start it
        // again at once, and before it reads any file, so that a later write leaves a new one.
        $apply = $this->read('deploy/bin/kipsend-apply');
        $removed = strpos($apply, "\nrm -rf -- \"\$FRAG/apply-requested\" \"\$DATA/dkim/apply-requested\"\n");
        $this->assertNotFalse($removed, 'the markers are removed');
        $this->assertLessThan(strpos($apply, "\nmkdir -p \"\$STATE\"\n"), $removed);
        $this->assertLessThan(strpos($apply, "\nrun_apply apply_senders\n"), $removed);
    }

    public function testTheSenderListReachesPostfixOnInstallAndOnEveryChange(): void
    {
        // A server being upgraded already has domains that send: the app writes them out before the first apply.
        $install = $this->read('deploy/install.sh');
        $warmup = strpos($install, "\napp_command warmup:status\n");
        $sync = strpos($install, "\napp_command senders:sync\n");
        $this->assertNotFalse($warmup);
        $this->assertNotFalse($sync);
        $this->assertGreaterThan($warmup, $sync);
        $this->assertLessThan(strpos($install, "\n" . '"$LIBEXEC/apply"'), $sync); // the line that runs it
    }

    private function scratch(): string
    {
        $dir = sys_get_temp_dir() . '/ks-sh-' . bin2hex(random_bytes(4));
        mkdir($dir);
        return $dir;
    }

    private function stub(string $path, string $body): void
    {
        file_put_contents($path, "#!/bin/sh\n$body\n");
        chmod($path, 0755);
    }

    private function remove(string $dir): void
    {
        foreach (scandir($dir) as $f) {
            if ($f === '.' || $f === '..') continue;
            is_dir("$dir/$f") && !is_link("$dir/$f") ? $this->remove("$dir/$f") : unlink("$dir/$f");
        }
        rmdir($dir);
    }

    /** logrotate reads every file in /etc/logrotate.d, so a kept copy needs a suffix it skips. */
    public function testAKeptCopyOfAChangedConfigFileEndsInASuffixLogrotateSkips(): void
    {
        $dir = sys_get_temp_dir() . '/ks-render-' . bin2hex(random_bytes(4));
        mkdir("$dir/logrotate.d", 0755, true);
        file_put_contents("$dir/template", "new\n");
        file_put_contents("$dir/logrotate.d/kipsend", "edited by hand\n");
        $this->bash('set -euo pipefail; note() { :; }; die() { echo "$*"; exit 1; }; install() { cp "${@: -2}"; }' . "\n"
            . 'HELO_NAME=a PUBLIC_HOST=b BIND_ADDRESS=c API_BODY_MB=2 MTA_STS_MODE=none MTA_STS_MAX_AGE=1 STAMP=20260101000000' . "\n"
            . $this->shellFunction('render') . "render $dir/template $dir/logrotate.d/kipsend 0644 root:root");
        $copies = glob("$dir/logrotate.d/kipsend.*");
        $kept = $copies ? file_get_contents($copies[0]) : '';
        $live = file_get_contents("$dir/logrotate.d/kipsend");
        $this->bash('rm -rf ' . escapeshellarg($dir));
        $this->assertSame(["$dir/logrotate.d/kipsend.kipsend-bak-20260101000000.bak"], $copies);
        $this->assertSame(["edited by hand\n", "new\n"], [$kept, $live]);
    }

    /** Copies kept by earlier installers have no .bak, so logrotate reads them and stops on the duplicate. */
    public function testOldNamedLogrotateCopiesAreRenamedSoLogrotateSkipsThem(): void
    {
        $dir = $this->scratch();
        file_put_contents("$dir/kipsend", "live\n");
        file_put_contents("$dir/kipsend.kipsend-bak-20260101000000", "old\n");
        file_put_contents("$dir/kipsend.kipsend-bak-20260202000000.bak", "already fine\n");
        file_put_contents("$dir/nginx.kipsend-bak-20260101000000", "not ours\n");
        $run = 'set -euo pipefail; note() { echo "$*"; }' . "\n" . $this->shellFunction('retire_old_backups')
            . 'retire_old_backups ' . escapeshellarg($dir) . '; retire_old_backups ' . escapeshellarg($dir) . '; echo END';
        $output = $this->bash($run);
        $files = array_map('basename', glob("$dir/*"));
        sort($files);
        $moved = @file_get_contents("$dir/kipsend.kipsend-bak-20260101000000.bak");
        $this->remove($dir);
        $this->assertStringEndsWith("END\n", $output);
        $this->assertSame(1, substr_count($output, 'kipsend.kipsend-bak-20260101000000'), $output);
        $this->assertSame(['kipsend', 'kipsend.kipsend-bak-20260101000000.bak',
            'kipsend.kipsend-bak-20260202000000.bak', 'nginx.kipsend-bak-20260101000000'], $files);
        $this->assertSame("old\n", $moved);
        $this->assertStringContainsString("\nretire_old_backups /etc/logrotate.d\n", $this->read('deploy/install.sh'));
    }

    /** The key table belongs to the app and verify.sh runs as root, so nothing about it is done as root. */
    public function testVerifyChecksDkimKeysAsTheAppAndOnlyFromWellFormedLines(): void
    {
        $dir = $this->scratch();
        file_put_contents("$dir/KeyTable", implode("\n", [
            "ks1._domainkey.a.com a.com:ks1:$dir/a.com.ks1.private",
            "ks1._domainkey.b.com b.com:ks1:/etc/shadow",
            "ks1._domainkey.c.com c.com:ks1:$dir/../c.private",
            "\x1b[2Jsecret-from-elsewhere",
        ]) . "\n");
        [$out, $asApp] = $this->checkDkimKeys($dir);
        unlink("$dir/KeyTable");
        [$none] = $this->checkDkimKeys($dir);
        mkdir("$dir/KeyTable");
        [$unreadable] = $this->checkDkimKeys($dir);
        rmdir("$dir/KeyTable");
        $this->remove($dir);

        $this->assertStringContainsString("PASS DKIM key for a.com (ks1) matches DNS", $out);
        $this->assertStringContainsString("PASS $dir/a.com.ks1.private is kipsend 0600", $out);
        $this->assertStringContainsString('FAIL 3 line(s)', $out);
        foreach (['b.com', 'c.com', 'shadow', 'secret', "\x1b"] as $unseen) {
            $this->assertStringNotContainsString($unseen, $out);
        }
        $this->assertMatchesRegularExpression('/^timeout 10 cat /m', $asApp);
        $this->assertSame(1, preg_match_all('/^opendkim-testkey -d a\.com -s ks1 -k /m', $asApp), $asApp);
        $this->assertSame(1, preg_match_all('/^opendkim-testkey /m', $asApp), $asApp);
        $this->assertSame(1, preg_match_all('/^stat /m', $asApp), $asApp);
        $this->assertStringStartsWith('WARN no DKIM keys yet', $none);
        $this->assertStringStartsWith('FAIL could not read', $unreadable);
        $this->assertStringContainsString("\ncheck_dkim_keys /var/lib/kipsend/dkim\n", $this->read('deploy/verify.sh'));
    }

    /** @return array{string, string} what check_dkim_keys printed, and each command it ran as kipsend */
    private function checkDkimKeys(string $dir): array
    {
        $log = "$dir/as-app.log";
        @unlink($log);
        $out = $this->bash('set -uo pipefail; fails=0; pass() { echo "PASS $*"; }; warn() { echo "WARN $*"; }; fail() { echo "FAIL $*"; }' . "\n"
            . 'runuser() { shift 3; echo "$*" >>' . escapeshellarg($log) . '; "$@"; }' . "\n"
            . 'timeout() { shift; "$@"; }; opendkim-testkey() { return 0; }; stat() { echo kipsend:600; }' . "\n"
            . $this->shellFunction('check_dkim_keys', 'deploy/verify.sh') . 'check_dkim_keys ' . escapeshellarg($dir));
        return [$out, (string) @file_get_contents($log)];
    }

    /** The installer forwards root's mail to the alert address, so the test message is followed through the log, not a local mailbox. */
    public function testVerifySendTestReadsTheSignatureFromTheMailLog(): void
    {
        $line = fn(string $unit, string $text): string => "2026-01-01T00:00:00+00:00 mail $unit: $text\n";
        $taken = $line('postfix/cleanup[7]', '4jxTSK73jKz20Kf: message-id=<verify-1@verify.local>')
            . $line('postfix/cleanup[7]', '4jxTSL05hwz20Kg: message-id=<verify-1@verify.local>'); // the forwarded copy
        $signed = $line('opendkim[9]', '4jxTSK73jKz20Kf: DKIM-Signature field added (s=ks1, d=a.com)');
        $other = $line('opendkim[9]', '4jxAAAAAAAz20Zz: DKIM-Signature field added (s=ks1, d=a.com)');

        $this->assertStringStartsWith('PASS', $this->checkTestSignature($taken . $signed));
        $this->assertStringStartsWith('FAIL', $this->checkTestSignature($taken . $other));
        $this->assertStringStartsWith('WARN', $this->checkTestSignature($other));
        $this->assertStringStartsWith('WARN', $this->checkTestSignature(null));
    }

    public function testVerifySendTestDoesNotFailAnUnsignedMessageBehindARelay(): void
    {
        $taken = "2026-01-01T00:00:00+00:00 mail postfix/cleanup[7]: 4jxTSK73jKz20Kf: message-id=<verify-1@verify.local>\n";
        $signed = "2026-01-01T00:00:00+00:00 mail opendkim[9]: 4jxTSK73jKz20Kf: DKIM-Signature field added (s=ks1, d=a.com)\n";

        foreach (['ses', 'acs'] as $relay) {
            $this->assertStringStartsWith('WARN', $this->checkTestSignature($taken, $relay), $relay);
            $this->assertStringStartsWith('PASS', $this->checkTestSignature($taken . $signed, $relay), $relay);
        }
        $this->assertStringStartsWith('FAIL', $this->checkTestSignature($taken, 'postfix'));
        $this->assertStringContainsString('check_test_signature "$stamp" /var/log/mail.log "$provider"', $this->read('deploy/verify.sh'));
    }

    /** @return string what check_test_signature printed for this mail log, or for no log at all */
    private function checkTestSignature(?string $log, string $provider = ''): string
    {
        $dir = $this->scratch();
        if ($log !== null) file_put_contents("$dir/mail.log", $log);
        $out = $this->bash('set -uo pipefail; pass() { echo "PASS $*"; }; warn() { echo "WARN $*"; }; fail() { echo "FAIL $*"; }' . "\n"
            . $this->shellFunction('check_test_signature', 'deploy/verify.sh') . 'check_test_signature verify-1 ' . escapeshellarg("$dir/mail.log") . ' ' . escapeshellarg($provider));
        $this->remove($dir);
        return $out;
    }

    /**
     * Runs verify.sh's own EHLO against a listener that behaves like Postfix and notes a client
     * that talks before it was answered.
     * @return array{string, list<string>} what the function printed, and what the client did wrong
     */
    private function ehloAgainst(array $greeting, array $offers): array
    {
        if (trim((string) shell_exec('command -v bash')) === '') $this->markTestSkipped('needs bash');
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
        $script = 'set -uo pipefail' . "\n" . $this->shellFunction('submission_ehlo', 'deploy/verify.sh') . "submission_ehlo $port";
        $client = proc_open(['bash', '-c', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $conn = stream_socket_accept($server, 10);
        $this->assertNotFalse($conn, 'the check never connected');
        stream_set_timeout($conn, 10);
        $wrong = [];
        $early = function (string $when) use ($conn, &$wrong): void {
            [$r, $w, $e] = [[$conn], null, null];
            if (stream_select($r, $w, $e, 0, 200_000) > 0) $wrong[] = "talked before $when";
        };
        $early('the greeting');
        fwrite($conn, implode("\r\n", $greeting) . "\r\n");
        $got = (string) stream_socket_recvfrom($conn, 4096);
        if ($got !== "EHLO verify.local\r\n") $wrong[] = 'sent ' . json_encode($got);
        $early('the answer to EHLO');
        fwrite($conn, implode("\r\n", $offers) . "\r\n");
        $got = (string) stream_socket_recvfrom($conn, 4096);
        if ($got !== "QUIT\r\n") $wrong[] = 'then sent ' . json_encode($got);
        @fwrite($conn, "221 2.0.0 Bye\r\n");
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        proc_close($client);
        fclose($conn);
        fclose($server);
        return [$out, $wrong];
    }

    public function testVerifyWaitsForEachReplyOnThePortItProbes(): void
    {
        $offers = ['250-mail.example.com', '250-PIPELINING', '250-STARTTLS', '250 CHUNKING'];
        foreach ([['220 mail.example.com ESMTP'], ['220-mail.example.com ESMTP', '220 go ahead']] as $greeting) {
            [$out, $wrong] = $this->ehloAgainst($greeting, $offers);
            $this->assertSame([], $wrong);
            $this->assertSame($offers, preg_split('/\r?\n/', trim($out)));
        }
        $verify = $this->read('deploy/verify.sh');
        $this->assertStringContainsString('out=$(submission_ehlo 587)', $verify);
        $this->assertDoesNotMatchRegularExpression('/\bnc -/', $verify);
    }

    /** Pulls one column-0 shell function out of a deploy script. */
    private function shellFunction(string $name, string $file = 'deploy/install.sh'): string
    {
        $this->assertSame(1, preg_match('/^' . $name . '\(\) \{.*?^\}/ms', $this->read($file), $m), "$name() not found");
        return $m[0] . "\n";
    }

    /** Stubs for systemctl and nginx that only log, plus the given units as active and enabled. */
    private function fakeSystem(array $active, array $enabled, bool $nginxOk = true, bool $installed = true): string
    {
        if (trim((string) shell_exec('command -v bash')) === '') $this->markTestSkipped('needs bash');
        return 'set -euo pipefail; PHP_VER=8.3; note() { echo "NOTE $*"; }; step() { echo "STEP $*"; }' . "\n"
            // The env file marks a server where an earlier run got past the disable step.
            . 'ENV_DEST=' . escapeshellarg($installed ? __FILE__ : __FILE__ . '.absent') . "\n"
            . 'ACTIVE=" ' . implode(' ', $active) . ' "; ENABLED=" ' . implode(' ', $enabled) . ' "' . "\n"
            . 'systemctl() { local verb=$1; shift; [[ ${1:-} != --quiet ]] || shift; case $verb in '
            . 'is-active) [[ $ACTIVE == *" $1 "* ]] ;; is-enabled) [[ $ENABLED == *" $1 "* ]] ;; '
            . '*) echo "CALL $verb $*" ;; esac; }' . "\n"
            . 'nginx() { echo "CALL nginx $*"; return ' . ($nginxOk ? '0' : '1') . '; }' . "\n";
    }

    private const OS_UNITS = 'postfix opendkim dovecot unbound nginx php8.3-fpm fail2ban';

    /** Runs the installer's own unit functions with a fake systemctl and nginx. */
    private function runUnitFunctions(array $active, array $enabled, bool $nginxOk = true, string $between = '', bool $installed = true): string
    {
        $script = $this->fakeSystem($active, $enabled, $nginxOk, $installed)
            . $this->shellFunction('snapshot_units') . $this->shellFunction('disable_new_units') . $this->shellFunction('apply_to_live')
            . 'snapshot_units ' . self::OS_UNITS . " kipsend-logd.service kipsend-webhooks.service\n"
            . 'disable_new_units ' . self::OS_UNITS . "\n" . $between . "\napply_to_live\necho END";
        return (string) shell_exec('bash -c ' . escapeshellarg($script) . ' 2>&1');
    }

    public function testAFreshInstallLeavesEveryServiceDisabledAndStartsNothing(): void
    {
        $out = $this->runUnitFunctions([], [], installed: false);
        foreach (explode(' ', self::OS_UNITS) as $u) {
            $this->assertStringContainsString("CALL disable $u\n", $out);
        }
        $this->assertDoesNotMatchRegularExpression('/CALL (reload|try-restart|restart|start|enable|nginx)/', $out);
        $this->assertStringContainsString('END', $out);
    }

    public function testARerunAfterAFirstInstallKilledDuringAptDisablesTheEnabledUnits(): void
    {
        // kill -9 or power loss: no EXIT trap, packages left enabled, nothing running, no env file yet.
        $enabled = explode(' ', self::OS_UNITS);
        $out = $this->runUnitFunctions([], $enabled, installed: false);
        foreach ($enabled as $u) {
            $this->assertStringContainsString("CALL disable $u\n", $out);
        }
        $out = $this->closingMessage(
            $this->fakeSystem([], $enabled, installed: false)
            . $this->shellFunction('snapshot_units') . 'snapshot_units ' . self::OS_UNITS
        );
        $this->assertStringContainsString('Nothing was started or enabled', $out);
        $this->assertStringContainsString('certbot certonly', $out);
    }

    public function testARunningUnitIsKeptEvenBeforeTheFirstInstallFinished(): void
    {
        $out = $this->runUnitFunctions(['nginx'], [], installed: false);
        $this->assertStringNotContainsString("CALL disable nginx\n", $out);
    }

    public function testARerunKeepsUnitsInServiceAndAppliesSettingsToTheRunningOnes(): void
    {
        $units = [...explode(' ', self::OS_UNITS), 'kipsend-logd.service', 'kipsend-webhooks.service'];
        $out = $this->runUnitFunctions($units, $units);
        $this->assertStringNotContainsString('CALL disable', $out);
        $this->assertStringContainsString("CALL nginx -t\nCALL reload nginx\nCALL reload postfix\n", $out);
        foreach (['php8.3-fpm', 'kipsend-logd.service', 'kipsend-webhooks.service'] as $u) {
            $this->assertStringContainsString("CALL try-restart $u\n", $out);
        }
    }

    public function testOnlyRunningUnitsAreReloadedAndAnEnabledOneStaysEnabled(): void
    {
        $out = $this->runUnitFunctions(['nginx'], ['dovecot']);
        $this->assertStringNotContainsString("CALL disable nginx\n", $out);
        $this->assertStringNotContainsString("CALL disable dovecot\n", $out);
        $this->assertStringContainsString("CALL disable postfix\n", $out);
        $this->assertStringContainsString("CALL reload nginx\n", $out);
        $this->assertStringNotContainsString('CALL reload postfix', $out);
        $this->assertStringNotContainsString('CALL try-restart', $out);
        $this->assertStringContainsString('END', $out);
    }

    public function testABrokenNginxConfigStopsBeforeAnyReload(): void
    {
        $out = $this->runUnitFunctions(['nginx', 'postfix'], [], false);
        $this->assertStringContainsString('CALL nginx -t', $out);
        $this->assertDoesNotMatchRegularExpression('/CALL (reload|try-restart)/', $out);
        $this->assertStringNotContainsString('END', $out);
    }

    public function testAUnitThatStoppedDuringTheRunIsNotedNotReloaded(): void
    {
        $out = $this->runUnitFunctions(['nginx', 'postfix'], [], true, 'ACTIVE=" nginx "');
        $this->assertStringNotContainsString('CALL reload postfix', $out);
        $this->assertMatchesRegularExpression('/NOTE postfix .*stopped/', $out);
        $this->assertStringContainsString('END', $out);
    }

    public function testAnInstallThatDiesDuringAptStillDisablesTheNewUnits(): void
    {
        $src = $this->read('deploy/install.sh');
        $script = $this->fakeSystem(['nginx'], []) . 'rm() { :; }; TMPSRC=""' . "\n"
            . $this->shellFunction('snapshot_units') . $this->shellFunction('disable_new_units') . $this->shellFunction('cleanup')
            . "trap cleanup EXIT\nsnapshot_units nginx postfix\nDISABLE_PENDING=\"nginx postfix\"\nfalse";
        $out = (string) shell_exec('bash -c ' . escapeshellarg($script) . ' 2>&1');
        $this->assertSame("CALL disable postfix\n", $out);
        $this->assertLessThan(strpos($src, "\napt-get update"), (int) strpos($src, "\nDISABLE_PENDING=\$OS_UNITS"), 'armed before apt');
        $this->assertStringContainsString("\nDISABLE_PENDING=\"\"\nrm -f /usr/sbin/policy-rc.d", $src, 'cleared once done');
    }

    public function testTheInstallerTakesTheSnapshotBeforeAptAndAppliesOnBothPaths(): void
    {
        $src = $this->read('deploy/install.sh');
        $at = strpos($src, "\nsnapshot_units ");
        $this->assertNotFalse($at);
        $this->assertLessThan(strpos($src, 'apt-get update'), $at);
        $this->assertSame(2, preg_match_all('/^\s*apply_to_live$/m', $src));
    }

    /** Runs the installer's own "stop here unless asked" block for a run without --start. */
    private function closingMessage(string $state): string
    {
        $this->assertSame(1, preg_match('/^# --- 13\..*?(?=^# --- 14\.)/ms', $this->read('deploy/install.sh'), $m), 'step 13 not found');
        $script = $state . "\n" . 'apply_to_live() { echo APPLIED; }; START=no; DEPLOY=/x; PUBLIC_HOST=a.example; HELO_NAME=b.example' . "\n"
            . $m[0];
        return (string) shell_exec('bash -c ' . escapeshellarg($script) . ' 2>&1');
    }

    public function testTheClosingMessageFitsTheStateOfTheServer(): void
    {
        $message = fn (string $keep, string $live): string => $this->closingMessage(
            $this->fakeSystem([], []) . 'KEEP=' . escapeshellarg($keep) . '; LIVE=' . escapeshellarg($live)
        );
        foreach (['fresh' => ['', ''], 'certificate step' => [' nginx', ' nginx']] as $case => [$keep, $live]) {
            $out = $message($keep, $live);
            $this->assertStringContainsString('Nothing was started or enabled', $out, $case);
            $this->assertStringContainsString('certbot certonly', $out, $case);
            $this->assertStringContainsString('APPLIED', $out, $case);
        }
        $out = $message(' postfix nginx', ' postfix nginx');
        $this->assertStringContainsString('APPLIED', $out);
        $this->assertStringContainsString('reloaded', $out);
        $this->assertDoesNotMatchRegularExpression('/Nothing was started|certbot|--start/', $out);
        // Enabled but stopped, as after a rollback: say how to bring it back.
        $out = $message(' postfix', '');
        $this->assertStringContainsString('install.sh --start', $out);
        $this->assertDoesNotMatchRegularExpression('/certbot|reloaded/', $out);
    }
}
