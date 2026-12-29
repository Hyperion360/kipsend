#!/usr/bin/env bash
# Kipsend installer for a fresh Ubuntu 24.04 LTS server. Review before running.
#
#   sudo KIPSEND_CONFIRM=yes ./deploy/install.sh           # install and configure, start nothing
#   sudo KIPSEND_CONFIRM=yes ./deploy/install.sh --start   # also enable and start everything
#   sudo KIPSEND_CONFIRM=yes ./deploy/install.sh --release /root/kipsend-1.0.tar.gz
#
# The code arrives as a release tarball built on your own machine with deploy/bin/build-release
# (vendor/ included), so the server needs no Composer, Packagist or git access. Either unpack
# the tarball and run this script from inside it, or pass its path with --release.
#
# Safe to run again: each step checks before it changes anything, and a config file that
# differs from the template is copied to <file>.kipsend-bak-<time>.bak first. Services already in
# service stay enabled; running nginx, Postfix, PHP-FPM and Kipsend services are reloaded.
# Costs: apt downloads (free). It never contacts a paid service and never runs certbot;
# issuing the certificate is a step you run yourself.
set -euo pipefail

SRC=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
RELEASE=""
APP_DIR=/opt/kipsend
DATA_DIR=/var/lib/kipsend
ENV_DEST=/etc/kipsend/env
LIBEXEC=/usr/local/libexec/kipsend
PHP_VER=8.3
NGINX_DIR=/etc/nginx
LE_LIVE=/etc/letsencrypt/live
START=no
STAMP=$(date +%Y%m%d%H%M%S)
TMPSRC=""
DISABLE_PENDING=""
# One cleanup for every exit path: the apt start-blocker and an unpacked release.
cleanup() {
    rm -f /usr/sbin/policy-rc.d
    # A run that stops inside apt must not leave new services enabled for the next boot.
    # shellcheck disable=SC2086
    [[ -z $DISABLE_PENDING ]] || disable_new_units $DISABLE_PENDING
    [[ -z $TMPSRC ]] || rm -rf "$TMPSRC"
}
trap cleanup EXIT

step() { printf '\n==> %s\n' "$*"; }
note() { printf '    %s\n' "$*"; }
die() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }

while [[ $# -gt 0 ]]; do
    case "$1" in
        --start) START=yes; shift ;;
        --release) RELEASE=${2:-}; [[ -n $RELEASE ]] || die "--release needs the path of a tarball"; shift 2 ;;
        -h|--help) sed -n '2,16p' "${BASH_SOURCE[0]}"; exit 0 ;;
        *) die "unknown option: $1 (try --help)" ;;
    esac
done

# --- 0. Guards ---------------------------------------------------------------
step "Checking the machine and the settings"
[[ $EUID -eq 0 ]] || die "run as root (sudo)"
[[ ${KIPSEND_CONFIRM:-} == yes ]] || die "this changes the whole server. Re-run with KIPSEND_CONFIRM=yes after reading this script."
# shellcheck disable=SC1091
. /etc/os-release
[[ ${ID}-${VERSION_ID} == ubuntu-24.04 ]] || die "only Ubuntu 24.04 LTS is supported (this is $PRETTY_NAME). It ships PHP 8.3, which the app needs."
note "OS: $PRETTY_NAME"

# The code to install: a release tarball (unpacked to a scratch folder) or the folder this
# script came from, which must already hold a production vendor/ (from build-release).
if [[ -n $RELEASE ]]; then
    [[ -f $RELEASE ]] || die "release tarball not found: $RELEASE"
    SRC=$(mktemp -d /var/tmp/kipsend-release.XXXXXX)
    TMPSRC=$SRC
    tar -xzf "$RELEASE" -C "$SRC" --no-same-owner
    note "unpacked $RELEASE"
fi
DEPLOY=$SRC/deploy
[[ -f $DEPLOY/install.sh && -f $SRC/bin/kipsend ]] || die "$SRC does not look like a Kipsend release"
[[ -f $SRC/vendor/autoload.php ]] || die "no vendor/ folder in $SRC. Build a release on your own machine with deploy/bin/build-release and use that."
if grep -q '"name": "phpunit/phpunit"' "$SRC/vendor/composer/installed.json" 2>/dev/null; then
    die "vendor/ in $SRC holds development packages. Build a release with deploy/bin/build-release (it installs without them)."
fi

# Settings to install: the file KIPSEND_ENV_FILE names, else deploy/env beside this code,
# else (an update from a tarball, which never carries one) the settings already installed.
env_source() {
    if [[ -n ${KIPSEND_ENV_FILE:-} ]]; then echo "$KIPSEND_ENV_FILE"
    elif [[ -f $DEPLOY/env || ! -f $ENV_DEST ]]; then echo "$DEPLOY/env"
    else echo "$ENV_DEST"; fi
}
ENV_SRC=$(env_source)
[[ -f $ENV_SRC ]] || die "$ENV_SRC not found. Copy deploy/env.example to deploy/env and fill it in."

# One setting as PHP will see it, read without running the file as code: systemd drops the
# spaces and quotes around a value, then config.php trims what is left.
env_as_app() { # env_as_app NAME
    local v
    v=$(grep -E "^[[:space:]]*$1=" "$ENV_SRC" | tail -n1 | cut -d= -f2- || true)
    v=${v#"${v%%[![:space:]]*}"}; v=${v%"${v##*[![:space:]]}"}
    case $v in
        \"*\" | \'*\') v=${v:1:${#v}-2} ;;
    esac
    v=${v#"${v%%[![:space:]]*}"}; v=${v%"${v##*[![:space:]]}"}
    printf '%s' "$v"
}

# One bin/kipsend command, as the app's user with the server's settings.
app_command() { # app_command NAME
    runuser -u kipsend -- bash -c "set -a; . '$ENV_DEST'; set +a; cd '$APP_DIR' && php bin/kipsend $1 >/dev/null"
}

HELO_NAME=$(env_as_app KIPSEND_HELO_NAME)
PUBLIC_HOST=$(env_as_app KIPSEND_PUBLIC_HOST)
SEED_BOUNCE_DOMAINS=$(env_as_app KIPSEND_BOUNCE_DOMAINS)
BIND_ADDRESS=$(env_as_app KIPSEND_BIND_ADDRESS)
SERVER_IP=$(env_as_app KIPSEND_SERVER_IP)
SECRET=$(env_as_app KIPSEND_SECRET)
ALERT_EMAIL=$(env_as_app KIPSEND_ALERT_EMAIL)

# An on/off switch as config.php reads it: case does not matter.
flag_on() { # flag_on NAME
    case $(env_as_app "$1" | tr '[:upper:]' '[:lower:]') in
        1 | true | yes | on) return 0 ;;
        *) return 1 ;;
    esac
}

# Request limit for /v1 in MB: 8 with attachments on, else 2.
api_body_mb() {
    if flag_on KIPSEND_ATTACHMENTS; then echo 8; else echo 2; fi
}
API_BODY_MB=$(api_body_mb)

# MTA-STS. These follow App\Mail\MtaSts: the app hashes the mode, the mail name and max_age
# into the id of the _mta-sts DNS record, so the served policy has to use the same three.
# Off with a relay provider, where this server does not receive the bounces.
mta_sts_on() {
    case $(env_as_app KIPSEND_PROVIDER | tr '[:upper:]' '[:lower:]') in
        ses | acs) return 1 ;;
    esac
    flag_on KIPSEND_MTA_STS
}
mta_sts_mode() {
    local m
    m=$(env_as_app KIPSEND_MTA_STS_MODE | tr '[:upper:]' '[:lower:]')
    case $m in
        testing | enforce | none) echo "$m" ;;
        *) echo testing ;;
    esac
}
mta_sts_max_age() { # mta_sts_max_age MODE
    if [[ $1 == enforce ]]; then echo 604800; else echo 86400; fi
}
MTA_STS_MODE=$(mta_sts_mode)
MTA_STS_MAX_AGE=$(mta_sts_max_age "$MTA_STS_MODE")

# config.php casts these to a number, which would read "1 year" as 1.
check_whole_numbers() {
    local n v
    for n in KIPSEND_UNSUBSCRIBE_DAYS KIPSEND_LOG_BATCH_PAUSE_MS; do
        v=$(env_as_app "$n")
        [[ -z $v || $v =~ ^[0-9]+$ ]] || die "$n must be a whole number, or leave the line out"
    done
}

host_re='^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$'
[[ $HELO_NAME =~ $host_re ]] || die "KIPSEND_HELO_NAME must be a lowercase host name"
[[ $PUBLIC_HOST =~ $host_re ]] || die "KIPSEND_PUBLIC_HOST must be a lowercase host name"
[[ $SERVER_IP =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ ]] || die "KIPSEND_SERVER_IP must be an IPv4 address"
[[ -z $BIND_ADDRESS || $BIND_ADDRESS =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ ]] || die "KIPSEND_BIND_ADDRESS must be empty or an IPv4 address"
check_whole_numbers
[[ $SECRET =~ ^[0-9a-f]{64}$ ]] || die "KIPSEND_SECRET must be 64 hex characters (openssl rand -hex 32)"
for d in $SEED_BOUNCE_DOMAINS; do [[ $d =~ $host_re ]] || die "bad bounce domain: $d"; done
[[ $(env_as_app KIP_DATA_DIR) == "$DATA_DIR" ]] || die "KIP_DATA_DIR must be $DATA_DIR (the unit files assume it)"
[[ $(env_as_app KIPSEND_DKIM_DIR) == "$DATA_DIR/dkim" ]] || die "KIPSEND_DKIM_DIR must be $DATA_DIR/dkim"
[[ $(env_as_app KIPSEND_POSTFIX_DIR) == "$DATA_DIR/postfix" ]] || die "KIPSEND_POSTFIX_DIR must be $DATA_DIR/postfix"
grep -Eq '^[[:space:]]*(KIP_TRUSTED_PROXY|KIPSEND_WEBHOOKS_ALLOW_HTTP)=.+' "$ENV_SRC" && die "KIP_TRUSTED_PROXY and KIPSEND_WEBHOOKS_ALLOW_HTTP are on/off by presence; remove those lines unless you mean them"
# Dev-only switch: it makes the app accept recipient domains that cannot receive mail.
grep -Eq '^[[:space:]]*KIPSEND_SKIP_RECIPIENT_DNS=.+' "$ENV_SRC" && die "KIPSEND_SKIP_RECIPIENT_DNS is for a laptop with no DNS, never a server; remove that line"
[[ $(env_as_app KIP_BASE_URL) == https://* ]] || die "KIP_BASE_URL must start with https://"
note "mail name $HELO_NAME, panel $PUBLIC_HOST, send API body limit $API_BODY_MB MB"

# Copies a template to its place with placeholders filled in. Keeps a backup of a changed file,
# named .bak: logrotate reads every other file in /etc/logrotate.d as configuration.
render() { # src dst mode owner:group [settings to keep, one "name = value" line each]
    local src=$1 dst=$2 mode=$3 owner=$4 keep=${5:-} tmp names
    tmp=$(mktemp)
    sed -e "s|@HELO_NAME@|$HELO_NAME|g" -e "s|@PUBLIC_HOST@|$PUBLIC_HOST|g" -e "s|@BIND_ADDRESS@|$BIND_ADDRESS|g" \
        -e "s|@API_BODY_MB@|$API_BODY_MB|g" -e "s|@MTA_STS_MODE@|$MTA_STS_MODE|g" \
        -e "s|@MTA_STS_MAX_AGE@|$MTA_STS_MAX_AGE|g" "$src" >"$tmp"
    if grep -q '@[A-Z_]*@' "$tmp"; then rm -f "$tmp"; die "unfilled placeholder left in $src"; fi
    if [[ -n $keep ]]; then
        # A kept line takes the template's place, so Postfix sees one value for each setting.
        names=$(sed 's/[[:space:]]*=.*//' <<<"$keep" | paste -sd'|' -)
        { grep -Ev "^($names)[[:space:]]*=" "$tmp" || true; printf '%s\n' "$keep"; } >"$tmp.kept"
        mv "$tmp.kept" "$tmp"
    fi
    mkdir -p "$(dirname "$dst")"
    if [[ -f $dst ]] && ! cmp -s "$tmp" "$dst"; then cp -p "$dst" "$dst.kipsend-bak-$STAMP.bak"; note "backed up $dst"; fi
    install -m "$mode" -o "${owner%%:*}" -g "${owner##*:}" "$tmp" "$dst"
    rm -f "$tmp"
    note "wrote $dst"
}

# SES mode needs lines in main.cf that the template does not have, which the admin adds by
# hand (docs/providers.md). This prints the ones in place now, so the rewrite keeps them and
# Postfix is not left delivering on its own. With any other provider it prints nothing, which
# is how a server goes back to delivering its own mail.
relay_lines() {
    [[ $(env_as_app KIPSEND_PROVIDER | tr '[:upper:]' '[:lower:]') == ses ]] || return 0
    [[ -n $(postconf -h relayhost 2>/dev/null || true) ]] || return 0
    postconf -n relayhost smtp_sasl_auth_enable smtp_sasl_password_maps smtp_sasl_security_options \
        smtp_tls_security_level smtp_tls_note_starttls_offer 2>/dev/null || true
}

# The rewrite removes a smarthost that relay_lines did not keep. Say so, because mail starts
# leaving from this server's own address.
note_dropped_relay() { # note_dropped_relay KEPT_LINES
    local host
    host=$(postconf -h relayhost 2>/dev/null || true)
    [[ -z $1 && -n $host ]] || return 0
    note "removing relayhost = $host, so Postfix will deliver directly. The old settings are in /etc/postfix/main.cf.kipsend-bak-$STAMP.bak"
}

# Installers before this one kept copies without .bak, and logrotate reads those too: the
# repeated log paths make it stop with an error.
retire_old_backups() { # retire_old_backups DIR
    local f
    for f in "$1"/kipsend.kipsend-bak-*; do
        [[ -f $f && $f != *.bak ]] || continue
        mv "$f" "$f.bak"
        note "added .bak to $f so logrotate skips it"
    done
}

# The MTA-STS policy site is enabled only while the feature is on and its certificate
# exists: nginx -t fails on a site whose certificate is missing. The installer never runs
# certbot; it prints the command.
mta_sts_site() {
    local link=$NGINX_DIR/sites-enabled/kipsend-mta-sts.conf site=$NGINX_DIR/sites-available/kipsend-mta-sts.conf
    local list=$DATA_DIR/postfix/kipsend-bounce-domains d names="" args=""
    if ! mta_sts_on; then
        rm -f "$link"
        return 0
    fi
    if [[ -f $LE_LIVE/kipsend-mta-sts/fullchain.pem ]]; then
        render "$DEPLOY/nginx/kipsend-mta-sts.conf" "$site" 0644 root:root
        ln -sf "$site" "$link"
        note "MTA-STS policy site enabled"
        return 0
    fi
    rm -f "$link"
    # The app owns this list: never follow a link, and use only well-formed names.
    if [[ -f $list && ! -L $list && ! -L $DATA_DIR/postfix ]]; then names=$(cat "$list"); fi
    [[ -n $names ]] || names=$(printf '%s' "$SEED_BOUNCE_DOMAINS" | tr ' ' '\n')
    while IFS= read -r d; do
        if [[ $d =~ $host_re ]]; then args+=" -d mta-sts.$d"; fi
    done <<<"$names"
    note "WARNING: MTA-STS is on but it has no certificate, so the policy is not served."
    note "Point mta-sts.<bounce domain> at this server for every bounce domain, then run:"
    note "certbot certonly --webroot -w /var/www/certbot --cert-name kipsend-mta-sts${args:- -d mta-sts.BOUNCE_DOMAIN} --email YOU@EXAMPLE.COM --agree-tos"
    note "and re-run this script."
}

# --- Units already in service ------------------------------------------------
# KEEP: in service before this run, so never disabled. LIVE: running, so given the new code
# and settings at the end. Both are space-separated strings.
# Enabled but stopped counts only once the env file exists, which is written after the disable
# step. A first install killed inside apt leaves its packages enabled; those get disabled.
snapshot_units() { # snapshot_units UNIT...
    local u
    KEEP=""
    LIVE=""
    for u in "$@"; do
        if systemctl is-active --quiet "$u"; then
            KEEP+=" $u"
            LIVE+=" $u"
        elif [[ -f $ENV_DEST ]] && systemctl is-enabled --quiet "$u" 2>/dev/null; then
            KEEP+=" $u"
        fi
    done
}

disable_new_units() { # disable_new_units UNIT...
    local u
    for u in "$@"; do
        if [[ " $KEEP " != *" $u "* ]]; then systemctl disable "$u" 2>/dev/null || true; fi
    done
}

# Reloads or restarts only what was running at the snapshot. OpenDKIM, Dovecot, Unbound and
# fail2ban are left alone.
apply_to_live() {
    local u applied=""
    [[ -n $LIVE ]] || return 0
    nginx -t # a broken config stops the script here, before anything is touched
    for u in nginx postfix "php$PHP_VER-fpm" kipsend-logd.service kipsend-webhooks.service; do
        [[ " $LIVE " == *" $u "* ]] || continue
        if ! systemctl is-active --quiet "$u"; then
            note "$u was running and has stopped; check: systemctl status $u"
            continue
        fi
        case $u in
            nginx | postfix) systemctl reload "$u" ;;
            *) systemctl try-restart "$u" ;;
        esac
        applied+=" $u"
    done
    [[ -z $applied ]] || note "reloaded or restarted:$applied"
}

# Points the system at Unbound. libc and PHP read /etc/resolv.conf, which Ubuntu links to
# systemd-resolved's stub, and the stub answers lookups of this server's own name and address
# from the hostname. server:check would read that and pass with no DNS records at all.
use_local_resolver() { # use_local_resolver ETC_DIR
    local etc=$1
    if systemctl is-active --quiet systemd-resolved; then
        install -d "$etc/systemd/resolved.conf.d"
        printf '[Resolve]\nDNS=127.0.0.1\nDomains=~.\nDNSSEC=no\n' >"$etc/systemd/resolved.conf.d/kipsend.conf"
        systemctl restart systemd-resolved
    fi
    if [[ -L $etc/resolv.conf ]]; then rm -f "$etc/resolv.conf"; fi
    printf 'nameserver 127.0.0.1\noptions edns0\n' >"$etc/resolv.conf"
    if [[ -f $etc/dhcp/dhclient.conf ]] && ! grep -q 'kipsend' "$etc/dhcp/dhclient.conf"; then
        printf '\n# kipsend: keep using the local resolver\nsupersede domain-name-servers 127.0.0.1;\n' >>"$etc/dhcp/dhclient.conf"
    fi
    # The stub also resolved the server's own hostname; without it, sudo warns on every call.
    if ! getent hosts "$(hostname)" >/dev/null; then
        printf '127.0.1.1 %s\n' "$(hostname)" >>"$etc/hosts"
    fi
    note "/etc/resolv.conf now points at Unbound"
}

# --- 1. Packages ---------------------------------------------------------------
step "Installing packages (no service is started)"
OS_UNITS="postfix opendkim dovecot unbound nginx php$PHP_VER-fpm fail2ban"
# Taken before apt, which enables whatever it installs.
# shellcheck disable=SC2086
snapshot_units $OS_UNITS kipsend-logd.service kipsend-webhooks.service
DISABLE_PENDING=$OS_UNITS
# Blocks apt from starting daemons while their default config is still in place.
printf '#!/bin/sh\nexit 101\n' >/usr/sbin/policy-rc.d
chmod 0755 /usr/sbin/policy-rc.d
export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
# Captured first: under pipefail, a pipe into `grep -q` fails when the writer is still writing.
has_candidate() { # has_candidate PACKAGE
    local policy
    policy=$(apt-cache policy "$1")
    [[ $policy =~ Candidate:\ [0-9] ]]
}
if ! has_candidate "php$PHP_VER-cli"; then
    die "php$PHP_VER is not in this system's package sources. Ubuntu 24.04 has it; check that the 'universe' and 'main' sources are enabled."
fi
printf 'postfix postfix/main_mailer_type select No configuration\npostfix postfix/mailname string %s\n' "$HELO_NAME" | debconf-set-selections
apt-get install -y -qq postfix opendkim opendkim-tools dovecot-core unbound \
    "php$PHP_VER-cli" "php$PHP_VER-fpm" "php$PHP_VER-sqlite3" "php$PHP_VER-curl" "php$PHP_VER-mbstring" \
    "php$PHP_VER-xml" "php$PHP_VER-zip" \
    nginx certbot sqlite3 rsyslog fail2ban logrotate rsync ssl-cert ca-certificates curl bind9-dnsutils netcat-openbsd
# Packages enable themselves for the next boot. Undo that until --start, so a reboot
# half way through does not bring up a mail server without TLS or DKIM. Units that were
# already in service stay enabled.
# shellcheck disable=SC2086
disable_new_units $OS_UNITS
DISABLE_PENDING=""
rm -f /usr/sbin/policy-rc.d

# --- 2. User and folders -------------------------------------------------------
step "Creating the app user and folders"
id kipsend >/dev/null 2>&1 || useradd --system --home-dir "$APP_DIR" --no-create-home --shell /usr/sbin/nologin --user-group kipsend
install -d -m 0755 -o root -g root "$APP_DIR" "$LIBEXEC"
install -d -m 0750 -o root -g kipsend /etc/kipsend
install -d -m 0750 -o kipsend -g kipsend "$DATA_DIR" /var/log/kipsend
# The app owns the data folder, so a link planted there must never steer anything root does.
# Root only hands back ownership, never following a link; the app's user does the rest.
# The databases hold API key hashes, sessions and message content: owner-only. They are made
# empty, so they never exist with the default umask; SQLite fills them in and gives its -wal
# and -shm files the same mode. The signer runs as kipsend too, so dkim/ is private to that
# one user, and it will not start without both tables (the app replaces them).
prepare_data_dir() {
    local link
    link=$(find "$DATA_DIR/" -mindepth 1 -type l -print -quit)
    [[ -z $link ]] || die "$link is a symbolic link. Kipsend never makes one there: find out what did, then remove it."
    # A restore, or a command run as root, can leave root-owned files behind.
    find "$DATA_DIR/" -mindepth 1 -maxdepth 1 \( -name '*.sqlite*' -o -name postfix -o -name dkim \) -exec chown -h kipsend:kipsend {} +
    runuser -u kipsend -- bash -c '
        set -eu
        umask 077
        cd "$1"
        mkdir -p postfix dkim
        chmod 0750 postfix
        chmod 0700 dkim
        for f in data.sqlite logs.sqlite cache.sqlite dkim/KeyTable dkim/SigningTable; do
            [ -e "$f" ] || : >"$f"
        done
        chmod 0600 ./*.sqlite*
    ' _ "$DATA_DIR"
}
prepare_data_dir
install -d -m 0700 -o root -g root /var/lib/kipsend-apply
install -d -m 0755 -o root -g root /var/www/certbot

# --- 3. Application code ---------------------------------------------------------
step "Copying the application and its libraries to $APP_DIR"
rsync -a --delete \
    --exclude '.git' --exclude 'tests/' --exclude 'research/' \
    --exclude 'docs/superpowers/' --exclude 'deploy/env' --exclude '*.sqlite*' \
    --exclude '.phpunit.result.cache' --exclude 'qa-full-reports/' --exclude 'daily-qa-reports/' \
    --exclude '.env' --exclude 'TODOS.md' --exclude 'handoff-*.md' --exclude 'node_modules/' \
    "$SRC/" "$APP_DIR/"
chown -R root:root "$APP_DIR"
note "PHP libraries came inside the release (vendor/); nothing is downloaded"

# --- 4. Environment file -----------------------------------------------------------
step "Installing the environment file"
if [[ $ENV_SRC -ef $ENV_DEST ]]; then
    note "keeping the settings in $ENV_DEST"
else
    if [[ -f $ENV_DEST ]] && ! cmp -s "$ENV_SRC" "$ENV_DEST"; then cp -p "$ENV_DEST" "$ENV_DEST.kipsend-bak-$STAMP"; note "backed up $ENV_DEST"; fi
    install -m 0640 -o root -g kipsend "$ENV_SRC" "$ENV_DEST"
fi

# --- 5. Helper programs --------------------------------------------------------------
step "Installing helper programs"
install -m 0755 "$DEPLOY/bin/ingest-bounce" "$LIBEXEC/ingest-bounce"
install -m 0755 "$DEPLOY/bin/kipsend-apply" "$LIBEXEC/apply"
install -m 0755 "$DEPLOY/dovecot/kipsend-smtp-user" /usr/local/sbin/kipsend-smtp-user
install -m 0755 "$DEPLOY/bin/kipsend" /usr/local/sbin/kipsend
install -d /etc/letsencrypt/renewal-hooks/deploy
install -m 0755 "$DEPLOY/bin/certbot-deploy-hook" /etc/letsencrypt/renewal-hooks/deploy/kipsend

# --- 5b. Database ------------------------------------------------------------------------------
# Ahead of the services: php-fpm already serves the new files, and they need the new tables.
step "Creating the databases"
app_command warmup:status
note "migrations ran"
# The domains port 587 may send as, written out now so the root helper can build Postfix's
# tables from them in step 7: a server being upgraded already has domains that send.
app_command senders:sync

# --- 6. Postfix ----------------------------------------------------------------------
step "Configuring Postfix"
RELAY_LINES=$(relay_lines)
[[ -z $RELAY_LINES ]] || note "keeping the SES relay settings already in main.cf"
note_dropped_relay "$RELAY_LINES"
render "$DEPLOY/postfix/main.cf" /etc/postfix/main.cf 0644 root:root "$RELAY_LINES"
# The provider slow-down limits live in main.cf and were just overwritten. Forget that
# they were applied, so the helper below adds them again.
rm -f /var/lib/kipsend-apply/postfix.sha
render "$DEPLOY/postfix/master.cf" /etc/postfix/master.cf 0644 root:root
render "$DEPLOY/postfix/header_checks" /etc/postfix/header_checks 0644 root:root
render "$DEPLOY/postfix/bounce_recipients" /etc/postfix/bounce_recipients 0644 root:root
# Bounce domains: the app writes the list (one per sending domain) and kipsend-apply
# rebuilds /etc/postfix/bounce_domains from it. Postfix needs a map file to start, so
# make an empty one now; the optional seed from the env file only gives the app's list a
# first value, and the app's hourly job replaces the list from its database.
[[ -f /etc/postfix/bounce_domains ]] || echo "# (no bounce domains yet)" >/etc/postfix/bounce_domains
if [[ -n $SEED_BOUNCE_DOMAINS && ! -f $DATA_DIR/postfix/kipsend-bounce-domains ]]; then
    read -ra seed <<<"$SEED_BOUNCE_DOMAINS"
    printf '%s\n' "${seed[@]}" | runuser -u kipsend -- sh -c 'umask 022; cat >"$1"' _ "$DATA_DIR/postfix/kipsend-bounce-domains"
    note "seeded the bounce domain list with: $SEED_BOUNCE_DOMAINS"
fi
postmap hash:/etc/postfix/bounce_domains
# Seed the provider routing map so Postfix can start; kipsend-apply replaces it.
[[ -f /etc/postfix/kipsend-transport ]] || echo "# (every provider is at full speed)" >/etc/postfix/kipsend-transport
postmap hash:/etc/postfix/kipsend-transport
# Same for the do-not-send list; kipsend-apply replaces it from the app's file.
[[ -f /etc/postfix/kipsend-suppressed ]] || echo "# (nobody is suppressed yet)" >/etc/postfix/kipsend-suppressed
postmap hash:/etc/postfix/kipsend-suppressed
touch /etc/aliases
if [[ -n $ALERT_EMAIL && $ALERT_EMAIL =~ ^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+$ ]]; then
    grep -v '^root:' /etc/aliases >/etc/aliases.new || true
    echo "root: $ALERT_EMAIL" >>/etc/aliases.new
    mv /etc/aliases.new /etc/aliases
fi
echo "$HELO_NAME" >/etc/mailname
newaliases
postfix check
note "postfix check passed"

# --- 7. OpenDKIM -----------------------------------------------------------------------
step "Configuring OpenDKIM"
render "$DEPLOY/opendkim/opendkim.conf" /etc/opendkim.conf 0644 root:root
install -d -m 0755 /etc/opendkim
render "$DEPLOY/opendkim/TrustedHosts" /etc/opendkim/TrustedHosts 0644 root:root
# Run the signer as kipsend, with its socket in a folder Postfix can reach.
render "$DEPLOY/systemd/opendkim-kipsend.conf" /etc/systemd/system/opendkim.service.d/kipsend.conf 0644 root:root
systemctl daemon-reload
"$LIBEXEC/apply" || note "apply reported a problem (see above); fix before --start"

# --- 8. Dovecot --------------------------------------------------------------------------
step "Configuring Dovecot (login checks only)"
render "$DEPLOY/dovecot/dovecot.conf" /etc/dovecot/dovecot.conf 0644 root:root
[[ -f /etc/dovecot/users ]] || install -m 0640 -o root -g dovecot /dev/null /etc/dovecot/users
note "add a login with: kipsend-smtp-user add NAME"

# --- 9. Unbound and DNS ------------------------------------------------------------------
step "Configuring Unbound (resolver switch happens at --start)"
render "$DEPLOY/unbound/kipsend.conf" /etc/unbound/unbound.conf.d/kipsend.conf 0644 root:root

# --- 10. PHP-FPM and nginx ----------------------------------------------------------------
step "Configuring PHP-FPM"
POOL_DIR=/etc/php/$PHP_VER/fpm/pool.d
[[ -f $POOL_DIR/www.conf ]] && mv "$POOL_DIR/www.conf" "$POOL_DIR/www.conf.disabled"
render "$DEPLOY/php-fpm/kipsend.conf" "$POOL_DIR/kipsend.conf" 0644 root:root
render "$DEPLOY/systemd/php-fpm-kipsend.conf" "/etc/systemd/system/php$PHP_VER-fpm.service.d/kipsend.conf" 0644 root:root

step "Configuring nginx"
render "$DEPLOY/nginx/kipsend-fastcgi.conf" /etc/nginx/snippets/kipsend-fastcgi.conf 0644 root:root
if [[ -f /etc/letsencrypt/live/kipsend/fullchain.pem ]]; then
    render "$DEPLOY/nginx/kipsend.conf" /etc/nginx/sites-available/kipsend.conf 0644 root:root
    note "certificate found: full HTTPS site installed"
else
    render "$DEPLOY/nginx/kipsend-bootstrap.conf" /etc/nginx/sites-available/kipsend.conf 0644 root:root
    note "no certificate yet: port 80 only. After DNS points here, issue one (docs/deploy.md), then re-run this script."
fi
ln -sf /etc/nginx/sites-available/kipsend.conf /etc/nginx/sites-enabled/kipsend.conf
mta_sts_site
rm -f /etc/nginx/sites-enabled/default

# --- 11. systemd, logs, fail2ban ----------------------------------------------------------------
step "Installing systemd units, log rotation and the fail2ban jail"
for f in "$DEPLOY"/systemd/kipsend-*; do
    render "$f" "/etc/systemd/system/$(basename "$f")" 0644 root:root
done
systemctl daemon-reload
retire_old_backups /etc/logrotate.d
render "$DEPLOY/logrotate/kipsend" /etc/logrotate.d/kipsend 0644 root:root
render "$DEPLOY/fail2ban/kipsend.local" /etc/fail2ban/jail.d/kipsend.local 0644 root:root

# --- 13. Stop here unless asked ---------------------------------------------------------------------
if [[ $START != yes ]]; then
    # A server started by an earlier release still resolves through systemd-resolved's stub.
    if [[ -f /etc/systemd/resolved.conf.d/kipsend.conf && -L /etc/resolv.conf ]] && systemctl is-active --quiet unbound; then
        use_local_resolver /etc
    fi
    apply_to_live
    # Postfix enabled or running means --start has happened: no first-install checklist.
    if [[ " $KEEP " == *" postfix "* ]]; then
        if [[ " $LIVE " == *" postfix "* ]]; then
            step "Done. The services that were running were reloaded or restarted."
            note "OpenDKIM, Dovecot, Unbound and fail2ban were not restarted (docs/deploy.md)."
        else
            step "Done. Postfix is not running and nothing was started."
            note "To bring everything up, run it again the same way: install.sh --start"
        fi
        exit 0
    fi
    step "Done. Nothing was started or enabled."
    cat <<NEXT
    Next:
      1. Publish DNS (docs/deploy.md), then start only the web server for the certificate:
           systemctl start nginx
           certbot certonly --webroot -w /var/www/certbot --cert-name kipsend -d $PUBLIC_HOST $( [[ $HELO_NAME != "$PUBLIC_HOST" ]] && echo "-d $HELO_NAME" ) --email YOU@EXAMPLE.COM --agree-tos
      2. Create a login for the legacy site:  kipsend-smtp-user add NAME
      3. Open ports 22, 25, 80, 443 and 587 in ufw and nothing else (docs/deploy.md).
      4. Create the first domain and key (docs/deploy.md), then:
           sudo KIPSEND_CONFIRM=yes $DEPLOY/install.sh --start
      5. Make your dashboard login:  kipsend user:create YOU@EXAMPLE.COM --admin
NEXT
    exit 0
fi

# --- 14. Start -----------------------------------------------------------------------------------------
step "Starting services"
[[ -f /etc/letsencrypt/live/kipsend/fullchain.pem ]] || die "no certificate at /etc/letsencrypt/live/kipsend/. Postfix and nginx need it. Issue it first (docs/deploy.md)."
nginx -t

systemctl enable --now unbound
for _ in 1 2 3 4 5; do grep -q . <<<"$(dig +short +time=2 +tries=1 @127.0.0.1 example.com A)" && break; sleep 1; done
grep -q . <<<"$(dig +short +time=2 +tries=1 @127.0.0.1 example.com A)" || die "the local resolver does not answer; not switching the system to it"
use_local_resolver /etc

systemctl enable --now opendkim
systemctl enable --now dovecot
systemctl enable --now postfix
systemctl enable --now "php$PHP_VER-fpm"
systemctl enable --now nginx
systemctl enable --now fail2ban
systemctl enable --now kipsend-logd.service kipsend-webhooks.service
systemctl enable --now kipsend-apply.path kipsend-apply.timer
systemctl enable --now kipsend-cron-hourly.timer kipsend-cron-sixhourly.timer kipsend-cron-daily.timer
# enable --now leaves a running service as it was.
apply_to_live
step "Started. Run deploy/verify.sh next."
