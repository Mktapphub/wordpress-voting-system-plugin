<?php
/**
 * wp-admin UI: poll list, create/edit screen, results view, delete action.
 *
 * All state-changing actions verify capability + nonce. All output is escaped.
 * Deliberately hand-rolled (no WP_List_Table subclass) to keep the plugin a
 * single, dependency-free folder that's easy to audit.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MP_Admin {

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'handle_actions' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_action( 'admin_notices', array( $this, 'render_notices' ) );
	}

	/**
	 * Register the top-level "Polls" admin menu.
	 */
	public function register_menu() {
		$cap = MP_Security::admin_capability();

		add_menu_page(
			__( 'Messenger Polls', 'messenger-polls' ),
			__( 'Polls', 'messenger-polls' ),
			$cap,
			'messenger-polls',
			array( $this, 'render_list_page' ),
			'dashicons-chart-bar',
			26
		);

		add_submenu_page(
			'messenger-polls',
			__( 'All Polls', 'messenger-polls' ),
			__( 'All Polls', 'messenger-polls' ),
			$cap,
			'messenger-polls',
			array( $this, 'render_list_page' )
		);

		add_submenu_page(
			'messenger-polls',
			__( 'Add New Poll', 'messenger-polls' ),
			__( 'Add New', 'messenger-polls' ),
			$cap,
			'messenger-polls-new',
			array( $this, 'render_edit_page' )
		);
	}

	/**
	 * Only load admin CSS/JS on our own screens.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_admin_assets( $hook ) {
		if ( strpos( $hook, 'messenger-polls' ) === false ) {
			return;
		}
		wp_enqueue_style( 'messenger-polls', MP_PLUGIN_URL . 'assets/css/messenger-polls.css', array(), MP_VERSION );
		wp_enqueue_style( 'messenger-polls-admin', MP_PLUGIN_URL . 'assets/css/messenger-polls.css', array(), MP_VERSION );
		wp_enqueue_script( 'messenger-polls-admin', MP_PLUGIN_URL . 'assets/js/messenger-polls.js', array(), MP_VERSION, true );
	}

	/**
	 * Handle all state-changing admin actions (save, delete, close/reopen).
	 * Runs on admin_init so redirects can happen before any output.
	 */
	public function handle_actions() {
		if ( ! isset( $_POST['mp_action'] ) && ! isset( $_GET['mp_action'] ) ) {
			return;
		}

		if ( ! current_user_can( MP_Security::admin_capability() ) ) {
			return;
		}

		// --- Save (create or update) --------------------------------------------------
		if ( isset( $_POST['mp_action'] ) && 'save_poll' === $_POST['mp_action'] ) {
			check_admin_referer( 'mp_save_poll', 'mp_nonce' );
			$this->save_poll();
			return;
		}

		// --- Delete ---------------------------------------------------------------------
		if ( isset( $_GET['mp_action'] ) && 'delete_poll' === $_GET['mp_action'] && isset( $_GET['poll_id'] ) ) {
			$poll_id = absint( $_GET['poll_id'] );
			check_admin_referer( 'mp_delete_poll_' . $poll_id );
			MP_DB::delete_poll( $poll_id );
			wp_safe_redirect( add_query_arg( array( 'page' => 'messenger-polls', 'mp_notice' => 'deleted' ), admin_url( 'admin.php' ) ) );
			exit;
		}

		// --- Toggle status (active/closed) ----------------------------------------------
		if ( isset( $_GET['mp_action'] ) && 'toggle_status' === $_GET['mp_action'] && isset( $_GET['poll_id'] ) ) {
			$poll_id = absint( $_GET['poll_id'] );
			check_admin_referer( 'mp_toggle_status_' . $poll_id );
			$poll = MP_DB::get_poll( $poll_id );
			if ( $poll ) {
				$new_status = ( 'active' === $poll['status'] ) ? 'closed' : 'active';
				MP_DB::update_poll( $poll_id, array( 'status' => $new_status ) );
			}
			wp_safe_redirect( add_query_arg( array( 'page' => 'messenger-polls', 'mp_notice' => 'status_updated' ), admin_url( 'admin.php' ) ) );
			exit;
		}
	}

	/**
	 * Persist a poll from the Add/Edit form submission.
	 */
	private function save_poll() {
		$poll_id     = isset( $_POST['poll_id'] ) ? absint( $_POST['poll_id'] ) : 0;
		$title       = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
		$description = isset( $_POST['description'] ) ? sanitize_textarea_field( wp_unslash( $_POST['description'] ) ) : '';
		$status      = ( isset( $_POST['status'] ) && 'closed' === $_POST['status'] ) ? 'closed' : 'active';
		$allow_multi = ! empty( $_POST['allow_multiple'] ) ? 1 : 0;
		$show_before = ! empty( $_POST['show_results_before_vote'] ) ? 1 : 0;
		$show_voters = ! empty( $_POST['show_voter_count'] ) ? 1 : 0;

		$expires_raw = isset( $_POST['expires_at'] ) ? sanitize_text_field( wp_unslash( $_POST['expires_at'] ) ) : '';
		$expires_at  = null;
		if ( '' !== $expires_raw ) {
			$timestamp = strtotime( $expires_raw );
			if ( false !== $timestamp ) {
				$expires_at = gmdate( 'Y-m-d H:i:s', $timestamp );
			}
		}

		$raw_options = isset( $_POST['options'] ) ? (array) wp_unslash( $_POST['options'] ) : array();
		$options     = array();
		foreach ( $raw_options as $opt ) {
			$text = isset( $opt['text'] ) ? sanitize_text_field( $opt['text'] ) : '';
			if ( '' === $text ) {
				continue;
			}
			$options[] = array(
				'id'   => isset( $opt['id'] ) ? absint( $opt['id'] ) : 0,
				'text' => $text,
			);
		}

		if ( '' === $title ) {
			$this->redirect_with_notice( 'error_title', $poll_id );
		}

		if ( count( $options ) < 2 ) {
			$this->redirect_with_notice( 'error_options', $poll_id );
		}

		if ( $poll_id ) {
			// Update existing poll.
			MP_DB::update_poll(
				$poll_id,
				array(
					'title'                    => $title,
					'description'              => $description,
					'status'                   => $status,
					'allow_multiple'           => $allow_multi,
					'show_results_before_vote' => $show_before,
					'show_voter_count'         => $show_voters,
					'expires_at'               => $expires_at,
				)
			);
			MP_DB::sync_options( $poll_id, $options );
			$this->redirect_with_notice( 'updated', $poll_id );
		} else {
			// Create new poll.
			$new_id = MP_DB::create_poll(
				array(
					'title'                    => $title,
					'description'              => $description,
					'created_by'               => get_current_user_id(),
					'status'                   => $status,
					'allow_multiple'           => $allow_multi,
					'show_results_before_vote' => $show_before,
					'show_voter_count'         => $show_voters,
					'expires_at'               => $expires_at,
				),
				wp_list_pluck( $options, 'text' )
			);

			if ( is_wp_error( $new_id ) ) {
				$this->redirect_with_notice( 'error_generic', 0 );
			}

			$this->redirect_with_notice( 'created', $new_id );
		}
	}

	/**
	 * Redirect back to the edit screen (or list) with a status notice.
	 *
	 * @param string $notice  Notice key.
	 * @param int    $poll_id Poll ID to keep editing, or 0 for the list screen.
	 */
	private function redirect_with_notice( $notice, $poll_id ) {
		$args = array( 'mp_notice' => $notice );

		if ( $poll_id ) {
			$args['page']    = 'messenger-polls-new';
			$args['poll_id'] = $poll_id;
		} else {
			$args['page'] = 'messenger-polls';
		}

		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Show admin notices based on the mp_notice query var.
	 */
	public function render_notices() {
		if ( empty( $_GET['mp_notice'] ) || empty( $_GET['page'] ) || strpos( sanitize_text_field( wp_unslash( $_GET['page'] ) ), 'messenger-polls' ) !== 0 ) {
			return;
		}

		$notice  = sanitize_text_field( wp_unslash( $_GET['mp_notice'] ) );
		$map     = array(
			'created'         => array( 'success', __( 'Poll created successfully.', 'messenger-polls' ) ),
			'updated'         => array( 'success', __( 'Poll updated successfully.', 'messenger-polls' ) ),
			'deleted'         => array( 'success', __( 'Poll deleted.', 'messenger-polls' ) ),
			'status_updated'  => array( 'success', __( 'Poll status updated.', 'messenger-polls' ) ),
			'error_title'     => array( 'error', __( 'Please enter a poll title.', 'messenger-polls' ) ),
			'error_options'   => array( 'error', __( 'Please provide at least two non-empty options.', 'messenger-polls' ) ),
			'error_generic'   => array( 'error', __( 'Something went wrong saving the poll.', 'messenger-polls' ) ),
		);

		if ( ! isset( $map[ $notice ] ) ) {
			return;
		}

		list( $type, $message ) = $map[ $notice ];
		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $type ),
			esc_html( $message )
		);
	}

	/**
	 * Render the "All Polls" list screen.
	 */
	public function render_list_page() {
		if ( ! current_user_can( MP_Security::admin_capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'messenger-polls' ) );
		}

		$paged    = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		$per_page = 20;
		$polls    = MP_DB::get_polls( $per_page, $paged );
		$total    = MP_DB::count_polls();
		$pages    = max( 1, ceil( $total / $per_page ) );

		include MP_PLUGIN_DIR . 'includes/views/list-polls.php';
	}

	/**
	 * Render the Add New / Edit Poll screen.
	 */
	public function render_edit_page() {
		if ( ! current_user_can( MP_Security::admin_capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'messenger-polls' ) );
		}

		$poll_id = isset( $_GET['poll_id'] ) ? absint( $_GET['poll_id'] ) : 0;
		$poll    = $poll_id ? MP_DB::get_poll( $poll_id ) : null;
		$options = $poll_id ? MP_DB::get_options( $poll_id ) : array();
		$results = $poll_id ? MP_DB::get_results( $poll_id ) : null;

		include MP_PLUGIN_DIR . 'includes/views/edit-poll.php';
	}
}
