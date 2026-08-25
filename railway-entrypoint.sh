#!/bin/bash
# Boot MediaWiki on Railway, in whichever role MW_ROLE names.
#
#   web   Apache on $PORT. Provisions the database and its scoped role, installs the
#         wiki on a first boot, applies pending schema updates, then serves.
#   jobs  Drains the job queue in a loop. Reads the same database with the same scoped
#         role and never touches the schema.
#
# The container is recreated on every deploy, so everything here is idempotent.

set -euo pipefail

IP=/var/www/html
MW_ROLE="${MW_ROLE:-web}"
PORT="${PORT:-8080}"
export PORT

log() { printf '[railway] %s\n' "$*" >&2; }

require() {
	local name="$1"
	if [ -z "${!name:-}" ]; then
		log "FATAL: $name is required but not set"
		exit 1
	fi
}

# --- PHP -------------------------------------------------------------------
# upload_max_filesize and post_max_size are PHP_INI_PERDIR, so they cannot be set
# from application code and have to land in a conf.d file before PHP starts.

cat > /usr/local/etc/php/conf.d/zz-railway.ini <<EOF
memory_limit = ${PHP_MEMORY_LIMIT:-384M}
upload_max_filesize = ${PHP_UPLOAD_MAX_FILESIZE:-100M}
post_max_size = ${PHP_POST_MAX_SIZE:-110M}
max_execution_time = ${PHP_MAX_EXECUTION_TIME:-120}
max_input_vars = 5000
expose_php = Off
date.timezone = ${MW_TIMEZONE:-UTC}
EOF

if [ -z "${MW_IMAGEMAGICK_CONVERT:-}" ]; then
	for candidate in /usr/bin/convert /usr/bin/magick; do
		if [ -x "$candidate" ]; then
			MW_IMAGEMAGICK_CONVERT="$candidate"
			export MW_IMAGEMAGICK_CONVERT
			break
		fi
	done
fi

# --- Configuration ---------------------------------------------------------
# LocalSettings.php ships in the image and reads its values from the environment.
# The installer refuses to run while it is in place, so it is copied in afterwards.

require MW_DB_PASSWORD
require MW_SECRET_KEY

export MW_DB_HOST="${MW_DB_HOST:-mysql.railway.internal}"
export MW_DB_PORT="${MW_DB_PORT:-3306}"
export MW_DB_NAME="${MW_DB_NAME:-mediawiki}"
export MW_DB_USER="${MW_DB_USER:-mediawiki}"

install_settings() {
	# A real file owned by the user Apache serves as, not a symlink into /opt: a
	# configuration MediaWiki cannot read is indistinguishable from a wiki that was
	# never installed — it quietly serves the setup page on a green container.
	rm -f "$IP/LocalSettings.php"
	install -o www-data -g www-data -m 0640 \
		/opt/mediawiki/LocalSettings.php "$IP/LocalSettings.php"
	log "configuration installed: $(stat -c '%n %A %U:%G %s bytes' "$IP/LocalSettings.php")"
}

# --- Uploads ---------------------------------------------------------------
# Railway mounts the volume as root and the image serves as www-data, so the mount
# needs handing over. The marker keeps the recursive pass to the first boot; after
# that MediaWiki owns everything it created.

prepare_images_dir() {
	mkdir -p "$IP/images"
	if [ ! -e "$IP/images/.railway-initialised" ]; then
		log "preparing the uploads volume for www-data"
		chown -R www-data:www-data "$IP/images"
		touch "$IP/images/.railway-initialised"
		chown www-data:www-data "$IP/images/.railway-initialised"
	else
		chown www-data:www-data "$IP/images"
	fi
}

# --- Apache ----------------------------------------------------------------

configure_apache() {
	local server_name
	if [ -n "${RAILWAY_PUBLIC_DOMAIN:-}" ]; then
		# Naming the public scheme and port is what stops mod_dir's trailing-slash
		# redirect handing the browser http://<host>:$PORT/.
		server_name="https://${RAILWAY_PUBLIC_DOMAIN}:443"
	else
		server_name="http://localhost:${PORT}"
	fi

	sed -ri "s/^Listen 80\$/Listen ${PORT}/" /etc/apache2/ports.conf
	sed -ri "s/<VirtualHost \*:80>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf

	# mod_php needs prefork, and recent php:*-apache builds leave event and worker
	# enabled beside it, which aborts the server with "More than one MPM loaded".
	a2dismod -f mpm_event mpm_worker >/dev/null 2>&1 || true
	rm -f /etc/apache2/mods-enabled/mpm_event.* /etc/apache2/mods-enabled/mpm_worker.*
	a2enmod mpm_prefork rewrite >/dev/null 2>&1 || true

	cat > /etc/apache2/conf-enabled/zz-railway.conf <<EOF
ServerName ${server_name}
UseCanonicalName On
ServerTokens Prod
ServerSignature Off
TraceEnable Off

# Railway's health check cannot address a path containing a dot or an underscore,
# so the probe gets an alias onto a script that is neither.
Alias /healthz /var/www/html/z-railway-healthz.php

<Files "LocalSettings.php">
	Require all denied
</Files>

<Directory /var/www/html>
	RewriteEngine On
	# Articles live at /wiki/<title>; MediaWiki reads the title back out of REQUEST_URI.
	RewriteRule ^/?wiki(/.*)?\$ %{DOCUMENT_ROOT}/index.php [L,QSA]

	# Thumbnails are written when a page is parsed, but MultimediaViewer and
	# responsive srcset ask for widths no page ever parsed. Those land on a file
	# that does not exist yet, so hand them to MediaWiki's own handler rather than
	# answering 404 for an image the wiki can perfectly well render.
	RewriteCond %{REQUEST_FILENAME} !-f
	RewriteRule ^/?images/thumb/[0-9a-f]/[0-9a-f][0-9a-f]/([^/]+)/([0-9]+)px-.*\$ %{DOCUMENT_ROOT}/thumb_handler.php [L,QSA]
</Directory>

# The quota is eight cores and ~7.6 GB, not the host's 48; prefork's stock 150
# workers would size the pool against the machine instead.
<IfModule mpm_prefork_module>
	StartServers          2
	MinSpareServers       2
	MaxSpareServers       6
	MaxRequestWorkers     ${APACHE_MAX_REQUEST_WORKERS:-12}
	MaxConnectionsPerChild 2000
</IfModule>
EOF

	apache2ctl -t
}

# --- Roles -----------------------------------------------------------------

run_web() {
	require MW_ADMIN_USER
	require MW_ADMIN_PASSWORD

	prepare_images_dir
	configure_apache

	local installed
	installed="$(php /opt/mediawiki/bin/provision-db.php | sed -n 's/^mw_installed=//p')"

	if [ "$installed" != "yes" ]; then
		log "no wiki schema found — running the unattended installer"
		rm -f "$IP/LocalSettings.php"

		# Passed as files rather than argv so neither credential shows up in the
		# process list. --installdbuser is deliberately omitted: supplying it makes
		# the installer try to CREATE USER and GRANT, which the scoped role that
		# provision-db.php just created is not allowed to do — and does not need to,
		# because the database and the role already exist.
		local secrets
		secrets="$(mktemp -d)"
		printf '%s' "${MW_ADMIN_PASSWORD}" > "$secrets/admin"
		printf '%s' "${MW_DB_PASSWORD}" > "$secrets/db"

		php "$IP/maintenance/install.php" \
			--dbtype mysql \
			--dbserver "${MW_DB_HOST}:${MW_DB_PORT}" \
			--dbname "${MW_DB_NAME}" \
			--dbuser "${MW_DB_USER}" \
			--dbpassfile "$secrets/db" \
			--server "${MW_SERVER:-https://${RAILWAY_PUBLIC_DOMAIN:-localhost}}" \
			--scriptpath "" \
			--lang "${MW_LANGUAGE:-en}" \
			--passfile "$secrets/admin" \
			--confpath /tmp \
			"${MW_SITENAME:-MediaWiki}" "${MW_ADMIN_USER}"

		rm -rf "$secrets"
		# The installer's own LocalSettings.php is discarded: this deployment's
		# configuration comes from the image and the environment, not from a file
		# written into a container that is about to be replaced.
		rm -f /tmp/LocalSettings.php
		log "installer finished"
	fi

	install_settings

	log "applying pending schema updates"
	php "$IP/maintenance/run.php" update --quick

	log "starting Apache on port ${PORT}"
	exec docker-php-entrypoint apache2-foreground
}

run_jobs() {
	install_settings

	local heartbeat="${MW_JOBS_HEARTBEAT:-/tmp/mw-jobs-heartbeat}"
	export MW_JOBS_HEARTBEAT="$heartbeat"

	php /opt/mediawiki/bin/wait-for-schema.php

	mkdir -p /var/www/health
	date +%s > "$heartbeat"
	php -S "0.0.0.0:${PORT}" -t /var/www/health /opt/mediawiki/bin/jobs-healthz.php \
		>/dev/null 2>&1 &
	log "health endpoint listening on port ${PORT}"

	# --wait blocks until work arrives instead of polling, so jobs are picked up
	# immediately and an idle queue does not fill the log; --maxtime bounds the run
	# so the heartbeat above still refreshes on a quiet wiki.
	log "draining the job queue"
	while true; do
		date +%s > "$heartbeat"
		php "$IP/maintenance/run.php" runJobs \
			--wait \
			--maxjobs "${MW_JOBS_MAX:-200}" \
			--maxtime "${MW_JOBS_MAX_TIME:-300}" \
			|| log "runJobs exited non-zero; retrying"
		sleep "${MW_JOBS_INTERVAL:-5}"
	done
}

case "$MW_ROLE" in
	web) run_web ;;
	jobs) run_jobs ;;
	*) log "FATAL: MW_ROLE must be 'web' or 'jobs', got '${MW_ROLE}'"; exit 1 ;;
esac
