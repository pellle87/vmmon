#!/usr/bin/env bash
# ============================================================================
#  VM Monitor (vmmon) – automatic installer
#  Supports: Debian 11/12/13 and Ubuntu 22.04/24.04 (apt). Run as root.
#
#  Does: installs dependencies, configures MariaDB/MySQL, PHP-FPM and
#        Apache or Nginx (performance + security), downloads and unpacks
#        vmmon.zip, creates the database/user, config.local.php, secret.php,
#        the systemd service vmmon-worker, HTTPS (Let's Encrypt/self-signed).
#
#  Usage:
#     sudo bash install-vmmon.sh              (asks for everything)
#     sudo bash install-vmmon.sh --yes        (unattended, uses environment variables/defaults)
#
#  Environment variables (skip the matching question):
#     VMMON_ZIP        URL or path to vmmon.zip
#     VMMON_DOMAIN     domain/IP the site is reached on
#     VMMON_WEB        apache | nginx
#     VMMON_DB         mariadb | mysql
#     VMMON_DIR        install directory (default /var/www/vmmon)
#     VMMON_DB_ROOT_PASS, VMMON_DB_NAME, VMMON_DB_USER, VMMON_DB_PASS
#     VMMON_TLS        none | letsencrypt | selfsigned
#     VMMON_EMAIL      email for Let's Encrypt
#     VMMON_PROXIES    IP addresses of a reverse proxy (comma-separated), optional
#     VMMON_TZ         time zone, e.g. Europe/Stockholm
#     VMMON_PHP        PHP version installed from Ondřej Surý's package source (default 8.5),
#                      or 'distro' to use the distribution's own PHP
#     VMMON_ZABBIX     yes | no   install the vmmon-zabbix service for Zabbix agents in active mode
#                      (default no; always asked unless --yes)
#     VMMON_ZABBIX_FW  yes | no   open port 10051/tcp in ufw for it (default no)
# ============================================================================
set -Eeuo pipefail

VMMON_PHP=${VMMON_PHP:-8.5}
YES=0
for a in "$@"; do case "$a" in -y|--yes) YES=1 ;; -h|--help) sed -n '2,31p' "$0"; exit 0 ;; esac; done

# ---------- output ----------
if [[ -t 1 ]]; then B=$'\e[1m'; G=$'\e[32m'; Y=$'\e[33m'; R=$'\e[31m'; C=$'\e[36m'; N=$'\e[0m'; else B=;G=;Y=;R=;C=;N=; fi
info(){ printf '%s\n' "${C}➜${N} $*"; }
ok(){   printf '%s\n' "${G}✔${N} $*"; }
warn(){ printf '%s\n' "${Y}!${N} $*" >&2; }
die(){  printf '%s\n' "${R}✖ $*${N}" >&2; exit 1; }
hdr(){  printf '\n%s\n' "${B}== $* ==${N}"; }
trap 'die "Installation aborted at line $LINENO (command: $BASH_COMMAND)"' ERR

TMPD=""; MYCNF=""
cleanup(){ [[ -n $MYCNF && -f $MYCNF ]] && rm -f "$MYCNF"; [[ -n $TMPD && -d $TMPD ]] && rm -rf "$TMPD"; return 0; }
trap cleanup EXIT

# ---------- helpers ----------
ask(){ # ask VAR "question" "standard"
  local var=$1 prompt=$2 def=${3:-} ans=""
  [[ -n ${!var:-} ]] && return 0
  if (( YES )); then printf -v "$var" '%s' "$def"; return 0; fi
  read -r -p "  $prompt${def:+ [$def]}: " ans || true
  printf -v "$var" '%s' "${ans:-$def}"
}
choose(){ # choose VAR "question" standard val1 val2 ...
  local var=$1 prompt=$2 def=$3; shift 3
  local opts=("$@") ans=""
  if [[ -n ${!var:-} ]]; then return 0; fi
  if (( YES )); then printf -v "$var" '%s' "$def"; return 0; fi
  while :; do
    read -r -p "  $prompt (${opts[*]}) [$def]: " ans || true; ans=${ans:-$def}
    for o in "${opts[@]}"; do [[ $ans == "$o" ]] && { printf -v "$var" '%s' "$ans"; return 0; }; done
    warn "Choose one of: ${opts[*]}"
  done
}
genpw(){ head -c 96 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | cut -c1-"${1:-24}"; }
ask_secret(){ # ask_secret VAR "question"   (empty = random)
  local var=$1 prompt=$2 a="" b=""
  [[ -n ${!var:-} ]] && return 0
  if (( YES )); then printf -v "$var" '%s' "$(genpw)"; GENERATED+=("$var"); return 0; fi
  while :; do
    read -r -s -p "  $prompt (empty = generate a strong password): " a || true; echo
    if [[ -z $a ]]; then printf -v "$var" '%s' "$(genpw)"; GENERATED+=("$var"); return 0; fi
    read -r -s -p "  Repeat the password: " b || true; echo
    [[ $a == "$b" ]] || { warn "The passwords do not match."; continue; }
    (( ${#a} >= 8 )) || { warn "At least 8 characters."; continue; }
    printf -v "$var" '%s' "$a"; return 0
  done
}
GENERATED=()
sql_esc(){ local s=$1; s=${s//\\/\\\\}; s=${s//\'/\\\'}; printf '%s' "$s"; }
php_esc(){ local s=$1; s=${s//\\/\\\\}; s=${s//\'/\\\'}; printf '%s' "$s"; }
ram_mb(){ awk '/MemTotal/ {printf "%d", $2/1024}' /proc/meminfo; }
clamp(){ local v=$1 lo=$2 hi=$3; (( v<lo )) && v=$lo; (( v>hi )) && v=$hi; printf '%d' "$v"; }
pkg_installed(){ dpkg -s "$1" >/dev/null 2>&1; }
pkg_available(){ apt-cache policy "$1" 2>/dev/null | awk '/Candidate:/ {print $2}' | grep -vq '(none)'; }
apt_i(){ DEBIAN_FRONTEND=noninteractive apt-get install -y -qq --no-install-recommends "$@" >/dev/null; }

# ---------- preflight checks ----------
preflight(){
  [[ $EUID -eq 0 ]] || die "Run the script as root (sudo bash $0)."
  [[ -r /etc/os-release ]] || die "Cannot find /etc/os-release."
  # shellcheck disable=SC1091
  . /etc/os-release
  case "${ID:-}${ID_LIKE:-}" in *debian*|*ubuntu*) ;; *) die "Only Debian/Ubuntu (apt) is supported by this script. Your distribution: ${PRETTY_NAME:-unknown}." ;; esac
  command -v apt-get >/dev/null || die "apt-get is missing."
  OSNAME=${PRETTY_NAME:-$ID}
  ok "System: $OSNAME, RAM: $(ram_mb) MB"
}

# ---------- questions ----------
gather(){
  hdr "Settings"
  local defdom; defdom=$(hostname -f 2>/dev/null || hostname)
  ask VMMON_DOMAIN "Domain or IP address VM Monitor is reached on" "$defdom"
  ask VMMON_ZIP "Download link (URL) or path to vmmon.zip" ""
  [[ -n $VMMON_ZIP ]] || die "No source given for vmmon.zip."
  choose VMMON_WEB "Web server" apache apache nginx
  local defdb=mariadb; pkg_installed mysql-server && defdb=mysql
  choose VMMON_DB "Database server" "$defdb" mariadb mysql
  ask VMMON_DIR "Install directory" "/var/www/vmmon"
  ask VMMON_DB_NAME "Database name" "vmmon"
  ask VMMON_DB_USER "Database user for vmmon" "vmmon"
  ask_secret VMMON_DB_PASS "Password for the database user '$VMMON_DB_USER'"
  ask_secret VMMON_DB_ROOT_PASS "Password for the database root user (new, or the existing one if already set)"
  choose VMMON_TLS "HTTPS" none none letsencrypt selfsigned
  if [[ $VMMON_TLS == letsencrypt ]]; then
    ask VMMON_EMAIL "Email address for Let's Encrypt (renewal warnings)" ""
    [[ -n $VMMON_EMAIL ]] || die "An email address is required for Let's Encrypt."
    [[ $VMMON_DOMAIN =~ ^[0-9.]+$ ]] && die "Let's Encrypt needs a domain name, not an IP address."
  fi
  ask VMMON_PROXIES "IP address(es) of a reverse proxy in front of the server, e.g. Nginx Proxy Manager (comma-separated, empty = none)" ""
  local deftz; deftz=$(timedatectl show -p Timezone --value 2>/dev/null || echo UTC)
  ask VMMON_TZ "Time zone for PHP" "$deftz"
  # Zabbix active mode: always asked (without --yes), default is no. If the service already exists (upgrade) it is kept without asking.
  if [[ -z ${VMMON_ZABBIX:-} && -f /etc/systemd/system/vmmon-zabbix.service ]]; then VMMON_ZABBIX=yes; fi
  if [[ -z ${VMMON_ZABBIX:-} ]] && ! (( YES )); then
    echo
    echo "  Zabbix agents in active mode: the agent then connects to VM Monitor (port 10051) instead of the other way around."
    echo "  This needs an extra service, vmmon-zabbix. It does not listen on anything until you turn the feature on"
    echo "  under Settings → Zabbix, and it can also alert if the background service (worker) stops."
  fi
  choose VMMON_ZABBIX "Install the vmmon-zabbix service (Zabbix active mode)?" no no yes
  if [[ $VMMON_ZABBIX == yes ]] && command -v ufw >/dev/null && ufw status 2>/dev/null | grep -q '^Status: active'; then
    choose VMMON_ZABBIX_FW "ufw is active. Open port 10051/tcp for the Zabbix agents?" no no yes
  fi
  VMMON_ZABBIX_FW=${VMMON_ZABBIX_FW:-no}
  [[ $VMMON_WEB == apache || $VMMON_WEB == nginx ]] || die "VMMON_WEB must be apache or nginx."
  [[ $VMMON_DB == mariadb || $VMMON_DB == mysql ]] || die "VMMON_DB must be mariadb or mysql."
  [[ $VMMON_TLS == none || $VMMON_TLS == letsencrypt || $VMMON_TLS == selfsigned ]] || die "VMMON_TLS must be none, letsencrypt or selfsigned."
  [[ $VMMON_ZABBIX == yes || $VMMON_ZABBIX == no ]] || die "VMMON_ZABBIX must be yes or no."
  [[ $VMMON_ZABBIX_FW == yes || $VMMON_ZABBIX_FW == no ]] || die "VMMON_ZABBIX_FW must be yes or no."
  [[ $VMMON_DIR == /* && $VMMON_DIR != "/" ]] || die "Invalid install directory."
  [[ $VMMON_DB_NAME =~ ^[A-Za-z0-9_]+$ ]] || die "The database name may only contain A–Z, 0–9 and _."
  [[ $VMMON_DB_USER =~ ^[A-Za-z0-9_]+$ ]] || die "The database user may only contain A–Z, 0–9 and _."
  [[ $VMMON_DOMAIN =~ ^[A-Za-z0-9.:_-]+$ ]] || die "Invalid domain/address."
  if ! (( YES )); then
    echo; echo "  Summary:"
    echo "    Address:     $VMMON_DOMAIN ($VMMON_TLS)"
    echo "    Web server:  $VMMON_WEB      Database: $VMMON_DB ($VMMON_DB_NAME / $VMMON_DB_USER)"
    echo "    Directory:   $VMMON_DIR"
    echo "    Source:      $VMMON_ZIP"
    echo "    Zabbix active service (vmmon-zabbix): $VMMON_ZABBIX"
    read -r -p "  Continue? [Y/n]: " go || true
    [[ ${go:-Y} =~ ^[JjYy]$ ]] || die "Cancelled by the user."
  fi
}

# ---------- PHP package source (Ondřej Surý) ----------
# Debian and Ubuntu often lag behind with PHP, so by default we add Ondřej Surý's package source and install PHP 8.5.
add_php_repo(){
  [[ $VMMON_PHP == distro ]] && return 0
  [[ $VMMON_PHP =~ ^8\.[0-9]+$ ]] || die "VMMON_PHP must be a version like 8.5, or 'distro'."
  hdr "PHP $VMMON_PHP (package source from Ondřej Surý)"
  apt_i ca-certificates curl lsb-release gnupg
  if [[ ${ID:-} == ubuntu ]]; then
    apt_i software-properties-common
    add-apt-repository -y ppa:ondrej/php >/dev/null 2>&1 || die "Could not add ppa:ondrej/php (no internet access to launchpad.net?). Set VMMON_PHP=distro to use the distribution's PHP."
  else
    local kd; kd=$(mktemp -d)
    curl -fsSL --retry 3 --connect-timeout 15 -o "$kd/k.deb" https://packages.sury.org/debsuryorg-archive-keyring.deb || die "Could not fetch the key from packages.sury.org. Set VMMON_PHP=distro to use the distribution's PHP."
    dpkg -i "$kd/k.deb" >/dev/null; rm -rf "$kd"
    echo "deb [signed-by=/usr/share/keyrings/deb.sury.org-php.gpg] https://packages.sury.org/php/ $(lsb_release -sc) main" > /etc/apt/sources.list.d/php.list
  fi
  DEBIAN_FRONTEND=noninteractive apt-get update -qq >/dev/null
  pkg_available "php$VMMON_PHP-cli" || die "php$VMMON_PHP-cli is not in the package source for your distribution. Choose another version in VMMON_PHP or set VMMON_PHP=distro."
  ok "Package source added"
}

# ---------- packages ----------
install_packages(){
  hdr "Installing packages"
  info "Updating package lists…"
  DEBIAN_FRONTEND=noninteractive apt-get update -qq >/dev/null
  add_php_repo
  local pk=(ca-certificates curl unzip openssl iputils-ping fping snmp)
  if [[ $VMMON_PHP == distro ]]; then pk+=(php-cli php-fpm php-mysql php-curl php-snmp php-mbstring php-xml php-zip)
  else local v=$VMMON_PHP; pk+=("php$v-cli" "php$v-fpm" "php$v-mysql" "php$v-curl" "php$v-snmp" "php$v-mbstring" "php$v-xml" "php$v-zip"); fi
  [[ $VMMON_DB == mariadb ]] && pk+=(mariadb-server mariadb-client) || pk+=(mysql-server mysql-client)
  if [[ $VMMON_DB == mysql ]] && ! pkg_available mysql-server; then die "mysql-server is not in your distribution's package source (Debian only has MariaDB). Choose mariadb."; fi
  [[ $VMMON_WEB == apache ]] && pk+=(apache2) || pk+=(nginx)
  [[ $VMMON_TLS == letsencrypt ]] && { [[ $VMMON_WEB == apache ]] && pk+=(certbot python3-certbot-apache) || pk+=(certbot python3-certbot-nginx); }
  info "Installing: ${pk[*]}"
  apt_i "${pk[@]}"
  if ! command -v fping >/dev/null; then
    info "fping did not get installed, trying it on its own…"
    apt_i fping || warn "Could not install fping ($(apt-cache policy fping 2>/dev/null | sed -n 's/^ *Candidate: *//p' | head -1)). Check: apt-get install fping"
  fi
  if [[ $VMMON_PHP != distro ]]; then update-alternatives --set php "/usr/bin/php$VMMON_PHP" >/dev/null 2>&1 || true; fi
  PHPV=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
  php -r 'exit(PHP_MAJOR_VERSION>=8?0:1);' || die "PHP $PHPV is too old – VM Monitor needs PHP 8+. Let the script add Ondřej Surý's package source (remove VMMON_PHP=distro)."
  for m in pdo_mysql curl openssl snmp mbstring; do php -m | grep -qix "$m" || die "The PHP extension $m is missing."; done
  ok "PHP $PHPV with all required extensions"
  WEBUSER=www-data
  getent passwd "$WEBUSER" >/dev/null || die "The user $WEBUSER is missing."
}

# ---------- database ----------
db_service(){ if systemctl list-unit-files 2>/dev/null | grep -q '^mariadb.service'; then echo mariadb; else echo mysql; fi; }
dbx(){ if [[ -n $MYCNF ]]; then mysql --defaults-extra-file="$MYCNF" --default-character-set=utf8mb4 "$@"; else mysql -uroot --default-character-set=utf8mb4 "$@"; fi; }

configure_db(){
  hdr "Database ($VMMON_DB)"
  local mem svc bp mc; mem=$(ram_mb); svc=$(db_service)
  bp=$(clamp $(( mem / 4 )) 128 4096)
  mc=$(clamp $(( mem / 8 )) 60 300)
  install -d /etc/mysql/conf.d
  cat > /etc/mysql/conf.d/99-vmmon.cnf <<EOF
# Created by install-vmmon.sh – performance and security for VM Monitor
[mysqld]
bind-address                   = 127.0.0.1
skip-name-resolve
character-set-server           = utf8mb4
collation-server               = utf8mb4_unicode_ci
innodb_buffer_pool_size        = ${bp}M
# Monitoring writes constantly; 2 = fsync once per second instead of per transaction
# (after a power loss at most about 1 s of data can be lost, the database stays consistent)
innodb_flush_log_at_trx_commit = 2
innodb_file_per_table          = 1
max_connections                = ${mc}
local_infile                   = 0
EOF
  systemctl enable --now "$svc" >/dev/null 2>&1 || true
  systemctl restart "$svc"
  local i; for i in $(seq 1 30); do mysqladmin -uroot status >/dev/null 2>&1 && break; mysqladmin --defaults-extra-file=/dev/null ping >/dev/null 2>&1 && break; sleep 1; done

  # Root password: try via socket (freshly installed server), otherwise with the given password
  MYCNF=$(mktemp); chmod 600 "$MYCNF"
  local cp=${VMMON_DB_ROOT_PASS//\\/\\\\}; cp=${cp//\"/\\\"}
  printf '[client]\nuser=root\npassword="%s"\n' "$cp" > "$MYCNF"
  local rp; rp=$(sql_esc "$VMMON_DB_ROOT_PASS")
  if mysql -uroot -e 'SELECT 1' >/dev/null 2>&1; then
    info "Setting the root password and hardening the database…"
    if mysql --version | grep -qi mariadb; then
      mysql -uroot -e "ALTER USER 'root'@'localhost' IDENTIFIED VIA unix_socket OR mysql_native_password USING PASSWORD('$rp');"
    else
      mysql -uroot -e "ALTER USER 'root'@'localhost' IDENTIFIED WITH caching_sha2_password BY '$rp';"
    fi
  elif mysql --defaults-extra-file="$MYCNF" -e 'SELECT 1' >/dev/null 2>&1; then
    info "The database root password was correct – skipping the change."
  else
    die "Cannot log in as database root (neither via socket nor with the given password)."
  fi
  dbx -e "DROP USER IF EXISTS ''@'localhost'; DROP USER IF EXISTS ''@'$(hostname)'; DROP DATABASE IF EXISTS test; FLUSH PRIVILEGES;" 2>/dev/null || true

  local un pw; un=$(sql_esc "$VMMON_DB_USER"); pw=$(sql_esc "$VMMON_DB_PASS")
  dbx <<SQL
CREATE DATABASE IF NOT EXISTS \`$VMMON_DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$un'@'localhost' IDENTIFIED BY '$pw';
ALTER USER '$un'@'localhost' IDENTIFIED BY '$pw';
GRANT ALL PRIVILEGES ON \`$VMMON_DB_NAME\`.* TO '$un'@'localhost';
FLUSH PRIVILEGES;
SQL
  ok "Database '$VMMON_DB_NAME' and user '$VMMON_DB_USER' ready (buffer pool ${bp} MB, max ${mc} connections)"
}

import_schema(){
  local have; have=$(dbx -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$VMMON_DB_NAME' AND table_name='users'")
  if [[ $have -ge 1 ]]; then
    warn "The database already has tables – sql/schema.sql is not imported. When upgrading: run the latest sql/N.NN.sql against the database (see README.txt)."
    return 0
  fi
  [[ -f $VMMON_DIR/sql/schema.sql ]] || die "sql/schema.sql is missing in $VMMON_DIR."
  head -2 "$VMMON_DIR/sql/schema.sql" | grep -qi 'CREATE DATABASE' || die "Unexpected format of sql/schema.sql (line 1 should be CREATE DATABASE)."
  if ! tail -n +3 "$VMMON_DIR/sql/schema.sql" | dbx "$VMMON_DB_NAME"; then
    # Remove half-finished tables so a new run can import from scratch
    dbx -e "DROP DATABASE \`$VMMON_DB_NAME\`; CREATE DATABASE \`$VMMON_DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;" >/dev/null 2>&1 || true
    die "Importing the database schema failed. The database has been cleared – run the script again."
  fi
  ok "Database schema imported"
}

# ---------- download and unpack ----------
fetch_app(){
  hdr "Fetching VM Monitor"
  TMPD=$(mktemp -d)
  local zip="$TMPD/vmmon.zip"
  if [[ $VMMON_ZIP =~ ^https?:// ]]; then
    info "Downloading $VMMON_ZIP"
    curl -fL --retry 3 --connect-timeout 15 -o "$zip" "$VMMON_ZIP" || die "The download failed."
  else
    [[ -f $VMMON_ZIP ]] || die "The file $VMMON_ZIP does not exist."
    cp "$VMMON_ZIP" "$zip"
  fi
  unzip -tq "$zip" >/dev/null || die "The file is not a valid zip (check the link)."
  unzip -q "$zip" -d "$TMPD/x"
  local root="$TMPD/x"
  [[ -f $root/lib.php ]] || { local sub; sub=$(find "$root" -maxdepth 2 -name lib.php -printf '%h\n' | head -1); [[ -n $sub ]] && root=$sub; }
  [[ -f $root/lib.php && -f $root/sql/schema.sql ]] || die "The zip does not look like VM Monitor (lib.php/sql/schema.sql missing)."
  SRC=$root

  UPGRADE=0
  if [[ -f $VMMON_DIR/lib.php ]]; then
    UPGRADE=1
    local bk="/root/vmmon-backup-$(date +%Y%m%d-%H%M%S).tar.gz"
    info "Existing installation found – taking a backup: $bk"
    tar -czf "$bk" -C "$(dirname "$VMMON_DIR")" "$(basename "$VMMON_DIR")"
  fi
  install -d "$VMMON_DIR"
  # Keep local configuration and key when upgrading
  cp -a "$SRC"/. "$VMMON_DIR"/
  ok "Files placed in $VMMON_DIR"
}

write_config(){
  hdr "Configuration"
  local f="$VMMON_DIR/config.local.php"
  local keep=0
  if (( UPGRADE )) && [[ -f $f ]]; then
    keep=1
    # Re-run/upgrade: the database user's password must not change behind config.local.php's back.
    # If the password was generated now we keep the one already in the file, otherwise the one you entered is written to the file.
    local oldp; oldp=$(php -r 'error_reporting(0); require $argv[1]; echo defined("DB_PASS")?DB_PASS:"";' "$f" 2>/dev/null || true)
    if [[ -n $oldp && $oldp != "$VMMON_DB_PASS" ]]; then
      if printf '%s\n' "${GENERATED[@]:-}" | grep -qx VMMON_DB_PASS; then
        VMMON_DB_PASS=$oldp
        info "Keeping the database password from the existing config.local.php"
      else
        keep=0
        info "Updating config.local.php with the database password you entered"
      fi
    else
      info "Keeping the existing config.local.php"
    fi
  fi
  if (( ! keep )); then
    cat > "$f" <<EOF
<?php // Created by install-vmmon.sh
const DB_DSN='mysql:host=localhost;dbname=$(php_esc "$VMMON_DB_NAME");charset=utf8mb4';
const DB_USER='$(php_esc "$VMMON_DB_USER")';
const DB_PASS='$(php_esc "$VMMON_DB_PASS")';
EOF
  fi
  local sf="$VMMON_DIR/secret.php"
  if [[ ! -f $sf ]]; then
    printf "<?php return '%s';\n" "$(head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n')" > "$sf"
    ok "Created secret.php (encryption key – BACK IT UP!)"
  fi
  # Permissions: the code is owned by root and only readable by the web user
  chown -R root:"$WEBUSER" "$VMMON_DIR"
  # The built-in updater (Settings -> Update) runs as the web server user and replaces files in place,
  # so every folder must be writable by the group. Others get no access at all.
  find "$VMMON_DIR" -type d -exec chmod 2770 {} +
  find "$VMMON_DIR" -type f -exec chmod 660 {} +
  chmod 600 "$f" "$sf"; chown "$WEBUSER":"$WEBUSER" "$f" "$sf"
  find "$VMMON_DIR/extras" -name '*.sh' -exec chmod 770 {} + 2>/dev/null || true
  # Folders the app writes to itself: the icon library (Settings → Icons, download) and backups
  # Backups preferably outside the web root (the app picks <directory>/../vmmon-backups if it is writable)
  install -d -o "$WEBUSER" -g "$WEBUSER" -m 750 "$(dirname "$VMMON_DIR")/vmmon-backups" 2>/dev/null || true
  install -d "$VMMON_DIR/assets/chkicons/lib" "$VMMON_DIR/backups"
  chown -R "$WEBUSER":"$WEBUSER" "$VMMON_DIR/assets/chkicons" "$VMMON_DIR/backups"
  find "$VMMON_DIR/assets/chkicons" "$VMMON_DIR/backups" -type d -exec chmod 750 {} +
  find "$VMMON_DIR/assets/chkicons" "$VMMON_DIR/backups" -type f -exec chmod 640 {} +
  ok "File permissions set (folders group-writable for the updater; config.local.php/secret.php: $WEBUSER only)"
}

# ---------- PHP ----------
configure_php(){
  hdr "PHP-FPM $PHPV"
  local mem; mem=$(ram_mb)
  local maxc; maxc=$(clamp $(( mem * 40 / 100 / 40 )) 5 60)
  local secure=0; [[ $VMMON_TLS != none ]] && secure=1
  cat > "/etc/php/$PHPV/mods-available/vmmon.ini" <<EOF
; Created by install-vmmon.sh
expose_php = Off
date.timezone = ${VMMON_TZ}
opcache.enable = 1
opcache.memory_consumption = 128
opcache.interned_strings_buffer = 16
opcache.max_accelerated_files = 4000
opcache.validate_timestamps = 1
opcache.revalidate_freq = 10
realpath_cache_size = 4096K
realpath_cache_ttl = 600
EOF
  phpenmod -v "$PHPV" vmmon
  # Own pool so other sites on the server are not affected
  local pool="/etc/php/$PHPV/fpm/pool.d/vmmon.conf"
  cat > "$pool" <<EOF
; Created by install-vmmon.sh
[vmmon]
user = $WEBUSER
group = $WEBUSER
listen = /run/php/vmmon.sock
listen.owner = $WEBUSER
listen.group = $WEBUSER
listen.mode = 0660
pm = dynamic
pm.max_children = $maxc
pm.start_servers = $(clamp $(( maxc / 4 )) 2 10)
pm.min_spare_servers = 2
pm.max_spare_servers = $(clamp $(( maxc / 2 )) 4 20)
pm.max_requests = 500
request_terminate_timeout = 120s
catch_workers_output = yes
php_admin_value[memory_limit] = 256M
php_admin_value[max_execution_time] = 60
php_admin_value[upload_max_filesize] = 256M
php_admin_value[post_max_size] = 260M
php_admin_flag[display_errors] = off
php_admin_flag[log_errors] = on
php_admin_value[error_log] = /var/log/php${PHPV}-fpm-vmmon.log
php_admin_flag[allow_url_include] = off
php_admin_flag[session.use_strict_mode] = on
php_admin_flag[session.cookie_httponly] = on
php_admin_value[session.cookie_samesite] = Lax
; session.cookie_secure is not set here: the app chooses per request (https → secure), otherwise logging in via http://localhost on the server itself would not work
; exec() is needed for ping; other shell functions are disabled for the web (worker/CLI are not affected)
php_admin_value[disable_functions] = passthru,shell_exec,system,proc_open,popen,pcntl_exec,show_source,highlight_file
EOF
  php-fpm"$PHPV" -t >/dev/null 2>&1 || die "The PHP-FPM configuration is invalid (php-fpm$PHPV -t)."
  systemctl enable --now "php${PHPV}-fpm" >/dev/null 2>&1 || true
  systemctl restart "php${PHPV}-fpm"
  # The log page reads journalctl via PHP
  usermod -aG systemd-journal "$WEBUSER" 2>/dev/null || true
  ok "PHP-FPM pool 'vmmon' (max $maxc processes), opcache, hardening"
}

# ---------- web server ----------
DENY_RE='^/(config|config\.local|secret|lib|[a-z0-9_]+_lib|settings_recv_head|settings_traps|lang|worker|recv|zbx-active|dbbackup)\.php$'
write_apache(){
  hdr "Apache"
  a2dismod -q mpm_prefork "php${PHPV}" 2>/dev/null || true
  a2enmod -q mpm_event proxy proxy_fcgi setenvif headers rewrite deflate expires >/dev/null 2>&1 || true
  [[ $VMMON_TLS != none ]] && a2enmod -q ssl http2 >/dev/null 2>&1 || true
  cat > /etc/apache2/conf-available/vmmon-security.conf <<'EOF'
ServerTokens Prod
ServerSignature Off
TraceEnable Off
EOF
  a2enconf -q vmmon-security >/dev/null 2>&1 || true
  local vh=/etc/apache2/sites-available/vmmon.conf
  local common
  common=$(cat <<EOF
  ServerName $VMMON_DOMAIN
  DocumentRoot $VMMON_DIR
  DirectoryIndex index.php
  <Directory $VMMON_DIR>
    Options -Indexes -MultiViews +FollowSymLinks
    AllowOverride None
    Require all granted
  </Directory>
  <FilesMatch "\.php\$">
    SetHandler "proxy:unix:/run/php/vmmon.sock|fcgi://localhost"
  </FilesMatch>
  # Files that must never be reachable from outside
  <LocationMatch "^/(config|config\.local|secret|lib|[a-z0-9_]+_lib|settings_recv_head|settings_traps|lang|worker|recv|zbx-active|dbbackup)\.php\$">
    Require all denied
  </LocationMatch>
  <FilesMatch "\.(sql|txt|sh|service|example|md|log|bak)\$">
    Require all denied
  </FilesMatch>
  # robots.txt tells search engines to stay away: it must be readable
  <Files "robots.txt">
    Require all granted
  </Files>
  <LocationMatch "^/(extras|backups|update_tmp)/">
    Require all denied
  </LocationMatch>
  Header always set X-Content-Type-Options "nosniff"
  Header always set X-Frame-Options "SAMEORIGIN"
  Header always set Referrer-Policy "same-origin"
  <Location "/assets/">
    Header set Cache-Control "public, max-age=300"
  </Location>
  AddOutputFilterByType DEFLATE text/html text/css application/javascript application/json image/svg+xml
  LimitRequestBody 10485760
  ErrorLog \${APACHE_LOG_DIR}/vmmon-error.log
  CustomLog \${APACHE_LOG_DIR}/vmmon-access.log combined
EOF
)
  if [[ $VMMON_TLS == selfsigned ]]; then
    make_selfsigned
    cat > "$vh" <<EOF
<VirtualHost *:80>
  ServerName $VMMON_DOMAIN
  RewriteEngine On
  RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]
</VirtualHost>
<VirtualHost *:443>
$common
  Protocols h2 http/1.1
  SSLEngine on
  SSLCertificateFile /etc/ssl/vmmon/vmmon.crt
  SSLCertificateKeyFile /etc/ssl/vmmon/vmmon.key
  SSLProtocol -all +TLSv1.2 +TLSv1.3
</VirtualHost>
EOF
  else
    cat > "$vh" <<EOF
<VirtualHost *:80>
$common
</VirtualHost>
EOF
  fi
  [[ $WEB_FRESH == 1 ]] && a2dissite -q 000-default >/dev/null 2>&1 || true
  a2ensite -q vmmon >/dev/null
  apache2ctl configtest >/dev/null 2>&1 || { apache2ctl configtest; die "The Apache configuration is invalid."; }
  systemctl enable --now apache2 >/dev/null 2>&1 || true
  systemctl reload apache2 || systemctl restart apache2
  ok "Apache ready (event MPM + PHP-FPM)"
}

write_nginx(){
  hdr "Nginx"
  local snippet='
  root '"$VMMON_DIR"';
  index index.php;
  client_max_body_size 260m;
  server_tokens off;
  add_header X-Content-Type-Options "nosniff" always;
  add_header X-Frame-Options "SAMEORIGIN" always;
  add_header Referrer-Policy "same-origin" always;
  add_header X-Robots-Tag "noindex, nofollow, noarchive, nosnippet, noimageindex" always;
  location = /robots.txt { try_files $uri =404; }
  location ~* '"$DENY_RE"' { deny all; return 404; }
  location ~* \.(sql|txt|sh|service|example|md|log|bak)$ { deny all; return 404; }
  location ^~ /extras/ { deny all; return 404; }
  location ^~ /backups/ { deny all; return 404; }
  location ^~ /update_tmp/ { deny all; return 404; }
  location ^~ /assets/ { expires 5m; add_header Cache-Control "public"; try_files $uri =404; }
  location / { try_files $uri $uri/ =404; }
  location ~ \.php$ {
    include snippets/fastcgi-php.conf;
    fastcgi_pass unix:/run/php/vmmon.sock;
    fastcgi_read_timeout 90s;
  }'
  local vh=/etc/nginx/sites-available/vmmon
  # gzip: only add it if nginx does not already have it (Ubuntu has "gzip on" in nginx.conf, duplicates are an error)
  rm -f /etc/nginx/conf.d/vmmon-gzip.conf
  # Try in turn until nginx -t passes: with gzip on, only gzip_types, otherwise no gzip file of our own
  local gz=/etc/nginx/conf.d/vmmon-gzip.conf gt='gzip_types text/css application/javascript application/json image/svg+xml text/plain;'
  printf 'gzip on;\n%s\n' "$gt" > "$gz"
  if ! nginx -t >/dev/null 2>&1; then
    printf '%s\n' "$gt" > "$gz"
    nginx -t >/dev/null 2>&1 || rm -f "$gz"
  fi
  if [[ $VMMON_TLS == selfsigned ]]; then
    make_selfsigned
    cat > "$vh" <<EOF
server {
  listen 80;
  listen [::]:80;
  server_name $VMMON_DOMAIN;
  return 301 https://\$host\$request_uri;
}
server {
  listen 443 ssl;
  listen [::]:443 ssl;
  http2 on;
  server_name $VMMON_DOMAIN;
  ssl_certificate /etc/ssl/vmmon/vmmon.crt;
  ssl_certificate_key /etc/ssl/vmmon/vmmon.key;
  ssl_protocols TLSv1.2 TLSv1.3;
  ssl_session_cache shared:SSL:10m;
$snippet
}
EOF
  else
    cat > "$vh" <<EOF
server {
  listen 80;
  listen [::]:80;
  server_name $VMMON_DOMAIN;
$snippet
}
EOF
  fi
  ln -sf "$vh" /etc/nginx/sites-enabled/vmmon
  [[ $WEB_FRESH == 1 ]] && rm -f /etc/nginx/sites-enabled/default
  # "http2 on;" needs nginx >= 1.25.1; older versions use "listen 443 ssl http2"
  if [[ $VMMON_TLS == selfsigned ]] && ! nginx -t >/dev/null 2>&1; then
    sed -i '/^  http2 on;$/d; s/listen 443 ssl;/listen 443 ssl http2;/; s/listen \[::\]:443 ssl;/listen [::]:443 ssl http2;/' "$vh"
  fi
  nginx -t >/dev/null 2>&1 || { nginx -t; die "The Nginx configuration is invalid."; }
  systemctl enable --now nginx >/dev/null 2>&1 || true
  systemctl reload nginx || systemctl restart nginx
  ok "Nginx ready (PHP-FPM via socket)"
}

make_selfsigned(){
  install -d -m 755 /etc/ssl/vmmon
  if [[ ! -f /etc/ssl/vmmon/vmmon.crt ]]; then
    local san="DNS:$VMMON_DOMAIN"; [[ $VMMON_DOMAIN =~ ^[0-9.]+$ ]] && san="IP:$VMMON_DOMAIN"
    openssl req -x509 -nodes -newkey rsa:3072 -days 825 -keyout /etc/ssl/vmmon/vmmon.key -out /etc/ssl/vmmon/vmmon.crt \
      -subj "/CN=$VMMON_DOMAIN" -addext "subjectAltName=$san" >/dev/null 2>&1
    chmod 600 /etc/ssl/vmmon/vmmon.key
    ok "Self-signed certificate created (valid 825 days)"
  fi
}

letsencrypt(){
  [[ $VMMON_TLS == letsencrypt ]] || return 0
  hdr "Let's Encrypt"
  local plug=--nginx; [[ $VMMON_WEB == apache ]] && plug=--apache
  if certbot $plug -d "$VMMON_DOMAIN" --non-interactive --agree-tos -m "$VMMON_EMAIL" --redirect --no-eff-email >/tmp/certbot-vmmon.log 2>&1; then
    ok "Certificate issued and renewal scheduled (certbot.timer)"
    # HSTS only once the certificate works
    if [[ $VMMON_WEB == apache ]]; then
      local lf=/etc/apache2/sites-available/vmmon-le-ssl.conf
      [[ -f $lf ]] && sed -i '/<\/VirtualHost>/i\  Header always set Strict-Transport-Security "max-age=15552000"' "$lf" && systemctl reload apache2 || true
    else
      sed -i '0,/server_tokens off;/s//server_tokens off;\n  add_header Strict-Transport-Security "max-age=15552000" always;/' /etc/nginx/sites-available/vmmon && nginx -t >/dev/null 2>&1 && systemctl reload nginx || true
    fi
  else
    warn "Let's Encrypt failed (see /tmp/certbot-vmmon.log). Common causes: DNS does not point here, port 80 is blocked. The site runs over HTTP for now – run later: certbot $plug -d $VMMON_DOMAIN"
    VMMON_TLS=none
  fi
}

# ---------- service ----------
install_service(){
  hdr "Background service (vmmon-worker)"
  cat > /etc/systemd/system/vmmon-worker.service <<EOF
[Unit]
Description=VM Monitor worker (checks, hosts and alerts)
After=network-online.target mysql.service mariadb.service
Wants=network-online.target

[Service]
User=$WEBUSER
WorkingDirectory=$VMMON_DIR
ExecStart=$(command -v php) $VMMON_DIR/worker.php
Restart=always
RestartSec=5
PrivateTmp=yes
ProtectHome=yes

[Install]
WantedBy=multi-user.target
EOF
  systemctl daemon-reload
  systemctl enable vmmon-worker >/dev/null 2>&1
  systemctl restart vmmon-worker
  sleep 3
  if systemctl is-active --quiet vmmon-worker; then ok "The vmmon-worker service is running$(systemctl is-enabled --quiet vmmon-worker && echo ' and starts automatically on reboot')"; else warn "vmmon-worker did not start – see: journalctl -u vmmon-worker -n 50"; fi
  # fping pings many devices in parallel (the worker falls back to plain ping if it does not work for the service user)
  if command -v fping >/dev/null; then
    if su -s /bin/sh "$WEBUSER" -c 'fping -C 1 -q -t 500 127.0.0.1' >/dev/null 2>&1; then ok "fping works for $WEBUSER (parallel ping)"; else if command -v setcap >/dev/null && setcap cap_net_raw+ep "$(command -v fping)" 2>/dev/null && su -s /bin/sh "$WEBUSER" -c 'fping -C 1 -q -t 500 127.0.0.1' >/dev/null 2>&1; then ok "fping works for $WEBUSER after setting cap_net_raw (parallel ping)"; else warn "fping is installed but does not work for $WEBUSER – vmmon uses plain ping (check: getcap \$(command -v fping); inside an unprivileged container raw sockets can be blocked)"; fi; fi
  else warn "fping is missing – vmmon uses plain ping one at a time"; fi
  # Listener for Zabbix agents in active mode (only if you chose it). It opens no port until it is turned on under Settings > Zabbix.
  # Large UDP receive buffer so syslog/traps are not dropped in bursts (the receiver asks for 16 MB)
  printf '# Created by install-vmmon.sh – large UDP buffer for vmmon-recv\nnet.core.rmem_max = 16777216\n' > /etc/sysctl.d/99-vmmon.conf
  sysctl -q -p /etc/sysctl.d/99-vmmon.conf >/dev/null 2>&1 || warn "Could not set net.core.rmem_max (takes effect after a reboot)"
  # Receiver for SNMP traps and syslog. Listens on UDP 162 and 514 (can be changed under Settings > Trap / syslog).
  cat > /etc/systemd/system/vmmon-recv.service <<EOF
[Unit]
Description=VM Monitor receiver for SNMP traps and syslog
After=network-online.target mysql.service mariadb.service
Wants=network-online.target

[Service]
User=$WEBUSER
WorkingDirectory=$VMMON_DIR
ExecStart=$(command -v php) $VMMON_DIR/recv.php
AmbientCapabilities=CAP_NET_BIND_SERVICE
CapabilityBoundingSet=CAP_NET_BIND_SERVICE
Restart=always
RestartSec=5
PrivateTmp=yes
ProtectHome=yes

[Install]
WantedBy=multi-user.target
EOF
  systemctl daemon-reload
  systemctl enable vmmon-recv >/dev/null 2>&1
  systemctl restart vmmon-recv
  sleep 2
  if systemctl is-active --quiet vmmon-recv; then ok "The vmmon-recv service is running$(systemctl is-enabled --quiet vmmon-recv && echo ' and starts automatically on reboot') (SNMP traps UDP 162, syslog UDP 514)"; else warn "vmmon-recv did not start – see: journalctl -u vmmon-recv -n 50"; fi
  if [[ $VMMON_ZABBIX == yes ]]; then
  cat > /etc/systemd/system/vmmon-zabbix.service <<EOF
[Unit]
Description=VM Monitor Zabbix active listener
After=network-online.target mysql.service mariadb.service
Wants=network-online.target

[Service]
User=$WEBUSER
WorkingDirectory=$VMMON_DIR
ExecStart=$(command -v php) $VMMON_DIR/zbx-active.php
Restart=always
RestartSec=5
PrivateTmp=yes
ProtectHome=yes

[Install]
WantedBy=multi-user.target
EOF
  systemctl daemon-reload
  systemctl enable vmmon-zabbix >/dev/null 2>&1
  systemctl restart vmmon-zabbix
  if systemctl is-active --quiet vmmon-zabbix; then ok "The vmmon-zabbix service is running$(systemctl is-enabled --quiet vmmon-zabbix && echo ' and starts automatically on reboot') (it only listens once active mode is turned on in Settings > Zabbix)"; else warn "vmmon-zabbix did not start – see: journalctl -u vmmon-zabbix -n 50"; fi
  fi
}

firewall(){
  if command -v ufw >/dev/null && ufw status 2>/dev/null | grep -q '^Status: active'; then
    ufw allow 80/tcp >/dev/null; ufw allow 443/tcp >/dev/null
    ok "ufw: ports 80 and 443 opened"
    if [[ $VMMON_ZABBIX == yes && $VMMON_ZABBIX_FW == yes ]]; then ufw allow 10051/tcp >/dev/null; ok "ufw: port 10051 opened for Zabbix agents"; fi
  fi
}

app_settings(){
  if [[ -n $VMMON_PROXIES ]]; then
    local px; px=$(sql_esc "$VMMON_PROXIES")
    dbx "$VMMON_DB_NAME" -e "INSERT INTO settings(k,v) VALUES('trusted_proxies','$px') ON DUPLICATE KEY UPDATE v=VALUES(v)" \
      && ok "Trusted proxy addresses set: $VMMON_PROXIES"
  fi
}

verify(){
  hdr "Verification"
  if runuser -u "$WEBUSER" -- php -r "require '$VMMON_DIR/config.local.php'; new PDO(DB_DSN,DB_USER,DB_PASS); echo 'ok';" >/dev/null 2>&1; then ok "PHP reaches the database as $WEBUSER"; else warn "PHP could not connect to the database – check config.local.php"; fi
  local scheme=http; [[ $VMMON_TLS != none ]] && scheme=https
  local code; code=$(curl -ksS -o /dev/null -w '%{http_code}' -H "Host: $VMMON_DOMAIN" "$scheme://127.0.0.1/login.php" 2>/dev/null || echo 000)
  if [[ $code == 200 || $code == 302 ]]; then ok "The web server responds ($code)"; else warn "Unexpected response from the web server: $code (check the logs)"; fi
  code=$(curl -ksS -o /dev/null -w '%{http_code}' -H "Host: $VMMON_DOMAIN" "$scheme://127.0.0.1/sql/schema.sql" 2>/dev/null || echo 000)
  [[ $code == 403 || $code == 404 ]] && ok "Sensitive files are blocked (sql/schema.sql → $code)" || warn "sql/schema.sql can be reached from outside ($code) – check the web server configuration!"
}

summary(){
  local scheme=http; [[ $VMMON_TLS != none ]] && scheme=https
  local f=/root/vmmon-install.txt
  umask 077
  cat > "$f" <<EOF
VM Monitor – installation details ($(date '+%F %T'))
Address:               $scheme://$VMMON_DOMAIN/
Directory:             $VMMON_DIR
Web server:           $VMMON_WEB      Database: $VMMON_DB
DB root password:     $VMMON_DB_ROOT_PASS
DB user:               $VMMON_DB_USER
DB password:           $VMMON_DB_PASS
DB name:               $VMMON_DB_NAME
Encryption key:       $VMMON_DIR/secret.php   (BACK IT UP – without it saved passwords/tokens cannot be read)
Service:              systemctl status vmmon-worker   |   journalctl -u vmmon-worker -f
Trap/syslog:          systemctl status vmmon-recv     |   journalctl -u vmmon-recv -f   (open UDP 162 and 514 in the firewall from the devices)
$( [[ $VMMON_ZABBIX == yes ]] && echo "Zabbix active:        systemctl status vmmon-zabbix   |   journalctl -u vmmon-zabbix -f   (turn on under Settings > Zabbix)" )
EOF
  hdr "Done!"
  echo "  Open:  ${B}$scheme://$VMMON_DOMAIN/${N}  and create the admin account."
  echo "  The details are saved in ${B}$f${N} (only root can read it)."
  echo "  Back up ${B}$VMMON_DIR/secret.php${N} and the database (mysqldump)."
  if [[ $VMMON_ZABBIX == yes ]]; then echo "  Zabbix active mode: turn on ${B}Settings → Zabbix${N} and choose Active on the server (Servers → edit). Open port 10051 in the firewall if you did not do it here."; fi
  echo "  Next steps in the web interface: Settings → fill in SMTP and intervals, add servers."
  [[ $VMMON_TLS == selfsigned ]] && echo "  ${Y}Self-signed certificate: the browser warns until you accept it. Passkeys need a valid certificate.${N}"
  [[ $VMMON_TLS == none ]] && echo "  ${Y}HTTP without encryption. Run behind an HTTPS proxy (e.g. Nginx Proxy Manager) and give the proxy IP (VMMON_PROXIES) – passkeys and login should run over HTTPS.${N}"
  (( UPGRADE )) && echo "  ${Y}Upgrade: run the latest file in sql/ (sql/N.NN.sql, see README.txt) against the database.${N}"
  return 0
}

main(){
  preflight
  gather
  WEB_FRESH=0
  if [[ $VMMON_WEB == apache ]]; then pkg_installed apache2 || WEB_FRESH=1; else pkg_installed nginx || WEB_FRESH=1; fi
  # Port 80 taken by another web server?
  local other=nginx; [[ $VMMON_WEB == nginx ]] && other=apache2
  if systemctl is-active --quiet "$other" 2>/dev/null; then die "$other is already running on the server and would clash on port 80/443. Choose the same web server or stop $other."; fi
  install_packages
  fetch_app
  write_config
  configure_db
  import_schema
  app_settings
  configure_php
  if [[ $VMMON_WEB == apache ]]; then write_apache; else write_nginx; fi
  letsencrypt
  install_service
  firewall
  verify
  summary
}

if [[ ${BASH_SOURCE[0]} == "$0" ]]; then main "$@"; fi
