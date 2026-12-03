<?php
/**
 * Publish identity: the WordPress user a signed create-page insert runs as.
 *
 * Why: a signed POST /create-page runs with no logged-in user. Some sites refuse every
 * post insert that does not come from a logged-in administrator, editor or author (for
 * example a must-use plugin that calls wp_die() from wp_insert_post_data), so the create
 * died with a 500. The insert now runs as a real author-level user for the length of that
 * one call, and the previous current user (usually 0) is put back right after it.
 *
 * Who (first match wins):
 *  1. the Post Author chosen in Ratesight > Publishing (option ratesight_post_author), when
 *     that setting has been saved, the user exists, is active and can edit_posts and
 *     publish_posts;
 *  2. (the create-page payload names no author, so no payload author is ever used: a remote
 *     caller can never pick the user);
 *  3. the active editor with the lowest ID, then the active author with the lowest ID;
 *  4. only when no editor or author exists at all, the active administrator with the lowest
 *     ID (the Activity Log says an administrator was used).
 * With none of these the create runs exactly as before (no user) and the row gets NO_USER_NOTE.
 *
 * Never creates users, grants roles or changes capabilities. Never used for an unsigned
 * request. Only login names or IDs are written to notes (never an email-shaped login).
 *
 * @package    Ratesight
 * @subpackage Ratesight/includes
 */

defined( 'ABSPATH' ) || die;

class Ratesight_Publish_Identity {

	/** Post meta: ID of the user the post was created as (traceability; also lets the deferred publish use an identity). */
	const META_CREATED_AS = '_rs_created_as_user';

	/** Row note when no user is available: the create still runs exactly as before (no user). */
	const NO_USER_NOTE = 'Created without a user: no author-level user is available to publish as. Create an editor or author user, or choose a Post Author in Ratesight settings; sites that block logged-out post creation will reject this.';

	/** Died-note words when a signed create ran with no user. */
	const NO_USER_LABEL = 'Created as no user (no author-level user is available).';

	const OPTION_FALLBACK = 'ratesight_post_author';

	/** Fallback roles, in order. Administrator is only the last resort. */
	const FALLBACK_ROLES = array( 'editor', 'author' );

	/** How many users per role are looked at for an active one. */
	const ROLE_SCAN = 50;

	/**
	 * The user to act as, or null when none is available.
	 *
	 * @return array{id:int,login:string,source:string,admin_fallback:bool}|null
	 */
	public static function resolve(): ?array {
		try {
			$configured = self::configured_user_id();
			if ( $configured > 0 ) {
				$user = function_exists( 'get_user_by' ) ? get_user_by( 'id', $configured ) : false;
				if ( self::eligible( $user, true ) ) {
					return self::identity( $user, 'setting', false );
				}
			}
			foreach ( self::FALLBACK_ROLES as $role ) {
				$user = self::first_with_role( $role );
				if ( $user ) {
					return self::identity( $user, $role, false );
				}
			}
			$user = self::first_with_role( 'administrator' );
			if ( $user ) {
				return self::identity( $user, 'administrator', true );
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return null;
	}

	/**
	 * Run $fn as $identity, then put the previous current user back, also when $fn returns a
	 * WP_Error or throws. With no identity $fn runs unchanged. The guard (when given) restores
	 * the previous user at shutdown if the request ends inside $fn (exit/die skip finally).
	 *
	 * @param array|null $identity From resolve().
	 * @param callable   $fn
	 * @param object|null $guard  Ratesight_Create_Guard.
	 * @return mixed What $fn returns.
	 */
	public static function run_as( ?array $identity, callable $fn, $guard = null ) {
		if ( null === $identity || ! function_exists( 'wp_set_current_user' ) ) {
			return $fn();
		}
		$previous = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( $guard && method_exists( $guard, 'acting_as' ) ) {
			$guard->acting_as( (int) $identity['id'], self::label( $identity ), $previous );
		}
		wp_set_current_user( (int) $identity['id'] );
		try {
			return $fn();
		} finally {
			wp_set_current_user( $previous );
			if ( $guard && method_exists( $guard, 'identity_restored' ) ) {
				$guard->identity_restored();
			}
		}
	}

	/**
	 * For the deferred publish and its hourly retry (cron, no logged-in user): flip the status
	 * of a post that a signed create made as a publish identity (META_CREATED_AS set) as a
	 * freshly resolved identity, so the same site rule does not wp_die() the publish. Any other
	 * post (unsigned/CRM creations, older posts) runs $fn exactly as before.
	 *
	 * @return mixed What $fn returns.
	 */
	public static function run_for_created_post( int $post_id, callable $fn ) {
		$created_as = function_exists( 'get_post_meta' ) ? (int) get_post_meta( $post_id, self::META_CREATED_AS, true ) : 0;
		$identity   = $created_as > 0 ? self::resolve() : null;
		return self::run_as( $identity, $fn );
	}

	/** "Created as user <login or ID n>." plus the administrator note when that was the last resort. */
	public static function label( array $identity ): string {
		$name = self::display_name( (int) $identity['id'], (string) ( $identity['login'] ?? '' ) );
		$text = 'Created as user ' . $name;
		if ( ! empty( $identity['admin_fallback'] ) ) {
			$text .= ' (an administrator: no editor or author user exists)';
		}
		return $text . '.';
	}

	/** Login name when it is a plain name; "ID <n>" for anything email-shaped, empty or odd. */
	public static function display_name( int $id, string $login ): string {
		if ( $login === '' || strpos( $login, '@' ) !== false || preg_match( '/^[A-Za-z0-9 _.\-]{1,60}$/', $login ) !== 1 ) {
			return 'ID ' . $id;
		}
		return $login;
	}

	/** The saved Post Author setting; 0 when it was never saved (the built-in default is not a choice). */
	public static function configured_user_id(): int {
		$name = class_exists( 'Ratesight_Options' ) && method_exists( 'Ratesight_Options', 'option_name' ) ? (string) Ratesight_Options::option_name( 'post_author' ) : '';
		if ( $name === '' ) {
			$name = self::OPTION_FALLBACK;
		}
		$value = get_option( $name, null );
		return null === $value || false === $value ? 0 : max( 0, (int) $value );
	}

	/**
	 * Exists, active (not spam/deleted on multisite, a member of this site) and can
	 * edit_posts and publish_posts. Checks the user object, never the current user.
	 *
	 * @param mixed $user
	 */
	public static function eligible( $user, bool $check_membership = false ): bool {
		if ( ! is_object( $user ) || empty( $user->ID ) || (int) $user->ID <= 0 ) {
			return false;
		}
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			if ( ! empty( $user->spam ) || ! empty( $user->deleted ) ) {
				return false;
			}
			if ( $check_membership && function_exists( 'is_user_member_of_blog' ) && ! is_user_member_of_blog( (int) $user->ID ) ) {
				return false;
			}
		}
		return function_exists( 'user_can' ) && user_can( $user, 'edit_posts' ) && user_can( $user, 'publish_posts' );
	}

	/** Lowest-ID eligible user with this role, or null. */
	private static function first_with_role( string $role ) {
		if ( ! function_exists( 'get_users' ) ) {
			return null;
		}
		$users = get_users( array(
			'role'    => $role,
			'orderby' => 'ID',
			'order'   => 'ASC',
			'number'  => self::ROLE_SCAN,
		) );
		if ( ! is_array( $users ) ) {
			return null;
		}
		usort( $users, static function ( $a, $b ): int {
			return (int) $a->ID <=> (int) $b->ID;
		} );
		foreach ( $users as $user ) {
			if ( self::eligible( $user ) ) {
				return $user;
			}
		}
		return null;
	}

	private static function identity( $user, string $source, bool $admin_fallback ): array {
		return array(
			'id'             => (int) $user->ID,
			'login'          => isset( $user->user_login ) ? (string) $user->user_login : '',
			'source'         => $source,
			'admin_fallback' => $admin_fallback,
		);
	}
}
