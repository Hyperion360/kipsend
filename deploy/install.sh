#!/usr/bin/env bash
# Kipsend installer for a fresh Debian 12 or Ubuntu 24.04 server. Review before running.
#
#   sudo KIPSEND_CONFIRM=yes ./deploy/install.sh           # install and configure, start nothing
#   sudo KIPSEND_CONFIRM=yes ./deploy/install.sh --start   # also enable and start everything
#
# Safe to run again: each step checks before it changes anything, and a config file that
# differs from the template is copied to <file>.kipsend-bak-<time> first.
# Costs: apt downloads and a Packagist download (free). It never contacts a paid service
# and never runs certbot; issuing the certificate is a step you run yourself.
set -euo pipefail

SRC=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
DEPLOY=$SRC/deploy
APP_DIR=/opt/kipsend
DATA_DIR=/var/lib/kipsend
ENV_DEST=/etc/kipsend/env
LIBEXEC=/usr/local/libexec/kipsend
PHP_VER=8.3
START=no
STAMP=$(date +%Y%m%d%H%M%S)

step() { printf '\n==> %s\n' "$*"; }
note() { printf '    %s\n' "$*"; }
die() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }

for arg in "$@"; do
    case "$arg" in
        --start) START=yes ;;
        -h|--help) sed -n '2,12p' "${BASH_SOURCE[0]}"; exit 0 ;;
        *) die "unknown option: $arg (try --help)" ;;
    esac
done

# --- 0. Guards ---------------------------------------------------------------
step "Checking the machine and the settings"
[[ $EUID -eq 0 ]] || die "run as root (sudo)"
[[ ${KIPSEND_CONFIRM:-} == yes ]] || die "this changes the whole server. Re-run with KIPSEND_CONFIRM=yes after reading this script."
# shellcheck disable=SC1091
. /etc/os-release
case "${ID}-${VERSION_ID}" in
    debian-12|ubuntu-24.04) note "OS: $PRETTY_NAME" ;;
    *) die "only Debian 12 and Ubuntu 24.04 are supported (this is $PRETTY_NAME)" ;;
esac

ENV_SRC=${KIPSEND_ENV_FILE:-$DEPLOY/env}
[[ -f $ENV_SRC ]] || die "$ENV_SRC not found. Copy deploy/env.example to deploy/env and fill it in."

# Read one value without running the file as code.
envval() {
    local v
    v=$(grep -E "^$1=" "$ENV_SRC" | tail -n1 | cut -d= -f2- || true)
    v=${v#\'}; v=${v%\'}
    printf '%s' "$v"
}
HELO_NAME=$(envval KIPSEND_HELO_NAME)
PUBLIC_HOST=$(envval KIPSEND_PUBLIC_HOST)
BOUNCE_DOMAINS=$(envval KIPSEND_BOUNCE_DOMAINS)
BIND_ADDRESS=$(envval KIPSEND_BIND_ADDRESS)
SERVER_IP=$(envval KIPSEND_SERVER_IP)
SECRET=$(envval KIPSEND_SECRET)
ALERT_EMAIL=$(envval KIPSEND_ALERT_EMAIL)

host_re='^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$'
[[ $HELO_NAME =~ $host_re ]] || die "KIPSEND_HELO_NAME must be a lowercase host name"
[[ $PUBLIC_HOST =~ $host_re ]] || die "KIPSEND_PUBLIC_HOST must be a lowercase host name"
[[ $SERVER_IP =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ ]] || die "KIPSEND_SERVER_IP must be an IPv4 address"
[[ -z $BIND_ADDRESS || $BIND_ADDRESS =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ ]] || die "KIPSEND_BIND_ADDRESS must be empty or an IPv4 address"
[[ $SECRET =~ ^[0-9a-f]{64}$ ]] || die "KIPSEND_SECRET must be 64 hex characters (openssl rand -hex 32)"
[[ -n $BOUNCE_DOMAINS ]] || die "KIPSEND_BOUNCE_DOMAINS is empty"
for d in $BOUNCE_DOMAINS; do [[ $d =~ $host_re ]] || die "bad bounce domain: $d"; done
[[ $(envval KIP_DATA_DIR) == "$DATA_DIR" ]] || die "KIP_DATA_DIR must be $DATA_DIR (the unit files assume it)"
[[ $(envval KIPSEND_DKIM_DIR) == "$DATA_DIR/dkim" ]] || die "KIPSEND_DKIM_DIR must be $DATA_DIR/dkim"
[[ $(envval KIPSEND_POSTFIX_DIR) == "$DATA_DIR/postfix" ]] || die "KIPSEND_POSTFIX_DIR must be $DATA_DIR/postfix"
grep -Eq '^(KIP_TRUSTED_PROXY|KIPSEND_WEBHOOKS_ALLOW_HTTP)=.+' "$ENV_SRC" && die "KIP_TRUSTED_PROXY and KIPSEND_WEBHOOKS_ALLOW_HTTP are on/off by presence; remove those lines unless you mean them"
[[ $(envval KIP_BASE_URL) == https://* ]] || die "KIP_BASE_URL must start with https://"
note "mail name $HELO_NAME, panel $PUBLIC_HOST, bounce domains: $BOUNCE_DOMAINS"

# Copies a template to its place with placeholders filled in. Keeps a backup of a changed file.
render() { # src dst mode owner:group
    local src=$1 dst=$2 mode=$3 owner=$4 tmp
    tmp=$(mktemp)
    sed -e "s|@HELO_NAME@|$HELO_NAME|g" -e "s|@PUBLIC_HOST@|$PUBLIC_HOST|g" -e "s|@BIND_ADDRESS@|$BIND_ADDRESS|g" "$src" >"$tmp"
    if grep -q '@[A-Z_]*@' "$tmp"; then rm -f "$tmp"; die "unfilled placeholder left in $src"; fi
    mkdir -p "$(dirname "$dst")"
    if [[ -f $dst ]] && ! cmp -s "$tmp" "$dst"; then cp -p "$dst" "$dst.kipsend-bak-$STAMP"; note "backed up $dst"; fi
    install -m "$mode" -o "${owner%%:*}" -g "${owner##*:}" "$tmp" "$dst"
    rm -f "$tmp"
    note "wrote $dst"
}

# --- 1. Packages ---------------------------------------------------------------
step "Installing packages (no service is started)"
# Blocks apt from starting daemons while their default config is still in place.
printf '#!/bin/sh\nexit 101\n' >/usr/sbin/policy-rc.d
chmod 0755 /usr/sbin/policy-rc.d
trap 'rm -f /usr/sbin/policy-rc.d' EXIT
export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
if ! apt-cache policy "php$PHP_VER-cli" | grep -q 'Candidate: [0-9]'; then
    die "php$PHP_VER is not in this system's package sources. Ubuntu 24.04 has it. On Debian 12 you must add a third-party PHP repository yourself (see docs/deploy.md), then re-run."
fi
printf 'postfix postfix/main_mailer_type select No configuration\npostfix postfix/mailname string %s\n' "$HELO_NAME" | debconf-set-selections
apt-get install -y -qq postfix opendkim opendkim-tools dovecot-core unbound \
    "php$PHP_VER-cli" "php$PHP_VER-fpm" "php$PHP_VER-sqlite3" "php$PHP_VER-curl" "php$PHP_VER-mbstring" \
    nginx certbot sqlite3 acl rsyslog fail2ban logrotate composer rsync ssl-cert ca-certificates curl bind9-dnsutils netcat-openbsd
# Packages enable themselves for the next boot. Undo that until --start, so a reboot
# half way through does not bring up a mail server without TLS or DKIM.
for u in postfix opendkim dovecot unbound nginx "php$PHP_VER-fpm" fail2ban; do
    systemctl disable "$u" >/dev/null 2>&1 || true
done
rm -f /usr/sbin/policy-rc.d
trap - EXIT

# --- 2. User and folders -------------------------------------------------------
step "Creating the app user and folders"
id kipsend >/dev/null 2>&1 || useradd --system --home-dir "$APP_DIR" --no-create-home --shell /usr/sbin/nologin --user-group kipsend
install -d -m 0755 -o root -g root "$APP_DIR" "$LIBEXEC"
install -d -m 0750 -o root -g kipsend /etc/kipsend
install -d -m 0750 -o kipsend -g kipsend "$DATA_DIR" "$DATA_DIR/postfix" /var/log/kipsend
# The signer reads this folder through its group; the app owns what is inside.
install -d -m 2750 -o kipsend -g opendkim "$DATA_DIR/dkim"
install -d -m 0700 -o root -g root /var/lib/kipsend-apply
install -d -m 0755 -o root -g root /var/www/certbot

# --- 3. Application code ---------------------------------------------------------
step "Copying the application to $APP_DIR"
rsync -a --delete \
    --exclude '.git/' --exclude 'vendor/' --exclude 'tests/' --exclude 'research/' \
    --exclude 'docs/superpowers/' --exclude 'deploy/env' --exclude '*.sqlite*' \
    --exclude '.phpunit.result.cache' --exclude 'qa-full-reports/' --exclude 'daily-qa-reports/' \
    --exclude '.env' --exclude 'TODOS.md' --exclude 'handoff-*.md' \
    "$SRC/" "$APP_DIR/"
chown -R root:root "$APP_DIR"
step "Installing PHP libraries with Composer (downloads from Packagist)"
(cd "$APP_DIR" && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction --quiet)
chown -R root:root "$APP_DIR"

# --- 4. Environment file -----------------------------------------------------------
step "Installing the environment file"
if [[ -f $ENV_DEST ]] && ! cmp -s "$ENV_SRC" "$ENV_DEST"; then cp -p "$ENV_DEST" "$ENV_DEST.kipsend-bak-$STAMP"; note "backed up $ENV_DEST"; fi
install -m 0640 -o root -g kipsend "$ENV_SRC" "$ENV_DEST"

# --- 5. Helper programs --------------------------------------------------------------
step "Installing helper programs"
install -m 0755 "$DEPLOY/bin/ingest-bounce" "$LIBEXEC/ingest-bounce"
install -m 0755 "$DEPLOY/bin/kipsend-apply" "$LIBEXEC/apply"
install -m 0755 "$DEPLOY/dovecot/kipsend-smtp-user" /usr/local/sbin/kipsend-smtp-user
install -d /etc/letsencrypt/renewal-hooks/deploy
install -m 0755 "$DEPLOY/bin/certbot-deploy-hook" /etc/letsencrypt/renewal-hooks/deploy/kipsend

# --- 6. Postfix ----------------------------------------------------------------------
step "Configuring Postfix"
render "$DEPLOY/postfix/main.cf" /etc/postfix/main.cf 0644 root:root
render "$DEPLOY/postfix/master.cf" /etc/postfix/master.cf 0644 root:root
render "$DEPLOY/postfix/header_checks" /etc/postfix/header_checks 0644 root:root
render "$DEPLOY/postfix/bounce_recipients" /etc/postfix/bounce_recipients 0644 root:root
{
    echo "# Written by install.sh from KIPSEND_BOUNCE_DOMAINS. Edit that, then re-run install.sh."
    for d in $BOUNCE_DOMAINS; do echo "$d kipsend-bounce:"; done
} >/etc/postfix/bounce_domains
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
# The signer will not start without both tables, so create empty ones. The app replaces them.
for t in KeyTable SigningTable; do
    [[ -f $DATA_DIR/dkim/$t ]] || install -m 0640 -o kipsend -g opendkim /dev/null "$DATA_DIR/dkim/$t"
done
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
rm -f /etc/nginx/sites-enabled/default

# --- 11. systemd, logs, fail2ban ----------------------------------------------------------------
step "Installing systemd units, log rotation and the fail2ban jail"
for f in "$DEPLOY"/systemd/kipsend-*; do
    render "$f" "/etc/systemd/system/$(basename "$f")" 0644 root:root
done
systemctl daemon-reload
render "$DEPLOY/logrotate/kipsend" /etc/logrotate.d/kipsend 0644 root:root
render "$DEPLOY/fail2ban/kipsend.local" /etc/fail2ban/jail.d/kipsend.local 0644 root:root

# --- 12. Database ---------------------------------------------------------------------------------
step "Creating the databases"
runuser -u kipsend -- bash -c "set -a; . '$ENV_DEST'; set +a; cd '$APP_DIR' && php bin/kipsend warmup:status >/dev/null"
note "migrations ran"

# --- 13. Stop here unless asked ---------------------------------------------------------------------
if [[ $START != yes ]]; then
    step "Done. Nothing was started or enabled."
    cat <<NEXT
    Next:
      1. Publish DNS (docs/deploy.md), then start only the web server for the certificate:
           systemctl start nginx
           certbot certonly --webroot -w /var/www/certbot --cert-name kipsend -d $PUBLIC_HOST $( [[ $HELO_NAME != "$PUBLIC_HOST" ]] && echo "-d $HELO_NAME" ) --email YOU@EXAMPLE.COM --agree-tos
      2. Create a login for the legacy site:  kipsend-smtp-user add NAME
      3. Create the first domain and key (docs/deploy.md), then:
           sudo KIPSEND_CONFIRM=yes $DEPLOY/install.sh --start
NEXT
    exit 0
fi

# --- 14. Start -----------------------------------------------------------------------------------------
step "Starting services"
[[ -f /etc/letsencrypt/live/kipsend/fullchain.pem ]] || die "no certificate at /etc/letsencrypt/live/kipsend/. Postfix and nginx need it. Issue it first (docs/deploy.md)."
if [[ -f /etc/nginx/sites-available/kipsend.conf ]] && ! grep -q 'listen 443' /etc/nginx/sites-available/kipsend.conf; then
    render "$DEPLOY/nginx/kipsend.conf" /etc/nginx/sites-available/kipsend.conf 0644 root:root
fi
nginx -t

systemctl enable --now unbound
for _ in 1 2 3 4 5; do dig +short +time=2 +tries=1 @127.0.0.1 example.com A | grep -q . && break; sleep 1; done
dig +short +time=2 +tries=1 @127.0.0.1 example.com A | grep -q . || die "the local resolver does not answer; not switching the system to it"
if systemctl is-active --quiet systemd-resolved; then
    install -d /etc/systemd/resolved.conf.d
    printf '[Resolve]\nDNS=127.0.0.1\nDomains=~.\nDNSSEC=no\n' >/etc/systemd/resolved.conf.d/kipsend.conf
    systemctl restart systemd-resolved
    note "systemd-resolved now forwards to Unbound"
else
    if [[ -L /etc/resolv.conf ]]; then rm -f /etc/resolv.conf; fi
    printf 'nameserver 127.0.0.1\noptions edns0\n' >/etc/resolv.conf
    if [[ -f /etc/dhcp/dhclient.conf ]] && ! grep -q 'kipsend' /etc/dhcp/dhclient.conf; then
        printf '\n# kipsend: keep using the local resolver\nsupersede domain-name-servers 127.0.0.1;\n' >>/etc/dhcp/dhclient.conf
    fi
    note "/etc/resolv.conf now points at Unbound"
fi

systemctl enable --now opendkim
systemctl enable --now dovecot
systemctl enable --now postfix
systemctl enable --now "php$PHP_VER-fpm"
systemctl enable --now nginx
systemctl enable --now fail2ban
systemctl enable --now kipsend-logd.service kipsend-webhooks.service
systemctl enable --now kipsend-apply.path kipsend-apply.timer
systemctl enable --now kipsend-cron-hourly.timer kipsend-cron-sixhourly.timer kipsend-cron-daily.timer
step "Started. Run deploy/verify.sh next."
