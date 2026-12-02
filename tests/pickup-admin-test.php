<?php
/**
 * Local pickup (10.39): the order screen's tick box, the one-time tidy and
 * the orders-list badge — the plugin's real methods on stand-in orders.
 *
 *   php tests/pickup-admin-test.php
 *
 * CLI only. Every name, price and order number is invented.
 */

if ( 'cli' !== PHP_SAPI ) {
    exit;
}
require __DIR__ . '/lib/pickup-stubs.php';
fh_t_load( [ 'class-us-dates.php', 'class-delivery-rules.php', 'class-order-meta.php', 'class-holidays.php', 'class-pickup.php', 'class-ship-day.php', 'class-ship-day-paperwork.php', 'class-pickup-admin.php', 'class-woocommerce.php' ] );

class FH_T_Host {
    use FisHotel_WooCommerce;
}
$host = new FH_T_Host();
$save = function ( $order, $date, $tick ) use ( $host ) {
    $_POST = [ 'fishotel_shipping_date_nonce' => 'ok', 'fishotel_shipping_date_admin' => $date, 'fishotel_pickup_admin_present' => '1' ];
    if ( $tick ) {
        $_POST['fishotel_pickup_admin'] = '1';
    }
    $host->fishotel_shipping_date_admin_save( $order->get_id(), $order );
    $_POST = [];
};
$box = function ( $order ) use ( $host ) {
    ob_start();
    $host->fishotel_shipping_date_display( $order );
    return ob_get_clean();
};
$weather = [ '_fh_weather_action' => 'heat_pack', '_fh_weather_checked_for' => '2026-12-03', '_fh_weather_high' => '20' ];

section( 'Tick "Local pickup" on a paid shipped order' );
fh_t_world();
$o = new WC_Order( 1001, 'processing', [ '_fishotel_shipping_date' => '2026-12-03' ] + $weather );
$o->ship_lines     = [ new FH_T_Ship_Line( 'flat_rate', 'UPS Next Day Air', 59.99 ) ];
$o->shipping_total = 59.99;
$h = $box( $o );
check( 'the box shows the tick box, unticked', false !== strpos( $h, 'name="fishotel_pickup_admin" value="1" style="width:auto;margin:0;">' ) && false !== strpos( $h, 'Local pickup — the customer collects' ) );
$save( $o, '2026-12-04', true );
same( 'marker and pickup day written; delivery date and its weather action deleted', [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-12-04' ], $o->meta );
check( 'a note says so', false !== strpos( implode( ' ', $o->notes ), 'local pickup' ) );
$h = $box( $o );
check( 'now ticked', false !== strpos( $h, 'name="fishotel_pickup_admin" value="1" style="width:auto;margin:0;" checked' ) );
check( 'the date box reads Pickup Date with the pickup day', false !== strpos( $h, 'FisHotel Pickup Date:' ) && false !== strpos( $h, 'value="2026-12-04"' ) );
check( 'shipping already charged is pointed out', false !== strpos( $h, 'Shipping charged: $59.99 — refund it if you are not charging for it.' ) );
check( 'no delivery capacity line on a pickup', false === strpos( $h, 'deliveries booked' ) );
$save( $o, '2026-12-07', true );
same( 'changing the day', '2026-12-07', $o->meta['_fishotel_pickup_date'] );

section( 'Refusals (nothing changes, a note says why)' );
foreach ( [
    'in a combined box'             => [ '_fishotel_fulfilled_by_order' => '2000' ],
    'a combined box itself'         => [ '_fishotel_is_fulfillment' => '1' ],
] as $what => $meta ) {
    fh_t_world();
    $o = new WC_Order( 1002, 'processing', [ '_fishotel_shipping_date' => '2026-12-03' ] + $meta );
    $before = $o->meta;
    $save( $o, '2026-12-04', true );
    same( "$what: unchanged", $before, $o->meta );
    check( "$what: a note", 1 === count( $o->notes ) && false !== strpos( $o->notes[0], 'not made a local pickup' ) );
}
fh_t_world();
$o = new WC_Order( 1003, 'processing', [ '_fishotel_shipping_date' => '2026-12-03' ] );
$GLOBALS['fh_t']['shipments'][1003] = [ (object) [ 'id' => 1 ] ];
$save( $o, '2026-12-04', true );
same( 'it has a shipment: unchanged', [ '_fishotel_shipping_date' => '2026-12-03' ], $o->meta );
fh_t_world();
$o = new WC_Order( 1004, 'processing', [ '_fishotel_shipping_date' => '2026-12-03' ] );
new WC_Order( 1005, 'processing', [ '_fishotel_piggyback_of' => '1004' ] );
$save( $o, '2026-12-04', true );
same( 'another open order rides with it for free: unchanged', [ '_fishotel_shipping_date' => '2026-12-03' ], $o->meta );
check( '... the note names that order', false !== strpos( implode( ' ', $o->notes ), '#1005' ) );
fh_t_world( [ 'theme_ready' => false ] );
$o = new WC_Order( 1006, 'processing', [ '_fishotel_shipping_date' => '2026-12-03' ] );
check( 'theme not ready: the tick box is drawn disabled', false !== strpos( $box( $o ), 'disabled' ) && false !== strpos( $box( $o ), 'waiting for theme 1.33.0' ) );
$save( $o, '2026-12-04', true );
same( 'theme not ready: unchanged', [ '_fishotel_shipping_date' => '2026-12-03' ], $o->meta );

section( 'Untick' );
fh_t_world();
$o = new WC_Order( 1007, 'processing', [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-12-04' ] );
$o->ship_lines = [ new FH_T_Ship_Line( 'local_pickup', 'Local pickup' ) ];
$save( $o, '2026-12-04', false );
same( 'refused while the shipping line says Local pickup', [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-12-04' ], $o->meta );
check( '... with the steps', false !== strpos( implode( ' ', $o->notes ), 'replace the Local pickup line with the shipping charge' ) );
fh_t_world();
$o = new WC_Order( 1008, 'processing', [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-12-04' ] );
$o->ship_lines = [ new FH_T_Ship_Line( 'flat_rate', 'UPS Next Day Air', 59.99 ) ];
$save( $o, '2026-12-04', false );
same( 'with the shipping line replaced: the pickup keys go, the day becomes the delivery date', [ '_fishotel_shipping_date' => '2026-12-04' ], $o->meta );
check( '... with today\'s "breaks a delivery rule" note (a Friday)', false !== strpos( implode( ' ', $o->notes ), 'breaks a delivery rule' ) );

section( 'An order made by hand' );
fh_t_world();
$o = new WC_Order( 1009, 'processing' );
$o->created_via = 'admin';
$save( $o, '', true );
same( 'ticked with no day: the marker only (it shows under "No day chosen")', [ '_fishotel_pickup' => '1' ], $o->meta );
fh_t_world();
$o = new WC_Order( 1010, 'processing' );
$o->ship_lines = [ new FH_T_Ship_Line( 'local_pickup', 'Local pickup' ) ];
check( 'a Local pickup line added by hand: the box opens ticked', false !== strpos( $box( $o ), 'value="1" style="width:auto;margin:0;" checked' ) );
$save( $o, '2026-12-04', true );
same( '... and the save sets the marker', [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-12-04' ], $o->meta );

section( 'Switched off: the order screen is exactly as before' );
fh_t_world( [ 'options' => [ 'fishotel_pickup_enabled' => '0' ] ] );
$o = new WC_Order( 1011, 'processing', [ '_fishotel_shipping_date' => '2026-12-03' ] );
check( 'no tick box', false === strpos( $box( $o ), 'fishotel_pickup_admin' ) );
$_POST = [ 'fishotel_shipping_date_nonce' => 'ok', 'fishotel_shipping_date_admin' => '2026-12-08' ];
$host->fishotel_shipping_date_admin_save( 1011, $o );
$_POST = [];
same( 'the date saves as today', [ '_fishotel_shipping_date' => '2026-12-08' ], $o->meta );

section( 'The one-time tidy' );
fh_t_world();
$a = new WC_Order( 1101, 'processing', [ '_fishotel_shipping_date' => '2026-12-05' ] );
$a->ship_lines = [ new FH_T_Ship_Line( 'local_pickup', 'Local pickup' ) ];
$b = new WC_Order( 1102, 'on-hold' );
$b->ship_lines = [ new FH_T_Ship_Line( 'pickup_location', 'Pickup' ) ];
$c = new WC_Order( 1103, 'processing', [ '_fishotel_shipping_date' => '2026-12-05', '_fishotel_fulfilled_by_order' => '1200' ] );
$c->ship_lines = [ new FH_T_Ship_Line( 'local_pickup', 'Local pickup' ) ];
$d = new WC_Order( 1104, 'processing', [ '_fishotel_shipping_date' => '2026-12-05', '_fishotel_is_fulfillment' => '1' ] );
$d->ship_lines = [ new FH_T_Ship_Line( 'local_pickup', 'Local pickup' ) ];
$e = new WC_Order( 1105, 'processing', [ '_fishotel_shipping_date' => '2026-12-03' ] );
$e->ship_lines = [ new FH_T_Ship_Line( 'flat_rate', 'UPS', 59.99 ) ];
$f = new WC_Order( 1106, 'completed', [ '_fishotel_shipping_date' => '2026-11-05' ] );
$f->ship_lines = [ new FH_T_Ship_Line( 'local_pickup', 'Local pickup' ) ];
same( 'ran', 2, FisHotel_Pickup_Admin::tidy() );
same( 'an open order with a pickup line: marked, its day moved', [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-12-05' ], $a->meta );
check( '... and a note', 1 === count( $a->notes ) );
same( 'one with no day: marked', [ '_fishotel_pickup' => '1' ], $b->meta );
same( 'a folded source is skipped (its date lives on the wrapper)', '2026-12-05', $c->meta['_fishotel_shipping_date'] );
same( 'a combined-box wrapper is skipped', '2026-12-05', $d->meta['_fishotel_shipping_date'] );
same( 'a shipped order untouched', [ '_fishotel_shipping_date' => '2026-12-03' ], $e->meta );
same( 'a completed order untouched', [ '_fishotel_shipping_date' => '2026-11-05' ], $f->meta );
same( 'once', 0, FisHotel_Pickup_Admin::tidy() );
fh_t_world( [ 'theme_ready' => false ] );
$a = new WC_Order( 1107, 'processing', [ '_fishotel_shipping_date' => '2026-12-05' ] );
$a->ship_lines = [ new FH_T_Ship_Line( 'local_pickup', 'Local pickup' ) ];
same( 'theme not ready: nothing', 0, FisHotel_Pickup_Admin::tidy() );
same( '... untouched', [ '_fishotel_shipping_date' => '2026-12-05' ], $a->meta );
fh_t_world( [ 'options' => [ 'fishotel_pickup_enabled' => '0' ] ] );
$a = new WC_Order( 1108, 'processing', [ '_fishotel_shipping_date' => '2026-12-05' ] );
$a->ship_lines = [ new FH_T_Ship_Line( 'local_pickup', 'Local pickup' ) ];
same( 'switch off: nothing (no existing order changes until the owner ticks it)', 0, FisHotel_Pickup_Admin::tidy() );

section( 'The orders-list badge in ShipTracker\'s date column' );
fh_t_world();
$p = new WC_Order( 1201, 'processing', [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-12-05' ] );
ob_start();
FisHotel_Pickup_Admin::list_column( 'fst_ship_date', $p );
same( 'PICKUP Sat, Dec 5', '<span class="fh-pickup-badge" style="display:inline-block;margin-left:4px;padding:1px 6px;border-radius:3px;background:#2e7d32;color:#fff;font-size:11px;font-weight:700;white-space:nowrap;">PICKUP Sat, Dec 5</span>', ob_get_clean() );
ob_start();
FisHotel_Pickup_Admin::list_column( 'fst_ship_date', new WC_Order( 1202, 'processing', [ '_fishotel_pickup' => '1' ] ) );
check( 'no day', false !== strpos( ob_get_clean(), 'PICKUP — no day' ) );
ob_start();
FisHotel_Pickup_Admin::list_column( 'fst_ship_date', new WC_Order( 1203, 'processing', [ '_fishotel_shipping_date' => '2026-12-03' ] ) );
same( 'a shipped order: nothing', '', ob_get_clean() );
ob_start();
FisHotel_Pickup_Admin::list_column( 'order_total', $p );
same( 'another column: nothing', '', ob_get_clean() );
ob_start();
FisHotel_Pickup_Admin::list_column_legacy( 'fst_ship_date', 1201 );
check( 'the legacy screen passes an id', false !== strpos( ob_get_clean(), 'PICKUP Sat, Dec 5' ) );

section( 'Review fixes: a refused change says why at the top of the screen, not only in a note' );
fh_t_world();
WC_Admin_Meta_Boxes::$errors = [];
$o = new WC_Order( 1301, 'processing', [ '_fishotel_shipping_date' => '2026-12-03', '_fishotel_fulfilled_by_order' => '2000' ] );
$save( $o, '2026-12-04', true );
check( 'ticking an order in a combined box: the reason at the top', 1 === count( WC_Admin_Meta_Boxes::$errors ) && false !== strpos( WC_Admin_Meta_Boxes::$errors[0], 'combined box' ), json_encode( WC_Admin_Meta_Boxes::$errors ) );
WC_Admin_Meta_Boxes::$errors = [];
$o = new WC_Order( 1302, 'processing', [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-12-04' ] );
$o->ship_lines = [ new FH_T_Ship_Line( 'local_pickup', 'Local pickup' ) ];
$save( $o, '2026-12-04', false );
check( 'unticking while the line says Local pickup: the steps at the top', 1 === count( WC_Admin_Meta_Boxes::$errors ) && false !== strpos( WC_Admin_Meta_Boxes::$errors[0], 'replace the Local pickup line' ), json_encode( WC_Admin_Meta_Boxes::$errors ) );

section( 'Review fixes: the orders-list badge does not wrap' );
fh_t_world();
$o = new WC_Order( 1303, 'processing', [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-12-04' ] );
ob_start();
FisHotel_Pickup_Admin::list_column( 'fst_ship_date', $o );
check( 'white-space:nowrap on the badge', false !== strpos( ob_get_clean(), 'white-space:nowrap' ) );

finish();
