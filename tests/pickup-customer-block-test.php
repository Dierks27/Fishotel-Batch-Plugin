<?php
/**
 * Local pickup (10.39): what the customer reads on the order page and in the
 * e-mails, and the completed e-mail's subject and heading.
 *
 *   php tests/pickup-customer-block-test.php
 *
 * CLI only. Every name and address is invented.
 */

if ( 'cli' !== PHP_SAPI ) {
    exit;
}
require __DIR__ . '/lib/pickup-stubs.php';
fh_t_load( [ 'class-us-dates.php', 'class-delivery-rules.php', 'class-order-meta.php', 'class-holidays.php', 'class-pickup.php' ] );

$late      = 'Running late or can\'t make it? Reply to this e-mail and we will move your day. We keep your order here until you come.';
$late_page = 'Running late or can\'t make it? Reply to your order e-mail or contact us and we will move your day. We keep your order here until you come.';
fh_t_world();
$o = new WC_Order( 5012, 'processing', [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-12-04' ] );

section( 'Paid (Processing): day, hours, address, notes' );
same( 'order page (a web page: "your order e-mail", no "this e-mail")', [ 'Local pickup — Friday, December 4, 2026', 'Pickup hours: 10 AM to 4 PM', 'Address: 12 Example Lane, Maple Hollow, MN 55000', 'Ring the side bell.', $late_page ], FisHotel_Pickup::customer_lines( $o, 'page' ) );
same( 'processing e-mail', [ 'Local pickup — Friday, December 4, 2026', 'Pickup hours: 10 AM to 4 PM', 'Address: 12 Example Lane, Maple Hollow, MN 55000', 'Ring the side bell.', $late ], FisHotel_Pickup::customer_lines( $o, 'email', 'customer_processing_order' ) );
check( 'no line promises fish to a cart that may have none', ! preg_grep( '/fish/i', FisHotel_Pickup::customer_lines( $o, 'email', 'customer_processing_order' ) ) );
ob_start();
FisHotel_Pickup::email_block( $o, false, true, (object) [ 'id' => 'customer_processing_order' ] );
$plain = ob_get_clean();
check( 'the plain e-mail carries it as text', false !== strpos( $plain, "Local pickup — Friday, December 4, 2026\nPickup hours: 10 AM to 4 PM\nAddress: 12 Example Lane" ) );
ob_start();
FisHotel_Pickup::order_page_block( $o );
$html = ob_get_clean();
check( 'the page block is HTML, escaped', false !== strpos( $html, '<h2' ) && false !== strpos( $html, 'can&#039;t make it' ) );

section( 'Not paid: no address, "as soon as your payment is received"' );
foreach ( [ 'on-hold', 'pending' ] as $st ) {
    $o->status = $st;
    $lines     = FisHotel_Pickup::customer_lines( $o, 'page' );
    same( "$st", [ 'Local pickup — Friday, December 4, 2026', 'Pickup hours: 10 AM to 4 PM', 'The address is sent as soon as your payment is received.', $late_page ], $lines );
}
$o->status = 'on-hold';
same( 'the invoice e-mail of an unpaid order carries no address', false, (bool) preg_grep( '/Example Lane/', FisHotel_Pickup::customer_lines( $o, 'email', 'customer_invoice' ) ) );
$o->status = 'processing';
check( '"Send order details to customer" on a PAID pickup carries the address (review: it said "after payment")', (bool) preg_grep( '/Example Lane/', FisHotel_Pickup::customer_lines( $o, 'email', 'customer_invoice' ) ) );
check( '... and not "as soon as your payment is received"', ! preg_grep( '/payment is received/', FisHotel_Pickup::customer_lines( $o, 'email', 'customer_invoice' ) ) );

section( 'Cash on delivery ("Pay at pickup"): Processing but nothing paid — no address' );
$cod = new WC_Order( 5020, 'processing', [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-12-04' ] );
$cod->date_paid = null;
foreach ( [ [ 'page', '' ], [ 'email', 'customer_processing_order' ], [ 'email', 'customer_invoice' ], [ 'email', 'customer_note' ] ] as $w ) {
    $lines = FisHotel_Pickup::customer_lines( $cod, $w[0], $w[1] );
    check( "{$w[0]} {$w[1]}: no street address, no notes", ! preg_grep( '/Example Lane|side bell/', $lines ), json_encode( $lines ) );
    check( "{$w[0]} {$w[1]}: \"as soon as your payment is received\"", (bool) preg_grep( '/payment is received/', $lines ) );
}
same( 'is_paid(): Processing with no payment date', false, FisHotel_Pickup::is_paid( $cod ) );
$cod->date_paid = 1764600000;
same( 'is_paid(): once paid', true, FisHotel_Pickup::is_paid( $cod ) );
check( '... and the address follows', (bool) preg_grep( '/Example Lane/', FisHotel_Pickup::customer_lines( $cod, 'page' ) ) );
same( 'is_paid(): On hold is never paid', false, FisHotel_Pickup::is_paid( new WC_Order( 5021, 'on-hold' ) ) );

section( 'Cancelled or refunded: nothing about coming, no address' );
$gone = 'This pickup was cancelled — there is nothing to collect.';
$r = new WC_Order( 5030, 'processing', [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-12-04' ] );
ob_start();
FisHotel_Pickup::email_block( $r, false, false, (object) [ 'id' => 'customer_refunded_order', 'partial_refund' => false ] );
$html = ob_get_clean();
check( 'the full-refund e-mail (drawn while the order still reads Processing): one line, no address, no "come"', false !== strpos( $html, 'there is nothing to collect' ) && false === strpos( $html, 'Example Lane' ) && false === strpos( $html, 'until you come' ), $html );
ob_start();
FisHotel_Pickup::email_block( $r, false, false, (object) [ 'id' => 'customer_refunded_order', 'partial_refund' => true ] );
check( 'a PARTIAL refund keeps the pickup block (the rest is still collected)', false !== strpos( ob_get_clean(), 'Example Lane' ) );
same( 'the cancelled e-mail', [ $gone ], FisHotel_Pickup::customer_lines( $r, 'email', 'customer_cancelled_order' ) );
foreach ( [ 'cancelled', 'refunded' ] as $st ) {
    $r->status = $st;
    same( "the account page of a $st pickup", [ $gone ], FisHotel_Pickup::customer_lines( $r, 'page' ) );
}
$r->status       = 'refunded';
$r->completed_at = 1764600000;
same( 'refunded after it was collected: no pickup lines at all', [], FisHotel_Pickup::customer_lines( $r, 'page' ) );
$r->status = 'completed';
same( '... and its refund e-mail', [], FisHotel_Pickup::customer_lines( $r, 'email', 'customer_refunded_order' ) );
$r->status = 'failed';
$r->completed_at = 0;
check( 'a failed payment keeps the day and "as soon as your payment is received" (the customer may retry)', (bool) preg_grep( '/payment is received/', FisHotel_Pickup::customer_lines( $r, 'email', 'customer_failed_order' ) ) );
same( 'the staff e-mail is unchanged by the status', 'LOCAL PICKUP — Friday, December 4', FisHotel_Pickup::customer_lines( $r, 'admin_email', 'cancelled_order' )[0] );

section( 'Completed' );
$o->status = 'completed';
same( 'completed e-mail: picked up, no address', [ 'Local pickup — picked up. Thank you for coming by!' ], FisHotel_Pickup::customer_lines( $o, 'email', 'customer_completed_order' ) );
same( 'the account page of a collected pickup: picked up, no address, no "running late"', [ 'Local pickup — picked up. Thank you for coming by!' ], FisHotel_Pickup::customer_lines( $o, 'page' ) );
same( 'subject', 'Your Test Reef Shop order #5012 was picked up', FisHotel_Pickup::completed_subject( 'Your Test Reef Shop order is on its way!', $o ) );
same( 'heading', 'Thanks for coming by', FisHotel_Pickup::completed_heading( 'Good things are heading your way!', $o ) );

section( 'Staff "new order" e-mail' );
$o->status = 'processing';
same( 'headed LOCAL PICKUP with the day', [ 'LOCAL PICKUP — Friday, December 4', 'Pickup hours: 10 AM to 4 PM' ], FisHotel_Pickup::customer_lines( $o, 'admin_email', 'new_order' ) );
fh_t_world( [ 'options' => [ 'fishotel_pickup_hours' => '' ] ] );
$o = new WC_Order( 5013, 'processing', [ '_fishotel_pickup' => '1', '_fishotel_pickup_date' => '2026-12-04' ] );
same( 'no hours typed: "Agree a time"', [ 'LOCAL PICKUP — Friday, December 4', 'Agree a time with this customer.' ], FisHotel_Pickup::customer_lines( $o, 'admin_email', 'new_order' ) );
same( 'a pickup with no day says so', 'Local pickup — day not chosen yet', FisHotel_Pickup::customer_lines( new WC_Order( 5014, 'processing', [ '_fishotel_pickup' => '1' ] ), 'page' )[0] );

section( 'A shipped order: nothing added, nothing reworded' );
fh_t_world();
$s = new WC_Order( 5015, 'completed', [ '_fishotel_shipping_date' => '2026-12-03' ] );
$s->ship_lines = [ new FH_T_Ship_Line( 'flat_rate', 'UPS Next Day Air', 59.99 ) ];
same( 'no lines', [], FisHotel_Pickup::customer_lines( $s, 'email', 'customer_completed_order' ) );
ob_start();
FisHotel_Pickup::email_block( $s, false, false, (object) [ 'id' => 'customer_completed_order' ] );
same( 'no HTML', '', ob_get_clean() );
same( 'subject untouched', 'Your Test Reef Shop order is on its way!', FisHotel_Pickup::completed_subject( 'Your Test Reef Shop order is on its way!', $s ) );
same( 'heading untouched', 'Good things are heading your way!', FisHotel_Pickup::completed_heading( 'Good things are heading your way!', $s ) );
fh_t_world( [ 'options' => [ 'fishotel_pickup_enabled' => '0' ] ] );
$z = new WC_Order( 5016, 'processing' );
$z->ship_lines = [ new FH_T_Ship_Line( 'local_pickup', 'Local pickup' ) ];
same( 'switch off: a zone pickup line adds nothing (as today)', [], FisHotel_Pickup::customer_lines( $z, 'page' ) );

finish();
