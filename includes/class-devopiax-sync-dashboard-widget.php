<?php
/**
 * WordPress dashboard widget summarising the last run.
 *
 * @package Devopiax_Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Devopiax_Sync_Dashboard_Widget
 */
class Devopiax_Sync_Dashboard_Widget {

	/**
	 * Singleton instance.
	 *
	 * @var Devopiax_Sync_Dashboard_Widget|null
	 */
	protected static $instance = null;

	/**
	 * Retrieve the singleton instance.
	 *
	 * @return Devopiax_Sync_Dashboard_Widget
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Constructor: wire the hooks.
	 */
	protected function __construct() {
		add_action( 'wp_dashboard_setup', array( $this, 'register' ) );
	}

	/**
	 * Register the widget for capable users only.
	 *
	 * @return void
	 */
	public function register() {
		if ( ! current_user_can( Devopiax_Sync_Admin::CAPABILITY ) ) {
			return;
		}

		wp_add_dashboard_widget(
			'devopiax_sync_dashboard_widget',
			__( 'Devopiax Update Sheet — Inventory Status', 'devopiax-update-sheet' ),
			array( $this, 'render' )
		);
	}

	/**
	 * Render the widget body.
	 *
	 * @return void
	 */
	public function render() {
		$last   = Devopiax_Sync_Settings::get_last_run();
		$next   = Devopiax_Sync_Cron::next_run();
		$locked = Devopiax_Sync_Engine::instance()->is_locked();
		?>
		<div class="devopiax-widget">
			<?php if ( $locked ) : ?>
				<p class="devopiax-widget__status devopiax-widget__status--running">
					<span class="dashicons dashicons-update"></span>
					<?php esc_html_e( 'A synchronisation is running right now.', 'devopiax-update-sheet' ); ?>
				</p>
			<?php endif; ?>

			<?php if ( ! $last['timestamp'] ) : ?>
				<p class="devopiax-widget__empty">
					<?php esc_html_e( 'No synchronisation has run yet.', 'devopiax-update-sheet' ); ?>
				</p>
			<?php else : ?>
				<ul class="devopiax-widget__grid">
					<li>
						<span class="devopiax-widget__value"><?php echo esc_html( number_format_i18n( $last['updated'] ) ); ?></span>
						<span class="devopiax-widget__label"><?php esc_html_e( 'Updated', 'devopiax-update-sheet' ); ?></span>
					</li>
					<li>
						<span class="devopiax-widget__value"><?php echo esc_html( number_format_i18n( $last['skipped'] ) ); ?></span>
						<span class="devopiax-widget__label"><?php esc_html_e( 'Skipped', 'devopiax-update-sheet' ); ?></span>
					</li>
					<li>
						<span class="devopiax-widget__value <?php echo $last['failed'] > 0 ? 'is-error' : ''; ?>">
							<?php echo esc_html( number_format_i18n( $last['failed'] ) ); ?>
						</span>
						<span class="devopiax-widget__label"><?php esc_html_e( 'Failed', 'devopiax-update-sheet' ); ?></span>
					</li>
					<li>
						<span class="devopiax-widget__value"><?php echo esc_html( $last['duration'] ); ?>s</span>
						<span class="devopiax-widget__label"><?php esc_html_e( 'Duration', 'devopiax-update-sheet' ); ?></span>
					</li>
				</ul>

				<p class="devopiax-widget__meta">
					<?php
					printf(
						/* translators: 1: time difference, 2: trigger source. */
						esc_html__( 'Last run %1$s ago via %2$s.', 'devopiax-update-sheet' ),
						esc_html( human_time_diff( $last['timestamp'] ) ),
						esc_html( $last['source'] ? $last['source'] : 'manual' )
					);
					?>
					<?php if ( $last['dry_run'] ) : ?>
						<em><?php esc_html_e( '(dry run)', 'devopiax-update-sheet' ); ?></em>
					<?php endif; ?>
				</p>

				<?php if ( $last['error'] ) : ?>
					<p class="devopiax-widget__error">
						<span class="dashicons dashicons-warning"></span>
						<?php echo esc_html( $last['error'] ); ?>
					</p>
				<?php endif; ?>
			<?php endif; ?>

			<p class="devopiax-widget__meta">
				<?php if ( $next ) : ?>
					<?php
					printf(
						/* translators: %s: time difference. */
						esc_html__( 'Next scheduled run in %s.', 'devopiax-update-sheet' ),
						esc_html( human_time_diff( time(), $next ) )
					);
					?>
				<?php else : ?>
					<?php esc_html_e( 'Automatic scheduling is disabled.', 'devopiax-update-sheet' ); ?>
				<?php endif; ?>
			</p>

			<p class="devopiax-widget__actions">
				<a class="button button-primary" href="<?php echo esc_url( Devopiax_Sync_Admin::page_url( 'actions' ) ); ?>">
					<?php esc_html_e( 'Run now', 'devopiax-update-sheet' ); ?>
				</a>
				<a class="button" href="<?php echo esc_url( Devopiax_Sync_Admin::page_url( 'log' ) ); ?>">
					<?php esc_html_e( 'View log', 'devopiax-update-sheet' ); ?>
				</a>
			</p>
		</div>
		<?php
	}
}
