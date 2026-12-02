<?php
/**
 * Holidays (10.39): the days UPS does not work, closed by rule every year.
 *
 *   php tests/holidays-test.php
 *
 * The tables below were written out by hand from the 2026 list UPS publishes
 * (ups.com/holidays) and a wall calendar, and 2028 was worked out twice (by
 * hand from "January 1, 2028 is a Saturday, leap year", and by a second
 * program). The test never asks the code under test for a date it then
 * compares with itself.
 *
 * CLI only: the plugin zip ships this directory.
 */

if ( 'cli' !== PHP_SAPI ) {
    exit;
}
require __DIR__ . '/lib/pickup-stubs.php';
fh_t_load( [ 'class-us-dates.php', 'class-delivery-rules.php', 'class-order-meta.php', 'class-holidays.php', 'class-pickup.php' ] );

$H = 'FisHotel_Holidays';

/* ───────────────────────── the rule, year by year ───────────────────────── */
// key => [ 2026, 2027, 2028 ]
$table = [
    'new_years_day'          => [ '2026-01-01', '2027-01-01', '2028-01-01' ], // Thu, Fri, Sat
    'easter'                 => [ '2026-04-05', '2027-03-28', '2028-04-16' ], // Sundays
    'memorial_day'           => [ '2026-05-25', '2027-05-31', '2028-05-29' ], // last Monday of May
    'independence_day'       => [ '2026-07-04', '2027-07-04', '2028-07-04' ], // Sat, Sun, Tue
    'labor_day'              => [ '2026-09-07', '2027-09-06', '2028-09-04' ], // first Monday of September
    'thanksgiving'           => [ '2026-11-26', '2027-11-25', '2028-11-23' ], // fourth Thursday of November
    'day_after_thanksgiving' => [ '2026-11-27', '2027-11-26', '2028-11-24' ],
    'christmas_eve'          => [ '2026-12-24', '2027-12-24', '2028-12-24' ],
    'christmas_day'          => [ '2026-12-25', '2027-12-25', '2028-12-25' ], // Fri, Sat, Mon
    'new_years_eve'          => [ '2026-12-31', '2027-12-31', '2028-12-31' ],
];
section( 'Each holiday falls on the day the hand-written table says' );
same( 'the list of holidays is the table\'s', array_keys( $table ), array_keys( $H::definitions() ) );
foreach ( $table as $key => $dates ) {
    foreach ( [ 2026, 2027, 2028 ] as $i => $year ) {
        same( "$key $year", $dates[ $i ], $H::date_for( $key, $year ) );
    }
}
same( 'an unknown holiday has no date', '', $H::date_for( 'groundhog_day', 2026 ) );

section( 'A January 1, July 4 or December 25 on a Sunday is kept on the Monday as well; a Saturday one is not moved' );
same( 'July 4, 2027 is a Sunday: Monday July 5 too', '2027-07-05', $H::observed_for( 'independence_day', 2027 ) );
same( 'July 4, 2026 is a Saturday: no other day', '', $H::observed_for( 'independence_day', 2026 ) );
same( 'December 25, 2027 is a Saturday: no other day', '', $H::observed_for( 'christmas_day', 2027 ) );
same( 'January 1, 2028 is a Saturday: no other day', '', $H::observed_for( 'new_years_day', 2028 ) );
same( 'January 1, 2034 is a Sunday: Monday January 2', '2034-01-02', $H::observed_for( 'new_years_day', 2034 ) );
same( 'December 25, 2033 is a Sunday: Monday December 26', '2033-12-26', $H::observed_for( 'christmas_day', 2033 ) );
same( 'Easter is always a Sunday and is never moved', '', $H::observed_for( 'easter', 2027 ) );
same( 'Memorial Day is a Monday already', '', $H::observed_for( 'memorial_day', 2027 ) );
same( 'Christmas Eve on a Sunday (2028) is not moved', '', $H::observed_for( 'christmas_eve', 2028 ) );

/* ───────────────────────── what is closed by default ───────────────────────── */
$defaults = $H::defaults();
section( 'Defaults: the owner asked for the holidays off' );
same( 'the master tick box starts on', true, $defaults['enabled'] );
same( 'the day-after tick box starts on', true, $defaults['day_after'] );
same( 'the day after Thanksgiving is listed but open', false, $defaults['closed']['day_after_thanksgiving'] );
foreach ( array_keys( $table ) as $key ) {
    if ( 'day_after_thanksgiving' !== $key ) {
        same( "$key is closed by default", true, $defaults['closed'][ $key ] );
    }
}
same( 'nothing saved = the defaults', $defaults, $H::normalize( false ) );
same( 'junk saved = the defaults', $defaults, $H::normalize( 'yes' ) );
$some = $H::normalize( [ 'enabled' => '0', 'day_after' => 0, 'closed' => [ 'easter' => '0', 'day_after_thanksgiving' => '1' ] ] );
same( 'a saved master switch off is off', false, $some['enabled'] );
same( 'a saved untick is open', false, $some['closed']['easter'] );
same( 'a saved tick is closed', true, $some['closed']['day_after_thanksgiving'] );
same( 'a holiday the saved settings do not name keeps its default', true, $some['closed']['labor_day'] );

$closed_2026 = [ // the holiday itself: closed for delivery AND pickup
    '2026-01-01', '2026-04-05', '2026-05-25', '2026-07-04', '2026-09-07', '2026-11-26', '2026-12-24', '2026-12-25', '2026-12-31',
];
$after_2026 = [ // the day after a no-pickup day: closed for delivery ONLY
    '2026-01-02', '2026-05-26', '2026-07-05', '2026-09-08', '2026-11-27', '2026-12-26',
];
section( '2026, all defaults' );
$pickup   = $H::dates( $defaults, '2026-01-01', '2026-12-31', 'pickup' );
$delivery = $H::dates( $defaults, '2026-01-01', '2026-12-31', 'delivery' );
same( 'pickup: the nine holidays and nothing else', $closed_2026, $pickup );
$want = array_merge( $closed_2026, $after_2026 );
sort( $want );
same( 'delivery: the holidays and the day after each UPS no-pickup day', $want, $delivery );
check( 'Friday July 3, 2026 is open (a Saturday holiday is not moved to the Friday)', ! in_array( '2026-07-03', $delivery, true ) );
check( 'the day after Easter is open (UPS never collects on a Sunday anyway)', ! in_array( '2026-04-06', $delivery, true ) );
check( 'the day after Thanksgiving is open for a pickup', ! in_array( '2026-11-27', $pickup, true ) );
check( 'the day after Thanksgiving is closed for delivery (the box could not leave on Thursday)', in_array( '2026-11-27', $delivery, true ) );
check( 'December 26 is open for a pickup', ! in_array( '2026-12-26', $pickup, true ) );

section( '2027: July 4 on a Sunday' );
$pickup   = $H::dates( $defaults, '2027-01-01', '2027-12-31', 'pickup' );
$delivery = $H::dates( $defaults, '2027-01-01', '2027-12-31', 'delivery' );
same( 'pickup: the holidays, with Monday July 5', [ '2027-01-01', '2027-03-28', '2027-05-31', '2027-07-04', '2027-07-05', '2027-09-06', '2027-11-25', '2027-12-24', '2027-12-25', '2027-12-31' ], $pickup );
same( 'delivery: also January 2, June 1, July 6, September 7, November 26, December 26',
    [ '2027-01-01', '2027-01-02', '2027-03-28', '2027-05-31', '2027-06-01', '2027-07-04', '2027-07-05', '2027-07-06', '2027-09-06', '2027-09-07', '2027-11-25', '2027-11-26', '2027-12-24', '2027-12-25', '2027-12-26', '2027-12-31' ],
    $delivery );

section( '2028 (worked out twice)' );
$pickup   = $H::dates( $defaults, '2028-01-01', '2028-12-31', 'pickup' );
$delivery = $H::dates( $defaults, '2028-01-01', '2028-12-31', 'delivery' );
same( 'pickup', [ '2028-01-01', '2028-04-16', '2028-05-29', '2028-07-04', '2028-09-04', '2028-11-23', '2028-12-24', '2028-12-25', '2028-12-31' ], $pickup );
same( 'delivery',
    [ '2028-01-01', '2028-01-02', '2028-04-16', '2028-05-29', '2028-05-30', '2028-07-04', '2028-07-05', '2028-09-04', '2028-09-05', '2028-11-23', '2028-11-24', '2028-12-24', '2028-12-25', '2028-12-26', '2028-12-31' ],
    $delivery );
same( 'a window across New Year is in date order', [ '2028-12-31', '2029-01-01', '2029-01-02' ], $H::dates( $defaults, '2028-12-27', '2029-01-05', 'delivery' ) );

section( 'The reasons the settings page prints' );
$map = $H::closed_map( $defaults, '2026-01-01', '2027-12-31', 'delivery' );
same( 'the holiday by name', 'Christmas Day', $map['2026-12-25']['reason'] );
same( 'the day after, and why', 'the day after Labor Day: UPS does not collect on the holiday', $map['2026-09-08']['reason'] );
same( 'the Monday a Sunday holiday is kept on', 'Independence Day (kept on the Monday: UPS is closed)', $map['2027-07-05']['reason'] );
same( 'the day after that Monday', 'the day after Independence Day: UPS does not collect on the holiday', $map['2027-07-06']['reason'] );
same( 'a day-after date says it closes delivery only', 'delivery', $map['2026-09-08']['closes'] );
same( 'a holiday closes both', 'both', $map['2026-12-25']['closes'] );
same( 'Christmas Eve is a holiday in its own right, not "the day after"', 'Christmas Eve', $map['2026-12-24']['reason'] );

section( 'Plain words: "pickup" on the Delivery page means the customer collecting, never UPS' );
$sh = $H::settings_html();
check( 'the eves: "no regular UPS collection"', false !== strpos( $sh, 'December 24 — UPS limited service, no regular UPS collection' ) && false === strpos( $sh, 'no normal pickup' ) );
check( 'the day-after tick box: "a day UPS does not collect"', false !== strpos( $sh, 'Also close delivery the day after a day UPS does not collect (the box could not leave)' ) && false === strpos( $sh, 'no-pickup day' ) );

section( 'An unticked holiday is open; so is the day after it' );
$open_labor = $defaults;
$open_labor['closed']['labor_day'] = false;
$d = $H::dates( $open_labor, '2026-09-01', '2026-09-30', 'delivery' );
same( 'Labor Day unticked: nothing closed in September', [], $d );
$tg = $defaults;
$tg['closed']['day_after_thanksgiving'] = true;
same( 'the day after Thanksgiving ticked: closed for pickups too', [ '2026-11-26', '2026-11-27' ], $H::dates( $tg, '2026-11-20', '2026-11-30', 'pickup' ) );
same( '... and the Saturday after it stays open (UPS works that Friday)', [ '2026-11-26', '2026-11-27' ], $H::dates( $tg, '2026-11-20', '2026-11-30', 'delivery' ) );

section( 'The day-after tick box off: holidays only, for both' );
$no_after = $defaults;
$no_after['day_after'] = false;
same( 'delivery = pickup', $H::dates( $no_after, '2026-01-01', '2026-12-31', 'pickup' ), $H::dates( $no_after, '2026-01-01', '2026-12-31', 'delivery' ) );
same( 'the nine holidays', $closed_2026, $H::dates( $no_after, '2026-01-01', '2026-12-31', 'delivery' ) );

section( 'The master switch off closes nothing' );
$off = $defaults;
$off['enabled'] = false;
same( 'delivery', [], $H::dates( $off, '2026-01-01', '2028-12-31', 'delivery' ) );
same( 'pickup', [], $H::dates( $off, '2026-01-01', '2028-12-31', 'pickup' ) );

section( 'The next date each holiday falls on' );
same( 'Christmas Day seen from December 1, 2026', '2026-12-25', $H::next_date( 'christmas_day', '2026-12-01' ) );
same( 'Christmas Day seen from December 26, 2026', '2027-12-25', $H::next_date( 'christmas_day', '2026-12-26' ) );
same( 'on the day itself it is today', '2026-12-25', $H::next_date( 'christmas_day', '2026-12-25' ) );
same( 'Memorial Day seen from December 2026', '2027-05-31', $H::next_date( 'memorial_day', '2026-12-01' ) );

section( 'A date blocked by hand and a holiday is closed once' );
same( 'merged, in order, no doubles', [ '2026-12-05', '2026-12-24', '2026-12-25' ], $H::merge( [ '2026-12-25', '2026-12-05' ], [ '2026-12-24', '2026-12-25' ] ) );
same( 'junk in the stored list is dropped', [ '2026-12-25' ], $H::merge( [ 'soon', '2026-13-45' ], [ '2026-12-25' ] ) );

/* ───────────────────────── every reader of the blocked list agrees ───────────────────────── */
$H::register_hooks();
$tue = new DateTimeImmutable( '2026-12-01 09:00:00', wp_timezone() ); // "today" for the WordPress ends
$set = function ( array $options ) use ( $tue ) {
    fh_t_reset();
    $GLOBALS['fh_t']['now']     = $tue;
    $GLOBALS['fh_t']['options'] = $options;
    FisHotel_Delivery_Rules::set_clock( function () use ( $tue ) { return $tue; } );
};
// The theme's reader, word for word what inc/customer/shipping-days-helper.php does with the option.
$theme_blocked = function () {
    $blocked = get_option( 'fishotel_shipping_blacklist', [] );
    return is_array( $blocked ) ? array_values( $blocked ) : [];
};

section( 'The blocked-dates option, as every reader gets it (today is Tuesday, December 1, 2026)' );
$set( [ 'fishotel_shipping_max_ahead' => 45 ] );
$got = $theme_blocked();
check( 'never saved: the theme\'s reader sees Christmas Day', in_array( '2026-12-25', $got, true ) );
check( '... and December 26 (the box could not leave)', in_array( '2026-12-26', $got, true ) );
check( '... and January 2', in_array( '2027-01-02', $got, true ) );
same( 'what is stored is untouched (nothing)', null, fh_t_stored( 'fishotel_shipping_blacklist' ) );

$set( [ 'fishotel_shipping_max_ahead' => 45, 'fishotel_shipping_blacklist' => [ '2026-12-25', '2026-12-10' ] ] );
$got = $theme_blocked();
same( 'the owner\'s own dates are kept, Christmas once', [ '2026-12-10', '2026-12-24', '2026-12-25', '2026-12-26', '2026-12-31', '2027-01-01', '2027-01-02' ], array_values( array_filter( $got, function ( $d ) { return $d >= '2026-12-01' && $d <= '2027-01-15'; } ) ) );
same( 'the owner\'s own list, read for the settings page, has no holiday in it', [ '2026-12-25', '2026-12-10' ], $H::blocked_raw() );
same( 'the stored list is still the owner\'s', [ '2026-12-25', '2026-12-10' ], fh_t_stored( 'fishotel_shipping_blacklist' ) );

section( 'Batch\'s checkout list, the theme\'s list and the pickup list refuse the same holiday' );
$set( [
    'fishotel_shipping_days'        => [ 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday' ],
    'fishotel_shipping_min_advance' => 2,
    'fishotel_shipping_max_ahead'   => 45,
    'fishotel_shipping_max_per_day' => 0,
] );
$delivery_rules = fishotel_delivery_rules( true );
$pickup_rules   = fishotel_pickup_rules( true );
same( 'checkout: Christmas Day is refused as a blocked date', FisHotel_Delivery_Rules::CODE_BLACKLISTED, $delivery_rules->why_not( '2026-12-25', $tue )['code'] );
same( 'pickup: Christmas Day is refused as a blocked date', FisHotel_Delivery_Rules::CODE_BLACKLISTED, $pickup_rules->why_not( '2026-12-25', $tue )['code'] );
check( 'theme: Christmas Day is in its blocked list', in_array( '2026-12-25', $theme_blocked(), true ) );
same( 'checkout: Saturday December 26 is refused (the day after)', FisHotel_Delivery_Rules::CODE_BLACKLISTED, $delivery_rules->why_not( '2026-12-26', $tue )['code'] );
same( 'checkout: Wednesday December 23 is open', FisHotel_Delivery_Rules::CODE_OK, $delivery_rules->why_not( '2026-12-23', $tue )['code'] );
same( 'pickup: Monday December 28 is open', FisHotel_Delivery_Rules::CODE_OK, $pickup_rules->why_not( '2026-12-28', $tue )['code'] );
$offered = array_column( $delivery_rules->allowed_dates( $tue ), 'date' );
same( 'checkout offers none of the closed days', [], array_values( array_intersect( $offered, [ '2026-12-24', '2026-12-25', '2026-12-26', '2026-12-31', '2027-01-01', '2027-01-02' ] ) ) );
$pickups = array_column( $pickup_rules->allowed_dates( $tue ), 'date' );
same( 'the pickup list offers no holiday', [], array_values( array_intersect( $pickups, [ '2026-12-24', '2026-12-25', '2026-12-31', '2027-01-01' ] ) ) );

section( 'The day after closes delivery only: the shop is open, a pickup is possible' );
$set( [
    'fishotel_shipping_days'        => [ 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday' ],
    'fishotel_shipping_max_ahead'   => 45,
    'fishotel_shipping_max_per_day' => 0,
    'fishotel_pickup_days'          => [ 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday' ],
] );
same( 'delivery on Saturday December 26: refused', FisHotel_Delivery_Rules::CODE_BLACKLISTED, fishotel_delivery_rules( true )->why_not( '2026-12-26', $tue )['code'] );
same( 'pickup on Saturday December 26: open', FisHotel_Delivery_Rules::CODE_OK, fishotel_pickup_rules( true )->why_not( '2026-12-26', $tue )['code'] );

section( 'The master switch off: exactly the owner\'s own list, for every reader' );
$set( [
    'fishotel_shipping_days'      => [ 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday' ],
    'fishotel_shipping_max_ahead' => 45,
    'fishotel_shipping_blacklist' => [ '2026-12-10' ],
    'fishotel_holidays'           => [ 'enabled' => '0' ],
] );
same( 'the theme\'s reader', [ '2026-12-10' ], $theme_blocked() );
same( 'checkout: Christmas Day (a Friday) is open again', FisHotel_Delivery_Rules::CODE_OK, fishotel_delivery_rules( true )->why_not( '2026-12-25', $tue )['code'] );
same( 'pickup: Christmas Day is open again', FisHotel_Delivery_Rules::CODE_OK, fishotel_pickup_rules( true )->why_not( '2026-12-25', $tue )['code'] );
same( 'never saved and switched off: the reader\'s own default comes back', [], ( function () { unset( $GLOBALS['fh_t']['options']['fishotel_shipping_blacklist'] ); return get_option( 'fishotel_shipping_blacklist', [] ); } )() );

section( 'Which dates disappear from the checkout with the switch on (Tuesday to Thursday shop, 45 days)' );
$base = [ 'fishotel_shipping_days' => [ 'Tuesday', 'Wednesday', 'Thursday' ], 'fishotel_shipping_min_advance' => 2, 'fishotel_shipping_max_ahead' => 45, 'fishotel_shipping_max_per_day' => 0 ];
$set( $base + [ 'fishotel_holidays' => [ 'enabled' => '0' ] ] );
$before = array_column( fishotel_delivery_rules( true )->allowed_dates( $tue ), 'date' );
$set( $base );
$after = array_column( fishotel_delivery_rules( true )->allowed_dates( $tue ), 'date' );
same( 'gone: Christmas Eve and New Year\'s Eve (both Thursdays); nothing else', [ '2026-12-24', '2026-12-31' ], array_values( array_diff( $before, $after ) ) );
same( 'nothing is added', [], array_values( array_diff( $after, $before ) ) );

/* ───────────────────────── the settings form ───────────────────────── */
section( 'Saving the Holidays part of the Delivery page' );
same( 'a form from before the update (no holidays_present) changes nothing', null, $H::from_post( [ 'shipping_days' => [ 'Monday' ] ] ) );
$posted = $H::from_post( [ 'holidays_present' => '1', 'holidays_enabled' => '1', 'holidays_closed' => [ 'christmas_day', 'day_after_thanksgiving', 'nonsense' ] ] );
same( 'master on', true, $posted['enabled'] );
same( 'a ticked holiday is closed', true, $posted['closed']['christmas_day'] );
same( 'an unticked holiday is open', false, $posted['closed']['labor_day'] );
same( 'the day after Thanksgiving can be closed', true, $posted['closed']['day_after_thanksgiving'] );
check( 'a made-up holiday is not stored', ! array_key_exists( 'nonsense', $posted['closed'] ) );
same( 'the day-after box unticked', false, $posted['day_after'] );
$off_post = $H::from_post( [ 'holidays_present' => '1' ] );
same( 'everything unticked: master off', false, $off_post['enabled'] );

$set( [ 'fishotel_shipping_days' => [ 'Tuesday' ], 'fishotel_shipping_blacklist' => [ '2026-12-10' ] ] );
same( 'save without the Holidays part: nothing written', false, $H::save_from_post( [ 'shipping_days' => [ 'Tuesday' ] ] ) );
same( '... the option is still absent', null, fh_t_stored( 'fishotel_holidays' ) );
same( 'save with it: written', true, $H::save_from_post( [ 'holidays_present' => '1', 'holidays_enabled' => '1', 'holidays_closed' => [ 'christmas_day' ], 'holidays_day_after' => '1' ] ) );
same( '... delivery days untouched', [ 'Tuesday' ], fh_t_stored( 'fishotel_shipping_days' ) );
same( '... the owner\'s blocked list untouched', [ '2026-12-10' ], fh_t_stored( 'fishotel_shipping_blacklist' ) );
$H::save_blocked_raw( [ '2026-12-10', '2026-12-11' ] );
same( 'saving the blocked list stores the owner\'s dates only, never a holiday', [ '2026-12-10', '2026-12-11' ], fh_t_stored( 'fishotel_shipping_blacklist' ) );
check( 'after the save the rules are rebuilt: only Christmas Day is closed now', FisHotel_Delivery_Rules::CODE_OK === fishotel_delivery_rules()->why_not( '2026-12-24', $tue, false )['code'] || FisHotel_Delivery_Rules::CODE_CLOSED_DAY === fishotel_delivery_rules()->why_not( '2026-12-24', $tue, false )['code'] );

section( 'The read-only list on the settings page' );
$set( [ 'fishotel_shipping_max_ahead' => 40, 'fishotel_shipping_blacklist' => [ '2026-12-25', '2026-12-12', '2025-01-01' ] ] );
$rows = $H::window_rows( $H::settings(), $H::blocked_raw(), '2026-12-01', 40 );
$by   = [];
foreach ( $rows as $r ) {
    $by[ $r['date'] ] = $r;
}
same( 'every closed date in the window, in order', [ '2026-12-12', '2026-12-24', '2026-12-25', '2026-12-26', '2026-12-31', '2027-01-01', '2027-01-02' ], array_keys( $by ) );
same( 'a holiday line', 'Fri Dec 25 — Christmas Day (also your blocked date)', $by['2026-12-25']['text'] );
same( 'the owner\'s own date', 'Sat Dec 12 — your blocked date', $by['2026-12-12']['text'] );
same( 'a day-after line', 'Sat Dec 26 — the day after Christmas Day: UPS does not collect on the holiday', $by['2026-12-26']['text'] );
same( 'a day-after line closes delivery only', 'delivery', $by['2026-12-26']['closes'] );
same( 'a blocked date closes both', 'both', $by['2026-12-12']['closes'] );

// "Next 30 days" table (integration walk): a holiday row names the holiday instead of "blocked date".
same( 'Next 30 days: a holiday is named', 'Christmas Eve', $H::table_reason( $H::settings(), $H::blocked_raw(), '2026-12-24' ) );
same( 'Next 30 days: a day-after is named', 'the day after Christmas Day: UPS does not collect on the holiday', $H::table_reason( $H::settings(), $H::blocked_raw(), '2026-12-26' ) );
same( 'Next 30 days: the owner\'s own date keeps "blocked date"', '', $H::table_reason( $H::settings(), $H::blocked_raw(), '2026-12-12' ) );
same( 'Next 30 days: a date both blocked by hand and a holiday keeps "blocked date"', '', $H::table_reason( $H::settings(), $H::blocked_raw(), '2026-12-25' ) );
same( 'Next 30 days: an ordinary day has no reason', '', $H::table_reason( $H::settings(), $H::blocked_raw(), '2026-12-15' ) );
same( 'Next 30 days: master switch off, no holiday reason', '', $H::table_reason( array_merge( $H::settings(), [ 'enabled' => false ] ), $H::blocked_raw(), '2026-12-24' ) );

section( 'Orders already placed for a closed day are listed, not touched' );
$set( [ 'fishotel_shipping_max_ahead' => 40 ] );
$o1 = new WC_Order( 7001, 'processing', [ '_fishotel_shipping_date' => '2026-12-24' ] );
$o2 = new WC_Order( 7002, 'processing', [ '_fishotel_shipping_date' => '2026-12-23' ] );
$o3 = new WC_Order( 7003, 'on-hold', [ '_fishotel_shipping_date' => '2026-12-26' ] );
$o4 = new WC_Order( 7004, 'processing', [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-12-26' ] );
$o5 = new WC_Order( 7005, 'processing', [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-12-25' ] );
$o6 = new WC_Order( 7006, 'completed', [ '_fishotel_shipping_date' => '2026-12-24' ] );
$listed = $H::orders_on_closed_days( '2026-12-01', 40 );
same( 'the delivery on Christmas Eve, the delivery on the 26th and the pickup on Christmas Day', [ 7001, 7003, 7005 ], array_column( $listed, 'id' ) );
same( 'a pickup the day after a holiday is fine (the shop is open)', false, in_array( 7004, array_column( $listed, 'id' ), true ) );
same( 'the line says what and when', 'Order #7001 — delivery on Thu Dec 24 (Christmas Eve)', $listed[0]['text'] );
same( 'no order was written', 0, $o1->saves + $o3->saves + $o5->saves );
same( 'no order note was added', [], array_merge( $o1->notes, $o3->notes, $o5->notes ) );

finish();
