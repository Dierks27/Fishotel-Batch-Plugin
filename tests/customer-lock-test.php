<?php
/**
 * One customer, one money action at a time (10.42.1).
 *
 *   php tests/customer-lock-test.php
 *
 * The real actions run on stand-in posts, user meta and a stand-in for the
 * database's named lock (tests/lib/request-stubs.php). A second request of the
 * same customer is started in the middle of the first one: it waits for the lock
 * and then decides on what the first one left, or its wait is over and it
 * changes nothing. Every request is checked to hold no lock when it answers.
 *
 * CLI only (PHP 8.1 or newer: the second request is a Fiber). Every name, amount and id is invented.
 */

if ( 'cli' !== PHP_SAPI ) {
    exit;
}
require __DIR__ . '/lib/request-stubs.php';

class FH_T_Ended extends Exception {}
function wp_redirect( $url ) { throw new FH_T_Ended( 'redirect' ); }
function wp_die( $text = '' ) { throw new FH_T_Ended( $text ); }
function wp_get_referer() { return ''; }
function get_userdata( $id ) { return (object) [ 'display_name' => 'Test Customer ' . $id, 'user_email' => 'c' . $id . '@example.test' ]; }
function wp_schedule_single_event( $time, $hook, $args = [] ) { $GLOBALS['fh_t']['later'][] = [ $hook, $args ]; return true; }
function wc_get_order_statuses() { return [ 'wc-pending' => 'Pending' ]; }
function wc_create_order( $args ) {
    $o              = new FH_T_Shop_Order( 5000 + count( $GLOBALS['fh_t']['orders'] ), $args['status'] );
    $o->customer_id = $args['customer_id'];
    return $o;
}
class FH_T_Order_Line {
    public $data = [];
    public function __call( $name, $args ) { $this->data[ preg_replace( '/^set_/', '', $name ) ] = $args[0]; }
}
class WC_Order_Item_Product extends FH_T_Order_Line {}
class WC_Order_Item_Shipping extends FH_T_Order_Line {}
class WC_Order_Item_Fee extends FH_T_Order_Line {}
/** An order as each request loads it: its own copy of what is stored. */
class FH_T_Shop_Order extends WC_Order {
    public static $stored = [];
    public function read_meta_data( $force = false ) { $this->meta = self::$stored[ $this->id ] ?? []; }
    public function save() { self::$stored[ $this->id ] = $this->meta; return parent::save(); }
    public function add_item( $item ) { $this->items[] = $item; }
    public function set_total( $total ) { $this->total = $total; }
    public function calculate_taxes() {}
}
fh_t_load( [ 'class-order-meta.php', 'class-us-dates.php', 'class-admin.php', 'class-woocommerce.php' ] );
class FH_T_Shop {
    use FisHotel_Helpers;
    use FisHotel_Ajax;
    use FisHotel_Admin;
    use FisHotel_WooCommerce;
    public function run_private( $method, ...$args ) { return $this->$method( ...$args ); }
}

const LAGOON = 'Sample Lagoon Feb';
const HARBOR = 'Test Harbor Mar';
const NONCE  = 'nonce-fishotel_batch_ajax';
const BUSY   = 'Please try again in a moment.';

/** What the database holds for customer 7, read past every cache. */
function rows_of( $key ) {
    return array_values( array_map( function ( $r ) { return maybe_unserialize( $r['meta_value'] ); }, array_filter( $GLOBALS['fh_um']['rows'], function ( $r ) use ( $key ) {
        return 7 === $r['user_id'] && $key === $r['meta_key'];
    } ) ) );
}
function balances() { return array_map( 'floatval', rows_of( '_fishotel_deposit_balance' ) ); }
function records() { return array_map( function ( $r ) { return array_map( function ( $x ) { return $x['amount']; }, $r ); }, rows_of( '_fishotel_paid_deposits' ) ); }
function stock( $fish ) { return (int) $GLOBALS['fh_posts'][ $fish ]['meta']['_stock']; }
function requests() { return array_values( array_filter( array_keys( $GLOBALS['fh_posts'] ), function ( $id ) { return 'fish_request' === $GLOBALS['fh_posts'][ $id ]['post']->post_type; } ) ); }
function everything() { return serialize( [ $GLOBALS['fh_um']['rows'], $GLOBALS['fh_posts'], FH_T_Shop_Order::$stored ] ); }
/** A world where the customer has no record row, and only a balance row when $balance is a number. */
function world( $balance = 100 ) {
    fh_t_request_world();
    $GLOBALS['fh_um']['rows'] = [];
    if ( null !== $balance ) {
        update_user_meta( 7, '_fishotel_deposit_balance', $balance );
    }
    $GLOBALS['fh_lock']         = [ 'held' => [], 'wait' => true, 'refused' => 0, 'waiting' => [], 'asked' => [] ] + $GLOBALS['fh_lock'];
    $GLOBALS['fh_t']['later']   = [];
    $GLOBALS['fh_t']['orders']  = [];
    FH_T_Shop_Order::$stored    = [];
    foreach ( [ 'before_add', 'before_read', 'before_update', 'before_insert' ] as $hook ) {
        $GLOBALS['fh_um'][ $hook ] = null;
    }
}
function submit( $batch, $fish, $qty = 1 ) {
    return fh_t_ajax( 'ajax_submit_requests', [ 'nonce' => NONCE, 'batch_name' => $batch, 'cart_items' => json_encode( [ [ 'batch_id' => $fish, 'qty' => $qty ] ] ) ] );
}
function remove_item( $request, $fish ) { return fh_t_ajax( 'ajax_remove_request_item', [ 'nonce' => NONCE, 'request_id' => $request, 'batch_id' => $fish ] ); }
function remove_line( $request, $index = 0, $fish = null ) {
    return fh_t_ajax( 'ajax_remove_from_order', [ 'nonce' => NONCE, 'request_id' => $request, 'fish_index' => $index ] + ( null === $fish ? [] : [ 'batch_id' => $fish ] ) );
}
/** A staff page's action: how it ended ('redirect', or what it says). */
function staff( $method, $nonce, array $fields ) {
    $could                   = $GLOBALS['fh_t']['can'];
    $GLOBALS['fh_t']['can'] = true;
    $_GET                    = $_POST = $fields + [ '_wpnonce' => 'nonce-' . $nonce ];
    $GLOBALS['fh_um']['cache'] = [];
    $GLOBALS['fh_pc']          = [ 'meta' => [], 'queries' => [] ];
    try {
        return fh_t_as_request( function () use ( $method ) {
            try {
                ( new FH_T_Shop() )->$method();
            } catch ( FH_T_Ended $end ) {
                return $end->getMessage();
            }
            return 'nothing';
        }, $method );
    } finally {
        $GLOBALS['fh_t']['can'] = $could;
    }
}
/** WooCommerce announces that the order was paid. */
function paid( $id, array $items, $batch = '' ) {
    $o              = new FH_T_Shop_Order( $id, 'processing', FH_T_Shop_Order::$stored[ $id ] ?? ( $batch ? [ '_deposit_batch_name' => $batch ] : [] ) );
    $o->customer_id = 7;
    $o->items       = $items;
    FH_T_Shop_Order::$stored[ $id ] = FH_T_Shop_Order::$stored[ $id ] ?? $o->meta;
    return fh_t_as_request( function () use ( $id ) { ( new FH_T_Shop() )->credit_wallet_on_payment( $id ); return true; } );
}
class FH_T_Refill { public $total; public function __construct( $t ) { $this->total = $t; } public function get_product_id() { return 31985; } public function get_name() { return 'Wallet Refill'; } public function get_total() { return $this->total; } }
/** Start $work as another request at a point of the next action: 'before_add', 'before_update', 'before_insert' (each once), on this meta key. */
function in_between( $point, callable $work, $key = null ) {
    $box = (object) [ 'other' => null ];
    $GLOBALS['fh_um'][ $point ] = $hook = function ( $at = null ) use ( $point, $work, $key, $box, &$hook ) {
        if ( null !== $key && $at !== $key ) {
            $GLOBALS['fh_um'][ $point ] = $hook;
            return;
        }
        $box->other = fh_t_meanwhile( $work );
    };
    return $box;
}
function said( $sent ) { return $sent ? ( $sent->data['message'] ?? $sent->data ) : null; }

section( 'A customer\'s first deposit: two submits for one batch at the same moment' );
world();
$b = in_between( 'before_add', function () { return submit( LAGOON, 102 ); }, '_fishotel_paid_deposits' );
$a = submit( LAGOON, 101 );
check( 'the other one waits', $b->other && $b->other->waited );
fh_t_let_others_finish();
same( 'both are saved, the second without a deposit', [ 'Request saved and stock reserved.', 'Request saved and stock reserved. (No additional deposit charged)' ], [ said( $a ), said( $b->other->answer ) ] );
same( 'one record row, one deposit taken', [ [ [ 'sample-lagoon-feb' => 40.0 ] ], [ 60.0 ], 2, 9, 9 ], [ records(), balances(), count( requests() ), stock( 101 ), stock( 102 ) ] );
foreach ( requests() as $r ) { remove_line( $r ); }
same( 'emptied: everything is back', [ [ [] ], [ 100.0 ], 10, 10 ], [ records(), balances(), stock( 101 ), stock( 102 ) ] );

world();
$b = in_between( 'before_update', function () { return submit( LAGOON, 102 ); } ); // the record is written, the balance read
submit( LAGOON, 101 );
fh_t_let_others_finish();
same( 'cut in between reading and writing the balance: the same end', [ true, [ [ 'sample-lagoon-feb' => 40.0 ] ], [ 60.0 ] ], [ $b->other->waited, records(), balances() ] );

section( 'Two submits for two batches' );
foreach ( [ 'before_insert', 'before_add', 'before_update' ] as $point ) {
    world( 40 );
    $b = in_between( $point, function () { return submit( HARBOR, 201 ); } );
    $a = submit( LAGOON, 101 );
    fh_t_let_others_finish();
    same( "money for one ({$point}): the second is refused as usual", [ true, true, false, 'Insufficient wallet balance. Please deposit $30.00 to reach the minimum.', true, 30.0 ],
        [ $b->other->waited, $a->ok, $b->other->answer->ok, said( $b->other->answer ), $b->other->answer->data['needs_payment'] ?? null, $b->other->answer->data['deposit_due'] ?? null ] );
    same( 'one deposit, one request, no stock held for the other', [ [ [ 'sample-lagoon-feb' => 40.0 ] ], [ 0.0 ], 1, 10 ], [ records(), balances(), count( requests() ), stock( 201 ) ] );
    world( 70 );
    in_between( $point, function () { return submit( HARBOR, 201 ); } );
    submit( LAGOON, 101 );
    fh_t_let_others_finish();
    same( "money for both ({$point}): both, in one record row", [ [ [ 'sample-lagoon-feb' => 40.0, 'test-harbor-mar' => 30.0 ] ], [ 0.0 ], 2 ], [ records(), balances(), count( requests() ) ] );
}

section( 'The last fish of its kind asked for twice' );
world();
$GLOBALS['fh_posts'][101]['meta']['_stock'] = 1;
$b = in_between( 'before_insert', function () { return submit( LAGOON, 101 ); } );
submit( LAGOON, 101 );
fh_t_let_others_finish();
same( 'the second reads the stock the first one left', [ 'Only 0 of "Test Fish 101" available (you requested 1). Please reload the page and try again.', 1, 0 ], [ said( $b->other->answer ), count( requests() ), stock( 101 ) ] );

section( 'The same removal sent twice at the same moment' );
foreach ( [ 'item', 'line' ] as $how ) {
    world();
    submit( LAGOON, 101, 3 );
    $r      = requests()[0];
    $remove = function () use ( $how, $r ) { return 'item' === $how ? remove_item( $r, 101 ) : remove_line( $r, 0, 101 ); };
    $b      = in_between( 'before_update', $remove );
    $a      = $remove();
    fh_t_let_others_finish();
    same( "{$how}: the stock comes back once, the deposit too", [ true, true, false, 10, [ 100.0 ], [ [] ] ],
        [ $b->other->waited, $a->data['deposit_refunded'], ! empty( $b->other->answer->data['deposit_refunded'] ), stock( 101 ), balances(), records() ] );
}
world();
fh_t_ajax( 'ajax_submit_requests', [ 'nonce' => NONCE, 'batch_name' => LAGOON, 'cart_items' => json_encode( [ [ 'batch_id' => 101, 'qty' => 1 ], [ 'batch_id' => 102, 'qty' => 1 ] ] ) ] );
$r = requests()[0];
remove_line( $r, 0, 101 );
$sent = remove_line( $r, 0, 101 );
same( 'a request with two fish: the same press again leaves the other fish alone', [ true, 'Fish removed and stock restored.', 10, 9, [ 60.0 ] ], [ $sent->ok, said( $sent ), stock( 101 ), stock( 102 ), balances() ] );

section( 'A submit and the last removal at the same moment' );
world();
submit( LAGOON, 101 );
$r = requests()[0];
$b = in_between( 'before_update', function () { return submit( LAGOON, 102 ); } );
$a = remove_line( $r );
fh_t_let_others_finish();
same( 'the removal first: the deposit comes back and is taken again for the new request', [ true, true, 'Request saved and stock reserved.', [ [ 'sample-lagoon-feb' => 40.0 ] ], [ 60.0 ], 10, 9 ],
    [ $b->other->waited, $a->data['deposit_refunded'], said( $b->other->answer ), records(), balances(), stock( 101 ), stock( 102 ) ] );
world();
submit( LAGOON, 101 );
$r = requests()[0];
$b = in_between( 'before_insert', function () use ( $r ) { return remove_line( $r ); } );
submit( LAGOON, 102 );
fh_t_let_others_finish();
same( 'the submit first: the new request needs the deposit, nothing comes back', [ true, false, [ [ 'sample-lagoon-feb' => 40.0 ] ], [ 60.0 ] ], [ $b->other->waited, $b->other->answer->data['deposit_refunded'], records(), balances() ] );
world();
fh_t_post( 800, 'fish_request', [ '_customer_id' => 7, '_batch_name' => LAGOON, '_cart_items' => '[{"batch_id":102,"qty":1,"price":20}]' ] );
$b = in_between( 'before_add', function () { return remove_line( 800 ); } );
fh_t_ajax( 'ajax_check_balance', [ 'nonce' => NONCE, 'batch_name' => LAGOON ] );
fh_t_let_others_finish();
same( 'a balance check while the request is emptied: no record is left behind', [ true, [ [] ], [ 100.0 ] ], [ $b->other->waited, records(), balances() ] );

section( 'The wait is over: nothing is changed' );
/** What an action says while another request of the customer keeps the lock, and whether anything changed. */
function while_busy( callable $work ) {
    $shop = new FH_T_Shop();
    return $shop->run_private( 'with_customer_lock', 7, function () use ( $work ) {
        $GLOBALS['fh_lock']['wait'] = false;
        $was   = everything();
        $other = fh_t_meanwhile( $work );
        $GLOBALS['fh_lock']['wait'] = true;
        return [ $other->answer, $was === everything() ];
    } );
}
world();
submit( LAGOON, 101 );
$r = requests()[0];
foreach ( [
    'submit'                        => function () { return submit( LAGOON, 102 ); },
    'the gate page\'s remove'       => function () use ( $r ) { return remove_item( $r, 101 ); },
    'the Custom Orders page\'s remove' => function () use ( $r ) { return remove_line( $r ); },
] as $name => $work ) {
    list( $sent, $same ) = while_busy( $work );
    same( $name, [ false, [ 'message' => BUSY ], true ], [ $sent->ok, $sent->data, $same ] );
}
$staff_actions = [
    'mark paid'         => function () { return staff( 'mark_deposit_paid_handler', 'mark_deposit_paid', [ 'user_id' => 7, 'batch' => HARBOR ] ); },
    'mark unpaid'       => function () { return staff( 'mark_deposit_unpaid_handler', 'mark_deposit_unpaid', [ 'user_id' => 7, 'batch' => LAGOON ] ); },
    'delete'            => function () { return staff( 'fully_delete_deposit_handler', 'fully_delete_deposit', [ 'user_id' => 7, 'batch' => LAGOON ] ); },
    'cancel'            => function () use ( $r ) { return staff( 'admin_cancel_request', 'cancel_request', [ 'request_id' => $r ] ); },
    'remove one fish'   => function () use ( $r ) { return staff( 'admin_remove_single_fish', 'remove_single_fish', [ 'request_id' => $r, 'fish_index' => 0 ] ); },
    'adjust the wallet' => function () { return staff( 'admin_adjust_wallet', 'adjust_wallet', [ 'user_id' => 7, 'amount' => '5', 'reason' => 'Test' ] ); },
];
foreach ( $staff_actions as $name => $work ) {
    same( "staff: {$name}", [ BUSY, true ], while_busy( $work ) );
}
FH_T_Shop_Order::$stored[900] = [];
same( 'a paid refill order', [ true, true ], while_busy( function () { return paid( 900, [ new FH_T_Refill( 25.0 ) ] ); } ) );
same( 'it is tried again in a minute', [ [ 'fishotel_credit_wallet_again', [ 900 ] ] ], $GLOBALS['fh_t']['later'] );
paid( 900, [ new FH_T_Refill( 25.0 ) ] );
same( 'and then it counts', [ 85.0 ], balances() );
check( 'every request asked for one and the same lock, at most 64 characters', 1 === count( array_unique( array_column( $GLOBALS['fh_lock']['asked'], 1 ) ) ) && strlen( $GLOBALS['fh_lock']['asked'][0][1] ) <= 64 );
check( 'a customer waits a few seconds, not longer', 5 === $GLOBALS['fh_lock']['asked'][0][2] );

section( 'The staff actions, each sent twice at the same moment' );
world();
submit( LAGOON, 101, 2 );
$r      = requests()[0];
$cancel = function () use ( $r ) { return staff( 'admin_cancel_request', 'cancel_request', [ 'request_id' => $r ] ); };
$b      = null;
( new FH_T_Shop() )->run_private( 'with_customer_lock', 7, function () use ( $cancel, &$b ) { $b = [ fh_t_meanwhile( $cancel ), fh_t_meanwhile( $cancel ) ]; return true; } );
fh_t_let_others_finish();
same( 'cancel: the stock comes back once; the deposit stays recorded, as before', [ 'redirect', 'redirect', 10, [ [ 'sample-lagoon-feb' => 40.0 ] ], [ 60.0 ] ], [ $b[0]->answer, $b[1]->answer, stock( 101 ), records(), balances() ] );
world( null );
$adjust = function () { return staff( 'admin_adjust_wallet', 'adjust_wallet', [ 'user_id' => 7, 'amount' => '12.5', 'reason' => 'Test' ] ); };
$b      = in_between( 'before_add', $adjust );
$adjust();
fh_t_let_others_finish();
same( 'a customer without a balance yet: one row, both amounts, two history lines', [ true, [ 25.0 ], 2 ], [ $b->other->waited, balances(), count( rows_of( '_fishotel_wallet_history' )[0] ) ] );
world();
staff( 'mark_deposit_paid_handler', 'mark_deposit_paid', [ 'user_id' => 7, 'batch' => HARBOR ] );
submit( LAGOON, 101 );
staff( 'mark_deposit_unpaid_handler', 'mark_deposit_unpaid', [ 'user_id' => 7, 'batch' => HARBOR ] );
same( 'mark paid and unpaid', [ [ 'sample-lagoon-feb' => 40.0 ] ], records() );
staff( 'fully_delete_deposit_handler', 'fully_delete_deposit', [ 'user_id' => 7, 'batch' => LAGOON ] );
same( 'delete: record and request gone, as before', [ [ [] ], [], [ 60.0 ] ], [ records(), requests(), balances() ] );

section( 'A paid refill order is credited once' );
world( 10 );
$pay = function () { return paid( 900, [ new FH_T_Refill( 25.0 ) ] ); };
( new FH_T_Shop() )->run_private( 'with_customer_lock', 7, function () use ( $pay, &$b ) { $b = [ fh_t_meanwhile( $pay ), fh_t_meanwhile( $pay ) ]; return true; } ); // both have read the order as not credited
fh_t_let_others_finish();
paid( 900, [ new FH_T_Refill( 25.0 ) ] );
same( 'announced twice at the same moment, and once more later', [ true, [ 35.0 ], 1 ], [ $b[0]->waited && $b[1]->waited, balances(), count( rows_of( '_fishotel_wallet_history' )[0] ) ] );
same( 'it is written down under no batch, so no request is covered by it', [ [ 'unknown-batch' => 25.0 ] ], records() );
submit( LAGOON, 101 );
same( 'and the deposit of a batch is still needed', 0, count( requests() ) );

section( 'The wallet spent on an invoice' );
function invoices() {
    $GLOBALS['fh_t']['can'] = true;
    $GLOBALS['fh_t']['options']['fishotel_batch_statuses'][ LAGOON ] = 'draft';
    $GLOBALS['fh_t']['options']['fishotel_lastcall_results_sample-lagoon-feb'] = [ 'picks' => [ [ 'user_id' => 7, 'fish_id' => 101, 'qty' => 2, 'fish_name' => 'Test Fish' ] ] ];
    $sent = fh_t_ajax_shop( 'ajax_generate_invoices', [ 'batch_name' => LAGOON, 'nonce' => 'nonce-fishotel_generate_invoices_nonce' ] );
    $GLOBALS['fh_t']['can'] = false;
    return $sent;
}
function fh_t_ajax_shop( $method, array $post ) {
    $_POST = $post;
    return fh_t_as_request( function () use ( $method ) { try { ( new FH_T_Shop() )->$method(); } catch ( FH_T_Json_Sent $sent ) { return $sent; } }, $method );
}
world( 70 );
$b     = in_between( 'before_update', function () { return submit( HARBOR, 201 ); } );
$sent  = invoices();
fh_t_let_others_finish();
$order = array_values( $GLOBALS['fh_t']['orders'] )[0] ?? null;
$fee   = array_values( array_filter( $order ? $order->items : [], function ( $i ) { return $i instanceof WC_Order_Item_Fee; } ) );
same( 'the credit on the invoice is what left the wallet; a submit at that moment is refused', [ true, true, -70.0, 15.0, [ 0.0 ], true, false ],
    [ $sent->ok, 1 === count( $fee ), $fee[0]->data['total'] ?? null, (float) $order->total, balances(), $b->other->waited, $b->other->answer->ok ] );
world( 70 );
list( $sent, $same ) = while_busy( 'invoices' );
$order = array_values( $GLOBALS['fh_t']['orders'] )[0] ?? null;
same( 'the wallet in use all the time: nothing is taken, the order is held and staff are told', [ true, 'on-hold', 85.0, [ 70.0 ], true ],
    [ $sent->ok, $order->status, (float) $order->total, balances(), false !== strpos( said( $sent ), 'the wallet was in use and was not changed for: Test Customer 7' ) ] );

section( 'The lock itself' );
world();
$shop = new FH_T_Shop();
$out  = $shop->run_private( 'with_customer_lock', 7, function () use ( $shop ) {
    return $shop->run_private( 'with_customer_lock', 7, function () { return count( fh_t_my_locks() ); } ) + count( fh_t_my_locks() );
} );
same( 'asked for twice by one request: the database is asked once, the outer call gives it back', [ 2, 1, [] ], [ $out, count( $GLOBALS['fh_lock']['asked'] ), $GLOBALS['fh_lock']['held'] ] );
try {
    $shop->run_private( 'with_customer_lock', 7, function () { throw new Exception( 'x' ); } );
} catch ( Exception $e ) {
    $out = $e->getMessage();
}
same( 'given back when the work fails', [ 'x', [] ], [ $out, $GLOBALS['fh_lock']['held'] ] );
$shop->run_private( 'with_customer_lock', 7, function () use ( $shop ) {
    $GLOBALS['fh_t']['other_customer'] = fh_t_meanwhile( function () { return ( new FH_T_Shop() )->run_private( 'with_customer_lock', 8, function () { return 'ran'; } ); } );
    return true;
} );
same( 'another customer does not wait', 'ran', $GLOBALS['fh_t']['other_customer']->answer );
get_user_meta( 7, '_fishotel_deposit_balance', true );
get_user_meta( 7, '_fishotel_paid_deposits', true );
get_post_meta( 101, '_stock', true );
fh_t_other_request( function () { submit( LAGOON, 101 ); } );
$read = function () use ( $shop ) {
    return [ $shop->run_private( 'get_user_deposit_balance', 7 ), array_keys( $shop->run_private( 'get_paid_deposits', 7 ) ), (int) $shop->run_private( 'fresh_post_meta', 101, '_stock' ) ];
};
same( 'inside it balance, records and stock come from the database, not from what was read before', [ 60.0, [ 'sample-lagoon-feb' ], 9 ], $shop->run_private( 'with_customer_lock', 7, $read ) );
$caught = '';
try {
    fh_t_as_request( function () { fh_t_get_lock( 'test', 5 ); return 1; }, 'a test' );
} catch ( Exception $e ) {
    $caught = $e->getMessage();
}
same( 'this test notices a request that answers with a lock in its hand', 'a test answered while it still holds a lock', $caught );

section( 'Every early answer gives the lock back (checked in each request above as well)' );
world( 10 );
submit( LAGOON, 101 );
submit( LAGOON, 201 );
submit( LAGOON, 101, 99 );
submit( 'No Such Batch', 101 );
remove_item( 4711, 101 );
remove_line( 4711 );
update_user_meta( 7, '_fishotel_deposit_balance', 100 );
submit( LAGOON, 101 );
remove_item( requests()[0], 102 );
remove_line( requests()[0], 9 );
same( 'no lock is left', [], $GLOBALS['fh_lock']['held'] );

finish();
