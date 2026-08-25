<?php
/**
 * Anonymous health endpoint, served at /healthz.
 *
 * MediaWiki has no unauthenticated liveness route whose path Railway's health check
 * accepts (every candidate contains a dot or an underscore), so this stands in. It
 * deliberately touches the database: a container that has lost MySQL is not healthy,
 * and a fresh one whose install has not finished yet should not take traffic.
 *
 * It reports status only. No connection details, versions or error text leave here.
 */

header( 'Content-Type: text/plain; charset=utf-8' );
header( 'Cache-Control: no-store' );

$host = getenv( 'MW_DB_HOST' ) ?: 'mysql.railway.internal';
$port = (int)( getenv( 'MW_DB_PORT' ) ?: '3306' );
$name = getenv( 'MW_DB_NAME' ) ?: 'mediawiki';
$user = getenv( 'MW_DB_USER' ) ?: 'mediawiki';
$pass = getenv( 'MW_DB_PASSWORD' ) ?: '';

mysqli_report( MYSQLI_REPORT_OFF );

try {
	$db = @new mysqli( $host, $user, $pass, $name, $port );
	if ( $db->connect_errno ) {
		throw new RuntimeException( 'connect' );
	}
	$result = $db->query( 'SELECT 1 FROM `user` LIMIT 1' );
	if ( $result === false ) {
		throw new RuntimeException( 'schema' );
	}
	$result->free();
	$db->close();
} catch ( Throwable $e ) {
	http_response_code( 503 );
	echo "unhealthy: database " . $e->getMessage() . "\n";
	exit;
}

if ( !file_exists( '/var/www/html/LocalSettings.php' ) ) {
	http_response_code( 503 );
	echo "unhealthy: configuration not installed\n";
	exit;
}

echo "ok\n";
