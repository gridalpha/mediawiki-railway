<?php
/**
 * Block until the wiki schema exists, using the scoped role.
 *
 * Railway has no service dependency ordering, so the job runner starts alongside the
 * web tier that installs the wiki. Rather than spraying failed job runs into the log
 * for the first minute, it waits here.
 */

$host = getenv( 'MW_DB_HOST' ) ?: 'mysql.railway.internal';
$port = (int)( getenv( 'MW_DB_PORT' ) ?: '3306' );
$name = getenv( 'MW_DB_NAME' ) ?: 'mediawiki';
$user = getenv( 'MW_DB_USER' ) ?: 'mediawiki';
$pass = getenv( 'MW_DB_PASSWORD' ) ?: '';

mysqli_report( MYSQLI_REPORT_OFF );

$deadline = time() + (int)( getenv( 'MW_SCHEMA_WAIT_SECONDS' ) ?: '900' );
while ( true ) {
	$db = @new mysqli( $host, $user, $pass, $name, $port );
	if ( !$db->connect_errno ) {
		$result = $db->query( 'SELECT 1 FROM `user` LIMIT 1' );
		$db->close();
		if ( $result !== false ) {
			fwrite( STDERR, "wait-for-schema: wiki schema is present\n" );
			exit( 0 );
		}
	}
	if ( time() >= $deadline ) {
		fwrite( STDERR, "wait-for-schema: schema still absent at the deadline; continuing anyway\n" );
		exit( 0 );
	}
	sleep( 5 );
}
