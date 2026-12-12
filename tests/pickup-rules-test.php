<?php
/**
 * Local pickup (10.39): the pickup days, fishotel_pickup_rules().
 *
 *   php tests/pickup-rules-test.php
 *
 * Today is Tuesday, December 1, 2026 (site zone). Delivery days Tuesday to
 * Thursday with 2 days of notice. CLI only: the plugin zip ships this folder.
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
fh_t_load( [ 'class-us-dates.php', 'class-delivery-rules.php', 'class-order-meta.php', 'class-holidays.php', 'class-pickup.php' ] );

$OK = FisHotel_Delivery_Rules::CODE_OK;

section( 'Pickup days: Monday to Friday unless the owner ticks more (the owner\'s answer)' );
fh_t_world( [ 'unset' => [ 'fishotel_pickup_days' ] ] );
$r = fishotel_pickup_rules( true );
same( 'the rules are the pickup kind', 'pickup', $r->settings()['kind'] );
same( 'never saved: Monday to Friday', [ 'monday', 'tuesday', 'wednesday', 'thursday', 'friday' ], $r->settings()['days'] );
same( 'a Friday is a pickup day (delivery never is here)', $OK, $r->why_not( '2026-12-04' )['code'] );
same( 'a Monday is a pickup day', $OK, $r->why_not( '2026-12-07' )['code'] );
$sat = $r->why_not( '2026-12-05' );
same( 'a Saturday is refused', FisHotel_Delivery_Rules::CODE_CLOSED_DAY, $sat['code'] );
same( '... with the pickup sentence', 'Pickups are not possible on Saturdays — pickup days are Monday, Tuesday, Wednesday, Thursday, and Friday.', $sat['message'] );
same( 'the delivery rules still refuse a Friday', FisHotel_Delivery_Rules::CODE_CLOSED_DAY, fishotel_delivery_rules( true )->why_not( '2026-12-04' )['code'] );
same( 'and say it the delivery way', 'We don\'t deliver on Fridays — delivery days are Tuesday, Wednesday, and Thursday.', fishotel_delivery_rules()->why_not( '2026-12-04' )['message'] );

fh_t_world( [ 'options' => [ 'fishotel_pickup_days' => [ 'Saturday', 'Sunday', 'Monday' ] ] ] );
$r = fishotel_pickup_rules( true );
same( 'the owner ticked Saturday: allowed', $OK, $r->why_not( '2026-12-05' )['code'] );
same( '... and Sunday', $OK, $r->why_not( '2026-12-06' )['code'] );
same( '... and an unticked Wednesday is refused', FisHotel_Delivery_Rules::CODE_CLOSED_DAY, $r->why_not( '2026-12-02' )['code'] );

section( 'Notice: shipping\'s number minus one, never less than one day' );
foreach ( [ 2 => '2026-12-02', 1 => '2026-12-02', 0 => '2026-12-02', 4 => '2026-12-04' ] as $min => $first ) {
    fh_t_world( [ 'options' => [ 'fishotel_shipping_min_advance' => $min ] ] );
    same( "shipping notice $min: the earliest pickup is $first", $first, fishotel_pickup_rules( true )->next_available() );
}
fh_t_world();
same( 'shipping notice 2: the earliest delivery is Thursday', '2026-12-03', fishotel_delivery_rules( true )->next_available() );
$today = fishotel_pickup_rules( true )->why_not( '2026-12-01' );
same( 'never the same day', FisHotel_Delivery_Rules::CODE_TOO_SOON, $today['code'] );
same( '... in the pickup words', 'Pickups need at least 1 day of notice — the earliest pickup day you can choose is Wednesday, December 2, 2026.', $today['message'] );
same( 'the notice number', 1, FisHotel_Pickup::notice_days() );

section( 'An order at 11:50 pm can choose tomorrow (no cut-off hour, as shipping)' );
fh_t_world( [ 'now' => '2026-12-01 23:50:00' ] );
same( 'tomorrow is offered', '2026-12-02', fishotel_pickup_rules( true )->next_available() );

section( 'Look-ahead, blocked dates, no daily cap' );
fh_t_world( [ 'options' => [ 'fishotel_shipping_max_ahead' => 10, 'fishotel_shipping_blacklist' => [ '2026-12-03' ], 'fishotel_shipping_max_per_day' => 1 ] ] );
$r     = fishotel_pickup_rules( true );
$dates = array_column( $r->allowed_dates(), 'date' );
same( 'the same look-ahead as shipping; the owner\'s blocked date is closed for pickups too', [ '2026-12-02', '2026-12-04', '2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11' ], $dates );
same( 'a blocked date says so', 'We are closed for pickups on Thursday, December 3, 2026.', $r->why_not( '2026-12-03' )['message'] );
same( 'beyond the look-ahead', FisHotel_Delivery_Rules::CODE_TOO_FAR, $r->why_not( '2026-12-14' )['code'] );
new WC_Order( 501, 'processing', [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-12-02' ] );
new WC_Order( 502, 'processing', [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-12-02' ] );
same( 'never "full": pickups have no cap', $OK, $r->why_not( '2026-12-02' )['code'] );
same( 'capacity reads unlimited', 0, $r->capacity_for( '2026-12-02' )['capacity'] );
FisHotel_Delivery_Rules::flush_booked_cache();
same( 'a pickup takes no delivery slot', 0, fishotel_delivery_rules( true )->booked_for( '2026-12-02' ) );
same( 'not a valid date', 'That is not a valid pickup date.', $r->why_not( 'soon' )['message'] );

section( 'The rules are rebuilt when an option changes' );
fh_t_world();
FisHotel_Pickup::register_hooks();
$a = fishotel_pickup_rules();
update_option( 'fishotel_pickup_days', [ 'Saturday' ] );
same( 'after saving the pickup days the new days apply', [ 'saturday' ], fishotel_pickup_rules()->settings()['days'] );
check( 'a new instance', $a !== fishotel_pickup_rules() );

finish();
