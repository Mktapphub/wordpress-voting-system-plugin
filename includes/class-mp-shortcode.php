<?php
/**
 * Shortcode renderer: [messenger_poll id="123"]
 *
 * All dynamic values are escaped on output (esc_html, esc_attr) even though they
 * originate from our own sanitized DB — defense in depth against any future
 * write path that might slip in unsanitized data (e.g. a direct DB import).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MP_Shortcode {

	private static $instance = null;
	private static $rendered_count = 0;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_shortcode( 'messenger_poll', array( $this, 'render' ) );
	}

	/**
	 * Render callback for [messenger_poll id="123"].
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public function render( $atts ) {
		$atts = shortcode_atts(
			array(
				'id' => 0,
			),
			$atts,
			'messenger_poll'
		);

		$poll_id = absint( $atts['id'] );
		if ( ! $poll_id ) {
			return $this->error_markup( __( 'No poll ID specified.', 'messenger-polls' ) );
		}

		$poll = MP_DB::get_poll( $poll_id );
		if ( ! $poll ) {
			return $this->error_markup( __( 'This poll could not be found.', 'messenger-polls' ) );
		}

		$options = MP_DB::get_options( $poll_id );
		if ( count( $options ) < 2 ) {
			return $this->error_markup( __( 'This poll is not configured correctly.', 'messenger-polls' ) );
		}

		// Force asset loading in case the shortcode is rendered outside post_content
		// (e.g. via do_shortcode() in a template, widget, or block).
		add_filter( 'mp_force_load_assets', '__return_true' );

		self::$rendered_count++;
		$uid = 'mp-poll-' . $poll_id . '-' . self::$rendered_count;

		$voter_key    = MP_Security::get_voter_key();
		$has_voted    = MP_DB::has_voted( $poll_id, $voter_key );
		$your_choices = $has_voted ? MP_DB::get_voter_choices( $poll_id, $voter_key ) : array();
		$results      = ( $has_voted || ! empty( $poll['show_results_before_vote'] ) ) ? MP_DB::get_results( $poll_id ) : null;

		$is_closed  = ( 'active' !== $poll['status'] );
		$is_expired = ! empty( $poll['expires_at'] ) && strtotime( $poll['expires_at'] ) < current_time( 'timestamp' );
		$show_form  = ! $has_voted && ! $is_closed && ! $is_expired;

		$input_type = $poll['allow_multiple'] ? 'checkbox' : 'radio';
		$nonce      = MP_Security::create_nonce( $poll_id );

		ob_start();
		?>
		<div class="mp-poll-card"
			id="<?php echo esc_attr( $uid ); ?>"
			data-poll-id="<?php echo esc_attr( $poll_id ); ?>"
			data-nonce="<?php echo esc_attr( $nonce ); ?>"
			data-has-voted="<?php echo $has_voted ? '1' : '0'; ?>">

			<div class="mp-poll-header">
				<div class="mp-poll-icon" aria-hidden="true">
					<svg viewBox="0 0 24 24" width="20" height="20" fill="none" xmlns="http://www.w3.org/2000/svg">
						<path d="M3 12C3 7.02944 7.02944 3 12 3C16.9706 3 21 7.02944 21 12C21 16.9706 16.9706 21 12 21C10.4607 21 9.01172 20.6141 7.74467 19.9349L3 21L4.39321 16.9038C3.51955 15.4711 3 13.7961 3 12Z" stroke="white" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
					</svg>
				</div>
				<div class="mp-poll-title-wrap">
					<h3 class="mp-poll-title"><?php echo esc_html( $poll['title'] ); ?></h3>
					<?php if ( ! empty( $poll['description'] ) ) : ?>
						<p class="mp-poll-description"><?php echo esc_html( $poll['description'] ); ?></p>
					<?php endif; ?>
				</div>
			</div>

			<?php if ( $is_closed || $is_expired ) : ?>
				<div class="mp-poll-badge mp-poll-badge--closed">
					<?php esc_html_e( 'Poll closed', 'messenger-polls' ); ?>
				</div>
			<?php endif; ?>

			<div class="mp-poll-body">

				<?php if ( $show_form ) : ?>
					<form class="mp-poll-form" novalidate>
						<div class="mp-options-list" role="<?php echo 'checkbox' === $input_type ? 'group' : 'radiogroup'; ?>">
							<?php foreach ( $options as $i => $option ) :
								$option_uid = $uid . '-opt-' . $option['id'];
								?>
								<label class="mp-option" for="<?php echo esc_attr( $option_uid ); ?>">
									<input
										type="<?php echo esc_attr( $input_type ); ?>"
										name="mp_option"
										id="<?php echo esc_attr( $option_uid ); ?>"
										value="<?php echo esc_attr( $option['id'] ); ?>"
										class="mp-option-input"
									/>
									<span class="mp-option-control" aria-hidden="true"></span>
									<span class="mp-option-text"><?php echo esc_html( $option['option_text'] ); ?></span>
								</label>
							<?php endforeach; ?>
						</div>

						<button type="submit" class="mp-vote-btn">
							<span class="mp-vote-btn-text"><?php esc_html_e( 'Vote', 'messenger-polls' ); ?></span>
							<span class="mp-spinner" aria-hidden="true"></span>
						</button>

						<?php if ( ! empty( $poll['show_results_before_vote'] ) ) : ?>
							<button type="button" class="mp-view-results-link">
								<?php esc_html_e( 'View results', 'messenger-polls' ); ?>
							</button>
						<?php endif; ?>
					</form>

					<div class="mp-results-wrap" hidden>
						<?php echo $this->render_results_markup( $results ?: MP_DB::get_results( $poll_id ), array(), (bool) $poll['show_voter_count'] ); ?>
					</div>

				<?php else : ?>

					<div class="mp-results-wrap mp-results-wrap--visible">
						<?php echo $this->render_results_markup( $results, $your_choices, (bool) $poll['show_voter_count'] ); ?>
					</div>
					<?php if ( $has_voted ) : ?>
						<p class="mp-voted-note">
							<svg viewBox="0 0 24 24" width="14" height="14" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
								<path d="M5 13L9 17L19 7" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>
							</svg>
							<?php esc_html_e( 'You voted on this poll', 'messenger-polls' ); ?>
						</p>
					<?php endif; ?>

				<?php endif; ?>

			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Render the animated results bars markup (shared between initial render and AJAX).
	 *
	 * @param array $results      From MP_DB::get_results().
	 * @param array $your_choices Option IDs the current voter picked (for highlight).
	 * @param bool  $show_voters  Whether to show the "N votes" footer line.
	 * @return string
	 */
	public function render_results_markup( array $results, array $your_choices = array(), $show_voters = true ) {
		$options = $results['options'];
		$total   = $results['total'];
		$voters  = $results['voters'];

		// Highlight the option(s) with the most votes (only if there are votes at all).
		$max_votes = 0;
		foreach ( $options as $opt ) {
			$max_votes = max( $max_votes, $opt['votes'] );
		}

		ob_start();
		?>
		<div class="mp-results" data-total="<?php echo esc_attr( $total ); ?>">
			<?php foreach ( $options as $opt ) :
				$is_mine   = in_array( $opt['id'], $your_choices, true );
				$is_leader = ( $max_votes > 0 && $opt['votes'] === $max_votes );
				$classes   = array( 'mp-result-row' );
				if ( $is_mine ) {
					$classes[] = 'mp-result-row--mine';
				}
				if ( $is_leader ) {
					$classes[] = 'mp-result-row--leader';
				}
				?>
				<div class="<?php echo esc_attr( implode( ' ', $classes ) ); ?>" data-option-id="<?php echo esc_attr( $opt['id'] ); ?>">
					<div class="mp-result-label-row">
						<span class="mp-result-text">
							<?php echo esc_html( $opt['text'] ); ?>
							<?php if ( $is_mine ) : ?>
								<svg class="mp-result-check" viewBox="0 0 24 24" width="13" height="13" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
									<path d="M5 13L9 17L19 7" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
								</svg>
							<?php endif; ?>
						</span>
						<span class="mp-result-percent"><?php echo esc_html( $opt['percent'] ); ?>%</span>
					</div>
					<div class="mp-bar-track">
						<div class="mp-bar-fill" style="width:0%;" data-target-width="<?php echo esc_attr( $opt['percent'] ); ?>"></div>
					</div>
					<span class="mp-result-votes"><?php echo esc_html( sprintf( _n( '%s vote', '%s votes', $opt['votes'], 'messenger-polls' ), number_format_i18n( $opt['votes'] ) ) ); ?></span>
				</div>
			<?php endforeach; ?>

			<?php if ( $show_voters ) : ?>
				<div class="mp-results-footer">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: number of voters */
							_n( '%s person voted', '%s people voted', $voters, 'messenger-polls' ),
							number_format_i18n( $voters )
						)
					);
					?>
				</div>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Small inline error card, shown to logged-in editors mostly (broken shortcode usage).
	 *
	 * @param string $message Message to display.
	 * @return string
	 */
	private function error_markup( $message ) {
		return '<div class="mp-poll-card mp-poll-card--error">' . esc_html( $message ) . '</div>';
	}
}
