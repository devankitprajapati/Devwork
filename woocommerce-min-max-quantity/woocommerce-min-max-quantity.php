<?php
/**
 * Plugin Name: WooCommerce Min/Max Quantity
 * Description: Set minimum and maximum purchase quantities for WooCommerce products and variations.
 * Version: 1.0.0
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * WC requires at least: 8.0
 * WC tested up to: 10.4
 * Text Domain: woocommerce-min-max-quantity
 *
 * @package WooCommerce_Min_Max_Quantity
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		if ( class_exists( 'WooCommerce' ) ) {
			new WooCommerce_Min_Max_Quantity();
		} elseif ( is_admin() ) {
			add_action(
				'admin_notices',
				static function () {
					echo '<div class="notice notice-error"><p>' .
						esc_html__( 'WooCommerce Min/Max Quantity requires WooCommerce to be installed and active.', 'woocommerce-min-max-quantity' ) .
						'</p></div>';
				}
			);
		}
	},
	20
);

/**
 * Adds product quantity limits and validates cart quantities.
 */
class WooCommerce_Min_Max_Quantity {
	const MIN_META = '_wmmq_min_quantity';
	const MAX_META = '_wmmq_max_quantity';

	/**
	 * Register plugin hooks.
	 */
	public function __construct() {
		add_action( 'woocommerce_product_options_inventory_product_data', array( $this, 'add_product_fields' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save_product_fields' ) );
		add_action( 'woocommerce_product_after_variable_attributes', array( $this, 'add_variation_fields' ), 10, 3 );
		add_action( 'woocommerce_save_product_variation', array( $this, 'save_variation_fields' ), 10, 2 );

		add_filter( 'woocommerce_quantity_input_args', array( $this, 'filter_quantity_input_args' ), 10, 2 );
		add_filter( 'woocommerce_add_to_cart_validation', array( $this, 'validate_add_to_cart' ), 10, 5 );
		add_filter( 'woocommerce_update_cart_validation', array( $this, 'validate_cart_update' ), 10, 4 );
		add_action( 'woocommerce_check_cart_items', array( $this, 'validate_cart_contents' ) );
	}

	/**
	 * Add min/max controls to the product inventory panel.
	 */
	public function add_product_fields() {
		echo '<div class="options_group">';

		woocommerce_wp_text_input(
			array(
				'id'                => self::MIN_META,
				'label'             => __( 'Minimum quantity', 'woocommerce-min-max-quantity' ),
				'description'       => __( 'Smallest quantity a customer may purchase. Defaults to 1.', 'woocommerce-min-max-quantity' ),
				'desc_tip'          => true,
				'type'              => 'number',
				'custom_attributes' => array(
					'min'  => '1',
					'step' => '1',
				),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'                => self::MAX_META,
				'label'             => __( 'Maximum quantity', 'woocommerce-min-max-quantity' ),
				'description'       => __( 'Largest quantity a customer may purchase. Use 0 for no maximum.', 'woocommerce-min-max-quantity' ),
				'desc_tip'          => true,
				'type'              => 'number',
				'custom_attributes' => array(
					'min'  => '0',
					'step' => '1',
				),
			)
		);

		echo '</div>';
	}

	/**
	 * Save product min/max fields.
	 *
	 * @param WC_Product $product Product being saved.
	 */
	public function save_product_fields( $product ) {
		if ( ! isset( $_POST[ self::MIN_META ] ) || ! isset( $_POST[ self::MAX_META ] ) ) {
			return;
		}

		$minimum = max( 1, absint( wp_unslash( $_POST[ self::MIN_META ] ) ) );
		$maximum = absint( wp_unslash( $_POST[ self::MAX_META ] ) );

		$product->update_meta_data( self::MIN_META, $minimum );
		$product->update_meta_data( self::MAX_META, $maximum );
	}

	/**
	 * Add optional override controls to each variation.
	 *
	 * @param int     $loop           Variation loop index.
	 * @param array   $variation_data Variation data.
	 * @param WP_Post $variation      Variation post.
	 */
	public function add_variation_fields( $loop, $variation_data, $variation ) {
		$minimum = get_post_meta( $variation->ID, self::MIN_META, true );
		$maximum = get_post_meta( $variation->ID, self::MAX_META, true );
		?>
		<p class="form-row form-row-first">
			<label for="<?php echo esc_attr( self::MIN_META . '_' . $loop ); ?>">
				<?php esc_html_e( 'Minimum quantity', 'woocommerce-min-max-quantity' ); ?>
			</label>
			<input
				type="number"
				class="short"
				min="1"
				step="1"
				id="<?php echo esc_attr( self::MIN_META . '_' . $loop ); ?>"
				name="<?php echo esc_attr( self::MIN_META . '[' . $loop . ']' ); ?>"
				value="<?php echo esc_attr( $minimum ); ?>"
				placeholder="<?php esc_attr_e( 'Use product setting', 'woocommerce-min-max-quantity' ); ?>"
			/>
		</p>
		<p class="form-row form-row-last">
			<label for="<?php echo esc_attr( self::MAX_META . '_' . $loop ); ?>">
				<?php esc_html_e( 'Maximum quantity', 'woocommerce-min-max-quantity' ); ?>
			</label>
			<input
				type="number"
				class="short"
				min="0"
				step="1"
				id="<?php echo esc_attr( self::MAX_META . '_' . $loop ); ?>"
				name="<?php echo esc_attr( self::MAX_META . '[' . $loop . ']' ); ?>"
				value="<?php echo esc_attr( $maximum ); ?>"
				placeholder="<?php esc_attr_e( 'Use product setting', 'woocommerce-min-max-quantity' ); ?>"
			/>
		</p>
		<?php
	}

	/**
	 * Save optional variation overrides. Empty fields inherit from the parent.
	 *
	 * @param int $variation_id Variation post ID.
	 * @param int $loop         Variation loop index.
	 */
	public function save_variation_fields( $variation_id, $loop ) {
		if ( ! current_user_can( 'edit_post', $variation_id ) ) {
			return;
		}

		foreach ( array( self::MIN_META => 1, self::MAX_META => 0 ) as $meta_key => $minimum ) {
			if ( ! isset( $_POST[ $meta_key ] ) || ! is_array( $_POST[ $meta_key ] ) || ! isset( $_POST[ $meta_key ][ $loop ] ) ) {
				continue;
			}

			$value = trim( (string) wp_unslash( $_POST[ $meta_key ][ $loop ] ) );
			if ( '' === $value ) {
				delete_post_meta( $variation_id, $meta_key );
				continue;
			}

			$value = absint( $value );
			update_post_meta( $variation_id, $meta_key, $minimum ? max( 1, $value ) : $value );
		}
	}

	/**
	 * Apply configured bounds to product and cart quantity inputs.
	 *
	 * @param array     $args    Quantity input arguments.
	 * @param WC_Product $product Product for the quantity field.
	 * @return array
	 */
	public function filter_quantity_input_args( $args, $product ) {
		if ( ! $product instanceof WC_Product ) {
			return $args;
		}

		$limits                = $this->get_limits( $product->get_id() );
		$args['min_value']     = $limits['min'];
		$args['max_value']     = $limits['max'] > 0 ? $limits['max'] : '';
		$input_value           = isset( $args['input_value'] ) ? (float) $args['input_value'] : $limits['min'];
		$args['input_value']   = max( $limits['min'], $input_value );
		if ( $limits['max'] > 0 ) {
			$args['input_value'] = min( $limits['max'], $args['input_value'] );
		}

		return $args;
	}

	/**
	 * Validate initial additions, including quantity already in the cart.
	 *
	 * @param bool  $passed      Whether WooCommerce has accepted the addition.
	 * @param int   $product_id  Product ID.
	 * @param float $quantity    Requested quantity.
	 * @param int   $variation_id Variation ID.
	 * @param array $variations  Variation attributes.
	 * @return bool
	 */
	public function validate_add_to_cart( $passed, $product_id, $quantity, $variation_id = 0, $variations = array() ) {
		if ( ! $passed ) {
			return false;
		}

		$total = (float) $quantity;
		if ( WC()->cart ) {
			foreach ( WC()->cart->get_cart() as $cart_item ) {
				if (
					(int) $cart_item['product_id'] === (int) $product_id &&
					(int) $cart_item['variation_id'] === (int) $variation_id
				) {
					$total += (float) $cart_item['quantity'];
				}
			}
		}

		$limits = $this->get_limits( $variation_id ? $variation_id : $product_id );
		return $this->validate_quantity( $total, $limits );
	}

	/**
	 * Validate an updated cart line.
	 *
	 * @param bool  $passed        Whether WooCommerce has accepted the update.
	 * @param string $cart_item_key Cart item key.
	 * @param array $values        Cart item data.
	 * @param float $quantity      New quantity.
	 * @return bool
	 */
	public function validate_cart_update( $passed, $cart_item_key, $values, $quantity ) {
		if ( ! $passed ) {
			return false;
		}

		$product_id = ! empty( $values['variation_id'] ) ? $values['variation_id'] : $values['product_id'];
		return $this->validate_quantity( $quantity, $this->get_limits( $product_id ) );
	}

	/**
	 * Recheck persisted cart contents before checkout.
	 */
	public function validate_cart_contents() {
		if ( ! WC()->cart ) {
			return;
		}

		foreach ( WC()->cart->get_cart() as $cart_item ) {
			$product_id = ! empty( $cart_item['variation_id'] ) ? $cart_item['variation_id'] : $cart_item['product_id'];
			$this->validate_quantity( $cart_item['quantity'], $this->get_limits( $product_id ) );
		}
	}

	/**
	 * Enforce one quantity against the effective product limits.
	 *
	 * @param float $quantity Quantity to check.
	 * @param array $limits   Effective min/max values.
	 * @return bool
	 */
	private function validate_quantity( $quantity, $limits ) {
		$quantity = (float) $quantity;

		if ( $quantity < $limits['min'] ) {
			$this->add_error_notice_once(
				sprintf(
					/* translators: %d: minimum quantity */
					_n( 'You must purchase at least %d of this product.', 'You must purchase at least %d of this product.', $limits['min'], 'woocommerce-min-max-quantity' ),
					$limits['min']
				)
			);
			return false;
		}

		if ( $limits['max'] > 0 && $quantity > $limits['max'] ) {
			$this->add_error_notice_once(
				sprintf(
					/* translators: %d: maximum quantity */
					_n( 'You may purchase no more than %d of this product.', 'You may purchase no more than %d of this product.', $limits['max'], 'woocommerce-min-max-quantity' ),
					$limits['max']
				)
			);
			return false;
		}

		return true;
	}

	/**
	 * Add an error notice only once per request.
	 *
	 * @param string $message Error message.
	 */
	private function add_error_notice_once( $message ) {
		$notices = wc_get_notices( 'error' );
		foreach ( $notices as $notice ) {
			if ( isset( $notice['notice'] ) && $notice['notice'] === $message ) {
				return;
			}
		}

		wc_add_notice( $message, 'error' );
	}

	/**
	 * Resolve variation overrides and product defaults.
	 *
	 * @param int $product_id Product or variation ID.
	 * @return array
	 */
	private function get_limits( $product_id ) {
		$product = wc_get_product( $product_id );
		$parent  = $product && $product->is_type( 'variation' ) ? wc_get_product( $product->get_parent_id() ) : null;

		$minimum = $product ? $product->get_meta( self::MIN_META, true ) : '';
		$maximum = $product ? $product->get_meta( self::MAX_META, true ) : '';

		if ( '' === (string) $minimum && $parent ) {
			$minimum = $parent->get_meta( self::MIN_META, true );
		}
		if ( '' === (string) $maximum && $parent ) {
			$maximum = $parent->get_meta( self::MAX_META, true );
		}

		$minimum = '' === (string) $minimum ? 1 : max( 1, absint( $minimum ) );
		$maximum = '' === (string) $maximum ? 0 : absint( $maximum );

		if ( $maximum > 0 && $maximum < $minimum ) {
			$maximum = $minimum;
		}

		return array(
			'min' => $minimum,
			'max' => $maximum,
		);
	}
}
