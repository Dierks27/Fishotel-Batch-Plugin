<?php
/**
 * The delivery day on the "pay for order" page (10.40.1) — the plugin's
 * real hooks run on a stand-in pay page.
 *
 *   php tests/pay-page-day-test.php
 *
 * An order that was placed but not paid keeps the delivery day picked at
 * the checkout. When it is paid later through its pay page (My Account →
 * the order → Pay), that day may have passed, or the shop may no longer
 * deliver on it. Then the customer picks a new allowed day on the pay page
 * before paying; that day is saved on the order, so it is the day the
 * confirmation e-mail names. An order whose day is still good, an order
 * with no delivery day, a local pickup and an order that is already paid
 * are left exactly as they were.
 *
 * The page is worked through its hooks: woocommerce_pay_order_before_payment
 * (what is printed above the payment methods) and woocommerce_before_pay_action
 * (run when "Pay for order" is pressed; an error notice stops the payment).
 *
 * CLI only. Every name, address, day and order number is invented.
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
$root = dirname( __DIR__ );
fh_t_load( [ 'class-us-dates.php', 'class-delivery-rules.php', 'class-order-meta.php', 'class-holidays.php', 'class-pickup.php', 'class-woocommerce.php' ] );
if ( file_exists( $root . '/includes/class-pay-day.php' ) ) {
    fh_t_load( [ 'class-pay-day.php' ] );
}
class FH_T_Host {
    use FisHotel_WooCommerce;
}
$host = new FH_T_Host();

/** The theme (1.34.1): the day a customer's open orders to this order's address will keep once it has joined them. */
if ( getenv( 'FH_T_OLDER_THEME' ) ) {
    /** A theme from before 1.34.1: the class is there, the answer is not. */
    class FisHotel_Fulfillment {
        public static $day   = '';
        public static $asked = [];
        public static $fails = false;
    }
} else {
    class FisHotel_Fulfillment {
        public static $day   = '';
        public static $asked = [];
        public static $fails = false;
        public static function day_for_next_order( $order ) {
            self::$asked[] = $order->get_id();
            if ( self::$fails ) {
                throw new RuntimeException( 'the theme failed' );
            }
            return self::$day;
        }
    }
}

const SENTENCE_PASSED = 'The delivery day on this order, Tuesday, November 24, 2026, has passed. Please pick a new one.';

/**
 * The pay page on Tuesday, December 1, 2026: delivery days Tuesday to
 * Thursday, two days of notice, so the first day on offer is Thursday,
 * December 3. Nobody is logged in unless $user says so.
 */
function pay_page_world( array $options = [], $user = 0 ) {
    fh_t_world( [ 'options' => $options + [ 'fishotel_pickup_enabled' => '0' ] ] );
    $GLOBALS['fh_t']['hooks']    = [];
    add_filter( 'fishotel_fish_notice_hours', function () { return 0; } ); // see the top of this file
    $GLOBALS['fh_t']['user']     = (int) $user;
    FisHotel_Fulfillment::$day   = '';
    FisHotel_Fulfillment::$asked = [];
    FisHotel_Fulfillment::$fails = false;
    FisHotel_Delivery_Rules::register_hooks();
    if ( class_exists( 'FisHotel_Pay_Day' ) ) {
        FisHotel_Pay_Day::register();
    }
}
/** An unpaid order with one fish, placed at the checkout. */
function unpaid_order( $id, $day, $customer = 0, $status = 'pending' ) {
    $o              = new WC_Order( $id, $status, '' === $day ? [] : [ '_fishotel_shipping_date' => $day ] );
    $o->customer_id = (int) $customer;
    $o->items       = [ new FH_T_Item( 1, 'Test Clownfish', 1, 10 ) ];
    return $o;
}
/** What the pay page prints above the payment methods for this order. */
function pay_block( $order ) {
    $GLOBALS['wp'] = (object) [ 'query_vars' => [ 'order-pay' => $order->get_id() ] ];
    ob_start();
    do_action( 'woocommerce_pay_order_before_payment' );
    do_action( 'woocommerce_pay_order_before_submit' );
    return (string) ob_get_clean();
}
/** "Pay for order" is pressed. Returns the error notices; the payment only goes ahead when there are none. */
function press_pay( $order, array $post = [] ) {
    $GLOBALS['fh_t']['notices'] = [];
    $_POST                      = $post + [ 'woocommerce_pay' => '1', 'payment_method' => 'test_pay' ];
    do_action( 'woocommerce_before_pay_action', $order );
    $errors = [];
    foreach ( $GLOBALS['fh_t']['notices'] as $n ) {
        if ( 'error' === $n[0] ) {
            $errors[] = $n[1];
        }
    }
    return $errors;
}
function day_of( $order ) { return (string) $order->get_meta( '_fishotel_shipping_date' ); }
function has( $text, $needle ) { return false !== strpos( (string) $text, $needle ); }
function option_days( $html ) {
    preg_match_all( '/<option value="(\d{4}-\d{2}-\d{2})"/', (string) $html, $m );
    return $m[1];
}

if ( getenv( 'FH_T_OLDER_THEME' ) ) {
    section( 'Beside a theme from before 1.34.1 (it cannot say which day the other open orders keep)' );
    pay_page_world( [], 41 );
    FisHotel_Fulfillment::$day = '2026-12-10';
    $o    = unpaid_order( 7340, '2026-11-24', 41 );
    $html = pay_block( $o );
    check( 'the pay page still works: the customer picks a day', has( $html, SENTENCE_PASSED ) && has( $html, '<select' ), $html );
    same( 'paying with a picked day goes ahead', [ [], '2026-12-03' ], [ press_pay( $o, [ 'fishotel_pay_day' => '2026-12-03' ] ), day_of( $o ) ] );
    finish();
}

section( 'An unpaid order whose delivery day (Tuesday, November 24) has passed' );
pay_page_world();
$o    = unpaid_order( 7301, '2026-11-24' );
$html = pay_block( $o );
check( 'the pay page says the day has passed and asks for a new one, in these words', has( $html, SENTENCE_PASSED ), $html );
check( 'it carries a list of days to pick from', has( $html, '<select name="fishotel_pay_day"' ), $html );
$days = option_days( $html );
same( 'the first day offered is the first one the checkout would offer today (Thursday, December 3)', '2026-12-03', $days[0] ?? '' );
check( 'the passed day is not offered again', ! in_array( '2026-11-24', $days, true ) );
check( 'a day inside the two days of notice is not offered', ! in_array( '2026-12-02', $days, true ) );
check( 'a Friday is not offered', ! in_array( '2026-12-04', $days, true ) );
check( 'the days are shown in words', has( $html, 'Thursday, December 3, 2026' ), $html );
same( 'the block is printed once, although two places on the page could carry it', 1, substr_count( $html, 'name="fishotel_pay_day"' ) );

$errors = press_pay( $o );
same( 'pressing Pay without a new day does not pay: one sentence says what to do', [ 'Please pick a new delivery day before you pay.' ], $errors );
same( 'and the order is unchanged', '2026-11-24', day_of( $o ) );
same( 'and nothing is written on it', [], $o->notes );

foreach ( [ '2026-12-04' => 'a Friday', '2026-11-25' => 'a day that has passed', '2026-12-02' => 'a day inside the notice', 'next week' => 'something that is not a day', '2027-03-02' => 'a day too far ahead' ] as $posted => $what ) {
    $o      = unpaid_order( 7301, '2026-11-24' );
    $errors = press_pay( $o, [ 'fishotel_pay_day' => $posted ] );
    check( "pressing Pay with {$what} does not pay", 1 === count( $errors ) && has( $errors[0], 'Please pick another day.' ), $errors );
    same( "… and the order keeps what it had ({$what})", '2026-11-24', day_of( $o ) );
}

$o      = unpaid_order( 7301, '2026-11-24' );
$errors = press_pay( $o, [ 'fishotel_pay_day' => '2026-12-03' ] );
same( 'pressing Pay with an allowed day goes ahead', [], $errors );
same( 'the new day is saved on the order (the confirmation e-mail reads it from there)', '2026-12-03', day_of( $o ) );
check( 'the order was saved', $o->saves > 0 );
check( 'one note says which day the customer picked and which it replaces', 1 === count( $o->notes ) && has( $o->notes[0], '12-03-26' ) && has( $o->notes[0], '11-24-26' ) && has( $o->notes[0], 'pay page' ), $o->notes );
same( 'that note is for staff only', [ false ], $o->note_to_customer );
same( 'with the new day in place the page asks for nothing more', '', pay_block( $o ) );
same( 'and a second press pays without a day being sent', [], press_pay( $o ) );

section( 'A failed order is asked the same way' );
pay_page_world();
$o = unpaid_order( 7302, '2026-11-24', 0, 'failed' );
check( 'the sentence is printed', has( pay_block( $o ), SENTENCE_PASSED ) );
same( 'paying without a day is refused', 1, count( press_pay( $o ) ) );

section( 'An unpaid order whose day is still good is untouched' );
foreach ( [ '2026-12-03' => 'the first day on offer', '2026-12-10' => 'a day next week', '2027-03-02' => 'a day further ahead than the shop books (staff sort that out, as before)' ] as $day => $what ) {
    pay_page_world();
    $o = unpaid_order( 7303, $day );
    same( "nothing is printed ({$what})", '', pay_block( $o ) );
    same( "paying goes ahead ({$what})", [], press_pay( $o, [ 'fishotel_pay_day' => '2026-12-17' ] ) );
    same( "the day stays, even when a day is sent by hand ({$what})", $day, day_of( $o ) );
    same( "nothing is written on the order ({$what})", [ [], 0 ], [ $o->notes, $o->saves ] );
}

section( 'An order that needs no delivery day is untouched' );
pay_page_world();
$o        = unpaid_order( 7304, '' );
$o->items = [ new FH_T_Item( 1, 'Test Fish Food', 1, 20 ) ];
same( 'dry goods, no day: nothing is printed', '', pay_block( $o ) );
same( 'dry goods, no day: paying goes ahead', [], press_pay( $o ) );
same( 'dry goods, no day: still no day', [ '', [], 0 ], [ day_of( $o ), $o->notes, $o->saves ] );
$o = unpaid_order( 7305, '' );
same( 'an order with no saved day at all is not asked here (staff are told when it is paid, as before)', [ '', [] ], [ pay_block( $o ), press_pay( $o ) ] );

section( 'An order that is already paid is untouched, whatever its day' );
pay_page_world();
foreach ( [ 'processing', 'on-hold', 'completed', 'cancelled' ] as $status ) {
    $o = unpaid_order( 7306, '2026-11-24', 0, $status );
    same( "{$status}: nothing printed, nothing refused, nothing changed", [ '', [], '2026-11-24', [] ], [ pay_block( $o ), press_pay( $o, [ 'fishotel_pay_day' => '2026-12-03' ] ), day_of( $o ), $o->notes ] );
}

section( 'A local pickup is untouched (its own late-payment note stays as it was)' );
pay_page_world( [ 'fishotel_pickup_enabled' => '1' ] );
$o = new WC_Order( 7307, 'pending', [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-11-24' ] );
same( 'nothing printed, nothing refused', [ '', [] ], [ pay_block( $o ), press_pay( $o ) ] );
same( 'the pickup day stays', '2026-11-24', (string) $o->get_meta( '_fishotel_pickup_date' ) );
$o = new WC_Order( 7307, 'pending', [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-11-24', '_fishotel_shipping_date' => '2026-11-24' ] );
same( 'even a pickup that still carries an old delivery day is not asked for a delivery day', [ '', [], '2026-11-24' ], [ pay_block( $o ), press_pay( $o, [ 'fishotel_pay_day' => '2026-12-03' ] ), day_of( $o ) ] );

section( 'The day has not passed, but the shop no longer delivers on it' );
$gone = 'The delivery day on this order, %s, is no longer available. Please pick a new one.';
pay_page_world();
$o    = unpaid_order( 7308, '2026-12-02' );
$html = pay_block( $o );
check( 'a day inside the two days of notice: the page says it is no longer available', has( $html, sprintf( $gone, 'Wednesday, December 2, 2026' ) ), $html );
check( '… and never says it has passed', ! has( $html, 'has passed' ) );
same( '… and paying without a new day is refused', [ 'Please pick a new delivery day before you pay.' ], press_pay( $o ) );
same( '… a new day goes ahead', [], press_pay( $o, [ 'fishotel_pay_day' => '2026-12-03' ] ) );
check( '… and the staff note says the old day was too soon, not that the shop no longer delivers on it', 1 === count( $o->notes ) && has( $o->notes[0], '12-02-26, was too soon to ship on' ) && ! has( $o->notes[0], 'no longer a day we deliver on' ), $o->notes );
pay_page_world( [ 'fishotel_shipping_blacklist' => [ '2026-12-03' ] ] );
$o    = unpaid_order( 7308, '2026-12-03' );
$html = pay_block( $o );
check( 'a day the owner has since blocked', has( $html, sprintf( $gone, 'Thursday, December 3, 2026' ) ), $html );
check( '… is not in the list', ! in_array( '2026-12-03', option_days( $html ), true ) );
press_pay( $o, [ 'fishotel_pay_day' => '2026-12-08' ] );
check( '… and once a new day is picked, the staff note says the old one is no longer a day we deliver on', 1 === count( $o->notes ) && has( $o->notes[0], 'no longer a day we deliver on' ), $o->notes );
pay_page_world( [ 'fishotel_shipping_days' => [ 'Tuesday', 'Wednesday' ] ] );
$o = unpaid_order( 7308, '2026-12-10' );
check( 'a weekday the shop no longer delivers on', has( pay_block( $o ), sprintf( $gone, 'Thursday, December 10, 2026' ) ) );
pay_page_world( [ 'fishotel_shipping_max_per_day' => 1 ] );
new WC_Order( 7390, 'processing', [ '_fishotel_shipping_date' => '2026-12-10' ] );
FisHotel_Delivery_Rules::flush_booked_cache();
$o = unpaid_order( 7308, '2026-12-10' );
check( 'a day that filled up while the order waited (an unpaid order holds no place)', has( pay_block( $o ), sprintf( $gone, 'Thursday, December 10, 2026' ) ) );
$days = option_days( pay_block( $o ) );
check( '… the full day is not in the list, the days around it are', ! in_array( '2026-12-10', $days, true ) && in_array( '2026-12-09', $days, true ) && in_array( '2026-12-15', $days, true ), $days );
$errors = press_pay( $o, [ 'fishotel_pay_day' => '2026-12-10' ] );
same( '… sending the full day by hand is refused', [ 'Thursday, December 10, 2026 is fully booked. Please pick another day.' ], $errors );
same( '… a new day is taken', [ [], '2026-12-08' ], [ press_pay( $o, [ 'fishotel_pay_day' => '2026-12-08' ] ), day_of( $o ) ] );
pay_page_world();
$o = unpaid_order( 7308, 'soon' );
$html = pay_block( $o );
check( 'a saved day that cannot be read: the page asks for a day and does not print the unreadable text', has( $html, 'Please pick a delivery day for this order.' ) && ! has( $html, 'soon' ), $html );

section( 'A day staff typed on the order screen' );
pay_page_world();
$o = unpaid_order( 7309, '2026-12-10' );
$_POST = [ 'fishotel_shipping_date_nonce' => 'ok', 'fishotel_shipping_date_admin' => '2026-12-04' ];
$host->fishotel_shipping_date_admin_save( 7309, $o );
same( 'staff set a Friday by hand: it is saved, as before', '2026-12-04', day_of( $o ) );
same( 'the pay page leaves a day staff chose alone while it has not passed', [ '', [] ], [ pay_block( $o ), press_pay( $o ) ] );
same( '… and the Friday stays', '2026-12-04', day_of( $o ) );
pay_page_world( [], 0 );
$o = unpaid_order( 7309, '2026-11-25' );
$o->update_meta_data( '_fishotel_shipping_date_staff', '2026-11-25' );
check( 'once a day staff chose has passed, the customer is asked like anyone else', has( pay_block( $o ), 'The delivery day on this order, Wednesday, November 25, 2026, has passed. Please pick a new one.' ) );
pay_page_world();
$o = unpaid_order( 7309, '2026-12-02' );
$o->update_meta_data( '_fishotel_shipping_date_staff', '2026-12-04' );
check( 'a day staff chose earlier does not cover a different day saved since', has( pay_block( $o ), 'is no longer available' ) );
pay_page_world();
$o = unpaid_order( 7309, '2026-12-04' );
$_POST = [ 'fishotel_shipping_date_nonce' => 'ok', 'fishotel_shipping_date_admin' => '' ];
$o->update_meta_data( '_fishotel_shipping_date_staff', '2026-12-04' );
$host->fishotel_shipping_date_admin_save( 7309, $o );
same( 'staff emptied the day: the mark goes with it', [ '', '' ], [ day_of( $o ), (string) $o->get_meta( '_fishotel_shipping_date_staff' ) ] );

section( 'No delivery day is open at all' );
pay_page_world( [ 'fishotel_shipping_days' => [] ] );
$o    = unpaid_order( 7310, '2026-11-24' );
$html = pay_block( $o );
check( 'the page says so and says what to do', has( $html, 'No delivery days are open right now. Please contact us before you pay.' ), $html );
check( '… with no empty list', ! has( $html, '<select' ) );
same( '… and paying is refused with the same sentence', [ 'No delivery days are open right now. Please contact us before you pay.' ], press_pay( $o, [ 'fishotel_pay_day' => '2026-12-03' ] ) );

section( 'The customer is logged in and has another open order going to the same address (theme 1.34.1)' );
pay_page_world( [], 41 );
FisHotel_Fulfillment::$day = '2026-12-10';
$o    = unpaid_order( 7311, '2026-11-24', 41 );
$html = pay_block( $o );
check( 'the page says which day this order will arrive, and asks for nothing', has( $html, 'The delivery day on this order, Tuesday, November 24, 2026, has passed. This order will arrive on Thursday, December 10, 2026, the same day as your other open order.' ) && ! has( $html, '<select' ), $html );
same( 'paying goes ahead without a day being picked', [], press_pay( $o ) );
same( 'the order carries the day of the other open order (so the box and the e-mail agree)', '2026-12-10', day_of( $o ) );
check( 'a staff-only note says so', 1 === count( $o->notes ) && has( $o->notes[0], '12-10-26' ) && [ false ] === $o->note_to_customer, $o->notes );
pay_page_world( [ 'fishotel_auto_fulfillment' => '0' ], 41 );
FisHotel_Fulfillment::$day = '2026-12-10';
$o = unpaid_order( 7311, '2026-11-24', 41 );
check( 'with combining switched off the customer picks a day like anyone else', has( pay_block( $o ), SENTENCE_PASSED ) && [] === FisHotel_Fulfillment::$asked );
pay_page_world( [], 41 );
FisHotel_Fulfillment::$day = '';
$o = unpaid_order( 7311, '2026-11-24', 41 );
check( 'no other open order (or its day has passed too): the customer picks a day', has( pay_block( $o ), SENTENCE_PASSED ) && has( pay_block( $o ), '<select' ) );
pay_page_world( [], 41 );
FisHotel_Fulfillment::$day = '2026-12-10';
$o = unpaid_order( 7311, '2026-12-17', 41 );
same( 'an order whose own day is still good is untouched, open order or not', [ '', [], '2026-12-17' ], [ pay_block( $o ), press_pay( $o ), day_of( $o ) ] );

section( 'Who is told what: only the order\'s own customer, logged in' );
pay_page_world( [], 0 );
FisHotel_Fulfillment::$day = '2026-12-10';
$o      = unpaid_order( 7312, '2026-11-24', 41 );
$errors = press_pay( $o, [ 'fishotel_pay_day' => '2026-12-03' ] );
same( 'an account\'s order, pressed by a visitor who is not logged in: refused with one sentence', [ 'Please log in to your account to pay for this order.' ], $errors );
same( '… nothing saved', [ '2026-11-24', [] ], [ day_of( $o ), $o->notes ] );
same( '… and the theme was not asked about any other order', [], FisHotel_Fulfillment::$asked );
same( '… nothing is printed for them either', '', pay_block( $o ) );
pay_page_world( [], 52 );
FisHotel_Fulfillment::$day = '2026-12-10';
$o = unpaid_order( 7312, '2026-11-24', 41 );
same( 'the same when a different account is logged in', [ [ 'Please log in to your account to pay for this order.' ], '2026-11-24', [], '' ], [ press_pay( $o, [ 'fishotel_pay_day' => '2026-12-03' ] ), day_of( $o ), FisHotel_Fulfillment::$asked, pay_block( $o ) ] );
pay_page_world( [], 0 );
FisHotel_Fulfillment::$day = '2026-12-10';
$o    = unpaid_order( 7313, '2026-11-24', 0 );
$html = pay_block( $o );
check( 'an order placed without an account: its pay page (WooCommerce shows it to whoever holds its link) asks for a day', has( $html, SENTENCE_PASSED ) && has( $html, '<select' ) );
same( '… no other order is looked up for it', [], FisHotel_Fulfillment::$asked );
foreach ( [ [], [ 'fishotel_pay_day' => '2026-12-04' ] ] as $post ) {
    $errors = press_pay( $o, $post );
    check( 'a refusal never repeats the day saved on the order', 1 === count( $errors ) && ! has( $errors[0], 'November 24' ) && ! has( $errors[0], '11-24' ), $errors );
}

section( 'Paid some other way while its day had passed (the pay page was not used): staff are told' );
pay_page_world();
$o = unpaid_order( 7314, '2026-11-24', 0, 'processing' );
$host->fishotel_shipping_date_status_check( 7314 );
check( 'the order gets one note saying what to do', 1 === count( $o->notes ) && has( $o->notes[0], '11-24-26' ) && has( $o->notes[0], 'had already passed' ) && has( $o->notes[0], 'What to do' ), $o->notes );
same( 'the note is for staff only', [ false ], $o->note_to_customer );
check( 'the shop\'s own address gets one e-mail', 1 === count( $GLOBALS['fh_t']['mail'] ) && 'owner@example.test' === $GLOBALS['fh_t']['mail'][0]['to'] && has( $GLOBALS['fh_t']['mail'][0]['subject'], '#7314' ), $GLOBALS['fh_t']['mail'] );
same( 'the order is not held and its day is not changed', [ 'processing', '2026-11-24' ], [ $o->get_status(), day_of( $o ) ] );
$host->fishotel_shipping_date_status_check( 7314 );
same( 'told once, not again', [ 1, 1 ], [ count( $o->notes ), count( $GLOBALS['fh_t']['mail'] ) ] );
pay_page_world();
$o = unpaid_order( 7315, '2026-12-01', 0, 'processing' );
$host->fishotel_shipping_date_status_check( 7315 );
same( 'an order for today is not "passed": nothing', [ [], [] ], [ $o->notes, $GLOBALS['fh_t']['mail'] ] );
pay_page_world();
$o = unpaid_order( 7316, '2026-11-24', 0, 'completed' );
$host->fishotel_shipping_date_status_check( 7316 );
same( 'an old order being marked Completed is not reported', [ [], [] ], [ $o->notes, $GLOBALS['fh_t']['mail'] ] );

section( 'The words are true for a day the customer did not pick' );
pay_page_world();
$o    = unpaid_order( 7320, '2026-11-24' );
$html = pay_block( $o );
check( 'the page never says "you picked"', ! has( $html, 'you picked' ), $html );
pay_page_world();
$o = unpaid_order( 7320, '2026-12-02' );
check( '… nor for a day that is no longer available', ! has( pay_block( $o ), 'you picked' ) );

section( 'The other open order\'s day is too close for the shop\'s notice (its box leaves today or tomorrow)' );
foreach ( [ '2026-12-01' => 'today', '2026-12-02' => 'tomorrow', '2026-12-04' => 'a Friday the shop does not deliver on', '2026-11-25' => 'a day that has passed', 'soon' => 'not a date' ] as $their_day => $what ) {
    pay_page_world( [], 41 );
    FisHotel_Fulfillment::$day = $their_day;
    $o    = unpaid_order( 7321, '2026-11-24', 41 );
    $html = pay_block( $o );
    check( "{$what}: the page does not promise that day; the customer picks one the shop can keep", ! has( $html, 'This order will arrive on' ) && has( $html, '<select name="fishotel_pay_day"' ), $html );
    same( "{$what}: paying without a picked day is refused", [ 'Please pick a new delivery day before you pay.' ], press_pay( $o ) );
    same( "{$what}: nothing is saved", '2026-11-24', day_of( $o ) );
    same( "{$what}: a picked day is saved", [ [], '2026-12-03' ], [ press_pay( $o, [ 'fishotel_pay_day' => '2026-12-03' ] ), day_of( $o ) ] );
}
pay_page_world( [ 'fishotel_shipping_blacklist' => [ '2026-12-10' ] ], 41 );
FisHotel_Fulfillment::$day = '2026-12-10';
$o = unpaid_order( 7321, '2026-11-24', 41 );
check( 'a day the owner has since blocked is not promised either', ! has( pay_block( $o ), 'This order will arrive on' ) && has( pay_block( $o ), '<select' ) );
pay_page_world( [ 'fishotel_shipping_max_per_day' => 1 ], 41 );
new WC_Order( 7391, 'processing', [ '_fishotel_shipping_date' => '2026-12-10' ] );
FisHotel_Delivery_Rules::flush_booked_cache();
FisHotel_Fulfillment::$day = '2026-12-10';
$o = unpaid_order( 7321, '2026-11-24', 41 );
check( 'a day that is fully booked is still taken: the order goes in a box that is already counted', has( pay_block( $o ), 'This order will arrive on Thursday, December 10, 2026' ) );

section( 'The theme fails while it is asked' );
pay_page_world( [], 41 );
FisHotel_Fulfillment::$day   = '2026-12-10';
FisHotel_Fulfillment::$fails = true;
$o    = unpaid_order( 7322, '2026-11-24', 41 );
$html = pay_block( $o );
check( 'the pay page still works: the customer picks a day', has( $html, SENTENCE_PASSED ) && has( $html, '<select' ), $html );

section( 'A group-order invoice order is left alone (staff arrange its day)' );
pay_page_world();
foreach ( [ '2026-11-24' => 'a day that has passed', '2026-12-04' => 'a Friday', '2026-12-02' => 'a day inside the notice' ] as $day => $what ) {
    $o = unpaid_order( 7323, $day );
    $o->update_meta_data( '_fishotel_order_type', 'batch_invoice' );
    same( "{$what}: nothing printed, paying goes ahead, the day stays", [ '', [], $day, [] ], [ pay_block( $o ), press_pay( $o, [ 'fishotel_pay_day' => '2026-12-03' ] ), day_of( $o ), $o->notes ] );
}

section( 'An order staff made by hand in wp-admin (its day was typed by staff, mark or no mark)' );
pay_page_world();
$o              = unpaid_order( 7324, '2026-12-04' );
$o->created_via = 'admin';
same( 'a Friday staff arranged before this version: the customer is not asked to replace it', [ '', [], '2026-12-04' ], [ pay_block( $o ), press_pay( $o ), day_of( $o ) ] );
$o              = unpaid_order( 7324, '2026-12-02' );
$o->created_via = 'admin';
same( 'the same for a day inside the notice', [ '', [] ], [ pay_block( $o ), press_pay( $o ) ] );
$o              = unpaid_order( 7324, '2026-11-25' );
$o->created_via = 'admin';
check( 'once that day has passed the customer is asked, in words that are true', has( pay_block( $o ), 'The delivery day on this order, Wednesday, November 25, 2026, has passed. Please pick a new one.' ) );

section( 'An order that is already in a combined box (the box carries the day)' );
pay_page_world( [], 41 );
$o = unpaid_order( 7325, '2026-11-24', 41 );
$o->update_meta_data( '_fishotel_fulfilled_by_order', 9001 );
same( 'nothing printed, nothing refused, nothing changed', [ '', [], '2026-11-24' ], [ pay_block( $o ), press_pay( $o ), day_of( $o ) ] );

section( 'The staff mark does not outlive the day it was written for' );
pay_page_world();
$o = unpaid_order( 7326, '2026-11-25' );
$o->update_meta_data( '_fishotel_shipping_date_staff', '2026-11-25' );
same( 'the customer picks a new day', [], press_pay( $o, [ 'fishotel_pay_day' => '2026-12-03' ] ) );
same( 'the mark is gone: the new day is the customer\'s, not staff\'s', [ '2026-12-03', false ], [ day_of( $o ), $o->meta_exists( '_fishotel_shipping_date_staff' ) ] );

section( 'A day sent by hand that the shop does not offer' );
pay_page_world();
$o      = unpaid_order( 7327, '2026-11-24' );
$errors = press_pay( $o, [ 'fishotel_pay_day' => '2026-12-02' ] );
same( 'the refusal names the day that was sent and no other day', [ 'Wednesday, December 2, 2026 is not a day we can deliver on. Please pick another day.' ], $errors );
$errors = press_pay( $o, [ 'fishotel_pay_day' => 'next week' ] );
same( 'something that is not a day', [ 'That is not a delivery day. Please pick another day.' ], $errors );

section( 'Beside a theme from before 1.34.1' );
$out = [];
$rc  = 0;
exec( 'FH_T_OLDER_THEME=1 ' . escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' 2>&1', $out, $rc );
check( 'the pay page works there too (this file run again with such a theme)', 0 === $rc && false !== strpos( implode( "\n", $out ), 'the pay page still works' ), implode( "\n", array_slice( $out, -6 ) ) );


section( 'The plugin switches it on' );
$main = (string) file_get_contents( $root . '/fishotel-batch-manager.php' );
check( 'the main file loads includes/class-pay-day.php', has( $main, "includes/class-pay-day.php'" ) );
check( 'and registers its hooks', 1 === preg_match( '/^FisHotel_Pay_Day::register\(\);/m', $main ) );

finish();
