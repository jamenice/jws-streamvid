<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit( 'Direct script access denied.' );
}

/**
 * Coupon codes on the unified checkout.
 *
 * One box, two sources, so the admin keeps writing codes where they already
 * write them:
 *
 *   Memberships > Discount Codes   (Paid Memberships Pro) → membership only,
 *                                   and may change the renewal price too
 *   Marketing > Coupons            (WooCommerce)          → any purchase,
 *                                   first payment only
 *
 * A PMPro code is looked up first when a membership is being bought, because
 * PMPro is the owner of the level and its codes say exactly what the level
 * costs with them. Anything else falls through to WooCommerce.
 *
 * The code itself lives in the checkout cart (Jws_Payment_Checkout::CART_META)
 * and is checked again every time the page renders and every time an order is
 * created, so a code that expires or runs out between the two is caught before
 * anyone is charged the wrong amount. Usage is only counted once the order is
 * paid — see record_use().
 */
class Jws_Payment_Coupons {

	const NONCE = 'jws_payment_checkout';

	const SOURCE_PMPRO = 'pmpro';
	const SOURCE_WC    = 'woocommerce';

	public function register() {

		add_action( 'wp_ajax_jws_payment_coupon', array( $this, 'ajax_coupon' ) );

		/* Counted once, when the order is paid, by the same hook every other
		   side effect of a paid order listens to. */
		add_action( 'jws/payment/order_paid', array( __CLASS__, 'record_use' ) );
	}

	/** Whether the checkout shows the coupon box at all. */
	public static function is_enabled() {

		if ( ! Jws_Payment_Settings::get( 'coupons', 1 ) ) {
			return false;
		}

		return self::pmpro_available() || self::wc_available();
	}

	private static function pmpro_available() {
		return function_exists( 'pmpro_checkDiscountCode' ) && ! empty( $GLOBALS['wpdb']->pmpro_discount_codes );
	}

	private static function wc_available() {
		return class_exists( 'WC_Coupon' ) && function_exists( 'wc_get_coupon_id_by_code' );
	}

	/** A code as the buyer typed it, cleaned the way both plugins store it. */
	public static function clean( $code ) {

		$code = trim( sanitize_text_field( (string) $code ) );

		return function_exists( 'wc_format_coupon_code' ) ? wc_format_coupon_code( $code ) : $code;
	}

	/* ---------------------------------------------------------------------- */
	/* Applying                                                                */
	/* ---------------------------------------------------------------------- */

	/**
	 * The item with the code applied, or why the code cannot be used.
	 *
	 * Only the money changes: `amount`, `renew` (and for a PMPro code, the
	 * billing terms), then the fingerprint again, because the fingerprint is
	 * what Stripe and PayPal key their Prices and Plans on. The original price
	 * and the discount are kept under `coupon` for the summary and the order.
	 *
	 * @param array  $item    From Jws_Payment_Items::resolve().
	 * @param string $code    The code the buyer entered.
	 * @param int    $user_id Who is buying.
	 * @return array|WP_Error
	 */
	public static function apply( array $item, $code, $user_id ) {

		$code = self::clean( $code );

		if ( '' === $code ) {
			return new WP_Error( 'jws_coupon_empty', esc_html__( 'Please enter a coupon code.', 'jws_streamvid' ) );
		}

		if ( ! self::is_enabled() ) {
			return new WP_Error( 'jws_coupon_off', esc_html__( 'Coupons cannot be used on this checkout.', 'jws_streamvid' ) );
		}

		$result = null;

		if ( 'membership' === $item['type'] && self::pmpro_available() && self::pmpro_code_id( $code ) ) {
			$result = self::apply_pmpro( $item, $code, $user_id );
		} elseif ( self::wc_available() && wc_get_coupon_id_by_code( $code ) ) {
			$result = self::apply_wc( $item, $code, $user_id );
		} elseif ( self::pmpro_available() && self::pmpro_code_id( $code ) ) {
			/* A real PMPro code, typed on a film or a coin pack. */
			return new WP_Error( 'jws_coupon_scope', esc_html__( 'This code can only be used on a membership plan.', 'jws_streamvid' ) );
		} else {
			return new WP_Error( 'jws_coupon_missing', esc_html__( 'This coupon code does not exist.', 'jws_streamvid' ) );
		}

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		/*
		 * Nothing to pay today, on a plan that bills again later: a free first
		 * billing period. Only a gateway that can delay its first charge can
		 * start that (see Jws_Payment_Gateway::trials()). Stripe would answer
		 * with a setup flow instead of a payment, and WooCommerce and the
		 * other redirect gateways cannot start a renewal they never charged
		 * for, so when no switched-on method can take it the code is refused
		 * rather than half-supported.
		 */
		if ( (float) $result['amount'] <= 0 && ! empty( $result['recurring'] ) && (float) $result['renew'] > 0 ) {

			$result['amount'] = 0.0;
			$result['trial']  = true;

			if ( ! Jws_Payment_Checkout::has_method_for( $result ) ) {
				return new WP_Error( 'jws_coupon_trial', esc_html__( 'This code makes the first payment of a renewing plan free, which this checkout cannot take. Please use another code.', 'jws_streamvid' ) );
			}
		}

		$result['fingerprint'] = Jws_Payment_Items::fingerprint( $result );

		return $result;
	}

	/**
	 * Whether an item from apply() costs nothing today and needs no gateway.
	 *
	 * A free first period of a renewing plan also costs nothing today, but
	 * it still goes through a gateway so the renewals that follow can be
	 * billed, so it is not free in this sense.
	 */
	public static function is_free( array $item ) {
		return ! empty( $item['coupon'] ) && (float) $item['amount'] <= 0 && empty( $item['trial'] );
	}

	/* ---------------------------------------------------------------------- */
	/* Paid Memberships Pro                                                    */
	/* ---------------------------------------------------------------------- */

	private static function pmpro_code_id( $code ) {

		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT id FROM {$wpdb->pmpro_discount_codes} WHERE code = %s LIMIT 1", $code )
		);
	}

	/**
	 * A PMPro discount code, priced exactly as PMPro's own checkout would.
	 *
	 * pmpro_checkDiscountCode() answers whether the code is valid for this
	 * member and level (dates, total uses, one use per user, levels). The
	 * code's own row for the level then replaces the level's pricing, which is
	 * how PMPro models every code: not "20% off" but "this level costs this
	 * with this code".
	 */
	private static function apply_pmpro( array $item, $code, $user_id ) {

		global $wpdb;

		$level_id = (int) $item['item_id'];

		/* pmpro_checkDiscountCode() reads the signed-in user for its one use
		   per user check; every caller here runs as the buyer. */
		$check = pmpro_checkDiscountCode( $code, $level_id, true );

		if ( empty( $check[0] ) ) {
			$message = isset( $check[1] ) && is_string( $check[1] ) ? $check[1] : esc_html__( 'This coupon code is not valid.', 'jws_streamvid' );

			return new WP_Error( 'jws_coupon_pmpro', $message );
		}

		$code_id = self::pmpro_code_id( $code );

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->pmpro_discount_codes_levels} WHERE code_id = %d AND level_id = %d LIMIT 1",
				$code_id,
				$level_id
			)
		);

		if ( ! $row ) {
			return new WP_Error( 'jws_coupon_pmpro_level', esc_html__( 'This discount code does not apply to this membership level.', 'jws_streamvid' ) );
		}

		$subtotal = round( (float) $item['amount'], 2 );

		$initial   = (float) $row->initial_payment;
		$recurring = (float) $row->billing_amount;
		$cycle     = (int) $row->cycle_number;
		$period    = strtolower( (string) $row->cycle_period );

		/* The same reading Jws_Payment_Items::resolve_membership() gives a
		   level, so a code behaves exactly like the level it rewrites. */
		$item['recurring'] = $recurring > 0 && $cycle > 0 && in_array( $period, array( 'day', 'week', 'month', 'year' ), true );

		if ( $item['recurring'] ) {
			$item['amount'] = $initial;
			$item['renew']  = $recurring;
			$item['period'] = $period;
			$item['cycle']  = $cycle;
		} else {
			$item['amount'] = $initial > 0 ? $initial : $recurring;
			$item['renew']  = $item['amount'];
			$item['period'] = 'month';
			$item['cycle']  = 1;
		}

		$item['meta']['billing_limit']     = (int) $row->billing_limit;
		$item['meta']['expiration_number'] = (int) $row->expiration_number;
		$item['meta']['expiration_period'] = (string) $row->expiration_period;

		$item['coupon'] = array(
			'source'   => self::SOURCE_PMPRO,
			'code'     => $code,
			'id'       => $code_id,
			'subtotal' => $subtotal,
			'discount' => max( 0, round( $subtotal - (float) $item['amount'], 2 ) ),
		);

		return $item;
	}

	/* ---------------------------------------------------------------------- */
	/* WooCommerce                                                             */
	/* ---------------------------------------------------------------------- */

	/**
	 * A WooCommerce coupon, taken off the first payment.
	 *
	 * Checked by hand rather than through WC_Discounts, which only validates
	 * against a cart or an order and this purchase is neither yet. The checks
	 * are the ones WooCommerce makes for a cart: status, expiry, total uses,
	 * uses per buyer, allowed emails, minimum and maximum spend. A coupon tied
	 * to particular shop products or categories is refused, because nothing
	 * sold here is a shop product.
	 */
	private static function apply_wc( array $item, $code, $user_id ) {

		$coupon = new WC_Coupon( $code );

		if ( ! $coupon->get_id() || 'publish' !== get_post_status( $coupon->get_id() ) ) {
			return new WP_Error( 'jws_coupon_missing', esc_html__( 'This coupon code does not exist.', 'jws_streamvid' ) );
		}

		$expires = $coupon->get_date_expires();

		if ( $expires && time() > $expires->getTimestamp() ) {
			return new WP_Error( 'jws_coupon_expired', esc_html__( 'This coupon has expired.', 'jws_streamvid' ) );
		}

		if ( $coupon->get_usage_limit() > 0 && $coupon->get_usage_count() >= $coupon->get_usage_limit() ) {
			return new WP_Error( 'jws_coupon_used', esc_html__( 'This coupon has reached its usage limit.', 'jws_streamvid' ) );
		}

		$user  = get_userdata( (int) $user_id );
		$email = $user ? strtolower( (string) $user->user_email ) : '';

		if ( $coupon->get_usage_limit_per_user() > 0 ) {

			$store = $coupon->get_data_store();
			$used  = 0;

			if ( $store && method_exists( $store, 'get_usage_by_user_id' ) ) {
				$used = (int) $store->get_usage_by_user_id( $coupon, (int) $user_id );
			}

			if ( $email && $store && method_exists( $store, 'get_usage_by_email' ) ) {
				$used = max( $used, (int) $store->get_usage_by_email( $coupon, $email ) );
			}

			if ( $used >= $coupon->get_usage_limit_per_user() ) {
				return new WP_Error( 'jws_coupon_used_user', esc_html__( 'You have already used this coupon.', 'jws_streamvid' ) );
			}
		}

		$allowed = array_filter( array_map( 'strtolower', (array) $coupon->get_email_restrictions() ) );

		if ( $allowed && ! self::email_allowed( $email, $allowed ) ) {
			return new WP_Error( 'jws_coupon_email', esc_html__( 'This coupon is not valid for your account.', 'jws_streamvid' ) );
		}

		if ( $coupon->get_product_ids() || $coupon->get_product_categories() ) {
			return new WP_Error( 'jws_coupon_products', esc_html__( 'This coupon only works on selected shop products, so it cannot be used here.', 'jws_streamvid' ) );
		}

		$type     = $coupon->get_discount_type();
		$value    = (float) $coupon->get_amount();
		$subtotal = round( (float) $item['amount'], 2 );
		$store_cc = function_exists( 'get_woocommerce_currency' ) ? strtoupper( get_woocommerce_currency() ) : '';

		/* Fixed amounts, minimum and maximum spend are all written in the
		   store's currency. */
		$same_currency = strtoupper( (string) $item['currency'] ) === $store_cc;

		if ( ! $same_currency && ( 'percent' !== $type || $coupon->get_minimum_amount() > 0 || $coupon->get_maximum_amount() > 0 ) ) {
			return new WP_Error( 'jws_coupon_currency', esc_html__( 'This coupon is set in a different currency, so it cannot be used for this purchase.', 'jws_streamvid' ) );
		}

		if ( $coupon->get_minimum_amount() > 0 && $subtotal < (float) $coupon->get_minimum_amount() ) {
			return new WP_Error(
				'jws_coupon_min',
				sprintf(
					/* translators: %s: minimum spend. */
					esc_html__( 'The minimum spend for this coupon is %s.', 'jws_streamvid' ),
					Jws_Payment_Items::format_price( $coupon->get_minimum_amount(), $item['currency'] )
				)
			);
		}

		if ( $coupon->get_maximum_amount() > 0 && $subtotal > (float) $coupon->get_maximum_amount() ) {
			return new WP_Error(
				'jws_coupon_max',
				sprintf(
					/* translators: %s: maximum spend. */
					esc_html__( 'The maximum spend for this coupon is %s.', 'jws_streamvid' ),
					Jws_Payment_Items::format_price( $coupon->get_maximum_amount(), $item['currency'] )
				)
			);
		}

		if ( 'percent' === $type ) {
			$discount = $subtotal * min( 100, max( 0, $value ) ) / 100;
		} elseif ( in_array( $type, array( 'fixed_cart', 'fixed_product' ), true ) ) {
			$discount = max( 0, $value );
		} else {
			/* WooCommerce Subscriptions' renewal types, or anything added by
			   another plugin: no way to know what it means here. */
			return new WP_Error( 'jws_coupon_type', esc_html__( 'This coupon type cannot be used here.', 'jws_streamvid' ) );
		}

		$discount = round( min( $subtotal, $discount ), 2 );

		$item['amount'] = round( $subtotal - $discount, 2 );

		/* A one-off price has no renewal; a renewing plan keeps its renewal
		   price, as a WooCommerce coupon only ever touches one payment. */
		if ( empty( $item['recurring'] ) ) {
			$item['renew'] = $item['amount'];
		}

		$item['coupon'] = array(
			'source'   => self::SOURCE_WC,
			'code'     => $code,
			'id'       => (int) $coupon->get_id(),
			'subtotal' => $subtotal,
			'discount' => $discount,
		);

		return $item;
	}

	/** WooCommerce's email restriction, `*` wildcards included. */
	private static function email_allowed( $email, array $allowed ) {

		if ( ! $email ) {
			return false;
		}

		foreach ( $allowed as $pattern ) {

			$regex = '/^' . str_replace( '\*', '.*', preg_quote( trim( $pattern ), '/' ) ) . '$/i';

			if ( preg_match( $regex, $email ) ) {
				return true;
			}
		}

		return false;
	}

	/* ---------------------------------------------------------------------- */
	/* After payment                                                           */
	/* ---------------------------------------------------------------------- */

	/**
	 * Counts a WooCommerce coupon as used once its order is paid.
	 *
	 * A PMPro code is counted in Jws_Payment_Fulfillment::record_pmpro_order()
	 * instead, because PMPro counts a use against its own order row.
	 *
	 * @param object $order Ledger row.
	 */
	public static function record_use( $order ) {

		$meta = Jws_Payment_Orders::meta( $order );

		if ( empty( $meta['coupon']['source'] ) || self::SOURCE_WC !== $meta['coupon']['source'] || ! self::wc_available() ) {
			return;
		}

		$coupon = new WC_Coupon( (int) $meta['coupon']['id'] );

		if ( ! $coupon->get_id() ) {
			return;
		}

		$user    = get_userdata( (int) $order->user_id );
		$used_by = $user ? (int) $user->ID : '';

		$coupon->increase_usage_count( $used_by );
	}

	/* ---------------------------------------------------------------------- */
	/* AJAX                                                                    */
	/* ---------------------------------------------------------------------- */

	/**
	 * Applies or removes the code on the buyer's checkout cart.
	 *
	 * The page reloads after a success, so the summary, the pay button, the
	 * card form's amount and the wallet sheet are all rendered again from one
	 * place rather than patched in the browser.
	 */
	public function ajax_coupon() {

		if ( ! Jws_Payment_Settings::is_enabled() ) {
			wp_send_json_error( array( 'message' => esc_html__( 'The checkout is not switched on.', 'jws_streamvid' ) ), 403 );
		}

		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Please sign in first.', 'jws_streamvid' ) ), 401 );
		}

		check_ajax_referer( self::NONCE, 'nonce' );

		$user_id = get_current_user_id();
		$cart    = Jws_Payment_Checkout::get_cart( $user_id );

		if ( ! $cart ) {
			wp_send_json_error( array( 'message' => esc_html__( 'There is nothing to pay for.', 'jws_streamvid' ) ), 400 );
		}

		$task = isset( $_POST['task'] ) ? sanitize_key( wp_unslash( $_POST['task'] ) ) : 'apply';

		if ( 'remove' === $task ) {
			Jws_Payment_Checkout::set_coupon( $user_id, '' );
			wp_send_json_success( array( 'reload' => true ) );
		}

		$code = isset( $_POST['code'] ) ? self::clean( wp_unslash( $_POST['code'] ) ) : '';

		$item = Jws_Payment_Items::resolve( $cart['type'], $cart['item'] );

		if ( is_wp_error( $item ) ) {
			wp_send_json_error( array( 'message' => $item->get_error_message() ), 400 );
		}

		$applied = self::apply( $item, $code, $user_id );

		if ( is_wp_error( $applied ) ) {
			wp_send_json_error( array( 'message' => wp_strip_all_tags( $applied->get_error_message() ) ), 200 );
		}

		Jws_Payment_Checkout::set_coupon( $user_id, $code );

		wp_send_json_success( array( 'reload' => true ) );
	}
}
