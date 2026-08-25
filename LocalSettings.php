<?php
/**
 * MediaWiki configuration for Railway.
 *
 * Every value comes from the environment, so the same image serves the web tier and
 * the job runner and survives the container being recreated on each deploy. Nothing
 * here is written at build time and no secret is baked in.
 */

if ( !defined( 'MEDIAWIKI' ) ) {
	exit;
}

/** Read an environment variable, treating unset and empty as absent. */
function mwEnv( string $name, ?string $default = null ): ?string {
	$value = getenv( $name );
	return ( $value === false || $value === '' ) ? $default : $value;
}

/** Read a boolean environment variable. */
function mwEnvBool( string $name, bool $default ): bool {
	$value = getenv( $name );
	if ( $value === false || $value === '' ) {
		return $default;
	}
	return in_array( strtolower( $value ), [ '1', 'true', 'yes', 'on' ], true );
}

## Identity ###################################################################

$wgSitename = mwEnv( 'MW_SITENAME', 'MediaWiki' );
$wgMetaNamespace = str_replace( ' ', '_', $wgSitename );
$wgLanguageCode = mwEnv( 'MW_LANGUAGE', 'en' );
$wgLocaltimezone = mwEnv( 'MW_TIMEZONE', 'UTC' );

## URLs #######################################################################
# Railway terminates TLS at its edge, so the canonical server is always https.
# Articles live at /wiki/<title>; the MediaWiki entry points stay at the web root.

$mwPublicDomain = mwEnv( 'RAILWAY_PUBLIC_DOMAIN', 'localhost' );
$wgServer = mwEnv( 'MW_SERVER', 'https://' . $mwPublicDomain );
$wgCanonicalServer = $wgServer;
$wgScriptPath = '';
$wgResourceBasePath = $wgScriptPath;
$wgArticlePath = '/wiki/$1';
$wgUsePathInfo = true;

## Database ###################################################################
# A scoped role created at boot — never Railway's MySQL superuser.

$wgDBtype = 'mysql';
$wgDBserver = mwEnv( 'MW_DB_HOST', 'mysql.railway.internal' ) . ':' . mwEnv( 'MW_DB_PORT', '3306' );
$wgDBname = mwEnv( 'MW_DB_NAME', 'mediawiki' );
$wgDBuser = mwEnv( 'MW_DB_USER', 'mediawiki' );
$wgDBpassword = mwEnv( 'MW_DB_PASSWORD', '' );
$wgDBprefix = '';
$wgDBTableOptions = 'ENGINE=InnoDB, DEFAULT CHARSET=binary';

## Caching ####################################################################
# The web tier and the job runner are separate containers, so the object cache and
# the session store have to be shared or a redeploy signs everyone out. The parser
# cache deliberately stays in MySQL: its blobs are large and Railway's managed Redis
# sets no maxmemory, so caching them there grows without a ceiling.

$mwRedisHost = mwEnv( 'MW_REDIS_HOST' );
if ( $mwRedisHost !== null && extension_loaded( 'redis' ) ) {
	$mwRedisClass = class_exists( '\\Wikimedia\\ObjectCache\\RedisBagOStuff' )
		? '\\Wikimedia\\ObjectCache\\RedisBagOStuff'
		: 'RedisBagOStuff';
	$wgObjectCaches['railway-redis'] = [
		'class' => $mwRedisClass,
		'servers' => [ $mwRedisHost . ':' . mwEnv( 'MW_REDIS_PORT', '6379' ) ],
		'password' => mwEnv( 'MW_REDIS_PASSWORD', '' ),
		'persistent' => true,
		'automaticFailover' => false,
		'loggroup' => 'redis',
	];
	$wgMainCacheType = 'railway-redis';
	$wgSessionCacheType = 'railway-redis';
	$wgMessageCacheType = 'railway-redis';
} else {
	$wgMainCacheType = CACHE_ACCEL;
	$wgSessionCacheType = CACHE_DB;
}
$wgParserCacheType = CACHE_DB;
$wgMainStash = CACHE_DB;
$wgUseGzip = true;

## Job queue ##################################################################
# Jobs never run inside a web request; the mediawiki-jobs service drains them.

$wgJobRunRate = 0;

## Uploads ####################################################################

$wgEnableUploads = mwEnvBool( 'MW_ENABLE_UPLOADS', true );
$wgUploadDirectory = "$IP/images";
$wgMaxUploadSize = (int)mwEnv( 'MW_MAX_UPLOAD_SIZE', (string)( 100 * 1024 * 1024 ) );
$wgUseImageMagick = true;
$wgImageMagickConvertCommand = mwEnv( 'MW_IMAGEMAGICK_CONVERT', '/usr/bin/convert' );
$wgSVGConverter = 'rsvg-secure';
$wgSVGConverterPath = '/usr/bin';
$wgFileExtensions = array_values( array_unique( array_merge(
	$wgFileExtensions,
	[ 'svg', 'webp', 'pdf', 'ogg', 'mp3', 'txt', 'csv' ]
) ) );
$wgUseInstantCommons = mwEnvBool( 'MW_USE_INSTANT_COMMONS', false );
if ( file_exists( '/usr/bin/diff3' ) ) {
	$wgDiff3 = '/usr/bin/diff3';
}

## Permissions ################################################################
# Read-only for the world, editable by registered users, and accounts are created by
# an administrator. Each of these is a single variable away from being opened up.

$mwPrivateWiki = mwEnvBool( 'MW_PRIVATE_WIKI', false );
$wgGroupPermissions['*']['read'] = !$mwPrivateWiki;
$wgGroupPermissions['*']['edit'] = mwEnvBool( 'MW_ANON_EDIT', false );
$wgGroupPermissions['*']['createaccount'] = mwEnvBool( 'MW_PUBLIC_REGISTRATION', false );
$wgGroupPermissions['user']['edit'] = true;
if ( $mwPrivateWiki ) {
	$wgWhitelistRead = [
		'Special:UserLogin',
		'Special:PasswordReset',
		'Special:UserLogout',
		'Special:CreateAccount',
	];
}

## Secrets ####################################################################
# Both are supplied by the environment and must stay stable: MediaWiki derives
# session tokens and password-reset tokens from $wgSecretKey.

$wgSecretKey = mwEnv( 'MW_SECRET_KEY', '' );
$wgUpgradeKey = mwEnv( 'MW_UPGRADE_KEY', '' );
$wgAuthenticationTokenVersion = '1';
$wgCookieSecure = true;
$wgCookieSameSite = 'Lax';
$wgPingback = false;

## Behind Railway's edge ######################################################
# The edge connects from 100.64.0.0/10 and appends its own address to
# X-Forwarded-For, so both ranges have to be trusted for MediaWiki's right-to-left
# walk to land on the real client. $wgForceHTTPS stays off: the health-check prober
# speaks plain HTTP and would be redirected instead of answered.

$wgCdnServersNoPurge = [ '100.64.0.0/10', '152.233.0.0/17', 'fd00::/8' ];
$wgUsePrivateIPs = false;

## Email ######################################################################

$wgEnableEmail = mwEnvBool( 'MW_ENABLE_EMAIL', true );
$wgEnableUserEmail = $wgEnableEmail;
$wgEmailAuthentication = true;
$wgEnotifUserTalk = $wgEnableEmail;
$wgEnotifWatchlist = $wgEnableEmail;
$wgEmergencyContact = mwEnv( 'MW_CONTACT_EMAIL', 'admin@' . $mwPublicDomain );
$wgPasswordSender = mwEnv( 'MW_PASSWORD_SENDER', 'wiki@' . $mwPublicDomain );

$mwSmtpHost = mwEnv( 'MW_SMTP_HOST' );
if ( $wgEnableEmail && $mwSmtpHost !== null ) {
	$wgSMTP = [
		'host' => $mwSmtpHost,
		'port' => (int)mwEnv( 'MW_SMTP_PORT', '1025' ),
		'IDHost' => $mwPublicDomain,
		'localhost' => $mwPublicDomain,
		'auth' => mwEnvBool( 'MW_SMTP_AUTH', false ),
		'username' => mwEnv( 'MW_SMTP_USER', '' ),
		'password' => mwEnv( 'MW_SMTP_PASSWORD', '' ),
	];
}

## Licensing ##################################################################

$wgRightsUrl = mwEnv( 'MW_RIGHTS_URL', 'https://creativecommons.org/licenses/by-sa/4.0/' );
$wgRightsText = mwEnv( 'MW_RIGHTS_TEXT', 'Creative Commons Attribution-ShareAlike 4.0' );

## Diagnostics ################################################################

if ( mwEnvBool( 'MW_DEBUG', false ) ) {
	$wgShowExceptionDetails = true;
	$wgShowDBErrorBacktrace = true;
	$wgDebugLogFile = 'php://stderr';
} else {
	$wgShowExceptionDetails = false;
}

## Skins ######################################################################

foreach ( [ 'Vector', 'MonoBook', 'Timeless' ] as $mwSkin ) {
	if ( is_dir( "$IP/skins/$mwSkin" ) ) {
		wfLoadSkin( $mwSkin );
	}
}
$wgDefaultSkin = mwEnv( 'MW_DEFAULT_SKIN', 'vector-2022' );

## Extensions #################################################################
# Bundled extensions only — each load is guarded, so a name the tarball stops
# shipping degrades to "absent" instead of a fatal error on every request.

$mwDefaultExtensions = 'AbuseFilter,CategoryTree,Cite,CiteThisPage,CodeEditor,'
	. 'ConfirmEdit,DiscussionTools,Echo,Gadgets,ImageMap,InputBox,Interwiki,Linter,'
	. 'MultimediaViewer,Nuke,OATHAuth,PageImages,ParserFunctions,ParserMigration,'
	. 'PdfHandler,Poem,Renameuser,ReplaceText,Scribunto,SecureLinkFixer,SpamBlacklist,'
	. 'SyntaxHighlight_GeSHi,TemplateData,TextExtracts,Thanks,TitleBlacklist,'
	. 'VisualEditor,WikiEditor';

foreach ( explode( ',', (string)mwEnv( 'MW_EXTENSIONS', $mwDefaultExtensions ) ) as $mwExtension ) {
	$mwExtension = trim( $mwExtension );
	if ( $mwExtension !== '' && is_dir( "$IP/extensions/$mwExtension" ) ) {
		wfLoadExtension( $mwExtension );
	}
}

if ( extension_loaded( 'luasandbox' ) ) {
	$wgScribuntoDefaultEngine = 'luasandbox';
} else {
	$wgScribuntoDefaultEngine = 'luastandalone';
}

$wgDefaultUserOptions['visualeditor-enable'] = 1;
$wgDefaultUserOptions['usebetatoolbar'] = 1;
$wgVisualEditorEnableWikitext = true;
