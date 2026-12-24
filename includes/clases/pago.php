<?php
/**
 * Places the notice on the order payment page.
 *
 * The checkout is not the only road to a paid order, and the other roads show
 * the customer no checkout page at all:
 *
 *  - WooCommerce 11.4 lets an AI assistant shop the store over the Universal
 *    Commerce Protocol. The assistant builds the cart and completes the checkout
 *    session, but it never pays: WooCommerce creates the order `pending` and
 *    hands it `get_checkout_payment_url()` for the buyer to follow. No checkout
 *    page is ever rendered, so the notice was never shown.
 *  - An order created in the admin and sent out to be paid reaches the same page
 *    by the same route, and was equally unseen.
 *
 * Both end up on the order payment page, which is the only screen the buyer does
 * open, so that is where the notice goes. The Commission's guidelines ask for the
 * notice to be shown prominently before the purchase is closed; on these two
 * routes the purchase closes here.
 *
 * It takes the placement, the display mode and the look of the checkout, because
 * it stands in for it: a shop that configured one has configured the other. What
 * it does not borrow is the wording of the record, which says where the notice
 * was really shown (see includes/clases/registro.php).
 *
 * @package APG_Legal_Guarantee_Notice
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whether the request being served is a call to the Universal Commerce Protocol.
 *
 * On a UCP purchase no checkout page is rendered, so the notice cannot have been
 * shown there, whatever the settings say. Detected by the route, the same way
 * WooCommerce does it in `StoreApi\Authentication::init()`. With plain
 * permalinks the route arrives in `?rest_route=`, so that is read too.
 *
 * @return bool
 */
function apg_guarantee_is_ucp_request() {
	if ( ! defined( 'REST_REQUEST' ) || true !== REST_REQUEST ) {
		return false;
	}

	$route = ( isset( $GLOBALS['wp'] ) && is_object( $GLOBALS['wp'] ) && isset( $GLOBALS['wp']->query_vars['rest_route'] ) ) ? (string) $GLOBALS['wp']->query_vars['rest_route'] : '';

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only reads which REST route the request points at; changes nothing.
	if ( '' === $route && isset( $_GET['rest_route'] ) && is_string( $_GET['rest_route'] ) ) {
		// `sanitize_text_field()` would wipe the %XX octets of the route; `wp_strip_all_tags()` keeps them.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Idem.
		$route = '/' . ltrim( rawurldecode( wp_strip_all_tags( wp_unslash( $_GET['rest_route'] ) ) ), '/' );
	}

	return 0 === stripos( $route, '/wc/ucp/' );
}

/**
 * Returns the order the payment page is being rendered for, or null.
 *
 * Read from `$wp->query_vars` the way `WC_Form_Handler::pay_action()` reads it,
 * so the two always agree on which order is being paid.
 *
 * @return WC_Order|null
 */
function apg_guarantee_get_pay_order() {
	global $wp;

	if ( ! function_exists( 'wc_get_order' ) || ! isset( $wp->query_vars['order-pay'] ) ) {
		return null;
	}

	$order_id = absint( $wp->query_vars['order-pay'] );

	if ( ! $order_id ) {
		return null;
	}

	$order = wc_get_order( $order_id );

	return $order instanceof WC_Order ? $order : null;
}

/**
 * Whether the notice has to be shown on the payment page of an order.
 *
 * An order that was already shown the notice at the checkout is left alone:
 * the buyer has seen it once, on the page where they accepted the purchase.
 *
 * @param WC_Order $order Order being paid.
 * @return bool
 */
function apg_guarantee_pay_notice_needed( $order ) {
	if ( ! $order instanceof WC_Order || ! apg_guarantee_checkout_enabled() ) {
		return false;
	}

	if ( '1' === (string) $order->get_meta( '_apg_guarantee_checkout_shown', true ) ) {
		return false;
	}

	if ( apg_guarantee_no_goods( 'checkout', $order ) || ! apg_guarantee_available() ) {
		return false;
	}

	return true;
}

/**
 * Prints the notice above the pay button, and records that it was shown.
 *
 * The record is written here, where the notice is printed, and not when the
 * payment goes through: what has to be provable is that the buyer was shown the
 * notice, which happens whether or not they end up paying. `_apg_guarantee_pay_recorded`
 * keeps a reloaded page from writing the note again.
 *
 * Hook: `woocommerce_pay_order_before_submit`.
 *
 * @return void
 */
function apg_guarantee_pay_notice() {
	$order = apg_guarantee_get_pay_order();

	if ( ! apg_guarantee_pay_notice_needed( $order ) ) {
		return;
	}

	// The order is passed on, so a shop that tells trade customers apart can hide
	// the notice here for them exactly as it does at the checkout.
	if ( ! apg_guarantee_show_notice( 'checkout', $order ) ) {
		apg_guarantee_notice_hidden( 'checkout', $order );

		return;
	}

	/** This action is documented in includes/clases/checkout.php */
	do_action( 'apg_guarantee_before_notice', 'checkout', $order, false );

	$settings = apg_guarantee_get_settings();

	echo '<div class="apg-guarantee-checkout apg-guarantee-pay">';
	apg_guarantee_print_placement( 'checkout', (string) $settings['checkout_display'] );
	echo '</div>';

	/** This action is documented in includes/clases/checkout.php */
	do_action( 'apg_guarantee_after_notice', 'checkout', $order, false );

	apg_guarantee_record_pay( $order, (string) $settings['checkout_display'] );
}
add_action( 'woocommerce_pay_order_before_submit', 'apg_guarantee_pay_notice' );

/**
 * Writes on the order that the notice was shown on its payment page.
 *
 * @param WC_Order $order   Order being paid.
 * @param string   $display How the notice was shown: `full` or the trigger.
 * @return void
 */
function apg_guarantee_record_pay( $order, $display ) {
	if ( ! apg_guarantee_order_note_enabled() || '1' === (string) $order->get_meta( '_apg_guarantee_pay_recorded', true ) ) {
		return;
	}

	$order->add_order_note(
		sprintf(
			/* translators: 1: two-letter language code, e.g. ES. 2: how it was shown. */
			__( 'EU legal guarantee notice shown on the order payment page, in %1$s: %2$s.', 'apg-legal-guarantee-notice' ),
			strtoupper( apg_guarantee_current_language() ),
			'full' === $display
				? __( 'the whole notice, on the page', 'apg-legal-guarantee-notice' )
				: __( 'a sentence that opens it on the first click', 'apg-legal-guarantee-notice' )
		)
	);
	$order->update_meta_data( '_apg_guarantee_pay_recorded', '1' );
	$order->save();
}
