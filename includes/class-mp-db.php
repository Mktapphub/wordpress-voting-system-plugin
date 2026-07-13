<?php
/**
 * Database layer for Messenger Polls.
 *
 * Every single query in this file uses $wpdb->prepare() or $wpdb->insert()/update()
 * with explicit format specifiers. No raw string concatenation of user input into SQL,
 * anywhere. This is the one class allowed to talk to the database directly.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MP_DB {

	/**
	 * Get the polls table name (with $wpdb prefix).
	 *
	 * @return string
	 */
	public static function polls_table() {
		global $wpdb;
		return $wpdb->prefix . 'mp_polls';
	}

	/**
	 * Get the poll options table name.
	 *
	 * @return string
	 */
	public static function options_table() {
		global $wpdb;
		return $wpdb->prefix . 'mp_poll_options';
	}

	/**
	 * Get the votes table name.
	 *
	 * @return string
	 */
	public static function votes_table() {
		global $wpdb;
		return $wpdb->prefix . 'mp_poll_votes';
	}

	/**
	 * Create/upgrade custom tables via dbDelta (idempotent, safe to re-run).
	 */
	public static function install() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();

		$polls_table   = self::polls_table();
		$options_table = self::options_table();
		$votes_table   = self::votes_table();

		$sql = "CREATE TABLE {$polls_table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			title VARCHAR(255) NOT NULL,
			description TEXT NULL,
			created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
			status VARCHAR(20) NOT NULL DEFAULT 'active',
			allow_multiple TINYINT(1) NOT NULL DEFAULT 0,
			show_results_before_vote TINYINT(1) NOT NULL DEFAULT 0,
			show_voter_count TINYINT(1) NOT NULL DEFAULT 1,
			expires_at DATETIME NULL DEFAULT NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY status (status)
		) {$charset_collate};

		CREATE TABLE {$options_table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			poll_id BIGINT UNSIGNED NOT NULL,
			option_text VARCHAR(255) NOT NULL,
			votes_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
			sort_order INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY poll_id (poll_id)
		) {$charset_collate};

		CREATE TABLE {$votes_table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			poll_id BIGINT UNSIGNED NOT NULL,
			option_id BIGINT UNSIGNED NOT NULL,
			user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			voter_key VARCHAR(64) NOT NULL,
			voted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_vote (poll_id, option_id, voter_key),
			KEY poll_voter (poll_id, voter_key)
		) {$charset_collate};";

		dbDelta( $sql );

		update_option( 'mp_db_version', MP_DB_VERSION );
	}

	/* ---------------------------------------------------------------------
	 * POLL CRUD
	 * ------------------------------------------------------------------- */

	/**
	 * Create a new poll with its options in a single transaction-like flow.
	 *
	 * @param array $data    Poll fields (already sanitized by caller).
	 * @param array $options Array of option text strings (already sanitized).
	 * @return int|WP_Error  New poll ID, or WP_Error on failure.
	 */
	public static function create_poll( array $data, array $options ) {
		global $wpdb;

		if ( count( $options ) < 2 ) {
			return new WP_Error( 'mp_invalid_options', __( 'A poll needs at least two options.', 'messenger-polls' ) );
		}

		$inserted = $wpdb->insert(
			self::polls_table(),
			array(
				'title'                     => $data['title'],
				'description'               => $data['description'],
				'created_by'                => $data['created_by'],
				'status'                    => $data['status'],
				'allow_multiple'            => $data['allow_multiple'],
				'show_results_before_vote'  => $data['show_results_before_vote'],
				'show_voter_count'          => $data['show_voter_count'],
				'expires_at'                => $data['expires_at'],
				'created_at'                => current_time( 'mysql' ),
				'updated_at'                => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%d', '%s', '%d', '%d', '%d', '%s', '%s', '%s' )
		);

		if ( false === $inserted ) {
			return new WP_Error( 'mp_db_error', __( 'Could not create the poll. Please try again.', 'messenger-polls' ) );
		}

		$poll_id = (int) $wpdb->insert_id;

		$order = 0;
		foreach ( $options as $option_text ) {
			$wpdb->insert(
				self::options_table(),
				array(
					'poll_id'      => $poll_id,
					'option_text'  => $option_text,
					'votes_count'  => 0,
					'sort_order'   => $order,
				),
				array( '%d', '%s', '%d', '%d' )
			);
			$order++;
		}

		return $poll_id;
	}

	/**
	 * Update an existing poll's core fields (options are managed separately).
	 *
	 * @param int   $poll_id Poll ID.
	 * @param array $data    Sanitized fields to update.
	 * @return bool
	 */
	public static function update_poll( $poll_id, array $data ) {
		global $wpdb;

		$data['updated_at'] = current_time( 'mysql' );

		$formats = array();
		foreach ( $data as $key => $value ) {
			$formats[] = is_int( $value ) ? '%d' : '%s';
		}

		$result = $wpdb->update(
			self::polls_table(),
			$data,
			array( 'id' => (int) $poll_id ),
			$formats,
			array( '%d' )
		);

		return false !== $result;
	}

	/**
	 * Replace a poll's options wholesale (used by the admin edit screen).
	 * Deletes options that were removed, updates existing ones, inserts new ones.
	 * Votes tied to a removed option are removed for referential integrity.
	 *
	 * @param int   $poll_id Poll ID.
	 * @param array $options Array of ['id' => int|0, 'text' => string].
	 */
	public static function sync_options( $poll_id, array $options ) {
		global $wpdb;

		$poll_id      = (int) $poll_id;
		$options_tbl  = self::options_table();
		$votes_tbl    = self::votes_table();

		$existing_ids = $wpdb->get_col(
			$wpdb->prepare( "SELECT id FROM {$options_tbl} WHERE poll_id = %d", $poll_id )
		);
		$existing_ids = array_map( 'intval', $existing_ids );

		$kept_ids = array();
		$order    = 0;

		foreach ( $options as $option ) {
			$text = sanitize_text_field( $option['text'] );
			if ( '' === $text ) {
				continue;
			}
			$opt_id = isset( $option['id'] ) ? (int) $option['id'] : 0;

			if ( $opt_id && in_array( $opt_id, $existing_ids, true ) ) {
				$wpdb->update(
					$options_tbl,
					array( 'option_text' => $text, 'sort_order' => $order ),
					array( 'id' => $opt_id, 'poll_id' => $poll_id ),
					array( '%s', '%d' ),
					array( '%d', '%d' )
				);
				$kept_ids[] = $opt_id;
			} else {
				$wpdb->insert(
					$options_tbl,
					array(
						'poll_id'     => $poll_id,
						'option_text' => $text,
						'votes_count' => 0,
						'sort_order'  => $order,
					),
					array( '%d', '%s', '%d', '%d' )
				);
				$kept_ids[] = (int) $wpdb->insert_id;
			}
			$order++;
		}

		$removed_ids = array_diff( $existing_ids, $kept_ids );
		foreach ( $removed_ids as $removed_id ) {
			$wpdb->delete( $votes_tbl, array( 'option_id' => $removed_id ), array( '%d' ) );
			$wpdb->delete( $options_tbl, array( 'id' => $removed_id ), array( '%d' ) );
		}
	}

	/**
	 * Permanently delete a poll and all related options/votes.
	 *
	 * @param int $poll_id Poll ID.
	 * @return bool
	 */
	public static function delete_poll( $poll_id ) {
		global $wpdb;
		$poll_id = (int) $poll_id;

		$wpdb->delete( self::votes_table(), array( 'poll_id' => $poll_id ), array( '%d' ) );
		$wpdb->delete( self::options_table(), array( 'poll_id' => $poll_id ), array( '%d' ) );
		$result = $wpdb->delete( self::polls_table(), array( 'id' => $poll_id ), array( '%d' ) );

		return false !== $result;
	}

	/**
	 * Fetch a single poll row.
	 *
	 * @param int $poll_id Poll ID.
	 * @return array|null
	 */
	public static function get_poll( $poll_id ) {
		global $wpdb;
		$poll_id = (int) $poll_id;

		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM " . self::polls_table() . " WHERE id = %d", $poll_id ),
			ARRAY_A
		);

		return $row ? $row : null;
	}

	/**
	 * Fetch all polls, newest first, for the admin list screen.
	 *
	 * @param int $per_page Items per page.
	 * @param int $paged    Current page (1-indexed).
	 * @return array
	 */
	public static function get_polls( $per_page = 20, $paged = 1 ) {
		global $wpdb;

		$per_page = max( 1, (int) $per_page );
		$paged    = max( 1, (int) $paged );
		$offset   = ( $paged - 1 ) * $per_page;

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM " . self::polls_table() . " ORDER BY created_at DESC LIMIT %d OFFSET %d",
				$per_page,
				$offset
			),
			ARRAY_A
		);
	}

	/**
	 * Count total polls (for pagination).
	 *
	 * @return int
	 */
	public static function count_polls() {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . self::polls_table() );
	}

	/**
	 * Fetch a poll's options ordered by sort_order.
	 *
	 * @param int $poll_id Poll ID.
	 * @return array
	 */
	public static function get_options( $poll_id ) {
		global $wpdb;
		$poll_id = (int) $poll_id;

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM " . self::options_table() . " WHERE poll_id = %d ORDER BY sort_order ASC, id ASC",
				$poll_id
			),
			ARRAY_A
		);
	}

	/**
	 * Verify a set of option IDs genuinely belong to the given poll.
	 * Critical security check — prevents cross-poll vote injection.
	 *
	 * @param int   $poll_id    Poll ID.
	 * @param array $option_ids Option IDs to validate.
	 * @return array Valid option IDs (subset of input, cast to int).
	 */
	public static function validate_option_ids( $poll_id, array $option_ids ) {
		global $wpdb;

		$poll_id    = (int) $poll_id;
		$option_ids = array_unique( array_map( 'intval', $option_ids ) );
		$option_ids = array_filter( $option_ids, static function( $id ) {
			return $id > 0;
		} );

		if ( empty( $option_ids ) ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $option_ids ), '%d' ) );
		$query_args   = array_merge( array( $poll_id ), array_values( $option_ids ) );

		$sql = "SELECT id FROM " . self::options_table() . " WHERE poll_id = %d AND id IN ({$placeholders})";

		$valid = $wpdb->get_col( $wpdb->prepare( $sql, $query_args ) );

		return array_map( 'intval', $valid );
	}

	/**
	 * Check whether a given voter (user or guest key) has already voted on a poll.
	 *
	 * @param int    $poll_id   Poll ID.
	 * @param string $voter_key Hashed voter identifier.
	 * @return bool
	 */
	public static function has_voted( $poll_id, $voter_key ) {
		global $wpdb;

		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM " . self::votes_table() . " WHERE poll_id = %d AND voter_key = %s",
				(int) $poll_id,
				$voter_key
			)
		);

		return $count > 0;
	}

	/**
	 * Record votes and atomically increment option counters.
	 * Uses INSERT ... which will fail on the UNIQUE key if a duplicate slips through
	 * a race condition — that failure is treated as "already voted" by the caller.
	 *
	 * @param int    $poll_id    Poll ID.
	 * @param array  $option_ids Validated option IDs (already confirmed to belong to poll).
	 * @param int    $user_id    Logged-in user ID, or 0 for guests.
	 * @param string $voter_key  Hashed voter identifier.
	 * @return bool True if at least one vote row was inserted.
	 */
	public static function record_votes( $poll_id, array $option_ids, $user_id, $voter_key ) {
		global $wpdb;

		$poll_id  = (int) $poll_id;
		$user_id  = (int) $user_id;
		$inserted = 0;

		foreach ( $option_ids as $option_id ) {
			$option_id = (int) $option_id;

			// Insert vote row — UNIQUE KEY (poll_id, option_id, voter_key) blocks duplicates race-safely.
			$result = $wpdb->insert(
				self::votes_table(),
				array(
					'poll_id'   => $poll_id,
					'option_id' => $option_id,
					'user_id'   => $user_id,
					'voter_key' => $voter_key,
					'voted_at'  => current_time( 'mysql' ),
				),
				array( '%d', '%d', '%d', '%s', '%s' )
			);

			if ( false !== $result ) {
				$inserted++;
				// Atomic counter increment — race-safe, no read-then-write.
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE " . self::options_table() . " SET votes_count = votes_count + 1 WHERE id = %d",
						$option_id
					)
				);
			}
		}

		return $inserted > 0;
	}

	/**
	 * Get aggregated results for a poll: options with vote counts + percentages.
	 *
	 * @param int $poll_id Poll ID.
	 * @return array {
	 *     @type array $options    List of options with id, text, votes, percent.
	 *     @type int   $total      Total votes cast across all options.
	 *     @type int   $voters     Distinct voters (for "N people voted").
	 * }
	 */
	public static function get_results( $poll_id ) {
		global $wpdb;
		$poll_id = (int) $poll_id;

		$options = self::get_options( $poll_id );
		$total   = 0;
		foreach ( $options as $opt ) {
			$total += (int) $opt['votes_count'];
		}

		$results = array();
		foreach ( $options as $opt ) {
			$votes   = (int) $opt['votes_count'];
			$percent = $total > 0 ? round( ( $votes / $total ) * 100, 1 ) : 0;
			$results[] = array(
				'id'      => (int) $opt['id'],
				'text'    => $opt['option_text'],
				'votes'   => $votes,
				'percent' => $percent,
			);
		}

		$voters = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT voter_key) FROM " . self::votes_table() . " WHERE poll_id = %d",
				$poll_id
			)
		);

		return array(
			'options' => $results,
			'total'   => $total,
			'voters'  => $voters,
		);
	}

	/**
	 * Get the option IDs a specific voter chose on a poll (for re-render on reload).
	 *
	 * @param int    $poll_id   Poll ID.
	 * @param string $voter_key Hashed voter identifier.
	 * @return array
	 */
	public static function get_voter_choices( $poll_id, $voter_key ) {
		global $wpdb;

		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_id FROM " . self::votes_table() . " WHERE poll_id = %d AND voter_key = %s",
				(int) $poll_id,
				$voter_key
			)
		);

		return array_map( 'intval', $rows );
	}
}
