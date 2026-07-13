<?php
/**
 * Plugin Name:       Messenger Polls
 * Plugin URI:         https://demo.com
 * Description:       A premium, Messenger-style polling plugin. Create polls, vote instantly and watch animated results.
 * Version:           1.0.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Minhajul Khan
 * License URI:      
 * Text Domain:       messenger-polls
 * Domain Path:       /languages
 */

// Block direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Core plugin constants.
 */
define( 'MP_VERSION', '1.0.0' );
define( 'MP_PLUGIN_FILE', __FILE__ );
define( 'MP_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'MP_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'MP_DB_VERSION', '1.0.0' );

/**
 * Class Messenger_Polls
 *
 * Main plugin controller. Loads dependencies, wires hooks, and boots subsystems.
 * Deliberately avoids autoloaders / composer to stay a single drop-in folder.
 */
final class Messenger_Polls {

	/**
	 * Singleton instance.
	 *
	 * @var Messenger_Polls|null
	 */
	private static $instance = null;

	/**
	 * Get singleton instance.
	 *
	 * @return Messenger_Polls
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor — private, use instance().
	 */
	private function __construct() {
		$this->includes();
		$this->init_hooks();
	}

	/**
	 * Require dependency files.
	 */
	private function includes() {
		require_once MP_PLUGIN_DIR . 'includes/class-mp-db.php';
		require_once MP_PLUGIN_DIR . 'includes/class-mp-security.php';
		require_once MP_PLUGIN_DIR . 'includes/class-mp-ajax.php';
		require_once MP_PLUGIN_DIR . 'includes/class-mp-shortcode.php';
		require_once MP_PLUGIN_DIR . 'includes/class-mp-admin.php';
	}

	/**
	 * Wire up WordPress hooks.
	 */
	private function init_hooks() {
		register_activation_hook( MP_PLUGIN_FILE, array( 'MP_DB', 'install' ) );
		register_deactivation_hook( MP_PLUGIN_FILE, array( $this, 'deactivate' ) );

		add_action( 'plugins_loaded', array( $this, 'maybe_upgrade_db' ) );
		add_action( 'plugins_loaded', array( $this, 'load_textdomain' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_public_assets' ) );

		// Subsystems register their own hooks.
		MP_Ajax::instance();
		MP_Shortcode::instance();
		MP_Admin::instance();
	}

	/**
	 * Deactivation cleanup (does NOT drop tables — data is preserved).
	 */
	public function deactivate() {
		wp_clear_scheduled_hook( 'mp_daily_cleanup' );
	}

	/**
	 * Run DB upgrades if the stored schema version is stale.
	 */
	public function maybe_upgrade_db() {
		$installed = get_option( 'mp_db_version', '' );
		if ( $installed !== MP_DB_VERSION ) {
			MP_DB::install();
		}
	}

	/**
	 * Load plugin translations.
	 */
	public function load_textdomain() {
		load_plugin_textdomain( 'messenger-polls', false, dirname( plugin_basename( MP_PLUGIN_FILE ) ) . '/languages' );
	}

	/**
	 * Enqueue front-end CSS/JS only when needed (a poll shortcode is present),
	 * falling back to a filterable "always load" escape hatch for widget areas / PHP-embedded shortcodes.
	 */
	public function enqueue_public_assets() {
		global $post;

		$should_load = false;

		if ( is_singular() && $post instanceof WP_Post && has_shortcode( $post->post_content, 'messenger_poll' ) ) {
			$should_load = true;
		}

		/**
		 * Filter to force-load Messenger Polls assets (e.g. if the shortcode
		 * is injected via a widget, template, or block outside post_content).
		 */
		if ( apply_filters( 'mp_force_load_assets', false ) ) {
			$should_load = true;
		}

		if ( ! $should_load ) {
			return;
		}

		wp_enqueue_style(
			'messenger-polls',
			MP_PLUGIN_URL . 'assets/css/messenger-polls.css',
			array(),
			MP_VERSION
		);

		wp_enqueue_script(
			'messenger-polls',
			MP_PLUGIN_URL . 'assets/js/messenger-polls.js',
			array(),
			MP_VERSION,
			true
		);

		wp_localize_script(
			'messenger-polls',
			'MP_Data',
			array(
				'ajax_url' => admin_url( 'admin-ajax.php' ),
				'i18n'     => array(
					'vote_success'   => __( 'Thanks for voting!', 'messenger-polls' ),
					'already_voted'  => __( 'You\'ve already voted on this poll.', 'messenger-polls' ),
					'select_option'  => __( 'Please select an option first.', 'messenger-polls' ),
					'generic_error'  => __( 'Something went wrong. Please try again.', 'messenger-polls' ),
					'poll_closed'    => __( 'This poll is closed.', 'messenger-polls' ),
					'network_error'  => __( 'Network error — check your connection and try again.', 'messenger-polls' ),
				),
			)
		);
	}
}

/**
 * Kick things off.
 */
function messenger_polls() {
	return Messenger_Polls::instance();
}
add_action( 'plugins_loaded', 'messenger_polls', 5 );
