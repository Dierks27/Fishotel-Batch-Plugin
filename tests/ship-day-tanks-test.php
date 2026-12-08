<?php
/**
 * Ship Day pick list: the tank next to each fish (10.40.2).
 *
 * When a paid fish is reserved in its tank, the FisHotel Tools plugin (its
 * Systems section) knows which tank it comes out of:
 * fishotel_cleanroom_line_tanks( $items ) answers for many order lines at
 * once. The printed pick list — the page printed from Ship Day and the
 * "Print the day's paperwork" PDF — prints it beside each fish:
 * "Tank 121", "Tank 121 (2) · Tank 204 (1)", the building only when the shop
 * has more than one, and "Tank not known" in plain grey for a fish with no
 * known tank — never for goods that are not fish. The rows keep their order.
 * Without the function (Tools older or switched off), or when it answers
 * null or throws: no tank text, no error, the list exactly as before.
 *
 * Invented orders, fish and tanks. Plain PHP, no WordPress.
 *
 *   php tests/ship-day-tanks-test.php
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
$GLOBALS['fh_orders'] = [];
$GLOBALS['fh_terms']  = [];
$GLOBALS['fh_loads'] = 0;
function wc_get_order( $id ) {
    $GLOBALS['fh_loads']++;
    return $GLOBALS['fh_orders'][ (int) $id ] ?? false;
}
function wc_get_product( $id ) {
    return false;
}
function get_the_terms( $pid, $tax ) {
    $slugs = $GLOBALS['fh_terms'][ (int) $pid ] ?? null;
    return null === $slugs ? false : array_map( function ( $s ) { return (object) [ 'slug' => $s ]; }, $slugs );
}
function wc_get_orders( $args ) {
    $out = [];
    foreach ( $GLOBALS['fh_orders'] as $o ) {
        if ( in_array( $o->status, (array) $args['status'], true ) ) {
            $out[] = $o;
        }
    }
    usort( $out, function ( $a, $b ) { return $a->id <=> $b->id; } );
    return $out;
}

require_once dirname( __DIR__ ) . '/includes/class-ship-day.php';
require_once dirname( __DIR__ ) . '/includes/class-ship-day-paperwork.php';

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

/* ─── the day: invented orders for one delivery date ─── */
$GLOBALS['fh_terms'] = [ 10 => [ 'quarantined-fish' ], 20 => [ 'stickers' ], 30 => [ 'medications' ] ];
$fish    = new FH_T_Product( 10 );
$sticker = new FH_T_Product( 20 );
$med     = new FH_T_Product( 30 );
$day     = [ '_fishotel_shipping_date' => '2026-12-09' ];
$inv     = [ '_fh_invoice_fish' => '1', '_fh_invoice_product_id' => '77', '_fh_invoice_title' => 'Invoice for Robin (12/1/26)' ];
$GLOBALS['fh_orders'] = [
    // A normal shop order: one fish, and a bottle of medicine.
    501 => new FH_T_Order( 501, 'processing', $day, [ 1 => new FH_T_Item( 1, 'Sample Tang - Medium', 2, $fish ), 2 => new FH_T_Item( 2, 'Sample Medicine', 1, $med ) ] ),
    // A paid invoice: its fish are lines with no product; one spread over two tanks, one with no reservation.
    502 => new FH_T_Order( 502, 'processing', $day, [
        3 => new FH_T_Item( 3, 'Sample Wrasse', 1, null, $inv ),
        4 => new FH_T_Item( 4, 'Sample Goby', 3, null, $inv ),
        5 => new FH_T_Item( 5, 'Sample Blenny', 1, null, $inv ),
    ] ),
    // A free sticker on its own: goods, never "Tank not known".
    503 => new FH_T_Order( 503, 'processing', $day, [ 6 => new FH_T_Item( 6, 'FisHotel Sticker', 1, $sticker ) ] ),
    // A combined box: its fish are on the order inside it.
    504 => new FH_T_Order( 504, 'fulfillment', $day + [ '_fishotel_is_fulfillment' => '1', '_fishotel_fulfillment_sources' => '601' ], [] ),
    601 => new FH_T_Order( 601, 'processing', [ '_fishotel_fulfilled_by_order' => '504' ], [ 7 => new FH_T_Item( 7, 'Sample Angel', 1, $fish ) ] ),
];
$names_of = function ( $html ) {
    preg_match_all( '/<td class="fh-sd-col-qty">\d+<\/td><td>([^<]+)/', $html, $m );
    return array_map( 'trim', $m[1] );
};
/** The fish names of one block of the pick list (10.41: the list is in tank order — see ship-day-pick-by-tank-test.php). */
$block_of = function ( $pick, $head ) {
    $at = strpos( $pick, '<tr class="fh-sd-group"><td colspan="5"><strong>' . $head . '</strong>' );
    if ( false === $at ) {
        return null;
    }
    $rest = substr( $pick, $at + 10 );
    $end  = strpos( $rest, '<tr class="fh-sd-group">' );
    $part = false === $end ? $rest : substr( $rest, 0, $end );
    preg_match_all( '/<td class="fh-sd-col-qty">(\d+)<\/td><td>([^<]+)/', $part, $m );
    return array_map( function ( $q, $n ) { return $q . ' ' . trim( $n ); }, $m[1], $m[2] );
};
$pick_of = function ( $html ) {
    $pick = substr( $html, (int) strpos( $html, 'fh-sd-page--pick' ) );
    return substr( $pick, 0, (int) strpos( $pick, '</section>' ) );
};

section( 'Without the FisHotel Tools answer: the list exactly as before' );
$before      = FisHotel_Ship_Day::render( '2026-12-09', true );
$before_html = is_array( $before ) ? $before['html'] : '';
check( 'the day renders', is_array( $before ) && 4 === $before['orders'] );
check( 'no tank text anywhere', false === strpos( $before_html, 'fh-sd-tank' ) && false === strpos( $before_html, 'Tank ' ) );
$before_rows = FisHotel_Ship_Day::rows_for_order( $GLOBALS['fh_orders'][502] );
check( 'rows carry no tank', [] === array_filter( $before_rows, function ( $r ) { return array_key_exists( 'tank', $r ); } ) );
$before_pages = FisHotel_Ship_Day::print_pages( '2026-12-09', array_map( function ( $o ) { return FisHotel_Ship_Day::build_destination( $o, '2026-12-09' ); }, [ $GLOBALS['fh_orders'][501] ] ), [ 'orders' => 1, 'fish' => 2, 'dry' => 1 ] );

$GLOBALS['fh_loads'] = 0;
FisHotel_Ship_Day::tanks_begin( array_values( $GLOBALS['fh_orders'] ) );
FisHotel_Ship_Day::tanks_end();
check( 'FisHotel Tools missing: nothing is gathered for it (not one order inside a combined box is loaded)', 0 === $GLOBALS['fh_loads'], (string) $GLOBALS['fh_loads'] );

section( 'The words beside a fish (pure)' );
check( 'tank_parts() is there', method_exists( 'FisHotel_Ship_Day', 'tank_parts' ) );
if ( method_exists( 'FisHotel_Ship_Day', 'tank_parts' ) ) {
    $t121 = [ 'building' => 'Building 1', 'building_id' => 1, 'tank' => 121, 'qty' => 2 ];
    $t204 = [ 'building' => 'Building 2', 'building_id' => 2, 'tank' => 204, 'qty' => 1 ];
    $texts = function ( $parts ) {
        return array_map( function ( $p ) { return [ $p['text'], $p['known'] ]; }, $parts );
    };
    check( 'Tools did not answer for the line: nothing', [] === FisHotel_Ship_Day::tank_parts( null, 2, 1 ) );
    check( 'one tank holds all of them: "Tank 121"', [ [ 'Tank 121', true ] ] === $texts( FisHotel_Ship_Day::tank_parts( [ 'tanks' => [ $t121 ] ], 2, 1 ) ) );
    check( 'spread over two tanks: "Tank 121 (2)", "Tank 204 (1)"', [ [ 'Tank 121 (2)', true ], [ 'Tank 204 (1)', true ] ] === $texts( FisHotel_Ship_Day::tank_parts( [ 'tanks' => [ $t121, $t204 ] ], 3, 1 ) ) );
    check( 'more than one building: the building\'s name too', [ [ 'Building 1, Tank 121 (2)', true ], [ 'Building 2, Tank 204 (1)', true ] ] === $texts( FisHotel_Ship_Day::tank_parts( [ 'tanks' => [ $t121, $t204 ] ], 3, 2 ) ) );
    check( 'no reservation (or its group is gone): "Tank not known"', [ [ 'Tank not known', false ] ] === $texts( FisHotel_Ship_Day::tank_parts( [ 'tanks' => [] ], 1, 2 ) ) );
    check( 'some known, some not: each said', [ [ 'Tank 121 (2)', true ], [ 'Tank not known (1)', false ] ] === $texts( FisHotel_Ship_Day::tank_parts( [ 'tanks' => [ $t121 ] ], 3, 1 ) ) );
    check( 'more reserved than still to ship (a refund): only as many as ship', [ [ 'Tank 121', true ] ] === $texts( FisHotel_Ship_Day::tank_parts( [ 'tanks' => [ $t121, $t204 ] ], 1, 1 ) ) );
    check( 'a malformed answer: nothing, no error', [] === FisHotel_Ship_Day::tank_parts( 'x', 1, 1 ) && [ [ 'Tank not known', false ] ] === $texts( FisHotel_Ship_Day::tank_parts( [ 'tanks' => [ 'junk', [ 'tank' => 0, 'qty' => 2 ] ] ], 1, 1 ) ) );
    check( 'an older answer with no reservation order: only as many as still ship, tank by tank', [ [ 'Tank 121 (2)', true ], [ 'Tank 204 (1)', true ] ] === $texts( FisHotel_Ship_Day::tank_parts( [ 'tanks' => [ $t121, [ 'building' => 'Building 2', 'building_id' => 2, 'tank' => 204, 'qty' => 2 ] ] ], 3, 1 ) ) );
    // The reservation's own order decides which fish still ship after a refund — the order Pull today uses.
    $r204 = [ 'building' => 'Building 2', 'building_id' => 2, 'tank' => 204, 'qty' => 2 ];
    $r121 = [ 'building' => 'Building 1', 'building_id' => 1, 'tank' => 121, 'qty' => 1 ];
    $line = [ 'tanks' => [ $r121, $r204 ], 'held' => [ $r204, $r121 ] ];
    check( 'reserved 2 in tank 204 then 1 in tank 121, 1 refunded: "Tank 204", as Pull today says — never tank 121', [ [ 'Tank 204', true ] ] === $texts( FisHotel_Ship_Day::tank_parts( $line, 2, 1 ) ), json_encode( FisHotel_Ship_Day::tank_parts( $line, 2, 1 ) ) );
    check( '… nothing refunded: both, tank by tank', [ [ 'Tank 121 (1)', true ], [ 'Tank 204 (2)', true ] ] === $texts( FisHotel_Ship_Day::tank_parts( $line, 3, 1 ) ) );
    check( '… 2 refunded: "Tank 204"', [ [ 'Tank 204', true ] ] === $texts( FisHotel_Ship_Day::tank_parts( $line, 1, 1 ) ) );
    $gone = [ 'tanks' => [ $r121 ], 'held' => [ [ 'building' => '', 'building_id' => 0, 'tank' => 0, 'qty' => 2 ], $r121 ] ];
    check( 'a group that is gone, first in the reservation: its fish are "Tank not known", as on Pull today', [ [ 'Tank not known', false ] ] === $texts( FisHotel_Ship_Day::tank_parts( $gone, 2, 1 ) ) );
    check( '… and the next fish from its own tank', [ [ 'Tank 121 (1)', true ], [ 'Tank not known (2)', false ] ] === $texts( FisHotel_Ship_Day::tank_parts( $gone, 3, 1 ) ) );
    $one = FisHotel_Ship_Day::tank_parts( [ 'tanks' => [ $t121 ] ], 2, 2 )[0];
    check( 'the building and the tank as two parts of the answer (the tank line prints them together, "Building 1, Tank 121", as one piece)', 'Building 1,' === ( $one['lead'] ?? null ) && 'Tank 121' === ( $one['what'] ?? null ), json_encode( $one ) );
    check( 'a building name is printed as text', '<b>, Tank 5' === FisHotel_Ship_Day::tank_parts( [ 'tanks' => [ [ 'building' => '<b>', 'tank' => 5, 'qty' => 1 ] ] ], 1, 2 )[0]['text'] );
}

section( 'With the FisHotel Tools answer' );
$GLOBALS['fh_tank_calls']  = [];
$GLOBALS['fh_tank_mode']   = 'on';
$GLOBALS['fh_tank_build']  = 1;
$GLOBALS['fh_tank_answer'] = [
    1 => [ [ 'building' => 'Building 1', 'building_id' => 1, 'tank' => 121, 'qty' => 2 ] ],
    3 => [ [ 'building' => 'Building 1', 'building_id' => 1, 'tank' => 123, 'qty' => 1 ] ],
    4 => [ [ 'building' => 'Building 1', 'building_id' => 1, 'tank' => 121, 'qty' => 2 ], [ 'building' => 'Building 2', 'building_id' => 2, 'tank' => 204, 'qty' => 1 ] ],
    7 => [ [ 'building' => 'Building 2', 'building_id' => 2, 'tank' => 211, 'qty' => 1 ] ],
];
if ( ! function_exists( 'fishotel_cleanroom_line_tanks' ) ) { // Defined from here on only (a plain function would exist from the start).
/** FisHotel Tools' contract, as a stand-in: item id → its tanks; every call recorded. */
function fishotel_cleanroom_line_tanks( $items ) {
    $ids = [];
    foreach ( (array) $items as $item ) {
        $ids[] = is_object( $item ) ? (int) $item->get_id() : (int) $item;
    }
    $GLOBALS['fh_tank_calls'][] = $ids;
    if ( 'throw' === $GLOBALS['fh_tank_mode'] ) {
        throw new RuntimeException( 'tools broke' );
    }
    if ( 'null' === $GLOBALS['fh_tank_mode'] ) {
        return null;
    }
    $lines = [];
    foreach ( $ids as $id ) {
        $tanks        = $GLOBALS['fh_tank_answer'][ $id ] ?? [];
        $lines[ $id ] = [ 'tanks' => $tanks, 'fish' => array_sum( array_column( $tanks, 'qty' ) ) ];
    }
    return [ 'buildings' => $GLOBALS['fh_tank_build'], 'lines' => $lines ];
}
}

$on   = FisHotel_Ship_Day::render( '2026-12-09', true );
$html = is_array( $on ) ? $on['html'] : '';
$pick = $pick_of( $html );
check( 'one call for the whole day, every fish line of every box (the combined box\'s inside order too), dry goods not asked', 1 === count( $GLOBALS['fh_tank_calls'] ) && [ 1, 3, 4, 5, 7 ] === ( function ( $ids ) { sort( $ids ); return $ids; } )( $GLOBALS['fh_tank_calls'][0] ?? [] ), json_encode( $GLOBALS['fh_tank_calls'] ) );
check( 'a shop order\'s fish: under its tank\'s heading "Tank 121" (10.41: the list is in tank order)', [ '2 Sample Goby', '2 Sample Tang - Medium' ] === $block_of( $pick, 'Tank 121' ) && false !== strpos( $pick, '<strong>Tank 121</strong> &middot; 4 fish' ), $pick );
check( 'a paid invoice\'s fish: under its tank', [ '1 Sample Wrasse' ] === $block_of( $pick, 'Tank 123' ) );
check( 'a line spread over two tanks: under each tank with how many, each naming the rest of the line', [ '1 Sample Goby' ] === $block_of( $pick, 'Tank 204' ) && false !== strpos( $pick, '<span class="fh-sd-rest">Rest of this line: Tank 204 (1)</span>' ) && false !== strpos( $pick, '<span class="fh-sd-rest">Rest of this line: Tank 121 (2)</span>' ), $pick );
check( '… no dot between two spaces anywhere', false === strpos( $pick, ' &middot; <span class="fh-sd-tank' ) );
$fh_css = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-admin.php' );
check( 'the page\'s style keeps each tank whole (building and tank together) and lets the line break only between tanks (phone width)', 1 === preg_match( '/\.fh-sd-tank \{[^}]*\}/', $fh_css, $fh_rule ) && false !== strpos( $fh_rule[0], 'white-space:nowrap' ) && false === strpos( $fh_rule[0], 'margin-left' ) && false === strpos( $fh_css, '.fh-sd-tank > span' ), $fh_rule[0] ?? '' );
check( '… the tank is said once, in its heading: no tank line under the fish', 0 === substr_count( $pick, 'class="fh-sd-tank' ), (string) substr_count( $pick, 'class="fh-sd-tank' ) );
check( 'a fish with no reservation: in the "Tank not known" block', [ '1 Sample Blenny' ] === $block_of( $pick, 'Tank not known' ) );
check( 'the combined box\'s fish: under its tank', [ '1 Sample Angel' ] === $block_of( $pick, 'Tank 211' ) );
$GLOBALS['fh_tank_calls'] = [];
check( 'once the pick list is built, the rows other screens read carry no tank (the Today page, the pickup list)', [] === array_filter( FisHotel_Ship_Day::rows_for_order( $GLOBALS['fh_orders'][502] ), function ( $r ) { return array_key_exists( 'tank', $r ); } ) );
check( 'goods that are not fish (a sticker, a medicine): in the dry goods, last, never a tank, never "Tank not known"', [ '1 Sample Medicine', '1 FisHotel Sticker' ] === $block_of( $pick, 'Dry goods and other lines' ) && false !== strpos( $pick, 'FisHotel Sticker <span class="fh-sd-tag">(dry goods)</span>' ) && false === strpos( $pick, 'FisHotel Sticker <span class="fh-sd-tank' ) && false !== strpos( $pick, 'Sample Medicine <span class="fh-sd-tag">(dry goods)</span></td>' ), (string) substr_count( $pick, 'class="fh-sd-tank' ) );
check( 'one building only: no building name', false === strpos( $pick, 'Building' ) );
check( 'the same rows, in tank order (a line over two tanks once under each)', [ 'Sample Goby', 'Sample Tang - Medium', 'Sample Wrasse', 'Sample Goby', 'Sample Angel', 'Sample Blenny', 'Sample Medicine', 'FisHotel Sticker' ] === $names_of( $html ), json_encode( [ $names_of( $before_html ), $names_of( $html ) ] ) );
check( 'the legend says what Tank means', false !== strpos( $pick, 'Tank: the tank the fish is reserved in' ) && false === strpos( $pick_of( $before_html ), 'Tank: the tank' ) );
check( '… and where to fix "Tank not known": the tanks page as FisHotel Tools 0.46.30 names it (Systems), its To do tab, the list of fish that ship today, "It is in a tank already"', false !== strpos( $pick, 'FisHotel Tools, Systems' ) && false !== strpos( $pick, 'open Systems, To do tab, the list of fish that ship today' ) && false !== strpos( $pick, 'It is in a tank already' ) );
check( '… and never names a tanks page called Clean Room (with FisHotel Tools 0.46.30 that page is Systems)', false === strpos( $pick, 'Clean Room' ) && false === strpos( FisHotel_Ship_Day::TANK_LEGEND, 'Clean Room' ) );
$after_pick = substr( $html, strpos( $html, 'fh-sd-page--pick' ) + strlen( $pick ) );
check( 'the packing slip (it goes in the customer\'s box) and the weather page never show a tank', false === strpos( $after_pick, 'Tank ' ) && false === strpos( $after_pick, 'fh-sd-tank' ) );
check( 'fish and order counts unchanged', $on['fish'] === $before['fish'] && $on['orders'] === $before['orders'] );
check( 'the on-screen summary above the list is unchanged', substr( $html, 0, (int) strpos( $html, 'fh-sd-print' ) ) === substr( $before_html, 0, (int) strpos( $before_html, 'fh-sd-print' ) ) );

$GLOBALS['fh_tank_build'] = 2;
$GLOBALS['fh_tank_calls'] = [];
$two  = $pick_of( FisHotel_Ship_Day::render( '2026-12-09', false )['html'] );
check( 'two buildings: the building\'s name before the tank in each heading and in the rest of a line', false !== strpos( $two, '<strong>Building 1, Tank 121</strong> &middot; 4 fish' ) && false !== strpos( $two, '<strong>Building 2, Tank 211</strong> &middot; 1 fish' ) && false !== strpos( $two, 'Rest of this line: Building 2, Tank 204 (1)' ) && false === strpos( $two, '<span>Building' ), $two );
$GLOBALS['fh_tank_build'] = 1;

section( 'The paperwork PDF\'s pick list: the same words, cell for cell' );
$GLOBALS['fh_tank_calls'] = [];
$plan  = FisHotel_Ship_Day_Paperwork::plan( '2026-12-09' );
$runs  = [];
foreach ( (array) ( $plan['pages']['pick']['rows'] ?? [] ) as $row ) {
    if ( isset( $row['head'] ) ) {
        continue; // a tank's heading (10.41)
    }
    $runs[ $row['fish'][0]['t'] ] = array_values( array_filter( $row['fish'], function ( $r ) { return isset( $r['t'] ) && ( false !== strpos( $r['t'], 'Tank' ) || false !== strpos( $r['t'], 'Building' ) || '·' === $r['t'] ); } ) );
}
check( 'once the plan is built, the rows other screens read carry no tank', [] === array_filter( FisHotel_Ship_Day::rows_for_order( $GLOBALS['fh_orders'][502] ), function ( $r ) { return array_key_exists( 'tank', $r ); } ) );
check( 'one call for the whole plan', 1 === count( $GLOBALS['fh_tank_calls'] ), json_encode( $GLOBALS['fh_tank_calls'] ) );
$heads = [];
foreach ( (array) ( $plan['pages']['pick']['rows'] ?? [] ) as $row ) {
    if ( isset( $row['head'] ) ) {
        $heads[] = $row['head'];
    }
}
check( 'a known tank is a heading, its name bold, then how many fish', [ [ 't' => 'Tank 121', 's' => 'b' ], [ 't' => '· 4 fish', 's' => 'n' ] ] === ( $heads[0] ?? null ), json_encode( $heads ) );
check( '… no tank under the fish (the heading says it)', [] === ( $runs['Sample Tang - Medium'] ?? null ), json_encode( $runs ) );
$tank_br = [];
foreach ( (array) ( $plan['pages']['pick']['rows'] ?? [] ) as $row ) {
    foreach ( isset( $row['fish'] ) ? $row['fish'] : [] as $ri => $r ) {
        if ( ! empty( $r['k'] ) && 0 === strpos( (string) $r['t'], 'Tank' ) ) {
            $tank_br[ $row['fish'][0]['t'] ] = ! empty( $row['fish'][ $ri - 1 ]['br'] );
            break;
        }
    }
}
check( 'in the PDF no tank line under any fish (each tank is a heading)', 0 === count( $tank_br ), json_encode( $tank_br ) );
check( 'two tanks: each row names the rest of the line, on its own line in grey', [ [ 't' => 'Rest of this line: Tank 121 (2)', 's' => 'tag' ] ] === ( $runs['Sample Goby'] ?? null ), json_encode( $runs['Sample Goby'] ?? null ) );
check( '"Tank not known" is a heading too, the fish under it', [ [ 't' => 'Tank not known', 's' => 'b' ], [ 't' => '· 1 fish', 's' => 'n' ] ] === ( $heads[4] ?? null ) && [] === ( $runs['Sample Blenny'] ?? null ), json_encode( $heads ) );
check( 'goods: nothing', [] === ( $runs['FisHotel Sticker'] ?? null ) && [] === ( $runs['Sample Medicine'] ?? null ) );
check( 'the legend says what Tank means', false !== strpos( (string) ( $plan['pages']['pick']['legend'] ?? '' ), 'Tank: the tank the fish is reserved in' ) );
check( 'the plan writes nothing', 0 === $GLOBALS['fh_writes'] );
$GLOBALS['fh_tank_build'] = 2;
$plan2 = FisHotel_Ship_Day_Paperwork::plan( '2026-12-09' );
$head2 = [];
foreach ( (array) ( $plan2['pages']['pick']['rows'] ?? [] ) as $row ) {
    if ( isset( $row['head'] ) ) {
        $head2[] = $row['head'][0]['t'];
    }
}
check( 'two buildings in the PDF: each heading names the building with its tank', [ 'Building 1, Tank 121', 'Building 1, Tank 123', 'Building 2, Tank 204', 'Building 2, Tank 211', 'Tank not known', 'Dry goods and other lines' ] === $head2, json_encode( $head2 ) );
$GLOBALS['fh_tank_build'] = 1;
check( 'the PDF legend says where to fix "Tank not known"', false !== strpos( (string) ( $plan['pages']['pick']['legend'] ?? '' ), 'It is in a tank already' ) && false !== strpos( (string) ( $plan['pages']['pick']['legend'] ?? '' ), 'open Systems, To do tab' ) && false === strpos( (string) ( $plan['pages']['pick']['legend'] ?? '' ), 'Clean Room' ) );

section( 'The tank line sits under the fish AND its bag, above the "from" line (print_pages and the page, one fish; tank words with no tank number keep the list by order)' );
$fh_one = [ [ 'rows' => [ [ 'kind' => FisHotel_Ship_Day::KIND_FISH, 'qty' => 2, 'name' => 'Sample Hawkfish', 'sub' => 'Sample Invoice', 'flag' => '', 'bag' => 'Medium bag', 'tank' => [ [ 'text' => 'Building 300, Tank 321 (1)', 'known' => true, 'lead' => 'Building 300,', 'what' => 'Tank 321 (1)' ], [ 'text' => 'Building 300, Tank 322 (1)', 'known' => true, 'lead' => 'Building 300,', 'what' => 'Tank 322 (1)' ] ] ] ], 'label' => '#9001', 'customer' => 'Sample Customer', 'place' => 'Sample Town, MN', 'flag' => '', 'box' => '', 'edit_url' => '', 'weather' => [ 'status' => 'none', 'high' => null, 'low' => null, 'conditions' => '', 'summary' => '', 'alerts' => [], 'next_day' => '' ] ] ];
$fh_pp  = FisHotel_Ship_Day::print_pages( '2026-12-09', $fh_one, [ 'orders' => 1, 'fish' => 2, 'dry' => 0 ] );
$fh_fish = $fh_pp['pick']['rows'][0]['fish'] ?? [];
check( 'runs: fish, bag, a new line, the tanks (each kept whole, building with its tank), a new line, from', [ [ 't' => 'Sample Hawkfish', 's' => 'n' ], [ 't' => 'Bag: Medium bag', 's' => 'bag' ], [ 'br' => 1 ], [ 't' => 'Building 300, Tank 321 (1)', 's' => 'tagb', 'k' => 1 ], [ 't' => '· Building 300, Tank 322 (1)', 's' => 'tagb', 'k' => 1 ], [ 'br' => 1 ], [ 't' => 'from Sample Invoice', 's' => 'sub' ] ] === $fh_fish, json_encode( $fh_fish ) );
$fh_unknown = $fh_one;
$fh_unknown[0]['rows'][0]['tank'] = [ [ 'text' => 'Tank not known', 'known' => false, 'lead' => '', 'what' => 'Tank not known' ] ];
$fh_unknown[0]['rows'][0]['sub']  = '';
$fh_pp2 = FisHotel_Ship_Day::print_pages( '2026-12-09', $fh_unknown, [ 'orders' => 1, 'fish' => 2, 'dry' => 0 ] );
check( '"Tank not known" stands on the tank line too', [ [ 't' => 'Sample Hawkfish', 's' => 'n' ], [ 't' => 'Bag: Medium bag', 's' => 'bag' ], [ 'br' => 1 ], [ 't' => 'Tank not known', 's' => 'tag', 'k' => 1 ] ] === ( $fh_pp2['pick']['rows'][0]['fish'] ?? null ), json_encode( $fh_pp2['pick']['rows'][0]['fish'] ?? null ) );
$fh_rp = new ReflectionMethod( 'FisHotel_Ship_Day', 'render_pick_list' );
$fh_rp->setAccessible( true );
$fh_page = (string) $fh_rp->invoke( null, '2026-12-09', $fh_one, [ 'orders' => 1, 'fish' => 2, 'dry' => 0 ] );
check( 'the page: the bag beside the fish, then the tank line, then the from line', false !== strpos( $fh_page, 'Sample Hawkfish <span class="fh-sd-bag">Bag: Medium bag</span><br><span class="fh-sd-tank">Building 300, Tank 321 (1)</span> <span class="fh-sd-tank">&middot; Building 300, Tank 322 (1)</span><br><span class="fh-sd-sublabel">from Sample Invoice</span>' ), $fh_page );

section( 'Tools answers null or breaks: no tank text, no error, the list as before' );
$GLOBALS['fh_tank_mode'] = 'null';
$null_html = FisHotel_Ship_Day::render( '2026-12-09', true )['html'];
check( 'null → the page byte-for-byte as without the function', $null_html === $before_html );
$GLOBALS['fh_tank_mode'] = 'throw';
$throw_html = FisHotel_Ship_Day::render( '2026-12-09', true )['html'];
check( 'a throwing function → the page byte-for-byte as without it', $throw_html === $before_html );
$GLOBALS['fh_tank_mode'] = 'on';

section( 'A day with no fish at all: FisHotel Tools is not asked' );
$GLOBALS['fh_orders'][505] = new FH_T_Order( 505, 'processing', [ '_fishotel_shipping_date' => '2026-12-10' ], [ 8 => new FH_T_Item( 8, 'FisHotel Sticker', 2, $sticker ) ] );
$GLOBALS['fh_tank_calls']  = [];
$goods = FisHotel_Ship_Day::render( '2026-12-10', true );
check( 'only goods to pack: the list renders, Tools never asked', is_array( $goods ) && 1 === $goods['orders'] && [] === $GLOBALS['fh_tank_calls'], json_encode( $GLOBALS['fh_tank_calls'] ) );
unset( $GLOBALS['fh_orders'][505] );

section( 'Elsewhere the rows are as before (the Today page and the pickup list read them)' );
$GLOBALS['fh_tank_calls'] = [];
$dest = FisHotel_Ship_Day::build_destination( $GLOBALS['fh_orders'][502], '2026-12-09' );
check( 'build_destination() outside the pick list: no tank, Tools never asked', [] === array_filter( $dest['rows'], function ( $r ) { return array_key_exists( 'tank', $r ); } ) && [] === $GLOBALS['fh_tank_calls'] );
check( 'rows_for_order() unchanged', FisHotel_Ship_Day::rows_for_order( $GLOBALS['fh_orders'][502] ) === $before_rows );

echo "\n{$passes} passed, {$failures} failed.\n";
exit( $failures > 0 ? 1 : 0 );
