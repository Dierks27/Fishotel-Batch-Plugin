<?php
/**
 * Local pickup (10.39): the block on the checkout page and its refresh
 * fragment — the plugin's real fishotel_shipping_date_field().
 *
 *   php tests/pickup-block-test.php
 *
 * CLI only. Every name and address is invented.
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

function world( array $o = [] ) {
    $pkg          = fh_t_world( $o );
    $pkg          = FisHotel_Pickup::filter_packages( [ $pkg ] )[0];
    $pkg['rates'] = FisHotel_Pickup::filter_rates( $pkg['rates'], $pkg );
    WC()->shipping->packages = [ $pkg ];
    return $pkg;
}
function field( $host, $value = null ) {
    $c = new FH_T_Checkout();
    if ( null !== $value ) {
        $c->values['fishotel_shipping_date'] = $value;
    }
    ob_start();
    $host->fishotel_shipping_date_field( $c );
    return ob_get_clean();
}
/** Today's (10.38) delivery field, as it has always been printed. */
function todays_field( $value = '' ) {
    $dates = [];
    foreach ( fishotel_delivery_rules()->allowed_dates() as $row ) {
        if ( $row['open'] ) {
            $dates[ $row['date'] ] = $row['long_label'];
        }
    }
    ob_start();
    echo '<div id="fishotel-shipping-date-field">';
    woocommerce_form_field( 'fishotel_shipping_date', [ 'type' => 'select', 'class' => [ 'form-row-wide' ], 'label' => 'Select Delivery Day', 'required' => true, 'options' => array_merge( [ '' => '— Choose a delivery date —' ], $dates ) ], $value );
    echo '</div>';
    return ob_get_clean();
}
$private = [ '12 Example Lane', 'side bell', '55000' ];

section( 'Switched off: exactly today\'s markup, no wrapper' );
world( [ 'options' => [ 'fishotel_pickup_enabled' => '0' ] ] );
same( 'fish cart', todays_field(), field( $host ) );
world( [ 'options' => [ 'fishotel_pickup_enabled' => '0' ], 'cart' => [ 20 ] ] );
same( 'no fish: nothing, as today', '', field( $host ) );
world( [ 'theme_ready' => false ] );
same( 'theme not ready: exactly today\'s markup', todays_field(), field( $host ) );

section( 'Offered (Minnesota fish cart), shipping chosen' );
world();
$h = field( $host );
check( 'one wrapper #fishotel-date-zone', 1 === substr_count( $h, '<div id="fishotel-date-zone">' ) );
check( 'the choice, inside .fh-pickup-choice', false !== strpos( $h, 'class="fh-pickup-choice"' ) );
check( '"Ship to me" carries the first paid rate and is chosen', false !== strpos( $h, 'value="flat_rate:1" checked="checked"> Ship to me' ) );
check( 'the radios are WooCommerce\'s own field (shipping_method[0], data-index 0)', 2 === substr_count( $h, 'name="shipping_method[0]" data-index="0"' ) );
check( '"Local pickup in Maple Hollow, MN — free"', false !== strpos( $h, 'Local pickup in Maple Hollow, MN — free' ) );
check( 'today\'s delivery field, inner id and field name kept', false !== strpos( $h, todays_field() ) );
check( 'no pickup hours line while shipping is chosen', false === strpos( $h, 'Pickup hours' ) );
foreach ( $private as $p ) {
    check( "no '$p' in the page", false === strpos( $h, $p ) );
}

// Review (owner and customer eyes), finding 9: "Ship to me" showed no price once pickup was chosen.
check( '"Ship to me" names the shipping and its price', false !== strpos( $h, '> Ship to me — UPS Next Day Air: $59.99</label>' ) );
world( [ 'options' => [ 'fishotel_pickup_town' => '<b>Maple</b> "Hollow"' ] ] );
check( 'the town is escaped', false !== strpos( field( $host ), 'Local pickup in &lt;b&gt;Maple&lt;/b&gt; &quot;Hollow&quot; — free' ) );

section( 'Pickup chosen' );
world( [ 'chosen' => 'local_pickup:fishotel' ] );
$h = field( $host, '2026-12-04' );
check( 'Local pickup is the checked radio', false !== strpos( $h, 'value="local_pickup:fishotel" checked="checked">' ) );
check( 'the hours beside the date, as soon as pickup is chosen', false !== strpos( $h, 'Pickup hours: 10 AM to 4 PM' ) );
check( 'the address comes later', false !== strpos( $h, 'The address comes with your order confirmation.' ) );
check( 'label "Pickup date"', false !== strpos( $h, '>Pickup date</label>' ) );
check( '"— Choose a pickup date —"', false !== strpos( $h, '— Choose a pickup date —' ) );
check( 'Wednesday December 2 (tomorrow) offered', false !== strpos( $h, 'value="2026-12-02"' ) );
check( 'Friday December 4 offered and kept selected', false !== strpos( $h, 'value="2026-12-04" selected' ) );
check( 'no Saturday', false === strpos( $h, 'value="2026-12-05"' ) );
check( 'still inside #fishotel-shipping-date-field named fishotel_shipping_date', false !== strpos( $h, '<div id="fishotel-shipping-date-field"><p class="form-row form-row-wide" id="fishotel_shipping_date_field">' ) && false !== strpos( $h, 'name="fishotel_shipping_date"' ) );
foreach ( $private as $p ) {
    check( "no '$p' in the page", false === strpos( $h, $p ) );
}
world( [ 'chosen' => 'local_pickup:fishotel', 'options' => [ 'fishotel_pickup_hours' => '' ] ] );
check( 'no hours typed: no hours line', false === strpos( field( $host ), 'Pickup hours' ) );

section( 'Dry goods (no fish)' );
world( [ 'cart' => [ 20 ] ] );
$h = field( $host );
check( 'the wrapper is printed for a no-fish cart', false !== strpos( $h, '<div id="fishotel-date-zone">' ) );
check( '... with the choice', false !== strpos( $h, 'fh-pickup-choice' ) );
check( '... and no date field while shipped (as today)', false === strpos( $h, 'fishotel_shipping_date' ) );
world( [ 'cart' => [ 20 ], 'chosen' => 'local_pickup:fishotel' ] );
check( 'pickup: a pickup date is asked, fish or not', false !== strpos( field( $host ), '>Pickup date</label>' ) );

section( 'Not offered' );
world( [ 'state' => 'IL' ] );
$h = field( $host );
same( 'Illinois fish cart: today\'s markup inside the wrapper', '<div id="fishotel-date-zone"><input type="hidden" name="fishotel_date_zone" value="1">' . todays_field() . '</div>', $h );
world( [ 'state' => 'IL', 'cart' => [ 20 ] ] );
same( 'Illinois dry goods: an empty wrapper (there for the refresh)', '<div id="fishotel-date-zone"><input type="hidden" name="fishotel_date_zone" value="1"></div>', field( $host ) );
world( [ 'cart' => [ 10, 30 ] ] );
$h = field( $host );
check( 'supplier medication: the line, no choice', false !== strpos( $h, 'Local pickup isn&#039;t available while Test Remedy is in the cart' ) && false === strpos( $h, 'fh-pickup-choice' ) );
world();
$GLOBALS['fh_t']['host'] = new WC_Order( 5101, 'processing' );
$pkg = FisHotel_Pickup::filter_packages( [ WC()->shipping->packages[0] ] )[0];
$pkg['rates'] = FisHotel_Pickup::filter_rates( $pkg['rates'], $pkg );
WC()->shipping->packages = [ $pkg ];
check( 'riding on an open order: the line', false !== strpos( field( $host ), 'This order will travel with your open order #5101' ) );

section( 'The refresh fragment' );
world( [ 'chosen' => 'local_pickup:fishotel' ] );
$_POST = [ 'post_data' => 'billing_state=MN&fishotel_shipping_date=2026-12-04' ];
$frag  = $host->fishotel_date_zone_fragment( [ '.woocommerce-checkout-review-order-table' => '<table></table>' ] );
check( 'the zone is a fragment', isset( $frag['#fishotel-date-zone'] ) && 0 === strpos( $frag['#fishotel-date-zone'], '<div id="fishotel-date-zone">' ) );
check( 'WooCommerce\'s own fragments are kept', isset( $frag['.woocommerce-checkout-review-order-table'] ) );
check( 'the chosen day is kept while valid for the chosen way', false !== strpos( $frag['#fishotel-date-zone'], 'value="2026-12-04" selected' ) );
world( [ 'chosen' => 'flat_rate:1' ] );
$frag = $host->fishotel_date_zone_fragment( [] );
check( 'switched to shipping: a Friday is no delivery day, so the list starts at "— Choose a delivery date —" again', false !== strpos( $frag['#fishotel-date-zone'], '<option value="" selected>— Choose a delivery date —' ) && false === strpos( $frag['#fishotel-date-zone'], '2026-12-04' ) );
$_POST = [ 'post_data' => 'fishotel_shipping_date=2026-12-03' ];
$frag  = $host->fishotel_date_zone_fragment( [] );
check( '... and a Thursday chosen for delivery stays chosen', false !== strpos( $frag['#fishotel-date-zone'], 'value="2026-12-03" selected' ) );
foreach ( $private as $p ) {
    check( "no '$p' in the refresh answer", false === strpos( json_encode( $frag ), $p ) );
}
world( [ 'options' => [ 'fishotel_pickup_enabled' => '0' ] ] );
same( 'switched off: no fragment added', [ 'x' => 'y' ], $host->fishotel_date_zone_fragment( [ 'x' => 'y' ] ) );

section( 'Switched off while a checkout with the zone is open (integration walk, row 21)' );
// The walk: a customer had chosen Local pickup; the owner switched pickup off; on the next refresh the total went
// back to shipping but the old zone stayed on the page, still showing "Local pickup — free" ticked.
world( [ 'chosen' => 'local_pickup:fishotel' ] );
check( 'the zone carries a marker the refresh posts back', false !== strpos( field( $host ), '<input type="hidden" name="fishotel_date_zone" value="1">' ) );
world( [ 'options' => [ 'fishotel_pickup_enabled' => '0' ] ] );
$_POST = [ 'post_data' => 'billing_state=MN&shipping_method%5B0%5D=local_pickup%3Afishotel&fishotel_date_zone=1&fishotel_shipping_date=2026-12-04' ];
$frag  = $host->fishotel_date_zone_fragment( [ 'x' => 'y' ] );
same( 'a page drawn with the zone gets today\'s field in its place', todays_field(), $frag['#fishotel-date-zone'] ?? null );
check( '... and WooCommerce\'s own fragments are kept', 'y' === ( $frag['x'] ?? '' ) );
$posted = $_POST;
world( [ 'options' => [ 'fishotel_pickup_enabled' => '0' ], 'cart' => [ 20 ] ] );
$_POST = $posted; // world() empties $_POST
$frag = $host->fishotel_date_zone_fragment( [] );
same( 'no fish: the zone is removed (today prints nothing)', '', $frag['#fishotel-date-zone'] ?? null );
world( [ 'theme_ready' => false ] );
$_POST = $posted;
$frag = $host->fishotel_date_zone_fragment( [] );
same( 'theme rolled back under an open checkout: today\'s field too', todays_field(), $frag['#fishotel-date-zone'] ?? null );
$_POST = [ 'post_data' => 'billing_state=MN&fishotel_shipping_date=2026-12-03' ];
world( [ 'options' => [ 'fishotel_pickup_enabled' => '0' ] ] );
same( 'a page drawn without the zone (switched off all along): no fragment, as today', [ 'x' => 'y' ], $host->fishotel_date_zone_fragment( [ 'x' => 'y' ] ) );
$_POST = [];

finish();
