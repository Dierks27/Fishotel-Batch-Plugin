<?php
/**
 * A batch is found whatever the letter case of its name, and a Last Call
 * wishlist is stored only for a real batch while its window is open (10.42.1).
 *
 *   php tests/batch-name-test.php
 *
 * CLI only. Every name, amount and id is invented.
 */

if ( 'cli' !== PHP_SAPI ) {
    exit;
}
require __DIR__ . '/lib/request-stubs.php';

const LAGOON = 'Sample Lagoon Feb';

function submit( $batch, $fish = 101 ) {
    return fh_t_ajax( 'ajax_submit_requests', [ 'nonce' => 'nonce-fishotel_batch_ajax', 'batch_name' => $batch, 'cart_items' => json_encode( [ [ 'batch_id' => $fish, 'qty' => 1 ] ] ) ] );
}
function requests() { return get_posts( [ 'post_type' => 'fish_request', 'numberposts' => -1 ] ); }
function balance() { wp_cache_delete( 7, 'user_meta' ); return (float) get_user_meta( 7, '_fishotel_deposit_balance', true ); }
const CLOSED = 'This batch is no longer open for requests.';

section( 'The saved batch behind a name' );
fh_t_request_world();
$host = new FH_T_Requests();
$find = function ( $name ) use ( $host ) { return $host->run_private( 'find_saved_batch', $name ); };
same( 'the saved spelling, another letter case, spaces around it', [ LAGOON, LAGOON, LAGOON ], [ $find( LAGOON ), $find( 'sample LAGOON feb' ), $find( '  Sample Lagoon  Feb ' ) ] );
same( 'not in the list, or empty', [ null, null, null ], [ $find( 'Sample Lagoon' ), $find( '' ), $find( ' ' ) ] );
$GLOBALS['fh_t']['options']['fishotel_batches'] = "Reef & Rock\r\nCôte Étoile\nKeeper's Bay\nTwin\nTWIN";
same( 'an ampersand, also as an older page posts it', [ 'Reef & Rock', 'Reef & Rock' ], [ $find( 'reef & rock' ), $find( 'Reef &amp; Rock' ) ] );
same( 'accented letters', 'Côte Étoile', $find( 'CÔTE ÉTOILE' ) );
same( 'an apostrophe as WordPress hands it over', "Keeper's Bay", $find( "keeper\\'s bay" ) );
same( 'the exact spelling wins', [ 'TWIN', 'Twin' ], [ $find( 'TWIN' ), $find( 'Twin' ) ] );
$GLOBALS['fh_t']['options']['fishotel_batches'] = '';
same( 'no batches saved', null, $find( LAGOON ) );

section( 'Submit: a name in another letter case is the saved batch' );
fh_t_request_world();
$sent = submit( 'sample LAGOON feb' );
$req  = requests()[0] ?? null;
same( 'accepted, stored under the saved name', [ true, LAGOON ], [ $sent->ok, $req ? get_post_meta( $req->ID, '_batch_name', true ) : null ] );
same( 'the batch\'s own deposit, one record', [ 60.0, [ 'sample-lagoon-feb' ] ], [ balance(), array_keys( get_user_meta( 7, '_fishotel_paid_deposits', true ) ) ] );
submit( 'SAMPLE LAGOON FEB' );
same( 'a further request is covered', [ 60.0, 2 ], [ balance(), count( requests() ) ] );

section( 'Submit: its real stage decides' );
foreach ( [ 'orders_closed', 'in_quarantine', 'draft', 'invoicing' ] as $stage ) {
    fh_t_request_world();
    $GLOBALS['fh_t']['options']['fishotel_batch_statuses'][ LAGOON ] = $stage;
    foreach ( [ LAGOON, 'sample lagoon feb', 'SAMPLE LAGOON FEB' ] as $name ) {
        $sent = submit( $name );
        same( "{$stage}: \"{$name}\" is refused", [ false, CLOSED ], [ $sent->ok, $sent->data['message'] ] );
    }
    same( "{$stage}: nothing stored, nothing taken", [ 0, 100.0, 10 ], [ count( requests() ), balance(), get_post_meta( 101, '_stock', true ) ] );
}
fh_t_request_world();
$GLOBALS['fh_t']['options']['fishotel_batch_statuses'] = [ 'SAMPLE lagoon feb' => 'orders_closed' ];
same( 'a stage saved under an older spelling still counts', CLOSED, submit( LAGOON )->data['message'] );
$GLOBALS['fh_t']['options']['fishotel_batch_statuses'] = [];
same( 'a saved batch with no stage yet is open, as the gate page says', true, submit( LAGOON )->ok );

section( 'Submit: a name that is not in the list' );
fh_t_request_world();
fh_t_post( 301, 'fish_batch', [ '_batch_name' => 'Old Pier', '_stock' => 10, '_master_id' => 50 ], 'Test Fish 301' );
foreach ( [ 'Old Pier', 'old pier', '' ] as $name ) {
    $sent = submit( $name, 301 );
    same( "\"{$name}\" is refused", [ false, CLOSED ], [ $sent->ok, $sent->data['message'] ] );
}
same( 'nothing stored, nothing taken', [ 0, 100.0, 10 ], [ count( requests() ), balance(), get_post_meta( 301, '_stock', true ) ] );
$sent = submit( LAGOON, 201 );
check( 'a fish of another batch is still refused', ! $sent->ok && false !== strpos( $sent->data['message'], 'not part of this batch' ) );

/* ── the Last Call wishlist ── */
$option = 'fishotel_lastcall_wishlist_sample-lagoon-feb_7';
function lastcall_world( $deadline = 3600, $stage = 'draft' ) {
    fh_t_request_world();
    $GLOBALS['fh_t']['options']['fishotel_batch_statuses'][ LAGOON ]          = $stage;
    $GLOBALS['fh_t']['options']['fishotel_lastcall_pool_sample-lagoon-feb']     = [
        [ 'fish_id' => 101, 'name' => 'Test Fish 101', 'pool_qty' => 2 ],
        [ 'fish_id' => '102', 'name' => 'Test Fish 102', 'pool_qty' => 1 ],
        [ 'fish_id' => 103, 'name' => 'Test Fish 103', 'pool_qty' => 1 ],
    ];
    if ( null !== $deadline ) {
        $GLOBALS['fh_t']['options']['fishotel_lastcall_deadline_sample-lagoon-feb'] = time() + $deadline;
    }
}
function wish( $fish, $rank = 1, $alt = null ) { return [ 'fish_id' => $fish, 'rank' => $rank, 'is_alternative_to' => $alt ]; }
function save_wishlist( $batch, $list ) {
    return fh_t_ajax( 'ajax_save_lastcall_wishlist', [ 'nonce' => 'nonce-fishotel_lastcall_nonce', 'batch_name' => $batch, 'wishlist' => is_string( $list ) ? $list : json_encode( $list ) ] );
}
function wishlist_options() {
    return array_values( array_filter( array_keys( $GLOBALS['fh_t']['options'] ), function ( $n ) { return 0 === strpos( $n, 'fishotel_lastcall_wishlist_' ); } ) );
}

section( 'Last Call: a wishlist while the window is open' );
lastcall_world();
$list = [ wish( 103, 1 ), wish( 101, 2, 103 ), wish( 102, 3 ) ];
$sent = save_wishlist( LAGOON, $list );
same( 'saved as sent', [ true, 'Wishlist saved.', $list ], [ $sent->ok, $sent->data['message'], fh_t_stored( $option ) ] );
same( 'autoload is off', false, $GLOBALS['fh_t']['autoload'][ $option ] );
save_wishlist( 'SAMPLE lagoon FEB', [ wish( 102 ) ] );
same( 'another letter case is the same wishlist', [ [ $option ], [ wish( 102 ) ] ], [ wishlist_options(), fh_t_stored( $option ) ] );
same( 'it can be emptied', [ true, [] ], [ save_wishlist( LAGOON, [] )->ok, fh_t_stored( $option ) ] );

section( 'Last Call: only fish of the pool, each once' );
lastcall_world();
save_wishlist( LAGOON, [ wish( 999, 1 ), wish( 101, 2, 999 ), wish( 102, 3, 101 ), wish( 101, 4 ), 'x', 7, null, wish( 0 ), wish( 201 ) ] );
same( 'others dropped, an alternative to a dropped fish stands on its own', [ wish( 101, 2 ), wish( 102, 3, 101 ) ], fh_t_stored( $option ) );
$many = [];
for ( $i = 0; $i < 5000; $i++ ) {
    $many[] = wish( [ 101, 102, 103, 5000 + $i ][ $i % 4 ], $i + 1 );
}
save_wishlist( LAGOON, $many );
same( 'never longer than the pool', [ 101, 102, 103 ], array_column( fh_t_stored( $option ), 'fish_id' ) );

section( 'Last Call: refused, and nothing written' );
$refused = function ( $label, $batch, $message ) {
    $sent = save_wishlist( $batch, [ wish( 101 ) ] );
    same( $label, [ false, $message, [] ], [ $sent->ok, $sent->data['message'], wishlist_options() ] );
};
lastcall_world();
$refused( 'a batch that is not in the list', 'Old Pier', 'This batch is not taking wishlists.' );
$refused( 'no batch', '', 'No batch specified.' );
foreach ( [ 'open_ordering', 'verification', 'casino', 'invoicing' ] as $stage ) {
    lastcall_world( 3600, $stage );
    $refused( "stage {$stage}", LAGOON, 'This batch is not taking wishlists.' );
}
lastcall_world( -60 );
$refused( 'after the deadline', LAGOON, 'The wishlist window has closed.' );
lastcall_world( null );
$refused( 'no deadline set (the page shows the window closed)', LAGOON, 'The wishlist window has closed.' );
lastcall_world();
$GLOBALS['fh_t']['options']['fishotel_lastcall_results_sample-lagoon-feb'] = [ 'run_at' => 1, 'rounds' => 2, 'picks' => [] ];
$refused( 'after the draft ran', LAGOON, 'The wishlist window has closed.' );
lastcall_world();
same( 'a list that is not a list', 'Invalid wishlist data.', save_wishlist( LAGOON, '"x"' )->data['message'] );
$_POST = [];

section( 'Last Call: a wishlist saved before the update' );
require_once dirname( __DIR__ ) . '/includes/class-hotel-program.php';
class FH_T_Draft {
    use FisHotel_HotelProgram;
    public function pick( ...$a ) { return $this->last_call_find_pick( ...$a ); }
}
$old = [ wish( 999, 1 ), wish( 102, 2, 999 ) ];
lastcall_world();
$GLOBALS['fh_t']['options'][ $option ] = $old;
$pick = ( new FH_T_Draft() )->pick( get_option( $option ), [ 102 => [ 'name' => 'Test Fish 102', 'remaining_qty' => 1 ] ], [] );
same( 'the draft reads it as before', 102, $pick['fish_id'] ?? null );
save_wishlist( 'nowhere', [ wish( 101 ) ] );
same( 'and a refused save leaves it alone', $old, fh_t_stored( $option ) );

section( 'The other customer actions that take a batch name' );
lastcall_world();
$seen = function ( $name ) { return fh_t_ajax( 'ajax_mark_lastcall_seen', [ 'nonce' => 'nonce-fishotel_lastcall_nonce', 'batch_name' => $name ] )->ok; };
same( 'the "results seen" mark is kept for a saved batch only', [ true, false, false ], [ $seen( 'sample lagoon FEB' ), $seen( 'Old Pier' ), $seen( '' ) ] );
same( 'under the one key the page reads', [ 'fishotel_lastcall_seen_reveal_sample-lagoon-feb' ], array_values( array_filter( array_column( $GLOBALS['fh_um']['rows'], 'meta_key' ), function ( $k ) { return 0 === strpos( $k, 'fishotel_lastcall_seen' ); } ) ) );
lastcall_world( null, 'verification' );
$queue = [ 'species' => [ 101 => [ 'name' => 'Test Fish 101', 'graduated_qty' => 1, 'queue' => [
    [ 'user_id' => 7, 'status' => 'pending', 'requested_qty' => 1 ],
    [ 'user_id' => 8, 'status' => 'pending', 'requested_qty' => 1 ],
] ] ] ];
$GLOBALS['fh_t']['options']['fishotel_verification_queue_sample-lagoon-feb'] = $queue;
$GLOBALS['fh_t']['options']['fishotel_verification_queue_old-pier']          = $queue;
$answer = function ( $name ) { return fh_t_ajax( 'ajax_verification_pass', [ 'nonce' => 'nonce-fishotel_verification_nonce', 'batch_name' => $name, 'fish_id' => 101 ] ); };
same( 'Accept / Pass: a batch that is not in the list has no queue', [ false, 'no_queue' ], [ $answer( 'Old Pier' )->ok, $answer( 'Old Pier' )->data ] );
same( 'Accept / Pass: the next customer reads the saved name', [ true, [ LAGOON ] ], [ $answer( 'sample LAGOON feb' )->ok, $GLOBALS['fh_t']['notified'] ?? [] ] );

finish();
