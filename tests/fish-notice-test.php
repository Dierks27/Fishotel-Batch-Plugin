<?php
/**
 * 24 hours of notice for every order with a live fish (10.41).
 *
 *   php tests/fish-notice-test.php
 *
 * The rule, in ONE place (FisHotel_Delivery_Rules): an order that holds a
 * live fish may ship in a box on ship day S only when it is placed at least
 * FISH_NOTICE_HOURS (24) before FISH_NOTICE_SHIP_DAY_TIME (00:00) on S, in
 * the shop's time zone. A box ships the day before its delivery day. A local
 * pickup's day is its own ship day. An order with no live fish is held to
 * the start of the ship day only. Both numbers change through one filter
 * each: fishotel_fish_notice_hours and fishotel_fish_notice_ship_day_time.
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
same( 'notice in hours: 24', 24, FisHotel_Delivery_Rules::fish_notice_hours() );
same( 'counted back from 00:00 on the ship day', '00:00', FisHotel_Delivery_Rules::fish_notice_ship_day_time() );
same( 'the constants hold the same two numbers', [ 24, '00:00' ], [ FisHotel_Delivery_Rules::FISH_NOTICE_HOURS, FisHotel_Delivery_Rules::FISH_NOTICE_SHIP_DAY_TIME ] );
same( 'a box ships the day before its delivery day', '2026-12-08', FisHotel_Delivery_Rules::ship_day_for_delivery( '2026-12-09' ) );
same( '… across a month and a year', '2026-12-31', FisHotel_Delivery_Rules::ship_day_for_delivery( '2027-01-01' ) );
same( 'not a day: no ship day', '', FisHotel_Delivery_Rules::ship_day_for_delivery( 'soon' ) );
same( 'the last moment for ship day Wed Dec 9: Tue Dec 8, 00:00 shop time', '2026-12-08 00:00:00 CST', FisHotel_Delivery_Rules::last_moment_to_order( '2026-12-09', true )->format( 'Y-m-d H:i:s T' ) );

section( 'An order with fish, box ships Wednesday December 9 (S), delivery Thursday December 10' );
$S = '2026-12-09';
check( 'placed 3 days before S: may ship on S', open_fish( $S, at( '2026-12-06 00:00' ) ) );
check( 'placed 24 hours and 1 minute before S 00:00: may ship on S', open_fish( $S, at( '2026-12-07 23:59' ) ) );
check( 'placed exactly 24 hours before S 00:00: may ship on S', open_fish( $S, at( '2026-12-08 00:00' ) ) );
check( 'placed 23 hours 59 minutes before S 00:00: may NOT', ! open_fish( $S, at( '2026-12-08 00:01' ) ) );
check( 'placed at 12:00 the day before S: may NOT', ! open_fish( $S, at( '2026-12-08 12:00' ) ) );
check( 'placed at 12:00 on S: may NOT', ! open_fish( $S, at( '2026-12-09 12:00' ) ) );
check( 'placed after the delivery day: may NOT', ! open_fish( $S, at( '2026-12-11 08:00' ) ) );
check( 'the same through the delivery day: Thursday December 10 open at Dec 7 23:59', fishotel_delivery_day_open_to( '2026-12-10', true, at( '2026-12-07 23:59' ) ) );
check( '… and closed at Dec 8 00:01', ! fishotel_delivery_day_open_to( '2026-12-10', true, at( '2026-12-08 00:01' ) ) );
check( 'no "now" given: the shop clock held by the test is used (Dec 8 12:00 → closed)', ( function () use ( $S ) {
    FisHotel_Delivery_Rules::set_clock( function () { return at( '2026-12-08 12:00' ); } );
    $a = FisHotel_Delivery_Rules::ship_day_open_to( $S, true );
    FisHotel_Delivery_Rules::set_clock( function () { return at( '2026-12-07 12:00' ); } );
    $b = FisHotel_Delivery_Rules::ship_day_open_to( $S, true );
    return ! $a && $b;
} )() );
check( 'a day that cannot be read is never "open"', ! fishotel_delivery_day_open_to( '12/10/2026', true, at( '2026-12-01 08:00' ) ) );

section( 'An order with no live fish: only the start of the ship day closes the box' );
check( 'at 23:59 the day before S: may still ship on S', open_dry( $S, at( '2026-12-08 23:59' ) ) );
check( 'at 00:00 on S: may NOT (the box is being packed)', ! open_dry( $S, at( '2026-12-09 00:00' ) ) );
check( 'at 12:00 on S: may NOT', ! open_dry( $S, at( '2026-12-09 12:00' ) ) );
check( 'after the delivery day: may NOT', ! fishotel_delivery_day_open_to( '2026-12-10', false, at( '2026-12-12 09:00' ) ) );

section( "The shop's time zone, not UTC" );
// S 00:00 Chicago (CST, UTC-6) minus 24 hours = Tue Dec 8 06:00 UTC.
check( 'Dec 8 05:59 UTC (Dec 7 23:59 in Chicago): open', open_fish( $S, new DateTimeImmutable( '2026-12-08 05:59', $utc ) ) );
check( 'Dec 8 06:01 UTC (Dec 8 00:01 in Chicago): closed — although it is still "Dec 8" in both', ! open_fish( $S, new DateTimeImmutable( '2026-12-08 06:01', $utc ) ) );
check( 'Dec 8 00:30 UTC is Dec 7 18:30 in Chicago: open (a UTC calendar would say "the day before S" already)', open_fish( $S, new DateTimeImmutable( '2026-12-08 00:30', $utc ) ) );
$auckland = new DateTimeZone( 'Pacific/Auckland' );
check( 'a shop in another zone counts from ITS own midnight: Auckland, Dec 7 23:59 local = open', FisHotel_Delivery_Rules::ship_day_open_to( $S, true, new DateTimeImmutable( '2026-12-07 23:59', $auckland ), $auckland ) );
check( '… Auckland, Dec 8 00:01 local = closed', ! FisHotel_Delivery_Rules::ship_day_open_to( $S, true, new DateTimeImmutable( '2026-12-08 00:01', $auckland ), $auckland ) );
check( '… and the same moment in Chicago time (Dec 7 05:01) is still open for a Chicago shop', open_fish( $S, new DateTimeImmutable( '2026-12-08 00:01', $auckland ) ) );

section( 'Daylight saving: 24 hours are 24 real hours' );
// Spring forward: Sunday March 14, 2027 has 23 hours. Ship day Monday March 15 00:00 CDT - 24 h = Sat March 13 23:00 CST.
check( 'spring: ship Mon Mar 15, placed Sat Mar 13 22:59: open', open_fish( '2027-03-15', at( '2027-03-13 22:59' ) ) );
check( 'spring: placed Sat Mar 13 23:01: closed (24 real hours before Monday 00:00)', ! open_fish( '2027-03-15', at( '2027-03-13 23:01' ) ) );
check( 'spring: placed Sun Mar 14 00:00: closed', ! open_fish( '2027-03-15', at( '2027-03-14 00:00' ) ) );
// Fall back: Sunday November 7, 2027 has 25 hours. Ship day Mon Nov 8 00:00 CST - 24 h = Sun Nov 7 01:00 CDT (the first 1 am).
check( 'fall: ship Mon Nov 8, placed Sun Nov 7 00:59 CDT: open', open_fish( '2027-11-08', new DateTimeImmutable( '2027-11-07 05:59', $utc ) ) );
check( 'fall: placed Sun Nov 7 01:01 CDT: closed', ! open_fish( '2027-11-08', new DateTimeImmutable( '2027-11-07 06:01', $utc ) ) );
check( 'fall: placed Sat Nov 6 12:00: open', open_fish( '2027-11-08', at( '2027-11-06 12:00' ) ) );

section( 'Changed through the two filters: 24 hours before 09:00 on the ship day' );
$f_time = function () { return '09:00'; };
add_filter( 'fishotel_fish_notice_ship_day_time', $f_time );
same( 'the ship-day time now reads 09:00', '09:00', FisHotel_Delivery_Rules::fish_notice_ship_day_time() );
check( 'Tue Dec 8 08:59: open for ship day Wed Dec 9', open_fish( $S, at( '2026-12-08 08:59' ) ) );
check( 'Tue Dec 8 09:01: closed', ! open_fish( $S, at( '2026-12-08 09:01' ) ) );
check( 'an order without fish still closes at 00:00 on the ship day', open_dry( $S, at( '2026-12-08 23:59' ) ) && ! open_dry( $S, at( '2026-12-09 00:00' ) ) );
$f_48 = function () { return 48; };
add_filter( 'fishotel_fish_notice_hours', $f_48 );
check( '48 hours before 09:00: Mon Dec 7 08:59 open, 09:01 closed', open_fish( $S, at( '2026-12-07 08:59' ) ) && ! open_fish( $S, at( '2026-12-07 09:01' ) ) );
remove_filter( 'fishotel_fish_notice_ship_day_time', $f_time );
remove_filter( 'fishotel_fish_notice_hours', $f_48 );
fh_t_world();
$f_junk_h = function () { return 'lots'; };
$f_junk_t = function () { return '25:99'; };
add_filter( 'fishotel_fish_notice_hours', $f_junk_h );
add_filter( 'fishotel_fish_notice_ship_day_time', $f_junk_t );
same( 'junk from a filter falls back to 24 hours and 00:00', [ 24, '00:00' ], [ FisHotel_Delivery_Rules::fish_notice_hours(), FisHotel_Delivery_Rules::fish_notice_ship_day_time() ] );
remove_filter( 'fishotel_fish_notice_hours', $f_junk_h );
remove_filter( 'fishotel_fish_notice_ship_day_time', $f_junk_t );
$f_neg = function () { return -5; };
add_filter( 'fishotel_fish_notice_hours', $f_neg );
same( 'a number below 0 is 0 hours', 0, FisHotel_Delivery_Rules::fish_notice_hours() );
remove_filter( 'fishotel_fish_notice_hours', $f_neg );
same( 'every filter taken off again: 24 hours, 00:00', [ 24, '00:00' ], [ FisHotel_Delivery_Rules::fish_notice_hours(), FisHotel_Delivery_Rules::fish_notice_ship_day_time() ] );

} // end of the rule's own cases

/* ── The ordinary list of delivery days (a brand-new order with fish) ── */

/** The checkout's list for a fish cart: delivery days Tuesday to Thursday, Min Advance Days as given. */
function list_at( $now, $min_advance = 1 ) {
    fh_t_world( [ 'now' => $now, 'options' => [ 'fishotel_shipping_min_advance' => $min_advance, 'fishotel_pickup_enabled' => '0' ] ] );
    return array_keys( $GLOBALS['host']->call( 'fishotel_get_available_shipping_dates' ) );
}
section( 'The ordinary list for a new fish order (Min Advance Days = 1, delivery Tue/Wed/Thu)' );
$l = list_at( '2026-12-01 12:00:00' ); // Tuesday noon
same( 'Tue Dec 1 12:00: first day Tue Dec 8 (Wed Dec 2 ships today, Thu Dec 3 ships in 12 hours)', '2026-12-08', $l[0] ?? '' );
$l = list_at( '2026-11-30 23:59:00' ); // Monday 23:59
same( 'Mon Nov 30 23:59: first day Thu Dec 3 (ships Wed Dec 2 00:00, 24 hours 1 minute away)', '2026-12-03', $l[0] ?? '' );
check( '… and never Wed Dec 2 (ships Tue Dec 1, 1 minute away)', ! in_array( '2026-12-02', $l, true ) );
$l = list_at( '2026-12-01 00:01:00' );
same( 'Tue Dec 1 00:01: Thu Dec 3 is gone (23 hours 59 minutes), first day Tue Dec 8', '2026-12-08', $l[0] ?? '' );
$l = list_at( '2026-12-02 12:00:00' ); // Wednesday noon, a ship day
same( 'Wed Dec 2 12:00 (a ship day): first day Tue Dec 8', '2026-12-08', $l[0] ?? '' );
$l = list_at( '2026-12-01 12:00:00', 9 );
same( 'Min Advance Days = 9 is stricter: first day Thu Dec 10 (the stricter of the two wins)', '2026-12-10', $l[0] ?? '' );
$rules = fishotel_delivery_rules( true );
fh_t_world( [ 'now' => '2026-12-01 12:00:00', 'options' => [ 'fishotel_shipping_min_advance' => 1, 'fishotel_pickup_enabled' => '0' ] ] );
$why = fishotel_delivery_rules()->why_not( '2026-12-03' );
same( 'Thu Dec 3 picked by hand at Tue noon: too soon', 'too_soon', $why['code'] );
same( 'the reason in plain words', 'Orders with live fish need 24 hours of notice before the box ships — the earliest delivery day you can choose is Tuesday, December 8, 2026.', $why['message'] );
check( 'no "release" in it', false === stripos( $why['message'], 'releas' ) );
same( 'the checkout refuses it with that sentence', 'The selected delivery date is not available. ' . $why['message'], $host->call( 'fishotel_shipping_date_problem', '2026-12-03' ) );
same( 'Tue Dec 8 is fine', '', $host->call( 'fishotel_shipping_date_problem', '2026-12-08' ) );
ob_start();
$host->call( 'fishotel_shipping_date_field_today', new FH_T_Checkout() );
$field = (string) ob_get_clean();
check( 'the day field on the page offers Dec 8 and not Dec 2 or Dec 3', false !== strpos( $field, 'value="2026-12-08"' ) && false === strpos( $field, 'value="2026-12-02"' ) && false === strpos( $field, 'value="2026-12-03"' ), $field );
$_POST = [ 'fishotel_shipping_date' => '2026-12-03' ];
$host->fishotel_shipping_date_validate();
check( 'posting Dec 3 is refused at the checkout', 1 === count( $GLOBALS['fh_t']['notices'] ) && 'error' === $GLOBALS['fh_t']['notices'][0][0], $GLOBALS['fh_t']['notices'] );
$_POST = [];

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

section( 'Staff typing a day on the order screen: the fish notice is named only for an order with a fish' );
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
check( '… a fish order set to the same day: saved, with the note naming the 24 hours', '2026-12-02' === (string) $wet->get_meta( '_fishotel_shipping_date' ) && 1 === count( $wet->notes ) && false !== strpos( $wet->notes[0], 'breaks a delivery rule' ) && false !== strpos( $wet->notes[0], '24 hours' ), $wet->notes );
$dry2 = new WC_Order( 4412, 'processing' );
$dry2->items = [ 1 => new FH_T_Item( 1, 'Test Fish Food', 1, 20 ) ];
$staff_save( $dry2, '2026-12-06' );
check( '… a dry-goods order set to a Sunday still gets the note (other rules unchanged)', 1 === count( $dry2->notes ) && false !== strpos( $dry2->notes[0], 'breaks a delivery rule' ), $dry2->notes );

/* ── Local pickup ── */
section( 'Local pickup: the pickup day is the ship day (Min Advance Days = 1 → pickup notice 1 day)' );
fh_t_world( [ 'now' => '2026-12-01 12:00:00', 'options' => [ 'fishotel_shipping_min_advance' => 1 ] ] );
$p = array_keys( FisHotel_Pickup::available_dates() );
same( 'fish at Tue Dec 1 12:00: first pickup day Thu Dec 3 (Wed Dec 2 is less than 24 hours away)', '2026-12-03', $p[0] ?? '' );
check( 'picking Wed Dec 2 for fish is refused', '' !== FisHotel_Pickup::date_problem( '2026-12-02' ) );
same( 'picking Thu Dec 3 for fish is fine', '', FisHotel_Pickup::date_problem( '2026-12-03' ) );
fh_t_world( [ 'now' => '2026-12-01 00:00:00', 'options' => [ 'fishotel_shipping_min_advance' => 1 ] ] );
$p = array_keys( FisHotel_Pickup::available_dates() );
same( 'fish at Tue Dec 1 00:00 exactly: Wed Dec 2 is 24 hours away and offered', '2026-12-02', $p[0] ?? '' );
fh_t_world( [ 'now' => '2026-12-01 12:00:00', 'cart' => [ 20 ], 'options' => [ 'fishotel_shipping_min_advance' => 1 ] ] );
$p = array_keys( FisHotel_Pickup::available_dates() );
same( 'fish food only at Tue Dec 1 12:00: Wed Dec 2 as before', '2026-12-02', $p[0] ?? '' );

/* ── The pay page ── */
if ( class_exists( 'FisHotel_Pay_Day' ) ) {
    section( 'The pay page agrees: an old unpaid fish order is never promised a box that ships too soon' );
    function unpaid( $id, $day, $user ) {
        $o = new WC_Order( $id, 'pending', [ '_fishotel_shipping_date' => $day ] );
        $o->customer_id = $user;
        $o->items       = [ 1 => new FH_T_Item( 1, 'Test Clownfish', 1, 10 ) ];
        return $o;
    }
    fh_t_world( [ 'now' => '2026-12-01 12:00:00', 'options' => [ 'fishotel_shipping_min_advance' => 1, 'fishotel_pickup_enabled' => '0' ] ] );
    $GLOBALS['fh_t']['user'] = 71;
    FisHotel_Fulfillment::$day = '2026-12-03'; // the customer's open box arrives Thu Dec 3: it ships Wed Dec 2, 12 hours away
    $st = FisHotel_Pay_Day::state( unpaid( 4501, '2026-11-24', 71 ) );
    same( 'Tue Dec 1 12:00, box arriving Thu Dec 3: no day taken from it; the customer picks', '', $st['join_day'] );
    $open = array_keys( FisHotel_Pay_Day::open_days() );
    same( '… from a list that starts Tue Dec 8', '2026-12-08', $open[0] ?? '' );
    FisHotel_Fulfillment::$day = '2026-12-08';
    $st = FisHotel_Pay_Day::state( unpaid( 4502, '2026-11-24', 71 ) );
    same( 'a box arriving Tue Dec 8 (ships Mon Dec 7) still gives the notice: its day is taken', '2026-12-08', $st['join_day'] );
    $st = FisHotel_Pay_Day::state( unpaid( 4503, '2026-12-03', 71 ) );
    same( 'an unpaid order saved for Thu Dec 3 (now too soon) is asked for a new day', 'unavailable', $st['ask'] );
    fh_t_world( [ 'now' => '2026-11-30 23:59:00', 'options' => [ 'fishotel_shipping_min_advance' => 1, 'fishotel_pickup_enabled' => '0' ] ] );
    $GLOBALS['fh_t']['user'] = 71;
    FisHotel_Fulfillment::$day = '2026-12-03';
    $st = FisHotel_Pay_Day::state( unpaid( 4504, '2026-11-24', 71 ) );
    same( 'Mon Nov 30 23:59, the same box (24 hours 1 minute): its day is taken', '2026-12-03', $st['join_day'] );
}

finish();
