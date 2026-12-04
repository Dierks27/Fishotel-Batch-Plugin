<?php
/**
 * The delivery day the checkout takes from a logged-in customer's open
 * order is the day the theme says their box will keep (works with theme
 * 1.34.1) — the plugin's real methods (FisHotel_WooCommerce) run on a
 * stand-in checkout.
 *
 *   php tests/combined-box-day-test.php
 *
 * The theme puts a customer's next order in the box their open orders
 * share, and knows which day that box keeps. The plugin asks the theme for
 * that one day (FisHotel_Reorder_Checkout_Lock::inherited_delivery_day())
 * instead of working a day out for itself, so the day on the theme's card,
 * the hidden day field and the day the validators accept are one and the
 * same. When the theme hands over no day (no open order, a box that has
 * shipped, a day that has passed) the customer gets the ordinary picker.
 * Next to an older theme without that answer nothing changes
 * (tests/open-order-login-test.php).
 *
 * CLI only. Every name, address, day and order number is invented.
 */

if ( 'cli' !== PHP_SAPI ) {
    exit;
}
// The whole re-order lock is a constant: this file runs itself a second time with it set.
if ( getenv( 'FH_T_LOCK_OFF' ) ) {
    define( 'FISHOTEL_REORDER_CHECKOUT_LOCK_OFF', true );
}
require __DIR__ . '/lib/pickup-stubs.php';
fh_t_load( [ 'class-us-dates.php', 'class-delivery-rules.php', 'class-order-meta.php', 'class-holidays.php', 'class-pickup.php', 'class-woocommerce.php' ] );

class FH_T_Host {
    use FisHotel_WooCommerce;
}
$host = new FH_T_Host();

/** The theme's own look-up: it finds the customer's newest open order, whose own day is Thursday, December 10. */
$GLOBALS['fh_asked'] = [];
function fishotel_get_open_unshipped_order_for_customer( $who ) {
    $GLOBALS['fh_asked'][] = $who;
    return 7 === (int) $who ? new WC_Order( 7203, 'processing', [ '_fishotel_shipping_date' => '2026-12-10' ] ) : null;
}
/** The theme (1.34.1): the card's order, and the one day the customer's box will keep. */
class FisHotel_Reorder_Checkout_Lock {
    public static $anchor = null;
    public static $day    = '';
    public static $asked  = 0;
    public static function anchor_order() { return self::$anchor; }
    public static function inherited_delivery_day() { self::$asked++; return self::$day; }
}

/** A checkout on Tuesday, December 1, 2026 (delivery days Tuesday to Thursday, two days of notice), one fish in the cart. */
function at_checkout( $user, $theme_day ) {
    fh_t_world( [ 'options' => [ 'fishotel_pickup_enabled' => '0' ] ] );
    $GLOBALS['fh_t']['user']                = (int) $user;
    $GLOBALS['fh_asked']                    = [];
    FisHotel_Reorder_Checkout_Lock::$day    = $theme_day;
    FisHotel_Reorder_Checkout_Lock::$asked  = 0;
    FisHotel_Reorder_Checkout_Lock::$anchor = '' !== $theme_day || 7 === (int) $user ? new WC_Order( 7203, 'processing', [ '_fishotel_shipping_date' => '2026-12-10' ] ) : null;
}
function field( $host ) {
    ob_start();
    $host->fishotel_shipping_date_field( new FH_T_Checkout() );
    return (string) ob_get_clean();
}
function first_validator( $host, $date ) {
    $GLOBALS['fh_t']['notices'] = [];
    $_POST                      = [ 'shipping_method' => [ 'flat_rate:1' ], 'fishotel_shipping_date' => $date ];
    $host->fishotel_shipping_date_validate();
    return $GLOBALS['fh_t']['notices'];
}

if ( getenv( 'FH_T_LOCK_OFF' ) ) {
    section( 'The whole re-order lock is switched off (FISHOTEL_REORDER_CHECKOUT_LOCK_OFF)' );
    at_checkout( 7, '2026-12-04' );
    same( 'no day is taken from the open order, whatever the theme would hand over', '', $host->fishotel_pickup_inherited_date() );
    same( 'the theme is not asked for a day', 0, FisHotel_Reorder_Checkout_Lock::$asked );
    check( 'the ordinary day picker is printed', false !== strpos( field( $host ), '<select name="fishotel_shipping_date"' ) );
    finish();
}

section( 'Logged in; the newest open order\'s own day is December 10, the box it will share keeps Friday, December 4' );
at_checkout( 7, '2026-12-04' );
same( 'the day taken from the open order is the box\'s day, as the theme gives it', '2026-12-04', $host->fishotel_pickup_inherited_date() );
same( 'the hidden day field carries that same day', '<input type="hidden" name="fishotel_shipping_date" value="2026-12-04" />', field( $host ) );
same( 'that day is accepted although the picker would not offer a Friday', [], first_validator( $host, '2026-12-04' ) );
check( 'the open order\'s own day is not accepted past the delivery rules as "the inherited day"', '2026-12-10' !== $host->fishotel_pickup_inherited_date() );

section( 'Logged in; the theme hands over no day (the box\'s day has passed, or the box has shipped)' );
at_checkout( 7, '' );
same( 'no day is taken from the open order', '', $host->fishotel_pickup_inherited_date() );
$html = field( $host );
check( 'the ordinary day picker is printed, no hidden day field', false !== strpos( $html, '<select name="fishotel_shipping_date"' ) && false === strpos( $html, 'type="hidden" name="fishotel_shipping_date"' ), $html );
check( 'the open order\'s own day is nowhere in the field', false === strpos( $html, 'value="2026-12-10" />' ), $html );

section( 'Not logged in: the theme is not even asked' );
at_checkout( 0, '2026-12-04' );
same( 'no day is taken from any order', '', $host->fishotel_pickup_inherited_date() );
same( 'the theme was not asked for a day', 0, FisHotel_Reorder_Checkout_Lock::$asked );
same( 'and no order was looked up', [], $GLOBALS['fh_asked'] );
check( 'the ordinary day picker is printed', false !== strpos( field( $host ), '<select name="fishotel_shipping_date"' ) );

section( 'The whole re-order lock switched off' );
$out = [];
$rc  = 0;
exec( 'FH_T_LOCK_OFF=1 ' . escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' 2>&1', $out, $rc );
check( 'no day is handed over then (this file run again with the switch set)', 0 === $rc && false !== strpos( implode( "\n", $out ), 'the theme is not asked for a day' ), implode( "\n", array_slice( $out, -6 ) ) );

finish();
