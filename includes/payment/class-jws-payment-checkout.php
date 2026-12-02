<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit( 'Direct script access denied.' );
}

/**
 * The checkout itself: one page, one purchase, whatever kind it is.
 *
 * What is being bought lives in a per-user "cart" in usermeta rather than in
 * the URL, for the same reason WooCommerce keeps one: the theme's buy button
 * sends the browser to a checkout URL it was handed at page load, long before
 * anyone clicked anything, so the page has to be able to work out what it is
 * selling without being told in the link. A query string still works — the
 * membership links and the coin shelf use one — and simply writes the cart on
 * arrival.
 *
 * One item at a time, deliberately: all three flows being replaced sold one
 * thing at a time too, and a basket that can hold a rental and a membership
 * together is a basket that has to decide what a half-failed payment means.
 */
class Jws_Payment_Checkout {

	const CART_META  = '_jws_payment_cart';
	const SHORTCODE  = 'jws_checkout';
	const NONCE      = 'jws_payment_checkout';
	const PAGE_SLUG  = 'jws-checkout';

	public function register() {

		add_shortcode( self::SHORTCODE, array( $this, 'render' ) );

		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );

		add_action( 'wp_ajax_jws_payment_start', array( $this, 'ajax_start' ) );
		add_action( 'wp_ajax_jws_payment_settle', array( $this, 'ajax_settle' ) );

		/* Before anything is printed, so the cookie can still be sent. */
		add_action( 'init', array( $this, 'remember_app_mode' ), 1 );

		/* A checkout page under page caching would serve one buyer another
		   buyer's order summary. */
		add_action( 'template_redirect', array( $this, 'never_cache' ) );
	}

	/* ---------------------------------------------------------------------- */
	/* The page                                                                */
	/* ---------------------------------------------------------------------- */

	public static function page_id() {
		return (int) Jws_Payment_Settings::get( 'checkout_page', 0 );
	}

	public static function page_url() {

		$page_id = self::page_id();

		return $page_id && get_post( $page_id ) ? get_permalink( $page_id ) : home_url( '/' );
	}

	public static function is_checkout() {

		$page_id = self::page_id();

		return $page_id && is_page( $page_id );
	}

	/* ---------------------------------------------------------------------- */
	/* App WebView                                                             */
	/* ---------------------------------------------------------------------- */

	/**
	 * The query var the Flutter WebView is recognised by.
	 *
	 * The theme hides the header, footer, chat widget and toolbar whenever it
	 * is present (see the theme's css_inline.php), so a page that drops it on
	 * a redirect suddenly grows a website's worth of chrome inside the app.
	 */
	const APP_VAR = 'app';

	/**
	 * Keeps app mode alive after a link or redirect drops the query var.
	 *
	 * A session cookie in the WebView's own cookie jar, which the phone's real
	 * browser never sees. `?app=0` clears it.
	 */
	const APP_COOKIE = 'jws_app';

	/** Whether this request is being rendered inside the app's WebView. */
	public static function is_app_request() {

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- presentation only.
		if ( isset( $_GET[ self::APP_VAR ] ) ) {
			return ! empty( $_GET[ self::APP_VAR ] );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		return ! empty( $_COOKIE[ self::APP_COOKIE ] );
	}

	/** Turns `?app=1` into the cookie, and `?app=0` back out of it. */
	public function remember_app_mode() {

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presentation only.
		if ( ! isset( $_GET[ self::APP_VAR ] ) || headers_sent() ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presentation only.
		$on = ! empty( $_GET[ self::APP_VAR ] );

		if ( $on === ! empty( $_COOKIE[ self::APP_COOKIE ] ) ) {
			return;
		}

		setcookie(
			self::APP_COOKIE,
			$on ? '1' : '',
			array(
				'expires'  => $on ? 0 : time() - YEAR_IN_SECONDS,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => true,
				/* Lax still rides along on the top-level GET back from Stripe
				   and PayPal. */
				'samesite' => 'Lax',
			)
		);

		if ( $on ) {
			$_COOKIE[ self::APP_COOKIE ] = '1';
		} else {
			unset( $_COOKIE[ self::APP_COOKIE ] );
		}
	}

	/**
	 * Carries app mode onto a URL.
	 *
	 * @param string    $url
	 * @param bool|null $app Force it on or off; null asks the current request.
	 */
	public static function with_app( $url, $app = null ) {

		$app = null === $app ? self::is_app_request() : (bool) $app;

		return $app ? add_query_arg( self::APP_VAR, '1', $url ) : $url;
	}

	/**
	 * Whether the purchase behind an order began in the app.
	 *
	 * Read from the order rather than the request because the gateway calls
	 * back over admin-ajax and returns through Stripe, neither of which carries
	 * the original query string.
	 */
	public static function order_is_app( $order ) {

		$meta = Jws_Payment_Orders::meta( $order );

		return ! empty( $meta['app'] );
	}

	/**
	 * A link that opens the checkout on one specific thing.
	 *
	 * Used by everything that knows what it is selling at render time — the
	 * membership buttons, the coin shelf — as opposed to the theme's buy
	 * button, which posts first and navigates to a fixed URL afterwards.
	 */
	public static function url_for( $type, $item_id, $return_to = '' ) {

		$args = array( 'jws_item' => sanitize_key( $type ) . ':' . (int) $item_id );

		if ( $return_to ) {
			$args['jws_back'] = rawurlencode( $return_to );
		}

		return self::with_app( add_query_arg( $args, self::page_url() ) );
	}

	/**
	 * Makes the checkout page if it is missing, and returns its id.
	 *
	 * Idempotent: a page already carrying the shortcode is adopted rather than
	 * duplicated, so switching the system off and on again does not litter the
	 * site with checkouts.
	 */
	public static function ensure_page() {

		$existing = self::page_id();

		if ( $existing && 'page' === get_post_type( $existing ) && 'trash' !== get_post_status( $existing ) ) {
			return $existing;
		}

		$found = get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => array( 'publish', 'draft', 'private' ),
				'posts_per_page' => 1,
				'name'           => self::PAGE_SLUG,
				'fields'         => 'ids',
			)
		);

		$page_id = $found ? (int) $found[0] : 0;

		if ( ! $page_id ) {
			$page_id = wp_insert_post(
				array(
					'post_type'      => 'page',
					'post_status'    => 'publish',
					'post_title'     => esc_html__( 'Checkout', 'jws_streamvid' ),
					'post_name'      => self::PAGE_SLUG,
					'post_content'   => '[' . self::SHORTCODE . ']',
					'comment_status' => 'closed',
					'ping_status'    => 'closed',
				)
			);
		}

		if ( is_wp_error( $page_id ) || ! $page_id ) {
			return 0;
		}

		Jws_Payment_Settings::set( 'checkout_page', (int) $page_id );

		return (int) $page_id;
	}

	/** Nothing on this page is the same for two people. */
	public function never_cache() {

		if ( ! self::is_checkout() ) {
			return;
		}

		nocache_headers();

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
	}

	/* ---------------------------------------------------------------------- */
	/* The cart                                                                */
	/* ---------------------------------------------------------------------- */

	/**
	 * Remembers what this person is about to buy.
	 *
	 * Only the type, the id and where to send them afterwards — never a price.
	 * Everything chargeable is resolved again from the settings and post meta
	 * at the moment the order is created.
	 */
	public static function set_cart( $user_id, $type, $item_id, $return_to = '', $app = null ) {

		$type     = sanitize_key( $type );
		$previous = self::get_cart( $user_id );

		update_user_meta(
			(int) $user_id,
			self::CART_META,
			array(
				'type'      => $type,
				'item'      => (int) $item_id,
				'return_to' => esc_url_raw( $return_to ),
				/* Carried from the click that started this, because the page it
				   lands on is reached by a redirect that has no query string of
				   its own. */
				'app'       => null === $app ? self::is_app_request() : (bool) $app,
				'added'     => time(),
				/* Kept while it is the same thing being bought: the checkout
				   URL carries `jws_item`, so every reload writes the cart
				   again, including the one right after a coupon is applied.
				   A different item starts without one. */
				'coupon'    => $previous && $previous['type'] === $type && (int) $previous['item'] === (int) $item_id && ! empty( $previous['coupon'] )
					? (string) $previous['coupon']
					: '',
			)
		);
	}

	/** Puts a coupon code on the cart, or takes it off with ''. */
	public static function set_coupon( $user_id, $code ) {

		$cart = self::get_cart( $user_id );

		if ( ! $cart ) {
			return;
		}

		$cart['coupon'] = (string) $code;

		update_user_meta( (int) $user_id, self::CART_META, $cart );
	}

	/**
	 * What the cart costs right now, coupon included.
	 *
	 * A code that has stopped working since it was applied (expired, used
	 * up elsewhere) is taken off the cart and the full price returned, with
	 * the reason under `coupon_error` so the page can say why the price
	 * went back up.
	 *
	 * @return array|WP_Error
	 */
	public static function priced_item( array $cart, $user_id = 0, $drop = true ) {

		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		$item    = Jws_Payment_Items::resolve( $cart['type'], $cart['item'] );

		if ( is_wp_error( $item ) || empty( $cart['coupon'] ) ) {
			return $item;
		}

		$applied = Jws_Payment_Coupons::apply( $item, $cart['coupon'], $user_id );

		if ( is_wp_error( $applied ) ) {

			/* Left on the cart when asked, so the page the buyer is sent back
			   to can still say why the price changed. */
			if ( $drop ) {
				self::set_coupon( $user_id, '' );
			}

			$item['coupon_error'] = wp_strip_all_tags( $applied->get_error_message() );

			return $item;
		}

		return $applied;
	}

	public static function get_cart( $user_id = 0 ) {

		$user_id = $user_id ? (int) $user_id : get_current_user_id();

		if ( ! $user_id ) {
			return null;
		}

		$cart = get_user_meta( $user_id, self::CART_META, true );

		if ( ! is_array( $cart ) || empty( $cart['type'] ) ) {
			return null;
		}

		return $cart;
	}

	public static function clear_cart( $user_id = 0 ) {

		$user_id = $user_id ? (int) $user_id : get_current_user_id();

		if ( $user_id ) {
			delete_user_meta( $user_id, self::CART_META );
		}
	}

	/**
	 * Reads `?jws_item=type:id` into the cart.
	 *
	 * Nothing is trusted beyond the two ids: resolve() decides whether they
	 * name something that is actually for sale, and at what price.
	 */
	private function absorb_query_args() {

		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( empty( $_GET['jws_item'] ) || ! is_user_logged_in() ) {
			return;
		}

		$raw   = sanitize_text_field( wp_unslash( $_GET['jws_item'] ) );
		$parts = explode( ':', $raw, 2 );

		if ( 2 !== count( $parts ) ) {
			return;
		}

		$back = isset( $_GET['jws_back'] ) ? esc_url_raw( urldecode( wp_unslash( $_GET['jws_back'] ) ) ) : wp_get_referer();
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		self::set_cart( get_current_user_id(), $parts[0], (int) $parts[1], $back );
	}

	/**
	 * Remembers app mode for a cart that was filled before the redirect.
	 *
	 * The theme's buy button fills the cart over AJAX and only then navigates
	 * to the checkout, so the `?app=1` on that navigation is the first time
	 * this request can know it is inside the WebView.
	 */
	private function absorb_app_flag() {

		if ( ! self::is_app_request() || ! is_user_logged_in() ) {
			return;
		}

		$cart = self::get_cart();

		if ( ! $cart || ! empty( $cart['app'] ) ) {
			return;
		}

		$cart['app'] = true;

		update_user_meta( get_current_user_id(), self::CART_META, $cart );
	}

	/** The order behind a return token, whoever is asking. */
	public static function find_by_token( $token ) {

		global $wpdb;

		$table = Jws_Payment_Ledger::table();

		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE source = %s AND source_ref = %s LIMIT 1",
				Jws_Payment_Orders::SOURCE,
				(string) $token
			)
		);
	}

	/**
	 * Where a member manages what they have just bought.
	 *
	 * The theme's own "Your Subscriptions" tab rather than PMPro's account
	 * page: it is inside the profile the member already knows, and it is the
	 * screen that actually lists what is being billed. PMPro's page is the
	 * fallback for a site running this plugin without the theme.
	 */
	public static function membership_url() {

		if ( class_exists( 'Jws_Streamvid_Profile' ) ) {

			$url = Jws_Streamvid_Profile::get_url( 'subscriptions', 'membership' );

			if ( $url ) {
				return $url;
			}
		}

		return function_exists( 'pmpro_url' ) ? pmpro_url( 'account' ) : home_url( '/' );
	}

	/**
	 * Where someone goes once they have paid.
	 *
	 * The page they came from if we know it, and otherwise the place the thing
	 * they bought actually lives — a rented film is no use to anyone sitting on
	 * a receipt page.
	 */
	public static function destination( $order ) {

		/*
		 * Membership ignores `return_to` on purpose. That value is whatever
		 * page the buyer happened to click from — and the plan cards live in
		 * the coin popup, so it is usually the coins tab. The button under it
		 * says "View my membership", and a button must go where it says.
		 */
		$app = self::order_is_app( $order );

		if ( 'membership' === $order->type ) {
			return self::with_app( self::membership_url(), $app );
		}

		$meta = Jws_Payment_Orders::meta( $order );

		if ( ! empty( $meta['return_to'] ) ) {
			return self::with_app( $meta['return_to'], $app );
		}

		switch ( $order->type ) {

			case 'coins':
				return self::with_app(
					class_exists( 'Jws_Streamvid_Profile' ) ? Jws_Streamvid_Profile::get_url( 'drama-coins' ) : home_url( '/' ),
					$app
				);

			default:
				return self::with_app(
					get_post( $order->item_id ) ? get_permalink( $order->item_id ) : home_url( '/' ),
					$app
				);
		}
	}

	/* ---------------------------------------------------------------------- */
	/* Assets                                                                  */
	/* ---------------------------------------------------------------------- */

	public function enqueue() {

		if ( ! self::is_checkout() || ! Jws_Payment_Settings::is_enabled() ) {
			return;
		}

		$base    = plugin_dir_url( dirname( dirname( __FILE__ ) ) ) . 'public/assets/';
		$dir     = dirname( dirname( dirname( __FILE__ ) ) ) . '/public/assets/';
		$version = defined( 'JWS_STREAMVID_VERSION' ) ? JWS_STREAMVID_VERSION : '1.0.0';

		/* The file's own time, as the plugin's other assets use, so a changed
		   stylesheet or script reaches buyers without waiting on a version
		   bump to clear their browser cache. */
		$css_ver = file_exists( $dir . 'css/jws-payment.css' ) ? (string) filemtime( $dir . 'css/jws-payment.css' ) : $version;
		$js_ver  = file_exists( $dir . 'js/jws-payment.js' ) ? (string) filemtime( $dir . 'js/jws-payment.js' ) : $version;

		wp_enqueue_style( 'jws-payment', $base . 'css/jws-payment.css', array(), $css_ver );

		$methods = Jws_Payment_Settings::available_methods();
		$stripe  = Jws_Payment_Settings::get( 'stripe' );

		$needs_stripe_js = false;

		foreach ( $methods as $method ) {
			if ( 'stripe' === $method['gateway'] && 'redirect' !== $method['flow'] ) {
				$needs_stripe_js = true;
			}
		}

		if ( $needs_stripe_js ) {
			wp_enqueue_script( 'jws-stripe-js', 'https://js.stripe.com/v3/', array(), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
		}

		wp_enqueue_script(
			'jws-payment',
			$base . 'js/jws-payment.js',
			$needs_stripe_js ? array( 'jquery', 'jws-stripe-js' ) : array( 'jquery' ),
			$js_ver,
			true
		);

		wp_localize_script(
			'jws-payment',
			'jws_payment',
			array(
				'ajax_url'    => admin_url( 'admin-ajax.php' ),
				'nonce'       => wp_create_nonce( self::NONCE ),
				'publishable' => $needs_stripe_js ? $stripe['publishable'] : '',
				'country'     => $stripe['country'],
				'locale'      => strtolower( substr( get_locale(), 0, 2 ) ),
				'i18n'        => array(
					'generic'    => esc_html__( 'Something went wrong. Please try again.', 'jws_streamvid' ),
					'processing' => esc_html__( 'Processing…', 'jws_streamvid' ),
					'redirect'   => esc_html__( 'Taking you to the payment page…', 'jws_streamvid' ),
					'coupon'     => esc_html__( 'Please enter a coupon code.', 'jws_streamvid' ),
					'applying'   => esc_html__( 'Applying…', 'jws_streamvid' ),
				),
			)
		);
	}

	/* ---------------------------------------------------------------------- */
	/* Rendering                                                               */
	/* ---------------------------------------------------------------------- */

	public function render() {

		if ( ! Jws_Payment_Settings::is_enabled() ) {
			return $this->notice( esc_html__( 'The checkout is not switched on.', 'jws_streamvid' ) );
		}

		if ( ! is_user_logged_in() ) {
			return $this->notice(
				esc_html__( 'Please sign in to complete your purchase.', 'jws_streamvid' ),
				wp_login_url( self::with_app( self::page_url() ) ),
				esc_html__( 'Sign in', 'jws_streamvid' ),
				'jws-checkout-login'
			);
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $_GET['jws_payment'] ) ) {
			return $this->render_result();
		}

		$this->absorb_query_args();
		$this->absorb_app_flag();

		$cart = self::get_cart();

		if ( ! $cart ) {
			return $this->notice( esc_html__( 'There is nothing to pay for yet.', 'jws_streamvid' ), home_url( '/' ), esc_html__( 'Browse', 'jws_streamvid' ) );
		}

		$item = self::priced_item( $cart );

		if ( is_wp_error( $item ) ) {
			return $this->notice( $item->get_error_message(), home_url( '/' ), esc_html__( 'Browse', 'jws_streamvid' ) );
		}

		/* Nothing to charge: no method is needed, only a button that
		   completes the order. */
		$methods = Jws_Payment_Coupons::is_free( $item ) ? array() : self::methods_for( Jws_Payment_Settings::available_methods(), $item );

		if ( ! $methods && ! Jws_Payment_Coupons::is_free( $item ) ) {
			return $this->notice( esc_html__( 'No payment method is available right now. Please try again later.', 'jws_streamvid' ) );
		}

		ob_start();
		$this->render_checkout( $item, $methods );

		return ob_get_clean();
	}

	/**
	 * The methods that can take this particular purchase.
	 *
	 * available_methods() answers for the site — what the admin switched on,
	 * backed by a gateway that is configured. This answers for the thing in
	 * front of the buyer, which is a narrower question: a WooCommerce order is
	 * a single charge, so it cannot carry a plan that bills again next month.
	 * Offering it there would take the first payment and then quietly never
	 * take another.
	 */
	/**
	 * Whether a checkout method bills a renewing plan again by itself.
	 *
	 * WooCommerce never does; the gateways built on Jws_Payment_Gateway say
	 * so through renews(); Stripe and PayPal always do. A method that does
	 * not is sold a renewing plan as one paid term — see ajax_start().
	 */
	private static function method_renews( $method_key ) {

		$catalog = Jws_Payment_Settings::method_catalog();
		$gateway = isset( $catalog[ $method_key ] ) ? $catalog[ $method_key ]['gateway'] : '';

		if ( 'woocommerce' === $gateway ) {
			return false;
		}

		$extra = Jws_Payment_Gateways::get( $gateway );

		return $extra ? (bool) $extra::renews() : true;
	}

	/**
	 * Whether any method switched on for the site can take this item.
	 *
	 * Asked by Jws_Payment_Coupons::apply() before it accepts a code that
	 * makes the first period of a renewing plan free, so the buyer is told
	 * at once when no method can start such a plan, rather than after the
	 * code is on the cart.
	 */
	public static function has_method_for( array $item ) {
		return (bool) self::methods_for( Jws_Payment_Settings::available_methods(), $item );
	}

	private static function methods_for( array $methods, array $item ) {

		/*
		 * A free first period is only started by a gateway built for it.
		 * WooCommerce, Stripe and PayPal have no Jws_Payment_Gateway class
		 * here, and the classes that do answer through trials().
		 */
		if ( ! empty( $item['trial'] ) ) {
			foreach ( $methods as $key => $method ) {

				$extra = Jws_Payment_Gateways::get( $method['gateway'] );

				if ( ! $extra || ! $extra::trials() ) {
					unset( $methods[ $key ] );
				}
			}
		}

		if ( isset( $methods['woocommerce'] ) && ! Jws_Payment_Woocommerce::supports( $item ) ) {
			unset( $methods['woocommerce'] );
		}

		/* The same question for the gateways built on Jws_Payment_Gateway:
		   a currency the gateway cannot charge, or a billing period it
		   cannot express, is a button that could only fail. */
		foreach ( $methods as $key => $method ) {

			$extra = Jws_Payment_Gateways::get( $method['gateway'] );

			if ( $extra && is_wp_error( $extra::supports( $item ) ) ) {
				unset( $methods[ $key ] );
			}
		}

		return $methods;
	}

	private function render_checkout( array $item, array $methods ) {

		$wallet_keys = array( 'apple_pay', 'google_pay' );

		/*
		 * Whichever isn't a wallet starts checked — Apple Pay and Google Pay
		 * only know whether the browser can honestly offer them once Stripe
		 * says so client-side, so a wallet row starts hidden and unchecked
		 * regardless of catalog order, and JS only reveals it once
		 * canMakePayment() confirms it, never auto-checking it (see
		 * mountWallets() in the script). Card, PayPal, the hosted page —
		 * none of that applies, so the first of those is a default that is
		 * never wrong the moment the page renders.
		 */
		$non_wallet_methods = array_diff_key( $methods, array_flip( $wallet_keys ) );
		$default_method     = $non_wallet_methods ? array_key_first( $non_wallet_methods ) : '';

		/*
		 * The renewal lines are hidden for a method that does not renew
		 * (WooCommerce, Razorpay) by selectMethod() in the script, but only
		 * when the buyer picks a method. When such a method is already the
		 * one checked — often the only one on offer — the page has to open
		 * with them hidden, or it promises "Auto-renew" for a payment that
		 * never renews.
		 */
		$wc_first = $default_method && ! self::method_renews( $default_method );
		$description = Jws_Payment_Items::description( $item );
		$is_free     = Jws_Payment_Coupons::is_free( $item );

		if ( $is_free ) {
			$default_method = 'free';
		}
		?>
		<div class="jws-checkout"
			data-type="<?php echo esc_attr( $item['type'] ); ?>"
			data-item="<?php echo (int) $item['item_id']; ?>"
			data-label="<?php echo esc_attr( $item['label'] ); ?>"
			data-amount="<?php echo esc_attr( Jws_Payment_Stripe::minor_units( $item['amount'], $item['currency'] ) ); ?>"
			data-currency="<?php echo esc_attr( strtolower( $item['currency'] ) ); ?>"
			data-mode="<?php echo esc_attr( ! empty( $item['recurring'] ) ? 'subscription' : 'payment' ); ?>"
			data-default-method="<?php echo esc_attr( $default_method ); ?>">

			<div class="jws-checkout-pay">
				<h5><?php echo esc_html__( 'Payment', 'jws_streamvid' ); ?></h5>

				<?php if ( $is_free ) : ?>
					<p class="jws-checkout-free-note"><?php echo esc_html__( 'Your coupon covers the full price, so no payment is needed.', 'jws_streamvid' ); ?></p>
				<?php endif; ?>

				<?php if ( $methods ) : ?>
					<div class="jws-checkout-methods" role="radiogroup" aria-label="<?php echo esc_attr__( 'Payment method', 'jws_streamvid' ); ?>">
						<?php foreach ( $methods as $key => $method ) : ?>
							<?php $is_wallet = in_array( $key, $wallet_keys, true ); ?>
							<label class="jws-checkout-method" data-method="<?php echo esc_attr( $key ); ?>" data-renews="<?php echo self::method_renews( $key ) ? '1' : '0'; ?>" <?php echo $is_wallet ? 'hidden' : ''; ?>>
								<input type="radio" name="jws_pay_method" value="<?php echo esc_attr( $key ); ?>" <?php checked( ! $is_wallet && $key === $default_method ); ?> />
								<span class="jws-checkout-method-icon jws-checkout-method-icon--<?php echo esc_attr( $key ); ?><?php echo self::method_image_url( $key ) ? ' jws-checkout-method-icon--image' : ''; ?>"><?php self::method_icon( $key ); ?></span>
								<span class="jws-checkout-method-label"><?php echo esc_html( $method['label'] ); ?></span>
								<span class="jws-checkout-method-radio" aria-hidden="true"></span>
							</label>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>

				<p class="jws-checkout-error" role="alert" hidden></p>
			</div>

			<div class="jws-checkout-summary">
				<h5><?php echo esc_html__( 'Purchase summary', 'jws_streamvid' ); ?></h5>

				<div class="jws-checkout-line">
					<?php if ( ! empty( $item['meta']['thumbnail_id'] ) ) : ?>
						<div class="jws-checkout-thumb"><?php echo wp_get_attachment_image( (int) $item['meta']['thumbnail_id'], 'thumbnail' ); ?></div>
					<?php else : ?>
					<?php endif; ?>

					<div class="jws-checkout-line-text">
						<span class="jws-checkout-item"><?php echo esc_html( $item['label'] ); ?></span>
						<?php if ( 'rent' === $item['type'] && ! empty( $item['meta']['days'] ) ) : ?>
							<span class="jws-checkout-note">
								<?php
								printf(
									/* translators: %d: number of days the rental lasts. */
									esc_html( _n( 'Watch for %d day once you start.', 'Watch for %d days once you start.', (int) $item['meta']['days'], 'jws_streamvid' ) ),
									(int) $item['meta']['days']
								);
								?>
							</span>
						<?php endif; ?>
					</div>

					<?php /* The price before any coupon; the discount has its own line below. */ ?>
					<span class="jws-checkout-price"><?php echo esc_html( Jws_Payment_Items::format_price( ! empty( $item['coupon'] ) ? $item['coupon']['subtotal'] : $item['amount'], $item['currency'] ) ); ?></span>
				</div>

				<?php if ( $description ) : ?>
					<?php /* The level's description from Memberships > Settings >
					         Levels, images and all, so the buyer sees what the
					         plan gives them right next to what it costs. */ ?>
					<div class="jws-checkout-includes">
						<h6 class="jws-checkout-includes-title"><?php echo esc_html__( "What's included", 'jws_streamvid' ); ?></h6>
						<div class="jws-checkout-desc fs-small">
							<?php echo $description; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- passed through wp_kses_post() in Jws_Payment_Items::description(). ?>
						</div>
					</div>
				<?php endif; ?>

				<?php $this->render_coupon( $item ); ?>

				<?php if ( ! empty( $item['coupon'] ) ) : ?>
					<div class="jws-checkout-row jws-checkout-subtotal">
						<span><?php echo esc_html__( 'Subtotal', 'jws_streamvid' ); ?></span>
						<span><?php echo esc_html( Jws_Payment_Items::format_price( $item['coupon']['subtotal'], $item['currency'] ) ); ?></span>
					</div>
					<div class="jws-checkout-row jws-checkout-discount">
						<span>
							<?php
							printf(
								/* translators: %s: coupon code. */
								esc_html__( 'Discount (%s)', 'jws_streamvid' ),
								esc_html( strtoupper( $item['coupon']['code'] ) )
							);
							?>
						</span>
						<span>-<?php echo esc_html( Jws_Payment_Items::format_price( $item['coupon']['discount'], $item['currency'] ) ); ?></span>
					</div>
				<?php endif; ?>

				<div class="jws-checkout-total">
					<span><?php echo esc_html__( 'Total', 'jws_streamvid' ); ?></span>
					<strong><?php echo esc_html( Jws_Payment_Items::format_price( $item['amount'], $item['currency'] ) ); ?></strong>
				</div>

				<ul class="jws-checkout-notices">
					<?php if ( ! empty( $item['recurring'] ) ) : ?>
						<?php /* Every line below describes a plan that bills
						         itself. WooCommerce cannot do that, so picking
						         it hides them — see selectMethod() in the
						         script. */ ?>
						<li class="jws-checkout-notice--auto" <?php echo $wc_first ? 'hidden' : ''; ?>><?php echo esc_html__( 'Auto-renew. Cancel anytime.', 'jws_streamvid' ); ?></li>
						<li class="jws-checkout-notice--auto" <?php echo $wc_first ? 'hidden' : ''; ?>>
							<?php
							$period = Jws_Payment_Items::period_phrase( $item['period'], $item['cycle'] );

							if ( ! empty( $item['trial'] ) ) {
								printf(
									/* translators: 1: billing period, 2: price charged on every renewal. */
									esc_html__( 'Free for the first %1$s, then %2$s every %1$s.', 'jws_streamvid' ),
									esc_html( $period ),
									esc_html( Jws_Payment_Items::format_price( $item['renew'], $item['currency'] ) )
								);
							} elseif ( (float) $item['amount'] < (float) $item['renew'] ) {
								printf(
									/* translators: 1: price charged today, 2: billing period, 3: price charged on every renewal. */
									esc_html__( '%1$s for the first %2$s, then %3$s every %2$s.', 'jws_streamvid' ),
									esc_html( Jws_Payment_Items::format_price( $item['amount'], $item['currency'] ) ),
									esc_html( $period ),
									esc_html( Jws_Payment_Items::format_price( $item['renew'], $item['currency'] ) )
								);
							} else {
								printf(
									/* translators: 1: renewal price, 2: billing period. */
									esc_html__( 'Renews at %1$s every %2$s.', 'jws_streamvid' ),
									esc_html( Jws_Payment_Items::format_price( $item['renew'], $item['currency'] ) ),
									esc_html( $period )
								);
							}
							?>
						</li>
						<li class="jws-checkout-notice--auto" <?php echo $wc_first ? 'hidden' : ''; ?>>
							<?php
							printf(
								/* translators: %s: link to the subscriptions page. */
								wp_kses( __( 'Cancel or manage your subscription any time from <a href="%s">Subscription Management</a>.', 'jws_streamvid' ), array( 'a' => array( 'href' => array() ) ) ),
								esc_url( self::membership_url() )
							);
							?>
						</li>
					<?php else : ?>
						<li><?php echo esc_html__( 'One-time payment. No renewal.', 'jws_streamvid' ); ?></li>
					<?php endif; ?>
				</ul>

				<?php if ( isset( $methods['card'] ) ) : ?>
					<?php /* The card form — shown only while the Credit or
					         debit card row up in the Payment panel is the one
					         selected. Lives here rather than under that row
					         because this is where Pay Now is: fill it in and
					         the button to charge it is right there. */ ?>
					<div class="jws-checkout-card-inline" <?php echo 'card' === $default_method ? '' : 'hidden'; ?>>
						<div id="jws-card-element"></div>
					</div>
				<?php endif; ?>

				<?php
				/*
				 * One button either way, once there is at least one method:
				 * card, PayPal and the hosted page start selected and ready;
				 * Apple Pay and Google Pay start hidden and only become
				 * selected once the script confirms one is actually usable,
				 * at which point this same button is what charges it.
				 */
				?>
				<?php if ( $is_free ) : ?>
					<button type="button" class="jws-checkout-button jws-checkout-pay-button" id="jws-checkout-submit">
						<span class="jws-checkout-pay-icon" aria-hidden="true"></span>
						<span class="jws-checkout-pay-label"><?php echo esc_html__( 'Complete order', 'jws_streamvid' ); ?></span>
					</button>
				<?php elseif ( $methods ) : ?>
					<button type="button" class="jws-checkout-button jws-checkout-pay-button" id="jws-checkout-submit">
						<?php /* Matches whichever row is checked — empty here
						         only when that is a wallet, which starts
						         unselected until the script confirms one is
						         usable. selectMethod() in the script keeps
						         this in sync with every change after this. */ ?>
						<span class="jws-checkout-pay-icon" aria-hidden="true"><?php if ( $default_method ) { self::method_icon( $default_method ); } ?></span>
						<span class="jws-checkout-pay-label">
							<?php
							if ( ! empty( $item['trial'] ) ) {
								echo esc_html__( 'Start free period', 'jws_streamvid' );
							} else {
								printf(
									/* translators: %s: amount to pay. */
									esc_html__( 'Pay Now %s', 'jws_streamvid' ),
									esc_html( Jws_Payment_Items::format_price( $item['amount'], $item['currency'] ) )
								);
							}
							?>
						</span>
					</button>
				<?php endif; ?>
			</div>
		</div>

		<?php if ( isset( $methods['woocommerce'] ) ) : ?>
			<?php /* The store's checkout, shown over this page rather than
			         instead of it. Empty src and hidden until the button is
			         pressed: an iframe with a real URL here would load the
			         WooCommerce checkout — and fill a cart — for every buyer
			         who never picks it. */ ?>
			<div class="jws-wc-modal" id="jws-wc-modal" role="dialog" aria-modal="true"
				aria-label="<?php echo esc_attr__( 'Complete payment', 'jws_streamvid' ); ?>" hidden>

				<div class="jws-wc-modal-backdrop" data-close></div>

				<div class="jws-wc-modal-box">
					<div class="jws-wc-modal-header">
						<div>
							<div class="jws-wc-modal-title"><?php echo esc_html__( 'Complete payment', 'jws_streamvid' ); ?></div>
							<div class="jws-wc-modal-subtitle"><?php echo esc_html__( 'Secure checkout powered by WooCommerce', 'jws_streamvid' ); ?></div>
						</div>

						<button type="button" class="jws-wc-modal-close" data-close aria-label="<?php echo esc_attr__( 'Close', 'jws_streamvid' ); ?>">
							<svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden="true">
								<path d="M2 2l12 12M14 2L2 14" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" />
							</svg>
						</button>
					</div>

					<div class="jws-wc-modal-body">
						<iframe class="jws-wc-modal-frame" id="jws-wc-modal-frame" src="" title="<?php echo esc_attr__( 'WooCommerce checkout', 'jws_streamvid' ); ?>" allow="payment"></iframe>

						<div class="jws-wc-modal-loading">
							<span class="jws-wc-modal-spinner" aria-hidden="true"></span>
							<p><?php echo esc_html__( 'Loading secure checkout…', 'jws_streamvid' ); ?></p>
						</div>
					</div>
				</div>
			</div>
		<?php endif; ?>
		<?php
	}

	/**
	 * The coupon box: a field and Apply, or the applied code and Remove.
	 *
	 * Takes Paid Memberships Pro discount codes and WooCommerce coupons
	 * alike; Jws_Payment_Coupons decides which one a code is.
	 */
	private function render_coupon( array $item ) {

		if ( ! Jws_Payment_Coupons::is_enabled() ) {
			return;
		}

		$message = ! empty( $item['coupon_error'] ) ? $item['coupon_error'] : '';
		?>
		<div class="jws-checkout-coupon">
			<?php if ( ! empty( $item['coupon'] ) ) : ?>
				<div class="jws-checkout-coupon-applied">
					<span class="jws-checkout-coupon-code">
						<?php
						printf(
							/* translators: %s: coupon code. */
							esc_html__( 'Coupon %s applied', 'jws_streamvid' ),
							'<strong>' . esc_html( strtoupper( $item['coupon']['code'] ) ) . '</strong>'
						);
						?>
					</span>
					<button type="button" class="jws-checkout-coupon-remove"><?php echo esc_html__( 'Remove', 'jws_streamvid' ); ?></button>
				</div>
			<?php else : ?>
				<label class="screen-reader-text" for="jws-coupon-code"><?php echo esc_html__( 'Coupon code', 'jws_streamvid' ); ?></label>
				<div class="jws-checkout-coupon-form">
					<input type="text" id="jws-coupon-code" class="jws-checkout-coupon-input" placeholder="<?php echo esc_attr__( 'Coupon code', 'jws_streamvid' ); ?>" autocomplete="off" autocapitalize="characters" spellcheck="false" />
					<button type="button" class="jws-checkout-coupon-apply button-default"><?php echo esc_html__( 'Apply', 'jws_streamvid' ); ?></button>
				</div>
			<?php endif; ?>
			<p class="jws-checkout-coupon-message" role="alert" <?php echo $message ? '' : 'hidden'; ?>><?php echo esc_html( $message ); ?></p>
		</div>
		<?php
	}

	/**
	 * The full URL to a method's badge art, or '' if it has none.
	 *
	 * The catalog names the file (Jws_Payment_Settings::method_catalog()), so
	 * the Payment methods tab shows the same logo as this page. Card has none,
	 * because there is no single brand to badge a generic card with, so it
	 * keeps a plain glyph instead.
	 */
	private static function method_image_url( $key ) {
		return Jws_Payment_Settings::method_image_url( $key );
	}

	/**
	 * The icon for a payment method's radio row — and, copied by the script
	 * whenever that row is the one selected, for the Pay Now button too (see
	 * selectMethod() in jws-payment.js).
	 */
	private static function method_icon( $key ) {

		$url = self::method_image_url( $key );

		if ( $url ) {
			$catalog = Jws_Payment_Settings::method_catalog();
			$alt     = isset( $catalog[ $key ]['label'] ) ? $catalog[ $key ]['label'] : $key;

			printf(
				'<img src="%s" alt="%s" loading="lazy" />',
				esc_url( $url ),
				esc_attr( $alt )
			);
			return;
		}

		// card, and anything else the catalog adds later without artwork of
		// its own: a plain card glyph, since the label text already says
		// what it is.
		?>
		<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
			<rect x="2" y="5" width="20" height="14" rx="2" />
			<line x1="2" y1="10" x2="22" y2="10" />
		</svg>
		<?php
	}

	/**
	 * A decorative icon for the summary line when the item has no thumbnail.
	 *
	 * Only membership and coins land here — buy/rent/live carry a real poster
	 * (see the thumbnail branch above this call), so those never need one.
	 */
	private static function item_icon( $type ) {

		if ( 'membership' === $type ) {
			?>
			<svg viewBox="0 0 24 24" width="22" height="22" fill="currentColor" aria-hidden="true">
				<path d="M3 8l4 3 5-6 5 6 4-3-2 11H5L3 8zm2 13h14v2H5v-2z" />
			</svg>
			<?php
			return;
		}

		// coins
		?>
		<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
			<ellipse cx="12" cy="6" rx="7" ry="3" />
			<path d="M5 6v5c0 1.66 3.13 3 7 3s7-1.34 7-3V6" />
			<path d="M5 11v5c0 1.66 3.13 3 7 3s7-1.34 7-3v-5" />
		</svg>
		<?php
	}

	/** The page someone lands on after paying, or after backing out. */
	private function render_result() {

		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$state = sanitize_key( wp_unslash( $_GET['jws_payment'] ) );
		$token = isset( $_GET['order'] ) ? sanitize_text_field( wp_unslash( $_GET['order'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$order = $token ? self::find_by_token( $token ) : null;

		if ( ! $order || (int) $order->user_id !== get_current_user_id() ) {
			return $this->notice( esc_html__( 'We could not find that order.', 'jws_streamvid' ), home_url( '/' ), esc_html__( 'Browse', 'jws_streamvid' ) );
		}

		if ( 'cancelled' === $state || Jws_Payment_Orders::STATUS_COMPLETED !== $order->status ) {
			return $this->notice(
				esc_html__( 'The payment was not completed, so nothing has been charged.', 'jws_streamvid' ),
				self::page_url(),
				esc_html__( 'Try again', 'jws_streamvid' )
			);
		}

		self::clear_cart();

		$outcome = self::outcome( $order );
		$user    = get_userdata( $order->user_id );
		$paid_at = $order->paid_at ? $order->paid_at : $order->created_at;

		ob_start();
		?>
		<div class="jws-checkout jws-checkout--done">
			<div class="jws-checkout-summary jws-receipt">

				<div class="jws-receipt-head">
					<span class="jws-receipt-check" aria-hidden="true">
						<svg viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5" /></svg>
					</span>
					<h5><?php echo esc_html__( 'Payment complete', 'jws_streamvid' ); ?></h5>
					<p class="jws-receipt-sub">
						<?php
						printf(
							/* translators: %s: amount paid, already formatted. */
							esc_html__( 'Thanks — your payment of %s went through.', 'jws_streamvid' ),
							'<strong>' . esc_html( Jws_Payment_Items::format_price( $order->amount, $order->currency ) ) . '</strong>'
						);
						?>
					</p>
				</div>

				<?php /* What the money actually bought, in the buyer's terms. */ ?>
				<div class="jws-receipt-granted">
					<strong><?php echo esc_html( $outcome['title'] ); ?></strong>
					<?php if ( $outcome['detail'] ) : ?>
						<span><?php echo esc_html( $outcome['detail'] ); ?></span>
					<?php endif; ?>
				</div>

				<dl class="jws-receipt-rows">

					<div class="jws-receipt-row">
						<dt><?php echo esc_html__( 'Order', 'jws_streamvid' ); ?></dt>
						<dd><?php echo esc_html( $order->order_number ); ?></dd>
					</div>

					<div class="jws-receipt-row">
						<dt><?php echo esc_html__( 'Date', 'jws_streamvid' ); ?></dt>
						<dd><?php echo esc_html( date_i18n( get_option( 'date_format' ) . ', ' . get_option( 'time_format' ), strtotime( $paid_at ) ) ); ?></dd>
					</div>

					<div class="jws-receipt-row">
						<dt><?php echo esc_html__( 'Item', 'jws_streamvid' ); ?></dt>
						<dd><?php echo esc_html( $order->item_label ); ?></dd>
					</div>

					<div class="jws-receipt-row">
						<dt><?php echo esc_html__( 'Paid with', 'jws_streamvid' ); ?></dt>
						<dd><?php echo esc_html( self::method_label( $order ) ); ?></dd>
					</div>

					<?php if ( $user ) : ?>
						<div class="jws-receipt-row">
							<dt><?php echo esc_html__( 'Account', 'jws_streamvid' ); ?></dt>
							<dd><?php echo esc_html( $user->user_email ); ?></dd>
						</div>
					<?php endif; ?>

					<?php if ( $order->gateway_ref ) : ?>
						<?php /* The one string support will ask for; also what the
						         buyer can match against their card statement. */ ?>
						<div class="jws-receipt-row">
							<dt><?php echo esc_html__( 'Reference', 'jws_streamvid' ); ?></dt>
							<dd><code><?php echo esc_html( $order->gateway_ref ); ?></code></dd>
						</div>
					<?php endif; ?>
				</dl>

				<div class="jws-receipt-total">
					<span><?php echo esc_html__( 'Total paid', 'jws_streamvid' ); ?></span>
					<strong><?php echo esc_html( Jws_Payment_Items::format_price( $order->amount, $order->currency ) ); ?></strong>
				</div>

				<div class="jws-receipt-actions">
					<a class="jws-checkout-button button-default" href="<?php echo esc_url( self::destination( $order ) ); ?>">
						<?php echo esc_html( self::destination_label( $order ) ); ?>
					</a>
					<a class="jws-checkout-button button-custom jws-checkout-button--alt" href="<?php echo esc_url( self::with_app( home_url( '/' ), self::order_is_app( $order ) ) ); ?>">
						<?php echo esc_html__( 'Back to home', 'jws_streamvid' ); ?>
					</a>
				</div>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * What the buyer actually got, said the way they would say it.
	 *
	 * "Payment complete" tells someone their card worked. It does not tell them
	 * their coins have landed, when their rental runs out, or when they will be
	 * charged again — which is what they came to this page to find out.
	 *
	 * @return array title and detail, both already plain text.
	 */
	private static function outcome( $order ) {

		$meta = Jws_Payment_Orders::meta( $order );

		switch ( $order->type ) {

			case 'coins':
				$coins   = isset( $meta['coins'] ) ? (int) $meta['coins'] : 0;
				$balance = class_exists( 'Jws_Drama_Wallet' ) ? Jws_Drama_Wallet::balance( $order->user_id ) : null;

				return array(
					'title'  => sprintf(
						/* translators: %s: number of coins. */
						esc_html__( '%s coins added to your wallet', 'jws_streamvid' ),
						number_format_i18n( $coins )
					),
					'detail' => null === $balance ? '' : sprintf(
						/* translators: %s: the wallet balance after this purchase. */
						esc_html__( 'Your balance is now %s coins.', 'jws_streamvid' ),
						number_format_i18n( $balance )
					),
				);

			case 'membership':
				return array(
					'title'  => sprintf(
						/* translators: %s: membership level name. */
						esc_html__( '%s is active', 'jws_streamvid' ),
						$order->item_label
					),
					'detail' => self::renewal_sentence( $order ),
				);

			case 'rent':
				$days = isset( $meta['days'] ) ? (int) $meta['days'] : 0;

				return array(
					'title'  => esc_html__( 'Your rental is ready to watch', 'jws_streamvid' ),
					'detail' => $days
						? sprintf(
							/* translators: %d: number of days the rental lasts. */
							esc_html( _n( 'You have %d day to finish it once you start watching.', 'You have %d days to finish it once you start watching.', $days, 'jws_streamvid' ) ),
							$days
						)
						: '',
				);

			default:
				return array(
					'title'  => esc_html__( 'Added to your library', 'jws_streamvid' ),
					'detail' => esc_html__( 'Yours to watch any time, as often as you like.', 'jws_streamvid' ),
				);
		}
	}

	/** When a subscription bills next, when there is a subscription to ask. */
	private static function renewal_sentence( $order ) {

		if ( ! (int) $order->subscription_id ) {
			return '';
		}

		$subscription = Jws_Payment_Subscriptions::find( (int) $order->subscription_id );

		if ( ! $subscription || empty( $subscription->current_period_end ) ) {
			return '';
		}

		return sprintf(
			/* translators: 1: renewal amount, 2: date of the next payment. */
			esc_html__( 'Renews at %1$s on %2$s. You can cancel any time from your account.', 'jws_streamvid' ),
			Jws_Payment_Items::format_price( $subscription->amount, $subscription->currency ),
			date_i18n( get_option( 'date_format' ), strtotime( $subscription->current_period_end ) )
		);
	}

	/** How the payment was taken — "Credit or debit card · Stripe". */
	private static function method_label( $order ) {

		if ( 'free' === $order->gateway ) {
			$meta = Jws_Payment_Orders::meta( $order );

			return ! empty( $meta['coupon']['code'] )
				? sprintf(
					/* translators: %s: coupon code. */
					esc_html__( 'Coupon %s', 'jws_streamvid' ),
					strtoupper( $meta['coupon']['code'] )
				)
				: esc_html__( 'Coupon', 'jws_streamvid' );
		}

		$gateway = $order->gateway ? Jws_Payment_Settings::gateway_label( $order->gateway ) : '';
		$catalog = Jws_Payment_Settings::method_catalog();

		if ( isset( $catalog[ $order->method ] ) ) {
			$method = $catalog[ $order->method ]['label'];

			/* PayPal's method and gateway are the same word; saying it twice
			   reads like a mistake. */
			return $method === $gateway ? $gateway : $method . ' · ' . $gateway;
		}

		return $gateway ? $gateway : esc_html__( 'Card', 'jws_streamvid' );
	}

	/**
	 * What the button that leaves this page should say.
	 *
	 * "Continue" is a button that tells the buyer nothing about where it goes;
	 * every one of these knows exactly where it is sending them.
	 */
	private static function destination_label( $order ) {

		switch ( $order->type ) {

			case 'coins':
				return esc_html__( 'Go to my wallet', 'jws_streamvid' );

			case 'membership':
				return esc_html__( 'View my membership', 'jws_streamvid' );

			default:
				return esc_html__( 'Watch now', 'jws_streamvid' );
		}
	}

	private function notice( $message, $url = '', $label = '', $class = '' ) {

		ob_start();
		?>
		<div class="jws-checkout jws-checkout--notice">
			<p><?php echo esc_html( $message ); ?></p>
			<?php if ( $url && $label ) : ?>
				<a class="<?php echo esc_attr( trim( 'jws-checkout-button button-default ' . $class ) ); ?>" href="<?php echo esc_url( self::with_app( $url ) ); ?>"><?php echo esc_html( $label ); ?></a>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/* ---------------------------------------------------------------------- */
	/* AJAX                                                                    */
	/* ---------------------------------------------------------------------- */

	/**
	 * Turns the cart and a chosen method into a payment.
	 *
	 * Answers with either somewhere to go (the hosted pages) or a client secret
	 * (the card form and the wallet sheets, which never leave the site). Prices
	 * are read from resolve() and never from the request, so a tampered form
	 * cannot buy a $299 plan for a dollar.
	 */
	public function ajax_start() {

		$this->guard();

		$method_key = isset( $_POST['method'] ) ? sanitize_key( wp_unslash( $_POST['method'] ) ) : '';
		$methods    = Jws_Payment_Settings::available_methods();

		$cart = self::get_cart();

		if ( ! $cart ) {
			wp_send_json_error( array( 'message' => esc_html__( 'There is nothing to pay for.', 'jws_streamvid' ) ), 400 );
		}

		/* The coupon is checked again here, not trusted from the page: it
		   may have expired or run out since the page was drawn. */
		$item = self::priced_item( $cart, 0, false );

		if ( is_wp_error( $item ) ) {
			wp_send_json_error( array( 'message' => $item->get_error_message() ), 400 );
		}

		if ( ! empty( $item['coupon_error'] ) ) {
			wp_send_json_error( array( 'message' => $item['coupon_error'], 'reload' => true ), 200 );
		}

		if ( Jws_Payment_Coupons::is_free( $item ) ) {
			$this->complete_free( $item, $cart );
		}

		if ( ! isset( $methods[ $method_key ] ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'That payment method is not available.', 'jws_streamvid' ) ), 400 );
		}

		$usable = self::methods_for( $methods, $item );

		if ( ! isset( $usable[ $method_key ] ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'That payment method cannot be used for this purchase.', 'jws_streamvid' ) ), 400 );
		}

		$method  = $methods[ $method_key ];
		$gateway = $method['gateway'];

		/*
		 * WooCommerce cannot renew anything, so a plan bought through it is
		 * recorded as one paid term rather than as a subscription. This has to
		 * happen before the row is written, because `recurring` is what
		 * grant_membership() reads to decide whether the membership gets an end
		 * date — left true, PMPro would be handed a plan that never expires and
		 * a gateway that never bills again, which is permanent access for one
		 * payment.
		 */
		$term = null;

		/* The same holds for any gateway that does not renew by itself. */
		if ( ! self::method_renews( $method_key ) && ! empty( $item['recurring'] ) ) {
			$term = Jws_Payment_Woocommerce::term_for( $item );

			$item['recurring'] = false;
			$item['renew']     = $item['amount'];
		}

		/*
		 * The order is written before the gateway is called, and carries a copy
		 * of what was bought rather than a pointer to it, so a webhook can
		 * arrive before this request has even returned and still find a row to
		 * fulfil.
		 */
		/*
		 * A WooCommerce hand-off the buyer opened and walked away from leaves a
		 * pending row with no WooCommerce order behind it. Picking that one up
		 * again rather than writing another is what keeps one purchase to one
		 * line in the orders list, however many times the payment window is
		 * opened and closed. find_reusable() cannot match anything Stripe or
		 * PayPal wrote, so this costs them a lookup and changes nothing.
		 */
		$reuse = 'woocommerce' === $gateway
			? Jws_Payment_Orders::find_reusable(
				array(
					'user_id'  => get_current_user_id(),
					'type'     => $item['type'],
					'item_id'  => $item['item_id'],
					'method'   => $method_key,
					'amount'   => $item['amount'],
					'currency' => $item['currency'],
				)
			)
			: null;

		$order_id = $reuse ? (int) $reuse->id : Jws_Payment_Orders::create(
			array(
				'user_id'    => get_current_user_id(),
				'type'       => $item['type'],
				'item_id'    => $item['item_id'],
				'item_label' => $item['label'],
				'amount'     => $item['amount'],
				'currency'   => $item['currency'],
				'gateway'    => $gateway,
				'method'     => $method_key,
				'meta'       => array_merge(
					$item['meta'],
					array(
						'recurring'   => ! empty( $item['recurring'] ),
						'renew'       => $item['renew'],

						/* A free first period: nothing is charged at sign-up,
						   so the gateway's first charge is a renewal. */
						'trial'       => ! empty( $item['trial'] ),
						'period'      => $item['period'],
						'cycle'       => $item['cycle'],
						'fingerprint' => $item['fingerprint'],
						'return_to'   => isset( $cart['return_to'] ) ? $cart['return_to'] : '',
						'app'         => ! empty( $cart['app'] ),

						/* Set only for a renewing plan paid through
						   WooCommerce: how much time this one payment buys. */
						'term_cycle'  => $term ? $term['cycle'] : 0,
						'term_period' => $term ? $term['period'] : '',

						/* The code, the price before it and the discount.
						   Read by fulfilment to count the use. */
						'coupon'      => ! empty( $item['coupon'] ) ? $item['coupon'] : array(),
					)
				),
			)
		);

		/* A reused row may have been written with another code, or none,
		   at the same price. */
		if ( $reuse ) {
			Jws_Payment_Orders::merge_meta( $order_id, array( 'coupon' => ! empty( $item['coupon'] ) ? $item['coupon'] : array() ) );
		}

		if ( ! $order_id ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Could not start the purchase.', 'jws_streamvid' ) ), 500 );
		}

		$order = Jws_Payment_Orders::find( $order_id );

		if ( 'paypal' === $gateway ) {

			$url = ! empty( $item['recurring'] )
				? Jws_Payment_Paypal::create_subscription( $order, $item )
				: Jws_Payment_Paypal::create_order( $order );

			$this->send_redirect_or_fail( $url, $order_id );
		}

		if ( 'woocommerce' === $gateway ) {
			$this->send_redirect_or_fail( Jws_Payment_Woocommerce::checkout_url( $order, $item ), $order_id );
		}

		$extra = Jws_Payment_Gateways::get( $gateway );

		if ( $extra ) {
			$this->send_redirect_or_fail( $extra::start( $order, $item ), $order_id );
		}

		if ( 'redirect' === $method['flow'] ) {
			$this->send_redirect_or_fail( Jws_Payment_Stripe::checkout_session( $order, $item ), $order_id );
		}

		$intent = Jws_Payment_Stripe::intent( $order, $item );

		if ( is_wp_error( $intent ) ) {
			Jws_Payment_Orders::mark_failed( $order_id );
			wp_send_json_error( array( 'message' => $intent->get_error_message() ), 200 );
		}

		wp_send_json_success(
			array(
				'flow'         => 'elements',
				'token'        => $order->source_ref,
				'clientSecret' => $intent['client_secret'],
				'returnUrl'    => self::with_app(
					add_query_arg( array( Jws_Payment_Stripe::RETURN_VAR => $order->source_ref ), self::page_url() ),
					self::order_is_app( $order )
				),
			)
		);
	}

	/**
	 * Confirms an order the browser has just paid for.
	 *
	 * Stripe's own webhook is what really settles it, but on a site whose
	 * webhooks are slow — or not reachable at all, which is every local
	 * install — the buyer would otherwise be told nothing happened. This asks
	 * Stripe directly about that one order; mark_paid() makes it safe for both
	 * to arrive.
	 */
	public function ajax_settle() {

		$this->guard();

		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
		$order = $token ? self::find_by_token( $token ) : null;

		if ( ! $order || (int) $order->user_id !== get_current_user_id() ) {
			wp_send_json_error( array( 'message' => esc_html__( 'We could not find that order.', 'jws_streamvid' ) ), 404 );
		}

		$extra = Jws_Payment_Gateways::get( $order->gateway );

		if ( $extra ) {
			$paid = $extra::settle( $order );
		} elseif ( 'paypal' === $order->gateway ) {
			$paid = Jws_Payment_Paypal::settle( $order );
		} else {
			$paid = Jws_Payment_Stripe::settle( $order );
		}

		if ( ! $paid ) {
			wp_send_json_error( array( 'message' => esc_html__( 'The payment has not gone through yet.', 'jws_streamvid' ) ), 200 );
		}

		self::clear_cart();

		wp_send_json_success(
			array(
				'redirect' => self::with_app(
					add_query_arg( array( 'jws_payment' => 'done', 'order' => $token ), self::page_url() ),
					self::order_is_app( $order )
				),
			)
		);
	}

	/**
	 * An order a coupon has made free: written, settled and granted at once.
	 *
	 * Goes through the same ledger row and mark_paid() as a paid order, so
	 * fulfilment, the coupon's usage count, the PMPro invoice and the receipt
	 * page all work exactly as they do for money. apply() has already refused
	 * a free first payment on a plan that renews, so this is always a single
	 * purchase or a fixed term.
	 */
	private function complete_free( array $item, array $cart ) {

		$order_id = Jws_Payment_Orders::create(
			array(
				'user_id'    => get_current_user_id(),
				'type'       => $item['type'],
				'item_id'    => $item['item_id'],
				'item_label' => $item['label'],
				'amount'     => 0,
				'currency'   => $item['currency'],
				'gateway'    => 'free',
				'method'     => 'free',
				'meta'       => array_merge(
					$item['meta'],
					array(
						'recurring'   => false,
						'renew'       => 0,
						'period'      => $item['period'],
						'cycle'       => $item['cycle'],
						'fingerprint' => $item['fingerprint'],
						'return_to'   => isset( $cart['return_to'] ) ? $cart['return_to'] : '',
						'app'         => ! empty( $cart['app'] ),
						'term_cycle'  => 0,
						'term_period' => '',
						'coupon'      => $item['coupon'],
					)
				),
			)
		);

		if ( ! $order_id ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Could not start the purchase.', 'jws_streamvid' ) ), 500 );
		}

		Jws_Payment_Orders::mark_paid( $order_id );

		$order = Jws_Payment_Orders::find( $order_id );

		self::clear_cart();

		wp_send_json_success(
			array(
				'flow'     => 'redirect',
				'redirect' => self::with_app(
					add_query_arg( array( 'jws_payment' => 'done', 'order' => $order->source_ref ), self::page_url() ),
					self::order_is_app( $order )
				),
			)
		);
	}

	/** Both endpoints need the same two things to be true. */
	private function guard() {

		if ( ! Jws_Payment_Settings::is_enabled() ) {
			wp_send_json_error( array( 'message' => esc_html__( 'The checkout is not switched on.', 'jws_streamvid' ) ), 403 );
		}

		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Please sign in first.', 'jws_streamvid' ) ), 401 );
		}

		check_ajax_referer( self::NONCE, 'nonce' );
	}

	/** Sends the buyer to a gateway, or gives up cleanly if it refused. */
	private function send_redirect_or_fail( $url, $order_id ) {

		if ( is_wp_error( $url ) ) {
			Jws_Payment_Orders::mark_failed( $order_id );
			wp_send_json_error( array( 'message' => $url->get_error_message() ), 200 );
		}

		wp_send_json_success( array( 'flow' => 'redirect', 'redirect' => $url ) );
	}
}
