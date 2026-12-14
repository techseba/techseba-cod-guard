<?php
/**
 * Settings page for Techseba COD Guard for WooCommerce.
 *
 * @package Techseba_COD_Guard
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers the settings page under the WooCommerce menu and sanitizes
 * every saved value. Saving is protected by the Settings API nonce and
 * the manage_woocommerce capability.
 */
final class Techseba_COD_Guard_Settings {

	/**
	 * Singleton instance.
	 *
	 * @var Techseba_COD_Guard_Settings|null
	 */
	private static $instance = null;

	/**
	 * Hook suffix of the settings page, used to load the admin CSS on
	 * this screen only.
	 *
	 * @var string
	 */
	private $page_hook = '';

	/**
	 * Get the singleton instance.
	 *
	 * @return Techseba_COD_Guard_Settings
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Register hooks.
	 */
	private function __construct() {
		add_action( 'admin_menu', array( $this, 'add_settings_page' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_settings_assets' ) );
		add_filter( 'option_page_capability_techseba_cod_guard', array( $this, 'settings_capability' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( TECHSEBA_COD_GUARD_FILE ), array( $this, 'add_settings_link' ) );
	}

	/**
	 * Capability required to view and save settings.
	 *
	 * @return string
	 */
	public function settings_capability() {
		return 'manage_woocommerce';
	}

	/**
	 * Add the settings page under the WooCommerce menu.
	 */
	public function add_settings_page() {
		$this->page_hook = add_submenu_page(
			'woocommerce',
			__( 'COD Guard Settings', 'techseba-cod-guard-for-woocommerce' ),
			__( 'COD Guard', 'techseba-cod-guard-for-woocommerce' ),
			'manage_woocommerce',
			'techseba-cod-guard',
			array( $this, 'render_settings_page' )
		);
	}

	/**
	 * Load the admin stylesheet on the COD Guard settings page only.
	 * (The same stylesheet is loaded separately on the order list
	 * screens for the risk badges.)
	 *
	 * @param string $hook_suffix Current admin page hook.
	 */
	public function enqueue_settings_assets( $hook_suffix ) {
		if ( '' === $this->page_hook || $hook_suffix !== $this->page_hook ) {
			return;
		}

		wp_enqueue_style(
			'techseba-cod-guard-admin',
			TECHSEBA_COD_GUARD_URL . 'assets/css/admin.css',
			array(),
			TECHSEBA_COD_GUARD_VERSION
		);
	}

	/**
	 * Register the single settings option with its sanitizer.
	 */
	public function register_settings() {
		register_setting(
			'techseba_cod_guard',
			'techseba_cod_guard_settings',
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_settings' ),
				'default'           => array(),
			)
		);
	}

	/**
	 * Sanitize submitted settings.
	 *
	 * @param mixed $input Raw submitted values.
	 * @return array<string,string|int>
	 */
	public function sanitize_settings( $input ) {
		$input = is_array( $input ) ? $input : array();

		$duplicate_action = isset( $input['duplicate_action'] ) ? sanitize_key( $input['duplicate_action'] ) : 'flag';
		if ( ! in_array( $duplicate_action, array( 'flag', 'block' ), true ) ) {
			$duplicate_action = 'flag';
		}

		$window = isset( $input['duplicate_window_hours'] ) ? absint( $input['duplicate_window_hours'] ) : 24;
		$window = min( 720, max( 1, $window ) );

		// Normalize each blocklist line so matching at checkout is exact.
		$blocklist_lines = array();
		if ( isset( $input['blocklist'] ) ) {
			$raw_lines = preg_split( '/\r\n|\r|\n/', sanitize_textarea_field( wp_unslash( $input['blocklist'] ) ) );
			foreach ( $raw_lines as $line ) {
				$normalized = Techseba_COD_Guard::normalize_phone( trim( $line ) );
				if ( '' !== $normalized ) {
					$blocklist_lines[] = $normalized;
				}
			}
		}

		return array(
			'enable_phone_validation' => ! empty( $input['enable_phone_validation'] ) ? 'yes' : 'no',
			'enable_duplicate_check'  => ! empty( $input['enable_duplicate_check'] ) ? 'yes' : 'no',
			'duplicate_action'        => $duplicate_action,
			'duplicate_window_hours'  => $window,
			'enable_blocklist'        => ! empty( $input['enable_blocklist'] ) ? 'yes' : 'no',
			'blocklist'               => implode( "\n", array_unique( $blocklist_lines ) ),
			'enable_risk_note'        => ! empty( $input['enable_risk_note'] ) ? 'yes' : 'no',
		);
	}

	/**
	 * Add a Settings link on the Plugins screen.
	 *
	 * @param string[] $links Existing action links.
	 * @return string[]
	 */
	public function add_settings_link( $links ) {
		$url   = admin_url( 'admin.php?page=techseba-cod-guard' );
		$links = array_merge(
			array(
				'settings' => '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'techseba-cod-guard-for-woocommerce' ) . '</a>',
			),
			$links
		);
		return $links;
	}

	/**
	 * Today's order summary for the dashboard cards.
	 *
	 * Read-only and HPOS compatible: everything goes through
	 * wc_get_orders() and the order meta this plugin already saves.
	 * Orders blocked at checkout never become orders, so they cannot
	 * be counted here — only orders that were placed and then flagged
	 * or rated high risk.
	 *
	 * @return array{orders:int|null,flagged:int|null,high_risk:int|null}
	 *               Null values mean the count could not be loaded.
	 */
	private function get_today_stats() {
		$stats = array(
			'orders'    => null,
			'flagged'   => null,
			'high_risk' => null,
		);

		if ( ! function_exists( 'wc_get_orders' ) || ! function_exists( 'wc_get_order_statuses' ) ) {
			return $stats;
		}

		try {
			$today_start = new DateTimeImmutable( 'today', wp_timezone() );

			$statuses = array_diff(
				array_keys( wc_get_order_statuses() ),
				array( 'checkout-draft', 'trash' )
			);

			$base_args = array(
				'limit'        => -1,
				'return'       => 'ids',
				'status'       => array_values( $statuses ),
				'date_created' => '>=' . $today_start->format( 'Y-m-d H:i:s' ),
			);

			$stats['orders'] = count( wc_get_orders( $base_args ) );

			$stats['flagged'] = count(
				wc_get_orders(
					array_merge(
						$base_args,
						array(
							'meta_key'   => Techseba_COD_Guard::META_FLAGGED, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Counts today's flagged orders only; date-limited.
							'meta_value' => 'yes', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
						)
					)
				)
			);

			$stats['high_risk'] = count(
				wc_get_orders(
					array_merge(
						$base_args,
						array(
							'meta_key'   => Techseba_COD_Guard::META_RISK, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Counts today's high-risk orders only; date-limited.
							'meta_value' => 'high', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
						)
					)
				)
			);
		} catch ( Throwable $e ) {
			// Never let a stats query break the settings page.
			return array(
				'orders'    => null,
				'flagged'   => null,
				'high_risk' => null,
			);
		}

		return $stats;
	}

	/**
	 * Print a toggle switch for one yes/no setting. The submitted
	 * name/value are exactly the same as the old checkbox.
	 *
	 * @param string $key      Settings key.
	 * @param array  $settings Current settings.
	 * @param string $label    Accessible label for the switch.
	 */
	private function render_toggle( $key, $settings, $label ) {
		?>
		<label class="tcg-switch">
			<input
				type="checkbox"
				name="techseba_cod_guard_settings[<?php echo esc_attr( $key ); ?>]"
				value="yes"
				aria-label="<?php echo esc_attr( $label ); ?>"
				<?php checked( $settings[ $key ], 'yes' ); ?>
			/>
			<span class="tcg-switch__track" aria-hidden="true"><span class="tcg-switch__thumb"></span></span>
		</label>
		<?php
	}

	/**
	 * Print the On/Off status badge for a card. CSS shows the matching
	 * badge from the toggle state, so it updates as soon as the switch
	 * is flipped, before saving.
	 */
	private function render_status_badge() {
		?>
		<span class="tcg-status tcg-status--on"><?php esc_html_e( 'On', 'techseba-cod-guard-for-woocommerce' ); ?></span>
		<span class="tcg-status tcg-status--off"><?php esc_html_e( 'Off', 'techseba-cod-guard-for-woocommerce' ); ?></span>
		<?php
	}

	/**
	 * Format a stat value, or an em dash when it could not be loaded.
	 *
	 * @param int|null $value Stat value.
	 * @return string
	 */
	private function format_stat( $value ) {
		return null === $value ? '—' : number_format_i18n( $value );
	}

	/**
	 * Render the settings page.
	 */
	public function render_settings_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'techseba-cod-guard-for-woocommerce' ) );
		}

		$settings = Techseba_COD_Guard::get_settings();
		$stats    = $this->get_today_stats();

		$enabled_count = 0;
		foreach ( array( 'enable_phone_validation', 'enable_duplicate_check', 'enable_blocklist', 'enable_risk_note' ) as $toggle_key ) {
			if ( 'yes' === $settings[ $toggle_key ] ) {
				++$enabled_count;
			}
		}

		$blocklist_count = 0;
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $settings['blocklist'] ) as $line ) {
			if ( '' !== trim( $line ) ) {
				++$blocklist_count;
			}
		}
		?>
		<div class="wrap tcg-wrap">
			<header class="tcg-header">
				<div class="tcg-header__main">
					<h1 class="tcg-header__title">
						<span class="dashicons dashicons-shield tcg-header__icon" aria-hidden="true"></span>
						<?php esc_html_e( 'Techseba COD Guard', 'techseba-cod-guard-for-woocommerce' ); ?>
					</h1>
					<p class="tcg-header__tagline">
						<?php esc_html_e( 'Techseba · Your trusted tech partner', 'techseba-cod-guard-for-woocommerce' ); ?>
					</p>
					<p class="tcg-header__intro">
						<?php esc_html_e( 'Protect your store from fake cash-on-delivery orders. All checks run on your own site against your own orders — no data is sent anywhere.', 'techseba-cod-guard-for-woocommerce' ); ?>
					</p>
				</div>
				<div class="tcg-header__meta">
					<span class="tcg-pill tcg-pill--version">
						<?php
						printf(
							/* translators: %s: plugin version number. */
							esc_html__( 'Version %s', 'techseba-cod-guard-for-woocommerce' ),
							esc_html( TECHSEBA_COD_GUARD_VERSION )
						);
						?>
					</span>
					<span class="tcg-pill tcg-pill--active">
						<span class="tcg-pill__dot" aria-hidden="true"></span>
						<?php
						printf(
							/* translators: %d: number of enabled protections, out of 4. */
							esc_html__( 'Active · %d of 4 protections on', 'techseba-cod-guard-for-woocommerce' ),
							(int) $enabled_count
						);
						?>
					</span>
				</div>
			</header>

			<?php settings_errors(); ?>

			<section class="tcg-stats" aria-label="<?php esc_attr_e( 'Today at a glance', 'techseba-cod-guard-for-woocommerce' ); ?>">
				<div class="tcg-stat">
					<span class="dashicons dashicons-cart tcg-stat__icon" aria-hidden="true"></span>
					<span class="tcg-stat__value"><?php echo esc_html( $this->format_stat( $stats['orders'] ) ); ?></span>
					<span class="tcg-stat__label"><?php esc_html_e( 'Orders today', 'techseba-cod-guard-for-woocommerce' ); ?></span>
				</div>
				<div class="tcg-stat tcg-stat--flagged">
					<span class="dashicons dashicons-flag tcg-stat__icon" aria-hidden="true"></span>
					<span class="tcg-stat__value"><?php echo esc_html( $this->format_stat( $stats['flagged'] ) ); ?></span>
					<span class="tcg-stat__label"><?php esc_html_e( 'Flagged as possible duplicates today', 'techseba-cod-guard-for-woocommerce' ); ?></span>
				</div>
				<div class="tcg-stat tcg-stat--risk">
					<span class="dashicons dashicons-warning tcg-stat__icon" aria-hidden="true"></span>
					<span class="tcg-stat__value"><?php echo esc_html( $this->format_stat( $stats['high_risk'] ) ); ?></span>
					<span class="tcg-stat__label"><?php esc_html_e( 'High-risk orders today', 'techseba-cod-guard-for-woocommerce' ); ?></span>
				</div>
				<div class="tcg-stat">
					<span class="dashicons dashicons-dismiss tcg-stat__icon" aria-hidden="true"></span>
					<span class="tcg-stat__value"><?php echo esc_html( number_format_i18n( $blocklist_count ) ); ?></span>
					<span class="tcg-stat__label"><?php esc_html_e( 'Numbers on the blocklist', 'techseba-cod-guard-for-woocommerce' ); ?></span>
				</div>
			</section>
			<p class="tcg-stats__note">
				<?php esc_html_e( 'Counts cover orders placed today (store timezone). Orders refused at checkout never become orders, so blocked attempts are not counted here.', 'techseba-cod-guard-for-woocommerce' ); ?>
			</p>

			<form method="post" action="options.php" class="tcg-form">
				<?php settings_fields( 'techseba_cod_guard' ); ?>

				<section class="tcg-card">
					<div class="tcg-card__head">
						<span class="dashicons dashicons-phone tcg-card__icon" aria-hidden="true"></span>
						<div class="tcg-card__heading">
							<h2><?php esc_html_e( 'Phone validation', 'techseba-cod-guard-for-woocommerce' ); ?></h2>
							<p><?php esc_html_e( 'Require a valid Bangladeshi mobile number at checkout (11 digits starting with 01). Bengali digits are accepted and converted automatically.', 'techseba-cod-guard-for-woocommerce' ); ?></p>
						</div>
						<?php $this->render_status_badge(); ?>
						<?php $this->render_toggle( 'enable_phone_validation', $settings, __( 'Phone validation', 'techseba-cod-guard-for-woocommerce' ) ); ?>
					</div>
				</section>

				<section class="tcg-card">
					<div class="tcg-card__head">
						<span class="dashicons dashicons-update tcg-card__icon" aria-hidden="true"></span>
						<div class="tcg-card__heading">
							<h2><?php esc_html_e( 'Duplicate orders', 'techseba-cod-guard-for-woocommerce' ); ?></h2>
							<p><?php esc_html_e( 'Detect repeat orders from the same phone number within the window below.', 'techseba-cod-guard-for-woocommerce' ); ?></p>
						</div>
						<?php $this->render_status_badge(); ?>
						<?php $this->render_toggle( 'enable_duplicate_check', $settings, __( 'Duplicate orders', 'techseba-cod-guard-for-woocommerce' ) ); ?>
					</div>
					<div class="tcg-card__body tcg-fields">
						<div class="tcg-field">
							<label for="tcg-duplicate-action"><?php esc_html_e( 'When a duplicate is detected:', 'techseba-cod-guard-for-woocommerce' ); ?></label>
							<select id="tcg-duplicate-action" name="techseba_cod_guard_settings[duplicate_action]" class="tcg-input">
								<option value="flag" <?php selected( $settings['duplicate_action'], 'flag' ); ?>>
									<?php esc_html_e( 'Allow the order but flag it for review', 'techseba-cod-guard-for-woocommerce' ); ?>
								</option>
								<option value="block" <?php selected( $settings['duplicate_action'], 'block' ); ?>>
									<?php esc_html_e( 'Block the order at checkout', 'techseba-cod-guard-for-woocommerce' ); ?>
								</option>
							</select>
						</div>
						<div class="tcg-field tcg-field--narrow">
							<label for="tcg-duplicate-window"><?php esc_html_e( 'Duplicate window (hours):', 'techseba-cod-guard-for-woocommerce' ); ?></label>
							<input id="tcg-duplicate-window" type="number" min="1" max="720" step="1" name="techseba_cod_guard_settings[duplicate_window_hours]" value="<?php echo esc_attr( $settings['duplicate_window_hours'] ); ?>" class="tcg-input" />
						</div>
					</div>
				</section>

				<section class="tcg-card">
					<div class="tcg-card__head">
						<span class="dashicons dashicons-dismiss tcg-card__icon" aria-hidden="true"></span>
						<div class="tcg-card__heading">
							<h2><?php esc_html_e( 'Phone blocklist', 'techseba-cod-guard-for-woocommerce' ); ?></h2>
							<p><?php esc_html_e( 'Block orders from the phone numbers listed below.', 'techseba-cod-guard-for-woocommerce' ); ?></p>
						</div>
						<?php $this->render_status_badge(); ?>
						<?php $this->render_toggle( 'enable_blocklist', $settings, __( 'Phone blocklist', 'techseba-cod-guard-for-woocommerce' ) ); ?>
					</div>
					<div class="tcg-card__body">
						<label class="screen-reader-text" for="tcg-blocklist"><?php esc_html_e( 'Blocked phone numbers, one per line', 'techseba-cod-guard-for-woocommerce' ); ?></label>
						<textarea id="tcg-blocklist" name="techseba_cod_guard_settings[blocklist]" rows="6" class="tcg-input tcg-textarea" placeholder="01712345678"><?php echo esc_textarea( $settings['blocklist'] ); ?></textarea>
						<p class="tcg-help">
							<?php esc_html_e( 'One number per line. Any format works (017..., +88017..., Bengali digits) — numbers are normalized when saved.', 'techseba-cod-guard-for-woocommerce' ); ?>
						</p>
					</div>
				</section>

				<section class="tcg-card">
					<div class="tcg-card__head">
						<span class="dashicons dashicons-list-view tcg-card__icon" aria-hidden="true"></span>
						<div class="tcg-card__heading">
							<h2><?php esc_html_e( 'Order risk note', 'techseba-cod-guard-for-woocommerce' ); ?></h2>
							<p><?php esc_html_e( 'Add a note to each new order showing how many previous orders this phone number has and how many were cancelled or failed. A risk badge is shown in the order list either way.', 'techseba-cod-guard-for-woocommerce' ); ?></p>
						</div>
						<?php $this->render_status_badge(); ?>
						<?php $this->render_toggle( 'enable_risk_note', $settings, __( 'Order risk note', 'techseba-cod-guard-for-woocommerce' ) ); ?>
					</div>
				</section>

				<div class="tcg-actions">
					<?php submit_button( __( 'Save settings', 'techseba-cod-guard-for-woocommerce' ), 'primary tcg-save-btn', 'submit', false ); ?>
					<span class="tcg-actions__hint"><?php esc_html_e( 'Changes apply to new checkouts as soon as you save.', 'techseba-cod-guard-for-woocommerce' ); ?></span>
				</div>
			</form>

			<footer class="tcg-footer">
				<?php esc_html_e( 'Techseba · Your trusted tech partner', 'techseba-cod-guard-for-woocommerce' ); ?>
			</footer>
		</div>
		<?php
	}
}
