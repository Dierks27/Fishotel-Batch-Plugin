<?php
/**
 * Stand-in WordPress / WooCommerce for the local-pickup and holiday tests
 * (10.39): options with their option_/default_option_ filters, a small hook
 * table, notices, captured mail, a cart, a session and orders that behave as
 * far as the code under test reads them. Not a test: it prints nothing and
 * does nothing when run on its own (CI runs every tests/*.php).
 *
 * Every name, address, order number and price in the tests is invented.
 */

if ( 'cli' !== PHP_SAPI ) {
    exit;
}
if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}

$GLOBALS['fh_t'] = [
    'options' => [], 'hooks' => [], 'notices' => [], 'mail' => [], 'orders' => [], 'terms' => [],
    'parents' => [], 'can' => true, 'now' => null, 'wc' => null, 'rest' => false, 'ea' => [], 'host' => null, 'shipments' => [],
];

/** Empty the world between sections. */
function fh_t_reset() {
    $hooks            = $GLOBALS['fh_t']['hooks'];
    $GLOBALS['fh_t']  = [
        'options' => [], 'hooks' => $hooks, 'notices' => [], 'mail' => [], 'orders' => [], 'terms' => [],
        'parents' => [], 'can' => true, 'now' => null, 'wc' => null, 'rest' => false, 'ea' => [], 'host' => null, 'shipments' => [],
    ];
    $_POST = [];
    if ( class_exists( 'FisHotel_Delivery_Rules' ) ) {
        FisHotel_Delivery_Rules::reset_shared();
        FisHotel_Delivery_Rules::flush_booked_cache();
        if ( method_exists( 'FisHotel_Delivery_Rules', 'set_clock' ) ) {
            FisHotel_Delivery_Rules::set_clock( null );
        }
    }
    if ( class_exists( 'FisHotel_Holidays' ) ) {
        FisHotel_Holidays::flush();
    }
    if ( class_exists( 'FisHotel_Pickup' ) ) {
        FisHotel_Pickup::flush();
    }
}

/* ── hooks ── */
function add_filter( $tag, $cb, $priority = 10, $args = 1 ) {
    $GLOBALS['fh_t']['hooks'][ $tag ][ (int) $priority ][] = [ $cb, (int) $args ];
    return true;
}
function add_action( $tag, $cb, $priority = 10, $args = 1 ) {
    return add_filter( $tag, $cb, $priority, $args );
}
function remove_filter( $tag, $cb, $priority = 10 ) {
    foreach ( $GLOBALS['fh_t']['hooks'][ $tag ][ (int) $priority ] ?? [] as $i => $row ) {
        if ( $row[0] === $cb ) {
            unset( $GLOBALS['fh_t']['hooks'][ $tag ][ (int) $priority ][ $i ] );
        }
    }
    return true;
}
function has_filter( $tag, $cb = false ) {
    foreach ( $GLOBALS['fh_t']['hooks'][ $tag ] ?? [] as $priority => $rows ) {
        foreach ( $rows as $row ) {
            if ( false === $cb || $row[0] === $cb ) {
                return $priority;
            }
        }
    }
    return false;
}
function apply_filters( $tag, $value, ...$more ) {
    $table = $GLOBALS['fh_t']['hooks'][ $tag ] ?? [];
    ksort( $table );
    foreach ( $table as $rows ) {
        foreach ( $rows as $row ) {
            $args  = array_slice( array_merge( [ $value ], $more ), 0, max( 1, $row[1] ) );
            $value = call_user_func_array( $row[0], $args );
        }
    }
    return $value;
}
function do_action( $tag, ...$args ) {
    $table = $GLOBALS['fh_t']['hooks'][ $tag ] ?? [];
    ksort( $table );
    foreach ( $table as $rows ) {
        foreach ( $rows as $row ) {
            call_user_func_array( $row[0], array_slice( $args, 0, $row[1] ) );
        }
    }
}

/* ── options, as get_option() / update_option() treat their filters ── */
function get_option( $name, $default = false ) {
    $o = $GLOBALS['fh_t']['options'];
    if ( ! array_key_exists( $name, $o ) ) {
        return apply_filters( 'default_option_' . $name, $default, $name, func_num_args() > 1 );
    }
    return apply_filters( 'option_' . $name, $o[ $name ], $name );
}
function update_option( $name, $value, $autoload = null ) {
    $GLOBALS['fh_t']['autoload'][ $name ] = $autoload; // what the caller asked for (null = nothing)
    $old = get_option( $name );
    if ( $value === $old ) {
        return false;
    }
    $had                                  = array_key_exists( $name, $GLOBALS['fh_t']['options'] );
    $GLOBALS['fh_t']['options'][ $name ] = $value;
    do_action( $had ? 'update_option_' . $name : 'add_option_' . $name, $old, $value, $name );
    return true;
}
function delete_option( $name ) {
    unset( $GLOBALS['fh_t']['options'][ $name ] );
    do_action( 'delete_option_' . $name, $name );
    return true;
}
/** What is stored, with no filter in the way. */
function fh_t_stored( $name, $default = null ) {
    return array_key_exists( $name, $GLOBALS['fh_t']['options'] ) ? $GLOBALS['fh_t']['options'][ $name ] : $default;
}

/* ── small WordPress ── */
function wp_timezone() { return new DateTimeZone( 'America/Chicago' ); }
function current_time( $type ) {
    $now = $GLOBALS['fh_t']['now'] instanceof DateTimeInterface ? $GLOBALS['fh_t']['now'] : new DateTimeImmutable( 'now', wp_timezone() );
    return 'timestamp' === $type ? $now->getTimestamp() : $now->format( 'Y-m-d H:i:s' );
}
function sanitize_text_field( $v ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $v ) ) ); }
function sanitize_textarea_field( $v ) { return trim( strip_tags( (string) $v ) ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function wp_unslash( $v ) { return $v; }
function esc_attr( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function esc_html( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function esc_url( $v ) { return str_replace( '&', '&#038;', (string) $v ); }
function esc_js( $v ) { return addslashes( (string) $v ); }
function esc_html__( $v ) { return esc_html( $v ); }
function __( $v ) { return $v; }
function wp_strip_all_tags( $v ) { return trim( strip_tags( (string) $v ) ); }
function wp_kses_post( $v ) { return (string) $v; }
function checked( $a, $b = true, $echo = true ) { $h = (string) $a === (string) $b ? ' checked=\'checked\'' : ''; if ( $echo ) { echo $h; } return $h; }
function selected( $a, $b = true, $echo = true ) { $h = (string) $a === (string) $b ? ' selected=\'selected\'' : ''; if ( $echo ) { echo $h; } return $h; }
function disabled( $a, $b = true, $echo = true ) { $h = (string) $a === (string) $b ? ' disabled=\'disabled\'' : ''; if ( $echo ) { echo $h; } return $h; }
function wp_nonce_field( $action = '', $name = '_wpnonce', $referer = true, $echo = true ) { $h = '<input type="hidden" name="' . $name . '" value="ok">'; if ( $echo ) { echo $h; } return $h; }
function wp_create_nonce( $action = '' ) { return 'nonce-' . $action; }
function wp_verify_nonce( $nonce, $action = '' ) { return 'ok' === $nonce || 'nonce-' . $action === $nonce; }
function check_admin_referer() { return true; }
function current_user_can( $cap ) { return (bool) $GLOBALS['fh_t']['can']; }
function is_admin() { return true; }
function admin_url( $path = '' ) { return 'https://shop.test/wp-admin/' . $path; }
function add_query_arg( $key, $value, $url ) { return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . $key . '=' . $value; }
function wp_mail( $to, $subject, $body ) { $GLOBALS['fh_t']['mail'][] = [ 'to' => $to, 'subject' => $subject, 'body' => $body ]; return true; }
function date_i18n( $format, $ts = false ) { return gmdate( $format, false === $ts ? time() : $ts ); }
function get_bloginfo( $what = 'name' ) { return 'Test Reef Shop'; }
function wp_specialchars_decode( $v ) { return htmlspecialchars_decode( (string) $v, ENT_QUOTES ); }
function is_wp_error( $v ) { return $v instanceof WP_Error; }
class WP_Error {
    private $code; private $message;
    public function __construct( $code = '', $message = '' ) { $this->code = $code; $this->message = $message; }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
}
class FH_T_Json_Sent extends Exception { public $ok; public $data; public function __construct( $ok, $data ) { parent::__construct( 'json' ); $this->ok = $ok; $this->data = $data; } }
function wp_send_json_success( $data = null ) { throw new FH_T_Json_Sent( true, $data ); }
function wp_send_json_error( $data = null ) { throw new FH_T_Json_Sent( false, $data ); }
function has_term( $terms, $tax, $post_id ) {
    return (bool) array_intersect( (array) $terms, $GLOBALS['fh_t']['terms'][ (int) $post_id ] ?? [] );
}
function get_the_terms( $post_id, $tax ) {
    $out = [];
    foreach ( $GLOBALS['fh_t']['terms'][ (int) $post_id ] ?? [] as $slug ) {
        $out[] = (object) [ 'slug' => $slug ];
    }
    return $out;
}
function wp_get_post_parent_id( $id ) { return (int) ( $GLOBALS['fh_t']['parents'][ (int) $id ] ?? 0 ); }

/* ── WooCommerce ── */
function wc_add_notice( $message, $type = 'success' ) { $GLOBALS['fh_t']['notices'][] = [ $type, $message ]; }
function wc_has_notice( $message, $type = 'success' ) { return in_array( [ $type, $message ], $GLOBALS['fh_t']['notices'], true ); }
function wc_price( $amount ) { return '$' . number_format( (float) $amount, 2 ); }
function wc_get_order( $id ) { return is_object( $id ) ? $id : ( $GLOBALS['fh_t']['orders'][ (int) $id ] ?? false ); }
function wc_get_orders( $args ) {
    $out      = [];
    $statuses = array_map( function ( $s ) { return 0 === strpos( $s, 'wc-' ) ? substr( $s, 3 ) : $s; }, (array) ( $args['status'] ?? [] ) );
    foreach ( $GLOBALS['fh_t']['orders'] as $o ) {
        if ( $statuses && ! in_array( $o->get_status(), $statuses, true ) ) {
            continue;
        }
        if ( isset( $args['date_completed'] ) && preg_match( '/^>=?(\d+)$/', (string) $args['date_completed'], $m ) ) {
            if ( (int) $o->completed_at < (int) $m[1] ) {
                continue;
            }
        }
        $out[] = $o;
    }
    usort( $out, function ( $a, $b ) { return $a->get_id() <=> $b->get_id(); } );
    return $out;
}
function woocommerce_form_field( $key, $args, $value = null ) {
    echo '<p class="form-row ' . esc_attr( implode( ' ', (array) ( $args['class'] ?? [] ) ) ) . '" id="' . esc_attr( $key ) . '_field">';
    echo '<label for="' . esc_attr( $key ) . '">' . esc_html( $args['label'] ?? '' ) . '</label>';
    echo '<select name="' . esc_attr( $key ) . '" id="' . esc_attr( $key ) . '">';
    foreach ( (array) ( $args['options'] ?? [] ) as $v => $label ) {
        echo '<option value="' . esc_attr( $v ) . '"' . ( (string) $v === (string) $value ? ' selected' : '' ) . '>' . esc_html( $label ) . '</option>';
    }
    echo '</select></p>';
}

class WC_Product {
    public $id; public $name; public $parent = 0;
    public function __construct( $id = 0, $name = '' ) { $this->id = $id; $this->name = $name; }
    public function get_id() { return $this->id; }
    public function get_name() { return $this->name; }
    public function get_parent_id() { return $this->parent; }
}
class WC_Shipping_Rate {
    public $id; public $label; public $cost; public $method_id; public $tax_status;
    public function __construct( $id = '', $label = '', $cost = 0, $taxes = [], $method_id = '', $instance_id = 0, $tax_status = 'taxable' ) {
        $this->id = $id; $this->label = $label; $this->cost = $cost; $this->method_id = $method_id; $this->tax_status = $tax_status;
    }
    public function get_id() { return $this->id; }
    public function get_label() { return $this->label; }
    public function get_cost() { return $this->cost; }
    public function get_method_id() { return $this->method_id; }
}
class FH_T_Ship_Line {
    public $method_id; public $title; public $total;
    public function __construct( $method_id, $title = '', $total = 0 ) { $this->method_id = $method_id; $this->title = $title; $this->total = $total; }
    public function get_method_id() { return $this->method_id; }
    public function get_method_title() { return $this->title; }
    public function get_total() { return $this->total; }
}
class FH_T_Item {
    public $id; public $name; public $qty; public $product_id; public $meta = [];
    public function __construct( $id, $name, $qty, $product_id ) { $this->id = $id; $this->name = $name; $this->qty = $qty; $this->product_id = $product_id; }
    public function get_id() { return $this->id; }
    public function get_name() { return $this->name; }
    public function get_quantity() { return $this->qty; }
    public function get_product_id() { return $this->product_id; }
    public function get_variation_id() { return 0; }
    public function get_product() { return new WC_Product( $this->product_id, $this->name ); }
    public function get_meta( $key, $single = true ) { return $this->meta[ $key ] ?? ''; }
    public function get_meta_data() { return []; }
}
class WC_Order {
    public $id; public $status = 'pending'; public $meta = []; public $notes = []; public $saves = 0;
    public $ship_lines = []; public $items = []; public $created_via = 'checkout'; public $completed_at = 0;
    public $billing = [ 'first' => 'Robin', 'last' => 'Vale', 'email' => 'robin@example.test', 'phone' => '555-0100' ];
    public $customer_note = ''; public $shipping_total = 0;
    /** the account the order belongs to (0 = placed without logging in) and what is owed on it */
    public $customer_id = 0; public $total = 25.00;
    /** for each note in $notes: true when it went to the customer, false when only staff can read it */
    public $note_to_customer = [];
    /** 'auto' = paid once Processing / Completed (as WooCommerce sets it); null = not paid (cash on delivery); or a timestamp */
    public $date_paid = 'auto';
    public function __construct( $id = 0, $status = 'pending', array $meta = [] ) {
        $this->id = $id; $this->status = $status; $this->meta = $meta;
        if ( $id ) { $GLOBALS['fh_t']['orders'][ $id ] = $this; }
    }
    public function get_id() { return $this->id; }
    public function get_order_number() { return (string) $this->id; }
    public function get_status() { return $this->status; }
    public function has_status( $s ) { return in_array( $this->status, (array) $s, true ); }
    public function set_status( $s, $note = '' ) { $this->status = $s; if ( '' !== $note ) { $this->notes[] = $note; $this->note_to_customer[] = false; } }
    public function update_status( $s, $note = '' ) { $this->set_status( $s, $note ); $this->save(); return true; }
    public function get_meta( $key, $single = true ) { return $this->meta[ $key ] ?? ''; }
    public function meta_exists( $key ) { return array_key_exists( $key, $this->meta ); }
    public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
    public function delete_meta_data( $key ) { unset( $this->meta[ $key ] ); }
    public function save_meta_data() { $this->saves++; }
    public function save() { $this->saves++; return $this->id; }
    public function add_order_note( $note, $is_customer_note = 0 ) { $this->notes[] = $note; $this->note_to_customer[] = (bool) $is_customer_note; }
    public function get_customer_id() { return (int) $this->customer_id; }
    public function get_user_id() { return (int) $this->customer_id; }
    public function get_total() { return $this->total; }
    /** As WooCommerce: an order still waits for its payment while Pending payment or Failed with something owed. */
    public function needs_payment() { return in_array( $this->status, [ 'pending', 'failed' ], true ) && $this->total > 0; }
    public function get_shipping_methods() { return $this->ship_lines; }
    public function get_items( $type = 'line_item' ) { return 'line_item' === $type || [ 'line_item' ] === $type ? $this->items : []; }
    public function get_qty_refunded_for_item( $id ) { return 0; }
    public function get_created_via() { return $this->created_via; }
    public function get_billing_first_name() { return $this->billing['first']; }
    public function get_billing_last_name() { return $this->billing['last']; }
    public function get_formatted_billing_full_name() { return trim( $this->billing['first'] . ' ' . $this->billing['last'] ); }
    public function get_billing_email() { return $this->billing['email']; }
    public function get_billing_phone() { return $this->billing['phone']; }
    public function get_customer_note() { return $this->customer_note; }
    public function get_formatted_order_total() { return '$0.00'; }
    public function get_shipping_total() { return $this->shipping_total; }
    public function get_edit_order_url() { return admin_url( 'post.php?post=' . $this->id . '&action=edit' ); }
    public function get_date_completed() { return $this->completed_at ? new DateTimeImmutable( '@' . $this->completed_at ) : null; }
    public function get_date_paid() {
        if ( 'auto' === $this->date_paid ) {
            return in_array( $this->status, [ 'processing', 'completed' ], true ) ? new DateTimeImmutable( '@1764590400' ) : null;
        }
        return $this->date_paid ? new DateTimeImmutable( '@' . (int) $this->date_paid ) : null;
    }
}
/** WooCommerce's order-screen messages (shown at the top on the next load). */
class WC_Admin_Meta_Boxes {
    public static $errors = [];
    public static function add_error( $text ) { self::$errors[] = $text; }
}
class FH_T_Session {
    public $data = [];
    public function get( $key, $default = null ) { return $this->data[ $key ] ?? $default; }
    public function set( $key, $value ) { $this->data[ $key ] = $value; }
}
class FH_T_Cart {
    public $items = []; public $needs_shipping = true; public $packages = [];
    public function get_cart() { return $this->items; }
    public function needs_shipping() { return $this->needs_shipping; }
    public function get_shipping_packages() { return apply_filters( 'woocommerce_cart_shipping_packages', $this->packages ); }
}
class FH_T_Shipping {
    public $packages = [];
    public function get_packages() { return $this->packages; }
}
class FH_T_Customer {
    public $email = '';
    public function get_billing_email() { return $this->email; }
}
class FH_T_WC {
    public $cart; public $session; public $customer; public $shipping;
    public function __construct() { $this->cart = new FH_T_Cart(); $this->session = new FH_T_Session(); $this->customer = new FH_T_Customer(); $this->shipping = new FH_T_Shipping(); }
    public function shipping() { return $this->shipping; }
    public function is_rest_api_request() { return (bool) $GLOBALS['fh_t']['rest']; }
}
function WC() {
    if ( ! $GLOBALS['fh_t']['wc'] instanceof FH_T_WC ) {
        $GLOBALS['fh_t']['wc'] = new FH_T_WC();
    }
    return $GLOBALS['fh_t']['wc'];
}
// Who is logged in: $GLOBALS['fh_t']['user'] (set it after fh_t_world()); 0 or unset = a visitor who is not logged in.
function get_current_user_id() { return (int) ( $GLOBALS['fh_t']['user'] ?? 0 ); }
function is_user_logged_in() { return get_current_user_id() > 0; }
class FH_T_Checkout {
    public $values = [];
    public function get_value( $key ) { return $this->values[ $key ] ?? null; }
}
class FH_T_Errors {
    public $errors = [];
    public function add( $code, $message ) { $this->errors[ $code ][] = $message; }
}

/* ── the theme and ShipTracker, as far as Batch asks them (the contract) ── */
function fishotel_is_ea_fulfilled_product( $product_id, $variation_id = 0 ) {
    return in_array( (int) $product_id, $GLOBALS['fh_t']['ea'], true );
}
class FisHotel_Checkout_Reuse {
    public static $asked = [];
    public static function host_order_for_cart( $destination = null ) {
        self::$asked[] = $destination;
        return $GLOBALS['fh_t']['host'];
    }
}
class FST_Shipment {
    public static function get_by_order( $order_id ) { return $GLOBALS['fh_t']['shipments'][ (int) $order_id ] ?? []; }
}

/* ── the test's own tools ── */
$GLOBALS['fh_passes']   = 0;
$GLOBALS['fh_failures'] = 0;
function check( $label, $cond, $detail = '' ) {
    $detail = is_scalar( $detail ) || null === $detail ? (string) $detail : json_encode( $detail );
    if ( $cond ) {
        $GLOBALS['fh_passes']++;
        echo "  ok   - {$label}\n";
    } else {
        $GLOBALS['fh_failures']++;
        echo "  FAIL - {$label}" . ( '' !== (string) $detail ? ' [' . ( is_scalar( $detail ) ? $detail : json_encode( $detail ) ) . ']' : '' ) . "\n";
    }
}
function same( $label, $want, $got ) {
    check( $label, $want === $got, 'want ' . json_encode( $want ) . ' got ' . json_encode( $got ) );
}
function section( $title ) { echo "\n{$title}\n"; }
function finish() {
    echo "\n" . $GLOBALS['fh_passes'] . ' passed, ' . $GLOBALS['fh_failures'] . " failed\n";
    exit( $GLOBALS['fh_failures'] > 0 ? 1 : 0 );
}
/**
 * A checkout to test against: Tuesday, December 1, 2026, 9 am in the shop's
 * zone; delivery days Tuesday to Thursday with two days of notice; pickup
 * switched on with the theme ready; one fish in the cart; a shopper in
 * Minnesota with one paid shipping rate.
 */
function fh_t_world( array $o = [] ) {
    fh_t_reset();
    $now = new DateTimeImmutable( $o['now'] ?? '2026-12-01 09:00:00', wp_timezone() );
    $GLOBALS['fh_t']['now']     = $now;
    $GLOBALS['fh_t']['options'] = ( $o['options'] ?? [] ) + [
        'fishotel_shipping_days'        => [ 'Tuesday', 'Wednesday', 'Thursday' ],
        'fishotel_shipping_min_advance' => 2,
        'fishotel_shipping_max_ahead'   => 30,
        'fishotel_shipping_max_per_day' => 6,
        'fishotel_pickup_enabled'       => '1',
        'fishotel_pickup_town'          => 'Maple Hollow, MN',
        'fishotel_pickup_address'       => "12 Example Lane\nMaple Hollow, MN 55000",
        'fishotel_pickup_hours'         => '10 AM to 4 PM',
        'fishotel_pickup_notes'         => 'Ring the side bell.',
        'fishotel_holidays'             => [ 'enabled' => '0' ],
        'admin_email'                   => 'owner@example.test',
    ];
    foreach ( $o['unset'] ?? [] as $name ) {
        unset( $GLOBALS['fh_t']['options'][ $name ] );
    }
    FisHotel_Delivery_Rules::set_clock( function () use ( $now ) { return $now; } );
    FisHotel_Pickup::set_theme_ready( $o['theme_ready'] ?? true );
    $GLOBALS['fh_t']['terms'] = [ 10 => [ 'quarantined-fish' ], 20 => [ 'dry-goods' ], 30 => [ 'medications' ] ];
    $GLOBALS['fh_t']['ea']    = [ 30 ];
    $cart = [];
    foreach ( $o['cart'] ?? [ 10 ] as $pid ) {
        $cart[ 'k' . $pid ] = [ 'product_id' => $pid, 'variation_id' => 0, 'quantity' => 1, 'data' => new WC_Product( $pid, 10 === $pid ? 'Test Clownfish' : ( 30 === $pid ? 'Test Remedy' : 'Test Fish Food' ) ) ];
    }
    WC()->cart->items = $cart;
    $rates = [ 'flat_rate:1' => new WC_Shipping_Rate( 'flat_rate:1', 'UPS Next Day Air', 59.99, [], 'flat_rate', 1 ) ];
    foreach ( $o['zone_rates'] ?? [] as $id => $method ) {
        $rates[ $id ] = new WC_Shipping_Rate( $id, 'Local pickup', 0, [], $method, 3 );
    }
    $package = [
        'contents'    => $cart,
        'destination' => [ 'country' => $o['country'] ?? 'US', 'state' => $o['state'] ?? 'MN', 'postcode' => '55000', 'city' => 'Maple Hollow' ],
        'rates'       => $rates,
    ];
    WC()->cart->packages     = [ $package ];
    WC()->shipping->packages = [ $package ];
    WC()->session->set( 'chosen_shipping_methods', [ $o['chosen'] ?? 'flat_rate:1' ] );
    return $package;
}

/** Load plugin files (the classes a test needs), in the plugin's own order. */
function fh_t_load( array $files ) {
    foreach ( $files as $f ) {
        require_once dirname( __DIR__, 2 ) . '/includes/' . $f;
    }
}
