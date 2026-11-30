<?php
/**
 * Remembered browsers: after the emailed code, a browser is trusted for 30 days (setting trust_days)
 * so the person is not asked for a code again on it. Also "Sign out of all devices".
 *
 * The browser keeps a signed cookie "user.device.expires.signature". The device must also be on the
 * person's list of remembered browsers (user meta), and the signature covers the person's password
 * hash, so changing the password, revoking access or signing out of all devices ends the trust.
 *
 * @package BDACI_Portal_Access
 */

defined( 'ABSPATH' ) || exit;

/**
 * Trusted (remembered) browsers.
 */
class BDACI_PA_Trust {

	const COOKIE = 'bdaci_pa_trust';
	const META   = '_bdaci_pa_trusted';
	const MAX    = 10; // Remembered browsers kept per person (oldest dropped).

	/**
	 * Hooks.
	 */
	public static function init() {
		// Any password change (reset link, profile, admin) ends every remembered browser.
		add_action( 'after_password_reset', array( __CLASS__, 'on_password_reset' ) );
		add_action( 'profile_update', array( __CLASS__, 'on_profile_update' ), 10, 2 );
	}

	/**
	 * Days a browser stays trusted (0 = always ask for the code).
	 *
	 * @return int
	 */
	public static function days() {
		return max( 0, min( 90, (int) BDACI_PA_Settings::get( 'trust_days' ) ) );
	}

	/**
	 * Remembered browsers for a person: device id hash => [created, expires, label].
	 *
	 * @param int $user_id User.
	 * @return array
	 */
	public static function devices( $user_id ) {
		$all = get_user_meta( (int) $user_id, self::META, true );
		if ( ! is_array( $all ) ) {
			return array();
		}
		$now = time();
		return array_filter(
			$all,
			static function ( $d ) use ( $now ) {
				return is_array( $d ) && (int) ( $d['expires'] ?? 0 ) > $now;
			}
		);
	}

	/**
	 * Signature over the cookie parts and the person's current password hash.
	 *
	 * @param int    $user_id User.
	 * @param string $device  Device id.
	 * @param int    $expires Expiry.
	 * @return string
	 */
	private static function sign( $user_id, $device, $expires ) {
		$user = get_userdata( (int) $user_id );
		$pass = $user ? substr( (string) $user->user_pass, -16 ) : '';
		return hash_hmac( 'sha256', (int) $user_id . '|' . $device . '|' . (int) $expires . '|' . $pass, wp_salt( 'secure_auth' ) . 'bdaci-trust' );
	}

	/**
	 * Remember this browser for the person (after a correct code).
	 *
	 * @param int $user_id User.
	 * @return int Expiry timestamp, or 0 when trust is turned off.
	 */
	public static function remember( $user_id ) {
		$days = self::days();
		if ( ! $days ) {
			return 0;
		}
		$device  = wp_generate_password( 32, false, false );
		$expires = time() + $days * DAY_IN_SECONDS;
		$list    = self::devices( $user_id );
		$list[ hash( 'sha256', $device ) ] = array(
			'created' => time(),
			'expires' => $expires,
			'label'   => self::label(),
		);
		uasort( $list, static function ( $a, $b ) { return (int) $b['created'] <=> (int) $a['created']; } );
		update_user_meta( (int) $user_id, self::META, array_slice( $list, 0, self::MAX, true ) );
		$value = (int) $user_id . '.' . $device . '.' . $expires . '.' . self::sign( $user_id, $device, $expires );
		BDACI_PA_Login::set_cookie( self::COOKIE, $value, $expires );
		$_COOKIE[ self::COOKIE ] = $value;
		return $expires;
	}

	/**
	 * Parse and check this browser's cookie.
	 *
	 * @return array|null [user_id, device, expires] when valid.
	 */
	private static function cookie() {
		$raw   = isset( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '';
		$parts = explode( '.', $raw );
		if ( 4 !== count( $parts ) || ! ctype_digit( $parts[0] ) || ! preg_match( '/^[A-Za-z0-9]{32}$/', $parts[1] ) || ! ctype_digit( $parts[2] ) ) {
			return null;
		}
		list( $uid, $device, $expires, $sig ) = $parts;
		if ( (int) $expires <= time() || ! hash_equals( self::sign( (int) $uid, $device, (int) $expires ), $sig ) ) {
			return null;
		}
		$list = self::devices( (int) $uid );
		if ( ! isset( $list[ hash( 'sha256', $device ) ] ) ) {
			return null;
		}
		return array( (int) $uid, $device, (int) $expires );
	}

	/**
	 * Is this browser trusted for this person (so the emailed code can be skipped)?
	 *
	 * @param int $user_id User.
	 * @return bool
	 */
	public static function is_trusted( $user_id ) {
		if ( ! self::days() ) {
			return false;
		}
		$c = self::cookie();
		return $c && (int) $c[0] === (int) $user_id;
	}

	/**
	 * When this browser's trust ends for the signed-in person (0 if not trusted).
	 *
	 * @param int $user_id User.
	 * @return int
	 */
	public static function this_browser_until( $user_id ) {
		$c = self::cookie();
		return ( $c && (int) $c[0] === (int) $user_id ) ? $c[2] : 0;
	}

	/**
	 * Forget this browser only.
	 *
	 * @param int $user_id User.
	 */
	public static function forget_this( $user_id ) {
		$c = self::cookie();
		if ( $c && (int) $c[0] === (int) $user_id ) {
			$list = self::devices( $user_id );
			unset( $list[ hash( 'sha256', $c[1] ) ] );
			update_user_meta( (int) $user_id, self::META, $list );
		}
		self::drop_cookie();
	}

	/**
	 * Forget every remembered browser for a person.
	 *
	 * @param int    $user_id User.
	 * @param string $why     Reason for the log.
	 */
	public static function forget_all( $user_id, $why = '' ) {
		$had = count( self::devices( $user_id ) );
		delete_user_meta( (int) $user_id, self::META );
		if ( $had && $why ) {
			$u = get_userdata( (int) $user_id );
			BDACI_PA_Log::add( 'trusted_devices_cleared', $u ? $u->user_email : '', (int) $user_id, $why );
		}
	}

	/**
	 * Sign a person out everywhere: every session and every remembered browser.
	 *
	 * @param int $user_id User.
	 * @param int $by      Who did it.
	 */
	public static function sign_out_everywhere( $user_id, $by ) {
		WP_Session_Tokens::get_instance( (int) $user_id )->destroy_all();
		self::forget_all( $user_id );
		$u = get_userdata( (int) $user_id );
		BDACI_PA_Log::add( 'signed_out_everywhere', $u ? $u->user_email : '', (int) $user_id, (int) $by === (int) $user_id ? 'by themselves' : 'by admin #' . (int) $by );
	}

	/**
	 * Remove the cookie from this browser.
	 */
	public static function drop_cookie() {
		BDACI_PA_Login::set_cookie( self::COOKIE, '', time() - HOUR_IN_SECONDS );
		unset( $_COOKIE[ self::COOKIE ] );
	}

	/**
	 * Short browser description for the list ("Chrome on Windows").
	 *
	 * @return string
	 */
	public static function label() {
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		$b  = __( 'A browser', 'bdaci-portal-access' );
		foreach ( array( 'Edg/' => 'Edge', 'OPR/' => 'Opera', 'Firefox/' => 'Firefox', 'Chrome/' => 'Chrome', 'Safari/' => 'Safari' ) as $k => $n ) {
			if ( false !== strpos( $ua, $k ) ) {
				$b = $n;
				break;
			}
		}
		$os = '';
		foreach ( array( 'iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Android', 'Windows' => 'Windows', 'Mac OS X' => 'Mac', 'Linux' => 'Linux' ) as $k => $n ) {
			if ( false !== strpos( $ua, $k ) ) {
				$os = $n;
				break;
			}
		}
		/* translators: 1: browser, 2: system */
		return $os ? sprintf( __( '%1$s on %2$s', 'bdaci-portal-access' ), $b, $os ) : $b;
	}

	/**
	 * Password reset by link.
	 *
	 * @param WP_User $user User.
	 */
	public static function on_password_reset( $user ) {
		if ( $user instanceof WP_User ) {
			self::forget_all( $user->ID, 'password reset' );
		}
	}

	/**
	 * Password changed on a profile screen.
	 *
	 * @param int     $user_id  User.
	 * @param WP_User $old_data Before.
	 */
	public static function on_profile_update( $user_id, $old_data ) {
		$now = get_userdata( (int) $user_id );
		if ( $now && $old_data instanceof WP_User && $now->user_pass !== $old_data->user_pass ) {
			self::forget_all( $user_id, 'password changed' );
		}
	}
}
