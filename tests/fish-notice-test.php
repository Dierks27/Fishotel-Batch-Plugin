<?php
/**
 * An order cannot ship on the day it is placed (10.41).
 *
 *   php tests/fish-notice-test.php
 *
 * The rule, in ONE place (FisHotel_Delivery_Rules): an order placed at
 * moment T may ship in a box on ship day S only when T is before S 00:00 in
 * the shop's time zone — the next day at the earliest, never the same day
 * (FISH_NOTICE_HOURS = 0 counted back from FISH_NOTICE_SHIP_DAY_TIME 00:00).
 * A box ships the day before its delivery day. A local pickup's day is its
 * own ship day. An order with no live fish is held to the same start of the
 * ship day. A stricter notice for fish can be set through one filter each:
 * fishotel_fish_notice_hours and fishotel_fish_notice_ship_day_time.
 *
 * Covered here: the rule itself (the minute before and after, the shop's
 * time zone against UTC, both daylight-saving changes, the two filters),
 * the ordinary list of delivery days for a new fish order, a stricter
 * "Min Advance Days" still winning, the checkout's day field and its
 * validator, local pickup with and without fish, and the pay page (an old
 * unpaid order never promised a box that ships too soon).
 *
 * CLI only. Every name, address, day and order number is invented.
 */

if ( 'cli' !== PHP_SAPI ) {
    exit;
}
require __DIR__ . '/lib/pickup-stubs.php';
fh_t_load( [ 'class-us-dates.php', 'class-delivery-rules.php', 'class-order-meta.php', 'class-holidays.php', 'class-pickup.php', 'class-woocommerce.php' ] );
if ( file_exists( dirname( __DIR__ ) . '/includes/class-pay-day.php' ) ) {
    fh_t_load( [ 'class-pay-day.php' ] );
}
class FH_T_Host {
    use FisHotel_WooCommerce;
    public function call( $name, ...$args ) {
        $m = new ReflectionMethod( $this, $name );
        $m->setAccessible( true );
        return $m->invokeArgs( $this, $args );
    }
}
$host = new FH_T_Host();

/** The theme, as far as the pay page asks it: the day the customer's open box keeps. */
class FisHotel_Fulfillment {
    public static $day = '';
    public static function day_for_next_order( $order ) { return self::$day; }
}

$chicago = new DateTimeZone( 'America/Chicago' );
$utc     = new DateTimeZone( 'UTC' );
function at( $local ) { return new DateTimeImmutable( $local, new DateTimeZone( 'America/Chicago' ) ); }

/** Does the rule exist at all? (Before 10.41 it did not.) */
$has_rule = method_exists( 'FisHotel_Delivery_Rules', 'ship_day_open_to' ) && function_exists( 'fishotel_delivery_day_open_to' );
check( 'the rule lives in FisHotel_Delivery_Rules (ship_day_open_to) with fishotel_delivery_day_open_to() for the theme', $has_rule );
if ( $has_rule ) { // ── the rule itself (skipped, already failed above, on code without it) ──
function open_fish( $ship, $now ) { return FisHotel_Delivery_Rules::ship_day_open_to( $ship, true, $now ); }
function open_dry( $ship, $now ) { return FisHotel_Delivery_Rules::ship_day_open_to( $ship, false, $now ); }

section( 'The two numbers and where they live' );
fh_t_world();
same( 'notice in hours: 0 (counted from the start of the ship day)', 0, FisHotel_Delivery_Rules::fish_notice_hours() );
same( 'counted back from 00:00 on the ship day', '00:00', FisHotel_Delivery_Rules::fish_notice_ship_day_time() );
same( 'the constants hold the same two numbers', [ 0, '00:00' ], [ FisHotel_Delivery_Rules::FISH_NOTICE_HOURS, FisHotel_Delivery_Rules::FISH_NOTICE_SHIP_DAY_TIME ] );
same( 'a box ships the day before its delivery day', '2026-12-08', FisHotel_Delivery_Rules::ship_day_for_delivery( '2026-12-09' ) );
same( '… across a month and a year', '2026-12-31', FisHotel_Delivery_Rules::ship_day_for_delivery( '2027-01-01' ) );
same( 'not a day: no ship day', '', FisHotel_Delivery_Rules::ship_day_for_delivery( 'soon' ) );
same( 'the last moment for ship day Tue Dec 8: Mon Dec 7, 23:59:59 shop time', '2026-12-07 23:59:59 CST', FisHotel_Delivery_Rules::last_moment_to_order( '2026-12-08', true )->format( 'Y-m-d H:i:s T' ) );
same( '… the same for an order without fish', '2026-12-07 23:59:59 CST', FisHotel_Delivery_Rules::last_moment_to_order( '2026-12-08', false )->format( 'Y-m-d H:i:s T' ) );

section( 'Placed on Monday, the box may ship Tuesday or later — never the same day' );
$TUE = '2026-12-08'; // ship day Tuesday Dec 8, delivery Wednesday Dec 9
$WED = '2026-12-09'; // ship day Wednesday Dec 9, delivery Thursday Dec 10
check( 'placed Mon Dec 7 12:00 (fish): may ship Tue Dec 8', open_fish( $TUE, at( '2026-12-07 12:00' ) ) );
check( 'placed Mon Dec 7 23:59 (fish): may ship Tue Dec 8', open_fish( $TUE, at( '2026-12-07 23:59' ) ) );
check( 'placed Mon Dec 7 23:59:59 (fish): may ship Tue Dec 8', open_fish( $TUE, at( '2026-12-07 23:59:59' ) ) );
check( 'placed Tue Dec 8 00:00 (fish): may NOT ship Tue Dec 8', ! open_fish( $TUE, at( '2026-12-08 00:00' ) ) );
check( 'placed Tue Dec 8 12:00 (fish): may NOT ship Tue Dec 8', ! open_fish( $TUE, at( '2026-12-08 12:00' ) ) );
check( 'placed Tue Dec 8 00:00 (fish): may ship Wed Dec 9', open_fish( $WED, at( '2026-12-08 00:00' ) ) );
check( 'placed Tue Dec 8 12:00 (fish): may ship Wed Dec 9', open_fish( $WED, at( '2026-12-08 12:00' ) ) );
check( 'placed Mon Dec 7 12:00: may NOT ship Mon Dec 7 (the same day)', ! open_fish( '2026-12-07', at( '2026-12-07 12:00' ) ) );
check( 'placed after the ship day: may NOT', ! open_fish( $TUE, at( '2026-12-09 08:00' ) ) );
check( 'through the delivery day: Wed Dec 9 (box ships Tue) open at Mon 12:00', fishotel_delivery_day_open_to( '2026-12-09', true, at( '2026-12-07 12:00' ) ) );
check( '… and at Mon 23:59', fishotel_delivery_day_open_to( '2026-12-09', true, at( '2026-12-07 23:59' ) ) );
check( '… closed at Tue 00:00 and Tue 12:00', ! fishotel_delivery_day_open_to( '2026-12-09', true, at( '2026-12-08 00:00' ) ) && ! fishotel_delivery_day_open_to( '2026-12-09', true, at( '2026-12-08 12:00' ) ) );
check( '… Thu Dec 10 (box ships Wed) open at Tue 00:00 and Tue 12:00', fishotel_delivery_day_open_to( '2026-12-10', true, at( '2026-12-08 00:00' ) ) && fishotel_delivery_day_open_to( '2026-12-10', true, at( '2026-12-08 12:00' ) ) );
check( 'no "now" given: the shop clock held by the test is used (Tue 12:00 → closed, Mon 12:00 → open)', ( function () use ( $TUE ) {
    FisHotel_Delivery_Rules::set_clock( function () { return at( '2026-12-08 12:00' ); } );
    $a = FisHotel_Delivery_Rules::ship_day_open_to( $TUE, true );
    FisHotel_Delivery_Rules::set_clock( function () { return at( '2026-12-07 12:00' ); } );
    $b = FisHotel_Delivery_Rules::ship_day_open_to( $TUE, true );
    return ! $a && $b;
} )() );
check( 'a day that cannot be read is never "open"', ! fishotel_delivery_day_open_to( '12/10/2026', true, at( '2026-12-01 08:00' ) ) );

section( 'An order with no live fish: the same rule' );
check( 'Mon 23:59: may ship Tue', open_dry( $TUE, at( '2026-12-07 23:59' ) ) );
check( 'Tue 00:00: may NOT ship Tue', ! open_dry( $TUE, at( '2026-12-08 00:00' ) ) );
check( 'Tue 12:00: may NOT ship Tue, may ship Wed', ! open_dry( $TUE, at( '2026-12-08 12:00' ) ) && open_dry( $WED, at( '2026-12-08 12:00' ) ) );
check( 'after the delivery day: may NOT', ! fishotel_delivery_day_open_to( '2026-12-10', false, at( '2026-12-12 09:00' ) ) );

section( "The shop's time zone, not UTC" );
// Tue Dec 8 00:00 Chicago (CST, UTC-6) = Tue Dec 8 06:00 UTC.
check( 'Dec 8 05:59 UTC (Mon Dec 7 23:59 in Chicago): may ship Tue', open_fish( $TUE, new DateTimeImmutable( '2026-12-08 05:59', $utc ) ) );
check( 'Dec 8 06:00 UTC (Tue Dec 8 00:00 in Chicago): may NOT', ! open_fish( $TUE, new DateTimeImmutable( '2026-12-08 06:00', $utc ) ) );
check( 'Dec 8 00:30 UTC is still Monday in Chicago: may ship Tue (a UTC calendar would say "Tuesday" already)', open_fish( $TUE, new DateTimeImmutable( '2026-12-08 00:30', $utc ) ) );
$auckland = new DateTimeZone( 'Pacific/Auckland' );
check( 'a shop in another zone counts from ITS own midnight: Auckland, Mon Dec 7 23:59 local = open', FisHotel_Delivery_Rules::ship_day_open_to( $TUE, true, new DateTimeImmutable( '2026-12-07 23:59', $auckland ), $auckland ) );
check( '… Auckland, Tue Dec 8 00:00 local = closed', ! FisHotel_Delivery_Rules::ship_day_open_to( $TUE, true, new DateTimeImmutable( '2026-12-08 00:00', $auckland ), $auckland ) );
check( '… and the same moment in Chicago time (Mon Dec 7 05:00) is open for a Chicago shop', open_fish( $TUE, new DateTimeImmutable( '2026-12-08 00:00', $auckland ) ) );

section( 'Daylight saving around midnight' );
// Spring forward: Sunday March 14, 2027 at 2 am. Ship day Mon Mar 15 starts at 00:00 CDT (05:00 UTC).
check( 'spring: ship Mon Mar 15, placed Sun Mar 14 23:59 CDT: open', open_fish( '2027-03-15', at( '2027-03-14 23:59' ) ) );
check( 'spring: placed Mon Mar 15 00:00 CDT: closed', ! open_fish( '2027-03-15', at( '2027-03-15 00:00' ) ) );
check( 'spring: ship Sun Mar 14 (the 23-hour day), placed Sat Mar 13 23:59 CST: open; Sun 00:00: closed', open_fish( '2027-03-14', at( '2027-03-13 23:59' ) ) && ! open_fish( '2027-03-14', at( '2027-03-14 00:00' ) ) );
// Fall back: Sunday November 7, 2027 has 25 hours. Mon Nov 8 00:00 CST = 06:00 UTC.
check( 'fall: ship Mon Nov 8, placed Sun Nov 7 23:59 CST (05:59 UTC): open', open_fish( '2027-11-08', new DateTimeImmutable( '2027-11-08 05:59', $utc ) ) );
check( 'fall: placed Mon Nov 8 00:00 CST (06:00 UTC): closed', ! open_fish( '2027-11-08', new DateTimeImmutable( '2027-11-08 06:00', $utc ) ) );
check( 'fall: ship Sun Nov 7 (the 25-hour day): the second 1 am (07:30 UTC) is Sunday — closed; Sat 23:59 CDT — open', ! open_fish( '2027-11-07', new DateTimeImmutable( '2027-11-07 07:30', $utc ) ) && open_fish( '2027-11-07', at( '2027-11-06 23:59' ) ) );

section( 'A stricter notice can still be set through the two filters: 24 hours before 09:00 on the ship day' );
$f_time = function () { return '09:00'; };
$f_24   = function () { return 24; };
add_filter( 'fishotel_fish_notice_ship_day_time', $f_time );
add_filter( 'fishotel_fish_notice_hours', $f_24 );
same( 'the two numbers now read 24 and 09:00', [ 24, '09:00' ], [ FisHotel_Delivery_Rules::fish_notice_hours(), FisHotel_Delivery_Rules::fish_notice_ship_day_time() ] );
check( 'ship day Wed Dec 9: Tue Dec 8 08:59 open', open_fish( $WED, at( '2026-12-08 08:59' ) ) );
check( '… Tue Dec 8 09:00 closed (the order must come before that moment)', ! open_fish( $WED, at( '2026-12-08 09:00' ) ) );
check( '… Tue Dec 8 09:01 closed', ! open_fish( $WED, at( '2026-12-08 09:01' ) ) );
check( 'an order without fish still closes at 00:00 on the ship day', open_dry( $WED, at( '2026-12-08 23:59' ) ) && ! open_dry( $WED, at( '2026-12-09 00:00' ) ) );
fh_t_world( [ 'now' => '2026-12-08 12:00:00', 'options' => [ 'fishotel_shipping_min_advance' => 1, 'fishotel_pickup_enabled' => '0' ] ] );
add_filter( 'fishotel_fish_notice_ship_day_time', $f_time );
add_filter( 'fishotel_fish_notice_hours', $f_24 );
same( '… and the sentence names the hours then', 'Orders with live fish need 24 hours of notice before the box ships — the earliest delivery day you can choose is Tuesday, December 15, 2026.', fishotel_delivery_rules( true )->why_not( '2026-12-10' )['message'] );
remove_filter( 'fishotel_fish_notice_hours', $f_24 );
$f_48 = function () { return 48; };
add_filter( 'fishotel_fish_notice_hours', $f_48 );
check( '48 hours before 09:00: Mon Dec 7 08:59 open, 09:01 closed', open_fish( $WED, at( '2026-12-07 08:59' ) ) && ! open_fish( $WED, at( '2026-12-07 09:01' ) ) );
remove_filter( 'fishotel_fish_notice_ship_day_time', $f_time );
remove_filter( 'fishotel_fish_notice_hours', $f_48 );
fh_t_world();
$f_junk_h = function () { return 'lots'; };
$f_junk_t = function () { return '25:99'; };
add_filter( 'fishotel_fish_notice_hours', $f_junk_h );
add_filter( 'fishotel_fish_notice_ship_day_time', $f_junk_t );
same( 'junk from a filter falls back to the default (0 hours, 00:00)', [ 0, '00:00' ], [ FisHotel_Delivery_Rules::fish_notice_hours(), FisHotel_Delivery_Rules::fish_notice_ship_day_time() ] );
remove_filter( 'fishotel_fish_notice_hours', $f_junk_h );
remove_filter( 'fishotel_fish_notice_ship_day_time', $f_junk_t );
$f_neg = function () { return -5; };
add_filter( 'fishotel_fish_notice_hours', $f_neg );
same( 'a number below 0 is 0 hours', 0, FisHotel_Delivery_Rules::fish_notice_hours() );
check( '… which still never lets an order ship the day it is placed', ! open_fish( $TUE, at( '2026-12-08 00:00' ) ) );
remove_filter( 'fishotel_fish_notice_hours', $f_neg );
same( 'every filter taken off again: 0 hours, 00:00', [ 0, '00:00' ], [ FisHotel_Delivery_Rules::fish_notice_hours(), FisHotel_Delivery_Rules::fish_notice_ship_day_time() ] );

section( 'The filters only make the rule stricter, never looser' );
$f_t9 = function () { return '09:00'; };
add_filter( 'fishotel_fish_notice_ship_day_time', $f_t9 );
check( '0 hours before 09:00: a fish order placed Tue Dec 8 08:00 still may NOT ship Tue Dec 8', ! open_fish( $TUE, at( '2026-12-08 08:00' ) ) );
check( '… and placed Mon Dec 7 23:59 may', open_fish( $TUE, at( '2026-12-07 23:59' ) ) );
$f_2 = function () { return 2; };
add_filter( 'fishotel_fish_notice_hours', $f_2 );
check( '2 hours before 09:00 (07:00 on the ship day): placed Tue Dec 8 06:00 still may NOT ship Tue Dec 8', ! open_fish( $TUE, at( '2026-12-08 06:00' ) ) );
fh_t_world( [ 'now' => '2026-12-08 12:00:00', 'options' => [ 'fishotel_shipping_min_advance' => 1, 'fishotel_pickup_enabled' => '0' ] ] );
add_filter( 'fishotel_fish_notice_ship_day_time', $f_t9 );
add_filter( 'fishotel_fish_notice_hours', $f_2 );
$msg = (string) ( fishotel_delivery_rules( true )->why_not( '2026-12-09' )['message'] ?? '' );
check( '… the sentence then states the plain rule, never a notice that is not the one used', false !== strpos( $msg, 'cannot ship on the day it is placed' ) );
remove_filter( 'fishotel_fish_notice_hours', $f_2 );
$f_0 = function () { return 0; };
add_filter( 'fishotel_fish_notice_hours', $f_0 );
$msg = (string) ( fishotel_delivery_rules( true )->why_not( '2026-12-09' )['message'] ?? '' );
check( '0 hours before 09:00: never "0 hours of notice"', false === strpos( $msg, '0 hours' ) && false !== strpos( $msg, 'cannot ship on the day it is placed' ) );
remove_filter( 'fishotel_fish_notice_hours', $f_0 );
remove_filter( 'fishotel_fish_notice_ship_day_time', $f_t9 );
fh_t_world();

} // end of the rule's own cases

/* ── The ordinary list of delivery days (a brand-new order with fish) ── */

/** The checkout's list for a fish cart: delivery days Tuesday to Thursday, Min Advance Days as given. */
function list_at( $now, $min_advance = 1 ) {
    fh_t_world( [ 'now' => $now, 'options' => [ 'fishotel_shipping_min_advance' => $min_advance, 'fishotel_pickup_enabled' => '0' ] ] );
    return array_keys( $GLOBALS['host']->call( 'fishotel_get_available_shipping_dates' ) );
}
section( 'The ordinary list for a new fish order (Min Advance Days = 1, delivery Tue/Wed/Thu = boxes ship Mon/Tue/Wed)' );
$l = list_at( '2026-12-07 12:00:00' ); // Monday noon
same( 'Mon Dec 7 12:00: first day Wed Dec 9 (its box ships Tue Dec 8)', '2026-12-09', $l[0] ?? '' );
check( '… and never Tue Dec 8 (its box ships Mon Dec 7, the same day) — the day the old list offered at noon', ! in_array( '2026-12-08', $l, true ) );
$l = list_at( '2026-12-07 23:59:00' );
same( 'Mon Dec 7 23:59: first day Wed Dec 9', '2026-12-09', $l[0] ?? '' );
$l = list_at( '2026-12-08 00:00:00' );
same( 'Tue Dec 8 00:00: Wed Dec 9 is gone (its box ships today), first day Thu Dec 10', '2026-12-10', $l[0] ?? '' );
$l = list_at( '2026-12-08 12:00:00' );
same( 'Tue Dec 8 12:00: first day Thu Dec 10 (its box ships Wed Dec 9)', '2026-12-10', $l[0] ?? '' );
$l = list_at( '2026-12-09 12:00:00' ); // Wednesday noon, a ship day
same( 'Wed Dec 9 12:00 (a ship day): Thu Dec 10 is gone, first day Tue Dec 15', '2026-12-15', $l[0] ?? '' );
$l = list_at( '2026-12-07 12:00:00', 9 );
same( 'Min Advance Days = 9 is stricter: first day Wed Dec 16 (the stricter of the two wins)', '2026-12-16', $l[0] ?? '' );
$l = list_at( '2026-12-07 12:00:00', 0 );
same( 'Min Advance Days = 0 cannot open a same-day box: first day still Wed Dec 9', '2026-12-09', $l[0] ?? '' );
fh_t_world( [ 'now' => '2026-12-07 12:00:00', 'options' => [ 'fishotel_shipping_min_advance' => 1, 'fishotel_pickup_enabled' => '0' ] ] );
$why = fishotel_delivery_rules()->why_not( '2026-12-08' );
same( 'Tue Dec 8 picked by hand at Mon noon: too soon', 'too_soon', $why['code'] );
same( 'the reason in plain words', 'An order with live fish cannot ship on the day it is placed — the earliest delivery day you can choose is Wednesday, December 9, 2026.', $why['message'] );
check( 'no "release" and no "24 hours" in it', false === stripos( $why['message'], 'releas' ) && false === strpos( $why['message'], '24' ) );
same( 'the checkout refuses it with that sentence', 'The selected delivery date is not available. ' . $why['message'], $host->call( 'fishotel_shipping_date_problem', '2026-12-08' ) );
same( 'Wed Dec 9 is fine', '', $host->call( 'fishotel_shipping_date_problem', '2026-12-09' ) );
ob_start();
$host->call( 'fishotel_shipping_date_field_today', new FH_T_Checkout() );
$field = (string) ob_get_clean();
check( 'the day field on the page offers Dec 9 and not Dec 8', false !== strpos( $field, 'value="2026-12-09"' ) && false === strpos( $field, 'value="2026-12-08"' ), $field );
$_POST = [ 'fishotel_shipping_date' => '2026-12-08' ];
$host->fishotel_shipping_date_validate();
check( 'posting Dec 8 is refused at the checkout', 1 === count( $GLOBALS['fh_t']['notices'] ) && 'error' === $GLOBALS['fh_t']['notices'][0][0], $GLOBALS['fh_t']['notices'] );
$_POST = [];

section( 'A paid invoice in the cart counts as fish: the same list' );
fh_t_world( [ 'now' => '2026-12-07 12:00:00', 'cart' => [ 40 ], 'options' => [ 'fishotel_shipping_min_advance' => 1, 'fishotel_pickup_enabled' => '0' ] ] );
$GLOBALS['fh_t']['terms'][40] = [ 'invoices' ];
fishotel_delivery_rules( true );
$l = array_keys( $host->call( 'fishotel_get_available_shipping_dates' ) );
same( 'an invoice paid at Mon noon: first day Wed Dec 9, never Tue Dec 8', '2026-12-09', $l[0] ?? '' );

section( 'Page drawn at Mon 23:50, Place order pressed at Tue 00:10' );
$l = list_at( '2026-12-07 23:50:00' );
same( 'at 23:50 the page offers Wed Dec 9 first (its box ships Tue Dec 8)', '2026-12-09', $l[0] ?? '' );
fh_t_world( [ 'now' => '2026-12-08 00:10:00', 'options' => [ 'fishotel_shipping_min_advance' => 1, 'fishotel_pickup_enabled' => '0' ] ] );
$_POST = [ 'fishotel_shipping_date' => '2026-12-09' ];
$host->fishotel_shipping_date_validate();
check( 'at 00:10 the posted Wed Dec 9 is refused (its box ships today)', 1 === count( $GLOBALS['fh_t']['notices'] ) && false !== strpos( $GLOBALS['fh_t']['notices'][0][1], 'Thursday, December 10, 2026' ), $GLOBALS['fh_t']['notices'] );
$_POST = [];
$GLOBALS['fh_t']['notices'] = [];
ob_start();
$host->call( 'fishotel_shipping_date_field_today', new FH_T_Checkout() );
$field = (string) ob_get_clean();
check( '… and the field drawn again offers Thu Dec 10, not Wed Dec 9', false !== strpos( $field, 'value="2026-12-10"' ) && false === strpos( $field, 'value="2026-12-09"' ), $field );
fh_t_world( [ 'now' => '2026-12-08 00:10:00', 'options' => [ 'fishotel_shipping_min_advance' => 1 ] ] );
$_POST = [ 'post_data' => 'fishotel_date_zone=1&fishotel_shipping_date=2026-12-09' ];
$frag  = $host->fishotel_date_zone_fragment( [] );
$_POST = [];
check( 'the checkout\'s refresh at 00:10 redraws the day zone without Wed Dec 9', isset( $frag['#fishotel-date-zone'] ) && false !== strpos( $frag['#fishotel-date-zone'], 'value="2026-12-10"' ) && false === strpos( $frag['#fishotel-date-zone'], 'value="2026-12-09"' ), $frag['#fishotel-date-zone'] ?? '' );

section( 'An order without fish: no delivery day is asked, as before' );
fh_t_world( [ 'now' => '2026-12-01 12:00:00', 'cart' => [ 20 ], 'options' => [ 'fishotel_shipping_min_advance' => 1, 'fishotel_pickup_enabled' => '0' ] ] );
ob_start();
$host->call( 'fishotel_shipping_date_field_today', new FH_T_Checkout() );
same( 'dry goods only: no day field', '', (string) ob_get_clean() );
$has_fish_q = method_exists( 'FisHotel_Delivery_Rules', 'cart_holds_fish' ) && method_exists( 'FisHotel_Delivery_Rules', 'order_holds_fish' );
check( 'what counts as fish is one answer in FisHotel_Delivery_Rules (cart_holds_fish / order_holds_fish)', $has_fish_q );
if ( $has_fish_q ) {
    check( 'the cart with fish food only holds no fish', ! FisHotel_Delivery_Rules::cart_holds_fish() );
    fh_t_world();
    check( '… a cart with a fish does', FisHotel_Delivery_Rules::cart_holds_fish() );
    $o = new WC_Order( 4401, 'processing' );
    $o->items = [ 1 => new FH_T_Item( 1, 'Test Clownfish', 1, 10 ) ];
    check( 'an order with a fish line holds fish', FisHotel_Delivery_Rules::order_holds_fish( $o ) );
    $o2 = new WC_Order( 4402, 'processing' );
    $o2->items = [ 1 => new FH_T_Item( 1, 'Test Fish Food', 1, 20 ) ];
    check( 'an order of fish food only does not', ! FisHotel_Delivery_Rules::order_holds_fish( $o2 ) );

    // A paid invoice is written out as one line per fish; a fish the invoice
    // does not tie to a shop product is saved with product id 0, and only the
    // line's notes say it is an invoice fish (theme inc/invoice-lines.php).
    $GLOBALS['fh_t']['terms'][40] = [ 'invoices' ];
    $o3 = new WC_Order( 4403, 'processing' );
    $o3->items = [ 1 => new FH_T_Item( 1, 'Test Invoice Fish', 1, 0 ) ];
    $o3->items[1]->meta = [ '_fh_invoice_fish' => 1, '_fh_invoice_product_id' => 40 ];
    check( 'a paid invoice whose fish line has no shop product of its own still holds fish', FisHotel_Delivery_Rules::order_holds_fish( $o3 ) );
    $o4 = new WC_Order( 4404, 'processing' );
    $o4->items = [ 1 => new FH_T_Item( 1, 'Test Invoice', 1, 0 ) ];
    $o4->items[1]->meta = [ '_fh_invoice_product_id' => 40 ];
    check( '… and so does a line that only names the invoice it came from', FisHotel_Delivery_Rules::order_holds_fish( $o4 ) );
    $o5 = new WC_Order( 4405, 'processing' );
    $o5->items = [ 1 => new FH_T_Item( 1, 'Test Fish Food', 1, 20 ) ];
    $o5->items[1]->meta = [ '_fh_invoice_product_id' => 20 ];
    check( '… but a line naming a product that is not an invoice or a fish does not', ! FisHotel_Delivery_Rules::order_holds_fish( $o5 ) );
}

section( 'Staff typing a day on the order screen: the fish rule is named only for an order with a fish' );
fh_t_world( [ 'now' => '2026-12-01 12:00:00', 'options' => [ 'fishotel_shipping_min_advance' => 1, 'fishotel_pickup_enabled' => '0' ] ] );
$staff_save = function ( $order, $posted ) use ( $host ) {
    $_POST = [ 'fishotel_shipping_date_nonce' => 'ok', 'fishotel_shipping_date_admin' => $posted ];
    $host->fishotel_shipping_date_admin_save( $order->get_id(), $order );
    $_POST = [];
};
$dry = new WC_Order( 4410, 'processing' );
$dry->items = [ 1 => new FH_T_Item( 1, 'Test Fish Food', 1, 20 ) ];
$staff_save( $dry, '2026-12-02' );
same( 'Tue Dec 1 12:00, dry goods set to Wed Dec 2: saved, and no "breaks a delivery rule" note', [ '2026-12-02', [] ], [ (string) $dry->get_meta( '_fishotel_shipping_date' ), $dry->notes ] );
$wet = new WC_Order( 4411, 'processing' );
$wet->items = [ 1 => new FH_T_Item( 1, 'Test Clownfish', 1, 10 ) ];
$staff_save( $wet, '2026-12-02' );
check( '… a fish order set to the same day: saved, with the note saying it cannot ship the day it is placed', '2026-12-02' === (string) $wet->get_meta( '_fishotel_shipping_date' ) && 1 === count( $wet->notes ) && false !== strpos( $wet->notes[0], 'breaks a delivery rule' ) && false !== strpos( $wet->notes[0], 'cannot ship on the day it is placed' ), $wet->notes );
$dry2 = new WC_Order( 4412, 'processing' );
$dry2->items = [ 1 => new FH_T_Item( 1, 'Test Fish Food', 1, 20 ) ];
$staff_save( $dry2, '2026-12-06' );
check( '… a dry-goods order set to a Sunday still gets the note (other rules unchanged)', 1 === count( $dry2->notes ) && false !== strpos( $dry2->notes[0], 'breaks a delivery rule' ), $dry2->notes );

/* ── Local pickup ── */
section( 'Local pickup: the pickup day is the ship day (Min Advance Days = 1 → pickup notice 1 day)' );
fh_t_world( [ 'now' => '2026-12-01 12:00:00', 'options' => [ 'fishotel_shipping_min_advance' => 1 ] ] );
$p = array_keys( FisHotel_Pickup::available_dates() );
same( 'fish at Tue Dec 1 12:00: first pickup day Wed Dec 2 (the next day)', '2026-12-02', $p[0] ?? '' );
check( 'picking Tue Dec 1 (the same day) for fish is refused', '' !== FisHotel_Pickup::date_problem( '2026-12-01' ) );
same( 'picking Wed Dec 2 for fish is fine', '', FisHotel_Pickup::date_problem( '2026-12-02' ) );
$r0 = new FisHotel_Delivery_Rules( [ 'kind' => 'pickup', 'days' => [ 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday' ], 'min_advance' => 0, 'max_per_day' => 0, 'fish_notice' => true ], new DateTimeZone( 'America/Chicago' ) );
same( 'a pickup list with no day of notice at all, with fish: Tue Dec 1 is too soon at 12:00', 'too_soon', $r0->why_not( '2026-12-01', at( '2026-12-01 12:00' ) )['code'] );
same( '… in plain pickup words', 'A pickup with live fish cannot be on the day the order is placed — the earliest pickup day you can choose is Wednesday, December 2, 2026.', $r0->why_not( '2026-12-01', at( '2026-12-01 12:00' ) )['message'] );
same( '… and Wed Dec 2 is fine', 'ok', $r0->why_not( '2026-12-02', at( '2026-12-01 12:00' ) )['code'] );
fh_t_world( [ 'now' => '2026-12-01 00:00:00', 'options' => [ 'fishotel_shipping_min_advance' => 1 ] ] );
$p = array_keys( FisHotel_Pickup::available_dates() );
same( 'fish at Tue Dec 1 00:00 exactly: Wed Dec 2 offered', '2026-12-02', $p[0] ?? '' );
fh_t_world( [ 'now' => '2026-12-01 12:00:00', 'cart' => [ 20 ], 'options' => [ 'fishotel_shipping_min_advance' => 1 ] ] );
$p = array_keys( FisHotel_Pickup::available_dates() );
same( 'fish food only at Tue Dec 1 12:00: Wed Dec 2 as before', '2026-12-02', $p[0] ?? '' );

/* ── The pay page ── */
if ( class_exists( 'FisHotel_Pay_Day' ) ) {
    section( 'The pay page agrees: an old unpaid fish order is never promised a box that ships the day it is paid' );
    function unpaid( $id, $day, $user ) {
        $o = new WC_Order( $id, 'pending', [ '_fishotel_shipping_date' => $day ] );
        $o->customer_id = $user;
        $o->items       = [ 1 => new FH_T_Item( 1, 'Test Clownfish', 1, 10 ) ];
        return $o;
    }
    fh_t_world( [ 'now' => '2026-12-08 12:00:00', 'options' => [ 'fishotel_shipping_min_advance' => 1, 'fishotel_pickup_enabled' => '0' ] ] );
    $GLOBALS['fh_t']['user'] = 71;
    FisHotel_Fulfillment::$day = '2026-12-09'; // the customer's open box arrives Wed Dec 9: it ships today, Tue Dec 8
    $st = FisHotel_Pay_Day::state( unpaid( 4501, '2026-11-24', 71 ) );
    same( 'Tue Dec 8 12:00, box arriving Wed Dec 9 (ships today): no day taken from it; the customer picks', '', $st['join_day'] );
    $open = array_keys( FisHotel_Pay_Day::open_days() );
    same( '… from a list that starts Thu Dec 10', '2026-12-10', $open[0] ?? '' );
    FisHotel_Fulfillment::$day = '2026-12-10';
    $st = FisHotel_Pay_Day::state( unpaid( 4502, '2026-11-24', 71 ) );
    same( 'a box arriving Thu Dec 10 (ships tomorrow, Wed Dec 9): its day is taken', '2026-12-10', $st['join_day'] );
    $st = FisHotel_Pay_Day::state( unpaid( 4503, '2026-12-09', 71 ) );
    same( 'an unpaid order saved for Wed Dec 9 (its box ships today) is asked for a new day', 'unavailable', $st['ask'] );
    $st = FisHotel_Pay_Day::state( unpaid( 4505, '2026-12-10', 71 ) );
    same( 'an unpaid order saved for Thu Dec 10 (its box ships tomorrow) keeps its day', '', $st['ask'] );
    fh_t_world( [ 'now' => '2026-12-07 23:59:00', 'options' => [ 'fishotel_shipping_min_advance' => 1, 'fishotel_pickup_enabled' => '0' ] ] );
    $GLOBALS['fh_t']['user'] = 71;
    FisHotel_Fulfillment::$day = '2026-12-09';
    $st = FisHotel_Pay_Day::state( unpaid( 4504, '2026-11-24', 71 ) );
    same( 'Mon Dec 7 23:59, the box arriving Wed Dec 9 (ships Tue): its day is taken', '2026-12-09', $st['join_day'] );
}

finish();
