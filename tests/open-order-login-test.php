<?php
/**
 * The delivery day of a customer's open order is used at the checkout only
 * when that customer is logged in (10.40.1) — the plugin's real methods
 * (FisHotel_WooCommerce) run on a stand-in checkout.
 *
 *   php tests/open-order-login-test.php
 *
 * The rule: an e-mail address typed into a form proves nothing. A visitor
 * who is not logged in is never asked about by e-mail, gets the ordinary
 * day picker, and no day of another order is put in the page or accepted
 * past the delivery rules. A logged-in customer with their own open order
 * gets exactly what they got before.
 *
 * CLI only. Every name, address, day and order number is invented.
 */

if ( 'cli' !== PHP_SAPI ) {
    exit;
}
require __DIR__ . '/lib/pickup-stubs.php';
fh_t_load( [ 'class-us-dates.php', 'class-delivery-rules.php', 'class-order-meta.php', 'class-holidays.php', 'class-pickup.php', 'class-woocommerce.php' ] );

class FH_T_Host {
    use FisHotel_WooCommerce;
}
$host = new FH_T_Host();

/**
 * The theme's look-up, as theme 1.34.0 answers it. (Theme 1.34.1 answers
 * for an account id only; this plugin asks by account id next to either.)
 */
$GLOBALS['fh_asked'] = [];
$GLOBALS['fh_open']  = [];
function fishotel_get_open_unshipped_order_for_customer( $who ) {
    $GLOBALS['fh_asked'][] = $who;
    $key = is_numeric( $who ) ? 'id:' . (int) $who : 'email:' . strtolower( (string) $who );
    return $GLOBALS['fh_open'][ $key ] ?? null;
}
/** The theme's card: on the page only when the theme itself found an open order. */
class FisHotel_Reorder_Checkout_Lock {
    public static $anchor = null;
    public static function anchor_order() { return self::$anchor; }
}

/**
 * A checkout on Tuesday, December 1, 2099 (delivery days Tuesday to Thursday,
 * two days of notice) with one fish in the cart. $user = the logged-in
 * account id, 0 for a visitor who is not logged in. $email = the e-mail
 * WooCommerce holds for this visitor. The open orders: #7101 of account 7,
 * #7102 placed without an account by guest@example.test — both for Friday,
 * December 4, a day the picker never offers (so the day in a page can only
 * come from the open order). The year is far ahead on purpose: the plugin
 * only takes an open order's day that has not passed by the real clock, so
 * a day in 2026 made this file fail once that day had passed.
 */
function at_checkout( $user, $email ) {
    fh_t_world( [ 'now' => '2099-12-01 09:00:00', 'options' => [ 'fishotel_pickup_enabled' => '0' ] ] );
    $GLOBALS['fh_t']['user'] = (int) $user;
    WC()->customer->email    = $email;
    $GLOBALS['fh_asked']     = [];
    $GLOBALS['fh_open']      = [
        'id:7'                     => new WC_Order( 7101, 'processing', [ '_fishotel_shipping_date' => '2099-12-04' ] ),
        'email:guest@example.test' => new WC_Order( 7102, 'processing', [ '_fishotel_shipping_date' => '2099-12-04' ] ),
        'email:seven@example.test' => new WC_Order( 7101, 'processing', [ '_fishotel_shipping_date' => '2099-12-04' ] ),
    ];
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
function second_validator( $host, $date ) {
    $GLOBALS['fh_t']['notices'] = [];
    $_POST                      = [ 'shipping_method' => [ 'flat_rate:1' ], 'fishotel_shipping_date' => $date ];
    $e                          = new FH_T_Errors();
    $host->fishotel_shipping_date_validate_backup( [], $e );
    return $e->errors;
}
$friday = [ [ 'error', 'The selected delivery date is not available. We don\'t deliver on Fridays — delivery days are Tuesday, Wednesday, and Thursday.' ] ];

foreach ( [ 'guest@example.test' => 'a customer who ordered without an account', 'seven@example.test' => 'an account holder' ] as $email => $whose ) {
    section( "Not logged in, the session holds the e-mail of $whose with an open order" );
    at_checkout( 0, $email );
    same( 'no delivery day is taken from another order', '', $host->fishotel_pickup_inherited_date() );
    same( 'the look-up is never asked about an e-mail address', [], $GLOBALS['fh_asked'] );
    $html = field( $host );
    check( 'the ordinary day picker is printed', false !== strpos( $html, '<select name="fishotel_shipping_date"' ) && false !== strpos( $html, 'Select Delivery Day' ), $html );
    check( 'the other order\'s day is nowhere in the page', false === strpos( $html, '2099-12-04' ) && false === strpos( $html, 'December 4' ), $html );
    check( 'no hidden day field', false === strpos( $html, 'type="hidden" name="fishotel_shipping_date"' ), $html );
    same( 'that day, sent by hand, meets the ordinary delivery rules (first check)', $friday, first_validator( $host, '2099-12-04' ) );
    at_checkout( 0, $email );
    same( 'and the second check', [ 'shipping_date' => [ $friday[0][1] ] ], second_validator( $host, '2099-12-04' ) );
    same( 'still never asked about an e-mail address', [], $GLOBALS['fh_asked'] );
}

section( 'Logged in as account 7, who has open order #7101 for December 4 (exactly as before)' );
at_checkout( 7, 'seven@example.test' );
same( 'their open order\'s day is used', '2099-12-04', $host->fishotel_pickup_inherited_date() );
same( 'the look-up is asked about the account, once', [ 7 ], $GLOBALS['fh_asked'] );
$html = field( $host );
check( 'the day is shown, read-only, with the hidden field', false !== strpos( $html, '<input type="hidden" name="fishotel_shipping_date" value="2099-12-04" />' ) && false !== strpos( $html, 'Friday, December 4, 2099' ), $html );
check( 'no day picker', false === strpos( $html, '<select name="fishotel_shipping_date"' ), $html );
FisHotel_Reorder_Checkout_Lock::$anchor = $GLOBALS['fh_open']['id:7'];
same( 'with the theme\'s card on the page: only the hidden field', '<input type="hidden" name="fishotel_shipping_date" value="2099-12-04" />', field( $host ) );
FisHotel_Reorder_Checkout_Lock::$anchor = null;
same( 'the day is accepted although the picker would not offer it (first check)', [], first_validator( $host, '2099-12-04' ) );
at_checkout( 7, 'seven@example.test' );
same( 'and the second check', [], second_validator( $host, '2099-12-04' ) );

section( 'Logged in as account 8, whose e-mail is the one on another person\'s order placed without an account' );
at_checkout( 8, 'guest@example.test' );
same( 'that order is not theirs: no day is taken from it (as before)', '', $host->fishotel_pickup_inherited_date() );
same( 'the look-up is asked about account 8 only', [ 8 ], $GLOBALS['fh_asked'] );
check( 'the ordinary day picker is printed', false !== strpos( field( $host ), '<select name="fishotel_shipping_date"' ) );

finish();
