<?php
/**
 * Admin interface: menu, branded settings screen, actions and log viewer.
 *
 * Every write path is protected by a nonce *and* a `manage_woocommerce`
 * capability check — one without the other is not a security boundary.
 *
 * @package Devopiax_Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Devopiax_Sync_Admin
 */
class Devopiax_Sync_Admin {

	/**
	 * Admin page slug.
	 */
	const PAGE_SLUG = 'devopiax-sync';

	/**
	 * Capability required for every action on this screen.
	 */
	const CAPABILITY = 'manage_woocommerce';

	/**
	 * Singleton instance.
	 *
	 * @var Devopiax_Sync_Admin|null
	 */
	protected static $instance = null;

	/**
	 * Retrieve the singleton instance.
	 *
	 * @return Devopiax_Sync_Admin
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
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		// Form / action handlers.
		add_action( 'admin_post_devopiax_sync_save_settings', array( $this, 'handle_save_settings' ) );
		add_action( 'admin_post_devopiax_sync_clear_log', array( $this, 'handle_clear_log' ) );
		add_action( 'admin_post_devopiax_sync_release_lock', array( $this, 'handle_release_lock' ) );
		add_action( 'admin_post_devopiax_sync_regenerate_token', array( $this, 'handle_regenerate_token' ) );

		// AJAX.
		add_action( 'wp_ajax_devopiax_sync_run', array( $this, 'ajax_run' ) );
		add_action( 'wp_ajax_devopiax_sync_log', array( $this, 'ajax_log' ) );

		// Plugins table row actions.
		add_filter( 'plugin_action_links_' . DEVOPIAX_SYNC_BASENAME, array( $this, 'plugin_action_links' ) );
		add_filter( 'plugin_row_meta', array( $this, 'plugin_row_meta' ), 10, 2 );

		add_action( 'admin_notices', array( $this, 'render_notices' ) );
	}

	/*
	|----------------------------------------------------------------------
	| Menu & assets
	|----------------------------------------------------------------------
	*/

	/**
	 * Register the top-level admin menu.
	 *
	 * @return void
	 */
	public function register_menu() {
		add_menu_page(
			__( 'Devopiax Update Sheet', 'devopiax-update-sheet' ),
			__( 'Devopiax Update Sheet', 'devopiax-update-sheet' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( $this, 'render_page' ),
			'dashicons-update-alt',
			58 // Directly beneath WooCommerce.
		);
	}

	/**
	 * Admin page URL, optionally for a given tab.
	 *
	 * @param string $tab Tab slug.
	 *
	 * @return string
	 */
	public static function page_url( $tab = '' ) {
		$args = array( 'page' => self::PAGE_SLUG );

		if ( '' !== $tab ) {
			$args['tab'] = $tab;
		}

		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Enqueue the screen's CSS and JS.
	 *
	 * @param string $hook Current admin page hook.
	 *
	 * @return void
	 */
	public function enqueue_assets( $hook ) {
		$is_plugin_screen = ( 'toplevel_page_' . self::PAGE_SLUG === $hook );
		$is_dashboard     = ( 'index.php' === $hook );

		if ( ! $is_plugin_screen && ! $is_dashboard ) {
			return;
		}

		wp_enqueue_style(
			'devopiax-sync-admin',
			DEVOPIAX_SYNC_URL . 'assets/css/admin.css',
			array(),
			DEVOPIAX_SYNC_VERSION
		);

		if ( ! $is_plugin_screen ) {
			return;
		}

		wp_enqueue_script(
			'devopiax-sync-admin',
			DEVOPIAX_SYNC_URL . 'assets/js/admin.js',
			array( 'jquery' ),
			DEVOPIAX_SYNC_VERSION,
			true
		);

		wp_localize_script(
			'devopiax-sync-admin',
			'devopiaxSync',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'devopiax_sync_ajax' ),
				'i18n'    => array(
					'running'    => __( 'Synchronising…', 'devopiax-update-sheet' ),
					'run'        => __( 'Run Synchronisation Now', 'devopiax-update-sheet' ),
					'confirmRun' => __( 'Start a synchronisation now? Existing products will be updated in place.', 'devopiax-update-sheet' ),
					'genericErr' => __( 'The request failed. Check the log for details.', 'devopiax-update-sheet' ),
				),
			)
		);
	}

	/*
	|----------------------------------------------------------------------
	| Page rendering
	|----------------------------------------------------------------------
	*/

	/**
	 * Render the admin page shell.
	 *
	 * @return void
	 */
	public function render_page() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'devopiax-update-sheet' ) );
		}

		$tabs = array(
			'settings' => __( 'Settings', 'devopiax-update-sheet' ),
			'actions'  => __( 'Actions', 'devopiax-update-sheet' ),
			'log'      => __( 'Log', 'devopiax-update-sheet' ),
			'support'  => __( 'Support', 'devopiax-update-sheet' ),
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		$active = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'settings';
		$active = isset( $tabs[ $active ] ) ? $active : 'settings';
		?>
		<div class="wrap devopiax-sync-wrap">
			<?php $this->render_branding_header(); ?>

			<nav class="nav-tab-wrapper devopiax-tabs">
				<?php foreach ( $tabs as $slug => $label ) : ?>
					<a href="<?php echo esc_url( self::page_url( $slug ) ); ?>"
						class="nav-tab <?php echo $slug === $active ? 'nav-tab-active' : ''; ?>">
						<?php echo esc_html( $label ); ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<div class="devopiax-panel">
				<?php
				switch ( $active ) {
					case 'actions':
						$this->render_actions_tab();
						break;
					case 'log':
						$this->render_log_tab();
						break;
					case 'support':
						$this->render_support_tab();
						break;
					default:
						$this->render_settings_tab();
						break;
				}
				?>
			</div>

			<?php $this->render_footer(); ?>
		</div>
		<?php
	}

	/**
	 * Render the branded header bar.
	 *
	 * @return void
	 */
	protected function render_branding_header() {
		?>
		<header class="devopiax-header">
			<div class="devopiax-header__brand">
				<span class="devopiax-mark" aria-hidden="true">DX</span>
				<div>
					<h1 class="devopiax-header__title">
						<?php esc_html_e( 'Devopiax Update Sheet', 'devopiax-update-sheet' ); ?>
						<span class="devopiax-version">v<?php echo esc_html( DEVOPIAX_SYNC_VERSION ); ?></span>
					</h1>
					<p class="devopiax-header__tagline">
						<?php esc_html_e( 'Update-only CSV inventory synchronisation for WooCommerce.', 'devopiax-update-sheet' ); ?>
					</p>
				</div>
			</div>
			<nav class="devopiax-header__links" aria-label="<?php esc_attr_e( 'Project links', 'devopiax-update-sheet' ); ?>">
				<a href="<?php echo esc_url( DEVOPIAX_SYNC_GITHUB_URL ); ?>" target="_blank" rel="noopener noreferrer">
					<span class="dashicons dashicons-editor-code"></span> <?php esc_html_e( 'GitHub', 'devopiax-update-sheet' ); ?>
				</a>
				<a href="<?php echo esc_url( DEVOPIAX_SYNC_ISSUES_URL ); ?>" target="_blank" rel="noopener noreferrer">
					<span class="dashicons dashicons-warning"></span> <?php esc_html_e( 'Issues', 'devopiax-update-sheet' ); ?>
				</a>
				<a href="<?php echo esc_url( DEVOPIAX_SYNC_DOCS_URL ); ?>" target="_blank" rel="noopener noreferrer">
					<span class="dashicons dashicons-book"></span> <?php esc_html_e( 'Docs', 'devopiax-update-sheet' ); ?>
				</a>
				<?php if ( '' !== DEVOPIAX_SYNC_SPONSOR_URL ) : ?>
					<a class="devopiax-header__sponsor" href="<?php echo esc_url( DEVOPIAX_SYNC_SPONSOR_URL ); ?>" target="_blank" rel="noopener noreferrer">
						<span class="dashicons dashicons-heart"></span> <?php esc_html_e( 'Sponsor', 'devopiax-update-sheet' ); ?>
					</a>
				<?php endif; ?>
			</nav>
		</header>
		<?php
	}

	/**
	 * Render the Settings tab.
	 *
	 * @return void
	 */
	protected function render_settings_tab() {
		$s = Devopiax_Sync_Settings::all();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="devopiax_sync_save_settings" />
			<?php wp_nonce_field( 'devopiax_sync_save_settings' ); ?>

			<h2 class="devopiax-section-title"><?php esc_html_e( 'Source', 'devopiax-update-sheet' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="csv_url"><?php esc_html_e( 'CSV URL', 'devopiax-update-sheet' ); ?></label></th>
					<td>
						<input type="url" class="regular-text code" id="csv_url" name="csv_url"
							value="<?php echo esc_attr( $s['csv_url'] ); ?>" placeholder="https://example.com/inventory.csv" />
						<p class="description">
							<?php esc_html_e( 'Publicly reachable CSV feed. The first row must contain column headers.', 'devopiax-update-sheet' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'CSV format', 'devopiax-update-sheet' ); ?></th>
					<td>
						<label class="devopiax-inline">
							<?php esc_html_e( 'Delimiter', 'devopiax-update-sheet' ); ?>
							<input type="text" class="small-text code" name="csv_delimiter" maxlength="1"
								value="<?php echo esc_attr( $s['csv_delimiter'] ); ?>" />
						</label>
						<label class="devopiax-inline">
							<?php esc_html_e( 'Enclosure', 'devopiax-update-sheet' ); ?>
							<input type="text" class="small-text code" name="csv_enclosure" maxlength="1"
								value="<?php echo esc_attr( $s['csv_enclosure'] ); ?>" />
						</label>
						<label class="devopiax-inline">
							<?php esc_html_e( 'Timeout (s)', 'devopiax-update-sheet' ); ?>
							<input type="number" class="small-text" name="request_timeout" min="5" max="600"
								value="<?php echo esc_attr( $s['request_timeout'] ); ?>" />
						</label>
					</td>
				</tr>
			</table>

			<h2 class="devopiax-section-title"><?php esc_html_e( 'Schedule', 'devopiax-update-sheet' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="interval_minutes"><?php esc_html_e( 'Sync interval', 'devopiax-update-sheet' ); ?></label></th>
					<td>
						<input type="number" class="small-text" id="interval_minutes" name="interval_minutes" min="0" step="1"
							value="<?php echo esc_attr( $s['interval_minutes'] ); ?>" />
						<?php esc_html_e( 'minutes', 'devopiax-update-sheet' ); ?>
						<p class="description">
							<?php esc_html_e( 'Set to 0 to disable WP-Cron entirely and drive the sync from WP-CLI or the REST webhook.', 'devopiax-update-sheet' ); ?>
							<?php
							$next = Devopiax_Sync_Cron::next_run();
							if ( $next ) {
								printf(
									' <strong>%s</strong>',
									esc_html(
										sprintf(
											/* translators: %s: human readable time difference. */
											__( 'Next run in %s.', 'devopiax-update-sheet' ),
											human_time_diff( time(), $next )
										)
									)
								);
							}
							?>
						</p>
					</td>
				</tr>
			</table>

			<h2 class="devopiax-section-title"><?php esc_html_e( 'REST API webhook', 'devopiax-update-sheet' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="rest_token"><?php esc_html_e( 'Secret token', 'devopiax-update-sheet' ); ?></label></th>
					<td>
						<input type="text" class="regular-text code" id="rest_token" name="rest_token"
							value="<?php echo esc_attr( $s['rest_token'] ); ?>" autocomplete="off" spellcheck="false" />
						<a class="button button-secondary"
							href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=devopiax_sync_regenerate_token' ), 'devopiax_sync_regenerate_token' ) ); ?>">
							<?php esc_html_e( 'Regenerate', 'devopiax-update-sheet' ); ?>
						</a>
						<p class="description">
							<?php esc_html_e( 'Leave empty to disable the endpoint for unauthenticated callers.', 'devopiax-update-sheet' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Endpoint', 'devopiax-update-sheet' ); ?></th>
					<td>
						<code class="devopiax-endpoint">POST <?php echo esc_html( Devopiax_Sync_REST::trigger_url() ); ?></code>
						<p class="description">
							<?php esc_html_e( 'Authenticate with the X-Devopiax-Token header, or append ?token=… to the URL.', 'devopiax-update-sheet' ); ?>
						</p>
						<?php
						// Built as a string (rather than raw multi-line HTML) so the two-space
						// visual indent on the continuation lines lives inside the string
						// literal, not as leading whitespace on a PHP source line.
						$curl_example = sprintf(
							"curl -X POST \\\n  -H \"X-Devopiax-Token: %s\" \\\n  %s",
							$s['rest_token'] ? $s['rest_token'] : 'YOUR_TOKEN',
							Devopiax_Sync_REST::trigger_url()
						);
						?>
						<pre class="devopiax-code-block"><code><?php echo esc_html( $curl_example ); ?></code></pre>
					</td>
				</tr>
			</table>

			<h2 class="devopiax-section-title"><?php esc_html_e( 'Column mapping', 'devopiax-update-sheet' ); ?></h2>
			<p class="description devopiax-mb">
				<?php esc_html_e( 'Map each WooCommerce property to a column header in your CSV. Matching is case-insensitive. Leave a field blank to ignore that property.', 'devopiax-update-sheet' ); ?>
			</p>
			<table class="form-table devopiax-map-table" role="presentation">
				<?php
				$fields = array(
					'map_id'             => __( 'Product ID', 'devopiax-update-sheet' ),
					'map_sku'            => __( 'SKU', 'devopiax-update-sheet' ),
					'map_name'           => __( 'Name', 'devopiax-update-sheet' ),
					'map_regular_price'  => __( 'Regular price', 'devopiax-update-sheet' ),
					'map_sale_price'     => __( 'Sale price', 'devopiax-update-sheet' ),
					'map_stock_quantity' => __( 'Stock quantity', 'devopiax-update-sheet' ),
					'map_stock_status'   => __( 'Stock status', 'devopiax-update-sheet' ),
					'map_manage_stock'   => __( 'Manage stock', 'devopiax-update-sheet' ),
					'map_status'         => __( 'Published status', 'devopiax-update-sheet' ),
					'map_description'    => __( 'Description', 'devopiax-update-sheet' ),
				);

				foreach ( $fields as $key => $label ) :
					?>
					<tr>
						<th scope="row"><label for="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label></th>
						<td>
							<input type="text" class="regular-text code" id="<?php echo esc_attr( $key ); ?>"
								name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $s[ $key ] ); ?>" />
						</td>
					</tr>
				<?php endforeach; ?>
			</table>

			<h2 class="devopiax-section-title"><?php esc_html_e( 'Behaviour', 'devopiax-update-sheet' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Fields to update', 'devopiax-update-sheet' ); ?></th>
					<td>
						<?php
						$toggles = array(
							'update_name'        => __( 'Product name', 'devopiax-update-sheet' ),
							'update_description' => __( 'Description', 'devopiax-update-sheet' ),
							'update_prices'      => __( 'Regular & sale price', 'devopiax-update-sheet' ),
							'update_stock'       => __( 'Stock quantity, status and manage-stock toggle', 'devopiax-update-sheet' ),
							'update_status'      => __( 'Published status', 'devopiax-update-sheet' ),
						);

						foreach ( $toggles as $key => $label ) :
							?>
							<label class="devopiax-check">
								<input type="checkbox" name="<?php echo esc_attr( $key ); ?>" value="1"
									<?php checked( 'yes', $s[ $key ] ); ?> />
								<?php echo esc_html( $label ); ?>
							</label>
						<?php endforeach; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Republish on update', 'devopiax-update-sheet' ); ?></th>
					<td>
						<label class="devopiax-check">
							<input type="checkbox" name="bump_timestamps" value="1" <?php checked( 'yes', $s['bump_timestamps'] ); ?> />
							<?php esc_html_e( 'Bump post_date and post_modified to the current time after each update', 'devopiax-update-sheet' ); ?>
						</label>
						<p class="description">
							<?php esc_html_e( 'Makes updated products surface as freshly published in catalogue and feed ordering. Disable if you rely on the original publish date.', 'devopiax-update-sheet' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Optimisation', 'devopiax-update-sheet' ); ?></th>
					<td>
						<label class="devopiax-check">
							<input type="checkbox" name="skip_unchanged" value="1" <?php checked( 'yes', $s['skip_unchanged'] ); ?> />
							<?php esc_html_e( 'Skip rows whose values already match the stored product', 'devopiax-update-sheet' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="log_level"><?php esc_html_e( 'Log level', 'devopiax-update-sheet' ); ?></label></th>
					<td>
						<select id="log_level" name="log_level">
							<?php
							$levels = array(
								'debug' => __( 'Debug — every row, including skips', 'devopiax-update-sheet' ),
								'info'  => __( 'Info — updates and run summaries (recommended)', 'devopiax-update-sheet' ),
								'error' => __( 'Error — failures only', 'devopiax-update-sheet' ),
							);

							foreach ( $levels as $value => $label ) :
								?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $s['log_level'], $value ); ?>>
									<?php echo esc_html( $label ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Uninstall', 'devopiax-update-sheet' ); ?></th>
					<td>
						<label class="devopiax-check">
							<input type="checkbox" name="delete_data_on_uninstall" value="1"
								<?php checked( 'yes', $s['delete_data_on_uninstall'] ); ?> />
							<?php esc_html_e( 'Delete all settings and logs when the plugin is deleted', 'devopiax-update-sheet' ); ?>
						</label>
					</td>
				</tr>
			</table>

			<?php submit_button( __( 'Save Settings', 'devopiax-update-sheet' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Render the Actions tab.
	 *
	 * @return void
	 */
	protected function render_actions_tab() {
		$engine = Devopiax_Sync_Engine::instance();
		$locked = $engine->is_locked();
		$last   = Devopiax_Sync_Settings::get_last_run();
		$url    = Devopiax_Sync_Settings::get( 'csv_url' );
		?>
		<div class="devopiax-cards">
			<div class="devopiax-card">
				<h2><?php esc_html_e( 'Manual synchronisation', 'devopiax-update-sheet' ); ?></h2>
				<p class="description">
					<?php esc_html_e( 'Runs immediately in this request. Existing products are updated by ID or SKU; rows without a match are skipped and never create new products.', 'devopiax-update-sheet' ); ?>
				</p>

				<?php if ( ! $url ) : ?>
					<div class="notice notice-warning inline">
						<p>
							<?php esc_html_e( 'No CSV URL is configured yet.', 'devopiax-update-sheet' ); ?>
							<a href="<?php echo esc_url( self::page_url( 'settings' ) ); ?>"><?php esc_html_e( 'Add one in Settings.', 'devopiax-update-sheet' ); ?></a>
						</p>
					</div>
				<?php endif; ?>

				<p class="devopiax-actions-row">
					<button type="button" class="button button-primary button-hero" id="devopiax-run-sync"
						<?php disabled( ! $url ); ?>>
						<?php esc_html_e( 'Run Synchronisation Now', 'devopiax-update-sheet' ); ?>
					</button>
					<label class="devopiax-check devopiax-inline">
						<input type="checkbox" id="devopiax-dry-run" value="1" />
						<?php esc_html_e( 'Dry run (report only, no writes)', 'devopiax-update-sheet' ); ?>
					</label>
				</p>

				<div id="devopiax-run-result" class="devopiax-run-result" aria-live="polite"></div>
			</div>

			<div class="devopiax-card">
				<h2><?php esc_html_e( 'Run status', 'devopiax-update-sheet' ); ?></h2>
				<table class="widefat striped devopiax-stats">
					<tbody>
						<tr>
							<th><?php esc_html_e( 'Lock', 'devopiax-update-sheet' ); ?></th>
							<td>
								<?php if ( $locked ) : ?>
									<span class="devopiax-badge devopiax-badge--warn"><?php esc_html_e( 'Running', 'devopiax-update-sheet' ); ?></span>
									<?php
									printf(
										/* translators: %s: human readable time difference. */
										esc_html__( 'started %s ago', 'devopiax-update-sheet' ),
										esc_html( human_time_diff( $engine->lock_started_at() ) )
									);
									?>
									<a class="button button-small"
										href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=devopiax_sync_release_lock' ), 'devopiax_sync_release_lock' ) ); ?>">
										<?php esc_html_e( 'Release lock', 'devopiax-update-sheet' ); ?>
									</a>
								<?php else : ?>
									<span class="devopiax-badge devopiax-badge--ok"><?php esc_html_e( 'Idle', 'devopiax-update-sheet' ); ?></span>
								<?php endif; ?>
							</td>
						</tr>
						<tr>
							<th><?php esc_html_e( 'Last run', 'devopiax-update-sheet' ); ?></th>
							<td>
								<?php
								echo $last['timestamp']
									? esc_html( sprintf( /* translators: %s: time difference. */ __( '%s ago', 'devopiax-update-sheet' ), human_time_diff( $last['timestamp'] ) ) )
									: esc_html__( 'Never', 'devopiax-update-sheet' );
								?>
								<?php if ( $last['source'] ) : ?>
									<span class="devopiax-badge"><?php echo esc_html( $last['source'] ); ?></span>
								<?php endif; ?>
							</td>
						</tr>
						<tr>
							<th><?php esc_html_e( 'Result', 'devopiax-update-sheet' ); ?></th>
							<td>
								<?php
								printf(
									/* translators: 1: rows read, 2: updated, 3: skipped, 4: failed, 5: duration. */
									esc_html__( '%1$d rows read — %2$d updated, %3$d skipped, %4$d failed in %5$ss', 'devopiax-update-sheet' ),
									(int) $last['rows'],
									(int) $last['updated'],
									(int) $last['skipped'],
									(int) $last['failed'],
									esc_html( $last['duration'] )
								);
								?>
							</td>
						</tr>
						<tr>
							<th><?php esc_html_e( 'Next scheduled', 'devopiax-update-sheet' ); ?></th>
							<td>
								<?php
								$next = Devopiax_Sync_Cron::next_run();
								echo $next
									? esc_html( sprintf( /* translators: %s: time difference. */ __( 'in %s', 'devopiax-update-sheet' ), human_time_diff( time(), $next ) ) )
									: esc_html__( 'Cron disabled', 'devopiax-update-sheet' );
								?>
							</td>
						</tr>
						<?php if ( $last['error'] ) : ?>
							<tr>
								<th><?php esc_html_e( 'Last error', 'devopiax-update-sheet' ); ?></th>
								<td><code><?php echo esc_html( $last['error'] ); ?></code></td>
							</tr>
						<?php endif; ?>
					</tbody>
				</table>
			</div>

			<div class="devopiax-card">
				<h2><?php esc_html_e( 'Maintenance', 'devopiax-update-sheet' ); ?></h2>
				<p class="description">
					<?php
					printf(
						/* translators: %s: formatted file size. */
						esc_html__( 'The log file currently occupies %s and rotates automatically at 5 MB.', 'devopiax-update-sheet' ),
						esc_html( size_format( Devopiax_Sync_Logger::instance()->size() ) )
					);
					?>
				</p>
				<p>
					<a class="button"
						href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=devopiax_sync_clear_log' ), 'devopiax_sync_clear_log' ) ); ?>">
						<?php esc_html_e( 'Clear Log', 'devopiax-update-sheet' ); ?>
					</a>
					<a class="button" href="<?php echo esc_url( self::page_url( 'log' ) ); ?>">
						<?php esc_html_e( 'View Log', 'devopiax-update-sheet' ); ?>
					</a>
				</p>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the Log tab.
	 *
	 * @return void
	 */
	protected function render_log_tab() {
		$logger      = Devopiax_Sync_Logger::instance();
		$contents    = $logger->tail();
		$log_display = '' !== trim( $contents ) ? $contents : __( 'The log is empty.', 'devopiax-update-sheet' );
		?>
		<div class="devopiax-log-toolbar">
			<span class="devopiax-log-meta">
				<code><?php echo esc_html( $logger->get_path() ); ?></code>
				<span class="devopiax-badge"><?php echo esc_html( size_format( $logger->size() ) ); ?></span>
				<span class="description">
					<?php esc_html_e( 'Showing the last 20 KB.', 'devopiax-update-sheet' ); ?>
				</span>
			</span>
			<span>
				<button type="button" class="button" id="devopiax-refresh-log">
					<?php esc_html_e( 'Refresh', 'devopiax-update-sheet' ); ?>
				</button>
				<a class="button"
					href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=devopiax_sync_clear_log' ), 'devopiax_sync_clear_log' ) ); ?>">
					<?php esc_html_e( 'Clear Log', 'devopiax-update-sheet' ); ?>
				</a>
			</span>
		</div>

		<textarea id="devopiax-log-viewer" class="devopiax-log" readonly rows="26" spellcheck="false"
			aria-label="<?php esc_attr_e( 'Synchronisation log', 'devopiax-update-sheet' ); ?>"><?php echo esc_textarea( $log_display ); ?></textarea>
		<?php
	}

	/**
	 * Render the Support / donation tab.
	 *
	 * @return void
	 */
	protected function render_support_tab() {
		?>
		<div class="devopiax-support">
			<div class="devopiax-support__hero">
				<h2><?php esc_html_e( 'Support Devopiax Open Source', 'devopiax-update-sheet' ); ?></h2>
				<p>
					<?php esc_html_e( 'This plugin is GPL-licensed and free forever. It is maintained in the open by Devopiax. If it saves your team a morning of manual stock edits, the best thing you can do is help the project along.', 'devopiax-update-sheet' ); ?>
				</p>
				<p class="devopiax-support__buttons">
					<?php if ( '' !== DEVOPIAX_SYNC_SPONSOR_URL ) : ?>
						<a class="button button-primary button-hero" href="<?php echo esc_url( DEVOPIAX_SYNC_SPONSOR_URL ); ?>" target="_blank" rel="noopener noreferrer">
							<span class="dashicons dashicons-heart"></span> <?php esc_html_e( 'GitHub Sponsors', 'devopiax-update-sheet' ); ?>
						</a>
					<?php endif; ?>
					<?php if ( '' !== DEVOPIAX_SYNC_COFFEE_URL ) : ?>
						<a class="button button-hero" href="<?php echo esc_url( DEVOPIAX_SYNC_COFFEE_URL ); ?>" target="_blank" rel="noopener noreferrer">
							<span class="dashicons dashicons-coffee"></span> <?php esc_html_e( 'Buy Me a Coffee', 'devopiax-update-sheet' ); ?>
						</a>
					<?php endif; ?>
					<?php if ( '' !== DEVOPIAX_SYNC_DONATE_URL ) : ?>
						<a class="button button-hero" href="<?php echo esc_url( DEVOPIAX_SYNC_DONATE_URL ); ?>" target="_blank" rel="noopener noreferrer">
							<span class="dashicons dashicons-money-alt"></span> <?php esc_html_e( 'Donate directly', 'devopiax-update-sheet' ); ?>
						</a>
					<?php endif; ?>
					<a class="<?php echo devopiax_sync_has_funding() ? 'button button-hero' : 'button button-primary button-hero'; ?>"
						href="<?php echo esc_url( DEVOPIAX_SYNC_GITHUB_URL ); ?>" target="_blank" rel="noopener noreferrer">
						<span class="dashicons dashicons-star-filled"></span> <?php esc_html_e( 'Star on GitHub', 'devopiax-update-sheet' ); ?>
					</a>
				</p>
			</div>

			<div class="devopiax-cards">
				<div class="devopiax-card">
					<h3><?php esc_html_e( 'Contribute', 'devopiax-update-sheet' ); ?></h3>
					<p class="description"><?php esc_html_e( 'Pull requests are welcome — bug fixes, translations, and CSV dialect support especially.', 'devopiax-update-sheet' ); ?></p>
					<p><a class="button" href="<?php echo esc_url( DEVOPIAX_SYNC_GITHUB_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open the repository', 'devopiax-update-sheet' ); ?></a></p>
				</div>
				<div class="devopiax-card">
					<h3><?php esc_html_e( 'Report a bug', 'devopiax-update-sheet' ); ?></h3>
					<p class="description"><?php esc_html_e( 'Include the relevant portion of the log and your WooCommerce and PHP versions.', 'devopiax-update-sheet' ); ?></p>
					<p><a class="button" href="<?php echo esc_url( DEVOPIAX_SYNC_ISSUES_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Issue tracker', 'devopiax-update-sheet' ); ?></a></p>
				</div>
				<div class="devopiax-card">
					<h3><?php esc_html_e( 'Developer hooks', 'devopiax-update-sheet' ); ?></h3>
					<p class="description"><?php esc_html_e( 'Actions and filters for altering row data, resolution and post-save behaviour are documented in the README.', 'devopiax-update-sheet' ); ?></p>
					<p><a class="button" href="<?php echo esc_url( DEVOPIAX_SYNC_DOCS_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Documentation', 'devopiax-update-sheet' ); ?></a></p>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the page footer.
	 *
	 * @return void
	 */
	protected function render_footer() {
		?>
		<footer class="devopiax-footer">
			<span>
				<?php
				printf(
					/* translators: %s: plugin version. */
					esc_html__( 'Devopiax Update Sheet for WooCommerce v%s — GPL-2.0+', 'devopiax-update-sheet' ),
					esc_html( DEVOPIAX_SYNC_VERSION )
				);
				?>
			</span>
			<span>
				<?php if ( '' !== DEVOPIAX_SYNC_SPONSOR_URL ) : ?>
					<a href="<?php echo esc_url( DEVOPIAX_SYNC_SPONSOR_URL ); ?>" target="_blank" rel="noopener noreferrer">
						<?php esc_html_e( 'Sponsor this project', 'devopiax-update-sheet' ); ?>
					</a>
				<?php else : ?>
					<a href="<?php echo esc_url( DEVOPIAX_SYNC_GITHUB_URL ); ?>" target="_blank" rel="noopener noreferrer">
						<?php esc_html_e( 'View on GitHub', 'devopiax-update-sheet' ); ?>
					</a>
				<?php endif; ?>
			</span>
		</footer>
		<?php
	}

	/*
	|----------------------------------------------------------------------
	| POST handlers
	|----------------------------------------------------------------------
	*/

	/**
	 * Guard: capability + nonce, or die.
	 *
	 * @param string $action Nonce action.
	 *
	 * @return void
	 */
	protected function authorize( $action ) {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'devopiax-update-sheet' ), 403 );
		}

		check_admin_referer( $action );
	}

	/**
	 * Persist the settings form.
	 *
	 * @return void
	 */
	public function handle_save_settings() {
		$this->authorize( 'devopiax_sync_save_settings' );

		$raw = array();

		// Read the plugin's own fields only, never the whole request.
		foreach ( array_keys( Devopiax_Sync_Settings::defaults() ) as $key ) {
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
			if ( isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ) {
				// Each field has its own rules: a generic sanitiser would break URLs with encoded characters and a tab delimiter.
				$raw[ $key ] = wp_unslash( $_POST[ $key ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised per field in Devopiax_Sync_Settings::sanitize().
			}
			// phpcs:enable
		}

		// Unchecked checkboxes are absent from the request; force them to 'no'.
		foreach ( array( 'update_name', 'update_description', 'update_prices', 'update_stock', 'update_status', 'bump_timestamps', 'skip_unchanged', 'delete_data_on_uninstall' ) as $toggle ) {
			$raw[ $toggle ] = isset( $raw[ $toggle ] ) ? '1' : '0';
		}

		$before = (int) Devopiax_Sync_Settings::get( 'interval_minutes' );
		Devopiax_Sync_Settings::save( $raw );
		$after = (int) Devopiax_Sync_Settings::get( 'interval_minutes' );

		if ( $before !== $after ) {
			Devopiax_Sync_Cron::reschedule();
			Devopiax_Sync_Logger::instance()->info( sprintf( 'Cron interval changed: %1$d → %2$d minutes.', $before, $after ) );
		}

		$this->redirect_with_notice( 'settings', 'saved' );
	}

	/**
	 * Truncate the log file.
	 *
	 * @return void
	 */
	public function handle_clear_log() {
		$this->authorize( 'devopiax_sync_clear_log' );

		$ok = Devopiax_Sync_Logger::instance()->clear();

		$this->redirect_with_notice( 'log', $ok ? 'log-cleared' : 'log-error' );
	}

	/**
	 * Release a stuck lock.
	 *
	 * @return void
	 */
	public function handle_release_lock() {
		$this->authorize( 'devopiax_sync_release_lock' );

		Devopiax_Sync_Engine::instance()->release_lock();
		Devopiax_Sync_Logger::instance()->info( 'Lock manually released from the admin screen.' );

		$this->redirect_with_notice( 'actions', 'lock-released' );
	}

	/**
	 * Generate a fresh REST token.
	 *
	 * @return void
	 */
	public function handle_regenerate_token() {
		$this->authorize( 'devopiax_sync_regenerate_token' );

		Devopiax_Sync_Settings::save( array( 'rest_token' => Devopiax_Sync_Settings::generate_token() ) );
		Devopiax_Sync_Logger::instance()->info( 'REST token regenerated.' );

		$this->redirect_with_notice( 'settings', 'token-regenerated' );
	}

	/**
	 * Redirect back to the admin page carrying a notice code.
	 *
	 * @param string $tab    Target tab.
	 * @param string $notice Notice code.
	 *
	 * @return void
	 */
	protected function redirect_with_notice( $tab, $notice ) {
		wp_safe_redirect( add_query_arg( 'devopiax_notice', $notice, self::page_url( $tab ) ) );
		exit;
	}

	/**
	 * Render queued admin notices.
	 *
	 * @return void
	 */
	public function render_notices() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display flag.
		if ( ! isset( $_GET['devopiax_notice'] ) || ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$code = sanitize_key( wp_unslash( $_GET['devopiax_notice'] ) );

		$messages = array(
			'saved'             => array( 'success', __( 'Settings saved.', 'devopiax-update-sheet' ) ),
			'log-cleared'       => array( 'success', __( 'Log cleared.', 'devopiax-update-sheet' ) ),
			'log-error'         => array( 'error', __( 'The log file could not be cleared. Check filesystem permissions.', 'devopiax-update-sheet' ) ),
			'lock-released'     => array( 'success', __( 'Synchronisation lock released.', 'devopiax-update-sheet' ) ),
			'token-regenerated' => array( 'success', __( 'A new REST token has been generated. Update any external scheduler that calls the webhook.', 'devopiax-update-sheet' ) ),
		);

		if ( ! isset( $messages[ $code ] ) ) {
			return;
		}

		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $messages[ $code ][0] ),
			esc_html( $messages[ $code ][1] )
		);
	}

	/*
	|----------------------------------------------------------------------
	| AJAX
	|----------------------------------------------------------------------
	*/

	/**
	 * AJAX: run a synchronisation.
	 *
	 * @return void
	 */
	public function ajax_run() {
		check_ajax_referer( 'devopiax_sync_ajax', 'nonce' );

		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'devopiax-update-sheet' ) ), 403 );
		}

		$dry_run = isset( $_POST['dry_run'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['dry_run'] ) );

		$result = Devopiax_Sync_Engine::instance()->run(
			array(
				'source'  => 'admin',
				'dry_run' => $dry_run,
			)
		);

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success(
			array(
				'stats'   => $result,
				'message' => sprintf(
					/* translators: 1: rows, 2: updated, 3: skipped, 4: failed, 5: duration. */
					__( '%1$d rows read — %2$d updated, %3$d skipped, %4$d failed in %5$ss.', 'devopiax-update-sheet' ),
					(int) $result['rows'],
					(int) $result['updated'],
					(int) $result['skipped'],
					(int) $result['failed'],
					$result['duration']
				),
			)
		);
	}

	/**
	 * AJAX: return the tail of the log.
	 *
	 * @return void
	 */
	public function ajax_log() {
		check_ajax_referer( 'devopiax_sync_ajax', 'nonce' );

		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'devopiax-update-sheet' ) ), 403 );
		}

		$logger   = Devopiax_Sync_Logger::instance();
		$contents = $logger->tail();

		wp_send_json_success(
			array(
				'log'  => '' !== trim( $contents ) ? $contents : __( 'The log is empty.', 'devopiax-update-sheet' ),
				'size' => size_format( $logger->size() ),
			)
		);
	}

	/*
	|----------------------------------------------------------------------
	| Plugins table integration
	|----------------------------------------------------------------------
	*/

	/**
	 * Add action links to the plugin row.
	 *
	 * @param array $links Existing links.
	 *
	 * @return array
	 */
	public function plugin_action_links( $links ) {
		$custom = array(
			'settings' => sprintf(
				'<a href="%1$s">%2$s</a>',
				esc_url( self::page_url( 'settings' ) ),
				esc_html__( 'Settings', 'devopiax-update-sheet' )
			),
			'github'   => sprintf(
				'<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
				esc_url( DEVOPIAX_SYNC_GITHUB_URL ),
				esc_html__( 'GitHub', 'devopiax-update-sheet' )
			),
		);

		$donate_url = DEVOPIAX_SYNC_SPONSOR_URL;
		if ( '' === $donate_url ) {
			$donate_url = DEVOPIAX_SYNC_COFFEE_URL;
		}
		if ( '' === $donate_url ) {
			$donate_url = DEVOPIAX_SYNC_DONATE_URL;
		}

		if ( '' !== $donate_url ) {
			$custom['donate'] = sprintf(
				'<a href="%1$s" target="_blank" rel="noopener noreferrer" style="color:#d63638;font-weight:600;">%2$s</a>',
				esc_url( $donate_url ),
				esc_html__( 'Donate', 'devopiax-update-sheet' )
			);
		}

		return array_merge( $custom, (array) $links );
	}

	/**
	 * Add meta links beneath the plugin description.
	 *
	 * @param array  $links Existing meta links.
	 * @param string $file  Plugin file being rendered.
	 *
	 * @return array
	 */
	public function plugin_row_meta( $links, $file ) {
		if ( DEVOPIAX_SYNC_BASENAME !== $file ) {
			return $links;
		}

		$links[] = sprintf(
			'<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
			esc_url( DEVOPIAX_SYNC_DOCS_URL ),
			esc_html__( 'Documentation', 'devopiax-update-sheet' )
		);

		$links[] = sprintf(
			'<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
			esc_url( DEVOPIAX_SYNC_ISSUES_URL ),
			esc_html__( 'Issue tracker', 'devopiax-update-sheet' )
		);

		return $links;
	}
}
