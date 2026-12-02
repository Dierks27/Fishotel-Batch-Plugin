<?php
/**
 * Local pickup (10.39): the marker every plugin reads.
 *
 *   php tests/pickup-marker-test.php
 *
 * Order meta _fishotel_pickup = '1' and _fishotel_pickup_date (YYYY-MM-DD);
 * without the marker, a shipping line whose method is local_pickup or
 * pickup_location. CLI only.
 */

if ( 'cli' !== PHP_SAPI ) {
    exit;
}
require __DIR__ . '/lib/pickup-stubs.php';
fh_t_load( [ 'class-us-dates.php', 'class-delivery-rules.php', 'class-order-meta.php', 'class-holidays.php', 'class-pickup.php' ] );

section( 'fishotel_is_pickup_order()' );
fh_t_world();
$marked = new WC_Order( 601, 'processing', [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-12-04' ] );
$lp     = new WC_Order( 602, 'processing' );
$lp->ship_lines = [ new FH_T_Ship_Line( 'local_pickup', 'Local pickup' ) ];
$pl     = new WC_Order( 603, 'processing' );
$pl->ship_lines = [ new FH_T_Ship_Line( 'pickup_location', 'Pickup' ) ];
$ship   = new WC_Order( 604, 'processing', [ '_fishotel_shipping_date' => '2026-12-03' ] );
$ship->ship_lines = [ new FH_T_Ship_Line( 'flat_rate', 'UPS Next Day Air', 59.99 ) ];
$zero   = new WC_Order( 605, 'processing', [ '_fishotel_pickup' => '0' ] );
check( 'the marker', fishotel_is_pickup_order( $marked ) );
check( 'switch on: a local_pickup shipping line', fishotel_is_pickup_order( $lp ) );
check( 'switch on: a pickup_location shipping line (WooCommerce\'s other pickup id)', fishotel_is_pickup_order( $pl ) );
check( 'a shipped order is not', ! fishotel_is_pickup_order( $ship ) );
check( 'a marker that is not exactly "1" is not', ! fishotel_is_pickup_order( $zero ) );
check( 'an order id works too', fishotel_is_pickup_order( 601 ) );
check( 'nothing is not', ! fishotel_is_pickup_order( null ) );

// Review (nothing else changed), finding 1: the theme and Misc ask this function, and it counted a bare Local
// pickup line while Batch itself (handles()) did not: an existing order with a zone's Local pickup line changed in
// the theme and Misc the moment they were installed. The contract answer is now what Batch acts on.
fh_t_world( [ 'options' => [ 'fishotel_pickup_enabled' => '0' ] ] );
check( 'switch off: a bare Local pickup line is NOT a pickup to the other plugins either', ! fishotel_is_pickup_order( $lp ) && ! fishotel_is_pickup_order( $pl ) );
check( 'switch off: a marked pickup still is', fishotel_is_pickup_order( $marked ) );
fh_t_world();
FisHotel_Pickup::set_theme_ready( false );
check( 'old theme: a bare Local pickup line is not a pickup', ! fishotel_is_pickup_order( $lp ) );
FisHotel_Pickup::set_theme_ready( null );
fh_t_world();

section( 'fishotel_pickup_date()' );
same( 'the stored day', '2026-12-04', fishotel_pickup_date( $marked ) );
same( 'none', '', fishotel_pickup_date( $lp ) );
$bad = new WC_Order( 606, 'processing', [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => 'Friday' ] );
same( 'not a date: none', '', fishotel_pickup_date( $bad ) );
same( 'a shipped order\'s delivery date is never a pickup date', '', fishotel_pickup_date( $ship ) );

section( 'What Batch acts on: the marker always; a shipping line only once pickup is switched on' );
check( 'switch on: the marker', FisHotel_Pickup::handles( $marked ) );
check( 'switch on: a pickup line', FisHotel_Pickup::handles( $lp ) );
fh_t_world( [ 'options' => [ 'fishotel_pickup_enabled' => '0' ] ] );
check( 'switch off: an order known only by its line is left as today', ! FisHotel_Pickup::handles( $lp ) );
check( 'switch off: a marked pickup is still a pickup (it stays on the list)', FisHotel_Pickup::handles( $marked ) );
fh_t_world( [ 'unset' => [ 'fishotel_pickup_enabled' ] ] );
check( 'switch never saved = off', ! FisHotel_Pickup::enabled() );

section( 'Switch on beside theme 1.32.1: an order known only by its line is left as today (one gate)' );
// Integration walk, install check (b): with the switch ticked and the old theme, order #34185 (a Local pickup
// line and a delivery date) was drawn as a pickup with "No pickup day chosen", and pressing Update deleted its
// delivery date and wrote the marker - a pickup made while the theme gate failed.
fh_t_world();
FisHotel_Pickup::set_theme_ready( false );
check( 'theme not ready: a pickup line alone is not acted on', ! FisHotel_Pickup::handles( $lp ) );
check( 'theme not ready: a marked pickup is still a pickup (it stays on the list)', FisHotel_Pickup::handles( $marked ) );
FisHotel_Pickup::set_theme_ready( true );
check( 'theme ready: a pickup line is acted on', FisHotel_Pickup::handles( $lp ) );
FisHotel_Pickup::set_theme_ready( null );

section( 'Pickup ids' );
foreach ( [ 'local_pickup:fishotel' => true, 'local_pickup:3' => true, 'pickup_location:0' => true, 'local_pickup' => true, 'flat_rate:1' => false, '' => false, 'free_shipping:2' => false ] as $id => $want ) {
    same( "'$id'", $want, FisHotel_Pickup::is_pickup_id( $id ) );
}

finish();
