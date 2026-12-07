<?php
/**
 * Ship Day pick list tanks (10.40.2), on a site where WooCommerce's
 * wc_get_order() is not there (a broken or half-loaded shop): asking FisHotel
 * Tools where the fish are must never stop the pick list. A combined box's
 * inside orders cannot be loaded, so only the box's own fish lines are asked.
 * Its own process: wc_get_order() is never defined here.
 *
 * Invented orders and fish. Plain PHP, no WordPress.
 *
 *   php tests/ship-day-tanks-bare-test.php
 */

if ( 'cli' !== PHP_SAPI ) {
    exit;
}
define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['fh_filters'] = [];
function apply_filters( $tag, $value, ...$args ) {
    foreach ( $GLOBALS['fh_filters'][ $tag ] ?? [] as $cb ) {
        $value = $cb( $value, ...$args );
    }
    return $value;
}
function add_filter( $tag, $cb, $priority = 10, $args = 1 ) {
    $GLOBALS['fh_filters'][ $tag ][] = $cb;
}
function remove_filter( $tag, $cb, $priority = 10 ) {
    foreach ( $GLOBALS['fh_filters'][ $tag ] ?? [] as $i => $registered ) {
        if ( $registered === $cb ) {
            unset( $GLOBALS['fh_filters'][ $tag ][ $i ] );
        }
    }
}
function wp_timezone() {
    return new DateTimeZone( 'America/Chicago' );
}
function esc_html( $s ) {
    return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
}
function esc_attr( $s ) {
    return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
}
function esc_url( $s ) {
    return (string) $s;
}
function admin_url( $path = '' ) {
    return 'https://example.test/wp-admin/' . ltrim( (string) $path, '/' );
}
function add_query_arg( $key, $value, $url ) {
    return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . rawurlencode( $key ) . '=' . rawurlencode( $value );
}
function is_wp_error( $thing ) {
    return $thing instanceof WP_Error;
}
class WP_Error {
    private $message;
    public function __construct( $code = '', $message = '' ) {
        $this->message = $message;
    }
    public function get_error_message() {
        return $this->message;
    }
}
$GLOBALS['fh_options'] = [];
function get_option( $key, $default = false ) {
    return array_key_exists( $key, $GLOBALS['fh_options'] ) ? $GLOBALS['fh_options'][ $key ] : $default;
}
$GLOBALS['fh_writes'] = 0;
function update_option( $key, $value, $autoload = null ) {
    $GLOBALS['fh_writes']++;
    $GLOBALS['fh_options'][ $key ] = $value;
    return true;
}

class FH_T_Product {
    private $id;
    public function __construct( $id ) {
        $this->id = $id;
    }
    public function get_id() {
        return $this->id;
    }
    public function get_parent_id() {
        return 0;
    }
    public function get_description() {
        return '';
    }
    public function get_name() {
        return 'Product ' . $this->id;
    }
}
class FH_T_Item {
    private $id;
    private $name;
    private $qty;
    private $product;
    private $meta;
    public function __construct( $id, $name, $qty, $product = null, $meta = [] ) {
        $this->id      = $id;
        $this->name    = $name;
        $this->qty     = $qty;
        $this->product = $product;
        $this->meta    = $meta;
    }
    public function get_id() {
        return $this->id;
    }
    public function get_type() {
        return 'line_item';
    }
    public function get_name() {
        return $this->name;
    }
    public function get_quantity() {
        return $this->qty;
    }
    public function get_product() {
        return $this->product;
    }
    public function get_product_id() {
        return is_object( $this->product ) ? (int) $this->product->get_id() : 0;
    }
    public function get_variation_id() {
        return 0;
    }
    public function get_meta( $key ) {
        return $this->meta[ $key ] ?? '';
    }
    public function get_total() {
        return 0;
    }
}
class FH_T_Order {
    public $id;
    public $status;
    public $meta;
    public $items;
    public function __construct( $id, $status, $meta = [], $items = [] ) {
        $this->id     = $id;
        $this->status = $status;
        $this->meta   = $meta;
        $this->items  = $items;
    }
    public function get_id() {
        return $this->id;
    }
    public function get_order_number() {
        return (string) $this->id;
    }
    public function get_status() {
        return $this->status;
    }
    public function has_status( $statuses ) {
        return in_array( $this->status, (array) $statuses, true );
    }
    public function get_meta( $key ) {
        return $this->meta[ $key ] ?? '';
    }
    public function get_items( $types = 'line_item' ) {
        return in_array( 'line_item', (array) $types, true ) ? $this->items : [];
    }
    public function get_qty_refunded_for_item( $item_id ) {
        return 0;
    }
    public function __call( $name, $args ) {
        if ( 'get_shipping_city' === $name ) {
            return 'Sampletown';
        }
        if ( 'get_shipping_state' === $name ) {
            return 'VA';
        }
        if ( 'get_shipping_first_name' === $name ) {
            return 'Robin';
        }
        if ( 'get_shipping_last_name' === $name ) {
            return 'Example';
        }
        return '';
    }
    public function get_customer_note() {
        return '';
    }
    public function get_edit_order_url() {
        return 'https://example.test/wp-admin/post.php?post=' . $this->id . '&action=edit';
    }
}
$GLOBALS['fh_terms'] = [ 10 => [ 'quarantined-fish' ] ];
function get_the_terms( $pid, $tax ) {
    $slugs = $GLOBALS['fh_terms'][ (int) $pid ] ?? null;
    return null === $slugs ? false : array_map( function ( $s ) { return (object) [ 'slug' => $s ]; }, $slugs );
}

require_once dirname( __DIR__ ) . '/includes/class-ship-day.php';

$passes   = 0;
$failures = 0;
function check( $label, $cond, $detail = '' ) {
    global $passes, $failures;
    if ( $cond ) {
        $passes++;
        echo "  ok   - {$label}\n";
    } else {
        $failures++;
        echo "  FAIL - {$label}" . ( '' !== $detail ? " [{$detail}]" : '' ) . "\n";
    }
}

$GLOBALS['fh_tank_calls'] = [];
/** FisHotel Tools' contract, as a stand-in: every call recorded. */
function fishotel_cleanroom_line_tanks( $items ) {
    $ids = [];
    foreach ( (array) $items as $item ) {
        $ids[] = (int) $item->get_id();
    }
    $GLOBALS['fh_tank_calls'][] = $ids;
    return [ 'buildings' => 1, 'lines' => [] ];
}

$fish = new FH_T_Product( 10 );
$box  = new FH_T_Order( 704, 'fulfillment', [ '_fishotel_is_fulfillment' => '1', '_fishotel_fulfillment_sources' => '801' ], [ 9 => new FH_T_Item( 9, 'Sample Angel', 1, $fish ) ] );
$own  = new FH_T_Order( 705, 'processing', [], [ 11 => new FH_T_Item( 11, 'Sample Tang', 2, $fish ) ] );

check( 'wc_get_order() is not there in this process', ! function_exists( 'wc_get_order' ) );
$error = '';
try {
    FisHotel_Ship_Day::tanks_begin( [ $box, $own ] );
} catch ( \Throwable $e ) {
    $error = get_class( $e ) . ': ' . $e->getMessage();
}
FisHotel_Ship_Day::tanks_end();
check( 'a combined box on a shop without wc_get_order(): no error', '' === $error, $error );
check( '… Tools is still asked once, for the fish lines it can see', 1 === count( $GLOBALS['fh_tank_calls'] ) && [ 9, 11 ] === ( $GLOBALS['fh_tank_calls'][0] ?? null ), json_encode( $GLOBALS['fh_tank_calls'] ) );

echo "\n{$passes} passed, {$failures} failed.\n";
exit( $failures > 0 ? 1 : 0 );
