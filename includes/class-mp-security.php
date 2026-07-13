<?php
/**
 * Security helpers: voter fingerprinting, nonces, input guards.
 *
 * Guests are identified by a salted hash of (IP + User-Agent + a per-site secret),
 * NEVER the raw IP is stored — only a one-way hash. Logged-in users are identified
 * by their WP user ID, which takes priority over the fingerprint.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MP_Security {

	/**
	 * Build (or reuse) a stable per-site secret used to salt guest fingerprints.
	 * Stored once in the options table; never exposed to the client.
	 *
	 * @return string
	 */
	private static function get_salt() {
		$salt = get_option( 'mp_voter_salt' );
		if ( ! $salt ) {
			$salt = wp_generate_password( 64, true, true );
			update_option( 'mp_voter_salt', $salt, false );
		}
		return $salt;
	}

	/**
	 * Best-effort client IP resolution. Not used for anything beyond hashing
	 * into the voter fingerprint — never stored or displayed raw.
	 *
	 * @return string
	 */
	private static function get_client_ip() {
		$candidates = array( 'HTTP_CLIENT_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR' );

		foreach ( $candidates as $key ) {
			if ( ! empty( $_SERVER[ $key ] ) ) {
				$ip = sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) );
				// X-Forwarded-For can be a comma-separated list — take the first entry.
				$parts = explode( ',', $ip );
				$ip    = trim( $parts[0] );
				if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
					return $ip;
				}
			}
		}

		return '0.0.0.0';
	}

	/**
	 * Generate the voter key used to enforce "one vote per person" per poll.
	 * Logged-in users: keyed by user ID (stable across devices).
	 * Guests: keyed by a salted hash of IP + User-Agent (not perfect, but solid
	 * and privacy-respecting without cookies or client storage dependencies).
	 *
	 * @return string 64-char hex string.
	 */
	public static function get_voter_key() {
		if ( is_user_logged_in() ) {
			return hash( 'sha256', 'user:' . get_current_user_id() . ':' . self::get_salt() );
		}

		$ip = self::get_client_ip();
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';

		return hash( 'sha256', 'guest:' . $ip . ':' . $ua . ':' . self::get_salt() );
	}

	/**
	 * Nonce action name for a given poll's vote submission.
	 *
	 * @param int $poll_id Poll ID.
	 * @return string
	 */
	public static function nonce_action( $poll_id ) {
		return 'mp_vote_' . (int) $poll_id;
	}

	/**
	 * Create a vote nonce for a poll (embedded in the rendered markup).
	 *
	 * @param int $poll_id Poll ID.
	 * @return string
	 */
	public static function create_nonce( $poll_id ) {
		return wp_create_nonce( self::nonce_action( $poll_id ) );
	}

	/**
	 * Verify a submitted nonce for a poll.
	 *
	 * @param int    $poll_id Poll ID.
	 * @param string $nonce   Submitted nonce value.
	 * @return bool
	 */
	public static function verify_nonce( $poll_id, $nonce ) {
		return (bool) wp_verify_nonce( $nonce, self::nonce_action( $poll_id ) );
	}

	/**
	 * Simple per-voter-key rate limiter using a transient, to blunt scripted abuse
	 * of the voting endpoint beyond the hard "one vote" DB constraint.
	 *
	 * @param string $voter_key Voter fingerprint.
	 * @return bool True if within allowed rate, false if throttled.
	 */
	public static function check_rate_limit( $voter_key ) {
		$transient_key = 'mp_rl_' . md5( $voter_key );
		$attempts      = (int) get_transient( $transient_key );

		if ( $attempts >= 10 ) {
			return false;
		}

		set_transient( $transient_key, $attempts + 1, MINUTE_IN_SECONDS );
		return true;
	}

	/**
	 * Capability required to manage polls in wp-admin.
	 *
	 * @return string
	 */
	public static function admin_capability() {
		return apply_filters( 'mp_admin_capability', 'manage_options' );
	}
}
