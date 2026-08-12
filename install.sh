#!/usr/bin/env bash
#
# ISPConfig Cloudflare Tunnel module - installer
#
# Adds the Cloudflare Tunnel module to an existing ISPConfig installation:
#   - copies the panel module (interface/web/cloudflare)
#   - copies the shared API client class
#   - installs + enables the server plugin
#   - creates the required database tables
#   - optionally installs the cloudflared binary
#
# Usage:
#   bash install.sh                     # install (asks before installing cloudflared)
#   bash install.sh --ispconfig /opt/ispconfig
#   bash install.sh --with-cloudflared  # install cloudflared without asking
#   bash install.sh --no-cloudflared    # skip cloudflared
#
# The script is idempotent: safe to re-run (e.g. after an ISPConfig update).

set -euo pipefail

#---------------------------------------------------------------
# Configuration
#---------------------------------------------------------------
ISPC="${ISPC:-/usr/local/ispconfig}"
INSTALL_CLOUDFLARED="ask"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SRC="${SCRIPT_DIR}/ispconfig"

#---------------------------------------------------------------
# Argument parsing
#---------------------------------------------------------------
while [ $# -gt 0 ]; do
	case "$1" in
		--ispconfig) ISPC="$2"; shift 2 ;;
		--with-cloudflared) INSTALL_CLOUDFLARED="yes"; shift ;;
		--no-cloudflared) INSTALL_CLOUDFLARED="no"; shift ;;
		-h|--help)
			sed -n 's/^# \{0,1\}//p' "${BASH_SOURCE[0]}" | sed -n '/^Usage:/,$p' | grep -v '^$' | head -30
			exit 0 ;;
		*) echo "Unknown option: $1"; exit 1 ;;
	esac
done

log()  { echo -e "\033[1;32m==>\033[0m $*"; }
warn() { echo -e "\033[1;33mWARN:\033[0m $*"; }
die()  { echo -e "\033[1;31mERROR:\033[0m $*" >&2; exit 1; }

#---------------------------------------------------------------
# Pre-flight checks
#---------------------------------------------------------------
[ "$(id -u)" -eq 0 ] || die "Please run as root (sudo)."
[ -d "$ISPC" ] || die "ISPConfig root not found at $ISPC. Use --ispconfig <path>."
[ -f "$ISPC/interface/lib/config.inc.php" ] || die "Not an ISPConfig installation (missing interface/lib/config.inc.php)."
[ -d "$ISPC/interface/web" ] || die "ISPConfig web directory not found."
[ -d "$ISPC/server/plugins-available" ] || die "ISPConfig server plugins directory not found."
command -v mysql >/dev/null 2>&1 || die "MySQL client not found in PATH."
[ -f "$SRC/interface/web/cloudflare/lib/module.conf.php" ] || die "Package files missing (run from the package directory)."

#---------------------------------------------------------------
# Read database settings from the ISPConfig config
#---------------------------------------------------------------
DB_HOST=$(grep -oP "\\\$conf\['db_host'\]\s*=\s*'[^']*'" "$ISPC/interface/lib/config.inc.php" | grep -oP "'[^']*'$" | tr -d "'" || true)
DB_PORT=$(grep -oP "\\\$conf\['db_port'\]\s*=\s*'[^']*'" "$ISPC/interface/lib/config.inc.php" | grep -oP "'[^']*'$" | tr -d "'" || true)
DB_NAME=$(grep -oP "\\\$conf\['db_database'\]\s*=\s*'[^']*'" "$ISPC/interface/lib/config.inc.php" | grep -oP "'[^']*'$" | tr -d "'" || true)
DB_USER=$(grep -oP "\\\$conf\['db_user'\]\s*=\s*'[^']*'" "$ISPC/interface/lib/config.inc.php" | grep -oP "'[^']*'$" | tr -d "'" || true)
DB_PASS=$(grep -oP "\\\$conf\['db_password'\]\s*=\s*'[^']*'" "$ISPC/interface/lib/config.inc.php" | grep -oP "'[^']*'$" | tr -d "'" || true)

: "${DB_HOST:=localhost}"
: "${DB_PORT:=3306}"
: "${DB_NAME:=dbispconfig}"
[ -n "$DB_USER" ] || die "Could not read db_user from $ISPC/interface/lib/config.inc.php"

log "ISPConfig root : $ISPC"
log "Database       : $DB_NAME@$DB_HOST:$DB_PORT"
echo

#---------------------------------------------------------------
# Determine file ownership
#---------------------------------------------------------------
# The panel module follows the owner of interface/web (usually ispconfig).
WEB_OWNER=$(stat -c '%U' "$ISPC/interface/web")
WEB_GROUP=$(stat -c '%G' "$ISPC/interface/web")
log "Web dir owner  : $WEB_OWNER:$WEB_GROUP"

#---------------------------------------------------------------
# 1. Copy the panel module
#---------------------------------------------------------------
log "Installing panel module (interface/web/cloudflare)..."
mkdir -p "$ISPC/interface/web"
cp -a "$SRC/interface/web/cloudflare" "$ISPC/interface/web/"
chown -R "$WEB_OWNER:$WEB_GROUP" "$ISPC/interface/web/cloudflare"

log "Installing API client class (interface/lib/classes)..."
cp -a "$SRC/interface/lib/classes/cloudflare_tunnel_api.inc.php" "$ISPC/interface/lib/classes/"
chown "$WEB_OWNER:$WEB_GROUP" "$ISPC/interface/lib/classes/cloudflare_tunnel_api.inc.php"

#---------------------------------------------------------------
# 2. Install the server plugin
#---------------------------------------------------------------
log "Installing server plugin..."
cp -a "$SRC/server/plugins-available/cloudflare_tunnel_plugin.inc.php" "$ISPC/server/plugins-available/"
chmod 750 "$ISPC/server/plugins-available/cloudflare_tunnel_plugin.inc.php"

cp -a "$SRC/server/lib/classes/cloudflare_tunnel_api.inc.php" "$ISPC/server/lib/classes/"
chmod 750 "$ISPC/server/lib/classes/cloudflare_tunnel_api.inc.php"

# Enable the plugin (symlink, as ISPConfig expects)
if [ ! -e "$ISPC/server/plugins-enabled/cloudflare_tunnel_plugin.inc.php" ]; then
	ln -s "$ISPC/server/plugins-available/cloudflare_tunnel_plugin.inc.php" "$ISPC/server/plugins-enabled/cloudflare_tunnel_plugin.inc.php"
	log "Plugin enabled (symlink created in plugins-enabled)."
else
	log "Plugin already enabled."
fi

#---------------------------------------------------------------
# 3. Install the bootstrap script
#---------------------------------------------------------------
log "Installing bootstrap script (server/scripts)..."
cp -a "$SRC/server/scripts/cloudflare_tunnel_bootstrap.sh" "$ISPC/server/scripts/"
chmod 750 "$ISPC/server/scripts/cloudflare_tunnel_bootstrap.sh"

#---------------------------------------------------------------
# 4. Create the database tables
#---------------------------------------------------------------
# The ISPConfig DB user usually has no CREATE privilege, so we try
# several admin connections in order and stop at the first that works.
log "Creating database tables (idempotent)..."

SQL_FILE="${SCRIPT_DIR}/cloudflare_tunnel_tables.sql"
cat > "$SQL_FILE" <<'SQL'
CREATE TABLE IF NOT EXISTS `cloudflare_tunnel_config` (
  `id` int(11) unsigned NOT NULL DEFAULT 1,
  `api_token` text NOT NULL,
  `account_id` varchar(64) DEFAULT '',
  `tunnel_name` varchar(128) DEFAULT '',
  `tunnel_id` varchar(64) DEFAULT '',
  `tunnel_token` text DEFAULT NULL,
  `service_target` varchar(255) DEFAULT 'http://localhost:80',
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cloudflare_domain` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `sys_userid` int(11) unsigned NOT NULL DEFAULT 0,
  `sys_groupid` int(11) unsigned NOT NULL DEFAULT 0,
  `sys_perm_user` varchar(5) DEFAULT 'riud',
  `sys_perm_group` varchar(5) DEFAULT 'riud',
  `sys_perm_other` varchar(5) DEFAULT '',
  `server_id` int(11) unsigned NOT NULL DEFAULT 0,
  `zone` varchar(255) NOT NULL DEFAULT '',
  `zone_id` varchar(64) DEFAULT '',
  `status` varchar(32) DEFAULT 'pending',
  `name_servers` text DEFAULT NULL,
  `main_hostname` varchar(255) DEFAULT '',
  `main_active` enum('n','y') DEFAULT 'n',
  `main_dns_record_id` varchar(64) NOT NULL DEFAULT '',
  `active` enum('n','y') DEFAULT 'y',
  `added_date` datetime DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cloudflare_domain_hostname` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `sys_userid` int(11) unsigned NOT NULL DEFAULT 0,
  `sys_groupid` int(11) unsigned NOT NULL DEFAULT 0,
  `sys_perm_user` varchar(5) DEFAULT 'riud',
  `sys_perm_group` varchar(5) DEFAULT 'riud',
  `sys_perm_other` varchar(5) DEFAULT '',
  `domain_id` int(11) unsigned NOT NULL DEFAULT 0,
  `hostname` varchar(255) NOT NULL DEFAULT '',
  `is_main` enum('n','y') DEFAULT 'n',
  `dns_record_id` varchar(64) DEFAULT '',
  `active` enum('n','y') DEFAULT 'y',
  `added_date` datetime DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SQL

# Candidates for a MySQL user with CREATE privileges, tried in order.
CANDIDATES=()
[ -f /root/.my.cnf ] && CANDIDATES+=("defaults")                       # root via /root/.my.cnf
CANDIDATES+=("socket")                                                 # mysql -uroot via socket auth
CANDIDATES+=("ispconfig")                                              # the ISPConfig DB user

apply_sql() {
	local mode="$1"
	local out err
	case "$mode" in
		defaults)
			out=$(mysql --defaults-file=/root/.my.cnf "$DB_NAME" < "$SQL_FILE" 2>&1) ;;
		socket)
			out=$(mysql -uroot "$DB_NAME" < "$SQL_FILE" 2>&1) ;;
		ispconfig)
			local cmd=(mysql -h "$DB_HOST" -P "$DB_PORT" -u "$DB_USER")
			[ -n "$DB_PASS" ] && cmd+=(-p"$DB_PASS")
			out=$("${cmd[@]}" "$DB_NAME" < "$SQL_FILE" 2>&1) ;;
	esac
	err=$?
	if [ $err -eq 0 ]; then
		return 0
	fi
	LAST_DDL_ERROR=$(echo "$out" | grep -iE 'ERROR|denied|Access' | head -1)
	LAST_DDL_ERROR="${LAST_DDL_ERROR:-MySQL connection failed}"
	return 1
}

DB_OK=0
for cand in "${CANDIDATES[@]}"; do
	if apply_sql "$cand"; then
		log "Database tables created with MySQL user: $cand"
		DB_OK=1
		break
	fi
done

if [ "$DB_OK" -ne 1 ]; then
	warn "Could not create the tables automatically (last error: $LAST_DDL_ERROR)."
	echo "    Apply them manually with an admin MySQL user:"
	echo "        mysql -u root -p $DB_NAME < $SQL_FILE"
	echo "    then re-run this installer."
fi

#---------------------------------------------------------------
# 5. (Optional) Install cloudflared
#---------------------------------------------------------------
if [ "$INSTALL_CLOUDFLARED" = "ask" ]; then
	read -r -p "Install the cloudflared binary now? [y/N] " answer
	case "$answer" in
		y|Y|yes|YES) INSTALL_CLOUDFLARED="yes" ;;
		*) INSTALL_CLOUDFLARED="no" ;;
	esac
fi

if [ "$INSTALL_CLOUDFLARED" = "yes" ]; then
	if command -v cloudflared >/dev/null 2>&1 || [ -x /usr/local/bin/cloudflared ]; then
		log "cloudflared already installed: $(cloudflared --version 2>/dev/null || /usr/local/bin/cloudflared --version 2>/dev/null)"
	else
		log "Installing cloudflared via bootstrap script..."
		bash "$ISPC/server/scripts/cloudflare_tunnel_bootstrap.sh"
	fi
else
	log "Skipping cloudflared. Install it later with:"
	log "    bash $ISPC/server/scripts/cloudflare_tunnel_bootstrap.sh"
fi

#---------------------------------------------------------------
# 6. Verify syntax of the installed PHP files
#---------------------------------------------------------------
log "Verifying PHP syntax..."
FAIL=0
while IFS= read -r -d '' f; do
	if ! php -l "$f" >/dev/null 2>&1; then
		warn "Syntax error in $f"
		FAIL=1
	fi
done < <(find "$ISPC/interface/web/cloudflare" "$ISPC/interface/lib/classes/cloudflare_tunnel_api.inc.php" "$ISPC/server/plugins-available/cloudflare_tunnel_plugin.inc.php" "$ISPC/server/lib/classes/cloudflare_tunnel_api.inc.php" -name '*.php' -type f -print0)
[ "$FAIL" -eq 0 ] && log "PHP syntax OK."

echo
echo "------------------------------------------------------------"
echo " Cloudflare Tunnel module installed."
echo "------------------------------------------------------------"
echo " 1. Log out and back in to ISPConfig."
echo " 2. Open the Cloudflare tab -> Tunnel Settings."
echo " 3. Paste the cloudflared token (eyJ...) and save."
echo " 4. Add your domains under 'Add Domain'."
echo "------------------------------------------------------------"
