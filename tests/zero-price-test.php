<?php
/**
 * No $0.00 fish from a missing Selling Price (10.40) — self-contained test.
 *
 *   php tests/zero-price-test.php
 *
 * Plain PHP, no PHPUnit, no WordPress. Part 1 checks the pure rules
 * (FisHotel_Zero_Price). Part 2 runs the plugin's real methods (the
 * FisHotel_Admin and FisHotel_WooCommerce traits) through a stand-in for
 * WordPress's post meta that behaves as update_metadata() does — identical value
 * = no write and no hook, updated_post_meta on a change of an existing value,
 * added_post_meta on a new one — with the Master Fish → product sync hooked as
 * the main file hooks it: the Master Fish box (blank, 0, "0.00", not a number,
 * below 0, missing, a real price), Import Master Prices (blank / 0 / "$38.50"
 * cells), Create Woo Product, the sync itself, the words the person saving
 * reads, and the "Fish for sale at $0.00" list over a stand-in database.
 * Part 3 scans the source for every place that writes a product price from a
 * Master Fish. Exits 1 on any failure, 0 when everything passes.
 *
 * CLI only: the plugin zip ships this directory.
 */

if ( 'cli' !== PHP_SAPI ) {
    exit;
}
if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

$passes = 0;
$failures = 0;
function check( $label, $ok, $detail = '' ) {
    global $passes, $failures;
    if ( $ok ) {
        $passes++;
        echo "  ok   {$label}\n";
    } else {
        $failures++;
        echo "  FAIL {$label}" . ( '' !== $detail ? " — {$detail}" : '' ) . "\n";
    }
}

// ---------------------------------------------------------------------------
// Stand-in WordPress.
// ---------------------------------------------------------------------------
$GLOBALS['fh_meta']   = [];  // [post_id][key] => string
$GLOBALS['fh_types']  = [];  // [post_id] => post type
$GLOBALS['fh_posts']  = [];  // [post_id] => ['post_title' => .., 'post_status' => .., 'post_parent' => ..]
$GLOBALS['fh_terms']  = [];  // [post_id] => [term ids]
$GLOBALS['fh_hooks']  = [];
$GLOBALS['fh_trans']  = [];
$GLOBALS['fh_screen'] = null;
$GLOBALS['fh_next_id'] = 5000;

function fh_reset() {
    $GLOBALS['fh_meta'] = $GLOBALS['fh_types'] = $GLOBALS['fh_posts'] = $GLOBALS['fh_terms'] = $GLOBALS['fh_trans'] = [];
    $GLOBALS['fh_screen'] = null;
    $_GET = $_POST = [];
}
function add_action( $hook, $cb, $priority = 10, $args = 1 ) { $GLOBALS['fh_hooks'][ $hook ][ $priority ][] = [ $cb, $args ]; }
function do_action( $hook, ...$a ) {
    if ( empty( $GLOBALS['fh_hooks'][ $hook ] ) ) return;
    $by = $GLOBALS['fh_hooks'][ $hook ];
    ksort( $by );
    foreach ( $by as $list ) foreach ( $list as $h ) call_user_func_array( $h[0], array_slice( $a, 0, $h[1] ) );
}
function get_post_meta( $id, $key = '', $single = false ) {
    $v = $GLOBALS['fh_meta'][ $id ][ $key ] ?? null;
    if ( $single ) return null === $v ? '' : $v;
    return null === $v ? [] : [ $v ];
}
function update_post_meta( $id, $key, $value ) {
    $exists = isset( $GLOBALS['fh_meta'][ $id ] ) && array_key_exists( $key, $GLOBALS['fh_meta'][ $id ] );
    if ( $exists && $GLOBALS['fh_meta'][ $id ][ $key ] === (string) $value ) return false;
    $GLOBALS['fh_meta'][ $id ][ $key ] = (string) $value;
    do_action( $exists ? 'updated_post_meta' : 'added_post_meta', 1, $id, $key, $value );
    return true;
}
function add_post_meta( $id, $key, $value, $unique = false ) { return update_post_meta( $id, $key, $value ); }
function delete_post_meta( $id, $key ) {
    if ( ! isset( $GLOBALS['fh_meta'][ $id ] ) || ! array_key_exists( $key, $GLOBALS['fh_meta'][ $id ] ) ) return false;
    unset( $GLOBALS['fh_meta'][ $id ][ $key ] );
    do_action( 'deleted_post_meta', [ 1 ], $id, $key, '' );
    return true;
}
function get_post_type( $id ) { return $GLOBALS['fh_types'][ $id ] ?? false; }
function get_post( $id ) {
    if ( ! isset( $GLOBALS['fh_types'][ $id ] ) ) return null;
    return (object) array_merge( [ 'ID' => $id, 'post_type' => $GLOBALS['fh_types'][ $id ], 'post_title' => '', 'post_status' => 'publish', 'post_parent' => 0 ], $GLOBALS['fh_posts'][ $id ] ?? [] );
}
function get_the_title( $id ) { return $GLOBALS['fh_posts'][ is_object( $id ) ? $id->ID : $id ]['post_title'] ?? ''; }
function wp_insert_post( $arr ) {
    $id = $GLOBALS['fh_next_id']++;
    $GLOBALS['fh_types'][ $id ] = $arr['post_type'];
    $GLOBALS['fh_posts'][ $id ] = $arr;
    return $id;
}
function wp_update_post( $arr ) { foreach ( $arr as $k => $v ) if ( 'ID' !== $k ) $GLOBALS['fh_posts'][ $arr['ID'] ][ $k ] = $v; return $arr['ID']; }
function wp_set_object_terms( $id, $terms, $tax ) { $GLOBALS['fh_terms'][ $id ] = [ 73 ]; return [ 73 ]; }
function wp_verify_nonce( $n, $a ) { return 'good' === $n; }
function wp_nonce_field( $a, $n ) { echo '<input type="hidden" name="' . $n . '" value="good">'; }
function current_user_can( $c ) { return true; }
function get_current_user_id() { return 7; }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function wp_unslash( $v ) { return is_string( $v ) ? stripslashes( $v ) : $v; }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_url( $s ) { return (string) $s; }
function admin_url( $p = '' ) { return 'https://shop.example.test/wp-admin/' . $p; }
function get_edit_post_link( $id, $ctx = 'display' ) { return admin_url( 'post.php?post=' . $id . '&action=edit' ); }
function set_transient( $k, $v, $t = 0 ) { $GLOBALS['fh_trans'][ $k ] = $v; return true; }
function get_transient( $k ) { return $GLOBALS['fh_trans'][ $k ] ?? false; }
function delete_transient( $k ) { unset( $GLOBALS['fh_trans'][ $k ] ); return true; }
function get_current_screen() { return $GLOBALS['fh_screen']; }
function fh_screen( $base, $post_type = '', $id = '' ) { $GLOBALS['fh_screen'] = (object) [ 'base' => $base, 'post_type' => $post_type, 'id' => '' !== $id ? $id : $base ]; }
function get_term_by( $field, $value, $tax ) { return 'quarantined-fish' === $value ? (object) [ 'term_id' => 73 ] : false; }
function get_term_children( $id, $tax ) { return 73 === (int) $id ? [ 74 ] : []; }
function has_term( $terms, $tax, $post ) { return (bool) array_intersect( (array) $terms, $GLOBALS['fh_terms'][ $post ] ?? [] ); }
function wp_get_post_terms( $id, $tax, $args = [] ) { return in_array( 73, $GLOBALS['fh_terms'][ $id ] ?? [], true ) ? [ 'quarantined-fish' ] : []; }
function wp_is_post_revision( $id ) { return false; }

/** A stand-in WC_Product reading the stand-in meta. */
class FH_Test_Product {
    private $id;
    public function __construct( $id ) { $this->id = $id; }
    public function get_id() { return $this->id; }
    public function get_price() { return get_post_meta( $this->id, '_price', true ); }
    public function get_regular_price() { return get_post_meta( $this->id, '_regular_price', true ); }
    public function get_name() { return $GLOBALS['fh_posts'][ $this->id ]['post_title'] ?? ''; }
    public function get_meta( $key ) { return get_post_meta( $this->id, $key, true ); }
}
function wc_get_product( $id ) { return in_array( get_post_type( $id ), [ 'product', 'product_variation' ], true ) ? new FH_Test_Product( $id ) : false; }

/**
 * A stand-in $wpdb for the $0.00 list: the list's one query is answered from the
 * stand-in posts and meta with the rules a database would apply to the SQL the
 * list sends — so the test fails if the SQL stops asking for any of them.
 */
class FH_Test_WPDB {
    public $posts = 'wp_posts';
    public $postmeta = 'wp_postmeta';
    public $queries = [];
    public function prepare( $q, ...$args ) {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
        foreach ( $args as $a ) $q = preg_replace( '/%[sd]/', is_int( $a ) ? (string) $a : "'" . addslashes( (string) $a ) . "'", $q, 1 );
        return $q;
    }
    public function get_col( $q ) {
        $this->queries[] = $q;
        if ( false !== strpos( $q, "'_wc_product_id'" ) ) {
            $out = [];
            foreach ( $GLOBALS['fh_types'] as $id => $t ) if ( 'fish_master' === $t && (int) get_post_meta( $id, '_wc_product_id', true ) > 0 ) $out[] = get_post_meta( $id, '_wc_product_id', true );
            return $out;
        }
        return [];
    }
    public function get_results( $q, $output = 'OBJECT' ) {
        $this->queries[] = $q;
        $need = [ "post_status = 'publish'", "'_stock_status'", "'instock'", "'onbackorder'", "'_regular_price'", "'_sale_price'", "'_price'", "'product_variation'" ];
        foreach ( $need as $n ) if ( false === strpos( $q, $n ) ) return [];
        $rows = [];
        foreach ( $GLOBALS['fh_types'] as $id => $t ) {
            if ( ! in_array( $t, [ 'product', 'product_variation' ], true ) ) continue;
            $p = get_post( $id );
            if ( 'publish' !== $p->post_status ) continue;
            if ( 'product_variation' === $t && 'publish' !== get_post( $p->post_parent )->post_status ) continue;
            if ( ! in_array( get_post_meta( $id, '_stock_status', true ), [ 'instock', 'onbackorder' ], true ) ) continue;
            $r = [ 'ID' => (string) $id, 'post_parent' => (string) $p->post_parent, 'post_type' => $t, 'post_title' => $p->post_title,
                'regular' => $GLOBALS['fh_meta'][ $id ]['_regular_price'] ?? null, 'sale' => $GLOBALS['fh_meta'][ $id ]['_sale_price'] ?? null, 'price' => $GLOBALS['fh_meta'][ $id ]['_price'] ?? null ];
            $zero = false;
            foreach ( [ 'regular', 'sale', 'price' ] as $k ) if ( null !== $r[ $k ] && '' !== trim( $r[ $k ] ) && is_numeric( $r[ $k ] ) && 0.0 === (float) $r[ $k ] ) $zero = true;
            if ( $zero ) $rows[] = (object) $r;
        }
        return $rows;
    }
}
$GLOBALS['wpdb'] = new FH_Test_WPDB();

require_once dirname( __DIR__ ) . '/includes/class-selling-price.php';
if ( file_exists( dirname( __DIR__ ) . '/includes/class-zero-price.php' ) ) {
    require_once dirname( __DIR__ ) . '/includes/class-zero-price.php';
}
require_once dirname( __DIR__ ) . '/includes/class-woocommerce.php';
require_once dirname( __DIR__ ) . '/includes/class-admin.php';

class FH_Test_Batch {
    use FisHotel_WooCommerce, FisHotel_Admin;
    private $is_syncing = false;
}

/** Calls a plugin method, or records a FAIL when the method is not there (10.39). */
function fh_call( $obj, $method, ...$args ) {
    if ( ! method_exists( $obj, $method ) ) {
        check( "method {$method}() exists", false );
        return null;
    }
    return $obj->$method( ...$args );
}
function fh_out( callable $fn ) { ob_start(); $fn(); return (string) ob_get_clean(); }

// ---------------------------------------------------------------------------
// Part 1 — the pure rules.
// ---------------------------------------------------------------------------
echo "Pure rules\n";
$have = class_exists( 'FisHotel_Zero_Price' );
check( 'FisHotel_Zero_Price is loaded', $have );
if ( $have ) {
    $Z = 'FisHotel_Zero_Price';
    foreach ( [ '38.50', '38', '0.01', '.5', 38.5, 1, '1.' ] as $v ) check( 'is_shop_price(' . var_export( $v, true ) . ')', $Z::is_shop_price( $v ) );
    foreach ( [ '', ' ', '0', '0.00', '0.0', '.00', 0, 0.0, 0.004, '-5', -5, 'abc', '38,50', null, false, true, [ '38' ] ] as $v ) {
        check( 'not is_shop_price(' . str_replace( "\n", '', var_export( $v, true ) ) . ')', ! $Z::is_shop_price( $v ) );
    }
    check( 'master_box: not posted → keep', [ 'action' => 'keep' ] === $Z::master_box( [ 'scientific_name' => 'X' ] ) );
    check( 'master_box: blank → none', [ 'action' => 'none' ] === $Z::master_box( [ 'selling_price' => '' ] ) );
    check( 'master_box: 0 → none', [ 'action' => 'none' ] === $Z::master_box( [ 'selling_price' => '0' ] ) );
    check( 'master_box: 0.00 → none', [ 'action' => 'none' ] === $Z::master_box( [ 'selling_price' => '0.00' ] ) );
    check( 'master_box: junk → none', [ 'action' => 'none' ] === $Z::master_box( [ 'selling_price' => 'call us' ] ) );
    check( 'master_box: negative → none', [ 'action' => 'none' ] === $Z::master_box( [ 'selling_price' => '-4' ] ) );
    check( 'master_box: array → none', [ 'action' => 'none' ] === $Z::master_box( [ 'selling_price' => [ '4' ] ] ) );
    check( 'master_box: a price → write it as a number (as 10.39 stored it)', [ 'action' => 'write', 'value' => 38.5 ] === $Z::master_box( [ 'selling_price' => ' 38.50 ' ] ) );
    check( 'import_price: blank → skip', null === $Z::import_price( '' ) );
    check( 'import_price: 0 → skip', null === $Z::import_price( '0' ) );
    check( 'import_price: junk → skip', null === $Z::import_price( 'TBD' ) );
    check( 'import_price: missing cell → skip', null === $Z::import_price( null ) );
    check( 'import_price: "$38.50" → 38.5', 38.5 === $Z::import_price( '$38.50' ) );
    check( 'import_price: "1,200" → 1200', 1200.0 === $Z::import_price( '1,200' ) );
    check( 'is_zero: "0", "0.00", 0 are $0.00', $Z::is_zero( '0' ) && $Z::is_zero( '0.00' ) && $Z::is_zero( 0 ) );
    check( 'is_zero: blank is not $0.00 (WooCommerce cannot sell a blank)', ! $Z::is_zero( '' ) && ! $Z::is_zero( null ) );
    check( 'is_zero: 30 is not', ! $Z::is_zero( '30' ) );
    check( 'zero_fields: Regular and Price', [ 'Regular price', 'Price' ] === $Z::zero_fields( [ 'regular' => '0', 'sale' => '', 'price' => '0' ] ) );
    check( 'zero_fields: a sale price of 0', [ 'Sale price', 'Price' ] === $Z::zero_fields( [ 'regular' => '40', 'sale' => '0', 'price' => '0' ] ) );
    $n = $Z::after_save_notice( 'Zero Test Goby', 'Zero Test Goby', '30' );
    check( 'notice: says no Selling Price yet and the product keeps $30.00', false !== strpos( $n, 'Zero Test Goby has no Selling Price yet' ) && false !== strpos( $n, 'keeps its price of $30.00' ), $n );
    $n = $Z::after_save_notice( 'Zero Test Goby', 'Zero Test Goby', '' );
    check( 'notice: no price → cannot be bought until it has one', false !== strpos( $n, 'cannot be bought until it has one' ), $n );
    $n = $Z::after_save_notice( 'Zero Test Goby', 'Zero Test Goby', '0' );
    check( 'notice: already $0.00 → says so and what to do', false !== strpos( $n, 'still priced at $0.00' ) && false !== strpos( $n, 'Regular price' ), $n );
    $n = $Z::after_save_notice( 'Zero Test Goby', null, '' );
    check( 'notice: no shop product', false !== strpos( $n, 'It has no shop product' ), $n );
    check( 'import line: none skipped → nothing', '' === $Z::import_skipped_line( 0 ) );
    check( 'import line: 1 / 2 skipped', 0 === strpos( $Z::import_skipped_line( 1 ), '1 fish was skipped' ) && 0 === strpos( $Z::import_skipped_line( 2 ), '2 fish were skipped' ) );
    check( 'list: empty and not asked → nothing', '' === $Z::list_html( [], false ) );
    check( 'list: empty and asked → "None."', false !== strpos( $Z::list_html( [], true ), 'None. No fish is for sale at $0.00.' ) );
    $h = $Z::list_html( [ [ 'title' => 'Goby <b>', 'zero' => [ 'Regular price' ], 'edit_url' => 'https://shop.example.test/wp-admin/post.php?post=1&action=edit', 'variation' => false ] ], false );
    check( 'list: heading, escaped name, Edit link', false !== strpos( $h, 'Fish for sale at $0.00' ) && false !== strpos( $h, 'Goby &lt;b&gt;' ) && false !== strpos( $h, '>Edit</a>' ) && false !== strpos( $h, 'Nothing here was changed' ), $h );
}

// ---------------------------------------------------------------------------
// Part 2 — the plugin's real methods.
// ---------------------------------------------------------------------------
echo "\nPlugin\n";
$plugin = new FH_Test_Batch();
// Exactly what fishotel-batch-manager.php registers (Part 3 checks the file says so).
add_action( 'updated_post_meta', [ $plugin, 'sync_price_master_to_woo' ], 10, 4 );
add_action( 'updated_post_meta', [ $plugin, 'sync_price_woo_to_master' ], 10, 4 );

function fh_product( $id, $meta, $title = 'Zero Test Goby', $type = 'product', $status = 'publish', $parent = 0, $terms = [ 73 ] ) {
    $GLOBALS['fh_types'][ $id ] = $type;
    $GLOBALS['fh_posts'][ $id ] = [ 'post_title' => $title, 'post_status' => $status, 'post_parent' => $parent ];
    $GLOBALS['fh_terms'][ $id ] = $terms;
    foreach ( $meta as $k => $v ) $GLOBALS['fh_meta'][ $id ][ $k ] = $v;
}
function fh_master( $id, $product_id, $price, $title = 'Zero Test Goby' ) {
    $GLOBALS['fh_types'][ $id ] = 'fish_master';
    $GLOBALS['fh_posts'][ $id ] = [ 'post_title' => $title, 'post_status' => 'publish' ];
    $GLOBALS['fh_meta'][ $id ] = [ '_scientific_name' => 'Gobiodon Inventus', '_wc_product_id' => (string) $product_id ];
    if ( null !== $price ) $GLOBALS['fh_meta'][ $id ]['_selling_price'] = $price;
    if ( $product_id ) $GLOBALS['fh_meta'][ $product_id ]['_linked_fish_master'] = (string) $id;
}
function fh_m( $id, $key ) { return $GLOBALS['fh_meta'][ $id ][ $key ] ?? null; }
function fh_prices( $id ) { return [ fh_m( $id, '_regular_price' ), fh_m( $id, '_price' ), fh_m( $id, '_fishotel_selling_price' ) ]; }
/** The Master Fish screen's Update button: the box as typed. */
function fh_master_save( $plugin, $master_id, $post ) {
    $_POST = array_merge( [ 'fish_meta_nonce' => 'good', 'scientific_name' => 'Gobiodon Inventus', 'wc_product_id' => (string) get_post_meta( $master_id, '_wc_product_id', true ) ], $post );
    $plugin->save_fish_meta( $master_id );
    $_POST = [];
}
/** What the Master Fish screen shows after the save's redirect. */
function fh_master_screen( $plugin, $master_id ) {
    fh_screen( 'post', 'fish_master' );
    $_GET = [ 'post' => (string) $master_id, 'action' => 'edit' ];
    $out = method_exists( $plugin, 'master_price_notice' ) ? fh_out( function () use ( $plugin ) { $plugin->master_price_notice(); } ) : '';
    $GLOBALS['post'] = get_post( $master_id );
    $out .= fh_out( function () use ( $plugin, $master_id ) { $plugin->fish_meta_box_html( get_post( $master_id ) ); } );
    $_GET = [];
    return $out;
}

// A. The Master Fish box: no price above 0 never reaches the product.
$cases = [ 'blank' => '', 'spaces' => '   ', '0' => '0', '0.00' => '0.00', 'not a number' => 'call us', 'below 0' => '-3' ];
foreach ( $cases as $label => $typed ) {
    fh_reset();
    fh_product( 10, [ '_regular_price' => '30', '_price' => '30', '_stock_status' => 'instock' ] );
    fh_master( 11, 10, '30' );
    fh_master_save( $plugin, 11, [ 'selling_price' => $typed ] );
    check( "box {$label}: the product keeps \$30 (Regular price, price)", [ '30', '30', null ] === fh_prices( 10 ), json_encode( fh_prices( 10 ) ) );
    check( "box {$label}: the Master Fish has no Selling Price (stored empty, never 0)", '' === fh_m( 11, '_selling_price' ), var_export( fh_m( 11, '_selling_price' ), true ) );
    $screen = fh_master_screen( $plugin, 11 );
    check( "box {$label}: the screen says it has no Selling Price yet and the product keeps \$30.00", false !== strpos( $screen, 'Zero Test Goby has no Selling Price yet' ) && false !== strpos( $screen, 'keeps its price of $30.00' ), $screen );
}

// A2. After an empty save, the next real price still reaches the product (the row is kept, so it is an update).
fh_master_save( $plugin, 11, [ 'selling_price' => '34' ] );
check( 'empty save, then 34: Master Fish 34 and the product follows (Regular price, price, Selling Price)', '34' === fh_m( 11, '_selling_price' ) && [ '34', '34', '34' ] === fh_prices( 10 ), json_encode( fh_prices( 10 ) ) );

// B. A product with no price stays without one (WooCommerce cannot sell a blank).
fh_reset();
fh_product( 20, [ '_regular_price' => '', '_price' => '', '_stock_status' => 'instock' ] );
fh_master( 21, 20, '0' );
fh_master_save( $plugin, 21, [ 'selling_price' => '' ] );
check( 'no price: Regular price and price stay empty', [ '', '', null ] === fh_prices( 20 ), json_encode( fh_prices( 20 ) ) );
$screen = fh_master_screen( $plugin, 21 );
check( 'no price: "cannot be bought until it has one"', false !== strpos( $screen, 'cannot be bought until it has one' ), $screen );
check( 'the box hint shows while the Master Fish has no Selling Price', false !== strpos( $screen, 'No Selling Price yet.' ) );
check( 'the box shows blank, not "0"', false !== strpos( $screen, 'name="selling_price" value=""' ), $screen );
check( 'the notice is shown once', '' === fh_out( function () use ( $plugin ) { fh_screen( 'post', 'fish_master' ); $_GET = [ 'post' => '21' ]; if ( method_exists( $plugin, 'master_price_notice' ) ) $plugin->master_price_notice(); $_GET = []; } ) );

// C. The box not in the form at all (another screen saved the post): nothing changes.
fh_reset();
fh_product( 30, [ '_regular_price' => '30', '_price' => '30' ] );
fh_master( 31, 30, '30' );
fh_master_save( $plugin, 31, [] );
check( 'box missing: Master Fish price and product untouched', '30' === fh_m( 31, '_selling_price' ) && [ '30', '30', null ] === fh_prices( 30 ) );
check( 'box missing: no notice', '' === ( method_exists( $plugin, 'master_price_notice' ) ? fh_out( function () use ( $plugin ) { fh_screen( 'post', 'fish_master' ); $_GET = [ 'post' => '31' ]; $plugin->master_price_notice(); } ) : '' ) );

// D. A real price copies exactly as in 10.39.
fh_reset();
fh_product( 40, [ '_regular_price' => '30', '_price' => '30', '_fishotel_selling_price' => '30' ] );
fh_master( 41, 40, '30' );
fh_master_save( $plugin, 41, [ 'selling_price' => '38.50' ] );
check( 'real price: Master Fish 38.5, product Regular, price, Selling Price all 38.5', '38.5' === fh_m( 41, '_selling_price' ) && [ '38.5', '38.5', '38.5' ] === fh_prices( 40 ), json_encode( fh_prices( 40 ) ) );
check( 'real price: no "no Selling Price" notice, no hint', false === strpos( fh_master_screen( $plugin, 41 ), 'No Selling Price yet' ) );
// The same price again: nothing written, nothing said.
fh_master_save( $plugin, 41, [ 'selling_price' => '38.5' ] );
check( 'same price again: unchanged', [ '38.5', '38.5', '38.5' ] === fh_prices( 40 ) );

// E. The sync on its own (any other writer of a Master Fish price).
fh_reset();
fh_product( 50, [ '_regular_price' => '45', '_price' => '45', '_fishotel_selling_price' => '45' ] );
fh_master( 51, 50, '45' );
foreach ( [ 0.0, '0', '', '0.00', 'n/a', -1.0 ] as $v ) {
    update_post_meta( 51, '_selling_price', $v );
    check( 'sync: Master Fish price ' . var_export( $v, true ) . ' never reaches the product', [ '45', '45', '45' ] === fh_prices( 50 ), json_encode( fh_prices( 50 ) ) );
}
update_post_meta( 51, '_selling_price', 47.0 );
check( 'sync: 47 still copies (Selling Price, Regular price, price)', [ '47', '47', '47' ] === fh_prices( 50 ), json_encode( fh_prices( 50 ) ) );

// F. Import Master Prices: blank / 0 cells are skipped and named.
fh_reset();
fh_product( 60, [ '_regular_price' => '30', '_price' => '30' ], 'Zero Test Goby' );
fh_master( 61, 60, '30', 'Zero Test Goby' );
fh_product( 62, [ '_regular_price' => '45', '_price' => '45' ], 'Real Price Test Blenny' );
fh_master( 63, 62, '45', 'Real Price Test Blenny' );
fh_product( 64, [ '_regular_price' => '12', '_price' => '12' ], 'Test Wrasse' );
fh_master( 65, 64, '12', 'Test Wrasse' );
$rows = [ [ 'Gobiodon inventus', '' ], [ 'Ecsenius fictus', '$52.00' ], [ 'Cirrhilabrus fictus', '0' ], [ 'Nobody fictus', '9' ] ];
$res  = fh_call( $plugin, 'apply_price_import', $rows, 0, 1, [ 'gobiodon inventus' => 61, 'ecsenius fictus' => 63, 'cirrhilabrus fictus' => 65 ] );
if ( is_array( $res ) ) {
    check( 'import: 1 updated, 1 not found, 2 skipped (named)', 1 === $res['updated'] && [ 'Nobody fictus' ] === $res['not_found'] && [ 'Gobiodon inventus', 'Cirrhilabrus fictus' ] === $res['skipped'], json_encode( $res ) );
}
check( 'import: blank cell → goby keeps $30 (Master Fish and product)', '30' === fh_m( 61, '_selling_price' ) && [ '30', '30', null ] === fh_prices( 60 ) );
check( 'import: 0 cell → wrasse keeps $12', '12' === fh_m( 65, '_selling_price' ) && [ '12', '12', null ] === fh_prices( 64 ) );
check( 'import: "$52.00" → blenny 52 on the Master Fish and the product', '52' === fh_m( 63, '_selling_price' ) && [ '52', '52', '52' ] === fh_prices( 62 ), json_encode( fh_prices( 62 ) ) );
$GLOBALS['fh_trans'][ 'fishotel_price_import_result_7' ] = [ 'updated' => 1, 'not_found' => [], 'skipped' => [ 'Gobiodon inventus' ] ];
$out = fh_out( function () use ( $plugin ) { if ( method_exists( $plugin, 'price_import_result_html' ) ) echo $plugin->price_import_result_html(); } );
check( 'import results: the skipped line names the fish', false !== strpos( $out, '1 fish was skipped' ) && false !== strpos( $out, 'Gobiodon inventus' ), $out );

// G. Create Woo Product from a Master Fish.
fh_reset();
fh_master( 71, 0, '' , 'Unpriced Test Basslet' );
$made = fh_call( $plugin, 'make_product_from_master', 71 );
if ( is_array( $made ) ) {
    $pid = $made['product_id'];
    check( 'create, no price: a draft product with NO price (not 0)', $pid > 0 && 'draft' === get_post( $pid )->post_status && null === fh_m( $pid, '_regular_price' ) && null === fh_m( $pid, '_price' ) && null === fh_m( $pid, '_fishotel_selling_price' ), json_encode( $GLOBALS['fh_meta'][ $pid ] ?? [] ) );
    check( 'create, no price: reported as not priced', false === $made['priced'] );
    check( 'create, no price: still linked to its Master Fish', '71' === fh_m( $pid, '_linked_fish_master' ) );
}
fh_master( 72, 0, '28', 'Priced Test Basslet' );
$made = fh_call( $plugin, 'make_product_from_master', 72 );
if ( is_array( $made ) ) {
    check( 'create, $28: priced as in 10.39', true === $made['priced'] && '28' === fh_m( $made['product_id'], '_regular_price' ) && '28' === fh_m( $made['product_id'], '_price' ) && '28' === fh_m( $made['product_id'], '_fishotel_selling_price' ) );
}
fh_screen( 'post', 'product' );
$_GET = [ 'fishotel_no_price' => '1', 'post' => '5000' ];
$out  = fh_out( function () use ( $plugin ) { if ( method_exists( $plugin, 'new_product_no_price_notice' ) ) $plugin->new_product_no_price_notice(); } );
check( 'create, no price: the product screen says so', false !== strpos( $out, 'has no Selling Price yet, so the new product has no price' ), $out );
$_GET = [];

// H. "Fish for sale at $0.00".
fh_reset();
fh_product( 100, [ '_regular_price' => '0', '_price' => '0', '_stock_status' => 'instock' ], 'Zero Test Goby' );       // simple fish, Master Fish linked
fh_master( 101, 100, '0' );
fh_product( 102, [ '_regular_price' => '45', '_price' => '45', '_stock_status' => 'instock' ], 'Real Price Test Blenny' );
fh_product( 103, [ '_price' => '0', '_stock_status' => 'instock' ], 'Blue Test Tang', 'product', 'publish', 0, [ 74, 'variable' ] ); // variable fish in a child of Quarantined Fish; WooCommerce copies its cheapest size's price (0) to it — listed once, as the size
fh_product( 104, [ '_regular_price' => '60', '_sale_price' => '0', '_price' => '0', '_stock_status' => 'instock' ], 'Blue Test Tang - 2-3.5"', 'product_variation', 'publish', 103, [] );
fh_product( 105, [ '_regular_price' => '0', '_price' => '0', '_stock_status' => 'outofstock' ], 'Blue Test Tang - 5"+', 'product_variation', 'publish', 103, [] );
fh_product( 106, [ '_regular_price' => '0', '_price' => '0', '_stock_status' => 'instock' ], 'Draft Test Fish', 'product', 'draft' );
fh_product( 107, [ '_regular_price' => '0', '_price' => '0', '_stock_status' => 'instock' ], 'Free Test Sticker', 'product', 'publish', 0, [ 290 ] ); // not a fish
fh_product( 108, [ '_regular_price' => '', '_price' => '', '_stock_status' => 'instock' ], 'Unpriced Test Fish' );       // blank: cannot be sold
fh_product( 109, [ '_regular_price' => '0.00', '_price' => '0.00', '_stock_status' => 'onbackorder' ], 'Backorder Test Fish', 'product', 'publish', 0, [] );
fh_master( 110, 109, '' );                                                                                                 // fish by its Master Fish only
$rows = fh_call( $plugin, 'zero_price_fish' );
if ( is_array( $rows ) ) {
    $titles = array_map( function ( $r ) { return $r['title']; }, $rows );
    sort( $titles );
    check( 'list: the goby, the tang size, the backorder fish — nothing else', [ 'Backorder Test Fish', 'Blue Test Tang - 2-3.5"', 'Zero Test Goby' ] === $titles, json_encode( $titles ) );
    foreach ( $rows as $r ) {
        if ( 'Blue Test Tang - 2-3.5"' === $r['title'] ) {
            check( 'list: a size links to its fish (the parent product) and says Sale price', false !== strpos( $r['edit_url'], 'post=103' ) && in_array( 'Sale price', $r['zero'], true ) && ! empty( $r['variation'] ) );
        }
    }
}
foreach ( [ [ 'edit', 'fish_master', 'edit-fish_master', true ], [ 'post', 'fish_master', 'fish_master', true ], [ 'toplevel_page_fishotel-batch-hq', '', 'toplevel_page_fishotel-batch-hq', true ], [ 'dashboard', '', 'dashboard', false ], [ 'edit', 'product', 'edit-product', false ] ] as $s ) {
    fh_screen( $s[0], $s[1], $s[2] );
    $out = fh_out( function () use ( $plugin ) { if ( method_exists( $plugin, 'zero_price_list_notice' ) ) $plugin->zero_price_list_notice(); } );
    check( "list shown on {$s[2]}: " . ( $s[3] ? 'yes' : 'no' ), $s[3] === ( false !== strpos( $out, 'Fish for sale at $0.00' ) ), $out );
}
fh_reset();
fh_product( 102, [ '_regular_price' => '45', '_price' => '45', '_stock_status' => 'instock' ], 'Real Price Test Blenny' );
fh_screen( 'edit', 'fish_master', 'edit-fish_master' );
$out = fh_out( function () use ( $plugin ) { if ( method_exists( $plugin, 'zero_price_list_notice' ) ) $plugin->zero_price_list_notice(); } );
check( 'list: none → the Master Fish Library says "None."', false !== strpos( $out, 'None. No fish is for sale at $0.00.' ), $out );
fh_screen( 'toplevel_page_fishotel-batch-hq', '', 'toplevel_page_fishotel-batch-hq' );
$out = fh_out( function () use ( $plugin ) { if ( method_exists( $plugin, 'zero_price_list_notice' ) ) $plugin->zero_price_list_notice(); } );
check( 'list: none → Batch HQ shows nothing', '' === $out, $out );

// ---------------------------------------------------------------------------
// Part 3 — the source.
// ---------------------------------------------------------------------------
echo "\nSource\n";
$root  = dirname( __DIR__ );
$main  = file_get_contents( $root . '/fishotel-batch-manager.php' );
$admin = file_get_contents( $root . '/includes/class-admin.php' );
$woo   = file_get_contents( $root . '/includes/class-woocommerce.php' );
check( 'main file loads the rules', false !== strpos( $main, "require_once FISHOTEL_PLUGIN_DIR . 'includes/class-zero-price.php';" ) );
foreach ( [
    "add_action( 'updated_post_meta', [\$this, 'sync_price_master_to_woo'], 10, 4 );",
    "add_action( 'admin_notices', [\$this, 'master_price_notice'] );",
    "add_action( 'admin_notices', [\$this, 'new_product_no_price_notice'] );",
    "add_action( 'admin_notices', [\$this, 'zero_price_list_notice'] );",
] as $line ) {
    check( 'main file registers: ' . $line, false !== strpos( $main, $line ) );
}
// Batch's dark pages set .notice to light text, but WordPress's ".notice p" rule (#1e1e1e) won, so the
// words of every notice on a Master Fish screen were dark grey on dark grey (seen on the throwaway site).
check( 'Batch dark pages: notice text is light (.notice p, .notice li)', false !== strpos( $admin, '.notice p, .notice li { color: #ddd !important; }' ) );
check( 'the old "floatval( $_POST[\'selling_price\'] ?? 0 )" write is gone', false === strpos( $admin, "floatval( \$_POST['selling_price'] ?? 0 )" ) );
check( 'the import no longer writes floatval( $price ) straight from the cell', false === strpos( $admin, "update_post_meta( \$sci_to_id[ \$key ], '_selling_price', floatval( \$price ) );" ) );
// Every write of a product's price from a Master Fish goes through the rule.
$files = glob( $root . '/includes/*.php' );
$writes = 0;
foreach ( $files as $f ) {
    $src = file_get_contents( $f );
    if ( preg_match_all( "/update_post_meta\(\s*\\\$(\w+),\s*'_(regular_price|price|sale_price)'/", $src, $m, PREG_OFFSET_CAPTURE ) ) {
        foreach ( $m[0] as $i => $hit ) {
            $writes++;
            $before = substr( $src, max( 0, $hit[1] - 900 ), 900 );
            check( basename( $f ) . ': writing ' . $m[2][ $i ][0] . ' on $' . $m[1][ $i ][0] . ' checks is_shop_price() first', false !== strpos( $before, 'FisHotel_Zero_Price::is_shop_price(' ) || false !== strpos( $before, "'priced'" ) );
        }
    }
}
check( 'the scan found the product price writes (sync + Create Woo Product)', $writes >= 4, (string) $writes );
check( 'no ->set_regular_price( from a Master Fish price', 0 === preg_match( "/set_regular_price\(\s*\\\$(price|selling|meta_value)/", implode( '', array_map( 'file_get_contents', $files ) ) ) );

echo "\n{$passes} passed, {$failures} failed.\n";
exit( $failures > 0 ? 1 : 0 );
