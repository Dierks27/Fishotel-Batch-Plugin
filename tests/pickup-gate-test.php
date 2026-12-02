<?php
/**
 * Local pickup (10.39): who is offered pickup — FisHotel_Pickup::decide()
 * and the facts it is given at a real checkout.
 *
 *   php tests/pickup-gate-test.php
 *
 * CLI only. Every name, town and order number is invented.
 */

if ( 'cli' !== PHP_SAPI ) {
    exit;
}
require __DIR__ . '/lib/pickup-stubs.php';
fh_t_load( [ 'class-us-dates.php', 'class-delivery-rules.php', 'class-order-meta.php', 'class-holidays.php', 'class-pickup.php' ] );

$yes = [
    'enabled' => true, 'theme_ready' => true, 'classic' => true, 'packages' => 1, 'other_rates' => 1,
    'country' => 'US', 'state' => 'MN', 'states' => [ 'MN', 'WI', 'SD', 'ND', 'IA' ],
    'supplier_item' => '', 'host_order' => '', 'inherited_date' => '', 'open_days' => true,
];
$D = function ( array $change ) use ( $yes ) { return FisHotel_Pickup::decide( $change + $yes ); };

section( 'decide(): offered in the five states' );
foreach ( [ 'MN', 'WI', 'SD', 'ND', 'IA' ] as $st ) {
    same( "$st", true, $D( [ 'state' => $st ] )['offer'] );
}
foreach ( [ 'IL', 'NE', 'MI', 'MT', 'CA' ] as $st ) {
    $r = $D( [ 'state' => $st ] );
    same( "$st: not offered, no line", [ false, 'region', '' ], [ $r['offer'], $r['reason'], $r['line'] ] );
}
same( 'a lower-case state from a form', true, $D( [ 'state' => 'mn' ] )['offer'] );
same( 'not the US', 'region', $D( [ 'country' => 'CA', 'state' => 'MN' ] )['reason'] );

section( 'decide(): each condition, in order, the first that fails is the reason' );
same( 'switched off', 'off', $D( [ 'enabled' => false ] )['reason'] );
same( 'the theme is not ready', 'theme', $D( [ 'theme_ready' => false ] )['reason'] );
same( 'block checkout / Store API', 'block', $D( [ 'classic' => false ] )['reason'] );
same( 'two packages', 'packages', $D( [ 'packages' => 2 ] )['reason'] );
same( 'no other rate: pickup is never the only rate', 'no_rate', $D( [ 'other_rates' => 0 ] )['reason'] );
same( 'no open pickup day', 'no_days', $D( [ 'open_days' => false ] )['reason'] );
same( 'switched off beats everything', 'off', $D( [ 'enabled' => false, 'state' => 'IL', 'theme_ready' => false ] )['reason'] );
$sup = $D( [ 'supplier_item' => 'Test Remedy' ] );
same( 'a supplier-shipped line: not offered', [ false, 'supplier' ], [ $sup['offer'], $sup['reason'] ] );
same( '... with the line', 'Local pickup isn\'t available while Test Remedy is in the cart, because our supplier posts it to you. Remove it, finish this order as a pickup, then order Test Remedy on its own.', $sup['line'] );
$ride = $D( [ 'host_order' => '5101' ] );
same( 'riding on an open order: not offered', [ false, 'rides' ], [ $ride['offer'], $ride['reason'] ] );
same( '... with the line', 'This order will travel with your open order #5101, so local pickup isn\'t offered. Contact us if you would rather collect.', $ride['line'] );
same( 'an inherited delivery date: not offered', 'rides', $D( [ 'inherited_date' => '2026-12-03' ] )['reason'] );
same( 'a supplier line outside the five states shows no line', '', $D( [ 'supplier_item' => 'Test Remedy', 'state' => 'IL' ] )['line'] );
same( 'ok', [ true, 'ok', '' ], array_values( array_intersect_key( $D( [] ), array_flip( [ 'offer', 'reason', 'line' ] ) ) ) );

section( 'The facts at a checkout (Tuesday, December 1, 2026)' );
$pkg = fh_t_world();
$f   = FisHotel_Pickup::facts_for_package( $pkg );
same( 'a Minnesota fish cart: offered', true, FisHotel_Pickup::decide( $f )['offer'] );
same( 'the theme was asked about the destination', [ 'country' => 'US', 'state' => 'MN', 'postcode' => '55000', 'city' => 'Maple Hollow' ], end( FisHotel_Checkout_Reuse::$asked ) );

$pkg = fh_t_world( [ 'unset' => [ 'fishotel_pickup_enabled' ] ] );
same( 'switch never saved = off', 'off', FisHotel_Pickup::decide( FisHotel_Pickup::facts_for_package( $pkg ) )['reason'] );
$pkg = fh_t_world( [ 'theme_ready' => false ] );
same( 'theme not ready', 'theme', FisHotel_Pickup::decide( FisHotel_Pickup::facts_for_package( $pkg ) )['reason'] );
$pkg = fh_t_world( [ 'state' => 'IL' ] );
same( 'Illinois', 'region', FisHotel_Pickup::decide( FisHotel_Pickup::facts_for_package( $pkg ) )['reason'] );
$pkg = fh_t_world( [ 'cart' => [ 10, 30 ] ] );
$r   = FisHotel_Pickup::decide( FisHotel_Pickup::facts_for_package( $pkg ) );
same( 'fish + supplier medication: not offered, the product named', [ 'supplier', true ], [ $r['reason'], false !== strpos( $r['line'], 'Test Remedy' ) ] );
$pkg = fh_t_world();
$GLOBALS['fh_t']['host'] = new WC_Order( 5101, 'processing', [ '_fishotel_shipping_date' => '2026-12-03' ] );
same( 'the cart rides for free on an open order: no', 'rides', FisHotel_Pickup::decide( FisHotel_Pickup::facts_for_package( $pkg ) )['reason'] );
$pkg = fh_t_world();
new WC_Order( 5102, 'processing', [ '_fishotel_shipping_date' => '2026-12-03' ] );
$GLOBALS['fh_t']['host'] = null;
same( 'an open order that cannot carry this cart: yes', true, FisHotel_Pickup::decide( FisHotel_Pickup::facts_for_package( $pkg ) )['offer'] );
$pkg = fh_t_world();
FisHotel_Pickup::set_inherited_source( function () { return '2026-12-03'; } );
same( 'a delivery date inherited from an open order: no', 'rides', FisHotel_Pickup::decide( FisHotel_Pickup::facts_for_package( $pkg ) )['reason'] );
FisHotel_Pickup::set_inherited_source( null );
$pkg = fh_t_world();
$pkg['rates'] = [];
same( 'no other rate', 'no_rate', FisHotel_Pickup::decide( FisHotel_Pickup::facts_for_package( $pkg ) )['reason'] );
$pkg = fh_t_world();
$pkg['fishotel_pickup_packages'] = 2;
same( 'two packages', 'packages', FisHotel_Pickup::decide( FisHotel_Pickup::facts_for_package( $pkg ) )['reason'] );
$pkg = fh_t_world( [ 'options' => [ 'fishotel_pickup_days' => [] ] ] );
same( 'no open pickup day', 'no_days', FisHotel_Pickup::decide( FisHotel_Pickup::facts_for_package( $pkg ) )['reason'] );
$pkg = fh_t_world();
$GLOBALS['fh_t']['rest'] = true;
same( 'a Store API request (block checkout)', 'block', FisHotel_Pickup::decide( FisHotel_Pickup::facts_for_package( $pkg ) )['reason'] );

section( 'theme_ready(): the constant, or no open-order code at all' );
fh_t_world();
FisHotel_Pickup::set_theme_ready( null );
check( 'the stand-in theme here has the open-order class and no constant: not ready', ! FisHotel_Pickup::theme_ready() );
define( 'FISHOTEL_THEME_PICKUP_AWARE', 1 );
check( 'with FISHOTEL_THEME_PICKUP_AWARE: ready', FisHotel_Pickup::theme_ready() );

finish();
