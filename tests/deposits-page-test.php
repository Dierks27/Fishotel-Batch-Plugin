<?php
/**
 * The staff page "Group-order deposits" names the customer in every row, also
 * in the row of a request whose cart is empty (10.42.1).
 *
 *   php tests/deposits-page-test.php
 *
 * CLI only. Every name, amount and id is invented.
 */

if ( 'cli' !== PHP_SAPI ) {
    exit;
}
require __DIR__ . '/lib/request-stubs.php';
function get_users() { return [ (object) [ 'ID' => 7, 'display_name' => 'Test Customer', 'user_email' => 'c@example.test' ] ]; }
function get_userdata( $id ) { return 7 === (int) $id ? get_users()[0] : false; }
function wp_nonce_url( $url, $action = '' ) { return $url . '&_wpnonce=ok'; }
fh_t_load( [ 'class-us-dates.php', 'class-admin.php' ] );
class FH_T_Deposits {
    use FisHotel_Helpers;
    use FisHotel_Admin;
}
$warnings = [];
set_error_handler( function ( $no, $text ) use ( &$warnings ) { $warnings[] = $text; return true; } );
/** The cells of the page's table, one list per row. */
function rows() {
    ob_start();
    ( new FH_T_Deposits() )->batch_orders_html();
    preg_match( '~<tbody>(.*?)</tbody>~s', (string) ob_get_clean(), $body );
    preg_match_all( '~<tr.*?</tr>~s', $body[1] ?? '', $rows );
    return array_map( function ( $row ) {
        preg_match_all( '~<td[^>]*>(.*?)</td>~s', $row, $cells );
        return array_slice( array_map( function ( $c ) { return trim( strip_tags( $c ) ); }, $cells[1] ), 0, 4 );
    }, $rows[0] );
}

section( 'A request whose cart is empty' );
fh_t_request_world();
update_user_meta( 7, '_fishotel_humble_username', 'TestReef' );
fh_t_post( 800, 'fish_request', [ '_customer_id' => 7, '_batch_name' => 'Sample Lagoon Feb', '_cart_items' => '[]' ] );
fh_t_post( 801, 'fish_request', [ '_customer_id' => 0, '_customer_name' => 'Test Guest', '_hf_username' => 'GuestReef', '_batch_name' => 'Sample Lagoon Feb', '_cart_items' => '[]' ] );
same( 'its row names the customer', [
    [ 'Paid deposit only', 'Test Customer', 'TestReef', 'Sample Lagoon Feb' ],
    [ 'Paid deposit only', 'Test Guest', 'GuestReef', 'Sample Lagoon Feb' ],
], rows() );

section( 'A paid record without a request' );
fh_t_request_world();
update_user_meta( 7, '_fishotel_paid_deposits', [ 'test-harbor-mar' => [ 'amount' => 30.0, 'date' => '2026-01-05 10:00:00', 'order_id' => 0, 'manual' => false, 'notes' => '' ] ] );
same( 'its row, as before', [ [ 'Paid deposit only', 'Test Customer', 'Not set', 'Test Harbor Mar' ] ], rows() );
same( 'and PHP has nothing to say', [], $warnings );

finish();
