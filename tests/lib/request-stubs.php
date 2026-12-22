<?php
/**
 * Stand-in posts, users and wp_usermeta for the fish-request tests (10.42.1):
 * the plugin's real Helpers and Ajax traits run on them. User meta is a table of
 * rows behind a per-request cache, as in WordPress, and so are post meta and post
 * queries: a stale read, a write that compares the old value and another request
 * in between (fh_t_other_request()) can all be played. The database's named lock is
 * played too: another request (fh_t_meanwhile(), a PHP Fiber) that asks for a lock
 * somebody holds stops there and goes on when it is given back, or is told that the
 * wait is over. An action that answers while it still holds a lock is an error.
 * Not a test: it prints nothing when run on its own.
 *
 * Every name, amount and id is invented.
 */

if ( 'cli' !== PHP_SAPI ) {
    exit;
}
require_once __DIR__ . '/pickup-stubs.php';

function maybe_serialize( $v ) { return is_array( $v ) || is_object( $v ) ? serialize( $v ) : $v; }
function maybe_unserialize( $v ) { return is_string( $v ) && preg_match( '/^[aO]:\d+:/', $v ) ? unserialize( $v ) : $v; }
function wp_slash( $v ) { return $v; }
function sanitize_title( $v ) {
    $v = preg_replace( '/&.+?;/', '', strtolower( strip_tags( (string) $v ) ) );
    return trim( preg_replace( '/-+/', '-', preg_replace( '/\s+/', '-', preg_replace( '/[^a-z0-9 _-]/', '', str_replace( '.', '-', $v ) ) ) ), '-' );
}
function wp_json_encode( $v, $flags = 0 ) { return json_encode( $v, $flags ); }
function check_ajax_referer( $action, $field ) {
    if ( ! wp_verify_nonce( $_POST[ $field ] ?? '', $action ) ) {
        throw new FH_T_Json_Sent( false, 'bad nonce' );
    }
}

/* ── wp_usermeta: rows in the "database", and what this request has cached ── */
$GLOBALS['fh_um'] = [ 'rows' => [], 'cache' => [], 'next' => 1, 'before_update' => null, 'before_read' => null, 'updates' => 0 ];
/*
 * Named locks: name => [ owner, times ]. 'hold' false: the database gives a lock to everybody, so
 * only the writes that compare first keep two requests apart. 'wait' false: a wait is always over.
 */
$GLOBALS['fh_lock'] = [ 'held' => [], 'me' => 1, 'next' => 2, 'hold' => true, 'wait' => true, 'asked' => [], 'refused' => 0, 'waiting' => [] ];
function fh_t_get_lock( $name, $seconds ) {
    $l            = &$GLOBALS['fh_lock'];
    $l['asked'][] = [ $l['me'], $name, $seconds ];
    if ( ! $l['hold'] ) {
        return '1';
    }
    while ( isset( $l['held'][ $name ] ) && $l['held'][ $name ][0] !== $l['me'] ) {
        if ( ! $l['wait'] || ! Fiber::getCurrent() ) {
            $l['refused']++;
            return '0';
        }
        Fiber::suspend();
    }
    $l['held'][ $name ] = [ $l['me'], ( $l['held'][ $name ][1] ?? 0 ) + 1 ];
    return '1';
}
function fh_t_release_lock( $name ) {
    $l = &$GLOBALS['fh_lock'];
    if ( ! $l['hold'] ) {
        return '1';
    }
    if ( ! isset( $l['held'][ $name ] ) || $l['held'][ $name ][0] !== $l['me'] ) {
        throw new Exception( 'gave back a lock it does not hold' );
    }
    if ( 0 === --$l['held'][ $name ][1] ) {
        unset( $l['held'][ $name ] );
    }
    return '1';
}
/** The locks this request holds now. */
function fh_t_my_locks() {
    return array_filter( $GLOBALS['fh_lock']['held'], function ( $h ) { return $h[0] === $GLOBALS['fh_lock']['me']; } );
}
class FH_T_WPDB {
    public $usermeta    = 'wp_usermeta';
    public $postmeta    = 'wp_postmeta';
    public $base_prefix = 'wp_';
    public function get_var( $q ) {
        if ( 'SELECT GET_LOCK( %s, %d )' === $q[0] ) {
            return fh_t_get_lock( ...$q[1] );
        }
        if ( 'SELECT RELEASE_LOCK( %s )' === $q[0] ) {
            return fh_t_release_lock( ...$q[1] );
        }
        if ( 'SELECT meta_value FROM wp_postmeta WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 1' !== $q[0] ) {
            throw new Exception( 'unknown query: ' . $q[0] );
        }
        $value = $GLOBALS['fh_posts'][ (int) $q[1][0] ]['meta'][ $q[1][1] ] ?? null;
        return null === $value ? null : (string) maybe_serialize( $value );
    }
    public function prepare( $sql, ...$args ) { return [ $sql, $args ]; }
    public function get_row( $q ) {
        if ( 0 !== strpos( $q[0], 'SELECT umeta_id, meta_value FROM wp_usermeta WHERE user_id = %d AND meta_key = %s ORDER BY umeta_id' ) ) {
            throw new Exception( 'unknown query: ' . $q[0] );
        }
        $other = $GLOBALS['fh_um']['before_read'];
        if ( $other ) {
            $GLOBALS['fh_um']['before_read'] = null;
            $other( $q );
        }
        foreach ( $GLOBALS['fh_um']['rows'] as $row ) {
            if ( $row['user_id'] === (int) $q[1][0] && $row['meta_key'] === $q[1][1] ) {
                return (object) [ 'umeta_id' => $row['umeta_id'], 'meta_value' => $row['meta_value'] ];
            }
        }
        return null;
    }
    public function query( $q ) {
        if ( 0 !== strpos( $q[0], 'UPDATE wp_usermeta SET meta_value = %s WHERE umeta_id = %d AND meta_value = %s' ) ) {
            throw new Exception( 'unknown query: ' . $q[0] );
        }
        $other = $GLOBALS['fh_um']['before_update'];
        if ( $other ) {
            $GLOBALS['fh_um']['before_update'] = null;
            $other( $q );
        }
        foreach ( $GLOBALS['fh_um']['rows'] as &$row ) {
            if ( $row['umeta_id'] === (int) $q[1][1] && $row['meta_value'] === (string) $q[1][2] ) {
                $row['meta_value'] = (string) $q[1][0];
                $GLOBALS['fh_um']['updates']++;
                return 1;
            }
        }
        return 0;
    }
}
$GLOBALS['wpdb'] = new FH_T_WPDB();
function wp_cache_delete( $key, $group = '' ) {
    if ( 'user_meta' === $group ) {
        unset( $GLOBALS['fh_um']['cache'][ (int) $key ] );
    }
    if ( 'post_meta' === $group ) {
        unset( $GLOBALS['fh_pc']['meta'][ (int) $key ] );
    }
    return true;
}
function get_user_meta( $user_id, $key, $single = false ) {
    $user_id = (int) $user_id;
    if ( ! isset( $GLOBALS['fh_um']['cache'][ $user_id ] ) ) {
        $all = [];
        foreach ( $GLOBALS['fh_um']['rows'] as $row ) {
            if ( $row['user_id'] === $user_id && ! isset( $all[ $row['meta_key'] ] ) ) {
                $all[ $row['meta_key'] ] = $row['meta_value'];
            }
        }
        $GLOBALS['fh_um']['cache'][ $user_id ] = $all;
    }
    $all = $GLOBALS['fh_um']['cache'][ $user_id ];
    return array_key_exists( $key, $all ) ? maybe_unserialize( $all[ $key ] ) : '';
}
function add_user_meta( $user_id, $key, $value, $unique = false ) {
    foreach ( $GLOBALS['fh_um']['rows'] as $row ) {
        if ( $unique && $row['user_id'] === (int) $user_id && $row['meta_key'] === $key ) {
            return false;
        }
    }
    // WordPress counts first and inserts after: another request fits in here.
    $other = $GLOBALS['fh_um']['before_add'] ?? null;
    if ( $other ) {
        $GLOBALS['fh_um']['before_add'] = null;
        $other( $key );
    }
    $id                             = $GLOBALS['fh_um']['next']++;
    $GLOBALS['fh_um']['rows'][ $id ] = [ 'umeta_id' => $id, 'user_id' => (int) $user_id, 'meta_key' => $key, 'meta_value' => (string) maybe_serialize( $value ) ];
    wp_cache_delete( $user_id, 'user_meta' );
    return $id;
}
function update_user_meta( $user_id, $key, $value ) {
    $had = false;
    foreach ( $GLOBALS['fh_um']['rows'] as &$row ) {
        if ( $row['user_id'] === (int) $user_id && $row['meta_key'] === $key ) {
            $row['meta_value'] = (string) maybe_serialize( $value );
            $had               = true;
        }
    }
    unset( $row );
    if ( ! $had ) {
        return add_user_meta( $user_id, $key, $value );
    }
    wp_cache_delete( $user_id, 'user_meta' );
    return true;
}

/* ── posts and their meta ── */
$GLOBALS['fh_posts'] = [];
$GLOBALS['fh_pc']    = [ 'meta' => [], 'queries' => [] ]; // what this request has cached
function fh_t_post( $id, $type, array $meta = [], $title = '', $status = 'publish' ) {
    $GLOBALS['fh_posts'][ $id ] = [ 'post' => (object) [ 'ID' => $id, 'post_type' => $type, 'post_title' => $title, 'post_status' => $status ], 'meta' => $meta ];
    $GLOBALS['fh_pc']['queries'] = [];
    return $id;
}
function get_post( $id ) { return $GLOBALS['fh_posts'][ (int) $id ]['post'] ?? null; }
function get_post_meta( $id, $key, $single = false ) {
    $GLOBALS['fh_pc']['meta'][ (int) $id ] = $GLOBALS['fh_pc']['meta'][ (int) $id ] ?? ( $GLOBALS['fh_posts'][ (int) $id ]['meta'] ?? [] );
    return $GLOBALS['fh_pc']['meta'][ (int) $id ][ $key ] ?? '';
}
function update_post_meta( $id, $key, $value ) {
    if ( ! isset( $GLOBALS['fh_posts'][ (int) $id ] ) ) {
        return false; // the post was deleted meanwhile: nobody reads this row
    }
    $GLOBALS['fh_posts'][ (int) $id ]['meta'][ $key ] = $value;
    $GLOBALS['fh_pc']['queries'] = [];
    wp_cache_delete( $id, 'post_meta' );
    return true;
}
function wp_insert_post( $args ) {
    $other = $GLOBALS['fh_um']['before_insert'] ?? null;
    if ( $other ) {
        $GLOBALS['fh_um']['before_insert'] = null;
        $other();
    }
    $id = $GLOBALS['fh_next_post'] = max( array_merge( [ 900, $GLOBALS['fh_next_post'] ?? 0 ], array_keys( $GLOBALS['fh_posts'] ) ) ) + 1; // an id is never used twice
    return fh_t_post( $id, $args['post_type'], [], $args['post_title'] ?? '', $args['post_status'] ?? 'draft' );
}
function wp_delete_post( $id, $force = false ) {
    unset( $GLOBALS['fh_posts'][ (int) $id ] );
    $GLOBALS['fh_pc']['queries'] = [];
    wp_cache_delete( $id, 'post_meta' );
    return true;
}
/** The arguments the code under test uses; text compares as MySQL does (letter case ignored). */
function get_posts( $args = [] ) {
    if ( false === ( $args['cache_results'] ?? true ) ) {
        return fh_t_query_posts( $args );
    }
    $key = serialize( $args );
    return $GLOBALS['fh_pc']['queries'][ $key ] = $GLOBALS['fh_pc']['queries'][ $key ] ?? fh_t_query_posts( $args );
}
function fh_t_query_posts( $args ) {
    $clauses = [];
    if ( isset( $args['meta_key'] ) ) {
        $clauses[] = [ 'key' => $args['meta_key'], 'value' => $args['meta_value'], 'compare' => '=' ];
    }
    foreach ( $args['meta_query'] ?? [] as $clause ) {
        if ( is_array( $clause ) ) {
            $clauses[] = $clause + [ 'compare' => '=' ];
        }
    }
    $status = $args['post_status'] ?? 'publish';
    $out    = [];
    foreach ( $GLOBALS['fh_posts'] as $row ) {
        if ( $row['post']->post_type !== $args['post_type'] ) {
            continue;
        }
        if ( 'any' === $status ? 'trash' === $row['post']->post_status : $status !== $row['post']->post_status ) {
            continue;
        }
        foreach ( $clauses as $c ) {
            $eq = array_key_exists( $c['key'], $row['meta'] ) && 0 === strcasecmp( (string) $row['meta'][ $c['key'] ], (string) $c['value'] );
            if ( ! array_key_exists( $c['key'], $row['meta'] ) || $eq !== ( '=' === $c['compare'] ) ) {
                continue 2;
            }
        }
        $out[] = $row['post'];
    }
    $n = $args['numberposts'] ?? 5;
    return $n < 0 ? $out : array_slice( $out, 0, $n );
}
function get_user_by( $field, $id ) { return false; }
function wp_get_current_user() { return (object) [ 'ID' => get_current_user_id() ]; }

fh_t_load( [ 'class-helpers.php', 'class-ajax.php' ] );
/** The plugin's Helpers and Ajax traits; its private methods can be called by name. */
class FH_T_Requests {
    use FisHotel_Helpers;
    use FisHotel_Ajax;
    public function run_private( $method, ...$args ) { return $this->$method( ...$args ); }
    public function check_and_notify_user( $batch_name, $user_id, $queue ) { $GLOBALS['fh_t']['notified'][] = $batch_name; }
}

/**
 * Two batches: "Sample Lagoon Feb" (deposit 40, open for ordering) and "Test
 * Harbor Mar" (deposit 30, open for ordering); two fish each, 10 of every fish;
 * customer 7 is logged in with 100 in the wallet.
 */
function fh_t_request_world() {
    fh_t_reset();
    $GLOBALS['fh_um']            = [ 'rows' => [], 'cache' => [], 'next' => 1, 'before_update' => null, 'before_read' => null, 'updates' => 0 ];
    $GLOBALS['fh_posts']         = [];
    $GLOBALS['fh_next_post']     = 900;
    $GLOBALS['fh_pc']            = [ 'meta' => [], 'queries' => [] ];
    $GLOBALS['fh_t']['user']     = 7;
    $GLOBALS['fh_t']['can']      = false;
    $GLOBALS['fh_t']['autoload'] = [];
    $GLOBALS['fh_t']['options']  = [
        'fishotel_batches'               => "Sample Lagoon Feb\nTest Harbor Mar",
        'fishotel_batch_statuses'        => [ 'Sample Lagoon Feb' => 'open_ordering', 'Test Harbor Mar' => 'open_ordering' ],
        'fishotel_batch_deposit_amounts' => [ 'sample-lagoon-feb' => 40.0, 'test-harbor-mar' => 30.0 ],
    ];
    fh_t_post( 50, 'fish_master', [ '_selling_price' => '20' ], 'Test Tang' );
    foreach ( [ 101 => 'Sample Lagoon Feb', 102 => 'Sample Lagoon Feb', 201 => 'Test Harbor Mar', 202 => 'Test Harbor Mar' ] as $id => $batch ) {
        fh_t_post( $id, 'fish_batch', [ '_batch_name' => $batch, '_stock' => 10, '_master_id' => 50 ], 'Test Fish ' . $id . ' - Small' );
    }
    update_user_meta( 7, '_fishotel_deposit_balance', 100 );
}
/** Post an AJAX action as the logged-in customer; returns the FH_T_Json_Sent answer. */
function fh_t_ajax( $method, array $post ) {
    $_POST = $post;
    wp_cache_delete( get_current_user_id(), 'user_meta' ); // a new request starts with nothing cached
    $GLOBALS['fh_pc'] = [ 'meta' => [], 'queries' => [] ];
    return fh_t_as_request( function () use ( $method ) {
        try {
            ( new FH_T_Requests() )->$method();
        } catch ( FH_T_Json_Sent $sent ) {
            return $sent;
        }
        throw new Exception( $method . ' sent no answer' );
    }, $method );
}
/** Run $work as one request of its own; at its answer it must hold no lock any more. */
function fh_t_as_request( callable $work, $name = 'the request' ) {
    $before                   = $GLOBALS['fh_lock']['me'];
    $GLOBALS['fh_lock']['me'] = $GLOBALS['fh_lock']['next']++;
    try {
        return $work();
    } finally {
        $left                     = fh_t_my_locks();
        $GLOBALS['fh_lock']['me'] = $before;
        if ( $left ) {
            $GLOBALS['fh_lock']['held'] = array_diff_key( $GLOBALS['fh_lock']['held'], $left );
            throw new Exception( $name . ' answered while it still holds a lock' );
        }
    }
}
/** Let $work happen in another request, in the middle of this one: this one keeps what it had cached. */
function fh_t_other_request( callable $work ) {
    $mine = [ $_POST, $GLOBALS['fh_um']['cache'], $GLOBALS['fh_pc'] ];
    $GLOBALS['fh_um']['cache'] = [];
    $GLOBALS['fh_pc']          = [ 'meta' => [], 'queries' => [] ];
    $work();
    list( $_POST, $GLOBALS['fh_um']['cache'], $GLOBALS['fh_pc'] ) = $mine;
}
/**
 * Start another request in the middle of this one. It runs until it is done, or until it has to
 * wait for a lock; then this request goes on, and fh_t_let_others_finish() runs the rest of it.
 *
 * @return object ->answer is what $work returned; null while it waits.
 */
function fh_t_meanwhile( callable $work ) {
    $other = (object) [ 'answer' => null, 'waited' => false, 'mine' => [ [], [], [ 'meta' => [], 'queries' => [] ], 0 ] ];
    $other->fiber = new Fiber( function () use ( $work, $other ) { $other->answer = $work(); } );
    fh_t_run_other( $other );
    if ( ! $other->fiber->isTerminated() ) {
        $other->waited                   = true;
        $GLOBALS['fh_lock']['waiting'][] = $other;
    }
    return $other;
}
/** Give the word to another request, with its own posted fields, caches and name. */
function fh_t_run_other( $other ) {
    $here = [ $_POST, $GLOBALS['fh_um']['cache'], $GLOBALS['fh_pc'], $GLOBALS['fh_lock']['me'] ];
    list( $_POST, $GLOBALS['fh_um']['cache'], $GLOBALS['fh_pc'], $GLOBALS['fh_lock']['me'] ) = $other->mine;
    $other->fiber->isStarted() ? $other->fiber->resume() : $other->fiber->start();
    $other->mine = [ $_POST, $GLOBALS['fh_um']['cache'], $GLOBALS['fh_pc'], $GLOBALS['fh_lock']['me'] ];
    list( $_POST, $GLOBALS['fh_um']['cache'], $GLOBALS['fh_pc'], $GLOBALS['fh_lock']['me'] ) = $here;
}
function fh_t_let_others_finish() {
    while ( $other = array_shift( $GLOBALS['fh_lock']['waiting'] ) ) {
        fh_t_run_other( $other );
        if ( ! $other->fiber->isTerminated() ) {
            $GLOBALS['fh_lock']['waiting'][] = $other;
        }
    }
}
