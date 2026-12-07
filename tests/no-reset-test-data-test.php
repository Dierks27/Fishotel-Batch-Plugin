<?php
/**
 * Nothing on a Batch admin page can clear every customer's House Account
 * balance (10.40.1).
 *
 *   php tests/no-reset-test-data-test.php
 *
 * The Deposits tab (Group Orders → Batches) used to end in a folded strip
 * with a "Reset Test Data" button from the days the plugin was being built.
 * It is gone, and so is the code it ran: a form that was still open in a
 * browser when the update arrived, pressed afterwards, changes nothing. The
 * balance of one customer is still changed where it always was, on the
 * House Account page, one customer at a time, with a reason.
 *
 * The first part posts the old form against the plugin's real class with
 * stand-in users and requests; the second reads the source.
 *
 * CLI only. Every name and amount is invented.
 */

if ( 'cli' !== PHP_SAPI ) {
    exit;
}
require __DIR__ . '/lib/pickup-stubs.php';
$root = dirname( __DIR__ );

/* ── stand-in users, their meta and the fish requests ── */
$GLOBALS['fh_users']    = [];
$GLOBALS['fh_requests'] = [];
function fh_reset_world() {
    $GLOBALS['fh_users'] = [
        11 => [ '_fishotel_deposit_balance' => 25.00, '_fishotel_paid_deposits' => [ 'sample-lagoon' => true ], '_fishotel_wallet_history' => [ [ 'amount' => 25.00 ] ] ],
        12 => [ '_fishotel_deposit_balance' => 140.50 ],
        13 => [],
    ];
    $GLOBALS['fh_requests'] = [ 501 => 'fish_request', 502 => 'fish_request', 503 => 'fish_request' ];
    $GLOBALS['fh_t']['can'] = true;
}
function get_users( $args = [] ) {
    $out = [];
    foreach ( array_keys( $GLOBALS['fh_users'] ) as $id ) {
        $out[] = (object) [ 'ID' => $id ];
    }
    return $out;
}
function delete_user_meta( $user_id, $key ) { unset( $GLOBALS['fh_users'][ (int) $user_id ][ $key ] ); return true; }
function get_posts( $args = [] ) {
    $ids = [];
    foreach ( $GLOBALS['fh_requests'] as $id => $type ) {
        if ( ( $args['post_type'] ?? '' ) === $type ) {
            $ids[] = $id;
        }
    }
    return $ids;
}
function wp_delete_post( $id, $force = false ) { unset( $GLOBALS['fh_requests'][ (int) $id ] ); return true; }
class FH_T_Redirected extends Exception {}
function wp_redirect( $url ) { throw new FH_T_Redirected( $url ); }
function wp_die( $message = '' ) { throw new FH_T_Redirected( 'died: ' . $message ); }

fh_t_load( [ 'class-us-dates.php', 'class-delivery-rules.php', 'class-order-meta.php', 'class-holidays.php', 'class-pickup.php', 'class-woocommerce.php' ] );
class FH_T_Host {
    use FisHotel_WooCommerce;
}

/** The action names the main file hooks, read from its add_action() lines. */
function hooked_actions( $source ) {
    preg_match_all( '/add_action\(\s*\'([^\']+)\'\s*,\s*\[\s*\$this\s*,\s*\'([^\']+)\'/', $source, $m, PREG_SET_ORDER );
    $out = [];
    foreach ( $m as $row ) {
        $out[ $row[1] ] = $row[2];
    }
    return $out;
}
$main    = (string) file_get_contents( $root . '/fishotel-batch-manager.php' );
$admin   = (string) file_get_contents( $root . '/includes/class-admin.php' );
$woo     = (string) file_get_contents( $root . '/includes/class-woocommerce.php' );
$actions = hooked_actions( $main );
check( 'the scan of the main file finds its admin-post handlers', isset( $actions['admin_post_fishotel_adjust_wallet'] ) && count( $actions ) > 50, count( $actions ) );

section( 'The old "Reset Test Data" form, still open in a browser, is posted by an administrator' );
fh_reset_world();
$before = [ $GLOBALS['fh_users'], $GLOBALS['fh_requests'] ];
$_POST  = [ 'action' => 'fishotel_reset_test_data', '_wpnonce' => 'nonce-fishotel_reset_test_data' ];
$host   = new FH_T_Host();
$method = $actions['admin_post_fishotel_reset_test_data'] ?? '';
$ran    = false;
if ( '' !== $method && method_exists( $host, $method ) ) {
    // What WordPress's admin-post.php does with a posted action that something is hooked to.
    try {
        $host->$method();
    } catch ( FH_T_Redirected $e ) {
        $ran = true;
    }
}
same( 'nothing in the plugin answers that form any more', [ '', false ], [ $method, $ran ] );
same( 'every customer\'s House Account balance is what it was', $before[0], $GLOBALS['fh_users'] );
same( 'every fish request is still there', $before[1], $GLOBALS['fh_requests'] );
check( 'the plugin has no method that does the reset, under any hook', ! method_exists( $host, 'reset_test_data_handler' ) );

section( 'The source' );
check( 'the Deposits tab prints no "Reset Test Data" button', false === stripos( $admin, 'Reset Test Data' ) );
check( 'no form anywhere posts the old action', false === strpos( $admin . $main . $woo, 'fishotel_reset_test_data' ) );
check( 'no page promises "Test data reset" from a link (?reset_done=…)', false === strpos( $admin . $woo, 'reset_done' ) );
foreach ( glob( $root . '/includes/*.php' ) as $file ) {
    $src = (string) file_get_contents( $file );
    check( basename( $file ) . ': the stored balance is never deleted', ! preg_match( '/delete_user_meta\s*\([^;]*_fishotel_deposit_balance/', $src ) );
    check( basename( $file ) . ': nothing deletes every fish request in one go', ! preg_match( '/get_posts\(\s*\[\s*\'post_type\'\s*=>\s*\'fish_request\'\s*,\s*\'numberposts\'\s*=>\s*-1\s*,\s*\'fields\'\s*=>\s*\'ids\'\s*\]\s*\)\s*;\s*foreach[^;]*wp_delete_post/s', $src ) );
}
check( 'the strip no longer says it clears wallet balances', false === stripos( $admin, 'Clears ALL wallet balances' ) );
check( 'what is left in the strip says what it is for', false !== strpos( $admin, 'For testing only.' ) );

section( 'One customer\'s balance is still changed by hand, as before' );
same( 'the House Account adjustment is still hooked', 'admin_adjust_wallet', $actions['admin_post_fishotel_adjust_wallet'] ?? '' );

finish();
