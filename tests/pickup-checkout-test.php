<?php
/**
 * Local pickup (10.39): the checkout's two validators, the save and both
 * safety nets — the plugin's real methods (FisHotel_WooCommerce) run on a
 * stand-in checkout.
 *
 *   php tests/pickup-checkout-test.php
 *
 * CLI only. Every name, address and order number is invented.
 */

if ( 'cli' !== PHP_SAPI ) {
    exit;
}
require __DIR__ . '/lib/pickup-stubs.php';
// These cases are about this file's own rules, written for "now" = Tuesday 9 am with
// Thursday on offer. The rule that an order never ships on the day it is placed (10.41)
// has its own file, tests/fish-notice-test.php; here the notice is held at its default,
// 0 hours, so only the start of the ship day closes a day (hooks stay for the whole file).
add_filter( 'fishotel_fish_notice_hours', function () { return 0; } );
fh_t_load( [ 'class-us-dates.php', 'class-delivery-rules.php', 'class-order-meta.php', 'class-holidays.php', 'class-pickup.php', 'class-woocommerce.php' ] );

class FH_T_Host {
    use FisHotel_WooCommerce;
}
$host = new FH_T_Host();

/** A checkout world with the rates WooCommerce would have calculated (ours included when offered). */
function world( array $o = [] ) {
    $pkg          = fh_t_world( $o );
    $pkg          = FisHotel_Pickup::filter_packages( [ $pkg ] )[0];
    $pkg['rates'] = FisHotel_Pickup::filter_rates( $pkg['rates'], $pkg );
    WC()->shipping->packages = [ $pkg ];
    return $pkg;
}
function errors_of( $host ) {
    $e = new FH_T_Errors();
    $host->fishotel_shipping_date_validate_backup( [], $e );
    return $e->errors;
}

section( 'First validator: silent for a posted pickup (the rates of this request are not known yet)' );
world( [ 'chosen' => 'local_pickup:fishotel' ] );
$_POST = [ 'shipping_method' => [ 'local_pickup:fishotel' ], 'fishotel_shipping_date' => '' ];
$host->fishotel_shipping_date_validate();
same( 'no notice', [], $GLOBALS['fh_t']['notices'] );
world();
$_POST = [ 'shipping_method' => [ 'flat_rate:1' ], 'fishotel_shipping_date' => '' ];
$host->fishotel_shipping_date_validate();
same( 'shipped, no date: today\'s notice', [ [ 'error', 'Please select a delivery date.' ] ], $GLOBALS['fh_t']['notices'] );
world( [ 'options' => [ 'fishotel_pickup_enabled' => '0' ], 'zone_rates' => [ 'local_pickup:3' => 'local_pickup' ] ] );
$_POST = [ 'shipping_method' => [ 'local_pickup:3' ], 'fishotel_shipping_date' => '' ];
$host->fishotel_shipping_date_validate();
same( 'switch off: the zone\'s own pickup row is checked as today (a fish cart needs a delivery date)', [ [ 'error', 'Please select a delivery date.' ] ], $GLOBALS['fh_t']['notices'] );

section( 'Second validator: decides from the session' );
world( [ 'chosen' => 'flat_rate:1' ] );
$_POST = [ 'shipping_method' => [ 'local_pickup:fishotel' ], 'fishotel_shipping_date' => '2026-12-03' ];
same( 'posted pickup, shipping chosen (pickup no longer offered), a valid delivery weekday: the one error', [ 'shipping_method' => [ FisHotel_Pickup::NOT_AVAILABLE ] ], errors_of( $host ) );
same( '... and the page reloads', true, WC()->session->get( 'reload_checkout' ) );
world( [ 'chosen' => 'local_pickup:fishotel' ] );
$_POST = [ 'shipping_method' => [ 'local_pickup:fishotel' ], 'fishotel_shipping_date' => '' ];
same( 'pickup with no day', [ 'shipping_date' => [ 'Please select a pickup date.' ] ], errors_of( $host ) );
$_POST['fishotel_shipping_date'] = '2026-12-05';
same( 'a Saturday', [ 'shipping_date' => [ 'The selected pickup date is not available. Pickups are not possible on Saturdays — pickup days are Monday, Tuesday, Wednesday, Thursday, and Friday.' ] ], errors_of( $host ) );
$_POST['fishotel_shipping_date'] = '2026-12-04';
same( 'a Friday pickup: fine (no delivery rule is asked)', [], errors_of( $host ) );
same( 'no reload', null, WC()->session->get( 'reload_checkout' ) );
world( [ 'chosen' => 'local_pickup:fishotel', 'cart' => [ 20 ] ] );
$_POST = [ 'shipping_method' => [ 'local_pickup:fishotel' ], 'fishotel_shipping_date' => '' ];
same( 'a dry-goods pickup needs a day too', [ 'shipping_date' => [ 'Please select a pickup date.' ] ], errors_of( $host ) );
world( [ 'cart' => [ 20 ] ] );
$_POST = [ 'shipping_method' => [ 'flat_rate:1' ], 'fishotel_shipping_date' => '' ];
same( 'dry goods shipped: no date, as today', [], errors_of( $host ) );
world();
$_POST = [ 'shipping_method' => [ 'flat_rate:1' ], 'fishotel_shipping_date' => '2026-12-04' ];
same( 'shipped on a Friday: today\'s delivery refusal', [ 'shipping_date' => [ 'The selected delivery date is not available. We don\'t deliver on Fridays — delivery days are Tuesday, Wednesday, and Thursday.' ] ], errors_of( $host ) );
world();
$_POST = [ 'shipping_method' => [ 'flat_rate:1' ], 'fishotel_shipping_date' => '' ];
$host->fishotel_shipping_date_validate();
same( 'the same sentence is not listed twice', [], errors_of( $host ) );

section( 'Switched off while a pickup checkout was open (integration walk, row 21)' );
// The page still posts our own rate id, which only a page drawn with pickup on can post; WooCommerce has swapped it
// for the shipping rate. Without this, a valid delivery weekday would place the order as shipped at the shipping price.
world( [ 'options' => [ 'fishotel_pickup_enabled' => '0' ], 'chosen' => 'flat_rate:1' ] );
$_POST = [ 'shipping_method' => [ 'local_pickup:fishotel' ], 'fishotel_shipping_date' => '2026-12-03' ];
$host->fishotel_shipping_date_validate();
same( 'first validator: silent (the second decides)', [], $GLOBALS['fh_t']['notices'] );
same( 'second validator: the one error', [ 'shipping_method' => [ FisHotel_Pickup::NOT_AVAILABLE ] ], errors_of( $host ) );
same( '... and the page reloads', true, WC()->session->get( 'reload_checkout' ) );
world( [ 'options' => [ 'fishotel_pickup_enabled' => '0' ], 'zone_rates' => [ 'local_pickup:3' => 'local_pickup' ], 'chosen' => 'local_pickup:3' ] );
$_POST = [ 'shipping_method' => [ 'local_pickup:3' ], 'fishotel_shipping_date' => '2026-12-03' ];
same( 'switched off all along: the zone\'s own pickup row is judged as today', [], errors_of( $host ) );
same( '... no reload', null, WC()->session->get( 'reload_checkout' ) );

section( 'Saving: each way writes its own keys and deletes the other\'s' );
world();
$o = new WC_Order( 801, 'pending', [ '_fishotel_shipping_date' => '2026-12-03' ] );
$o->ship_lines = [ new FH_T_Ship_Line( 'local_pickup', 'Local pickup' ) ];
$_POST = [ 'fishotel_shipping_date' => '2026-12-04' ];
$host->fishotel_shipping_date_create_order( $o, [] );
same( 'pickup: marker + day, no delivery date (a resumed order loses the first way\'s key)', [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-12-04' ], $o->meta );
$o = new WC_Order( 802, 'pending', [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-12-04' ] );
$o->ship_lines = [ new FH_T_Ship_Line( 'flat_rate', 'UPS Next Day Air', 59.99 ) ];
$_POST = [ 'fishotel_shipping_date' => '2026-12-03' ];
$host->fishotel_shipping_date_create_order( $o, [] );
same( 'shipped: the delivery date, the pickup keys gone (the other direction)', [ '_fishotel_shipping_date' => '2026-12-03' ], $o->meta );
$o = new WC_Order( 803, 'pending' );
$o->ship_lines = [ new FH_T_Ship_Line( 'flat_rate', 'UPS Next Day Air', 59.99 ) ];
$host->fishotel_shipping_date_create_order( $o, [] );
same( 'shipped otherwise unchanged', [ '_fishotel_shipping_date' => '2026-12-03' ], $o->meta );
world( [ 'options' => [ 'fishotel_pickup_enabled' => '0' ] ] );
$o = new WC_Order( 804, 'pending' );
$o->ship_lines = [ new FH_T_Ship_Line( 'local_pickup', 'Local pickup' ) ];
$_POST = [ 'fishotel_shipping_date' => '2026-12-03' ];
$host->fishotel_shipping_date_create_order( $o, [] );
same( 'switch off: a zone pickup line is saved exactly as today', [ '_fishotel_shipping_date' => '2026-12-03' ], $o->meta );
world();
$o = new WC_Order( 805, 'processing', [ '_fishotel_shipping_date' => '2026-12-03' ] );
$o->ship_lines = [ new FH_T_Ship_Line( 'local_pickup', 'Local pickup' ) ];
$_POST = [ 'fishotel_shipping_date' => '2026-12-04' ];
$host->fishotel_shipping_date_save( 805 );
same( 'the fallback writer follows the same rule', [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-12-04' ], $o->meta );

section( 'First safety net (checkout): a pickup with no day is held — never "no delivery date"' );
world();
$o = new WC_Order( 806, 'processing', [ '_fishotel_pickup' => '1' ] );
$o->items = [ new FH_T_Item( 1, 'Test Clownfish', 1, 10 ) ];
$host->fishotel_shipping_date_safety_net( 806 );
same( 'on hold', 'on-hold', $o->status );
same( 'the admin e-mail', '[FisHotel] Order #806 held — missing pickup date', $GLOBALS['fh_t']['mail'][0]['subject'] ?? '' );
check( 'no delivery-date wording anywhere', false === strpos( json_encode( [ $o->notes, $GLOBALS['fh_t']['mail'] ] ), 'delivery date' ) );
world();
$o = new WC_Order( 807, 'processing' );
$o->ship_lines = [ new FH_T_Ship_Line( 'local_pickup', 'Local pickup' ) ];
$o->meta[ '_fishotel_pickup_date' ] = '2026-12-04';
$o->items = [ new FH_T_Item( 1, 'Test Clownfish', 1, 10 ) ];
$host->fishotel_shipping_date_safety_net( 807 );
same( 'a pickup with its day: untouched, no e-mail', [ 'processing', [] ], [ $o->status, $GLOBALS['fh_t']['mail'] ] );
same( 'a pickup known by its line gets the marker', '1', $o->meta['_fishotel_pickup'] ?? '' );
world();
$o = new WC_Order( 808, 'processing' );
$o->items = [ new FH_T_Item( 1, 'Test Clownfish', 1, 10 ) ];
$host->fishotel_shipping_date_safety_net( 808 );
same( 'a shipped fish order with no date: today\'s hold', '[FisHotel] Order #808 held — missing delivery date', $GLOBALS['fh_t']['mail'][0]['subject'] ?? '' );

section( 'Second safety net (status change): no day = hold; paid late = a note and an e-mail, no hold' );
world();
$o = new WC_Order( 809, 'processing', [ '_fishotel_pickup' => '1' ] );
$host->fishotel_shipping_date_status_check( 809 );
same( 'no day: held', [ 'on-hold', '[FisHotel] Order #809 held — missing pickup date' ], [ $o->status, $GLOBALS['fh_t']['mail'][0]['subject'] ?? '' ] );
world();
$o = new WC_Order( 810, 'processing', [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-11-30' ] );
$host->fishotel_shipping_date_status_check( 810 );
same( 'paid after its day: still processing', 'processing', $o->status );
same( '... the e-mail', '[FisHotel] Order #810 paid late — confirm the pickup day with the customer', $GLOBALS['fh_t']['mail'][0]['subject'] ?? '' );
check( '... and a note naming the day', false !== strpos( implode( ' ', $o->notes ), '11-30-26' ) );
world();
$o = new WC_Order( 811, 'processing', [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-12-01' ] );
$host->fishotel_shipping_date_status_check( 811 );
same( 'paid on the day itself (inside the notice): paid late', 1, count( $GLOBALS['fh_t']['mail'] ) );
world();
$o = new WC_Order( 812, 'processing', [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-12-02' ] );
$host->fishotel_shipping_date_status_check( 812 );
same( 'paid in time: nothing', [ [], [] ], [ $GLOBALS['fh_t']['mail'], $o->notes ] );
world();
$o = new WC_Order( 813, 'completed', [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-11-28' ] );
$host->fishotel_shipping_date_status_check( 813 );
same( 'completed after the day (collected): nothing', [ [], [] ], [ $GLOBALS['fh_t']['mail'], $o->notes ] );
world();
$o = new WC_Order( 814, 'processing', [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-11-30' ] );
$o->created_via = 'admin';
$host->fishotel_shipping_date_status_check( 814 );
same( 'a pickup made by hand is not "paid late"', [], $GLOBALS['fh_t']['mail'] );
world();
$o = new WC_Order( 815, 'processing', [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-11-30', '_fishotel_shipping_date_checked' => '1' ] );
$host->fishotel_shipping_date_status_check( 815 );
same( 'once per order', [], $GLOBALS['fh_t']['mail'] );
world();
// Review (checkout and privacy), finding 1: a pickup that arrived by a side door (the Store API) had no marker,
// so after the one-time tidy it was on no list. Net 2 now writes the marker as net 1 does.
$o = new WC_Order( 816, 'processing' );
$o->ship_lines  = [ new FH_T_Ship_Line( 'local_pickup', 'Local pickup' ) ];
$o->created_via = 'store-api';
$host->fishotel_shipping_date_status_check( 816 );
same( 'a pickup known only by its line, no day: held AND marked, so it is in "No day chosen"', [ 'on-hold', '1' ], [ $o->status, (string) $o->get_meta( '_fishotel_pickup' ) ] );
world();
$o = new WC_Order( 817, 'processing', [ '_fishotel_pickup_date' => '2026-12-04' ] );
$o->ship_lines = [ new FH_T_Ship_Line( 'local_pickup', 'Local pickup' ) ];
$host->fishotel_shipping_date_status_check( 817 );
same( '... with a day: marked too', '1', (string) $o->get_meta( '_fishotel_pickup' ) );

finish();
