<?php
/**
 * AJAX endpoints — the ONLY dynamic entry points on the front end.
 * Deliberately uses WordPress's built-in admin-ajax.php pipeline, not the REST API.
 *
 * Every handler:
 *   1. Verifies the nonce (tied to the specific poll ID).
 *   2. Sanitizes / validates every input.
 *   3. Re-validates option IDs actually belong to the poll (defense in depth).
 *   4. Re-checks poll status/expiry server-side (never trusts the client).
 *   5. Applies a lightweight rate limit.
 *   6. Returns wp_send_json_success/error — never raw HTML/PHP errors.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MP_Ajax {

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'wp_ajax_mp_vote', array( $this, 'handle_vote' ) );
		add_action( 'wp_ajax_nopriv_mp_vote', array( $this, 'handle_vote' ) );

		add_action( 'wp_ajax_mp_get_results', array( $this, 'handle_get_results' ) );
		add_action( 'wp_ajax_nopriv_mp_get_results', array( $this, 'handle_get_results' ) );
	}

	/**
	 * Handle a vote submission.
	 */
	public function handle_vote() {
		// --- 1. Basic presence checks -------------------------------------------------
		if ( ! isset( $_POST['poll_id'], $_POST['nonce'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Malformed request.', 'messenger-polls' ) ), 400 );
		}

		$poll_id = absint( wp_unslash( $_POST['poll_id'] ) );
		$nonce   = sanitize_text_field( wp_unslash( $_POST['nonce'] ) );

		if ( ! $poll_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid poll.', 'messenger-polls' ) ), 400 );
		}

		// --- 2. Nonce verification (scoped to this exact poll ID) ---------------------
		if ( ! MP_Security::verify_nonce( $poll_id, $nonce ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session expired — please refresh the page and try again.', 'messenger-polls' ) ), 403 );
		}

		// --- 3. Rate limiting -----------------------------------------------------------
		$voter_key = MP_Security::get_voter_key();
		if ( ! MP_Security::check_rate_limit( $voter_key ) ) {
			wp_send_json_error( array( 'message' => __( 'Too many requests. Please slow down.', 'messenger-polls' ) ), 429 );
		}

		// --- 4. Poll existence + status re-check (never trust client state) -----------
		$poll = MP_DB::get_poll( $poll_id );
		if ( ! $poll ) {
			wp_send_json_error( array( 'message' => __( 'This poll no longer exists.', 'messenger-polls' ) ), 404 );
		}

		if ( 'active' !== $poll['status'] ) {
			wp_send_json_error( array( 'message' => __( 'This poll is closed.', 'messenger-polls' ) ), 403 );
		}

		if ( ! empty( $poll['expires_at'] ) && strtotime( $poll['expires_at'] ) < current_time( 'timestamp' ) ) {
			wp_send_json_error( array( 'message' => __( 'This poll has expired.', 'messenger-polls' ) ), 403 );
		}

		// --- 5. Duplicate-vote check ----------------------------------------------------
		if ( MP_DB::has_voted( $poll_id, $voter_key ) ) {
			$results = MP_DB::get_results( $poll_id );
			wp_send_json_error(
				array(
					'message' => __( 'You\'ve already voted on this poll.', 'messenger-polls' ),
					'results' => $results,
					'code'    => 'already_voted',
				),
				409
			);
		}

		// --- 6. Option validation ---------------------------------------------------------
		$raw_option_ids = isset( $_POST['option_ids'] ) ? (array) wp_unslash( $_POST['option_ids'] ) : array();
		$raw_option_ids = array_map( 'absint', $raw_option_ids );
		$raw_option_ids = array_filter( $raw_option_ids );

		if ( empty( $raw_option_ids ) ) {
			wp_send_json_error( array( 'message' => __( 'Please select an option first.', 'messenger-polls' ) ), 400 );
		}

		if ( empty( $poll['allow_multiple'] ) && count( $raw_option_ids ) > 1 ) {
			// Single-choice poll — only honor the first submitted option.
			$raw_option_ids = array( reset( $raw_option_ids ) );
		}

		// Cross-check: do these option IDs actually belong to THIS poll?
		$valid_option_ids = MP_DB::validate_option_ids( $poll_id, $raw_option_ids );

		if ( empty( $valid_option_ids ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid option selected.', 'messenger-polls' ) ), 400 );
		}

		// --- 7. Record the vote(s) --------------------------------------------------------
		$user_id  = get_current_user_id();
		$recorded = MP_DB::record_votes( $poll_id, $valid_option_ids, $user_id, $voter_key );

		if ( ! $recorded ) {
			// Most likely a race-condition duplicate caught by the UNIQUE key.
			$results = MP_DB::get_results( $poll_id );
			wp_send_json_error(
				array(
					'message' => __( 'You\'ve already voted on this poll.', 'messenger-polls' ),
					'results' => $results,
					'code'    => 'already_voted',
				),
				409
			);
		}

		// --- 8. Success — return fresh, authoritative results ------------------------------
		$results = MP_DB::get_results( $poll_id );

		wp_send_json_success(
			array(
				'message'      => __( 'Thanks for voting!', 'messenger-polls' ),
				'results'      => $results,
				'your_choices' => $valid_option_ids,
				'show_voters'  => (bool) $poll['show_voter_count'],
			)
		);
	}

	/**
	 * Handle a plain results fetch (e.g. "view results without voting", or live refresh).
	 * Read-only — still nonce-protected to avoid trivial scraping/enumeration bots,
	 * and still fully re-validates the poll ID.
	 */
	public function handle_get_results() {
		if ( ! isset( $_POST['poll_id'], $_POST['nonce'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Malformed request.', 'messenger-polls' ) ), 400 );
		}

		$poll_id = absint( wp_unslash( $_POST['poll_id'] ) );
		$nonce   = sanitize_text_field( wp_unslash( $_POST['nonce'] ) );

		if ( ! $poll_id || ! MP_Security::verify_nonce( $poll_id, $nonce ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid request.', 'messenger-polls' ) ), 403 );
		}

		$poll = MP_DB::get_poll( $poll_id );
		if ( ! $poll ) {
			wp_send_json_error( array( 'message' => __( 'This poll no longer exists.', 'messenger-polls' ) ), 404 );
		}

		$voter_key    = MP_Security::get_voter_key();
		$has_voted    = MP_DB::has_voted( $poll_id, $voter_key );
		$results      = MP_DB::get_results( $poll_id );
		$your_choices = $has_voted ? MP_DB::get_voter_choices( $poll_id, $voter_key ) : array();

		wp_send_json_success(
			array(
				'results'      => $results,
				'has_voted'    => $has_voted,
				'your_choices' => $your_choices,
				'show_voters'  => (bool) $poll['show_voter_count'],
			)
		);
	}
}
