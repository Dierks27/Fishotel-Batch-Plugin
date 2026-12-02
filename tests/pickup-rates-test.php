<?php
/**
 * Local pickup (10.39): the two shipping filters.
 *
 *   php tests/pickup-rates-test.php
 *
 * CLI only.
 */

if ( 'cli' !== PHP_SAPI ) {
    exit;
}
require __DIR__ . '/lib/pickup-stubs.php';
fh_t_load( [ 'class-us-dates.php', 'class-delivery-rules.php', 'class-order-meta.php', 'class-holidays.php', 'class-pickup.php' ] );

$ids = function ( array $rates ) { return array_keys( $rates ); };

section( 'woocommerce_package_rates: the zone\'s pickup rows always go; ours is added last, only when offered' );
$pkg   = fh_t_world( [ 'zone_rates' => [ 'local_pickup:3' => 'local_pickup', 'pickup_location:0' => 'pickup_location' ] ] );
$pkg   = FisHotel_Pickup::filter_packages( [ $pkg ] )[0];
$rates = FisHotel_Pickup::filter_rates( $pkg['rates'], $pkg );
same( 'paid rate first, ours last, the zone\'s two pickup rows gone', [ 'flat_rate:1', 'local_pickup:fishotel' ], $ids( $rates ) );
$p = $rates['local_pickup:fishotel'];
same( 'our rate', [ 'Local pickup', 0, 'local_pickup', 'none' ], [ $p->get_label(), $p->get_cost(), $p->get_method_id(), $p->tax_status ] );
same( 'the paid rate untouched', 59.99, $rates['flat_rate:1']->get_cost() );

$pkg   = fh_t_world( [ 'zone_rates' => [ 'local_pickup:3' => 'local_pickup' ], 'state' => 'IL' ] );
$rates = FisHotel_Pickup::filter_rates( $pkg['rates'], $pkg );
same( 'Illinois: no pickup row at all, the zone\'s removed too', [ 'flat_rate:1' ], $ids( $rates ) );

$pkg   = fh_t_world( [ 'zone_rates' => [ 'local_pickup:3' => 'local_pickup' ], 'options' => [ 'fishotel_pickup_enabled' => '0' ] ] );
$rates = FisHotel_Pickup::filter_rates( $pkg['rates'], $pkg );
same( 'switch off: the zone\'s own pickup row stays exactly as today', [ 'flat_rate:1', 'local_pickup:3' ], $ids( $rates ) );

$pkg = fh_t_world( [ 'zone_rates' => [ 'local_pickup:3' => 'local_pickup' ] ] );
$pkg['rates'] = [ 'local_pickup:3' => $pkg['rates']['local_pickup:3'] ];
same( 'only the zone\'s pickup row: removed, ours not added (never the only rate)', [], $ids( FisHotel_Pickup::filter_rates( $pkg['rates'], $pkg ) ) );

$pkg = fh_t_world();
$GLOBALS['fh_t']['rest'] = true;
same( 'a Store API request: no pickup', [ 'flat_rate:1' ], $ids( FisHotel_Pickup::filter_rates( $pkg['rates'], $pkg ) ) );

section( 'woocommerce_cart_shipping_packages: the tag changes with each setting, so the rate cache is not reused' );
$tag = function ( array $o = [], callable $also = null ) {
    $pkg = fh_t_world( $o );
    if ( $also ) {
        $also();
    }
    $out = FisHotel_Pickup::filter_packages( [ $pkg ] );
    return $out[0]['fishotel_pickup'];
};
$base = $tag();
check( 'a tag is set', is_string( $base ) && '' !== $base );
same( 'the same world gives the same tag', $base, $tag() );
check( 'switch off', $base !== $tag( [ 'options' => [ 'fishotel_pickup_enabled' => '0' ] ] ) );
check( 'states', $base !== $tag( [ 'options' => [ 'fishotel_pickup_states' => [ 'MN' ] ] ] ) );
check( 'theme ready', $base !== $tag( [ 'theme_ready' => false ] ) );
check( 'an open order to ride on', $base !== $tag( [], function () { $GLOBALS['fh_t']['host'] = new WC_Order( 5101, 'processing' ); } ) );
check( 'no open pickup day', $base !== $tag( [ 'options' => [ 'fishotel_pickup_days' => [] ] ] ) );
// Review (checkout and privacy), finding 1: the Store API reused the classic page's stored rates (same tag), so
// it was offered "Local pickup" and placed it with no day and no checks.
$classic = $tag();
$store   = $tag( [], function () { $GLOBALS['fh_t']['rest'] = true; } );
check( 'a Store API request (block checkout, express buttons) gets another tag than the classic page', $classic !== $store );

section( 'Customers outside the five states: no open-order look-up and no calendar work (review: nothing else changed, finding 5)' );
FisHotel_Checkout_Reuse::$asked = [];
$pkg = fh_t_world( [ 'state' => 'IL' ] );
$GLOBALS['fh_t']['host'] = new WC_Order( 5102, 'processing' );
$out = FisHotel_Pickup::filter_packages( [ $pkg ] );
FisHotel_Pickup::filter_rates( $pkg['rates'], $out[0] );
same( 'Illinois: the theme\'s open-order scan is never asked', [], FisHotel_Checkout_Reuse::$asked );
check( 'Illinois and Wisconsin still get different tags (the cache splits by state)', $out[0]['fishotel_pickup'] !== FisHotel_Pickup::filter_packages( [ fh_t_world( [ 'state' => 'WI' ] ) ] )[0]['fishotel_pickup'] );
FisHotel_Checkout_Reuse::$asked = [];
$pkg = fh_t_world( [ 'state' => 'WI' ] );
FisHotel_Pickup::filter_rates( $pkg['rates'], FisHotel_Pickup::filter_packages( [ $pkg ] )[0] );
check( 'Wisconsin: asked as before', count( FisHotel_Checkout_Reuse::$asked ) >= 1 );

$pkg = fh_t_world();
same( 'the package count is kept for the rate filter', 1, FisHotel_Pickup::filter_packages( [ $pkg ] )[0]['fishotel_pickup_packages'] );
same( 'two packages', 2, FisHotel_Pickup::filter_packages( [ $pkg, $pkg ] )[1]['fishotel_pickup_packages'] );
$pkg = fh_t_world( [ 'options' => [ 'fishotel_pickup_enabled' => '0' ] ] );
same( 'switch off: packages untouched (as today)', [ $pkg ], FisHotel_Pickup::filter_packages( [ $pkg ] ) );

finish();
