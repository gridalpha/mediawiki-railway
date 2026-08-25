<?php
/**
 * Create the wiki's database and its own scoped MySQL role, idempotently, at boot.
 *
 * Railway's managed MySQL hands out the superuser. MediaWiki lets administrators
 * install extensions that ship schema changes, so it needs DDL — but only on its own
 * database, never on every database in the instance. This runs once per boot with the
 * admin URL, creates what is missing, re-applies the grant, and prints whether the
 * wiki tables already exist so the entrypoint knows whether to run the installer.
 *
 * A template deployment has no manual steps, which is why this is a boot-time task
 * and not an instruction in a README.
 *
 * Prints `mw_installed=yes` or `mw_installed=no` on stdout. Exits non-zero on failure.
 */

function fail( string $message ): void {
	fwrite( STDERR, "provision-db: $message\n" );
	exit( 1 );
}

$adminUrl = getenv( 'MYSQL_URL' );
if ( $adminUrl === false || $adminUrl === '' ) {
	fail( 'MYSQL_URL is not set' );
}

$parts = parse_url( $adminUrl );
if ( !is_array( $parts ) || !isset( $parts['host'], $parts['user'] ) ) {
	fail( 'MYSQL_URL is not a parseable connection URL' );
}

$adminHost = $parts['host'];
$adminPort = (int)( $parts['port'] ?? 3306 );
$adminUser = rawurldecode( $parts['user'] );
$adminPass = rawurldecode( $parts['pass'] ?? '' );

$dbName = getenv( 'MW_DB_NAME' ) ?: 'mediawiki';
$dbUser = getenv( 'MW_DB_USER' ) ?: 'mediawiki';
$dbPass = getenv( 'MW_DB_PASSWORD' ) ?: '';

// Identifiers are interpolated into DDL, so they are restricted rather than escaped.
if ( !preg_match( '/^[A-Za-z0-9_]{1,60}$/', $dbName ) ) {
	fail( 'MW_DB_NAME must be 1-60 characters of A-Z, a-z, 0-9 or underscore' );
}
if ( !preg_match( '/^[A-Za-z0-9_]{1,30}$/', $dbUser ) ) {
	fail( 'MW_DB_USER must be 1-30 characters of A-Z, a-z, 0-9 or underscore' );
}
if ( strlen( $dbPass ) < 12 ) {
	fail( 'MW_DB_PASSWORD must be at least 12 characters' );
}

mysqli_report( MYSQLI_REPORT_OFF );

$deadline = time() + (int)( getenv( 'MW_DB_WAIT_SECONDS' ) ?: '300' );
$db = null;
while ( true ) {
	$db = @new mysqli( $adminHost, $adminUser, $adminPass, '', $adminPort );
	if ( !$db->connect_errno ) {
		break;
	}
	if ( time() >= $deadline ) {
		fail( 'MySQL did not accept an admin connection before the deadline' );
	}
	fwrite( STDERR, "provision-db: waiting for MySQL...\n" );
	sleep( 3 );
}

/** Run a statement, failing loudly with the server's own message. */
function run( mysqli $db, string $sql, string $what ): void {
	if ( $db->query( $sql ) === false ) {
		fail( "$what failed: " . $db->error );
	}
}

$quotedPass = "'" . $db->real_escape_string( $dbPass ) . "'";

run( $db, "CREATE DATABASE IF NOT EXISTS `$dbName` DEFAULT CHARACTER SET binary", 'create database' );
run( $db, "CREATE USER IF NOT EXISTS '$dbUser'@'%' IDENTIFIED BY $quotedPass", 'create role' );
run( $db, "ALTER USER '$dbUser'@'%' IDENTIFIED BY $quotedPass", 'set role password' );
run(
	$db,
	"GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX, "
		. "CREATE TEMPORARY TABLES, LOCK TABLES, REFERENCES ON `$dbName`.* TO '$dbUser'@'%'",
	'grant on wiki database'
);
run( $db, 'FLUSH PRIVILEGES', 'flush privileges' );

$stmt = $db->prepare(
	'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = ?'
);
$userTable = 'user';
$stmt->bind_param( 'ss', $dbName, $userTable );
$stmt->execute();
$stmt->bind_result( $count );
$stmt->fetch();
$stmt->close();
$db->close();

fwrite( STDERR, "provision-db: database `$dbName` and role `$dbUser` are in place\n" );
echo ( (int)$count > 0 ) ? "mw_installed=yes\n" : "mw_installed=no\n";
