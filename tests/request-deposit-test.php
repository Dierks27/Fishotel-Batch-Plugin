<?php
/**
 * The deposit of a group order comes back once, and only what is owed (10.42.1).
 *
 *   php tests/request-deposit-test.php
 *
 * The real submit and remove actions run on stand-in posts and a stand-in
 * wp_usermeta: the deposit returns when the customer's last request for the
 * batch is emptied, only while a paid record exists, the amount taken, one time.
 *
 * CLI only. Every name, amount and id is invented.
 */

if ( 'cli' !== PHP_SAPI ) {
    exit;
}
require __DIR__ . '/lib/request-stubs.php';

const LAGOON = 'Sample Lagoon Feb';
const HARBOR = 'Test Harbor Mar';

function balance() { wp_cache_delete( 7, 'user_meta' ); return (float) get_user_meta( 7, '_fishotel_deposit_balance', true ); }
function records() { wp_cache_delete( 7, 'user_meta' ); $r = get_user_meta( 7, '_fishotel_paid_deposits', true ); return is_array( $r ) ? array_keys( $r ) : []; }
function history() { wp_cache_delete( 7, 'user_meta' ); $h = get_user_meta( 7, '_fishotel_wallet_history', true ); return is_array( $h ) ? $h : []; }
function stock( $fish ) { return (int) get_post_meta( $fish, '_stock', true ); }
/** Send a request for these fish; returns its id. */
function submit( $batch, array $fish ) {
    $cart = [];
    foreach ( $fish as $id => $qty ) {
        $cart[] = [ 'batch_id' => $id, 'qty' => $qty ];
    }
    $sent = fh_t_ajax( 'ajax_submit_requests', [ 'nonce' => 'nonce-fishotel_batch_ajax', 'batch_name' => $batch, 'cart_items' => json_encode( $cart ) ] );
    if ( ! $sent->ok ) {
        throw new Exception( 'submit refused: ' . json_encode( $sent->data ) );
    }
    return max( array_keys( $GLOBALS['fh_posts'] ) );
}
/** The gate page's × button. */
function remove_item( $request, $fish, $nonce = 'nonce-fishotel_batch_ajax' ) {
    return fh_t_ajax( 'ajax_remove_request_item', [ 'nonce' => $nonce, 'request_id' => $request, 'batch_id' => $fish ] );
}
/** The Custom Orders page's Remove Fish button. */
function remove_line( $request, $index = 0, $nonce = 'nonce-fishotel_batch_ajax' ) {
    return fh_t_ajax( 'ajax_remove_from_order', [ 'nonce' => $nonce, 'request_id' => $request, 'fish_index' => $index ] );
}
/** Empty a one-fish request with either button. */
function clear_request( $how, $request, $fish ) { return 'item' === $how ? remove_item( $request, $fish ) : remove_line( $request ); }

const BACK    = 'Fish removed and stock restored. Deposit refunded to wallet.';
const NOTHING = 'Fish removed and stock restored.';

foreach ( [ 'item' => 'the gate page button', 'line' => 'the Custom Orders button' ] as $how => $name ) {
    section( "One request, emptied with {$name}" );
    fh_t_request_world();
    $r = submit( LAGOON, [ 101 => 2 ] );
    same( 'the deposit is taken and written down', [ 60.0, [ 'sample-lagoon-feb' ], 8 ], [ balance(), records(), stock( 101 ) ] );
    $sent = clear_request( $how, $r, 101 );
    same( 'the answer says it came back', [ true, [ 'message' => BACK, 'deposit_refunded' => true ] ], [ $sent->ok, $sent->data ] );
    same( 'the amount taken is back, the record is gone, the stock is back', [ 100.0, [], 10 ], [ balance(), records(), stock( 101 ) ] );
    $h = history();
    same( 'one wallet history line', [ 1, 40.0, 'Deposit returned: ' . LAGOON, 0 ], [ count( $h ), $h[0]['amount'] ?? null, $h[0]['reason'] ?? null, $h[0]['admin_id'] ?? null ] );
    same( 'the request is ' . ( 'item' === $how ? 'gone' : 'kept, empty' ), 'item' === $how ? null : '[]', 'item' === $how ? get_post( $r ) : get_post_meta( $r, '_cart_items', true ) );
    foreach ( [ 'item', 'line' ] as $again ) {
        $sent = clear_request( $again, $r, 101 );
        check( "sent again ({$again}): no deposit in the answer", empty( $sent->data['deposit_refunded'] ) );
    }
    same( 'and nothing more came back', [ 100.0, [], 10, 1 ], [ balance(), records(), stock( 101 ), count( history() ) ] );
}

section( 'A request that still holds fish returns nothing' );
fh_t_request_world();
$r    = submit( LAGOON, [ 101 => 1, 102 => 1 ] );
$sent = remove_line( $r, 0 );
same( 'one of two fish', [ NOTHING, false, 60.0, [ 'sample-lagoon-feb' ] ], [ $sent->data['message'], $sent->data['deposit_refunded'], balance(), records() ] );
same( 'the total follows', 20.0, (float) get_post_meta( $r, '_total', true ) );
remove_item( $r, 102 );
same( 'the other one', [ 100.0, [] ], [ balance(), records() ] );

foreach ( [ [ 'item', 'item' ], [ 'item', 'line' ], [ 'line', 'item' ], [ 'line', 'line' ] ] as $pair ) {
    section( 'Two requests in one batch, emptied one after the other: ' . implode( ' then ', $pair ) );
    fh_t_request_world();
    $a = submit( LAGOON, [ 101 => 1 ] );
    $b = submit( LAGOON, [ 102 => 1 ] );
    same( 'one deposit covers both', 60.0, balance() );
    $sent = clear_request( $pair[0], $a, 101 );
    same( 'the first one: nothing back, the record stays', [ NOTHING, false, 60.0, [ 'sample-lagoon-feb' ] ], [ $sent->data['message'], $sent->data['deposit_refunded'], balance(), records() ] );
    clear_request( $pair[0], $a, 101 );
    same( 'the first one again: still nothing', [ 60.0, [ 'sample-lagoon-feb' ] ], [ balance(), records() ] );
    $sent = clear_request( $pair[1], $b, 102 );
    same( 'the last one: the amount taken, the record is gone', [ BACK, true, 100.0, [] ], [ $sent->data['message'], $sent->data['deposit_refunded'], balance(), records() ] );
    clear_request( $pair[1], $b, 102 );
    clear_request( $pair[0], $a, 101 );
    same( 'both again: nothing more', [ 100.0, [], 1 ], [ balance(), records(), count( history() ) ] );
}

section( 'A new request after the deposit came back takes it again' );
fh_t_request_world();
remove_item( submit( LAGOON, [ 101 => 1 ] ), 101 );
$r = submit( LAGOON, [ 101 => 1 ] );
same( 'taken', [ 60.0, [ 'sample-lagoon-feb' ] ], [ balance(), records() ] );
remove_line( $r );
same( 'and back', [ 100.0, [] ], [ balance(), records() ] );

section( 'No record: nothing was taken, nothing comes back' );
foreach ( [ 'item', 'line' ] as $how ) {
    fh_t_request_world();
    $r = submit( LAGOON, [ 101 => 1 ] );
    update_user_meta( 7, '_fishotel_paid_deposits', [] );
    $sent = clear_request( $how, $r, 101 );
    same( $how, [ NOTHING, false, 60.0, 0 ], [ $sent->data['message'], $sent->data['deposit_refunded'], balance(), count( history() ) ] );
}

foreach ( [ 'item', 'line' ] as $how ) {
    fh_t_request_world();
    $r = submit( LAGOON, [ 101 => 1 ] );
    update_user_meta( 7, '_fishotel_paid_deposits', [] );
    $sent = fh_t_ajax( 'ajax_check_balance', [ 'nonce' => 'nonce-fishotel_batch_ajax', 'batch_name' => LAGOON ] );
    same( "{$how}: a request without a record still counts as covered", [ true, [ 'sample-lagoon-feb' ] ], [ $sent->data['already_paid'], records() ] );
    $sent = clear_request( $how, $r, 101 );
    same( "{$how}: and emptied, nothing comes back", [ false, 60.0, [], 0 ], [ $sent->data['deposit_refunded'], balance(), records(), count( history() ) ] );
}
fh_t_request_world();
submit( LAGOON, [ 101 => 1 ] );
( new FH_T_Requests() )->run_private( 'write_deposit_record', 7, LAGOON, [ 'amount' => 0.0, 'manual' => false ], true );
same( 'a record of an amount taken is never replaced by one found later', 40.0, get_user_meta( 7, '_fishotel_paid_deposits', true )['sample-lagoon-feb']['amount'] );

section( 'Marked paid by hand (amount 0): the amount set for the batch, once' );
foreach ( [ 'item', 'line' ] as $how ) {
    fh_t_request_world();
    ( new FH_T_Requests() )->run_private( 'mark_deposit_paid', 7, LAGOON, 0, 0, true );
    $r = submit( LAGOON, [ 101 => 1 ] );
    same( "{$how}: the request takes nothing", 100.0, balance() );
    $sent = clear_request( $how, $r, 101 );
    clear_request( $how, $r, 101 );
    same( "{$how}: 40 back, one time", [ true, 140.0, [] ], [ $sent->data['deposit_refunded'], balance(), records() ] );
}

foreach ( [ 'item', 'line' ] as $how ) {
    // A record the plugin wrote by itself up to 10.42: amount 0, not marked by hand, nothing else to tell.
    fh_t_request_world();
    $a = submit( LAGOON, [ 101 => 1 ] );
    $b = submit( LAGOON, [ 102 => 1 ] );
    wp_delete_post( $a );
    update_user_meta( 7, '_fishotel_deposit_balance', 100 );
    update_user_meta( 7, '_fishotel_paid_deposits', [ 'sample-lagoon-feb' => [ 'amount' => 0.0, 'date' => '2026-01-05 10:00:00', 'order_id' => 0, 'manual' => false, 'notes' => '' ] ] );
    $sent = clear_request( $how, $b, 102 );
    same( "{$how}: amount 0 and not marked by hand: nothing comes back", [ NOTHING, false, 100.0, [], 0 ], [ $sent->data['message'], $sent->data['deposit_refunded'], balance(), records(), count( history() ) ] );
}

section( 'The deposit setting changed in between: the amount taken comes back' );
fh_t_request_world();
$r = submit( LAGOON, [ 101 => 1 ] );
$GLOBALS['fh_t']['options']['fishotel_batch_deposit_amounts']['sample-lagoon-feb'] = 75.0;
remove_line( $r );
same( 'back to where it was', 100.0, balance() );

section( 'Another batch, another customer and an empty request do not count' );
fh_t_request_world();
$a = submit( LAGOON, [ 101 => 1 ] );
$b = submit( HARBOR, [ 201 => 1 ] );
fh_t_post( 800, 'fish_request', [ '_customer_id' => 8, '_batch_name' => LAGOON, '_cart_items' => '[{"batch_id":102,"qty":1,"price":20}]' ] );
fh_t_post( 801, 'fish_request', [ '_customer_id' => 7, '_batch_name' => LAGOON, '_cart_items' => '[]' ] );
fh_t_post( 802, 'fish_request', [ '_customer_id' => 7, '_batch_name' => LAGOON, '_cart_items' => '[{"batch_id":102,"qty":1,"price":20}]' ], '', 'trash' );
remove_item( $a, 101 );
same( 'the first batch\'s deposit is back, the other batch keeps its own', [ 70.0, [ 'test-harbor-mar' ] ], [ balance(), records() ] );
remove_item( $b, 201 );
same( 'then the other one', [ 100.0, [] ], [ balance(), records() ] );

section( 'Names that differ only in letter case are one batch' );
fh_t_request_world();
$a = submit( LAGOON, [ 101 => 1 ] );
fh_t_post( 800, 'fish_request', [ '_customer_id' => 7, '_batch_name' => 'SAMPLE lagoon feb', '_cart_items' => '[{"batch_id":102,"qty":1,"price":20}]' ] );
remove_item( $a, 101 );
same( 'the other request still needs the deposit', [ 60.0, [ 'sample-lagoon-feb' ] ], [ balance(), records() ] );
remove_line( 800 );
same( 'and gives it back when it is emptied', [ 100.0, [] ], [ balance(), records() ] );

// The customer's lock keeps two requests apart (tests/customer-lock-test.php). From here to the
// refusals the database gives that lock to everybody: what the compared writes do on their own.
$GLOBALS['fh_lock']['hold'] = false;

section( 'Two requests of the browser at the same moment' );
fh_t_request_world();
$r    = submit( LAGOON, [ 101 => 1 ] );
$twin = null;
$GLOBALS['fh_um']['before_update'] = function () use ( $r, &$twin ) {
    // The same removal, sent twice: the twin read the request before it was emptied.
    update_post_meta( $r, '_cart_items', '[{"batch_id":101,"qty":1,"price":20}]' );
    $twin = remove_line( $r );
};
$first = remove_line( $r );
same( 'exactly one of the two says the deposit came back', [ false, true ], [ $first->data['deposit_refunded'], $twin->data['deposit_refunded'] ] );
same( 'and it came back once', [ 100.0, [], 1 ], [ balance(), records(), count( history() ) ] );

fh_t_request_world();
$r = submit( LAGOON, [ 101 => 1 ] );
$GLOBALS['fh_um']['before_update'] = function () {
    $h = new FH_T_Requests();
    $h->run_private( 'mark_deposit_paid', 7, HARBOR, 30.0, 0, false );
};
$sent = remove_item( $r, 101 );
same( 'another batch marked paid in between: ours comes back, theirs stays', [ true, 100.0, [ 'test-harbor-mar' ] ], [ $sent->data['deposit_refunded'], balance(), records() ] );

fh_t_request_world();
$r = submit( LAGOON, [ 101 => 1 ] );
get_user_meta( 7, '_fishotel_paid_deposits', true ); // read at the start of a slow request …
$old = $GLOBALS['fh_um']['cache'];
remove_item( $r, 101 );
$GLOBALS['fh_um']['cache'] = $old;                    // … which still remembers it
( new FH_T_Requests() )->run_private( 'mark_deposit_paid', 7, HARBOR, 30.0, 0, false );
same( 'a record that was taken away is not written back by a slower request', [ 'test-harbor-mar' ], records() );

fh_t_request_world();
$r = submit( LAGOON, [ 101 => 1 ] );
$n = 0;
$GLOBALS['fh_um']['before_update'] = $spend = function ( $q ) use ( &$n, &$spend ) {
    // Let the record go first; the balance changes under the return.
    if ( 0 === strpos( (string) $q[1][2], 'a:' ) ) {
        $GLOBALS['fh_um']['before_update'] = $spend;
        return;
    }
    if ( 0 === $n++ ) {
        update_user_meta( 7, '_fishotel_deposit_balance', 10 );
    }
};
remove_item( $r, 101 );
same( 'the return is added to the balance as it is then, not as it was read', [ 1, 50.0 ], [ $n, balance() ] );
$GLOBALS['fh_um']['before_update'] = null;

section( 'A new request while the last one is being emptied' );
/** Run $work in another request just before the $nth fresh read of the paid records or the balance (a submit reads the records once before it writes). */
function before_read( $nth, $key, callable $work ) {
    $GLOBALS['fh_um']['before_read'] = $hook = function ( $q ) use ( &$nth, $key, $work, &$hook ) {
        if ( $q[1][1] === $key && 0 === --$nth ) {
            fh_t_other_request( $work );
            return;
        }
        $GLOBALS['fh_um']['before_read'] = $hook;
    };
}
foreach ( [ 'item', 'line' ] as $how ) {
    fh_t_request_world();
    $a = submit( LAGOON, [ 101 => 1 ] );
    $b = null;
    before_read( 1, '_fishotel_paid_deposits', function () use ( &$b ) { $b = submit( LAGOON, [ 102 => 1 ] ); } );
    $sent = clear_request( $how, $a, 101 );
    check( "{$how}: the new request is there", null !== $b );
    same( "{$how}: it is covered: nothing back, the record stays", [ NOTHING, false, 60.0, [ 'sample-lagoon-feb' ], 0 ], [ $sent->data['message'], $sent->data['deposit_refunded'], balance(), records(), count( history() ) ] );
    clear_request( $how, $b, 102 );
    same( "{$how}: emptied too, the deposit comes back once", [ 100.0, [], 1 ], [ balance(), records(), count( history() ) ] );
}

fh_t_request_world();
$a = submit( LAGOON, [ 101 => 1 ] );
// The new request saw the record and is saved after the deposit went back: it settles its own.
$GLOBALS['fh_um']['before_insert'] = function () use ( $a ) { fh_t_other_request( function () use ( $a ) { remove_line( $a ); } ); };
$b = submit( LAGOON, [ 102 => 1 ] );
same( 'saved after the deposit went back: the deposit is taken for it', [ 60.0, [ 'sample-lagoon-feb' ] ], [ balance(), records() ] );
remove_line( $b );
same( 'and comes back', [ 100.0, [] ], [ balance(), records() ] );

fh_t_request_world();
$a = submit( LAGOON, [ 101 => 1 ] );
$b = null;
before_read( 1, '_fishotel_paid_deposits', function () use ( &$b ) {
    $b = submit( LAGOON, [ 102 => 1 ] );
    // It is emptied again while the first one has the record in hand.
    before_read( 1, '_fishotel_paid_deposits', function () use ( $b ) { remove_line( $b ); } );
} );
remove_line( $a );
same( 'the new one emptied meanwhile: the deposit still comes back, once', [ 100.0, [], 1 ], [ balance(), records(), count( history() ) ] );

fh_t_request_world();
before_read( 2, '_fishotel_paid_deposits', function () { submit( LAGOON, [ 102 => 1 ] ); } );
submit( LAGOON, [ 101 => 1 ] );
same( 'two first requests at the same moment: one deposit, one record', [ 60.0, [ 'sample-lagoon-feb' ] ], [ balance(), records() ] );

fh_t_request_world();
before_read( 2, '_fishotel_paid_deposits', function () { ( new FH_T_Requests() )->run_private( 'mark_deposit_paid', 7, LAGOON, 0, 0, true ); } );
submit( LAGOON, [ 101 => 1 ] );
same( 'marked paid by hand at that moment: nothing is taken', [ 100.0, true ], [ balance(), get_user_meta( 7, '_fishotel_paid_deposits', true )['sample-lagoon-feb']['manual'] ] );

fh_t_request_world();
before_read( 2, '_fishotel_paid_deposits', function () { remove_line( max( array_keys( $GLOBALS['fh_posts'] ) ) ); } );
submit( LAGOON, [ 101 => 1 ] );
same( 'emptied before its record was written: the deposit does not stay taken', [ 100.0, [] ], [ balance(), records() ] );

section( 'The wallet balance is changed as it is in the database' );
fh_t_request_world();
$a = submit( LAGOON, [ 101 => 1 ] );
before_read( 2, '_fishotel_paid_deposits', function () use ( $a ) { remove_line( $a ); } );
submit( HARBOR, [ 201 => 1 ] );
same( 'a deposit that comes back during a request for another batch is kept', [ 70.0, [ 'test-harbor-mar' ] ], [ balance(), records() ] );
fh_t_request_world();
get_user_meta( 7, '_fishotel_deposit_balance', true );
fh_t_other_request( function () { update_user_meta( 7, '_fishotel_deposit_balance', 130 ); } );
( new FH_T_Requests() )->run_private( 'update_user_deposit_balance', 7, -30.0 );
same( 'any change adds to what is there now', 100.0, balance() );
$GLOBALS['fh_um']['rows'] = [];
( new FH_T_Requests() )->run_private( 'update_user_deposit_balance', 7, 12.5 );
same( 'a customer without a balance yet', 12.5, balance() );

section( 'What the two actions refuse, as before' );
$GLOBALS['fh_lock']['hold'] = true;
fh_t_request_world();
$r = submit( LAGOON, [ 101 => 1 ] );
same( 'a wrong nonce', [ 'bad nonce', 'bad nonce' ], [ remove_line( $r, 0, 'x' )->data, remove_item( $r, 101, 'x' )->data ] );
$sent = remove_line( $r, 5 );
same( 'a line that is not there: the same answer, nothing changed', [ true, NOTHING, false, 60.0, 9 ], [ $sent->ok, $sent->data['message'], $sent->data['deposit_refunded'], balance(), stock( 101 ) ] );
same( 'a fish that is not there', 'Item not found.', remove_item( $r, 102 )->data['message'] );
$GLOBALS['fh_t']['user'] = 8;
same( 'another customer\'s request', [ 'Invalid request.', 'Invalid request.' ], [ remove_line( $r )->data['message'], remove_item( $r, 101 )->data['message'] ] );
$GLOBALS['fh_t']['user'] = 0;
check( 'nobody logged in', ! remove_line( $r )->ok && ! remove_item( $r, 101 )->ok );
$GLOBALS['fh_t']['user'] = 7;
same( 'nothing moved', [ 60.0, [ 'sample-lagoon-feb' ], 9 ], [ balance(), records(), stock( 101 ) ] );

section( 'The source' );
$ajax = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-ajax.php' );
same( 'both remove actions use the one shared function', 2, substr_count( $ajax, '$this->return_deposit_when_last_request_empties(' ) );

finish();
