<?php
/**
 * Unreleased: user-new.php?rs_prefill=1 fills in the Add New User form with fixed staff values only.
 */
define( 'ABSPATH', sys_get_temp_dir() . '/rs-add-user-prefill-' . getmypid() . '/' );
$is_admin   = true;
$is_network = false;
$caps       = array( 'create_users' => true );
$filters    = array();
$actions    = array();
function is_admin() { global $is_admin; return $is_admin; }
function is_network_admin() { global $is_network; return $is_network; }
function current_user_can( $cap ) { global $caps; return ! empty( $caps[ $cap ] ); }
function add_action( $hook, $cb, $prio = 10, $args = 1 ) { global $actions; $actions[] = array( $hook, $cb ); }
function apply_filters( $hook, $value ) { global $filters; return isset( $filters[ $hook ] ) ? $filters[ $hook ]( $value ) : $value; }
function wp_unslash( $v ) { return is_string( $v ) ? stripslashes( $v ) : $v; }
function is_email( $e ) { return filter_var( $e, FILTER_VALIDATE_EMAIL ) !== false ? $e : false; }
function esc_html( $t ) { return htmlspecialchars( (string) $t, ENT_QUOTES, 'UTF-8' ); }
function wp_json_encode( $data, $flags = 0 ) { return json_encode( $data, $flags ); }
require __DIR__ . '/../includes/class-ratesight-add-user-prefill.php';

$failures = 0;
function check( string $name, bool $ok ): void {
	global $failures;
	if ( ! $ok ) $failures++;
	echo ( $ok ? 'ok     ' : 'NOT OK ' ) . $name . PHP_EOL;
}
function render(): array {
	ob_start(); Ratesight_Add_User_Prefill::render_notice(); $notice = ob_get_clean();
	ob_start(); Ratesight_Add_User_Prefill::print_script(); $script = ob_get_clean();
	return array( $notice, $script );
}
/** The JSON object the script was given, decoded. */
function script_values( string $script ): ?array {
	return preg_match( '/var v = (\{[^;]*\});/', $script, $m ) ? json_decode( $m[1], true ) : null;
}
function reset_env(): void {
	global $pagenow, $is_admin, $is_network, $caps, $filters;
	$pagenow = 'user-new.php'; $is_admin = true; $is_network = false; $caps = array( 'create_users' => true ); $filters = array();
	$_GET = array( 'rs_prefill' => '1' ); $_REQUEST = $_GET; $_POST = array(); $_COOKIE = array();
}

Ratesight_Add_User_Prefill::register();
check( 'register hooks admin_notices and admin_footer only', array_column( $actions, 0 ) === array( 'admin_notices', 'admin_footer' ) );

// Happy path.
reset_env();
list( $notice, $script ) = render();
check( 'notice is exactly one line with the agreed words', $notice === '<div class="notice notice-info"><p>Ratesight has filled in the account we ask for. Check it, then click Add New User.</p></div>' );
check( 'script fills the fixed email, username and role', script_values( $script ) === array( 'email' => 'webdev@studiosight.com', 'login' => 'ratesight', 'role' => 'administrator' ) );
check( 'script targets the real WordPress ids inside form#createuser', strpos( $script, "getElementById( 'createuser' )" ) !== false && strpos( $script, "field( 'user_login' )" ) !== false && strpos( $script, "field( 'email' )" ) !== false && strpos( $script, "field( 'role' )" ) !== false && strpos( $script, "field( 'send_user_notification' )" ) !== false );
check( 'script no-ops when the form or a field is missing', strpos( $script, 'if ( ! form ) { return; }' ) !== false && strpos( $script, 'if ( login )' ) !== false && strpos( $script, 'if ( email )' ) !== false && strpos( $script, 'if ( role )' ) !== false );
check( 'script keeps the notification box ticked and never unticks it', strpos( $script, 'notify.checked = true' ) !== false && strpos( $script, 'checked = false' ) === false );
check( 'script never submits, sets no password and loads nothing remote', ! preg_match( '/submit|pass1|password|fetch|XMLHttpRequest|src=|http/i', $script ) );

// Off cases.
$off = array(
	'flag absent'               => function () { $_GET = array(); },
	'flag empty'                => function () { $_GET = array( 'rs_prefill' => '' ); },
	'flag 0'                    => function () { $_GET = array( 'rs_prefill' => '0' ); },
	'flag true'                 => function () { $_GET = array( 'rs_prefill' => 'true' ); },
	'flag " 1"'                 => function () { $_GET = array( 'rs_prefill' => ' 1' ); },
	'flag 01'                   => function () { $_GET = array( 'rs_prefill' => '01' ); },
	'flag as array'             => function () { $_GET = array( 'rs_prefill' => array( '1' ) ); },
	'flag only in POST'         => function () { $_GET = array(); $_POST = array( 'rs_prefill' => '1' ); $_REQUEST = $_POST; },
	'flag only in a cookie'     => function () { $_GET = array(); $_COOKIE = array( 'rs_prefill' => '1' ); $_REQUEST = $_COOKIE; },
	'no create_users'           => function () { global $caps; $caps = array( 'promote_users' => true, 'list_users' => true ); },
	'other screen (users.php)'  => function () { global $pagenow; $pagenow = 'users.php'; },
	'other screen (profile)'    => function () { global $pagenow; $pagenow = 'profile.php'; },
	'no screen known'           => function () { global $pagenow; $pagenow = null; },
	'not admin'                 => function () { global $is_admin; $is_admin = false; },
	'network admin user-new'    => function () { global $is_network; $is_network = true; },
);
foreach ( $off as $label => $setup ) {
	reset_env(); $setup();
	list( $n, $s ) = render();
	check( "prints nothing: {$label}", $n === '' && $s === '' );
}

// The URL, cookies and request can never choose the values.
reset_env();
$evil = array( 'email' => 'attacker@evil.test', 'user_email' => 'attacker@evil.test', 'user_login' => 'evil', 'login' => 'evil', 'username' => 'evil', 'role' => 'subscriber', 'rs_email' => 'attacker@evil.test', 'rs_role' => 'editor' );
$_GET     = array( 'rs_prefill' => '1' ) + $evil;
$_REQUEST = $_GET; $_POST = $evil; $_COOKIE = $evil;
list( $n, $s ) = render();
check( 'query, post and cookie values do not change email, username or role', script_values( $s ) === array( 'email' => 'webdev@studiosight.com', 'login' => 'ratesight', 'role' => 'administrator' ) );
check( 'no attacker value appears anywhere in the output', strpos( $n . $s, 'evil' ) === false && strpos( $n . $s, 'subscriber' ) === false && strpos( $n . $s, 'editor' ) === false );

// Code filter.
reset_env();
$filters['ratesight_add_user_prefill_email'] = function () { return 'staff@example.test'; };
check( 'a code filter can change the email', script_values( render()[1] )['email'] === 'staff@example.test' );
foreach ( array( 'not-an-email', '', 5, null, array( 'x@y.test' ), '"x"</script><script>alert(1)</script>@a.test' ) as $i => $bad ) {
	$filters['ratesight_add_user_prefill_email'] = function () use ( $bad ) { return $bad; };
	check( "an invalid filtered email #{$i} falls back to the constant", script_values( render()[1] )['email'] === 'webdev@studiosight.com' );
}

// Output escaping: a filtered value with HTML-significant characters stays inside the JSON string.
reset_env();
$tricky = "o'neil&co+x@example.test";
$filters['ratesight_add_user_prefill_email'] = function () use ( $tricky ) { return $tricky; };
list( $n, $s ) = render();
$json = preg_match( '/var v = (\{[^;]*\});/', $s, $m ) ? $m[1] : '';
check( 'escaping: filtered email still valid (setup)', is_email( $tricky ) !== false );
check( 'escaping: & and quote are hex-escaped in the JSON literal, no < or >', $json !== '' && strpos( $json, '<' ) === false && strpos( $json, '>' ) === false && strpos( $json, '&' ) === false && strpos( $json, "'" ) === false && strpos( $json, '\\u0026' ) !== false && strpos( $json, '\\u0027' ) !== false );
check( 'escaping: the decoded value is exactly the filtered email', script_values( $s )['email'] === $tricky );
check( 'escaping: exactly one script tag pair', substr_count( $s, '<script>' ) === 1 && substr_count( $s, '</script>' ) === 1 );
check( 'escaping: notice text goes through esc_html (no raw tags beyond the wrapper)', substr_count( $n, '<' ) === 4 );

echo $failures === 0 ? "ALL OK\n" : "{$failures} FAILED\n";
exit( $failures === 0 ? 0 : 1 );
