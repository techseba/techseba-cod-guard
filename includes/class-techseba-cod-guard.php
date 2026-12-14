<?php
/**
 * Core logic for Techseba COD Guard for WooCommerce.
 *
 * @package Techseba_COD_Guard
 */

defined( 'ABSPATH' ) || exit;

/**
 * Validates Bangladeshi mobile numbers at checkout (classic + block),
 * detects duplicate orders from the same phone number, enforces a phone
 * blocklist, and records a risk note on each new order.
 *
 * No data ever leaves the site: every check runs against the store's own
 * orders and settings.
 */
final class Techseba_COD_Guard {

	/**
	 * Singleton instance.
	 *
	 * @var Techseba_COD_Guard|null
	 */
	private static $instance = null;

	/**
	 * Order meta key holding the normalized billing phone number.
	 */
	const META_PHONE = '_techseba_cod_guard_phone';

	/**
	 * Order meta key holding the risk level (low|medium|high).
	 */
	const META_RISK = '_techseba_cod_guard_risk';

	/**
	 * Order meta key set to "yes" when the order was flagged as a
	 * possible duplicate.
	 */
	const META_FLAGGED = '_techseba_cod_guard_flagged';

	/**
	 * Get the singleton instance.
	 *
	 * @return Techseba_COD_Guard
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
		// Classic (shortcode) checkout.
		add_filter( 'woocommerce_checkout_posted_data', array( $this, 'normalize_posted_phone' ) );
		add_action( 'woocommerce_checkout_process', array( $this, 'validate_classic_checkout' ) );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'handle_order_created' ), 10, 1 );

		// Block checkout (Store API).
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'validate_store_api_checkout' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'handle_store_api_order_created' ), 10, 1 );

		// Admin order list risk badge (HPOS screen + legacy posts screen).
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( $this, 'add_risk_column' ) );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( $this, 'render_risk_column' ), 10, 2 );
		add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_risk_column' ) );
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'render_risk_column_legacy' ), 10, 2 );

		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
	}

	/**
	 * Plugin settings with defaults applied.
	 *
	 * @return array<string,string|int>
	 */
	public static function get_settings() {
		$defaults = array(
			'enable_phone_validation' => 'yes',
			'enable_duplicate_check'  => 'yes',
			'duplicate_action'        => 'flag', // flag|block
			'duplicate_window_hours'  => 24,
			'enable_blocklist'        => 'yes',
			'blocklist'               => '',
			'enable_risk_note'        => 'yes',
		);

		$saved = get_option( 'techseba_cod_guard_settings', array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}

		return array_merge( $defaults, $saved );
	}

	/**
	 * Normalize a phone number to the local Bangladeshi format
	 * (01XXXXXXXXX). Bengali digits (০-৯) are converted, spaces, dashes
	 * and brackets are removed, and +880 / 880 country prefixes are
	 * converted to the local 0 prefix.
	 *
	 * @param string $phone Raw phone number as entered by the customer.
	 * @return string Normalized number, or the digit-only input when it
	 *                does not look like a Bangladeshi number.
	 */
	public static function normalize_phone( $phone ) {
		$phone = (string) $phone;

		$bengali_digits = array( '০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯' );
		$english_digits = array( '0', '1', '2', '3', '4', '5', '6', '7', '8', '9' );
		$phone          = str_replace( $bengali_digits, $english_digits, $phone );

		// Keep digits and a leading plus sign only.
		$phone = preg_replace( '/[^\d+]/', '', $phone );
		$phone = ltrim( $phone, '+' );

		if ( 0 === strpos( $phone, '880' ) && 13 === strlen( $phone ) ) {
			$phone = '0' . substr( $phone, 3 );
		}

		return $phone;
	}

	/**
	 * Whether a normalized number is a valid Bangladeshi mobile number:
	 * 11 digits, starting with 01, third digit 3-9 (operator codes).
	 *
	 * @param string $normalized_phone Normalized phone number.
	 * @return bool
	 */
	public static function is_valid_bd_mobile( $normalized_phone ) {
		return 1 === preg_match( '/^01[3-9]\d{8}$/', (string) $normalized_phone );
	}

	/**
	 * Parsed blocklist as normalized numbers.
	 *
	 * @param array $settings Plugin settings.
	 * @return string[]
	 */
	private function get_blocklist( $settings ) {
		$numbers = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $settings['blocklist'] ) as $line ) {
			$normalized = self::normalize_phone( trim( $line ) );
			if ( '' !== $normalized ) {
				$numbers[] = $normalized;
			}
		}
		return array_unique( $numbers );
	}

	/**
	 * Find previous orders placed with the same phone number.
	 *
	 * Matches both the normalized phone meta saved by this plugin and,
	 * for orders placed before the plugin was installed, the raw
	 * billing phone values in common formats.
	 *
	 * @param string $normalized_phone Normalized phone number.
	 * @param int    $exclude_order_id Order ID to exclude (the current order).
	 * @param int    $since_timestamp  Only orders created at/after this
	 *                                 timestamp; 0 for all time.
	 * @return WC_Order[]
	 */
	private function find_orders_by_phone( $normalized_phone, $exclude_order_id = 0, $since_timestamp = 0 ) {
		$base_args = array(
			'limit'   => 100,
			'orderby' => 'date',
			'order'   => 'DESC',
			'status'  => array_keys( wc_get_order_statuses() ),
			'return'  => 'objects',
		);

		if ( $exclude_order_id > 0 ) {
			$base_args['exclude'] = array( $exclude_order_id );
		}

		if ( $since_timestamp > 0 ) {
			$base_args['date_created'] = '>=' . wp_date( 'Y-m-d H:i:s', $since_timestamp );
		}

		$orders = array();

		// Orders saved by this plugin carry the normalized number in meta.
		$by_meta = wc_get_orders(
			array_merge(
				$base_args,
				array(
					'meta_key'   => self::META_PHONE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Needed to match orders by phone; result set is limited.
					'meta_value' => $normalized_phone, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				)
			)
		);
		foreach ( $by_meta as $order ) {
			$orders[ $order->get_id() ] = $order;
		}

		// Older orders: match the billing phone in its common formats.
		$variants = array(
			$normalized_phone,
			'+880' . substr( $normalized_phone, 1 ),
			'880' . substr( $normalized_phone, 1 ),
		);
		foreach ( $variants as $variant ) {
			$by_billing = wc_get_orders(
				array_merge(
					$base_args,
					array( 'billing_phone' => $variant )
				)
			);
			foreach ( $by_billing as $order ) {
				$orders[ $order->get_id() ] = $order;
			}
		}

		return array_values( $orders );
	}

	/**
	 * Run all checkout checks for a phone number.
	 *
	 * @param string $raw_phone        Phone number as entered.
	 * @param int    $exclude_order_id Current order ID (block checkout).
	 * @return array{normalized:string,error:string,duplicate_orders:WC_Order[]}
	 *               error is empty when the order may proceed.
	 */
	private function check_phone( $raw_phone, $exclude_order_id = 0 ) {
		$settings   = self::get_settings();
		$normalized = self::normalize_phone( $raw_phone );
		$result     = array(
			'normalized'       => $normalized,
			'error'            => '',
			'duplicate_orders' => array(),
		);

		if ( 'yes' === $settings['enable_phone_validation'] && ! self::is_valid_bd_mobile( $normalized ) ) {
			$result['error'] = __( 'Please enter a valid Bangladeshi mobile number (11 digits starting with 01, for example 01712345678).', 'techseba-cod-guard-for-woocommerce' );
			return $result;
		}

		if ( 'yes' === $settings['enable_blocklist'] && in_array( $normalized, $this->get_blocklist( $settings ), true ) ) {
			$result['error'] = __( 'We are unable to accept an order with this phone number. Please contact the store if you believe this is a mistake.', 'techseba-cod-guard-for-woocommerce' );
			return $result;
		}

		if ( 'yes' === $settings['enable_duplicate_check'] && self::is_valid_bd_mobile( $normalized ) ) {
			$window_hours = max( 1, (int) $settings['duplicate_window_hours'] );
			$since        = time() - ( $window_hours * HOUR_IN_SECONDS );
			$previous     = $this->find_orders_by_phone( $normalized, $exclude_order_id, $since );

			// Cancelled/failed orders do not count as duplicates.
			$previous = array_filter(
				$previous,
				static function ( $order ) {
					return ! $order->has_status( array( 'cancelled', 'failed', 'trash', 'checkout-draft' ) );
				}
			);

			$result['duplicate_orders'] = array_values( $previous );

			if ( ! empty( $previous ) && 'block' === $settings['duplicate_action'] ) {
				$result['error'] = sprintf(
					/* translators: %d: number of hours in the duplicate window. */
					__( 'An order with this phone number was already placed within the last %d hours. Please wait or contact the store to confirm your previous order.', 'techseba-cod-guard-for-woocommerce' ),
					$window_hours
				);
			}
		}

		return $result;
	}

	/**
	 * Classic checkout: store the normalized number on the order.
	 *
	 * @param array $data Posted checkout data.
	 * @return array
	 */
	public function normalize_posted_phone( $data ) {
		if ( ! empty( $data['billing_phone'] ) ) {
			$data['billing_phone'] = self::normalize_phone( $data['billing_phone'] );
		}
		return $data;
	}

	/**
	 * Classic checkout validation. WooCommerce verifies the checkout
	 * nonce before this hook runs.
	 */
	public function validate_classic_checkout() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout nonce before woocommerce_checkout_process.
		$raw_phone = isset( $_POST['billing_phone'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_phone'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		$check = $this->check_phone( $raw_phone );
		if ( '' !== $check['error'] ) {
			wc_add_notice( $check['error'], 'error' );
		}
	}

	/**
	 * Block checkout validation via the Store API. Throwing a
	 * RouteException stops the checkout and shows the message to the
	 * customer.
	 *
	 * @param WC_Order        $order   Order being created/updated.
	 * @param WP_REST_Request $request Store API request.
	 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException When a check fails.
	 */
	public function validate_store_api_checkout( $order, $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Signature fixed by WooCommerce.
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$check = $this->check_phone( $order->get_billing_phone(), $order->get_id() );

		if ( '' !== $check['error'] ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
				'techseba_cod_guard_blocked',
				esc_html( $check['error'] ),
				400
			);
		}

		if ( self::is_valid_bd_mobile( $check['normalized'] ) ) {
			$order->set_billing_phone( $check['normalized'] );
			$order->update_meta_data( self::META_PHONE, $check['normalized'] );
		}
	}

	/**
	 * Classic checkout: order created.
	 *
	 * @param int $order_id New order ID.
	 */
	public function handle_order_created( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order ) {
			$this->record_risk( $order );
		}
	}

	/**
	 * Block checkout: order processed.
	 *
	 * @param WC_Order $order New order.
	 */
	public function handle_store_api_order_created( $order ) {
		if ( $order instanceof WC_Order ) {
			$this->record_risk( $order );
		}
	}

	/**
	 * Save the normalized phone, risk level and an admin order note
	 * summarising this phone number's order history.
	 *
	 * @param WC_Order $order New order.
	 */
	private function record_risk( $order ) {
		$settings   = self::get_settings();
		$normalized = self::normalize_phone( $order->get_billing_phone() );

		if ( ! self::is_valid_bd_mobile( $normalized ) ) {
			return;
		}

		$order->update_meta_data( self::META_PHONE, $normalized );

		$previous       = $this->find_orders_by_phone( $normalized, $order->get_id() );
		$total_previous = count( $previous );
		$bad_previous   = 0;
		foreach ( $previous as $previous_order ) {
			if ( $previous_order->has_status( array( 'cancelled', 'failed' ) ) ) {
				++$bad_previous;
			}
		}

		$window_hours = max( 1, (int) $settings['duplicate_window_hours'] );
		$since        = time() - ( $window_hours * HOUR_IN_SECONDS );
		$recent       = 0;
		foreach ( $previous as $previous_order ) {
			$created = $previous_order->get_date_created();
			if ( $created && $created->getTimestamp() >= $since && ! $previous_order->has_status( array( 'cancelled', 'failed', 'trash', 'checkout-draft' ) ) ) {
				++$recent;
			}
		}

		$flagged = 'yes' === $settings['enable_duplicate_check'] && $recent > 0;

		if ( $bad_previous >= 2 || ( $flagged && $bad_previous >= 1 ) ) {
			$risk = 'high';
		} elseif ( $bad_previous >= 1 || $flagged ) {
			$risk = 'medium';
		} else {
			$risk = 'low';
		}

		$order->update_meta_data( self::META_RISK, $risk );
		$order->update_meta_data( self::META_FLAGGED, $flagged ? 'yes' : 'no' );
		$order->save();

		if ( 'yes' !== $settings['enable_risk_note'] ) {
			return;
		}

		if ( 0 === $total_previous && ! $flagged ) {
			$note = sprintf(
				/* translators: %s: phone number. */
				__( 'COD Guard: first order from phone %s. No previous order history.', 'techseba-cod-guard-for-woocommerce' ),
				$normalized
			);
		} else {
			$note = sprintf(
				/* translators: 1: phone number, 2: previous order count, 3: cancelled/failed count, 4: recent order count, 5: duplicate window in hours, 6: risk level. */
				__( 'COD Guard: phone %1$s has %2$d previous order(s), %3$d cancelled/failed, %4$d within the last %5$d hours. Risk level: %6$s.', 'techseba-cod-guard-for-woocommerce' ),
				$normalized,
				$total_previous,
				$bad_previous,
				$recent,
				$window_hours,
				$risk
			);
			if ( $flagged ) {
				$note .= ' ' . __( 'Flagged as a possible duplicate order — please confirm with the customer before dispatch.', 'techseba-cod-guard-for-woocommerce' );
			}
		}

		$order->add_order_note( $note );
	}

	/**
	 * Add the risk column to the admin order list.
	 *
	 * @param array $columns Existing columns.
	 * @return array
	 */
	public function add_risk_column( $columns ) {
		$columns['techseba_cod_guard_risk'] = __( 'COD Risk', 'techseba-cod-guard-for-woocommerce' );
		return $columns;
	}

	/**
	 * Render the risk badge (HPOS order list).
	 *
	 * @param string   $column Column key.
	 * @param WC_Order $order  Order object.
	 */
	public function render_risk_column( $column, $order ) {
		if ( 'techseba_cod_guard_risk' !== $column || ! $order instanceof WC_Order ) {
			return;
		}
		$this->print_risk_badge( $order );
	}

	/**
	 * Render the risk badge (legacy posts order list).
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Order post ID.
	 */
	public function render_risk_column_legacy( $column, $post_id ) {
		if ( 'techseba_cod_guard_risk' !== $column ) {
			return;
		}
		$order = wc_get_order( $post_id );
		if ( $order ) {
			$this->print_risk_badge( $order );
		}
	}

	/**
	 * Print the escaped risk badge HTML for an order.
	 *
	 * @param WC_Order $order Order object.
	 */
	private function print_risk_badge( $order ) {
		$risk    = (string) $order->get_meta( self::META_RISK );
		$flagged = 'yes' === $order->get_meta( self::META_FLAGGED );

		if ( '' === $risk ) {
			echo '<span aria-hidden="true">—</span>';
			return;
		}

		$labels = array(
			'low'    => __( 'Low', 'techseba-cod-guard-for-woocommerce' ),
			'medium' => __( 'Medium', 'techseba-cod-guard-for-woocommerce' ),
			'high'   => __( 'High', 'techseba-cod-guard-for-woocommerce' ),
		);
		$label  = isset( $labels[ $risk ] ) ? $labels[ $risk ] : $risk;

		printf(
			'<span class="techseba-cod-guard-badge techseba-cod-guard-badge--%s">%s</span>',
			esc_attr( $risk ),
			esc_html( $label )
		);

		if ( $flagged ) {
			printf(
				' <span class="techseba-cod-guard-badge techseba-cod-guard-badge--flagged">%s</span>',
				esc_html__( 'Duplicate?', 'techseba-cod-guard-for-woocommerce' )
			);
		}
	}

	/**
	 * Load badge styles on the admin order list screens only.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 */
	public function enqueue_admin_assets( $hook_suffix ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$is_orders_screen = $screen && in_array( $screen->id, array( 'woocommerce_page_wc-orders', 'edit-shop_order' ), true );

		if ( ! $is_orders_screen && 'woocommerce_page_wc-orders' !== $hook_suffix ) {
			return;
		}

		wp_enqueue_style(
			'techseba-cod-guard-admin',
			TECHSEBA_COD_GUARD_URL . 'assets/css/admin.css',
			array(),
			TECHSEBA_COD_GUARD_VERSION
		);
	}
}
