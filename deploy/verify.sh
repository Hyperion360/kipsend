#!/usr/bin/env bash
# Read-only checks after install.sh --start. Prints PASS, WARN or FAIL per line; exits 1 on any FAIL.
#
#   sudo ./deploy/verify.sh
#   sudo ./deploy/verify.sh --send-test sender@yourdomain.com
#
# --send-test is the one thing that is not read-only: it hands one message for root through
# the app's own sender, then checks in the mail log that it was signed. Root's mail goes to
# the alert address when one is set. Run it only after a domain and key are active.
# A && pass || fail is deliberate below: pass and fail only print.
# shellcheck disable=SC2015
set -uo pipefail

ENV_FILE=/etc/kipsend/env
APP_DIR=/opt/kipsend
PHP_VER=8.3
SEND_FROM=""
BOUNCE_LIST=/var/lib/kipsend/postfix/kipsend-bounce-domains
# Prints "mode max_age mx" when the app publishes an MTA-STS policy, and nothing when it does not.
# shellcheck disable=SC2016 # PHP variables, not shell ones
MTA_STS_PHP='require "vendor/autoload.php"; $k = (require "config.php")["kipsend"]; if ($k["mta_sts"] && !App\Provider\ProviderConfig::fromConfig($k)->isRelay()) { $m = App\Mail\MtaSts::mode($k["mta_sts_mode"]); echo $m, " ", App\Mail\MtaSts::maxAge($m), " ", $k["helo_name"]; }'
fails=0

# One setting from the env file, read the way install.sh's env_as_app reads it: the app takes an
# indented line and drops one pair of outer quotes. A later line wins, as it does for systemd.
# The reader is repeated here because sourcing install.sh to share it would run the installation.
envval() {
    local v
    v=$(grep -E "^[[:space:]]*$1=" "$ENV_FILE" 2>/dev/null | tail -n1 | cut -d= -f2-)
    v=${v#"${v%%[![:space:]]*}"}; v=${v%"${v##*[![:space:]]}"}
    case $v in
        \"*\" | \'*\') v=${v:1:${#v}-2} ;;
    esac
    v=${v#"${v%%[![:space:]]*}"}; v=${v%"${v##*[![:space:]]}"}
    printf '%s\n' "$v"
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --send-test) SEND_FROM=${2:-}; [[ -n $SEND_FROM ]] || { echo "--send-test needs a from address" >&2; exit 2; }; shift 2 ;;
        -h|--help) sed -n '2,10p' "${BASH_SOURCE[0]}"; exit 0 ;;
        *) echo "unknown option: $1" >&2; exit 2 ;;
    esac
done
[[ $EUID -eq 0 ]] || { echo "run as root (sudo)" >&2; exit 2; }

pass() { printf 'PASS  %s\n' "$*"; }
warn() { printf 'WARN  %s\n' "$*"; }
fail() { printf 'FAIL  %s\n' "$*"; fails=$((fails + 1)); }
check() { # description, command...
    local d=$1; shift
    if "$@" >/dev/null 2>&1; then pass "$d"; else fail "$d"; fi
}
listening() { grep -q "$2" <<<"$(ss -H -ltn "sport = :$1" 2>/dev/null)"; }
pc() { postconf -h "$1" 2>/dev/null; }
as_app() { runuser -u kipsend -- bash -c "set -a; . $ENV_FILE; set +a; cd $APP_DIR && $*"; }

# A fatal setting makes `postfix check` exit nonzero; a warning only prints.
check_postfix() {
    local out
    if out=$(postfix check 2>&1) && [[ -z $out ]]; then pass "postfix check is clean"; else fail "postfix check is not clean: ${out:-nonzero exit}"; fi
}

# The app owns the bounce list and this script runs as root, so the checks install.sh makes:
# no link on the way to the file, and only host names are taken from it.
read_bounce_list() {
    local host_re='^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$' bd bad=0
    BOUNCE_NAMES=()
    BOUNCE_REFUSED=0
    [[ -e $BOUNCE_LIST || -L $BOUNCE_LIST ]] || return 0
    if [[ ! -f $BOUNCE_LIST || -L $BOUNCE_LIST || -L ${BOUNCE_LIST%/*} ]]; then
        fail "$BOUNCE_LIST is not a plain file in a real folder, so it was not read"
        BOUNCE_REFUSED=1
        return 0
    fi
    while read -r bd; do
        [[ -n $bd ]] || continue
        if [[ $bd =~ $host_re ]]; then BOUNCE_NAMES+=("$bd"); else bad=$((bad + 1)); fi
    done <"$BOUNCE_LIST"
    if ((bad)); then fail "$bad line(s) in $BOUNCE_LIST are not host names and were skipped"; BOUNCE_REFUSED=1; fi
}

check_bounce_map() {
    local bd
    if ((${#BOUNCE_NAMES[@]} == 0)); then
        ((BOUNCE_REFUSED)) || warn "no bounce domains listed yet (the app writes the list hourly once a domain exists)"
        return 0
    fi
    for bd in "${BOUNCE_NAMES[@]}"; do
        grep -q kipsend-bounce <<<"$(postmap -q "$bd" /etc/postfix/bounce_domains 2>/dev/null)" && pass "Postfix accepts bounces for $bd" || fail "$bd is in the app's list but not in Postfix's map (run /usr/local/libexec/kipsend/apply)"
    done
}

# The policy each sender would fetch for every bounce domain, then the certificate they
# would be offered on port 25. curl checks the certificate, as senders do.
check_mta_sts() { # check_mta_sts MODE MAX_AGE MX
    local mode=$1 age=$2 mx=$3 bd url resp body
    if ((${#BOUNCE_NAMES[@]})); then
        for bd in "${BOUNCE_NAMES[@]}"; do
            url=https://mta-sts.$bd/.well-known/mta-sts.txt
            if ! resp=$(curl -s --max-time 10 -w '\n%{http_code}' --resolve "mta-sts.$bd:443:127.0.0.1" "$url" </dev/null); then
                fail "$url did not answer over verified HTTPS (does the certificate name mta-sts.$bd?)"
                continue
            fi
            body=${resp//$'\r'/}
            if [[ ${body##*$'\n'} == 200 ]] && grep -qxF "mode: $mode" <<<"$body" && grep -qxF "mx: $mx" <<<"$body" && grep -qxF "max_age: $age" <<<"$body"; then
                pass "$url serves mode $mode"
            else
                fail "$url does not answer 200 with mode $mode, mx $mx, max_age $age (re-run install.sh)"
            fi
        done
    elif ((!BOUNCE_REFUSED)); then
        warn "MTA-STS is on but no bounce domains are listed yet, so no policy URL was checked"
    fi
    if timeout 15 openssl s_client -connect 127.0.0.1:25 -starttls smtp -servername "$mx" -verify_hostname "$mx" -verify_return_error </dev/null >/dev/null 2>&1; then
        pass "port 25 STARTTLS presents a valid certificate for $mx"
    else
        fail "port 25 STARTTLS does not present a valid certificate for $mx"
    fi
}

# The app owns the key table and this script runs as root, so everything that touches it runs
# as kipsend: a link planted there reaches nothing the app could not read already. Only lines
# in the shape the app writes, with the key inside the key folder, are used or printed.
check_dkim_keys() { # check_dkim_keys DIR
    local dir=$1 table name rest domain selector key bad=0 LC_ALL=C
    local line_re='^[a-z0-9._-]+ [a-z0-9.-]+:[a-z0-9-]+:/[[:graph:]]+$'
    if [[ ! -e $dir/KeyTable && ! -L $dir/KeyTable ]]; then
        warn "no DKIM keys yet (create the first with kipsend dkim:generate)"
        return 0
    fi
    # timeout: a FIFO at that path would otherwise hold the script.
    if ! table=$(runuser -u kipsend -- timeout 10 cat -- "$dir/KeyTable" 2>/dev/null </dev/null); then
        fail "could not read $dir/KeyTable as kipsend"
        return 0
    fi
    [[ -n $table ]] || { warn "no DKIM keys yet (create the first with kipsend dkim:generate)"; return 0; }
    while read -r name rest; do
        [[ -n $name && $name != \#* ]] || continue
        IFS=: read -r domain selector key <<<"$rest"
        if [[ ! "$name $rest" =~ $line_re || $key != "$dir"/* || $key == *..* ]]; then bad=$((bad + 1)); continue; fi
        if runuser -u kipsend -- opendkim-testkey -d "$domain" -s "$selector" -k "$key" -x /etc/opendkim.conf >/dev/null 2>&1 </dev/null; then
            pass "DKIM key for $domain ($selector) matches DNS"
        else
            fail "DKIM key for $domain ($selector) does not match DNS yet (DNS can take time)"
        fi
        [[ $(runuser -u kipsend -- stat -c '%U:%a' "$key" 2>/dev/null </dev/null) == "kipsend:600" ]] && pass "$key is kipsend 0600" || fail "$key is not kipsend 0600 (the signer refuses unsafe keys)"
    done <<<"$table"
    ((bad == 0)) || fail "$bad line(s) in $dir/KeyTable are not as the app writes them and were skipped"
}

# Prints the reply to EHLO on 127.0.0.1. It waits for each answer, because Postfix logs a client
# that talks early as improper command pipelining.
submission_ehlo() { # port
    (
        exec 3<>"/dev/tcp/127.0.0.1/$1" || exit 0
        while IFS= read -r -t 8 line <&3 && [[ $line == ???-* ]]; do :; done
        printf 'EHLO verify.local\r\n' >&3
        while IFS= read -r -t 8 line <&3; do
            printf '%s\n' "$line"
            [[ $line == ???-* ]] || break
        done
        printf 'QUIT\r\n' >&3
        IFS= read -r -t 8 line <&3
    ) 2>/dev/null || true
}

echo "== Listening ports"
listening 25 ':25' && pass "port 25 (inbound bounces, unsubscribes and DMARC reports)" || fail "port 25 is not listening"
listening 587 ':587' && pass "port 587 (submission)" || fail "port 587 is not listening"
listening 80 ':80' && pass "port 80" || fail "port 80 is not listening"
listening 443 ':443' && pass "port 443" || fail "port 443 is not listening"
SOCK=/run/opendkim/opendkim.sock
[[ -S $SOCK ]] && pass "signer socket exists ($SOCK)" || fail "no signer socket at $SOCK"
[[ $(stat -c '%U:%G %a' "$SOCK" 2>/dev/null) =~ ^kipsend:postfix\ (660|770)$ ]] && pass "socket is kipsend:postfix, closed to others" || fail "socket owner/mode is '$(stat -c '%U:%G %a' "$SOCK" 2>/dev/null)', expected kipsend:postfix 660 or 770"
runuser -u postfix -- test -w "$SOCK" 2>/dev/null && pass "the postfix user can open the socket" || fail "the postfix user cannot open $SOCK"
listening 53 '127.0.0.1:53' && pass "resolver on 127.0.0.1:53" || fail "Unbound is not listening on 127.0.0.1:53"
[[ -S /var/spool/postfix/private/auth ]] && pass "Dovecot login socket exists" || fail "no /var/spool/postfix/private/auth"

echo "== Services"
for u in postfix opendkim dovecot unbound nginx "php$PHP_VER-fpm" kipsend-logd kipsend-webhooks fail2ban \
    kipsend-apply.path kipsend-apply.timer kipsend-cron-hourly.timer kipsend-cron-sixhourly.timer kipsend-cron-daily.timer; do
    check "$u is active" systemctl is-active --quiet "$u"
done

echo "== Postfix settings"
check_postfix
[[ $(pc smtpd_milters) == unix:$SOCK ]] && pass "milter is the local signer" || fail "smtpd_milters is not unix:$SOCK"
[[ $(pc milter_default_action) == tempfail ]] && pass "milter failure defers mail (tempfail)" || fail "milter_default_action is not tempfail"
[[ $(pc disable_vrfy_command) == yes ]] && pass "VRFY is off" || fail "VRFY is on"
[[ $(pc maximal_queue_lifetime) == 12h ]] && pass "queue lifetime 12h" || fail "maximal_queue_lifetime is not 12h"
[[ $(pc mynetworks) =~ ^127\.0\.0\.0/8(,?\ ?\[::1\]/128)?$ ]] && pass "mynetworks is loopback only" || fail "mynetworks is not loopback only: $(pc mynetworks)"
case "$(pc smtpd_banner)" in *[0-9]*.[0-9]*|*Postfix*) fail "banner shows a version or product: $(pc smtpd_banner)" ;; *) pass "banner has no version" ;; esac
[[ $(pc myhostname) == "$(envval KIPSEND_HELO_NAME)" ]] && pass "myhostname matches KIPSEND_HELO_NAME" || fail "myhostname differs from KIPSEND_HELO_NAME"
[[ -f /etc/postfix/kipsend-suppressed.db ]] && pass "suppression map built" || fail "no /etc/postfix/kipsend-suppressed.db"
[[ -f /etc/postfix/bounce_domains.db ]] && pass "bounce domain map built" || fail "no /etc/postfix/bounce_domains.db (run /usr/local/libexec/kipsend/apply)"
read_bounce_list
check_bounce_map
postconf -M kipsend-bounce/unix >/dev/null 2>&1 && pass "bounce pipe is defined" || fail "kipsend-bounce is missing from master.cf"
for lane in slowgoogle slowmicrosoft slowyahoo; do check "$lane transport is defined" postconf -M "$lane/unix"; done

echo "== Firewall"
if command -v ufw >/dev/null && grep -q '^Status: active' <<<"$(ufw status 2>/dev/null)"; then
    pass "ufw is active"
    allowed=$(ufw status | awk '$2 == "ALLOW" && $1 !~ /\(v6\)/ {print $1}' | sed 's|/tcp||' | sort -u | tr '\n' ' ')
    [[ $allowed == "22 25 443 587 80 " || $allowed == "22 25 443 587 80" ]] && pass "ufw allows exactly 22, 25, 80, 443, 587" || warn "ufw allows: ${allowed:-nothing} (expected 22 25 80 443 587)"
else
    warn "ufw is not active: port 25 and 587 are the only public mail doors, but nothing else is firewalled (docs/deploy.md)"
fi

echo "== Submission requires TLS first"
if command -v openssl >/dev/null; then
    out=$(submission_ehlo 587)
    if grep -qi 'AUTH' <<<"$out"; then fail "587 offers AUTH before STARTTLS"; elif grep -qi 'STARTTLS' <<<"$out"; then pass "587 offers STARTTLS and hides AUTH until then"; else fail "587 did not answer EHLO as expected"; fi
fi

echo "== OpenDKIM"
check "signer config parses" opendkim -n
[[ $(systemctl show -p User --value opendkim 2>/dev/null) == kipsend ]] && pass "signer runs as kipsend" || fail "opendkim service does not run as kipsend (drop-in missing?)"
[[ $(stat -c '%U:%a' /var/lib/kipsend/dkim 2>/dev/null) == "kipsend:700" ]] && pass "key folder is private (kipsend 0700)" || fail "/var/lib/kipsend/dkim is not kipsend 0700"
if grep -Eqi '^RequireSafeKeys[[:space:]]+(false|no|0)' /etc/opendkim.conf; then fail "RequireSafeKeys is off"; else pass "RequireSafeKeys is on"; fi
check_dkim_keys /var/lib/kipsend/dkim

echo "== The app"
if as_app "php bin/kipsend server:check"; then pass "server:check passed"; else fail "server:check reported a problem (output above)"; fi
q=$(mailq 2>/dev/null | tail -n1)
[[ $q == *"queue is empty"* ]] && pass "mail queue is empty" || warn "mail queue: $q"

echo "== Web"
host=$(envval KIPSEND_PUBLIC_HOST)
[[ -n $host ]] || host=$(envval KIP_BASE_URL | sed 's|.*://||; s|/.*||')
code=$(curl -sk -o /dev/null -w '%{http_code}' --resolve "$host:443:127.0.0.1" "https://$host/" || true)
[[ $code =~ ^(200|302|303)$ ]] && pass "https://$host/ answers $code" || fail "https://$host/ answered '$code'"
code=$(curl -sk -o /dev/null -w '%{http_code}' --resolve "$host:443:127.0.0.1" "https://$host/.env" || true)
[[ $code == 404 ]] && pass "dotfiles are refused" || fail "/.env answered $code, expected 404"
code=$(curl -sk -o /dev/null -w '%{http_code}' --resolve "$host:443:127.0.0.1" "https://$host/vendor/autoload.php" || true)
[[ $code == 404 ]] && pass "vendor folder is refused" || fail "/vendor/autoload.php answered $code, expected 404"
grep -qi '^strict-transport-security' <<<"$(curl -sk -D- -o /dev/null --resolve "$host:443:127.0.0.1" "https://$host/")" && pass "HSTS header present" || fail "no Strict-Transport-Security header"

if ! sts=$(as_app "php -r $(printf '%q' "$MTA_STS_PHP")"); then
    fail "could not read the MTA-STS settings from the app (output above)"
elif [[ -n $sts ]]; then
    echo "== MTA-STS"
    read -r sts_mode sts_age sts_mx <<<"$sts"
    check_mta_sts "$sts_mode" "$sts_age" "$sts_mx"
fi

echo "== DNS and blocklist lookups"
grep -q . <<<"$(dig +short +time=3 +tries=1 @127.0.0.1 example.com A)" && pass "local resolver answers" || fail "local resolver gave no answer"
# systemd-resolved's stub answers for this server's own name from the hostname, so
# server:check would believe records that are not published.
if grep -qx 'nameserver 127.0.0.1' /etc/resolv.conf; then pass "the system resolves through Unbound"; else fail "/etc/resolv.conf does not point at 127.0.0.1; run install.sh --start"; fi
# 127.0.0.2 is the list's own test entry. If this fails, the lists refuse our resolver
# and every blocklist check would silently read "clear".
if grep -q '^127\.' <<<"$(dig +short +time=3 +tries=1 @127.0.0.1 2.0.0.127.bl.spamcop.net A)"; then pass "SpamCop test entry resolves (blocklist lookups work)"; else warn "SpamCop test entry did not resolve; blocklist checks may be unreliable"; fi

# Followed through the log: root's mail may be forwarded off the machine, so there may be no local copy.
check_test_signature() { # check_test_signature STAMP LOG PROVIDER
    local qid
    qid=$(grep -F "message-id=<$1@verify.local>" "$2" 2>/dev/null | sed -n '1s/.*: \([0-9A-Za-z]\{6,\}\): message-id=.*/\1/p')
    if [[ -z $qid ]]; then
        warn "message not in $2 yet; check: mailq and $2"
    elif grep -qF "$qid: DKIM-Signature field added" "$2"; then
        pass "test message was DKIM signed"
    elif [[ ${3:-} == ses || ${3:-} == acs ]]; then
        warn "test message was not signed here: $3 signs with its own keys, so check a message you receive"
    else
        fail "test message was not DKIM signed"
    fi
}

if [[ -n $SEND_FROM ]]; then
    echo "== Test message (sends one local email)"
    stamp="verify-$(date +%s)"
    raw="From: $SEND_FROM\r\nTo: root@localhost\r\nSubject: $stamp\r\nDate: $(date -R)\r\nMessage-ID: <$stamp@verify.local>\r\n\r\nTest from verify.sh\r\n"
    if printf '%b' "$raw" | as_app "php -r '
        require \"vendor/autoload.php\";
        \$c = require \"config.php\";
        (new App\\Mail\\Sendmail(\$c[\"kipsend\"][\"sendmail\"]))->deliver(\"$SEND_FROM\", [\"root@localhost\"], stream_get_contents(STDIN));
    '"; then
        pass "app handed the message to Postfix"
        sleep 6
        provider=$(envval KIPSEND_PROVIDER | tr '[:upper:]' '[:lower:]')
        check_test_signature "$stamp" /var/log/mail.log "$provider"
    else
        fail "the app could not send the test message (see /var/log/mail.log)"
    fi
fi

echo
if [[ $fails -eq 0 ]]; then echo "All checks passed."; else echo "$fails check(s) failed."; exit 1; fi
