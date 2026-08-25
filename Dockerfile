# MediaWiki on Railway.
#
# The upstream image is complete; what it cannot do is configure itself. MediaWiki
# is configured by LocalSettings.php — a PHP file, not environment variables — and a
# Railway container is recreated on every deploy, so that file has to be part of the
# image and read its values from the environment at request time. Everything else
# here is Railway-shaped: Apache listening on $PORT, a database and scoped role
# provisioned at boot, and an anonymous health endpoint that touches the database.
FROM mediawiki:latest

USER root

# tini reaps the children the job runner spawns; poppler/ghostscript back PdfHandler.
RUN set -eux; \
	apt-get update; \
	apt-get install -y --no-install-recommends \
		tini \
		poppler-utils \
		ghostscript \
	; \
	rm -rf /var/lib/apt/lists/*

# phpredis, so the shared object cache and session store can be Railway's managed Redis.
RUN set -eux; \
	savedAptMark="$(apt-mark showmanual)"; \
	apt-get update; \
	apt-get install -y --no-install-recommends $PHPIZE_DEPS libssl-dev; \
	pecl install redis-6.2.0; \
	docker-php-ext-enable redis; \
	rm -rf /tmp/pear; \
	apt-mark auto '.*' > /dev/null; \
	apt-mark manual $savedAptMark > /dev/null; \
	ldd "$(php -r 'echo ini_get("extension_dir");')"/redis.so \
		| awk '/=>/ { so = $(NF-1); if (index(so, "/usr/local/") == 1) { next }; gsub("^/(usr/)?", "", so); printf "*%s\n", so }' \
		| sort -u | xargs -r dpkg-query --search | cut -d: -f1 | sort -u | xargs -rt apt-mark manual; \
	apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false; \
	rm -rf /var/lib/apt/lists/*; \
	php -m | grep -qx redis

# The base image rewrites every non-file request to index.php, which fights the
# /wiki/$1 article path this deployment uses. Our own conf replaces it.
RUN a2disconf short-url

# Create the directory first: a parent BuildKit has to invent for a COPY takes the
# copied file's mode, so /opt/mediawiki would come out 0644 and www-data — the user
# Apache actually serves as — could not traverse it. LocalSettings.php then reads as
# missing and MediaWiki serves its setup page on an otherwise healthy container.
RUN mkdir -p /opt/mediawiki/bin

COPY LocalSettings.php /opt/mediawiki/LocalSettings.php
COPY healthz.php /var/www/html/z-railway-healthz.php
COPY bin/ /opt/mediawiki/bin/
COPY railway-entrypoint.sh /usr/local/bin/railway-entrypoint.sh
RUN chmod 0755 /usr/local/bin/railway-entrypoint.sh; chmod -R a+rX /opt/mediawiki

# Fail the build, not the container, on a typo in any of the above.
RUN set -eux; \
	bash -n /usr/local/bin/railway-entrypoint.sh; \
	php -l /opt/mediawiki/LocalSettings.php; \
	php -l /var/www/html/z-railway-healthz.php; \
	for f in /opt/mediawiki/bin/*.php; do php -l "$f"; done

ENTRYPOINT ["/usr/bin/tini", "-s", "--", "/usr/local/bin/railway-entrypoint.sh"]
