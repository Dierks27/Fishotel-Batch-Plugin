<?php
/**
 * The daily limit counts BOXES, not orders (FisHotel_Delivery_Rules,
 * option fishotel_shipping_max_per_day, "Max per day" on the Delivery page).
 *
 *   php tests/daily-limit-boxes-test.php
 *
 * What counts: an order with a delivery day that is Processing, On hold or a
 * combined box (status fulfillment) — one box each. Not counted: an unpaid
 * (pending) order, one that has left (completed), a local pickup (it carries
 * no delivery day), an order inside a combined box (the box counts once),
 * and an order that joined the customer's box but is not combined with it
 * yet (_fishotel_piggyback_of): it goes in a box that is already counted —
 * unless the theme then did not put it in that box (_fishotel_not_boxed_noted),
 * or the order it joined is itself marked as joining another: then it is a box.
 *
 * A NEW order (a new box) is not offered a day that already holds its limit
 * of boxes; an order that JOINS a box adds none and keeps its day.
 *
 * CLI only. Every order number and day is invented.
 */

if ( 'cli' !== PHP_SAPI ) {
    exit;
}
require __DIR__ . '/lib/pickup-stubs.php';
fh_t_load( [ 'class-us-dates.php', 'class-delivery-rules.php', 'class-order-meta.php', 'class-holidays.php', 'class-pickup.php', 'class-woocommerce.php' ] );
class FH_T_Host {
    use FisHotel_WooCommerce;
    public function call( $name, ...$args ) {
        $m = new ReflectionMethod( $this, $name );
        $m->setAccessible( true );
        return $m->invokeArgs( $this, $args );
    }
}
$host = new FH_T_Host();

$D = '2026-12-10'; // Thursday delivery: the box ships Wednesday December 9

/** A shop with a limit of 5, Monday morning, delivery Tue/Wed/Thu. */
function world5() {
    fh_t_world( [ 'now' => '2026-12-07 09:00:00', 'options' => [ 'fishotel_shipping_max_per_day' => 5, 'fishotel_shipping_min_advance' => 1, 'fishotel_pickup_enabled' => '0' ] ] );
}
function booked( $ymd ) {
    FisHotel_Delivery_Rules::flush_booked_cache();
    return FisHotel_Delivery_Rules::booked_count( $ymd );
}
function box( $id, $day, $status = 'processing', array $more = [] ) {
    return new WC_Order( $id, $status, [ '_fishotel_shipping_date' => $day ] + $more );
}
function offered( $ymd ) {
    return in_array( $ymd, array_keys( $GLOBALS['host']->call( 'fishotel_get_available_shipping_dates' ) ), true );
}

section( 'What one box is' );
world5();
for ( $i = 1; $i <= 4; $i++ ) {
    box( 100 + $i, $D );
}
same( 'four paid orders, each its own box: 4', 4, booked( $D ) );
box( 110, $D, 'pending' );
same( 'an unpaid (pending) order adds nothing', 4, booked( $D ) );
box( 111, $D, 'completed' );
same( 'an order that has left (completed) adds nothing', 4, booked( $D ) );
new WC_Order( 113, 'processing', [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-12-09' ] );
same( 'a local pickup adds nothing (it carries no delivery day)', 4, booked( $D ) );
box( 112, $D, 'on-hold' );
same( 'an order on hold waiting for its payment to be confirmed is a box: 5', 5, booked( $D ) );

world5();
box( 201, $D, 'processing', [ '_fishotel_fulfilled_by_order' => '299' ] );
box( 202, $D, 'processing', [ '_fishotel_fulfilled_by_order' => '299' ] );
box( 299, $D, 'fulfillment' );
same( 'a combined box of two orders counts once', 1, booked( $D ) );

world5();
box( 301, $D );
box( 302, $D, 'on-hold', [ '_fishotel_piggyback_of' => '301' ] );
same( 'an order that joined a box, not combined yet: still one box', 1, booked( $D ) );
box( 303, $D, 'processing', [ '_fishotel_piggyback_of' => '301' ] );
same( '… and a second one joining the same box: still one box', 1, booked( $D ) );

world5();
box( 401, $D, 'processing', [ '_fishotel_fulfilled_by_order' => '499' ] );
box( 499, $D, 'fulfillment' );
box( 402, $D, 'on-hold', [ '_fishotel_piggyback_of' => '401' ] );
same( 'an order joining a combined box through one of its orders: one box', 1, booked( $D ) );
world5();
new WC_Order( 411, 'processing', [ '_fishotel_fulfilled_by_order' => '419' ] ); // in the box, its own day cleared (as the theme does)
box( 419, $D, 'fulfillment' );
box( 412, $D, 'on-hold', [ '_fishotel_piggyback_of' => '411' ] );
same( '… also when that order keeps no day of its own while it is in the box', 1, booked( $D ) );
world5();
new WC_Order( 421, 'cancelled', [ '_fishotel_fulfilled_by_order' => '429' ] );
box( 429, $D, 'fulfillment' );
box( 422, $D, 'processing', [ '_fishotel_piggyback_of' => '421' ] );
same( '… but not when that order was cancelled: the joining order is a box of its own', 2, booked( $D ) );

world5();
box( 501, '2026-12-09' );
box( 502, $D, 'processing', [ '_fishotel_piggyback_of' => '501' ] );
same( 'an order marked as joining a box with ANOTHER day ships in a box of its own: counted', 1, booked( $D ) );
world5();
box( 503, $D, 'processing', [ '_fishotel_piggyback_of' => '9999' ] );
same( 'an order whose box is gone (not open any more) ships on its own: counted', 1, booked( $D ) );
world5();
box( 504, $D, 'completed' );
box( 505, $D, 'processing', [ '_fishotel_piggyback_of' => '504' ] );
same( 'an order whose box has already left: counted', 1, booked( $D ) );

world5();
box( 511, $D );
box( 512, $D, 'processing', [ '_fishotel_piggyback_of' => '511', '_fishotel_not_boxed_noted' => '1' ] );
same( 'an order marked as joining a box but then not put in it (staff were told) ships in a box of its own: counted', 2, booked( $D ) );
world5();
for ( $i = 1; $i <= 4; $i++ ) {
    box( 520 + $i, $D );
}
box( 525, $D, 'on-hold', [ '_fishotel_piggyback_of' => '521', '_fishotel_not_boxed_noted' => '1' ] );
fishotel_delivery_rules( true );
check( '… four boxes and one such order fill a day with a limit of 5', ! offered( $D ) );
world5();
box( 531, $D, 'processing', [ '_fishotel_piggyback_of' => '531' ] );
same( 'an order marked as joining itself is still one box', 1, booked( $D ) );
world5();
box( 541, $D, 'processing', [ '_fishotel_piggyback_of' => '542' ] );
box( 542, $D, 'processing', [ '_fishotel_piggyback_of' => '541' ] );
same( 'two orders each marked as joining the other: at least one box', true, booked( $D ) >= 1 );
world5();
box( 551, $D, 'processing', [ '_fishotel_fulfilled_by_order' => '559' ] );
box( 559, '2026-12-09', 'fulfillment' );
box( 552, $D, 'on-hold', [ '_fishotel_piggyback_of' => '551' ] );
same( 'an order joining through an order whose combined box ships on ANOTHER day: a box of its own on its day', 1, booked( $D ) );

section( 'The checkout, limit 5' );
world5();
for ( $i = 1; $i <= 5; $i++ ) {
    box( 600 + $i, $D );
}
fishotel_delivery_rules( true );
check( 'five boxes: Thu Dec 10 is not offered to a new order', ! offered( $D ) );
same( '… posting it is refused as fully booked', 'full', fishotel_delivery_rules()->why_not( $D )['code'] );
check( '… Wed Dec 9 still is', offered( '2026-12-09' ) );

world5();
for ( $i = 1; $i <= 4; $i++ ) {
    box( 700 + $i, $D );
}
box( 705, $D, 'on-hold', [ '_fishotel_piggyback_of' => '701' ] );
fishotel_delivery_rules( true );
same( 'four boxes and an order that joined one of them: 4 of 5', [ 'capacity' => 5, 'booked' => 4, 'remaining' => 1, 'full' => false ], fishotel_delivery_rules()->capacity_for( $D ) );
check( '… so Thu Dec 10 is still offered to a new order', offered( $D ) );

world5();
for ( $i = 1; $i <= 5; $i++ ) {
    box( 800 + $i, $D );
}
$o = box( 801, $D ); // the customer's own open box, one of the five
$o->customer_id = 81;
fishotel_delivery_rules( true );
$GLOBALS['fh_t']['user'] = 81;
$_POST = [ 'fishotel_shipping_date' => $D ];
// The order that joins the customer's box takes the box's day without asking the list:
// the day it inherits is accepted even when the day holds its limit of boxes.
class FisHotel_Reorder_Checkout_Lock {
    public static $day = '';
    public static function inherited_delivery_day() { return self::$day; }
    public static function anchor_order() { return null; }
}
FisHotel_Reorder_Checkout_Lock::$day = $D;
$host->fishotel_shipping_date_validate();
same( 'a full day: an order joining the customer\'s box on it is not refused', [], $GLOBALS['fh_t']['notices'] );
$_POST = [];

finish();
