<?php
/**
 * Local pickup (10.39): the "Local pickups" panel on Ship Day, its paperwork
 * (the invoices through Ship Day's own route), the Today line — and that a
 * pickup is in no box list.
 *
 *   php tests/pickup-list-test.php
 *
 * CLI only. Every name, phone number and order number is invented.
 */

if ( 'cli' !== PHP_SAPI ) {
    exit;
}
require __DIR__ . '/lib/pickup-stubs.php';
fh_t_load( [ 'class-us-dates.php', 'class-delivery-rules.php', 'class-order-meta.php', 'class-holidays.php', 'class-pickup.php', 'class-ship-day.php', 'class-ship-day-paperwork.php', 'class-ship-day-today-line.php', 'class-pickup-admin.php' ] );
$A = 'FisHotel_Pickup_Admin';

// The WP Overnight invoice plugin, as far as the paperwork asks it.
class FH_T_Wpo_Endpoint { public function get_document_link( $order, $type ) { return 'https://shop.test/wp-admin/admin-ajax.php?action=generate_wpo_wcpdf&amp;document_type=' . $type . '&amp;order_ids=' . $order->get_id(); } }
function WPO_WCPDF() { return (object) [ 'endpoint' => new FH_T_Wpo_Endpoint() ]; }
function wcpdf_get_document() { return null; }
function get_post_mime_type( $id ) { return 77 === (int) $id ? 'application/pdf' : ''; }
function wp_get_attachment_url( $id ) { return 'https://shop.test/wp-content/uploads/acclimation.pdf'; }
function get_the_title( $id ) { return 'Acclimation sheet'; }

$day = function ( array $meta, $id, $status = 'processing', array $items = [ [ 'Test Clownfish', 2, 10 ] ] ) {
    $o = new WC_Order( $id, $status, $meta );
    foreach ( $items as $i => $it ) {
        $o->items[] = new FH_T_Item( $id * 10 + $i, $it[0], $it[1], $it[2] );
    }
    return $o;
};
$build = function () use ( $day ) {
    fh_t_world( [ 'options' => [ 'fishotel_ship_day_paperwork' => [ 'acclimation_id' => 77, 'labels_id' => 0, 'label_copies' => 4 ] ] ] );
    $GLOBALS['fh_t']['terms'][10] = [ 'quarantined-fish' ];
    $day( [ '_fishotel_pickup' => '1' ], 2001 );                                                              // no day
    $day( [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-11-30' ], 2002 );                       // not collected (yesterday)
    $day( [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-12-01' ], 2004 );                       // today
    $day( [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-12-01' ], 2003, 'processing', [ [ 'Test Clownfish', 1, 10 ], [ 'Test Fish Food', 1, 20 ] ] ); // today, older
    $day( [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-12-01' ], 2005, 'on-hold' );          // today, not paid
    $day( [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-12-02' ], 2006 );                       // tomorrow
    $day( [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-12-09' ], 2007 );                       // later
    $c = $day( [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-11-28' ], 2008, 'completed' );     // collected 3 days ago
    $c->completed_at = ( new DateTimeImmutable( '2026-11-28 15:00:00', wp_timezone() ) )->getTimestamp();
    $old = $day( [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-11-10' ], 2009, 'completed' ); // collected long ago
    $old->completed_at = ( new DateTimeImmutable( '2026-11-10 15:00:00', wp_timezone() ) )->getTimestamp();
    $day( [ '_fishotel_shipping_date' => '2026-12-01' ], 2010 );                                                // shipped, not a pickup
    $GLOBALS['fh_t']['orders'][2004]->customer_note = 'Coming after work.';
};

section( 'The groups (today is Tuesday, December 1, 2026)' );
$build();
$g = $A::groups( $A::list_orders(), '2026-12-01' );
$ids = function ( $rows ) { return array_map( function ( $o ) { return $o->get_id(); }, $rows ); };
same( 'No day chosen', [ 2001 ], $ids( $g['none'] ) );
same( 'Not collected yet (past days)', [ 2002 ], $ids( $g['missed'] ) );
same( 'Today, oldest first', [ 2003, 2004, 2005 ], $ids( $g['today'] ) );
same( 'Tomorrow', [ 2006 ], $ids( $g['tomorrow'] ) );
same( 'Later', [ 2007 ], $ids( $g['later'] ) );
same( 'Collected, last 7 days (not the old one)', [ 2008 ], $ids( $g['collected'] ) );

section( 'The panel' );
$h = $A::panel_html( '2026-12-01' );
check( 'headed Local pickups', false !== strpos( $h, 'Local pickups' ) );
check( 'the plain line', false !== strpos( $h, 'No shipping label; the invoice prints from this list.' ) );
check( 'one button for today\'s pickups', false !== strpos( $h, 'data-day="2026-12-01"' ) && false !== strpos( $h, 'Print paperwork for today&rsquo;s pickups' ) );
check( 'one for tomorrow\'s', false !== strpos( $h, 'data-day="2026-12-02"' ) && false !== strpos( $h, 'Print paperwork for tomorrow&rsquo;s pickups' ) );
check( 'its own progress, files and Print Watcher boxes', false !== strpos( $h, 'id="fh-pu-paperwork-status"' ) && false !== strpos( $h, 'id="fh-pu-paperwork-files"' ) && false !== strpos( $h, 'id="fh-pu-paperwork-send"' ) );
foreach ( [ 'No day chosen', 'Not collected yet', 'Today', 'Tomorrow', 'Later', 'Collected, last 7 days' ] as $t ) {
    check( "group \"$t\"", false !== strpos( $h, $t ) );
}
check( 'a row: the order number links to the Shipments box', false !== strpos( $h, 'post.php?post=2004&#038;action=edit#fishotel-shipments' ) );
check( 'a row: customer and phone', false !== strpos( $h, 'Robin Vale' ) && false !== strpos( $h, '555-0100' ) );
check( 'a row: the fish and other items', false !== strpos( $h, 'Test Clownfish × 1' ) && false !== strpos( $h, 'Test Fish Food × 1' ) );
check( 'a row: the customer\'s note', false !== strpos( $h, 'Coming after work.' ) );
check( 'a row: ON HOLD — not paid', false !== strpos( $h, 'ON HOLD — not paid' ) );
check( 'a row: the Invoice link (the invoice plugin\'s own)', false !== strpos( $h, 'document_type=invoice&amp;order_ids=2004' ) || false !== strpos( $h, 'document_type=invoice&#038;order_ids=2004' ) );
check( 'a row: a print button for one order', false !== strpos( $h, 'data-order="2004"' ) );
check( 'the acclimation sheet link in the head', false !== strpos( $h, 'acclimation.pdf' ) );
check( 'no shipped order on the list', false === strpos( $h, '#2010' ) );
check( 'hours are typed: no "Agree a time"', false === strpos( $h, 'Agree a time' ) );
FisHotel_Order_Meta::update( 2004, '_fishotel_pickup_printed', '2026-12-01 09:14:00' );
check( 'a printed tick on the row', false !== strpos( $A::panel_html( '2026-12-01' ), 'printed 12-01-26 9:14 AM' ) );
$GLOBALS['fh_t']['options']['fishotel_pickup_hours'] = '';
check( 'no hours typed: "Agree a time" on the rows', false !== strpos( $A::panel_html( '2026-12-01' ), 'Agree a time' ) );

section( 'Paperwork for the day\'s pickups: the invoices through Ship Day\'s route' );
$build();
$plan = FisHotel_Ship_Day_Paperwork::pickup_plan( '2026-12-01' );
same( 'a pickups plan', 'pickups', $plan['kind'] );
same( 'paid pickups of the day, oldest first, each once (not the unpaid one)', [ 2003, 2004 ], $plan['orders'] );
same( 'one box per order, its invoice from the invoice plugin\'s own link', 'https://shop.test/wp-admin/admin-ajax.php?action=generate_wpo_wcpdf&document_type=invoice&order_ids=2003', $plan['boxes'][0]['invoices'][0]['url'] );
check( 'a pickup keeps its own invoice, unmarked: the day\'s paperwork marks only its own links as the packing copy (10.42)', 1 === count( $plan['boxes'][0]['invoices'] ) && 2003 === $plan['boxes'][0]['invoices'][0]['order_id'] && false === strpos( $plan['boxes'][0]['invoices'][0]['url'], 'fishotel_box_copy' ) );
same( 'the acclimation sheet (the day\'s paperwork gives one per box)', 'https://shop.test/wp-content/uploads/acclimation.pdf', $plan['acclimation']['url'] );
same( 'no shipping label, no label printer file', [ null, '' ], [ $plan['labels'], $plan['files']['rx'] ] );
same( 'no product sheets and no pick list pages', [ [], null ], [ (array) $plan['sheets'], $plan['pages'] ] );
same( 'the Brother file for the Print Watcher', 'BROTHER_pickups_2026-12-01_2003-2004.pdf', $plan['files']['brother'] );
check( 'the unpaid one is said to be left out', (bool) preg_grep( '/#2005.*not paid/', $plan['warnings'] ) );
same( 'the plan writes nothing', 0, $GLOBALS['fh_t']['orders'][2003]->saves );
same( 'marking printed', [ 2003, 2004 ], FisHotel_Ship_Day_Paperwork::mark_pickups_printed( [ 2003, 2004, 2010, 2005 ] ) );
check( '... the time on the order', '' !== FisHotel_Order_Meta::get( 2003, '_fishotel_pickup_printed' ) );
same( 'pressed again: each order once — nothing left to print', [], FisHotel_Ship_Day_Paperwork::pickup_plan( '2026-12-01' )['orders'] );
$again = FisHotel_Ship_Day_Paperwork::pickup_plan( '2026-12-01', 2004 );
same( 'print one again', [ 2004 ], $again['orders'] );
same( '... named for that order', 'BROTHER_pickup_2004.pdf', $again['files']['brother'] );
same( 'tomorrow\'s', [ 2006 ], FisHotel_Ship_Day_Paperwork::pickup_plan( '2026-12-02' )['orders'] );
check( 'a pickup with no day is in no batch (no day: refused)', is_wp_error( FisHotel_Ship_Day_Paperwork::pickup_plan( '' ) ) );
check( 'a shipped order is never printed as a pickup', is_wp_error( FisHotel_Ship_Day_Paperwork::pickup_plan( '2026-12-01', 2010 ) ) );

section( 'Ship Day\'s box list and paperwork never see a pickup' );
$build();
$loaded = FisHotel_Ship_Day::load_orders( '2026-12-01' );
same( 'the pick list for December 1: the shipped order only', [ 2010 ], array_map( function ( $o ) { return $o->get_id(); }, $loaded['orders'] ) );

section( 'The Today line' );
$build();
$GLOBALS['fh_t']['orders'][2008]->completed_at = ( new DateTimeImmutable( '2026-12-01 08:00:00', wp_timezone() ) )->getTimestamp();
$lines = $A::today_lines( [], '2026-12-01' );
same( 'customers coming today (more than one: "Customers")', 'Customers coming today: 3 local pickups · 5 fish · 1 collected', $lines[0]['text'] );
same( '... under Shipping, linked to Ship Day', [ 'shipping', true ], [ $lines[0]['group'], false !== strpos( $lines[0]['url'], 'page=fishotel-ship-day' ) ] );
same( 'the one not marked collected, in red', [ '1 pickup not marked collected (Mon, Nov 30)', 'bad' ], [ $lines[1]['text'], $lines[1]['tone'] ] );
fh_t_world();
same( 'no pickups: no line', [ [ 'key' => 'other' ] ], $A::today_lines( [ [ 'key' => 'other' ] ], '2026-12-01' ) );

section( 'Review fixes: the evening-before button prints the NEXT pickup day (Friday evening: Monday)' );
$build();
$h = $A::panel_html( '2026-12-01' );
check( 'Tuesday: the second button is tomorrow\'s, with its count', false !== strpos( $h, 'data-day="2026-12-02"' ) && false !== strpos( $h, 'Print paperwork for tomorrow&rsquo;s pickups (1)' ) );
check( 'today\'s button carries its count (2 paid, not printed)', false !== strpos( $h, 'Print paperwork for today&rsquo;s pickups (2)' ) );
$h = $A::panel_html( '2026-12-04' ); // Friday; Saturday and Sunday are not pickup days
check( 'Friday: the second button is Monday\'s', false !== strpos( $h, 'data-day="2026-12-07"' ) && false !== strpos( $h, 'Print paperwork for Monday&rsquo;s pickups' ) );
check( '... and no button for Saturday', false === strpos( $h, 'data-day="2026-12-05"' ) );
$day( [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-12-05' ], 2011 ); // staff set a Saturday by hand
check( 'a pickup set on a closed Saturday by hand: that Saturday is next', false !== strpos( $A::panel_html( '2026-12-04' ), 'data-day="2026-12-05"' ) );
fh_t_world( [ 'options' => [ 'fishotel_holidays' => [ 'enabled' => '1' ] ] ] );
same( 'next_print_day() on Christmas Eve 2026 (Thu; Dec 25 closed, weekend closed): Monday Dec 28', '2026-12-28', $A::next_print_day( '2026-12-24', [] ) );

section( 'Review fixes: the list on a phone' );
$build();
FisHotel_Order_Meta::update( 2004, '_fishotel_pickup_printed', '2026-12-01 09:14:00' );
$h = $A::panel_html( '2026-12-01' );
check( 'no cell refuses to wrap', false === strpos( $h, 'white-space:nowrap' ) );
check( 'a narrow screen lays the table out by its content', false !== strpos( $h, '@media (max-width:782px)' ) && false !== strpos( $h, 'table-layout:auto' ) );
check( 'the printed tick sits on its own line', (bool) preg_match( '/<br><span data-pu-printed="2004"/', $h ) );
check( '"Invoice · Print" are told apart', (bool) preg_match( '#>Invoice</a> · <button[^>]*data-order="2003"#', $h ) );

section( 'Review fixes: cash on delivery ("Pay at pickup") is not paid' );
$build();
$GLOBALS['fh_t']['orders'][2004]->date_paid = null; // Processing, nothing paid
$h = $A::panel_html( '2026-12-01' );
check( 'the row says not paid', (bool) preg_match( '/#2004.*?NOT PAID YET/s', $h ) );
check( '... and offers no Print', false === strpos( $h, 'data-order="2004"' ) );
$plan = FisHotel_Ship_Day_Paperwork::pickup_plan( '2026-12-01' );
same( 'the day\'s batch leaves it out', [ 2003 ], $plan['orders'] );
check( '... and says why', (bool) preg_grep( '/#2004.*not paid/', $plan['warnings'] ) );
check( '"Print again" on it is refused', is_wp_error( FisHotel_Ship_Day_Paperwork::pickup_plan( '2026-12-01', 2004 ) ) );
check( '"Print again" on an On hold pickup is refused', is_wp_error( FisHotel_Ship_Day_Paperwork::pickup_plan( '2026-12-01', 2005 ) ) );
same( 'marking it printed is refused too', [], FisHotel_Ship_Day_Paperwork::mark_pickups_printed( [ 2004 ] ) );
check( 'a day that is not a date (and no order) is refused', is_wp_error( FisHotel_Ship_Day_Paperwork::pickup_plan( '../../x' ) ) );
check( 'Print again on a paid one still works', [ 2003 ] === FisHotel_Ship_Day_Paperwork::pickup_plan( 'whatever', 2003 )['orders'] );

section( 'Review fixes: guards no test caught' );
$build();
$GLOBALS['fh_t']['orders'][2004]->billing['first'] = '<b>Robin</b>';
$GLOBALS['fh_t']['orders'][2004]->customer_note   = '<script>x()</script>';
$h = $A::panel_html( '2026-12-01' );
check( 'the customer\'s name is escaped', false === strpos( $h, '<b>Robin</b>' ) && false !== strpos( $h, '&lt;b&gt;Robin' ) );
check( 'the customer\'s note is escaped', false === strpos( $h, '<script>x()' ) );
$GLOBALS['fh_t']['can'] = false;
same( 'the Today line is for staff only', [ [ 'key' => 'other' ] ], $A::today_filter( [ [ 'key' => 'other' ] ] ) );
$GLOBALS['fh_t']['can'] = true;
$src = file_get_contents( dirname( __DIR__ ) . '/includes/class-ajax.php' );
foreach ( [ 'ajax_pickup_paperwork', 'ajax_pickup_paperwork_done' ] as $fn ) {
    preg_match( '/function ' . $fn . '\(\)\s*\{(.*?)\n    \}/s', $src, $m );
    $body = $m[1] ?? '';
    check( "$fn checks the capability and the nonce before anything else", (bool) preg_match( '/^\s*if \( ! current_user_can\( FisHotel_Ship_Day::CAPABILITY \) \|\| ! wp_verify_nonce\(/', $body ), substr( $body, 0, 120 ) );
}
$build();
$lines = $A::today_lines( [], '2026-12-02' );
same( 'one pickup: "Customer", singular', 'Customer coming today: 1 local pickup · 2 fish', $lines[0]['text'] );

finish();
