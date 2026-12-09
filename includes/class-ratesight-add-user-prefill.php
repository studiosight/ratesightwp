<?php
/**
 * Ratesight add-user prefill: fills in the Add New User form with the account Ratesight asks for.
 *
 * Unreleased. When a logged-in user who can create users opens wp-admin/user-new.php?rs_prefill=1,
 * a tiny inline script fills in the Add New User form (form#createuser) with FIXED values only:
 * email = EMAIL (code filter ratesight_add_user_prefill_email only), username = USERNAME, role =
 * ROLE, and keeps "Send the new user an email about their account" ticked. One notice line asks
 * the user to check it and click the button themselves.
 *
 * It never submits the form, never sets a password and never creates anything. Nothing comes from
 * the URL except the on/off flag, which must be exactly "1": the URL, cookies and the database
 * can never choose the email, username or role. It does nothing for users without create_users,
 * on any other screen, for any other flag value, and on network admin screens. Missing fields
 * (or a role the user cannot assign) are skipped quietly. No remote script, no external request.
 *
 * @package    Ratesight
 * @subpackage Ratesight/includes
 */

defined( 'ABSPATH' ) || die;

class Ratesight_Add_User_Prefill {

	const FLAG     = 'rs_prefill';
	const SCREEN   = 'user-new.php';
	const EMAIL    = 'webdev@studiosight.com';
	const USERNAME = 'ratesight';
	const ROLE     = 'administrator';
	const NOTICE   = 'Ratesight has filled in the account we ask for. Check it, then click Add New User.';

	public static function register(): void {
		add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
		add_action( 'admin_footer', array( __CLASS__, 'print_script' ) );
	}

	/** True only on the site's own user-new.php, with rs_prefill=1, for a user who can create users. */
	public static function applies(): bool {
		global $pagenow;
		if ( ! is_admin() || is_network_admin() || ( $pagenow ?? '' ) !== self::SCREEN ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only on/off flag, compared to a constant.
		if ( ! isset( $_GET[ self::FLAG ] ) || ! is_string( $_GET[ self::FLAG ] ) || wp_unslash( $_GET[ self::FLAG ] ) !== '1' ) {
			return false;
		}
		return current_user_can( 'create_users' );
	}

	/** The staff email: the constant, or a code filter's value when it is a valid email. */
	public static function email(): string {
		$email = apply_filters( 'ratesight_add_user_prefill_email', self::EMAIL );
		return ( is_string( $email ) && is_email( $email ) ) ? $email : self::EMAIL;
	}

	public static function render_notice(): void {
		if ( ! self::applies() ) {
			return;
		}
		echo '<div class="notice notice-info"><p>' . esc_html( self::NOTICE ) . '</p></div>';
	}

	public static function print_script(): void {
		if ( ! self::applies() ) {
			return;
		}
		$values = wp_json_encode(
			array(
				'email' => self::email(),
				'login' => self::USERNAME,
				'role'  => self::ROLE,
			),
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
		);
		if ( ! is_string( $values ) ) {
			return;
		}
		?>
<script>
(function () {
	var v = <?php echo $values; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON of fixed values with HEX_TAG/AMP/APOS/QUOT. ?>;
	var form = document.getElementById( 'createuser' );
	if ( ! form ) { return; }
	function field( id ) { var el = document.getElementById( id ); return el && form.contains( el ) ? el : null; }
	var login = field( 'user_login' ), email = field( 'email' ), role = field( 'role' ), notify = field( 'send_user_notification' );
	if ( login ) { login.value = v.login; }
	if ( email ) { email.value = v.email; }
	if ( role ) {
		for ( var i = 0; i < role.options.length; i++ ) {
			if ( role.options[ i ].value === v.role ) { role.value = v.role; break; }
		}
	}
	if ( notify ) { notify.checked = true; }
})();
</script>
		<?php
	}
}
