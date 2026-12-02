<?php
/**
 * Local pickup (10.39): the "Local pickup" section of Batch HQ → Delivery.
 *
 *   php tests/pickup-settings-test.php
 *
 * CLI only. The store address below is invented.
 */

if ( 'cli' !== PHP_SAPI ) {
    exit;
}
require __DIR__ . '/lib/pickup-stubs.php';
fh_t_load( [ 'class-us-dates.php', 'class-delivery-rules.php', 'class-order-meta.php', 'class-holidays.php', 'class-pickup.php', 'class-ship-day.php', 'class-ship-day-paperwork.php', 'class-pickup-admin.php' ] );
$A = 'FisHotel_Pickup_Admin';

$store = [
    'woocommerce_store_address'   => '12 Example Lane',
    'woocommerce_store_address_2' => '',
    'woocommerce_store_city'      => 'Maple Hollow',
    'woocommerce_default_country' => 'US:MN',
    'woocommerce_store_postcode'  => '55000',
];
$fresh = function () use ( $store ) {
    fh_t_world( [ 'options' => $store, 'unset' => [ 'fishotel_pickup_enabled', 'fishotel_pickup_town', 'fishotel_pickup_address', 'fishotel_pickup_hours', 'fishotel_pickup_notes', 'fishotel_pickup_days' ] ] );
};

section( 'Before the first save: the form is prefilled, nothing is stored' );
$fresh();
$h = $A::settings_html();
check( 'the switch is off and says so', false !== strpos( $h, 'name="pickup_enabled" value="1">' ) && false !== strpos( $h, 'Off — tick to start.' ) );

foreach ( [ 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday' ] as $d ) {
    check( "$d ticked", false !== strpos( $h, 'name="pickup_days[]" value="' . $d . '" checked' ) );
}
foreach ( [ 'Saturday', 'Sunday' ] as $d ) {
    check( "$d not ticked", false !== strpos( $h, 'name="pickup_days[]" value="' . $d . '">' ) );
}
check( 'the hours box prefilled "10 AM to 4 PM"', false !== strpos( $h, 'name="pickup_hours" value="10 AM to 4 PM"' ) );
check( 'the town prefilled from the store address', false !== strpos( $h, 'name="pickup_town" value="Maple Hollow, MN"' ) );
check( 'the address prefilled from the store address', false !== strpos( $h, "12 Example Lane\nMaple Hollow, MN 55000</textarea>" ) );
check( 'the address is said to go only to paid pickups', false !== strpos( $h, 'Sent only to customers who have paid for a pickup' ) );
check( 'customers choose a day, not a time', false !== strpos( $h, 'Customers choose a day, not a time' ) );
check( 'the hidden marker that the section was posted', false !== strpos( $h, 'name="pickup_settings_present" value="1"' ) );
check( 'read-only: offered to the five states', false !== strpos( $h, 'Offered to: MN, WI, SD, ND, IA' ) );
check( 'read-only: earliest pickup tomorrow', false !== strpos( $h, 'Earliest pickup: tomorrow' ) );
check( 'read-only: blocked dates close pickups too', false !== strpos( $h, 'Blocked dates and the holidays above also close pickups' ) );
check( 'read-only: no delivery slot', false !== strpos( $h, 'Pickups do not count toward Max Deliveries Per Day' ) );
check( 'read-only: the paperwork', false !== strpos( $h, 'No shipping label; the invoice prints from the Local pickups list on Ship Day.' ) );
foreach ( [ 'fishotel_pickup_enabled', 'fishotel_pickup_town', 'fishotel_pickup_address', 'fishotel_pickup_hours', 'fishotel_pickup_days' ] as $opt ) {
    same( "$opt not stored by showing the form", null, fh_t_stored( $opt ) );
}
same( 'and the town is shown to no customer', '', FisHotel_Pickup::town() );

section( 'Saving' );
$fresh();
$GLOBALS['fh_t']['options']['fishotel_shipping_days'] = [ 'Tuesday', 'Wednesday', 'Thursday' ];
same( 'a save without pickup_settings_present (a page from before the update) leaves pickup alone', false, $A::save_from_post( [ 'shipping_days' => [ 'Tuesday' ] ] ) );
same( '... nothing stored', null, fh_t_stored( 'fishotel_pickup_enabled' ) );
$post = [
    'pickup_settings_present' => '1', 'pickup_enabled' => '1', 'pickup_days' => [ 'Monday', 'Friday', 'Funday' ],
    'pickup_town' => ' Maple Hollow, MN ', 'pickup_address' => "12 Example Lane\r\nMaple Hollow, MN 55000", 'pickup_hours' => '10 AM to 4 PM', 'pickup_notes' => 'Side door. <b>Ring</b>',
];
same( 'with the section: written', true, $A::save_from_post( $post ) );
same( 'switch on', '1', fh_t_stored( 'fishotel_pickup_enabled' ) );
same( 'days, junk dropped', [ 'Monday', 'Friday' ], fh_t_stored( 'fishotel_pickup_days' ) );
same( 'town trimmed', 'Maple Hollow, MN', fh_t_stored( 'fishotel_pickup_town' ) );
same( 'address keeps its lines', "12 Example Lane\nMaple Hollow, MN 55000", fh_t_stored( 'fishotel_pickup_address' ) );
same( 'hours', '10 AM to 4 PM', fh_t_stored( 'fishotel_pickup_hours' ) );
same( 'notes, no markup', 'Side door. Ring', fh_t_stored( 'fishotel_pickup_notes' ) );
same( 'the delivery days are untouched', [ 'Tuesday', 'Wednesday', 'Thursday' ], fh_t_stored( 'fishotel_shipping_days' ) );
$A::save_from_post( [ 'pickup_settings_present' => '1', 'pickup_days' => [], 'pickup_hours' => '' ] );
same( 'unticked: off (stored, so it stays off)', '0', fh_t_stored( 'fishotel_pickup_enabled' ) );
same( 'no day ticked: none', [], fh_t_stored( 'fishotel_pickup_days' ) );
same( 'hours emptied: empty (the staff e-mail then says "Agree a time")', '', FisHotel_Pickup::hours() );

section( 'The state line' );
fh_t_world();
check( 'Live', false !== strpos( $A::settings_html(), 'Live — offered at checkout in the five states.' ) );
fh_t_world( [ 'theme_ready' => false ] );
$h = $A::settings_html();
check( 'waiting for the theme', false !== strpos( $h, 'Waiting for theme 1.33.0' ) );
check( 'no red line with no open pickup', false === strpos( $h, 'rolled back' ) );
new WC_Order( 901, 'processing', [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-12-04' ] );
check( 'theme rolled back while pickups are open: in red', false !== strpos( $A::settings_html(), 'Put the theme back to 1.33.0; until then, check each new order from these customers' ) );

section( 'Review fixes: escaping and the "until ticked" line' );
fh_t_world( [ 'options' => [ 'fishotel_pickup_address' => "</textarea><script>x()</script>", 'fishotel_pickup_hours' => '"><script>y()</script>', 'fishotel_pickup_town' => '<b>Town</b>' ] ] );
$h = $A::settings_html();
check( 'the address is escaped in its box', false === strpos( $h, '<script>x()' ) );
check( 'the hours are escaped (field and help line)', false === strpos( $h, '<script>y()' ) );
check( 'switched on: no "Nothing changes for customers until this is ticked"', false === strpos( $h, 'until this is ticked and saved' ) );
fh_t_world( [ 'options' => [ 'fishotel_pickup_enabled' => '0' ] ] );
check( 'switched off: the line is there', false !== strpos( $A::settings_html(), 'until this is ticked and saved' ) );

finish();
