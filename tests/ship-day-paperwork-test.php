<?php
/**
 * Ship Day → "Print the day's paperwork" (10.35): the plan the browser turns
 * into BROTHER_shipday_<date>.pdf and RX106HD_shipday_<date>.pdf.
 *
 *   php tests/ship-day-paperwork-test.php
 *
 * Plain PHP, no PHPUnit, no WordPress: the WordPress / WooCommerce / invoice
 * plugin functions the code calls are stood in for below, and the admin +
 * AJAX traits run on a small host class. Exits 1 on any failure, 0 when
 * everything passes. The browser half (merging, drawing) is checked by
 * tests/ship-day-paperwork-js-test.js under node.
 *
 * CLI only: the plugin zip ships this directory.
 */

if ( 'cli' !== PHP_SAPI ) {
    exit;
}

if ( defined( 'WPINC' ) ) {
    echo "Runs without WordPress only (it stands in for WordPress and the invoice plugin).\n";
    exit( 0 );
}

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

/* ── WordPress stand-ins ─────────────────────────────────────────── */

$GLOBALS['fh_filters']  = [];
$GLOBALS['fh_options']  = [];
$GLOBALS['fh_can']      = true;
$GLOBALS['fh_scripts']  = [];
$GLOBALS['fh_writes']   = 0; // any order write would bump this

function apply_filters( $tag, $value, ...$args ) {
    foreach ( $GLOBALS['fh_filters'][ $tag ] ?? [] as $cb ) {
        $value = call_user_func( $cb, $value, ...$args );
    }
    return $value;
}
function add_filter( $tag, $cb, $priority = 10, $args = 1 ) {
    $GLOBALS['fh_filters'][ $tag ][] = $cb;
    return true;
}
function remove_filter( $tag, $cb, $priority = 10 ) {
    return true;
}
function add_action( $tag, $cb, $priority = 10, $args = 1 ) {
    return true;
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
/** Like WordPress: & becomes &#038; (the invoice plugin's link comes back this way). */
function esc_url( $s ) {
    return str_replace( '&', '&#038;', (string) $s );
}
function esc_js( $s ) {
    return addslashes( (string) $s );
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
function current_user_can( $cap ) {
    return (bool) $GLOBALS['fh_can'];
}
function get_option( $key, $default = false ) {
    return array_key_exists( $key, $GLOBALS['fh_options'] ) ? $GLOBALS['fh_options'][ $key ] : $default;
}
function update_option( $key, $value, $autoload = null ) {
    $GLOBALS['fh_options'][ $key ]          = $value;
    $GLOBALS['fh_option_autoload'][ $key ] = $autoload;
    return true;
}
function wp_create_nonce( $action ) {
    return 'nonce-' . $action;
}
function wp_verify_nonce( $nonce, $action ) {
    return 'nonce-' . $action === $nonce ? 1 : false;
}
function wp_nonce_field( $action, $name = '_wpnonce', $referer = true, $echo = true ) {
    return '<input type="hidden" name="' . $name . '" value="nonce-' . $action . '">';
}
class FH_Die extends Exception {}
function check_admin_referer( $action ) {
    if ( ( $_POST['_wpnonce'] ?? '' ) !== 'nonce-' . $action ) {
        throw new FH_Die( 'The link you followed has expired.' );
    }
    return 1;
}
function sanitize_key( $s ) {
    return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) );
}
function sanitize_text_field( $s ) {
    return trim( strip_tags( (string) $s ) );
}
function wp_unslash( $s ) {
    return $s;
}
function wp_die( $msg = '' ) {
    throw new FH_Die( (string) $msg );
}
class FH_Redirect extends Exception {
    public $to;
    public function __construct( $to ) {
        parent::__construct( 'redirect' );
        $this->to = $to;
    }
}
function wp_safe_redirect( $to ) {
    throw new FH_Redirect( $to );
}
class FH_Json extends Exception {
    public $ok;
    public $data;
    public function __construct( $ok, $data ) {
        parent::__construct( 'json' );
        $this->ok   = $ok;
        $this->data = $data;
    }
}
function wp_send_json_success( $data = null ) {
    throw new FH_Json( true, $data );
}
function wp_send_json_error( $data = null ) {
    throw new FH_Json( false, $data );
}
function menu_page_url( $slug, $echo = true ) {
    return '';
}
function plugins_url( $path, $file ) {
    return 'https://example.test/wp-content/plugins/fishotel-batch-manager/' . $path;
}
function wp_enqueue_script( $handle, $src = '', $deps = [], $ver = false, $footer = false ) {
    $GLOBALS['fh_scripts'][ $handle ] = [ 'src' => $src, 'deps' => $deps, 'ver' => $ver, 'footer' => $footer ];
}
define( 'FISHOTEL_PLUGIN_FILE', dirname( __DIR__ ) . '/fishotel-batch-manager.php' );
define( 'FISHOTEL_VERSION', '10.36' );

/* Media Library: 501 and 502 are PDFs, 503 an image, 504 a PDF whose file is gone. */
$GLOBALS['fh_media'] = [
    501 => [ 'mime' => 'application/pdf', 'file' => __FILE__, 'title' => 'Acclimation sheet' ],
    502 => [ 'mime' => 'application/pdf', 'file' => __FILE__, 'title' => 'Shipping labels' ],
    503 => [ 'mime' => 'image/jpeg', 'file' => __FILE__, 'title' => 'A picture' ],
    504 => [ 'mime' => 'application/pdf', 'file' => '/nowhere/gone.pdf', 'title' => 'Gone' ],
];
function get_post_mime_type( $id ) {
    return $GLOBALS['fh_media'][ (int) $id ]['mime'] ?? false;
}
function get_attached_file( $id ) {
    return $GLOBALS['fh_media'][ (int) $id ]['file'] ?? false;
}
function wp_get_attachment_url( $id ) {
    return isset( $GLOBALS['fh_media'][ (int) $id ] ) ? 'https://example.test/wp-content/uploads/file-' . (int) $id . '.pdf' : false;
}
function get_the_title( $id ) {
    return $GLOBALS['fh_media'][ (int) $id ]['title'] ?? '';
}
function wp_get_attachment_image_url( $id, $size ) {
    return 'https://example.test/wp-content/uploads/img-' . (int) $id . '-' . $size . '.jpg';
}
function get_posts( $args ) {
    $out = [];
    foreach ( $GLOBALS['fh_media'] as $id => $m ) {
        if ( $m['mime'] === ( $args['post_mime_type'] ?? '' ) ) {
            $out[] = (object) [ 'ID' => $id, 'post_title' => $m['title'] ];
        }
    }
    return $out;
}

/* ── Orders, products ─────────────────────────────────────────────── */

class FH_P_Product {
    public $id;
    public $name;
    public $desc;
    public function __construct( $id, $name, $desc = '' ) {
        $this->id   = $id;
        $this->name = $name;
        $this->desc = $desc;
    }
    public function get_id() {
        return $this->id;
    }
    public $parent = 0; // a variation's parent product id
    public function get_parent_id() {
        return $this->parent;
    }
    public function get_name() {
        return $this->name;
    }
    public function get_description() {
        return $this->desc;
    }
    public function get_price() {
        return '125';
    }
    public function get_image_id() {
        return 900 + $this->id;
    }
    public $meta = []; // e.g. '_gift_card' => 'yes' (how the shop's gift cards are marked)
    public function get_meta( $key ) {
        return $this->meta[ $key ] ?? '';
    }
}
/** The invoice plugin's own item-meta printer (a stand-in: records what it was asked for). */
function wpo_ips_display_item_meta( $item, array $args = [] ) {
    if ( ! empty( $GLOBALS['fh_meta_throw'] ) ) {
        throw new \RuntimeException( 'meta failed' );
    }
    $GLOBALS['fh_meta_shown'][] = [ (int) $item->get_id(), $args['echo'] ?? true ];
    return '<ul class="wc-item-meta"><li>Size: Medium</li></ul>';
}
class FH_P_Item {
    public $id;
    public $name;
    public $qty;
    public $product;
    public $meta;
    public $total = 0.0; // the line's subtotal (what the customer paid for it)
    public function __construct( $id, $name, $qty, $product, $meta = [] ) {
        $this->id      = $id;
        $this->name    = $name;
        $this->qty     = $qty;
        $this->product = $product;
        $this->meta    = $meta;
    }
    public function get_id() {
        return $this->id;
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
        return $this->product ? $this->product->get_id() : 0;
    }
    public function get_variation_id() {
        return 0;
    }
    public function get_meta( $key ) {
        return $this->meta[ $key ] ?? '';
    }
}
class FH_P_Order {
    public $id;
    public $status;
    public $meta;
    public $items;
    public function __construct( $id, $status, $meta, $items ) {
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
    public function has_status( $s ) {
        return in_array( $this->status, (array) $s, true );
    }
    public function get_meta( $key ) {
        return $this->meta[ $key ] ?? '';
    }
    public function update_meta_data( $k, $v ) {
        $GLOBALS['fh_writes']++;
    }
    public function save() {
        $GLOBALS['fh_writes']++;
    }
    public function add_order_note( $n ) {
        $GLOBALS['fh_writes']++;
    }
    public function get_items( $types = 'line_item' ) {
        return $this->items;
    }
    /** As WooCommerce: the line's subtotal as money (what the invoice plugin prints in the price column). */
    public function get_formatted_line_subtotal( $item ) {
        return wc_price( (float) $item->total );
    }
    public $refunds = []; // item id => qty refunded
    public function get_qty_refunded_for_item( $id ) {
        return -1 * (int) ( $this->refunds[ (int) $id ] ?? 0 ); // WooCommerce reports refunds as negatives
    }
    public function get_customer_note() {
        return (string) ( $this->extra['get_customer_note'] ?? '' );
    }
    public function get_edit_order_url() {
        return 'https://example.test/wp-admin/post.php?post=' . $this->id;
    }
    public function get_order_key() {
        return 'wc_order_' . $this->id;
    }
    public $extra = []; // per-order answers (billing e-mail, customer id, street, ...)
    public function __call( $name, $args ) {
        if ( array_key_exists( $name, $this->extra ) ) {
            return $this->extra[ $name ];
        }
        // One ship-to name per box (an order inside box N, and the box itself, are "Pat ReeferN"), else per order.
        $map = [ 'get_shipping_first_name' => 'Pat', 'get_shipping_last_name' => 'Reefer' . ( $this->meta['_fishotel_fulfilled_by_order'] ?? $this->id ), 'get_shipping_city' => 'Austin', 'get_shipping_state' => 'TX', 'get_shipping_postcode' => '78701' ];
        return $map[ $name ] ?? '';
    }
}
$GLOBALS['fh_orders']   = [];
$GLOBALS['fh_products'] = [];
function wc_get_orders( $args ) {
    $out = [];
    foreach ( $GLOBALS['fh_orders'] as $o ) {
        if ( in_array( $o->status, (array) $args['status'], true ) ) {
            $out[] = $o;
        }
    }
    return $out;
}
function wc_get_order( $id ) {
    return $GLOBALS['fh_orders'][ (int) $id ] ?? false;
}
function wc_get_product( $id ) {
    return $GLOBALS['fh_products'][ (int) $id ] ?? false;
}
function wc_price( $amount ) {
    return '<span class="woocommerce-Price-amount amount"><bdi><span class="woocommerce-Price-currencySymbol">&#36;</span>' . number_format( (float) $amount, 2 ) . '</bdi></span>';
}
function get_the_terms( $pid, $tax ) {
    return 10 === (int) $pid ? [ (object) [ 'slug' => 'quarantined-fish' ] ] : ( 70 <= (int) $pid ? [ (object) [ 'slug' => 'invoices' ] ] : [ (object) [ 'slug' => 'medications' ] ] );
}

require_once dirname( __DIR__ ) . '/includes/class-ship-day.php';
require_once dirname( __DIR__ ) . '/includes/class-ship-day-paperwork.php';
require_once dirname( __DIR__ ) . '/includes/class-ship-day-today-line.php';
require_once dirname( __DIR__ ) . '/includes/class-us-dates.php'; // the AJAX handlers read a posted date through it
require_once dirname( __DIR__ ) . '/includes/class-ajax.php';
require_once dirname( __DIR__ ) . '/includes/class-admin.php';

/** The plugin class, as far as this page goes. */
class FH_Paper_Host {
    use FisHotel_Ajax;
    use FisHotel_Admin;
}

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
function section( $title ) {
    echo "\n{$title}\n";
}
function fh_json( callable $fn ) {
    try {
        $fn();
    } catch ( FH_Json $j ) {
        return $j;
    }
    return null;
}
function fh_capture( callable $fn ) {
    ob_start();
    try {
        $fn();
    } catch ( FH_Die $e ) {
        echo '[wp_die: ' . $e->getMessage() . ']';
    }
    return (string) ob_get_clean();
}

/* ── Pure helpers ─────────────────────────────────────────────────── */

section( 'settings: defaults, bounds, only PDFs from the Media Library' );
check( 'nothing saved: no files, 4 labels per box', [ 'acclimation_id' => 0, 'labels_id' => 0, 'label_copies' => 4 ] === FisHotel_Ship_Day_Paperwork::normalize_settings( false ) );
check( 'label count kept between 1 and 20', 1 === FisHotel_Ship_Day_Paperwork::normalize_settings( [ 'label_copies' => 0 ] )['label_copies'] && 20 === FisHotel_Ship_Day_Paperwork::normalize_settings( [ 'label_copies' => 99 ] )['label_copies'] && 6 === FisHotel_Ship_Day_Paperwork::normalize_settings( [ 'label_copies' => '6' ] )['label_copies'] && 4 === FisHotel_Ship_Day_Paperwork::normalize_settings( [ 'label_copies' => 'lots' ] )['label_copies'] );
$is_pdf = [ 'FisHotel_Ship_Day_Paperwork', 'is_pdf_attachment' ];
check( 'the form: a PDF attachment is kept, an image or a missing id is cleared', [ 'acclimation_id' => 501, 'labels_id' => 0, 'label_copies' => 3 ] === FisHotel_Ship_Day_Paperwork::settings_from_post( [ 'acclimation_id' => '501', 'labels_id' => '503', 'label_copies' => '3' ], $is_pdf ) && 0 === FisHotel_Ship_Day_Paperwork::settings_from_post( [ 'acclimation_id' => '777' ], $is_pdf )['acclimation_id'] );
check( 'the form: junk (arrays, negatives) never gets through', [ 'acclimation_id' => 0, 'labels_id' => 0, 'label_copies' => 4 ] === FisHotel_Ship_Day_Paperwork::settings_from_post( [ 'acclimation_id' => [ 501 ], 'labels_id' => '-502', 'label_copies' => [] ], $is_pdf ) );

section( 'file names' );
check( 'named by the ship date (delivery Fri 20th → ship Thu 19th)', [ 'brother' => 'BROTHER_shipday_2026-11-19.pdf', 'rx' => 'RX106HD_shipday_2026-11-19.pdf' ] === FisHotel_Ship_Day_Paperwork::file_names( '2026-11-20' ) );
check( 'across the DST change and month ends', 'BROTHER_shipday_2026-10-31.pdf' === FisHotel_Ship_Day_Paperwork::file_names( '2026-11-01' )['brother'] && 'RX106HD_shipday_2026-03-08.pdf' === FisHotel_Ship_Day_Paperwork::file_names( '2026-03-09' )['rx'] );
check( 'no date, no names', null === FisHotel_Ship_Day_Paperwork::file_names( '2026-02-30' ) && null === FisHotel_Ship_Day_Paperwork::file_names( '' ) );

section( '"Invoice" products: which get a product sheet' );
check( 'is_invoice_name(): "Invoice" anywhere in the name, any case — also inside a word, as the old routine matched', FisHotel_Ship_Day_Paperwork::is_invoice_name( 'Invoice #3 - Sam' ) && FisHotel_Ship_Day_Paperwork::is_invoice_name( 'Group order invoice' ) && FisHotel_Ship_Day_Paperwork::is_invoice_name( 'INVOICES' ) && FisHotel_Ship_Day_Paperwork::is_invoice_name( 'FishInvoice 12' ) && ! FisHotel_Ship_Day_Paperwork::is_invoice_name( 'Hectors Goby' ) && ! FisHotel_Ship_Day_Paperwork::is_invoice_name( 'Invo ice' ) && ! FisHotel_Ship_Day_Paperwork::is_invoice_name( [ 'Invoice' ] ) );
$lines = [
    [ 'name' => 'Hectors Goby', 'product_name' => 'Hectors Goby', 'product_id' => 10, 'qty' => 1, 'meta' => [] ],
    [ 'name' => 'Invoice - Sam', 'product_name' => 'Invoice - Sam', 'product_id' => 71, 'qty' => 1, 'meta' => [] ],
    [ 'name' => 'Custom bill', 'product_name' => 'Invoice #72', 'product_id' => 72, 'qty' => 1, 'meta' => [] ],
    [ 'name' => 'Yellow Tang', 'product_name' => '', 'product_id' => 0, 'qty' => 1, 'meta' => [ '_fh_invoice_fish' => '1', '_fh_invoice_product_id' => '73' ] ],
    [ 'name' => 'Mandarin', 'product_name' => '', 'product_id' => 0, 'qty' => 1, 'meta' => [ '_fh_invoice_fish' => 'yes', '_fh_invoice_product_id' => '73' ] ],
    [ 'name' => 'Invoice - Shipped', 'product_name' => 'Invoice - Shipped', 'product_id' => 74, 'qty' => 1, 'meta' => [ '_fishotel_line_status' => 'shipped' ] ],
    [ 'name' => 'Invoice - Never', 'product_name' => 'Invoice - Never', 'product_id' => 75, 'qty' => 1, 'meta' => [ '_fishotel_line_status' => 'na' ] ],
    [ 'name' => 'Invoice - Refunded', 'product_name' => 'Invoice - Refunded', 'product_id' => 76, 'qty' => 0, 'meta' => [] ],
    [ 'name' => 'Invoice - Sam', 'product_name' => 'Invoice - Sam', 'product_id' => 71, 'qty' => 1, 'meta' => [] ],
    [ 'name' => 'Invoice - deleted product', 'product_name' => '', 'product_id' => 0, 'qty' => 1, 'meta' => [] ],
];
check( 'by line name or product name; once each, in line order — the fish of an itemised invoice (73) get NO sheet', [ 71, 72 ] === FisHotel_Ship_Day_Paperwork::invoice_product_ids( $lines ), json_encode( FisHotel_Ship_Day_Paperwork::invoice_product_ids( $lines ) ) );
check( 'no "Invoice" product → no product sheet', [] === FisHotel_Ship_Day_Paperwork::invoice_product_ids( [ $lines[0] ] ) );

section( 'an invoice split into one line per fish gets no product sheet (the paper invoice lists the fish)' );
$split = [
    [ 'name' => 'Yellow Tang', 'product_name' => '', 'product_id' => 0, 'qty' => 1, 'meta' => [ '_fh_invoice_fish' => '1', '_fh_invoice_product_id' => '81' ] ],
    [ 'name' => 'Royal Gramma', 'product_name' => 'Royal Gramma', 'product_id' => 15, 'qty' => 2, 'meta' => [ '_fh_invoice_fish' => '1', '_fh_invoice_product_id' => '81' ] ],
];
check( 'split fish lines alone: no sheet', [] === FisHotel_Ship_Day_Paperwork::invoice_product_ids( $split ), json_encode( FisHotel_Ship_Day_Paperwork::invoice_product_ids( $split ) ) );
$split_named = [
    [ 'name' => 'Invoice correction', 'product_name' => '', 'product_id' => 0, 'qty' => 1, 'meta' => [ '_fh_invoice_fish' => '1', '_fh_invoice_product_id' => '81' ] ],
    [ 'name' => 'Invoice correction', 'product_name' => 'Old Invoice Goby', 'product_id' => 16, 'qty' => 1, 'meta' => [ '_fh_invoice_fish' => '1', '_fh_invoice_product_id' => '81' ] ],
    [ 'name' => 'Clownfish', 'product_name' => 'Invoice - shop pick', 'product_id' => 17, 'qty' => 1, 'meta' => [ '_fh_invoice_fish' => 'yes', '_fh_invoice_product_id' => '81' ] ],
];
check( 'a split fish line whose own name or shop product has the word "Invoice": still no sheet (no wrong sheet for its shop product either)', [] === FisHotel_Ship_Day_Paperwork::invoice_product_ids( $split_named ), json_encode( FisHotel_Ship_Day_Paperwork::invoice_product_ids( $split_named ) ) );
// The kept line exactly as the theme writes it (attach_fallback): it carries its own product id and the fish snapshot.
$kept_meta = [ '_fh_invoice_product_id' => '82', '_fh_invoice_lines' => '[{"name":"Flame Angel","qty":1,"price":"0","kind":"fish"}]', 'Includes' => 'Flame Angel x1' ];
$kept      = [ 'name' => 'Pat Invoice (12/7/26)', 'product_name' => 'Pat Invoice (12/7/26)', 'product_id' => 82, 'qty' => 1, 'meta' => $kept_meta ];
check( 'an invoice kept as ONE line still gets its sheet, as before', [ 82 ] === FisHotel_Ship_Day_Paperwork::invoice_product_ids( [ $kept ] ) );
check( 'one box holding a split invoice and a kept-whole invoice: only the kept-whole one gets a sheet', [ 82 ] === FisHotel_Ship_Day_Paperwork::invoice_product_ids( array_merge( $split_named, [ $kept ], $split ) ), json_encode( FisHotel_Ship_Day_Paperwork::invoice_product_ids( array_merge( $split_named, [ $kept ], $split ) ) ) );
$flag_lines = [ [ 'name' => 'Invoice - Lee', 'product_name' => 'Invoice - Lee', 'product_id' => 83, 'qty' => 1, 'meta' => [ '_fh_invoice_fish' => '0' ] ], [ 'name' => 'Invoice - Kim', 'product_name' => 'Invoice - Kim', 'product_id' => 86, 'qty' => 1, 'meta' => [ '_fh_invoice_fish' => '' ] ] ];
check( 'the split flag only counts when set: "0" or empty is an ordinary line (each line gets its own sheet)', [ 83, 86 ] === FisHotel_Ship_Day_Paperwork::invoice_product_ids( $flag_lines ), json_encode( FisHotel_Ship_Day_Paperwork::invoice_product_ids( $flag_lines ) ) );
$inv82 = new FH_P_Product( 82, 'Pat Invoice (12/7/26)' );
$inv_order = new FH_P_Order( 301, 'processing', [], [
    1 => new FH_P_Item( 1, 'Invoice correction', 1, null, [ '_fh_invoice_fish' => '1', '_fh_invoice_product_id' => '81' ] ),
    2 => new FH_P_Item( 2, 'Pat Invoice (12/7/26)', 1, $inv82, $kept_meta ),
    3 => new FH_P_Item( 3, 'Yellow Tang', 1, null, [ '_fh_invoice_fish' => '1', '_fh_invoice_product_id' => '81' ] ),
    4 => new FH_P_Item( 4, 'Clownfish', 1, new FH_P_Product( 17, 'Invoice - shop pick' ), [ '_fh_invoice_fish' => '1', '_fh_invoice_product_id' => '81' ] ),
] );
check( 'read from a real order\'s lines (order_lines()): only the kept-whole invoice', [ 82 ] === FisHotel_Ship_Day_Paperwork::invoice_product_ids( FisHotel_Ship_Day_Paperwork::order_lines( $inv_order ) ), json_encode( FisHotel_Ship_Day_Paperwork::order_lines( $inv_order ) ) );
check( 'order_lines() reads the split flag: a split fish line whose shop product is named "Invoice …" gives no sheet', [ '1', '1', '1' ] === array_values( array_filter( array_map( function ( $l ) { return $l['meta']['_fh_invoice_fish']; }, FisHotel_Ship_Day_Paperwork::order_lines( $inv_order ) ) ) ) && ! in_array( 17, FisHotel_Ship_Day_Paperwork::invoice_product_ids( FisHotel_Ship_Day_Paperwork::order_lines( $inv_order ) ), true ) );

section( 'the same invoice split AND still on the order as one "Invoice" line: no sheet (as on the pick list)' );
$leftover = [ 'name' => 'Kim Invoice', 'product_name' => 'Kim Invoice', 'product_id' => 81, 'qty' => 1, 'meta' => [] ];
check( 'the leftover "Invoice" line of invoice 81, whose fish are split on this order: no sheet', [] === FisHotel_Ship_Day_Paperwork::invoice_product_ids( array_merge( $split, [ $leftover ] ) ), json_encode( FisHotel_Ship_Day_Paperwork::invoice_product_ids( array_merge( $split, [ $leftover ] ) ) ) );
check( 'also when the leftover line comes first', [] === FisHotel_Ship_Day_Paperwork::invoice_product_ids( array_merge( [ $leftover ], $split ) ) );
check( 'a split line that already shipped still says its invoice is split (the pick list reads it the same way)', [] === FisHotel_Ship_Day_Paperwork::invoice_product_ids( [ [ 'name' => 'Yellow Tang', 'product_name' => '', 'product_id' => 0, 'qty' => 1, 'meta' => [ '_fh_invoice_fish' => '1', '_fh_invoice_product_id' => '81', '_fishotel_line_status' => 'shipped' ] ], $leftover ] ) );
check( 'another invoice kept as one line on the same order still gets its sheet', [ 82 ] === FisHotel_Ship_Day_Paperwork::invoice_product_ids( array_merge( $split, [ $leftover, $kept ] ) ), json_encode( FisHotel_Ship_Day_Paperwork::invoice_product_ids( array_merge( $split, [ $leftover, $kept ] ) ) ) );
check( 'only a line with the split flag names a split invoice: the kept line\'s own invoice id does not hide it', [ 82 ] === FisHotel_Ship_Day_Paperwork::invoice_product_ids( [ $kept, $kept ] ) );
check( 'a line whose split flag is "0" or empty names no split invoice: the kept line keeps its sheet', [ 82 ] === FisHotel_Ship_Day_Paperwork::invoice_product_ids( [ [ 'name' => 'Yellow Tang', 'product_name' => '', 'product_id' => 0, 'qty' => 1, 'meta' => [ '_fh_invoice_fish' => '0', '_fh_invoice_product_id' => '82' ] ], [ 'name' => 'Mandarin', 'product_name' => '', 'product_id' => 0, 'qty' => 1, 'meta' => [ '_fh_invoice_fish' => '', '_fh_invoice_product_id' => '82' ] ], $kept ] ) );
check( 'a split line with no invoice id hides no kept line', [ 81 ] === FisHotel_Ship_Day_Paperwork::invoice_product_ids( [ [ 'name' => 'Yellow Tang', 'product_name' => '', 'product_id' => 0, 'qty' => 1, 'meta' => [ '_fh_invoice_fish' => '1' ] ], $leftover ] ) );
$inv81 = new FH_P_Product( 81, 'Kim Invoice' );
$left_order = new FH_P_Order( 302, 'processing', [], [
    1 => new FH_P_Item( 1, 'Yellow Tang', 1, null, [ '_fh_invoice_fish' => '1', '_fh_invoice_product_id' => '81' ] ),
    2 => new FH_P_Item( 2, 'Kim Invoice', 1, $inv81 ),
    3 => new FH_P_Item( 3, 'Pat Invoice (12/7/26)', 1, $inv82, $kept_meta ),
] );
check( 'read from a real order: only the kept-whole invoice 82', [ 82 ] === FisHotel_Ship_Day_Paperwork::invoice_product_ids( FisHotel_Ship_Day_Paperwork::order_lines( $left_order ) ), json_encode( FisHotel_Ship_Day_Paperwork::order_lines( $left_order ) ) );

section( 'an invoice is found by its name OR its "invoices" shop category (as the theme and the pick list find it)' );
$cat_only = [ 'name' => 'Group order Dec', 'product_name' => 'Group order Dec', 'product_id' => 84, 'qty' => 1, 'meta' => [ '_fh_invoice_product_id' => '84' ], 'categories' => [ 'invoices' ] ];
check( 'kept as one line, in the "invoices" category, no "Invoice" in its name: gets its sheet', [ 84 ] === FisHotel_Ship_Day_Paperwork::invoice_product_ids( [ $cat_only ] ) );
check( 'the category match ignores case and spaces', [ 84 ] === FisHotel_Ship_Day_Paperwork::invoice_product_ids( [ [ 'categories' => [ ' Invoices ' ] ] + $cat_only ] ) );
check( 'a product in another category, no "Invoice" in its name: no sheet', [] === FisHotel_Ship_Day_Paperwork::invoice_product_ids( [ [ 'categories' => [ 'quarantined-fish' ] ] + $cat_only ] ) );
check( 'a split fish line whose shop product is in the "invoices" category: still no sheet', [] === FisHotel_Ship_Day_Paperwork::invoice_product_ids( [ [ 'meta' => [ '_fh_invoice_fish' => '1', '_fh_invoice_product_id' => '84' ] ] + $cat_only ] ) );
check( 'a category-only invoice split on the same order: its leftover line gets no sheet', [] === FisHotel_Ship_Day_Paperwork::invoice_product_ids( [ [ 'name' => 'Yellow Tang', 'product_name' => '', 'product_id' => 0, 'qty' => 1, 'meta' => [ '_fh_invoice_fish' => '1', '_fh_invoice_product_id' => '84' ] ], $cat_only ] ) );
$cat_order = new FH_P_Order( 303, 'processing', [], [
    1 => new FH_P_Item( 1, 'Group order Dec', 1, new FH_P_Product( 84, 'Group order Dec' ), [ '_fh_invoice_product_id' => '84' ] ),
    2 => new FH_P_Item( 2, 'Hectors Goby', 1, new FH_P_Product( 10, 'Hectors Goby' ) ),
] );
check( 'read from a real order: order_lines() gives each line its product\'s category slugs', [ [ 'invoices' ], [ 'quarantined-fish' ] ] === array_map( function ( $l ) { return $l['categories']; }, FisHotel_Ship_Day_Paperwork::order_lines( $cat_order ) ) && [ 84 ] === FisHotel_Ship_Day_Paperwork::invoice_product_ids( FisHotel_Ship_Day_Paperwork::order_lines( $cat_order ) ) );

section( 'order_lines(): refunds count, as on the pick list' );
$ref_order = new FH_P_Order( 304, 'processing', [], [
    1 => new FH_P_Item( 1, 'Pat Invoice (12/7/26)', 1, $inv82, $kept_meta ),
    2 => new FH_P_Item( 2, 'Invoice - Sam', 2, new FH_P_Product( 71, 'Invoice - Sam' ) ),
] );
$ref_order->refunds = [ 1 => 1, 2 => 1 ];
check( 'a fully refunded invoice line: qty 0, no sheet; a part-refunded one keeps its sheet', [ 0, 1 ] === array_map( function ( $l ) { return $l['qty']; }, FisHotel_Ship_Day_Paperwork::order_lines( $ref_order ) ) && [ 71 ] === FisHotel_Ship_Day_Paperwork::invoice_product_ids( FisHotel_Ship_Day_Paperwork::order_lines( $ref_order ) ) );
check( 'the settings panel says which invoices get a product sheet', false !== strpos( FisHotel_Ship_Day_Paperwork::panel_html( FisHotel_Ship_Day_Paperwork::normalize_settings( false ), [] ), 'an invoice that checkout split into one line per fish gets no product sheet' ) );
check( 'the file header and the comment no longer say every invoice gets a sheet', false === strpos( file_get_contents( dirname( __DIR__ ) . '/includes/class-ship-day-paperwork.php' ), 'or when it is one fish of an' ) && false !== strpos( file_get_contents( dirname( __DIR__ ) . '/includes/class-ship-day-paperwork.php' ), 'kept as one line' ) );

section( 'product sheet lines and price' );
check( 'list items, entities decoded', [ 'Hectors Goby x1 — $39', 'Yellow Tang x2 — $90' ] === FisHotel_Ship_Day_Paperwork::sheet_lines( '<ul><li>Hectors Goby x1 &#8212; $39</li><li><strong>Yellow Tang</strong> x2 &mdash; $90</li></ul>' ) );
check( 'plain lines, the "Description" heading dropped, blanks skipped', [ 'Goby x1 — $39', 'Credit — -$10' ] === FisHotel_Ship_Day_Paperwork::sheet_lines( "<p>DESCRIPTION</p><p>Goby x1 — $39<br>\n<br>Credit — -$10</p>" ) );
check( 'empty description → no lines', [] === FisHotel_Ship_Day_Paperwork::sheet_lines( '  ' ) );
check( 'price_text(): wc_price() HTML → "$125.00"', '$125.00' === FisHotel_Ship_Day_Paperwork::price_text( wc_price( 125 ) ) );

section( 'which boxes get paperwork: Processing / Fulfillment, not held, something to box' );
$fish_row = [ 'kind' => 'fish', 'qty' => 1 ];
$dry_row  = [ 'kind' => 'dry', 'qty' => 2 ];
$ok_wx    = [ 'status' => 'checked', 'action' => 'heat_pack', 'at_line' => false ];
check( 'processing / fulfillment (with or without wc-) with a fish or a dry-goods row: printed', '' === FisHotel_Ship_Day_Paperwork::box_skip( 'processing', [ 'rows' => [ $fish_row ], 'weather' => $ok_wx ] ) && '' === FisHotel_Ship_Day_Paperwork::box_skip( 'wc-fulfillment', [ 'rows' => [ $dry_row ], 'weather' => [ 'status' => 'not_checked' ] ] ) );
check( 'on-hold (or any other status the pick list is filtered to show): held', 'held' === FisHotel_Ship_Day_Paperwork::box_skip( 'on-hold', [ 'rows' => [ $fish_row ], 'weather' => $ok_wx ] ) && 'held' === FisHotel_Ship_Day_Paperwork::box_skip( 'wc-pending', [ 'rows' => [ $fish_row ] ] ) && 'held' === FisHotel_Ship_Day_Paperwork::box_skip( '', [ 'rows' => [ $fish_row ] ] ) );
check( 'weather HOLD (cold or hot): held; a high exactly on a band line stays the owner\'s call and is printed', 'weather_hold' === FisHotel_Ship_Day_Paperwork::box_skip( 'processing', [ 'rows' => [ $fish_row ], 'weather' => [ 'status' => 'checked', 'action' => 'hold_cold', 'at_line' => false ] ] ) && 'weather_hold' === FisHotel_Ship_Day_Paperwork::box_skip( 'processing', [ 'rows' => [ $fish_row ], 'weather' => [ 'status' => 'checked', 'action' => 'hold_hot' ] ] ) && '' === FisHotel_Ship_Day_Paperwork::box_skip( 'processing', [ 'rows' => [ $fish_row ], 'weather' => [ 'status' => 'checked', 'action' => 'hold_cold', 'at_line' => true ] ] ) && '' === FisHotel_Ship_Day_Paperwork::box_skip( 'processing', [ 'rows' => [ $fish_row ], 'weather' => [ 'status' => 'not_checked', 'action' => 'hold_cold' ] ] ) );
check( 'no rows, only EverythingAquatic rows, or only zero-qty "check" rows: nothing to ship', 'nothing_to_ship' === FisHotel_Ship_Day_Paperwork::box_skip( 'processing', [ 'rows' => [] ] ) && 'nothing_to_ship' === FisHotel_Ship_Day_Paperwork::box_skip( 'processing', [ 'rows' => [ [ 'kind' => 'ea', 'qty' => 3 ] ] ] ) && 'nothing_to_ship' === FisHotel_Ship_Day_Paperwork::box_skip( 'processing', [ 'rows' => [ [ 'kind' => 'dry', 'qty' => 0 ] ] ] ) && '' === FisHotel_Ship_Day_Paperwork::box_skip( 'processing', [ 'rows' => [ [ 'kind' => 'ea', 'qty' => 3 ], $dry_row ] ] ) );
check( 'each reason has a plain warning', 'Order #9: held (on hold) — no paperwork for this box.' === FisHotel_Ship_Day_Paperwork::box_warning( 'held', 'Order #9', 'wc-on-hold' ) && 0 === strpos( FisHotel_Ship_Day_Paperwork::box_warning( 'weather_hold', 'Order #9' ), 'Order #9: held for weather (HOLD)' ) && 0 === strpos( FisHotel_Ship_Day_Paperwork::box_warning( 'nothing_to_ship', 'Order #9' ), 'Order #9: nothing left to box' ) );

/* ── The plan ─────────────────────────────────────────────────────── */

$goby  = new FH_P_Product( 10, 'Hectors Goby' );
$prazi = new FH_P_Product( 12, 'PraziPro' );
$eafood = new FH_P_Product( 13, 'Coral food (EverythingAquatic)' );
/** The theme's EverythingAquatic drop-ship test: product 13 only. */
function fishotel_is_ea_fulfilled_product( $pid, $vid = 0 ) {
    return 13 === (int) $pid;
}
$inv71 = new FH_P_Product( 71, 'Invoice - Sam', '<ul><li>Hectors Goby x1 &#8212; $39</li><li>Yellow Tang x1 &#8212; $86</li></ul>' );
$GLOBALS['fh_products'] = [ 10 => $goby, 12 => $prazi, 13 => $eafood, 71 => $inv71 ];
$day = [ '_fishotel_shipping_date' => '2026-11-20' ];
$GLOBALS['fh_orders'] = [
    // pick list order is order ID: 101, 102 (on hold), 103, 104 (wrapper), 105 (dead wrapper),
    // 107 (all shipped), 108 (weather HOLD), 109 (EverythingAquatic only)
    101 => new FH_P_Order( 101, 'processing', $day, [ 1 => new FH_P_Item( 1, 'Hectors Goby', 2, $goby ) ] ),
    102 => new FH_P_Order( 102, 'on-hold', $day, [ 1 => new FH_P_Item( 1, 'Invoice - Sam', 1, $inv71 ), 2 => new FH_P_Item( 2, 'PraziPro', 1, $prazi ) ] ),
    103 => new FH_P_Order( 103, 'processing', $day, [ 1 => new FH_P_Item( 1, 'Invoice - Sam', 1, $inv71 ), 2 => new FH_P_Item( 2, 'PraziPro', 1, $prazi ) ] ),
    107 => new FH_P_Order( 107, 'processing', $day, [ 1 => new FH_P_Item( 1, 'Hectors Goby', 1, $goby, [ '_fishotel_line_status' => 'shipped' ] ), 2 => new FH_P_Item( 2, 'Invoice - Sam', 1, $inv71, [ '_fishotel_line_status' => 'shipped' ] ) ] ),
    108 => new FH_P_Order( 108, 'processing', $day + [ '_fh_weather_checked_for' => '2026-11-20', '_fh_weather_action' => 'hold_cold', '_fh_weather_high' => '24' ], [ 1 => new FH_P_Item( 1, 'Invoice - Sam', 1, $inv71 ) ] ),
    109 => new FH_P_Order( 109, 'processing', $day, [ 1 => new FH_P_Item( 1, 'Coral food (EverythingAquatic)', 1, $eafood ) ] ),
    104 => new FH_P_Order( 104, 'fulfillment', $day + [ '_fishotel_is_fulfillment' => '1', '_fishotel_fulfillment_sources' => '201,202,203' ], [ 1 => new FH_P_Item( 1, 'Copy of a fish', 1, $goby ) ] ),
    105 => new FH_P_Order( 105, 'fulfillment', $day + [ '_fishotel_is_fulfillment' => '1', '_fishotel_fulfillment_sources' => '204' ], [ 1 => new FH_P_Item( 1, 'Copy of a dead fish', 1, $goby ) ] ),
    201 => new FH_P_Order( 201, 'processing', [ '_fishotel_fulfilled_by_order' => '104' ], [ 1 => new FH_P_Item( 1, 'Hectors Goby', 1, $goby ) ] ),
    202 => new FH_P_Order( 202, 'cancelled', [ '_fishotel_fulfilled_by_order' => '104' ], [ 1 => new FH_P_Item( 1, 'Hectors Goby', 1, $goby ) ] ),
    203 => new FH_P_Order( 203, 'processing', [ '_fishotel_fulfilled_by_order' => '104' ], [ 1 => new FH_P_Item( 1, 'Invoice - Sam', 1, $inv71 ) ] ),
    204 => new FH_P_Order( 204, 'refunded', [ '_fishotel_fulfilled_by_order' => '105' ], [ 1 => new FH_P_Item( 1, 'Hectors Goby', 1, $goby ) ] ),
    106 => new FH_P_Order( 106, 'processing', [ '_fishotel_shipping_date' => '2026-11-24' ], [ 1 => new FH_P_Item( 1, 'Mandarin', 1, $goby ) ] ),
];

section( 'plan: the invoice plugin not active' );
$GLOBALS['fh_options'] = [];
$plan = FisHotel_Ship_Day_Paperwork::plan( '2026-11-20' );
check( 'a plan, named by the ship date', is_array( $plan ) && 'BROTHER_shipday_2026-11-19.pdf' === $plan['files']['brother'] && 'RX106HD_shipday_2026-11-19.pdf' === $plan['files']['rx'] );
check( 'says the plugin is off, with a plain warning — and no invoice anywhere', false === $plan['invoice_plugin'] && 1 === count( preg_grep( '/"PDF Invoices & Packing Slips for WooCommerce" plugin is not active.*acclimation sheets, the pick list and the weather overview/', $plan['warnings'] ) ) && [] === array_merge( ...array_map( function ( $b ) { return $b['invoices']; }, $plan['boxes'] ) ) );
check( 'the boxes are still there (acclimation sheets + labels per box)', 3 === count( $plan['boxes'] ) );
check( 'missing settings files: both skipped with a warning each, never a failure', null === $plan['acclimation'] && null === $plan['labels'] && 1 === count( preg_grep( '/^No acclimation sheet PDF is chosen/', $plan['warnings'] ) ) && 1 === count( preg_grep( '/^No shipping-labels PDF is chosen/', $plan['warnings'] ) ) );
check( 'label count defaults to 4', 4 === $plan['label_copies'] );

section( 'plan: with the invoice plugin (WP Overnight) active' );
$GLOBALS['fh_wpo_doc_calls']  = 0;
$GLOBALS['fh_wpo_link_calls'] = [];
if ( true ) {
    /** The invoice plugin's public API, as far as the plan reads it. */
    class FH_WPO_Endpoint {
        public function get_document_link( $order, $type ) {
            $GLOBALS['fh_wpo_link_calls'][] = [ $order->get_id(), $type ];
            if ( 103 === $order->get_id() && ! empty( $GLOBALS['fh_wpo_no_link_103'] ) ) {
                return '';
            }
            if ( ! empty( $GLOBALS['fh_wpo_no_link'][ $order->get_id() ] ) ) {
                return '';
            }
            return esc_url( 'https://example.test/wp-admin/admin-ajax.php?action=generate_wpo_wcpdf&document_type=' . $type . '&order_ids=' . $order->get_id() . '&access_key=nonce-generate_wpo_wcpdf' );
        }
    }
    function WPO_WCPDF() {
        return (object) [ 'endpoint' => new FH_WPO_Endpoint() ];
    }
    /** The invoice plugin's document object, as far as Batch reads it (never init()ed here). */
    class FH_WPO_Doc {
        public $settings;
        public function __construct( $settings ) {
            $this->settings = $settings;
        }
        public function get_settings( $latest = false ) {
            return $this->settings;
        }
    }
    function wcpdf_get_document( $type, $order, $init = false ) {
        if ( $init ) {
            $GLOBALS['fh_wpo_doc_calls']++; // the plan must never make (or number) a document itself
        }
        $GLOBALS['fh_wpo_doc_asked'][] = [ is_object( $order ) ? $order->get_id() : $order, $type, $init ];
        if ( is_object( $order ) && ! empty( $GLOBALS['fh_wpo_refuse'][ $order->get_id() ] ) ) {
            return false; // the plugin's settings do not allow this invoice (e.g. "disable for" this status)
        }
        return new FH_WPO_Doc( $GLOBALS['fh_wpo_doc_settings'] ?? [ 'enabled' => '1' ] );
    }
}
$GLOBALS['fh_options'] = [ 'fishotel_ship_day_paperwork' => [ 'acclimation_id' => 501, 'labels_id' => 502, 'label_copies' => 3 ] ];
$GLOBALS['fh_writes']  = 0;
$plan = FisHotel_Ship_Day_Paperwork::plan( '2026-11-20' );
$pick = FisHotel_Ship_Day::render( '2026-11-20', false )['html'];
$labels_in_pick = [];
preg_match_all( '/<td class="fh-sd-col-order"><strong>([^<]+)<\/strong>/', $pick, $m );
foreach ( $m[1] as $l ) {
    $labels_in_pick[] = html_entity_decode( $l, ENT_QUOTES );
}
$box_labels = array_map( function ( $b ) { return $b['label']; }, $plan['boxes'] );
check( 'box order = the pick list\'s order (held, nothing-to-box and dead-source boxes are on the list but get no paperwork)', [ 'Order #101', 'Order #103', 'Order #104 (combined: #201, #203)' ] === $box_labels && array_values( array_diff( $labels_in_pick, [ 'Order #102', 'Order #105', 'Order #107', 'Order #108', 'Order #109' ] ) ) === $box_labels && 8 === count( $labels_in_pick ), json_encode( [ $box_labels, $labels_in_pick ] ) );
check( 'one invoice per order, the plugin\'s own link with its &#038; decoded back to &, marked as the packing copy (10.42)', 'https://example.test/wp-admin/admin-ajax.php?action=generate_wpo_wcpdf&document_type=invoice&order_ids=101&access_key=nonce-generate_wpo_wcpdf&fishotel_box_copy=1' === $plan['boxes'][0]['invoices'][0]['url'] && 1 === count( $plan['boxes'][1]['invoices'] ), $plan['boxes'][0]['invoices'][0]['url'] ?? '' );
check( 'an on-hold order: no invoice (it would be numbered for good), no labels, no sheet — a plain warning', 1 === count( preg_grep( '/^Order #102: held \(on hold\) — no paperwork for this box\.$/', $plan['warnings'] ) ), json_encode( $plan['warnings'] ) );
check( 'a box the weather holds: no paperwork, a plain warning', 1 === count( preg_grep( '/^Order #108: held for weather \(HOLD\)/', $plan['warnings'] ) ) );
check( 'every line already shipped, or only EverythingAquatic lines: no paperwork, a plain warning', 1 === count( preg_grep( '/^Order #107: nothing left to box/', $plan['warnings'] ) ) && 1 === count( preg_grep( '/^Order #109: nothing left to box/', $plan['warnings'] ) ) );
check( 'a combined box that still lists a cancelled order (#202): each live order\'s own invoice (201, 203), not the combined one (104), never the cancelled one (10.42)', [ 201, 203 ] === array_map( function ( $i ) { return $i['order_id']; }, $plan['boxes'][2]['invoices'] ) );
check( '... with one plain warning naming the cancelled order and saying why', 1 === count( preg_grep( '/^Order #104 \(combined: #201, #203\): order #202 is cancelled, refunded or failed but is still listed in this box, so each order\'s own invoice is printed instead of the combined one\. Check the box before packing\.$/', $plan['warnings'] ) ), json_encode( $plan['warnings'] ) );
check( 'the invoice plugin was asked for links only for those orders (never 102, 107, 108, 109)', [ [ 101, 'invoice' ], [ 103, 'invoice' ], [ 201, 'invoice' ], [ 203, 'invoice' ] ] === $GLOBALS['fh_wpo_link_calls'], json_encode( $GLOBALS['fh_wpo_link_calls'] ) );
check( 'a wrapper whose every source is dead: no paperwork, a plain warning', 1 === count( preg_grep( '/^Order #105: every source order is cancelled, refunded or failed/', $plan['warnings'] ) ), json_encode( $plan['warnings'] ) );
check( 'the settings files: both found, label count 3', 501 === $plan['acclimation']['id'] && 'https://example.test/wp-content/uploads/file-501.pdf' === $plan['acclimation']['url'] && 502 === $plan['labels']['id'] && 3 === $plan['label_copies'] );
check( 'no warnings about the plugin or the files now', [] === preg_grep( '/not active|is chosen/', $plan['warnings'] ) );
check( 'product sheets: box 103 and the combined box (via source 203) each get the "Invoice - Sam" sheet; box 101 none', [] === $plan['boxes'][0]['sheets'] && [ 71 ] === $plan['boxes'][1]['sheets'] && [ 71 ] === $plan['boxes'][2]['sheets'] );
$sheet = ( (array) $plan['sheets'] )['71'] ?? null;
check( 'the sheet: title, price, picture, description lines', is_array( $sheet ) && 'Invoice - Sam' === $sheet['title'] && '$125.00' === $sheet['price'] && 'https://example.test/wp-content/uploads/img-971-large.jpg' === $sheet['image'] && [ 'Hectors Goby x1 — $39', 'Yellow Tang x1 — $86' ] === $sheet['lines'], json_encode( $sheet ) );
check( 'the plan never makes, numbers or saves an invoice, and writes no order', 0 === $GLOBALS['fh_wpo_doc_calls'] && 0 === $GLOBALS['fh_writes'] );
check( 'the plan JSON-encodes (what the AJAX reply carries)', false !== json_encode( $plan ) && false !== strpos( json_encode( $plan ), '"sheets":{"71":' ) );

section( 'plan: the print pages are the pick list and weather overview, cell for cell' );
$pages = $plan['pages'];
check( 'pick list title and line', 'FisHotel Pick List' === $pages['pick']['title'] && false !== strpos( $pick, esc_html( $pages['pick']['title'] ) ) && 'Ship Thursday, November 19 • Deliver Friday, November 20 • 8 orders / 11 fish' === $pages['pick']['sub'] && false !== strpos( $pick, '8 orders / 11 fish' ), $pages['pick']['sub'] );
$rows_text = array_map( function ( $r ) { return $r['qty'] . ' ' . $r['fish'][0]['t']; }, $pages['pick']['rows'] );
preg_match_all( '/<td class="fh-sd-col-qty">(\d+)<\/td><td>([^<]+)/', $pick, $hm, PREG_SET_ORDER );
$html_rows = array_map( function ( $x ) { return $x[1] . ' ' . html_entity_decode( trim( $x[2] ), ENT_QUOTES ); }, $hm );
check( 'every pick row in the same order with the same qty and name as the printed list', $rows_text === $html_rows, json_encode( [ $rows_text, $html_rows ] ) );
$first = array_values( array_filter( $pages['pick']['rows'], function ( $r ) { return $r['first']; } ) );
check( 'order and destination only on a box\'s first row', 8 === count( $first ) && 'Order #104 (combined: #201, #203)' === $first[6]['order'][0]['t'] && [] === $pages['pick']['rows'][2]['order'] );
check( 'the foot and legend read as printed', html_entity_decode( strip_tags( preg_replace( '/.*<p class="fh-sd-foot">(.*?)<\/p>.*/s', '$1', $pick ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) === $pages['pick']['foot'] && html_entity_decode( strip_tags( preg_replace( '/.*<p class="fh-sd-legend">(.*?)<\/p>.*/s', '$1', $pick ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) === $pages['pick']['legend'] );
check( 'weather overview: title, chart line, one row per box (the HOLD red, not checked grey), the data note', 'Weather Overview — Delivery Friday, November 20' === $pages['weather']['title'] && FisHotel_Ship_Day::CHART_SUBTITLE === $pages['weather']['sub'] && 8 === count( $pages['weather']['rows'] ) && 'red' === $pages['weather']['rows'][0]['tone'] && 'HOLD (cold)' === $pages['weather']['rows'][0]['cells'][5] && 'grey' === $pages['weather']['rows'][1]['tone'] && '#e6e6e6' === $pages['weather']['rows'][1]['fill'] && 'Not checked' === $pages['weather']['rows'][1]['cells'][5] && false !== strpos( end( $pages['weather']['notes'] ), 'National Weather Service' ) );

section( 'plan: edges' );
$GLOBALS['fh_wpo_no_link_103'] = true;
$plan2 = FisHotel_Ship_Day_Paperwork::plan( '2026-11-20' );
unset( $GLOBALS['fh_wpo_no_link_103'] );
check( 'the plugin gives no link for an order: that invoice is left out with a warning, the box stays', [] === $plan2['boxes'][1]['invoices'] && 1 === count( preg_grep( '/^Order #103: the invoice plugin gave no invoice link/', $plan2['warnings'] ) ) );
$GLOBALS['fh_options'] = [ 'fishotel_ship_day_paperwork' => [ 'acclimation_id' => 503, 'labels_id' => 504 ] ];
$plan3 = FisHotel_Ship_Day_Paperwork::plan( '2026-11-20' );
check( 'a chosen file that is not a PDF, or whose file is gone: skipped with the warning', null === $plan3['acclimation'] && null === $plan3['labels'] && 2 === count( preg_grep( '/is chosen \(or it is gone/', $plan3['warnings'] ) ) );
$big = tempnam( sys_get_temp_dir(), 'fh-big' );
$fh  = fopen( $big, 'wb' );
fseek( $fh, FisHotel_Ship_Day_Paperwork::MAX_STATIC_BYTES ); // sparse: over 20 MB on paper, nothing on disk
fwrite( $fh, '1' );
fclose( $fh );
$GLOBALS['fh_media'][505] = [ 'mime' => 'application/pdf', 'file' => $big, 'title' => 'Huge' ];
$GLOBALS['fh_options']    = [ 'fishotel_ship_day_paperwork' => [ 'acclimation_id' => 501, 'labels_id' => 505 ] ];
$plan3b = FisHotel_Ship_Day_Paperwork::plan( '2026-11-20' );
unlink( $big );
unset( $GLOBALS['fh_media'][505] );
check( 'a chosen PDF over 20 MB: skipped with a plain warning (the browser would download it whole), the other file kept', 501 === $plan3b['acclimation']['id'] && null === $plan3b['labels'] && 1 === count( preg_grep( '/^The chosen shipping-labels PDF is over 20 MB — skipped\./', $plan3b['warnings'] ) ) && [] === preg_grep( '/is chosen \(or it is gone/', $plan3b['warnings'] ), json_encode( $plan3b['warnings'] ) );
check( 'a PDF at the limit or under: kept', null !== FisHotel_Ship_Day_Paperwork::static_file( 502, $why ) && '' === $why );
$GLOBALS['fh_orders'][203]->status = 'failed';
$GLOBALS['fh_orders'][201]->status = 'cancelled';
$plan4 = FisHotel_Ship_Day_Paperwork::plan( '2026-11-20' );
check( 'the combined box loses its last live source: no paperwork for it', [ 'Order #101', 'Order #103' ] === array_map( function ( $b ) { return $b['label']; }, $plan4['boxes'] ) );
$GLOBALS['fh_orders'][203]->status = 'processing';
$GLOBALS['fh_orders'][201]->status = 'processing';
$GLOBALS['fh_orders'][104]->meta['_fishotel_fulfillment_sources'] = '901,902';
$plan5 = FisHotel_Ship_Day_Paperwork::plan( '2026-11-20' );
check( 'orders of a box that cannot be loaded: the box is kept (labels, acclimation) but has no invoice — its combined invoice cannot be checked against them (10.42)', isset( $plan5['boxes'][2] ) && 0 === strpos( $plan5['boxes'][2]['label'], 'Order #104' ) && [] === $plan5['boxes'][2]['invoices'] && 1 === count( preg_grep( '/^Order #104: the orders in this box could not be loaded, so its combined invoice cannot be checked — no invoice for this box\. Acclimation sheet and labels are included\.$/', $plan5['warnings'] ) ), json_encode( $plan5['warnings'] ) );
check( '... and the combined order\'s invoice link is never asked for', ! in_array( [ 104, 'invoice' ], $GLOBALS['fh_wpo_link_calls'], true ) );
$GLOBALS['fh_orders'][104]->meta['_fishotel_fulfillment_sources'] = '201,202,203';
$plan6 = FisHotel_Ship_Day_Paperwork::plan( '2026-11-21' );
check( 'a day with no orders: no boxes, no pages', is_array( $plan6 ) && [] === $plan6['boxes'] && null === $plan6['pages'] );
check( 'a bad date: an error, not a plan', FisHotel_Ship_Day_Paperwork::plan( '2026-13-01' ) instanceof WP_Error );
section( 'plan: split invoices, a deleted invoice product and refunds (Wednesday, November 25)' );
$saved_orders   = $GLOBALS['fh_orders'];
$saved_products = $GLOBALS['fh_products'];
$wed            = [ '_fishotel_shipping_date' => '2026-11-25' ];
$inv81p         = new FH_P_Product( 81, 'Kim Invoice', '<ul><li>Yellow Tang x1</li></ul>' );
$inv82p         = new FH_P_Product( 82, 'Pat Invoice (12/7/26)', '<ul><li>Flame Angel x1</li></ul>' );
$inv77gone      = new FH_P_Product( 77, 'Lou Invoice (deleted since)' );
$GLOBALS['fh_products'] = [ 10 => $goby, 71 => $inv71, 81 => $inv81p, 82 => $inv82p ]; // 77 is gone from the shop
$GLOBALS['fh_orders']   = [
    111 => new FH_P_Order( 111, 'processing', $wed, [ 1 => new FH_P_Item( 1, 'Lou Invoice (deleted since)', 1, $inv77gone ), 2 => new FH_P_Item( 2, 'Hectors Goby', 1, $goby ) ] ),
    112 => new FH_P_Order( 112, 'fulfillment', $wed + [ '_fishotel_is_fulfillment' => '1', '_fishotel_fulfillment_sources' => '211,212' ], [ 1 => new FH_P_Item( 1, 'Copy of a fish', 1, $goby ) ] ),
    113 => new FH_P_Order( 113, 'processing', $wed, [ 1 => new FH_P_Item( 1, 'Invoice - Sam', 1, $inv71 ), 2 => new FH_P_Item( 2, 'Hectors Goby', 1, $goby ) ] ),
    211 => new FH_P_Order( 211, 'processing', [ '_fishotel_fulfilled_by_order' => '112' ], [
        1 => new FH_P_Item( 1, 'Yellow Tang', 1, null, [ '_fh_invoice_fish' => '1', '_fh_invoice_product_id' => '81', '_fh_invoice_title' => 'Kim Invoice' ] ),
        2 => new FH_P_Item( 2, 'Kim Invoice', 1, $inv81p ),
    ] ),
    212 => new FH_P_Order( 212, 'processing', [ '_fishotel_fulfilled_by_order' => '112' ], [ 1 => new FH_P_Item( 1, 'Pat Invoice (12/7/26)', 1, $inv82p, $kept_meta ) ] ),
];
$GLOBALS['fh_orders'][113]->refunds = [ 1 => 1 ];
$GLOBALS['fh_options'] = [ 'fishotel_ship_day_paperwork' => [ 'acclimation_id' => 501, 'labels_id' => 502, 'label_copies' => 2 ] ];
$GLOBALS['fh_writes']  = 0;
$planw = FisHotel_Ship_Day_Paperwork::plan( '2026-11-25' );
$bw    = [];
foreach ( $planw['boxes'] as $b ) {
    $bw[ strtok( $b['label'], ' ' ) . ' ' . substr( strtok( ' ' ), 0 ) ] = $b;
}
check( 'three boxes: #111, the combined box #112, #113', [ 'Order #111', 'Order #112', 'Order #113' ] === array_keys( $bw ), json_encode( array_keys( $bw ) ) );
check( 'combined box: invoice 81 split on source #211 gets no sheet (nor its leftover line); the kept-whole 82 on #212 does', [ 82 ] === $bw['Order #112']['sheets'] && [ 211, 212 ] === array_map( function ( $i ) { return $i['order_id']; }, $bw['Order #112']['invoices'] ), json_encode( $bw['Order #112'] ) );
check( 'a deleted invoice product: no sheet in the box, and not in the file\'s sheets', [] === $bw['Order #111']['sheets'] && ! isset( ( (array) $planw['sheets'] )['77'] ), json_encode( $bw['Order #111'] ) );
check( 'a deleted invoice product: one plain warning naming the order and the product', 1 === count( preg_grep( '/^Order #111: invoice product #77 no longer exists — no product sheet for it\.$/', $planw['warnings'] ) ), json_encode( $planw['warnings'] ) );
check( 'a fully refunded invoice line: no sheet', [] === $bw['Order #113']['sheets'] );
check( 'the file\'s sheets: only the kept-whole invoice 82', [ '82' ] === array_map( 'strval', array_keys( (array) $planw['sheets'] ) ), json_encode( array_keys( (array) $planw['sheets'] ) ) );
check( 'labels and acclimation sheets for every box stay (settings files found, 2 labels per box)', 501 === $planw['acclimation']['id'] && 502 === $planw['labels']['id'] && 2 === $planw['label_copies'] && 3 === count( $planw['boxes'] ) );
check( 'still nothing made, numbered or written', 0 === $GLOBALS['fh_wpo_doc_calls'] && 0 === $GLOBALS['fh_writes'] );
$GLOBALS['fh_orders']   = $saved_orders;
$GLOBALS['fh_products'] = $saved_products;


/* ── One invoice per combined box (10.42) ─────────────────────────── */

section( 'one invoice per combined box: the combined order\'s, when it can be trusted (Thursday, December 17)' );
$saved_orders   = $GLOBALS['fh_orders'];
$saved_products = $GLOBALS['fh_products'];
$card    = new FH_P_Product( 15, 'Gift Card' );
$card->meta = [ '_gift_card' => 'yes' ]; // how the shop's gift-card plugin marks its products (the theme reads the same meta)
$tang    = new FH_P_Product( 10, 'Yellow Tang' ); // a fish (product 10 is in the fish category here)
$inv81x  = new FH_P_Product( 81, 'Kim Invoice', '<ul><li>Yellow Tang x1</li></ul>' );
$inv82x  = new FH_P_Product( 82, 'Pat Invoice (12/7/26)', '<ul><li>Flame Angel x1</li></ul>' );
$GLOBALS['fh_products'] = [ 10 => $tang, 12 => $prazi, 13 => $eafood, 15 => $card, 81 => $inv81x, 82 => $inv82x ];
$thu = [ '_fishotel_shipping_date' => '2026-12-17' ];
/** A source order of combined box $box. */
function fh_src( $id, $box, array $items, $status = 'processing' ) {
    return new FH_P_Order( $id, $status, [ '_fishotel_fulfilled_by_order' => (string) $box ], $items );
}
/** The combined order the theme makes: a copy of every line of every listed order (copy_line_items()), each marked with where it came from. */
function fh_box( $id, array $source_ids, array $day, array $skip_lines = [] ) {
    $copies = [];
    $n      = 1;
    foreach ( $source_ids as $sid ) {
        foreach ( $GLOBALS['fh_orders'][ $sid ]->items as $iid => $item ) {
            if ( in_array( $sid . ':' . $iid, $skip_lines, true ) ) {
                continue;
            }
            $meta = [];
            foreach ( $item->meta as $k => $v ) {
                if ( 0 !== strpos( $k, '_' ) || in_array( $k, [ '_fh_invoice_fish', '_fh_invoice_product_id', '_fh_invoice_title', '_fh_invoice_lines' ], true ) ) {
                    $meta[ $k ] = $v; // the theme keeps visible meta and the invoice keys, never _fishotel_line_status
                }
            }
            $meta['_fishotel_source_order']        = (string) $sid;
            $meta['_fishotel_source_line_item_id'] = (string) $iid;
            $copies[ 900 + $n ]        = new FH_P_Item( 900 + $n, $item->name, $item->qty, $item->product, $meta );
            $copies[ 900 + $n ]->total = $item->total;
            $n++;
        }
    }
    $box = new FH_P_Order( $id, 'fulfillment', $day + [ '_fishotel_is_fulfillment' => '1', '_fishotel_fulfillment_sources' => implode( ',', $source_ids ) ], $copies );
    // The theme copies the first order's billing and shipping address (name and e-mail included) onto the
    // combined order once, when the box is made (copy_customer_fields()); never the customer account.
    $first = $GLOBALS['fh_orders'][ $source_ids[0] ] ?? null;
    if ( $first ) {
        $box->extra = array_diff_key( $first->extra, [ 'get_customer_id' => 1, 'get_customer_note' => 1 ] );
    }
    return $box;
}
$fish  = function ( $iid, $name = 'Yellow Tang', $qty = 1, $meta = [] ) use ( $tang ) { return new FH_P_Item( $iid, $name, $qty, $tang, $meta ); };
$split = function ( $iid, $name ) { return new FH_P_Item( $iid, $name, 1, null, [ '_fh_invoice_fish' => '1', '_fh_invoice_product_id' => '81', '_fh_invoice_title' => 'Kim Invoice' ] ); };
$dry   = new FH_P_Item( 2, 'PraziPro', 1, $prazi );
$gift  = function ( $iid ) use ( $card ) { return new FH_P_Item( $iid, 'Gift Card', 1, $card ); };
$ea    = function ( $iid ) use ( $eafood ) { return new FH_P_Item( $iid, 'Coral food (EverythingAquatic)', 1, $eafood ); };
$GLOBALS['fh_orders'] = [
    // A box of 2: a paid invoice split into fish lines (+ its kept-whole twin on the other order) and a fish with dry goods.
    301 => fh_src( 301, 300, [ 1 => $split( 1, 'Yellow Tang' ), 2 => $split( 2, 'Firefish' ) ] ),
    302 => fh_src( 302, 300, [ 1 => $fish( 1 ), 2 => $dry, 3 => new FH_P_Item( 3, 'Pat Invoice (12/7/26)', 1, $inv82x, $kept_meta ) ] ),
    // A box of 3: one fish, one with dry goods and a gift card, one fish.
    311 => fh_src( 311, 310, [ 1 => $fish( 1 ) ] ),
    312 => fh_src( 312, 310, [ 1 => $fish( 1, 'Flame Angel' ), 2 => $dry, 3 => $gift( 3 ) ] ),
    313 => fh_src( 313, 310, [ 1 => $fish( 1, 'Firefish', 2 ) ] ),
    // A box with one order left in it (the other was cancelled and taken out by the theme).
    321 => fh_src( 321, 320, [ 1 => $fish( 1 ) ] ),
    // An order in no box.
    330 => new FH_P_Order( 330, 'processing', $thu, [ 1 => $fish( 1 ) ] ),
    // A box of two customers (combined by hand).
    341 => fh_src( 341, 340, [ 1 => $fish( 1 ) ] ),
    342 => fh_src( 342, 340, [ 1 => $fish( 1 ) ] ),
    // A box going to two addresses.
    346 => fh_src( 346, 345, [ 1 => $fish( 1 ) ] ),
    347 => fh_src( 347, 345, [ 1 => $fish( 1 ) ] ),
    // A box that still lists a cancelled order (part of it was already packed, so the theme left it in).
    351 => fh_src( 351, 350, [ 1 => $fish( 1 ) ] ),
    352 => fh_src( 352, 350, [ 1 => $fish( 1, 'Flame Angel' ) ], 'cancelled' ),
    353 => fh_src( 353, 350, [ 1 => $fish( 1, 'Firefish' ) ] ),
    // A box of only gift cards.
    361 => fh_src( 361, 360, [ 1 => $gift( 1 ) ] ),
    362 => fh_src( 362, 360, [ 1 => $gift( 1 ) ] ),
    // A box with one supplier-shipped line among fish.
    371 => fh_src( 371, 370, [ 1 => $fish( 1 ), 2 => $ea( 2 ) ] ),
    372 => fh_src( 372, 370, [ 1 => $fish( 1, 'Firefish' ) ] ),
    // The invoice plugin gives no link for the combined order.
    381 => fh_src( 381, 380, [ 1 => $fish( 1 ) ] ),
    382 => fh_src( 382, 380, [ 1 => $fish( 1 ) ] ),
    // The invoice plugin's settings do not allow an invoice for the combined order.
    386 => fh_src( 386, 385, [ 1 => $fish( 1 ) ] ),
    387 => fh_src( 387, 385, [ 1 => $fish( 1 ) ] ),
    // A line added to an order after it joined the box: the combined invoice does not match.
    391 => fh_src( 391, 390, [ 1 => $fish( 1 ) ] ),
    392 => fh_src( 392, 390, [ 1 => $fish( 1 ), 2 => $fish( 2, 'Firefish' ) ] ),
    // An order of only a gift card, on its own.
    395 => new FH_P_Order( 395, 'processing', $thu, [ 1 => $gift( 1 ) ] ),
    // A box of two where one order holds only a gift card: the other order's own invoice.
    401 => fh_src( 401, 400, [ 1 => $fish( 1 ) ] ),
    402 => fh_src( 402, 400, [ 1 => $gift( 1 ) ] ),
    // A box of two where one order holds only a supplier-shipped line.
    411 => fh_src( 411, 410, [ 1 => $fish( 1 ) ] ),
    412 => fh_src( 412, 410, [ 1 => $ea( 1 ) ] ),
    // A box of three where one order is only a gift card: still two orders to pack, so the combined invoice.
    421 => fh_src( 421, 420, [ 1 => $fish( 1 ) ] ),
    422 => fh_src( 422, 420, [ 1 => $fish( 1, 'Firefish' ) ] ),
    423 => fh_src( 423, 420, [ 1 => $gift( 1 ) ] ),
    // A box of 2 made by the theme 1.36.0, which no longer copies a gift card into the combined order.
    441 => fh_src( 441, 440, [ 1 => $fish( 1 ) ] ),
    442 => fh_src( 442, 440, [ 1 => $fish( 1, 'Firefish' ), 2 => $dry, 3 => $gift( 3 ) ] ),
];
$GLOBALS['fh_orders'][341]->extra = [ 'get_billing_email' => 'first.buyer@example.test', 'get_customer_id' => 41 ];
$GLOBALS['fh_orders'][342]->extra = [ 'get_billing_email' => 'second.buyer@example.test', 'get_customer_id' => 42 ];
$GLOBALS['fh_orders'][346]->extra = [ 'get_shipping_address_1' => '1 Sample Street' ];
$GLOBALS['fh_orders'][347]->extra = [ 'get_shipping_address_1' => '99 Invented Road' ];
foreach ( [ 301, 302, 311, 312, 313, 321, 441, 442 ] as $sid ) {
    $GLOBALS['fh_orders'][ $sid ]->extra = [ 'get_billing_email' => 'SAME.Buyer@example.test ', 'get_customer_id' => 7, 'get_shipping_address_1' => '5 Example Lane' ];
}
$GLOBALS['fh_orders'][300] = fh_box( 300, [ 301, 302 ], $thu );
$GLOBALS['fh_orders'][310] = fh_box( 310, [ 311, 312, 313 ], $thu );
$GLOBALS['fh_orders'][320] = fh_box( 320, [ 321 ], $thu );
$GLOBALS['fh_orders'][340] = fh_box( 340, [ 341, 342 ], $thu );
$GLOBALS['fh_orders'][345] = fh_box( 345, [ 346, 347 ], $thu );
$GLOBALS['fh_orders'][350] = fh_box( 350, [ 351, 352, 353 ], $thu );
$GLOBALS['fh_orders'][360] = fh_box( 360, [ 361, 362 ], $thu );
$GLOBALS['fh_orders'][370] = fh_box( 370, [ 371, 372 ], $thu );
$GLOBALS['fh_orders'][380] = fh_box( 380, [ 381, 382 ], $thu );
$GLOBALS['fh_orders'][385] = fh_box( 385, [ 386, 387 ], $thu );
$GLOBALS['fh_orders'][390] = fh_box( 390, [ 391, 392 ], $thu, [ '392:2' ] );
$GLOBALS['fh_orders'][400] = fh_box( 400, [ 401, 402 ], $thu );
$GLOBALS['fh_orders'][410] = fh_box( 410, [ 411, 412 ], $thu );
$GLOBALS['fh_orders'][420] = fh_box( 420, [ 421, 422, 423 ], $thu );
$GLOBALS['fh_orders'][440] = fh_box( 440, [ 441, 442 ], $thu, [ '442:3' ] ); // the gift card line not copied (theme 1.36.0)
$GLOBALS['fh_wpo_no_link'] = [ 380 => true ];
$GLOBALS['fh_wpo_doc_asked'] = [];
$GLOBALS['fh_wpo_link_calls'] = [];
$wpo_invoice_on = [ 'enabled' => '1', 'display_number' => 'invoice_number' ]; // the invoice plugin's own invoice settings (option wpo_wcpdf_documents_settings_invoice)
$GLOBALS['fh_options'] = [ 'fishotel_ship_day_paperwork' => [ 'acclimation_id' => 501, 'labels_id' => 502, 'label_copies' => 2 ], 'wpo_wcpdf_documents_settings_invoice' => $wpo_invoice_on ];
$GLOBALS['fh_writes']  = 0;
$GLOBALS['fh_wpo_doc_calls'] = 0;
$planb = FisHotel_Ship_Day_Paperwork::plan( '2026-12-17' );
$bb    = [];
foreach ( $planb['boxes'] as $b ) {
    $bb[ (int) substr( strtok( $b['label'], ' ' ) === 'Order' ? strtok( ' ' ) : '', 1 ) ] = $b;
}
$inv_ids = function ( $id ) use ( $bb ) { return isset( $bb[ $id ] ) ? array_map( function ( $i ) { return $i['order_id']; }, $bb[ $id ]['invoices'] ) : 'no box'; };
$warn    = function ( $re ) use ( $planb ) { return count( preg_grep( $re, $planb['warnings'] ) ); };
$wjson   = json_encode( $planb['warnings'] );
$bb_ids = array_keys( $bb );
sort( $bb_ids );
check( 'every box of the day with something to pack is on the plan; a box or order of only gift cards (#360, #395) is not — the pick list leaves gift cards off, so no box goes out', [ 300, 310, 320, 330, 340, 345, 350, 370, 380, 385, 390, 400, 410, 420, 440 ] === $bb_ids, json_encode( array_keys( $bb ) ) );
check( 'a box of 2: ONE invoice, the combined order\'s (#300)', [ 300 ] === $inv_ids( 300 ), json_encode( $inv_ids( 300 ) ) );
check( '... its number and link are the combined order\'s, marked as the packing copy', '300' === $bb[300]['invoices'][0]['number'] && false !== strpos( $bb[300]['invoices'][0]['url'], 'order_ids=300&' ) && '&fishotel_box_copy=1' === substr( $bb[300]['invoices'][0]['url'], -20 ) );
check( '... and no warning about it', 0 === $warn( '/^Order #300 /' ), $wjson );
check( 'a box of 2 keeps its product sheets from the orders inside (the split invoice 81 none, the kept-whole 82 one)', [ 82 ] === $bb[300]['sheets'], json_encode( $bb[300]['sheets'] ) );
check( 'a box of 3 (one order with dry goods and a gift card): ONE invoice, the combined order\'s (#310)', [ 310 ] === $inv_ids( 310 ) && 0 === $warn( '/^Order #310 /' ), json_encode( $inv_ids( 310 ) ) . $wjson );
check( 'a box with only one order left: that order\'s own invoice (#321), not the combined one', [ 321 ] === $inv_ids( 320 ) && 0 === $warn( '/^Order #320 /' ), json_encode( $inv_ids( 320 ) ) );
check( 'an order in no box: its own invoice, as before', [ 330 ] === $inv_ids( 330 ) );
check( 'two customers in one box: each order\'s own invoice (341, 342)', [ 341, 342 ] === $inv_ids( 340 ), json_encode( $inv_ids( 340 ) ) );
check( '... and one plain warning saying why', 1 === $warn( '/^Order #340 \(combined: #341, #342\): the orders in this box belong to different customers, so each order\'s own invoice is printed instead of the combined one\.$/' ), $wjson );
check( 'two addresses in one box: each order\'s own invoice (346, 347) and one plain warning', [ 346, 347 ] === $inv_ids( 345 ) && 1 === $warn( '/^Order #345 \(combined: #346, #347\): the orders in this box go to different names or addresses, so each order\'s own invoice is printed instead of the combined one\.$/' ), $wjson );
check( 'a cancelled order still in the box: the live orders\' own invoices (351, 353), never the cancelled one', [ 351, 353 ] === $inv_ids( 350 ), json_encode( $inv_ids( 350 ) ) );
check( '... and one plain warning naming the cancelled order', 1 === $warn( '/^Order #350 \(combined: #351, #353\): order #352 is cancelled, refunded or failed but is still listed in this box/' ), $wjson );
check( 'a box of only gift cards: NO invoice, no labels, no acclimation sheet (no box goes out)', 'no box' === $inv_ids( 360 ), json_encode( $inv_ids( 360 ) ) );
check( '... and the panel says so, and that its own invoices are still made', 1 === $warn( '/^No invoice printed for Order #360 \(combined: #361, #362\): nothing to pack — only gift cards or other items that are not shipped, so no box goes out and it has no paperwork\. Its own invoice is still made, for the customer\'s account\.$/' ), $wjson );
check( 'a box with one supplier-shipped line among fish: ONE invoice, the combined order\'s (#370)', [ 370 ] === $inv_ids( 370 ) && 0 === $warn( '/#370/' ), $wjson );
check( 'no link from the invoice plugin for the combined order: each order\'s own invoice (381, 382)', [ 381, 382 ] === $inv_ids( 380 ), json_encode( $inv_ids( 380 ) ) );
check( '... and one plain warning saying why', 1 === $warn( '/^Order #380 \(combined: #381, #382\): the invoice plugin gave no invoice for the combined order #380, so each order\'s own invoice is printed instead\.$/' ), $wjson );
check( 'another box of 2 the invoice plugin allows: the combined order\'s invoice (#385)', [ 385 ] === $inv_ids( 385 ), json_encode( $inv_ids( 385 ) ) );
check( 'the combined invoice does not match the orders (a line added later): each order\'s own invoice and one plain warning', [ 391, 392 ] === $inv_ids( 390 ) && 1 === $warn( '/^Order #390 \(combined: #391, #392\): the items on the combined invoice do not match the orders in this box, so each order\'s own invoice is printed instead of the combined one\.$/' ), $wjson );
check( 'an order of only a gift card: no box, NO invoice printed, and the panel says so', 'no box' === $inv_ids( 395 ) && 1 === $warn( '/^No invoice printed for Order #395: nothing to pack — only gift cards or other items that are not shipped, so no box goes out and it has no paperwork\. Its own invoice is still made, for the customer\'s account\.$/' ), $wjson );
check( 'a box of two where one order is only a gift card: the other order\'s own invoice (#401), and a line for #402', [ 401 ] === $inv_ids( 400 ) && 1 === $warn( '/^No invoice printed for #402: nothing to pack in it — only gift cards, items the supplier ships, or items already sent or not going out\. Its own invoice is still made, for the customer\'s account\.$/' ), json_encode( $inv_ids( 400 ) ) . $wjson );
check( 'a box of two where one order is only a supplier-shipped line: the other order\'s own invoice (#411), and a line for #412', [ 411 ] === $inv_ids( 410 ) && 1 === $warn( '/^No invoice printed for #412: nothing to pack in it — only gift cards, items the supplier ships, or items already sent or not going out\. Its own invoice is still made, for the customer\'s account\.$/' ), json_encode( $inv_ids( 410 ) ) . $wjson );
check( 'a box of three where one order is only a gift card: still two orders to pack, so the combined invoice (#420)', [ 420 ] === $inv_ids( 420 ), json_encode( $inv_ids( 420 ) ) );
check( 'a box the theme 1.36.0 made, whose combined order has no copy of the gift card (not shipped): still ONE invoice, the combined order\'s (#440), no warning', [ 440 ] === $inv_ids( 440 ) && 0 === $warn( '/#440/' ), json_encode( $inv_ids( 440 ) ) . $wjson );
check( '... its gift-card order gets the same one line', 1 === $warn( '/^No invoice printed for #423: nothing to pack in it — only gift cards, items the supplier ships, or items already sent or not going out\. Its own invoice is still made, for the customer\'s account\.$/' ), $wjson );
check( 'acclimation sheets and labels: every box that goes out keeps them (15 boxes; the two gift-card-only ones have none)', 15 === count( $planb['boxes'] ) && 501 === $planb['acclimation']['id'] && 502 === $planb['labels']['id'] && 2 === $planb['label_copies'] );
check( 'the plan never makes or numbers a document, and writes nothing', 0 === $GLOBALS['fh_wpo_doc_calls'] && 0 === $GLOBALS['fh_writes'] );
check( 'the plan never even builds the invoice plugin\'s document object (building one stores a copy of the invoice settings on the order): it reads the plugin\'s settings instead', [] === $GLOBALS['fh_wpo_doc_asked'], json_encode( $GLOBALS['fh_wpo_doc_asked'] ) );
check( 'an order that gets no printed invoice (gift-card-only #361, #362, #395, #402, supplier-only #412) is never on a packing copy: only on the made-not-printed list (10.42.1)', [] === array_filter( $planb['boxes'], function ( $b ) { return [] !== array_filter( $b['invoices'], function ( $i ) { return in_array( $i['order_id'], [ 361, 362, 360, 395, 402, 412 ], true ); } ); } ) );
check( 'the plan JSON-encodes', false !== json_encode( $planb ) );
$pickb = FisHotel_Ship_Day::render( '2026-12-17', false )['html'];
check( 'the pick list and the paperwork use one rule: the gift card is not on the pick list (#312 keeps its fish and dry goods), the supplier-shipped line still says (EA SHIPS)', false === strpos( $pickb, 'Gift Card' ) && false !== strpos( $pickb, '(EA SHIPS)' ) && false !== strpos( $pickb, '#312' ) );
$made_ids = function ( $id ) use ( $bb ) { return ! isset( $bb[ $id ] ) ? 'no box' : ( isset( $bb[ $id ]['make'] ) ? array_map( function ( $i ) { return $i['order_id']; }, $bb[ $id ]['make'] ) : 'no make list' ); };
check( 'a box whose combined invoice prints: each order inside still gets its own invoice MADE (not printed), so the customer keeps the Invoice button in My Account and Today counts it', [ 301, 302 ] === $made_ids( 300 ) && [ 311, 312, 313 ] === $made_ids( 310 ) && [ 421, 422, 423 ] === $made_ids( 420 ), json_encode( [ $made_ids( 300 ), $made_ids( 310 ), $made_ids( 420 ) ] ) );
check( '... an order with nothing to pack likewise (its own, made, not printed)', [ 402 ] === $made_ids( 400 ) && [ 412 ] === $made_ids( 410 ), json_encode( [ $made_ids( 400 ), $made_ids( 410 ) ] ) );
$plan_made = array_map( function ( $i ) { return $i['order_id']; }, $planb['make'] ?? [] );
sort( $plan_made );
check( '... and a gift-card-only box or order with no box at all: its own invoices on the plan\'s own make list (made, never printed), from the plugin\'s plain link', [ 361, 362, 395 ] === $plan_made && false === strpos( json_encode( $planb['make'] ?? [] ), 'fishotel_box_copy' ), json_encode( $planb['make'] ?? null ) );
check( '... and none for a box whose own invoices print anyway (one order left, no box, two customers)', [] === $made_ids( 320 ) && [] === $made_ids( 330 ) && [] === $made_ids( 340 ), json_encode( [ $made_ids( 320 ), $made_ids( 330 ), $made_ids( 340 ) ] ) );
check( '... made from the plugin\'s plain link, never the packing copy (that copy is only ever printed)', false !== strpos( $bb[300]['make'][0]['url'] ?? '', 'order_ids=301&' ) && false === strpos( $bb[300]['make'][0]['url'] ?? 'fishotel_box_copy', 'fishotel_box_copy' ) && '301' === ( $bb[300]['make'][0]['number'] ?? '' ) );
unset( $GLOBALS['fh_wpo_no_link'] );
$GLOBALS['fh_options']['wpo_wcpdf_documents_settings_invoice'] = $wpo_invoice_on + [ 'disable_for_statuses' => [ 'wc-fulfillment' ] ];
$GLOBALS['fh_orders'][310]->meta['_wcpdf_invoice_number'] = '41'; // box #310's combined invoice was made before
$planr = FisHotel_Ship_Day_Paperwork::plan( '2026-12-17' );
$br    = [];
foreach ( $planr['boxes'] as $b ) {
    $br[ (int) substr( strtok( $b['label'], ' ' ) === 'Order' ? strtok( ' ' ) : '', 1 ) ] = array_map( function ( $i ) { return $i['order_id']; }, $b['invoices'] );
}
check( 'the invoice plugin\'s settings say "disable for" the Fulfillment status: each order\'s own invoice (301, 302)', [ 301, 302 ] === $br[300], json_encode( $br[300] ) );
check( '... and one plain warning saying why', 1 === count( preg_grep( '/^Order #300 \(combined: #301, #302\): the invoice plugin gave no invoice for the combined order #300, so each order\'s own invoice is printed instead\.$/', $planr['warnings'] ) ), json_encode( $planr['warnings'] ) );
check( '... but a combined order whose invoice already exists is still printed (the plugin only refuses a NEW invoice by status)', [ 310 ] === $br[310], json_encode( $br[310] ) );
$GLOBALS['fh_options']['wpo_wcpdf_documents_settings_invoice'] = [ 'enabled' => '' ];
$planr = FisHotel_Ship_Day_Paperwork::plan( '2026-12-17' );
check( 'the invoice switched off in the invoice plugin: no combined invoice is asked for (each order\'s own, as before)', 1 === count( preg_grep( '/^Order #300 .*gave no invoice for the combined order #300/', $planr['warnings'] ) ) );
unset( $GLOBALS['fh_orders'][310]->meta['_wcpdf_invoice_number'] );
$GLOBALS['fh_options']['wpo_wcpdf_documents_settings_invoice'] = $wpo_invoice_on;

section( 'the combined order\'s own name, e-mail and address are what its invoice prints: they must match the orders' );
$P = 'FisHotel_Ship_Day_Paperwork';
$live300 = [ $GLOBALS['fh_orders'][301], $GLOBALS['fh_orders'][302] ];
$w300    = $GLOBALS['fh_orders'][300];
check( 'as the theme makes it (copied from the first order): trusted', '' === $P::box_invoice_problem( $w300, $live300 )['reason'], json_encode( $P::box_invoice_problem( $w300, $live300 ) ) );
$keep = $w300->extra;
$w300->extra['get_shipping_address_1'] = '77 Old Street';
check( 'the address changed on the orders after they were combined (the combined order still has the old one): not trusted', 'combined_details' === $P::box_invoice_problem( $w300, $live300 )['reason'] );
$w300->extra = $keep;
$w300->extra['get_billing_email'] = 'someone.else@example.test';
check( 'the combined order carries another e-mail: not trusted', 'combined_details' === $P::box_invoice_problem( $w300, $live300 )['reason'] );
$w300->extra = $keep;
$w300->extra['get_shipping_last_name'] = 'Otherperson';
check( 'the combined order carries another ship-to name: not trusted', 'combined_details' === $P::box_invoice_problem( $w300, $live300 )['reason'] );
$w300->extra = $keep;
$w300->extra['get_billing_last_name'] = 'Otherperson';
check( 'the combined order carries another billing name: not trusted', 'combined_details' === $P::box_invoice_problem( $w300, $live300 )['reason'] );
$w300->extra = $keep;
check( 'e-mail case and spaces do not count', '' === $P::box_invoice_problem( $w300, $live300 )['reason'] );
check( 'the warning says it plainly', 'Order #300: the combined order #300 shows a different name, e-mail or address than the orders in this box (it was copied when the box was made), so each order\'s own invoice is printed instead of the combined one.' === $P::box_invoice_warning( [ 'reason' => 'combined_details', 'order' => '' ], 'Order #300', '300' ) );
// The first order (customer X) was cancelled before packing and taken out; the two left belong to Y.
$GLOBALS['fh_orders'][431] = fh_src( 431, 430, [ 1 => $fish( 1 ) ] );
$GLOBALS['fh_orders'][432] = fh_src( 432, 430, [ 1 => $fish( 1 ) ] );
$GLOBALS['fh_orders'][433] = fh_src( 433, 430, [ 1 => $fish( 1, 'Firefish' ) ] );
$GLOBALS['fh_orders'][431]->extra = [ 'get_billing_email' => 'x.buyer@example.test', 'get_customer_id' => 31, 'get_shipping_address_1' => '1 First Road', 'get_shipping_last_name' => 'Xavier' ];
foreach ( [ 432, 433 ] as $sid ) {
    $GLOBALS['fh_orders'][ $sid ]->extra = [ 'get_billing_email' => 'y.buyer@example.test', 'get_customer_id' => 32, 'get_shipping_address_1' => '2 Second Road', 'get_shipping_last_name' => 'Young' ];
}
$GLOBALS['fh_orders'][430] = fh_box( 430, [ 431, 432, 433 ], $thu );
$GLOBALS['fh_orders'][430]->meta['_fishotel_fulfillment_sources'] = '432,433'; // the theme took #431 out, with its line
unset( $GLOBALS['fh_orders'][430]->items[901] );
check( 'the first order was cancelled and taken out, the orders left belong to someone else: not trusted (the combined order still names the first customer)', 'combined_details' === $P::box_invoice_problem( $GLOBALS['fh_orders'][430], [ $GLOBALS['fh_orders'][432], $GLOBALS['fh_orders'][433] ] )['reason'] );
$GLOBALS['fh_orders'][431]->status = 'cancelled';
$plann = FisHotel_Ship_Day_Paperwork::plan( '2026-12-17' );
$b430  = array_values( array_filter( $planb_boxes = $plann['boxes'], function ( $b ) { return 0 === strpos( $b['label'], 'Order #430 ' ); } ) );
check( '... so on the day each order\'s own invoice prints (432, 433), with that warning', isset( $b430[0] ) && [ 432, 433 ] === array_map( function ( $i ) { return $i['order_id']; }, $b430[0]['invoices'] ) && 1 === count( preg_grep( '/^Order #430 \(combined: #432, #433\): the combined order #430 shows a different name, e-mail or address/', $plann['warnings'] ) ), json_encode( [ $b430, $plann['warnings'] ] ) );
unset( $GLOBALS['fh_orders'][430], $GLOBALS['fh_orders'][431], $GLOBALS['fh_orders'][432], $GLOBALS['fh_orders'][433] );
// Same customer, same street, a different person to receive it (a gift at home): not one ship-to.
$GLOBALS['fh_orders'][302]->extra['get_shipping_first_name'] = 'Robin';
check( 'same customer and street but a different ship-to name: each order\'s own invoice (the combined one names one person only)', 'addresses' === $P::box_invoice_problem( $w300, $live300 )['reason'] );
unset( $GLOBALS['fh_orders'][302]->extra['get_shipping_first_name'] );
// Guards no test noticed before.
$GLOBALS['fh_orders'][302]->extra['get_customer_id'] = 8;
check( 'same e-mail, two customer accounts: two customers', 'customers' === $P::box_invoice_problem( $w300, $live300 )['reason'] );
$GLOBALS['fh_orders'][302]->extra['get_customer_id'] = 7;
$GLOBALS['fh_orders'][302]->extra['get_billing_email'] = 'other.buyer@example.test';
$w300e = $w300->extra;
check( 'same customer account, two e-mails: two customers', 'customers' === $P::box_invoice_problem( $w300, $live300 )['reason'] );
$GLOBALS['fh_orders'][302]->extra['get_billing_email'] = 'SAME.Buyer@example.test ';
$dup = clone $w300;
$dup->items = $w300->items;
$dup->items[950] = new FH_P_Item( 950, $w300->items[901]->name, $w300->items[901]->qty, $w300->items[901]->product, $w300->items[901]->meta ); // the same line copied twice
check( 'the same line copied twice onto the combined order: not trusted (it would print twice)', 'lines' === $P::box_invoice_problem( $dup, $live300 )['reason'] );
$GLOBALS['fh_options']['wpo_wcpdf_documents_settings_invoice'] = $wpo_invoice_on + [ 'archive_pdf' => '1' ];
$plana = FisHotel_Ship_Day_Paperwork::plan( '2026-12-17' );
$ba    = [];
foreach ( $plana['boxes'] as $b ) {
    $ba[ (int) substr( strtok( $b['label'], ' ' ) === 'Order' ? strtok( ' ' ) : '', 1 ) ] = array_map( function ( $i ) { return $i['order_id']; }, $b['invoices'] );
}
check( 'the invoice plugin keeps a stored copy of every PDF: the printed copy cannot be made to show what was paid, so each order\'s own invoice (301, 302)', [ 301, 302 ] === $ba[300], json_encode( $ba[300] ) );
check( '... and one plain warning saying why', 1 === count( preg_grep( '/^Order #300 \(combined: #301, #302\): the invoice plugin keeps a stored copy of every invoice, so the combined invoice could not show what the customer paid; each order\'s own invoice is printed instead\.$/', $plana['warnings'] ) ), json_encode( $plana['warnings'] ) );
$GLOBALS['fh_options']['wpo_wcpdf_documents_settings_invoice'] = $wpo_invoice_on;

section( 'what has something to pack: the same lines the pick list boxes, minus gift cards' );
$pc = function ( $o ) { return FisHotel_Ship_Day::pack_counts( $o ); };
check( 'a fish order: 1 to pack', [ 'pack' => 1, 'gift_card' => 0, 'ea' => 0 ] === $pc( $GLOBALS['fh_orders'][330] ), json_encode( $pc( $GLOBALS['fh_orders'][330] ) ) );
check( 'a gift card: nothing to pack', [ 'pack' => 0, 'gift_card' => 1, 'ea' => 0 ] === $pc( $GLOBALS['fh_orders'][395] ) );
check( 'a supplier-shipped line: nothing to pack (the pick list marks it EA SHIPS)', [ 'pack' => 0, 'gift_card' => 0, 'ea' => 1 ] === $pc( $GLOBALS['fh_orders'][412] ) );
check( 'fish, dry goods and a gift card: 2 to pack', [ 'pack' => 2, 'gift_card' => 1, 'ea' => 0 ] === $pc( $GLOBALS['fh_orders'][312] ) );
check( 'a split invoice: each fish line to pack; the kept-whole invoice line to pack', 2 === $pc( $GLOBALS['fh_orders'][301] )['pack'] && 3 === $pc( $GLOBALS['fh_orders'][302] )['pack'] );
check( 'shipped, never-ships and fully refunded lines: nothing to pack (as on the pick list)', 0 === $pc( new FH_P_Order( 1, 'processing', [], [ 1 => $fish( 1, 'A', 1, [ '_fishotel_line_status' => 'shipped' ] ), 2 => $fish( 2, 'B', 1, [ '_fishotel_line_status' => 'na' ] ) ] ) )['pack'] );
$refunded_card = new FH_P_Order( 2, 'processing', [], [ 1 => $gift( 1 ), 2 => $fish( 2 ) ] );
$refunded_card->refunds = [ 2 => 1 ];
check( 'a fully refunded fish next to a gift card: nothing to pack', [ 'pack' => 0, 'gift_card' => 1, 'ea' => 0 ] === $pc( $refunded_card ) );
check( 'a gift card is read from the product\'s _gift_card = yes, the mark the theme reads; any other product is not one', FisHotel_Ship_Day::is_gift_card_product( $card ) && ! FisHotel_Ship_Day::is_gift_card_product( $tang ) && ! FisHotel_Ship_Day::is_gift_card_product( null ) );
$same_as_pick = true;
foreach ( array_merge( array_values( $saved_orders ), array_values( $GLOBALS['fh_orders'] ) ) as $o ) { // every order of both days, gift cards included: "something to pack" agrees with the pick list's rows (one rule, 10.42)
    $rows = FisHotel_Ship_Day::rows_for_order( $o );
    $has  = false;
    foreach ( $rows as $r ) {
        $has = $has || ( in_array( $r['kind'], [ 'fish', 'dry' ], true ) && $r['qty'] > 0 );
    }
    $same_as_pick = $same_as_pick && ( $has === ( $pc( $o )['pack'] > 0 ) );
}
check( '"something to pack" is exactly "the pick list boxes a fish or dry-goods row", gift cards included', $same_as_pick );

section( 'the printed copy lists every line, with a small note on a line that is not in the box — that copy only' );
$copy_items = function ( FH_P_Order $o ) {
    $out = [];
    foreach ( $o->items as $iid => $item ) {
        $out[ $iid ] = [ 'item_id' => $iid, 'name' => $item->name, 'quantity' => $item->qty, 'order_price' => '<span class="amount">$' . number_format( 10 * ( $iid % 100 ), 2 ) . '</span>', 'item' => $item, 'product' => $item->product ];
    }
    return $out;
};
/** The note the printed copy adds after a line's name ('' when none). */
$note_in = function ( $data ) {
    return preg_match( '#<span class="fishotel-box-copy-note" style="font-size:8pt;font-weight:normal;color:\#555555;">([^<]*)</span>$#', (string) ( $data['name'] ?? '' ), $m ) ? html_entity_decode( $m[1], ENT_QUOTES ) : '';
};
/** The line's name without the note. */
$bare = function ( $data ) {
    return preg_replace( '# <span class="fishotel-box-copy-note"[^>]*>[^<]*</span>$#', '', (string) ( $data['name'] ?? '' ) );
};
$listed = function ( array $items ) use ( $note_in, $bare ) {
    $out = [];
    foreach ( $items as $data ) {
        $n     = $note_in( $data );
        $out[] = html_entity_decode( $bare( $data ), ENT_QUOTES ) . ( '' !== $n ? ' ' . $n : '' );
    }
    return $out;
};
$box310 = $GLOBALS['fh_orders'][310];
$all    = $copy_items( $box310 );
$C      = 'FisHotel_Ship_Day_Paperwork';
$_GET   = [];
check( 'no packing-copy mark on the request (an e-mail, My Account, the order screen\'s own button): every line exactly as it came, no note', $all === $C::packing_copy_items( $all, $box310, 'invoice' ) );
$_GET = [ 'action' => 'generate_wpo_wcpdf', $C::COPY_VAR => '1' ];
$left = $C::packing_copy_items( $all, $box310, 'invoice' );
check( 'the packing copy of box #310 (an older box: the gift card line was copied into it): every line listed once, in the orders\' own order', [ 901, 902, 903, 904, 905 ] === array_keys( $left ), json_encode( array_keys( $left ) ) );
check( '... the gift card line carries "(check your e-mail)" right after its name, in small light type; no other line has a note', [ 'Yellow Tang', 'Flame Angel', 'PraziPro', 'Gift Card (check your e-mail)', 'Firefish' ] === $listed( $left ), json_encode( $listed( $left ) ) );
$same = true;
foreach ( $all as $k => $data ) {
    $copy_k = $left[ $k ];
    $copy_k['name'] = $bare( $copy_k );
    $same = $same && $copy_k === $data;
}
check( '... and nothing else about any line changes (quantity, price, the rest of the plugin\'s data)', $same );
$note = fh_capture( function () use ( $C, $box310 ) { $C::packing_copy_note( 'invoice', $box310 ); } );
check( '... and under the totals no line names something left off any more (nothing is left off)', false === strpos( $note, 'Not in this box' ) && false === strpos( $note, 'not listed above' ) && false === strpos( $note, 'still include them' ) && false !== strpos( $note, 'In this box: orders #311, #312, #313.' ), $note );
$box370 = $GLOBALS['fh_orders'][370];
$left   = $C::packing_copy_items( $copy_items( $box370 ), $box370, 'invoice' );
check( 'box #370: the line the supplier ships is listed with "(ships separately)", the fish without a note', [ 'Yellow Tang', 'Coral food (EverythingAquatic) (ships separately)', 'Firefish' ] === $listed( $left ), json_encode( $listed( $left ) ) );
$box440 = $GLOBALS['fh_orders'][440];
$left   = $C::packing_copy_items( $copy_items( $box440 ), $box440, 'invoice' );
$note   = fh_capture( function () use ( $C, $box440 ) { $C::packing_copy_note( 'invoice', $box440 ); } );
check( 'box #440 (made by the theme 1.36.0: no copy of the gift card in the combined order): the gift card is taken from its own order and listed in its place, once, with its note', [ 'Yellow Tang', 'Firefish', 'PraziPro', 'Gift Card (check your e-mail)' ] === $listed( $left ) && [ 901, 902, 903 ] === array_slice( array_keys( $left ), 0, 3 ), json_encode( $listed( $left ) ) . json_encode( array_keys( $left ) ) );
$card_line = (array) ( array_values( $left )[3] ?? [] );
check( '... from its own order: its quantity, its price (that order\'s own line subtotal), the order line itself and its product', 1 === (int) ( $card_line['quantity'] ?? 0 ) && '$0.00' === html_entity_decode( strip_tags( (string) ( $card_line['order_price'] ?? '' ) ), ENT_QUOTES ) && ( $card_line['item'] ?? null ) === $GLOBALS['fh_orders'][442]->items[3] && ( $card_line['product'] ?? null ) === $GLOBALS['fh_orders'][442]->items[3]->product && 3 === (int) ( $card_line['item_id'] ?? 0 ), json_encode( array_diff_key( $card_line, [ 'item' => 1, 'product' => 1 ] ) ) );
check( '... and no line under the totals names it', false === strpos( $note, 'Not in this box' ) && false !== strpos( $note, 'In this box: orders #441, #442.' ), $note );
$o330 = $GLOBALS['fh_orders'][330];
check( 'an order with nothing that needs a note: every line exactly as it came and no line printed under the totals', $copy_items( $o330 ) === $C::packing_copy_items( $copy_items( $o330 ), $o330, 'invoice' ) && '' === fh_capture( function () use ( $C, $o330 ) { $C::packing_copy_note( 'invoice', $o330 ); } ) );
check( 'the packing slip document is never changed', $all === $C::packing_copy_items( $all, $box310, 'packing-slip' ) );
$GLOBALS['fh_can'] = false;
check( 'someone who cannot run the paperwork (a customer adding the mark by hand): every line exactly as it came', $all === $C::packing_copy_items( $all, $box310, 'invoice' ) );
$GLOBALS['fh_can'] = true;
$GLOBALS['fh_options']['wpo_wcpdf_documents_settings_invoice'] = $wpo_invoice_on + [ 'archive_pdf' => '1' ];
check( 'the invoice plugin keeps a stored copy of each PDF ("archive"): every line exactly as it came (the stored copy could be the one e-mailed later)', $all === $C::packing_copy_items( $all, $box310, 'invoice' ) );
$GLOBALS['fh_options']['wpo_wcpdf_documents_settings_invoice'] = $wpo_invoice_on;
$GLOBALS['fh_wpo_doc_asked'] = [];
$C::packing_copy_items( $all, $box310, 'invoice' );
$C::packing_copy_items( $copy_items( $box440 ), $box440, 'invoice' );
check( 'the notes and the lines taken from the orders build no document object of their own', [] === $GLOBALS['fh_wpo_doc_asked'] );
$_GET = [ $C::COPY_VAR => '0' ];
check( 'any other value of the mark: every line exactly as it came', $all === $C::packing_copy_items( $all, $box310, 'invoice' ) );
$_GET = [];
check( 'not an array (another filter broke it): handed back as it came', 'x' === $C::packing_copy_items( 'x', $box310, 'invoice' ) );
check( 'the plugin hooks the invoice plugin\'s item list and the line under the totals', false !== strpos( (string) file_get_contents( dirname( __DIR__ ) . '/fishotel-batch-manager.php' ), "add_filter( 'wpo_wcpdf_order_items_data', [ 'FisHotel_Ship_Day_Paperwork', 'packing_copy_items' ], 20, 3 );" ) && false !== strpos( (string) file_get_contents( dirname( __DIR__ ) . '/fishotel-batch-manager.php' ), "add_action( 'wpo_wcpdf_after_order_details', [ 'FisHotel_Ship_Day_Paperwork', 'packing_copy_note' ], 10, 2 );" ) );
check( 'the sentence that named what was left off is gone from the code', false === strpos( (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-ship-day-paperwork.php' ), 'not listed above' ) );
section( 'the printed combined invoice shows what was paid for the orders in the box (that copy only)' );
$GLOBALS['fh_orders'][311]->extra += [ 'get_subtotal' => 50, 'get_total_discount' => 0, 'get_shipping_total' => 40, 'get_total_fees' => 0, 'get_total_tax' => 0, 'get_total' => 90, 'get_total_refunded' => 0, 'get_payment_method_title' => 'Card' ];
$GLOBALS['fh_orders'][312]->extra += [ 'get_subtotal' => 100, 'get_total_discount' => 10, 'get_shipping_total' => 40, 'get_total_fees' => -5, 'get_total_tax' => 0, 'get_total' => 125, 'get_total_refunded' => 20, 'get_payment_method_title' => 'Card', 'get_customer_note' => 'Please leave at the side door' ];
$GLOBALS['fh_orders'][313]->extra += [ 'get_subtotal' => 60, 'get_total_discount' => 0, 'get_shipping_total' => 40, 'get_total_fees' => 0, 'get_total_tax' => 3.5, 'get_total' => 103.5, 'get_total_refunded' => 0, 'get_payment_method_title' => 'Check' ];
$theirs = [ 'cart_subtotal' => [ 'label' => 'Subtotal:', 'value' => '$210.00' ], 'order_total' => [ 'label' => 'Total:', 'value' => '$210.00' ] ]; // the combined order's own: items only
$_GET   = [];
check( 'no packing-copy mark: the combined order\'s totals as they came', $theirs === $C::packing_copy_totals( $theirs, $box310 ) );
$_GET = [ 'action' => 'generate_wpo_wcpdf', $C::COPY_VAR => '1' ];
check( 'the mark, but the invoice\'s lines were not read for the packing copy (another document): as they came', $theirs === $C::packing_copy_totals( $theirs, $GLOBALS['fh_orders'][300] ) );
$C::packing_copy_items( $copy_items( $box310 ), $box310, 'invoice' );
$tot = $C::packing_copy_totals( $theirs, $box310 );
$vals = [];
foreach ( (array) $tot as $k => $row ) {
    $vals[ $k ] = $row['label'] . ' ' . html_entity_decode( strip_tags( $row['value'] ), ENT_QUOTES );
}
check( 'the packing copy of box #310: subtotal, discount, shipping, fees and credits, tax, payment (its own key: the invoice plugin hides a "payment_method" row), total, refunded, total after refunds — summed over its orders', [ 'cart_subtotal' => 'Subtotal $210.00', 'discount' => 'Discount -$10.00', 'shipping' => 'Shipping $120.00', 'fishotel_fees' => 'Fees and credits -$5.00', 'fishotel_tax' => 'Tax $3.50', 'fishotel_payment' => 'Payment method Card, Check', 'fishotel_total' => 'Total $318.50', 'fishotel_refunded' => 'Refunded -$20.00', 'fishotel_net' => 'Total after refunds $298.50' ] === $vals, json_encode( $vals ) );
$note = fh_capture( function () use ( $C, $box310 ) { $C::packing_copy_note( 'invoice', $box310 ); } );
check( '... and under the totals: the customer\'s own order numbers (their notes are not repeated: the theme already prints them on the combined invoice)', false !== strpos( $note, 'In this box: orders #311, #312, #313. The totals above are what was paid for those orders, shipping included.' ) && false === strpos( $note, 'Please leave at the side door' ), $note );
check( 'an order in no box: its totals as they came (they are already its own)', $theirs === $C::packing_copy_totals( $theirs, $o330 ) || ( $C::packing_copy_items( $copy_items( $o330 ), $o330, 'invoice' ) && $theirs === $C::packing_copy_totals( $theirs, $o330 ) ) );
$C::packing_copy_items( $copy_items( $o330 ), $o330, 'invoice' );
check( '... also after its lines were read for the packing copy', $theirs === $C::packing_copy_totals( $theirs, $o330 ) );
$GLOBALS['fh_options']['wpo_wcpdf_documents_settings_invoice'] = $wpo_invoice_on + [ 'archive_pdf' => '1' ];
check( 'the invoice plugin keeps stored copies: as they came', $theirs === $C::packing_copy_totals( $theirs, $box310 ) );
$GLOBALS['fh_options']['wpo_wcpdf_documents_settings_invoice'] = $wpo_invoice_on;
$GLOBALS['fh_can'] = false;
check( 'someone who cannot run the paperwork: as they came', $theirs === $C::packing_copy_totals( $theirs, $box310 ) );
$GLOBALS['fh_can'] = true;
check( 'not an array: handed back as it came', 'x' === $C::packing_copy_totals( 'x', $box310 ) );
check( 'the plugin hooks the invoice plugin\'s finished totals after the theme\'s refund rows (priority 20), so nothing re-adds the combined order\'s own figures', false !== strpos( (string) file_get_contents( dirname( __DIR__ ) . '/fishotel-batch-manager.php' ), "add_filter( 'wpo_wcpdf_woocommerce_totals', [ 'FisHotel_Ship_Day_Paperwork', 'packing_copy_totals' ], 30, 2 );" ) && false === strpos( (string) file_get_contents( dirname( __DIR__ ) . '/fishotel-batch-manager.php' ), 'wpo_wcpdf_raw_order_totals' ) );
$C::packing_copy_items( $all, $box310, 'invoice' );
check( 'the line under the totals prints on the invoice only, never on another document of the same request', '' === fh_capture( function () use ( $C, $box310 ) { $C::packing_copy_note( 'packing-slip', $box310 ); } ) );
$_GET = [];
$cardv = new FH_P_Product( 16, 'Gift Card - $50' );
$cardv->parent = 15; // a gift card sold as a variation: the mark is on its parent
$GLOBALS['fh_products'][16] = $cardv;
check( 'a gift card sold as a variation (the parent carries the mark) is a gift card', FisHotel_Ship_Day::is_gift_card_product( $cardv ) && [ 'pack' => 0, 'gift_card' => 1, 'ea' => 0 ] === FisHotel_Ship_Day::pack_counts( new FH_P_Order( 3, 'processing', [], [ 1 => new FH_P_Item( 1, 'Gift Card - $50', 1, $cardv ) ] ) ) );
check( 'the paperwork settings explain the invoices in plain words', false !== strpos( FisHotel_Ship_Day_Paperwork::panel_html( FisHotel_Ship_Day_Paperwork::normalize_settings( [] ), [] ), 'A combined box gets ONE invoice' ) );
$GLOBALS['fh_orders']   = $saved_orders;
$GLOBALS['fh_products'] = $saved_products;


/* ── AJAX, settings form, page ────────────────────────────────────── */

$host = new FH_Paper_Host();

section( 'AJAX: nonce and capability' );
$GLOBALS['fh_options'] = [];
$_POST = [ 'nonce' => 'nonce-fishotel_ship_day_paperwork', 'delivery_date' => '2026-11-20' ];
$reply = fh_json( [ $host, 'ajax_ship_day_paperwork' ] );
check( 'the right nonce: success, exactly plan()', $reply && $reply->ok && json_encode( FisHotel_Ship_Day_Paperwork::plan( '2026-11-20' ) ) === json_encode( $reply->data ) );
$_POST = [ 'nonce' => 'nonce-fishotel_ship_day', 'delivery_date' => '2026-11-20' ];
$reply = fh_json( [ $host, 'ajax_ship_day_paperwork' ] );
check( 'another nonce (the pick list\'s) is refused', $reply && ! $reply->ok && 'Unauthorized.' === $reply->data['message'] );
$_POST = [ 'nonce' => 'nonce-fishotel_ship_day_paperwork', 'delivery_date' => '2026-11-20' ];
$GLOBALS['fh_can'] = false;
$reply = fh_json( [ $host, 'ajax_ship_day_paperwork' ] );
$GLOBALS['fh_can'] = true;
check( 'without the Ship Day page\'s capability: refused', $reply && ! $reply->ok );
$_POST = [ 'nonce' => 'nonce-fishotel_ship_day_paperwork', 'delivery_date' => 'soon' ];
$reply = fh_json( [ $host, 'ajax_ship_day_paperwork' ] );
check( 'a bad date: a plain error', $reply && ! $reply->ok && 'Pick a valid delivery date.' === $reply->data['message'] );

section( 'settings form: capability, nonce, saved, back to Ship Day' );
$GLOBALS['fh_options'] = [];
$_POST = [ '_wpnonce' => 'nonce-fishotel_ship_day_paperwork_settings', 'acclimation_id' => '501', 'labels_id' => '503', 'label_copies' => '5' ];
try {
    $host->save_ship_day_paperwork_settings();
    $to = null;
} catch ( FH_Redirect $r ) {
    $to = $r->to;
}
check( 'saved: the PDF kept, the image cleared, 5 labels; not autoloaded', [ 'acclimation_id' => 501, 'labels_id' => 0, 'label_copies' => 5 ] === get_option( 'fishotel_ship_day_paperwork' ) && false === $GLOBALS['fh_option_autoload']['fishotel_ship_day_paperwork'] );
check( '... and back to the page with "Saved."', 'https://example.test/wp-admin/admin.php?page=fishotel-ship-day&paperwork=saved' === $to );
$GLOBALS['fh_options'] = [];
$_POST['_wpnonce']     = 'wrong';
$out = fh_capture( [ $host, 'save_ship_day_paperwork_settings' ] );
check( 'a bad nonce: stopped, nothing saved', false !== strpos( $out, 'wp_die' ) || false !== strpos( $out, 'expired' ) );
check( '... nothing saved', false === get_option( 'fishotel_ship_day_paperwork' ) );
$_POST['_wpnonce'] = 'nonce-fishotel_ship_day_paperwork_settings';
$GLOBALS['fh_can'] = false;
$out = fh_capture( [ $host, 'save_ship_day_paperwork_settings' ] );
$GLOBALS['fh_can'] = true;
check( 'without the capability: turned away, nothing saved', '[wp_die: Unauthorized.]' === $out && false === get_option( 'fishotel_ship_day_paperwork' ) );

section( 'the page: the button beside Build Ship Day, the settings, the scripts' );
$GLOBALS['admin_page_hooks'] = [ 'fishotel-misc' => 'fishotel-tools' ];
$GLOBALS['fh_options']       = [ 'fishotel_ship_day_paperwork' => [ 'acclimation_id' => 501, 'labels_id' => 0, 'label_copies' => 4 ] ];
$_GET  = [ 'page' => 'fishotel-ship-day' ];
$page  = fh_capture( [ $host, 'render_ship_day_page' ] );
$build = strpos( $page, 'id="fh-sd-generate"' );
$btn   = strpos( $page, 'id="fh-sd-paperwork"' );
check( '"Print the day\'s paperwork" sits right after Build Ship Day', false !== $build && false !== $btn && $btn > $build && $btn - $build < 400 && false !== strpos( $page, 'Print the day&rsquo;s paperwork</button>' ) );
check( 'its request: admin-ajax, its own action and nonce', false !== strpos( $page, 'data-ajax="https://example.test/wp-admin/admin-ajax.php" data-action="fishotel_ship_day_paperwork" data-nonce="nonce-fishotel_ship_day_paperwork"' ) );
check( 'progress, warnings and files areas', false !== strpos( $page, 'id="fh-sd-paperwork-status"' ) && false !== strpos( $page, 'id="fh-sd-paperwork-warnings"' ) && false !== strpos( $page, 'id="fh-sd-paperwork-files"' ) );
check( 'settings form posts to admin-post.php with its action and nonce', false !== strpos( $page, 'action="https://example.test/wp-admin/admin-post.php"' ) && false !== strpos( $page, 'name="action" value="fishotel_ship_day_paperwork_settings"' ) && false !== strpos( $page, 'name="_wpnonce" value="nonce-fishotel_ship_day_paperwork_settings"' ) );
check( 'the two selects list the Media Library PDFs (not the image), the saved one picked', false !== strpos( $page, '<option value="501" selected>Acclimation sheet' ) && false !== strpos( $page, '<option value="502">Shipping labels' ) && false === strpos( $page, 'value="503"' ) && false !== strpos( $page, 'name="label_copies" min="1" max="20" value="4"' ) );
check( 'no "Saved." unless just saved', false === strpos( $page, '>Saved.<' ) );
$_GET = [ 'page' => 'fishotel-ship-day', 'paperwork' => 'saved' ];
check( '?paperwork=saved shows "Saved." with the settings open', false !== strpos( fh_capture( [ $host, 'render_ship_day_page' ] ), '<p style="color:#7bd88f;margin:8px 0;">Saved.</p>' ) );
check( 'scripts: the vendored pdf-lib and the button script, from the plugin itself (no CDN), in the footer', 'https://example.test/wp-content/plugins/fishotel-batch-manager/assists/vendor/pdf-lib/pdf-lib.min.js' === $GLOBALS['fh_scripts']['fishotel-pdf-lib']['src'] && 'https://example.test/wp-content/plugins/fishotel-batch-manager/assists/ship-day/paperwork.js' === $GLOBALS['fh_scripts']['fishotel-ship-day-paperwork']['src'] && [ 'fishotel-pdf-lib', 'fishotel-ship-day-print-watcher' ] === $GLOBALS['fh_scripts']['fishotel-ship-day-paperwork']['deps'] && true === $GLOBALS['fh_scripts']['fishotel-pdf-lib']['footer'] );
check( '"Send to the printers" (10.36): its script from the plugin itself, in the footer, loaded before the button script and versioned with the plugin', 'https://example.test/wp-content/plugins/fishotel-batch-manager/assists/ship-day/print-watcher.js' === $GLOBALS['fh_scripts']['fishotel-ship-day-print-watcher']['src'] && true === $GLOBALS['fh_scripts']['fishotel-ship-day-print-watcher']['footer'] && '10.36' === $GLOBALS['fh_scripts']['fishotel-ship-day-print-watcher']['ver'] && is_file( dirname( __DIR__ ) . '/assists/ship-day/print-watcher.js' ) );
$files_at = strpos( $page, 'id="fh-sd-paperwork-files"' );
$send_at  = strpos( $page, '<div id="fh-sd-paperwork-send" style="display:none;' );
check( '... its box right under the files, empty and hidden until the script has something to show (no button in the page itself)', false !== $send_at && $send_at > $files_at && 1 === preg_match( '#<div id="fh-sd-paperwork-send" style="display:none;[^"]*"></div>#', $page ) && false === strpos( $page, 'fh-sd-pw-send' ) );
check( '... plain words under Paperwork settings: what it does, the folder, that the Print Watcher must be running, how to change the folder, nothing saved on the website', false !== strpos( $page, '<strong>Send to the printers</strong> puts the two files straight into the Print Watcher&rsquo;s folder (Documents &rarr; FisHotel-PrintQueue)' ) && false !== strpos( $page, 'The Print Watcher must be running &mdash; the fish icon near the clock.' ) && false !== strpos( $page, '&ldquo;change&rdquo; picks another, &ldquo;forget&rdquo; stops using it' ) && false !== strpos( $page, 'Nothing about it is saved on the website' ) );
$watcher_js = (string) file_get_contents( dirname( __DIR__ ) . '/assists/ship-day/print-watcher.js' );
check( '... and the server has no part in it: the script makes no request, and the plugin has no new action, option or capability for it', 0 === preg_match( '/\bfetch\s*\(|XMLHttpRequest|sendBeacon|admin-ajax|wp-json|\.ajax\s*\(/', $watcher_js ) && 0 === preg_match( '/print[_-]?watcher/i', (string) file_get_contents( dirname( __DIR__ ) . '/fishotel-batch-manager.php' ) . (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-ajax.php' ) ) && 0 === preg_match( '/(update|add|delete)_option\s*\(/', (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-ship-day-paperwork.php' ) ) && 2 === preg_match_all( '/get_option\s*\(/', (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-ship-day-paperwork.php' ) ) && 1 === preg_match_all( "/get_option\\( 'wpo_wcpdf_documents_settings_invoice'/", (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-ship-day-paperwork.php' ) ) ); // its own settings, and (10.42) a read of the invoice plugin's invoice settings
check( 'the vendored library and its MIT licence are in the plugin', is_file( dirname( __DIR__ ) . '/assists/vendor/pdf-lib/pdf-lib.min.js' ) && false !== strpos( (string) file_get_contents( dirname( __DIR__ ) . '/assists/vendor/pdf-lib/LICENSE.md' ), 'MIT License' ) );
$GLOBALS['fh_can'] = false;
$GLOBALS['fh_scripts'] = [];
check( 'a user without the capability: turned away before anything loads', '[wp_die: Unauthorized.]' === fh_capture( [ $host, 'render_ship_day_page' ] ) && [] === $GLOBALS['fh_scripts'] );
$GLOBALS['fh_can'] = true;

section( 'one rule for the pick list and the paperwork: the theme\'s fishotel_line_ships_in_box() (1.36.0) for dry goods, a gift card always' );
$GLOBALS['fh_p_not_shipped'] = [ 16 => true ];
if ( ! function_exists( 'fishotel_line_ships_in_box' ) ) {
    /** Stand-in for the theme's rule: product 16 (a Virtual item that is not a gift card) never goes in a box. */
    function fishotel_line_ships_in_box( $item ) {
        if ( 'na' === (string) $item->get_meta( '_fishotel_line_status' ) ) {
            return false; // as the theme's rule: a line staff marked N/A never goes in a box, whatever it is
        }
        $p = $item->get_product();
        if ( is_object( $p ) && ! empty( $GLOBALS['fh_p_throw'][ (int) $p->get_id() ] ) ) {
            throw new RuntimeException( 'the theme rule failed' );
        }
        return ! ( is_object( $p ) && ! empty( $GLOBALS['fh_p_not_shipped'][ (int) $p->get_id() ] ) );
    }
}
$consult  = new FH_P_Product( 16, 'Video consult' );
$_GET     = [ 'action' => 'generate_wpo_wcpdf', $C::COPY_VAR => '1' ];
$GLOBALS['fh_can'] = true;
$virtual  = new FH_P_Order( 501, 'processing', $thu, [ 1 => new FH_P_Item( 1, 'Yellow Tang', 1, $tang ), 2 => new FH_P_Item( 2, 'Video consult', 1, $consult ), 3 => new FH_P_Item( 3, 'PraziPro', 1, $prazi ) ] );
$v_rows   = array_column( FisHotel_Ship_Day::rows_for_order( $virtual ), 'name' );
check( 'a Virtual item the theme says is not shipped: not on the pick list', ! in_array( 'Video consult', $v_rows, true ) && in_array( 'PraziPro', $v_rows, true ), json_encode( $v_rows ) );
check( '... not counted as something to pack', [ 'pack' => 2, 'gift_card' => 1, 'ea' => 0 ] === FisHotel_Ship_Day::pack_counts( $virtual ), json_encode( FisHotel_Ship_Day::pack_counts( $virtual ) ) );
$v_left = $C::packing_copy_items( $copy_items( $virtual ), $virtual, 'invoice' );
check( '... and listed on the printed copy with "(not in this box)", the fish and the dry good without a note', [ 'Yellow Tang', 'Video consult (not in this box)', 'PraziPro' ] === $listed( $v_left ) && [ 1, 2, 3 ] === array_keys( $v_left ), json_encode( $listed( $v_left ) ) );
$only_v = new FH_P_Order( 502, 'processing', $thu, [ 1 => new FH_P_Item( 1, 'Video consult', 1, $consult ) ] );
check( 'an order of only that item: nothing on the pick list and nothing to pack', [] === FisHotel_Ship_Day::rows_for_order( $only_v ) && 0 === FisHotel_Ship_Day::pack_counts( $only_v )['pack'] );
$GLOBALS['fh_p_not_shipped'] = [ 10 => true ];
check( 'a fish is never dropped by the theme\'s rule (dry goods only)', in_array( 'Yellow Tang', array_column( FisHotel_Ship_Day::rows_for_order( $virtual ), 'name' ), true ) && 3 === FisHotel_Ship_Day::pack_counts( $virtual )['pack'] );
$GLOBALS['fh_p_not_shipped'] = [];
check( 'a gift card is left off whatever the theme says', 0 === FisHotel_Ship_Day::pack_counts( new FH_P_Order( 503, 'processing', $thu, [ 1 => new FH_P_Item( 1, 'Gift Card', 1, $card ) ] ) )['pack'] );

// The theme 1.36.0 copies into a combined order only the lines its own rule says go in a box, so a
// fish line staff marked N/A is not copied either. The combined invoice still stands for the box.
$GLOBALS['fh_orders'][451] = fh_src( 451, 450, [ 1 => $fish( 1 ) ] );
$GLOBALS['fh_orders'][452] = fh_src( 452, 450, [ 1 => $fish( 1, 'Firefish' ), 2 => $fish( 2, 'Bicolor Blenny', 1, [ '_fishotel_line_status' => 'na' ] ) ] );
foreach ( [ 451, 452 ] as $sid ) {
    $GLOBALS['fh_orders'][ $sid ]->extra = [ 'get_billing_email' => 'same.buyer@example.test', 'get_customer_id' => 7, 'get_shipping_address_1' => '5 Example Lane' ];
}
$GLOBALS['fh_orders'][450] = fh_box( 450, [ 451, 452 ], $thu, [ '452:2' ] );
$box450  = $GLOBALS['fh_orders'][450];
$p450    = $C::box_invoice_problem( $box450, [ $GLOBALS['fh_orders'][451], $GLOBALS['fh_orders'][452] ] );
check( 'a box whose combined order has no copy of a fish line marked N/A (the theme leaves it out by its own rule): the combined invoice still stands for the box', '' === $p450['reason'], json_encode( $p450 ) );
$left450 = $C::packing_copy_items( $copy_items( $box450 ), $box450, 'invoice' );
$note450 = fh_capture( function () use ( $C, $box450 ) { $C::packing_copy_note( 'invoice', $box450 ); } );
check( '... and the N/A line is taken from its own order and listed in its place with "(not in this box)"; nothing named under the totals', [ 'Yellow Tang', 'Firefish', 'Bicolor Blenny (not in this box)' ] === $listed( $left450 ) && false === strpos( $note450, 'Not in this box' ), json_encode( $listed( $left450 ) ) . $note450 );
// Staff marks a line N/A AFTER the box was made: the combined order still holds its copy (the theme never
// copies _fishotel_line_status), so the note must be read on the customer's own line.
$GLOBALS['fh_orders'][454] = fh_box( 454, [ 451, 452 ], $thu );
$left454 = $C::packing_copy_items( $copy_items( $GLOBALS['fh_orders'][454] ), $GLOBALS['fh_orders'][454], 'invoice' );
check( 'a line marked N/A after the box was made (its copy is still on the combined order): listed once, with "(not in this box)" read from the customer\'s own line', [ 'Yellow Tang', 'Firefish', 'Bicolor Blenny (not in this box)' ] === $listed( $left454 ), json_encode( $listed( $left454 ) ) );
unset( $GLOBALS['fh_orders'][454] );
// A line taken from its own order shows its details (a gift card's choice, its recipient) as the plugin
// prints a copied line's: wpo_ips_display_item_meta() on that line.
$GLOBALS['fh_meta_shown'] = [];
$left450m = $C::packing_copy_items( $copy_items( $box450 ), $box450, 'invoice' );
$from_own = array_values( $left450m )[2] ?? [];
check( 'a line taken from its own order carries its details as the invoice plugin prints them for any line (wpo_ips_display_item_meta, echo off)', '<ul class="wc-item-meta"><li>Size: Medium</li></ul>' === ( $from_own['meta'] ?? null ) && [ [ 2, false ] ] === $GLOBALS['fh_meta_shown'], json_encode( [ $from_own['meta'] ?? null, $GLOBALS['fh_meta_shown'] ] ) );
$GLOBALS['fh_meta_throw'] = true;
$left450t = $C::packing_copy_items( $copy_items( $box450 ), $box450, 'invoice' );
check( '... and when the plugin\'s function fails on it, the line is still listed, without details', 'Bicolor Blenny (not in this box)' === $listed( $left450t )[2] && '' === ( array_values( $left450t )[2]['meta'] ?? null ) );
$GLOBALS['fh_meta_throw'] = false;
$GLOBALS['fh_orders'][453] = fh_box( 453, [ 451, 452 ], $thu, [ '452:1' ] );
check( '... while a missing fish that does go in the box is still a mismatch', 'lines' === $C::box_invoice_problem( $GLOBALS['fh_orders'][453], [ $GLOBALS['fh_orders'][451], $GLOBALS['fh_orders'][452] ] )['reason'] );
unset( $GLOBALS['fh_orders'][450], $GLOBALS['fh_orders'][451], $GLOBALS['fh_orders'][452], $GLOBALS['fh_orders'][453] );
$GLOBALS['fh_p_throw'] = [ 16 => true ];
check( 'when the theme\'s rule fails, a dry good goes in the box as before: on the pick list, something to pack, expected on the combined order', in_array( 'Video consult', array_column( FisHotel_Ship_Day::rows_for_order( $only_v ), 'name' ), true ) && 1 === FisHotel_Ship_Day::pack_counts( $only_v )['pack'] && FisHotel_Ship_Day::item_copied_into_box( $only_v->items[1] ) );
$GLOBALS['fh_p_throw'] = [];
$_GET = [];

section( 'the printed invoice adds up: every line the customer paid for, with its price, a note on what is not in the box' );
$priced = function ( $iid, $name, $qty, $product, $total, $meta = [] ) {
    $i        = new FH_P_Item( $iid, $name, $qty, $product, $meta );
    $i->total = (float) $total;
    return $i;
};
/** What the invoice plugin hands the filter: one entry per line of THIS order, its price from this order's line subtotal. */
$wpo_items = function ( FH_P_Order $o ) {
    $out = [];
    foreach ( $o->items as $iid => $item ) {
        $out[ $iid ] = [ 'item_id' => $iid, 'row_class' => 'item-' . $iid, 'name' => $item->name, 'quantity' => $item->qty, 'order_price' => $o->get_formatted_line_subtotal( $item ), 'item' => $item, 'product' => $item->product ];
    }
    return $out;
};
$cents = function ( array $items ) {
    $sum = 0;
    foreach ( $items as $data ) {
        $sum += (int) round( 100 * (float) str_replace( [ '$', ',' ], '', html_entity_decode( strip_tags( (string) $data['order_price'] ), ENT_QUOTES ) ) );
    }
    return $sum;
};
$odd_card = 'Gift Card <b>"$50" & more</b>'; // a name with markup and quotes in it
/** Three orders of one customer in box $box: a fish and a gift card; a line the supplier ships and a fish; dry goods ×2. */
$make_box = function ( $box, array $skip ) use ( $priced, $tang, $card, $eafood, $prazi, $thu, $odd_card ) {
    $a = $box + 1;
    $b = $box + 2;
    $c = $box + 3;
    $GLOBALS['fh_orders'][ $a ] = fh_src( $a, $box, [ 1 => $priced( 1, 'Yellow Tang', 1, $tang, 40 ), 2 => $priced( 2, $odd_card, 1, $card, 50 ) ] );
    $GLOBALS['fh_orders'][ $b ] = fh_src( $b, $box, [ 1 => $priced( 1, 'Coral food (EverythingAquatic)', 1, $eafood, 20 ), 2 => $priced( 2, 'Firefish', 1, $tang, 30 ) ] );
    $GLOBALS['fh_orders'][ $c ] = fh_src( $c, $box, [ 1 => $priced( 1, 'PraziPro', 2, $prazi, 30 ) ] );
    foreach ( [ $a => 90, $b => 50, $c => 30 ] as $sid => $sub ) {
        $GLOBALS['fh_orders'][ $sid ]->extra = [ 'get_billing_email' => 'same.buyer@example.test', 'get_customer_id' => 7, 'get_shipping_address_1' => '5 Example Lane', 'get_subtotal' => $sub, 'get_total_discount' => 0, 'get_shipping_total' => 40, 'get_total_fees' => 0, 'get_total_tax' => 0, 'get_total' => $sub + 40, 'get_total_refunded' => 0, 'get_payment_method_title' => 'Card' ];
    }
    $GLOBALS['fh_orders'][ $box ] = fh_box( $box, [ $a, $b, $c ], $thu, $skip );
    return $GLOBALS['fh_orders'][ $box ];
};
$_GET    = [ 'action' => 'generate_wpo_wcpdf', $C::COPY_VAR => '1' ];
$GLOBALS['fh_filters']['wpo_wcpdf_order_item_data'] = [ function ( $data, $order, $type ) {
    $GLOBALS['fh_item_data_seen'][] = [ (int) $order->get_id(), (int) $data['item_id'], $type ];
    return $data;
} ];
$GLOBALS['fh_item_data_seen'] = [];
$new_box = $make_box( 460, [ '461:2' ] ); // the theme 1.36.0: the gift card is not copied
$old_box = $make_box( 470, [] );          // an older box: the gift card was copied
$want    = [ 'Yellow Tang', $odd_card . ' (check your e-mail)', 'Coral food (EverythingAquatic) (ships separately)', 'Firefish', 'PraziPro' ];
check( 'both boxes can print the one combined invoice', '' === $C::box_invoice_problem( $new_box, [ $GLOBALS['fh_orders'][461], $GLOBALS['fh_orders'][462], $GLOBALS['fh_orders'][463] ] )['reason'] && '' === $C::box_invoice_problem( $old_box, [ $GLOBALS['fh_orders'][471], $GLOBALS['fh_orders'][472], $GLOBALS['fh_orders'][473] ] )['reason'] );
$new_list = $C::packing_copy_items( $wpo_items( $new_box ), $new_box, 'invoice' );
$new_tot  = $C::packing_copy_totals( [ 'cart_subtotal' => [ 'label' => 'Subtotal', 'value' => '$110.00' ] ], $new_box );
$old_list = $C::packing_copy_items( $wpo_items( $old_box ), $old_box, 'invoice' );
$old_tot  = $C::packing_copy_totals( [ 'cart_subtotal' => [ 'label' => 'Subtotal', 'value' => '$170.00' ] ], $old_box );
check( '(a) a box made by the theme 1.36.0 (no copy of the gift card): all five lines, in the orders\' own order, each once, with its note', $want === $listed( $new_list ), json_encode( $listed( $new_list ) ) );
check( '(b) an older box that still holds the gift card line: the same five lines, the gift card once (never twice)', $want === $listed( $old_list ), json_encode( $listed( $old_list ) ) );
check( '... the quantities are the orders\' own (dry goods ×2)', [ 1, 1, 1, 1, 2 ] === array_map( 'intval', array_column( array_values( $new_list ), 'quantity' ) ) && [ 1, 1, 1, 1, 2 ] === array_map( 'intval', array_column( array_values( $old_list ), 'quantity' ) ) );
check( '... and the lines add up to the subtotal printed under them: $170.00 = $90 + $50 + $30 (the gift card\'s $50 included)', 17000 === $cents( $new_list ) && 17000 === $cents( $old_list ) && 'Subtotal $170.00' === $new_tot['cart_subtotal']['label'] . ' ' . html_entity_decode( strip_tags( $new_tot['cart_subtotal']['value'] ), ENT_QUOTES ) && $new_tot === $old_tot, $cents( $new_list ) . ' / ' . $cents( $old_list ) . ' / ' . json_encode( $new_tot['cart_subtotal'] ?? null ) );
$built = null;
foreach ( $new_list as $k => $data ) {
    if ( $data['item'] === $GLOBALS['fh_orders'][461]->items[2] ) {
        $built = $data;
    }
}
check( '... the gift card taken from its own order: its name escaped (markup and quotes print as text), then the note, its price $50.00 from that order', is_array( $built ) && 'Gift Card &lt;b&gt;&quot;$50&quot; &amp; more&lt;/b&gt; <span class="fishotel-box-copy-note" style="font-size:8pt;font-weight:normal;color:#555555;">(check your e-mail)</span>' === $built['name'] && '$50.00' === html_entity_decode( strip_tags( $built['order_price'] ), ENT_QUOTES ), json_encode( $built['name'] ?? null ) );
check( '... and handed to the invoice plugin\'s own per-line filter with ITS order (so the theme\'s refund marks read the right order)', [ [ 461, 2, 'invoice' ] ] === $GLOBALS['fh_item_data_seen'], json_encode( $GLOBALS['fh_item_data_seen'] ) );
check( '... a copied line keeps the invoice plugin\'s own name (its markup is the plugin\'s to clean) with only the note added', $odd_card . ' <span class="fishotel-box-copy-note" style="font-size:8pt;font-weight:normal;color:#555555;">(check your e-mail)</span>' === array_values( $old_list )[1]['name'] );
$GLOBALS['fh_filters']['wpo_wcpdf_order_item_data'] = [];
foreach ( [ 460, 461, 462, 463, 470, 471, 472, 473 ] as $gone ) {
    unset( $GLOBALS['fh_orders'][ $gone ] );
}
// An order on its own (in no box) with a fish and a gift card.
$solo = new FH_P_Order( 490, 'processing', $thu, [ 1 => $priced( 1, 'Yellow Tang', 1, $tang, 40 ), 2 => $priced( 2, 'Gift Card', 1, $card, 50 ) ] );
$solo_items = $wpo_items( $solo );
$solo_list  = $C::packing_copy_items( $solo_items, $solo, 'invoice' );
check( 'an order on its own with a fish and a gift card: both lines listed (the gift card is no longer left off there either), the gift card with its note, $90.00 in all', [ 'Yellow Tang', 'Gift Card (check your e-mail)' ] === $listed( $solo_list ) && 9000 === $cents( $solo_list ), json_encode( $listed( $solo_list ) ) );
check( '... and nothing printed under its totals', '' === fh_capture( function () use ( $C, $solo ) { $C::packing_copy_note( 'invoice', $solo ); } ) );
$_GET = [];
check( '... while the invoice the customer gets by e-mail or opens in My Account (no mark) is exactly as the invoice plugin made it', $solo_items === $C::packing_copy_items( $solo_items, $solo, 'invoice' ) );
$GLOBALS['fh_can'] = false;
$_GET = [ 'action' => 'generate_wpo_wcpdf', $C::COPY_VAR => '1' ];
check( '... also when the customer adds the mark to the link by hand', $solo_items === $C::packing_copy_items( $solo_items, $solo, 'invoice' ) );
$GLOBALS['fh_can'] = true;
check( 'the three notes, in plain words: a gift card, a line the supplier ships, anything else not in the box', method_exists( $C, 'box_copy_note_text' ) && 'check your e-mail' === $C::box_copy_note_text( 'gift_card' ) && 'ships separately' === $C::box_copy_note_text( 'ea' ) && 'not in this box' === $C::box_copy_note_text( 'not_in_box' ) && '' === $C::box_copy_note_text( '' ) );
$_GET = [];

$main = (string) file_get_contents( dirname( __DIR__ ) . '/fishotel-batch-manager.php' );
check( 'the plugin loads the class and registers the AJAX action and the settings handler (logged-in only, no nopriv)', false !== strpos( $main, "require_once FISHOTEL_PLUGIN_DIR . 'includes/class-ship-day-paperwork.php';" ) && false !== strpos( $main, "add_action( 'wp_ajax_fishotel_ship_day_paperwork'," ) && false !== strpos( $main, "add_action( 'admin_post_fishotel_ship_day_paperwork_settings'," ) && false === strpos( $main, 'nopriv_fishotel_ship_day_paperwork' ) );

echo "\n{$passes} passed, {$failures} failed.\n";
exit( $failures > 0 ? 1 : 0 );
