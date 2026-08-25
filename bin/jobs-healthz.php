<?php
/**
 * Health endpoint for the job runner, served by PHP's built-in server.
 *
 * The job runner has no HTTP surface of its own, and without one Railway reports a
 * crash-looping worker as SUCCESS forever. The loop stamps a heartbeat after every
 * pass; if it stops, this goes red.
 */

header( 'Content-Type: text/plain; charset=utf-8' );
header( 'Cache-Control: no-store' );

$heartbeat = getenv( 'MW_JOBS_HEARTBEAT' ) ?: '/tmp/mw-jobs-heartbeat';
$maxAge = (int)( getenv( 'MW_JOBS_HEARTBEAT_MAX_AGE' ) ?: '900' );

if ( !is_readable( $heartbeat ) ) {
	http_response_code( 503 );
	echo "unhealthy: job runner has not started\n";
	return;
}

$age = time() - (int)trim( (string)file_get_contents( $heartbeat ) );
if ( $age > $maxAge ) {
	http_response_code( 503 );
	echo "unhealthy: job runner stalled for {$age}s\n";
	return;
}

echo "ok\n";
