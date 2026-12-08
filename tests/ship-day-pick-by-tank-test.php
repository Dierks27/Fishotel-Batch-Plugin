<?php
/**
 * Ship Day pick list in tank order (10.41): the pick list — the page and the
 * "Print the day's paperwork" PDF — lists the fish tank by tank, in the same
 * order as FisHotel Tools' Pull today list (building by building id, then
 * tank by tank number; inside a tank by fish name, then order number). One
 * block per tank with its name ("Building 100, Tank 121") and how many fish
 * come out of it; under it one row per fish line with its tick box,
 * quantity, fish, bag, order, customer, box and destination. A line held in
 * two tanks is listed under each tank with that tank's quantity only, and
 * names the other tank. Then "Tank not known", then the dry goods.
 * Without FisHotel Tools, when it answers null or throws, or when no fish
 * has a known tank, the list is exactly as before (by order).
 *
 * Invented orders, fish and tanks. Plain PHP, no WordPress.
 *
 *   php tests/ship-day-pick-by-tank-test.php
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
        return (string) ( $this->meta['_number'] ?? $this->id );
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
        $addr = $this->meta['_addr'] ?? [ 'Robin', 'Example', 'Sampletown', 'VA' ];
        $map  = [ 'get_shipping_first_name' => 0, 'get_shipping_last_name' => 1, 'get_shipping_city' => 2, 'get_shipping_state' => 3 ];
        return isset( $map[ $name ] ) ? $addr[ $map[ $name ] ] : '';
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

/* ─── the day: five invented orders, six fish lines, three dry-goods lines ─── */
$GLOBALS['fh_terms'] = [ 10 => [ 'quarantined-fish' ], 20 => [ 'stickers' ], 30 => [ 'medications' ] ];
$fish    = new FH_T_Product( 10 );
$sticker = new FH_T_Product( 20 );
$kit     = new FH_T_Product( 30 );
$day     = [ '_fishotel_shipping_date' => '2026-12-09' ];
$inv     = [ '_fh_invoice_fish' => '1', '_fh_invoice_product_id' => '77', '_fh_invoice_title' => 'Sample Invoice' ];
$GLOBALS['fh_orders'] = [
    701 => new FH_T_Order( 701, 'processing', $day + [ '_addr' => [ 'Nora', 'Normalshop', 'Sampleville', 'IA' ] ], [ 11 => new FH_T_Item( 11, 'Blue Test Tang - 2-3.5"', 1, $fish ), 12 => new FH_T_Item( 12, 'Sample Copper Test Kit', 1, $kit ) ] ),
    702 => new FH_T_Order( 702, 'processing', $day + [ '_addr' => [ 'Maria', 'Testwell', 'Sampleville', 'IA' ] ], [ 13 => new FH_T_Item( 13, 'Invented Hawkfish', 1, null, $inv ), 14 => new FH_T_Item( 14, 'Invented Basslet', 1, $fish ) ] ),
    703 => new FH_T_Order( 703, 'processing', $day + [ '_addr' => [ 'Tess', 'Twotank', 'Sampleville', 'IA' ] ], [ 15 => new FH_T_Item( 15, 'Firefish Test - 1-2"', 3, $fish ) ] ),
    704 => new FH_T_Order( 704, 'processing', $day + [ '_addr' => [ 'Cody', 'Sharetank', 'Mockton', 'WI' ] ], [ 16 => new FH_T_Item( 16, 'Blue Test Tang - 2-3.5"', 1, $fish ), 17 => new FH_T_Item( 17, 'Sample FisHotel Sticker', 1, $sticker ), 18 => new FH_T_Item( 18, 'Firefish Test - 1-2"', 1, $fish ) ] ),
    705 => new FH_T_Order( 705, 'processing', $day + [ '_addr' => [ 'Ada', 'Aquarist', 'Mockton', 'WI' ] ], [ 19 => new FH_T_Item( 19, 'Sample FisHotel Sticker', 2, $sticker ) ] ),
];
// The Packing section: a bag for some fish, a confirmed box for one order (rows show both today).
function fishotel_packing_bag_for_item( $item ) {
    return in_array( (int) $item->get_id(), [ 15, 16 ], true ) ? [ 'name' => 'Medium bag' ] : null;
}
function fishotel_packing_confirmed_box( $order_id ) {
    return 703 === (int) $order_id ? [ 'name' => 'Box 2' ] : null;
}
$b100 = function ( $tank, $qty ) {
    return [ 'building' => 'Building 100', 'building_id' => 1, 'tank' => $tank, 'qty' => $qty ];
};
$b300 = function ( $tank, $qty ) {
    return [ 'building' => 'Building 300', 'building_id' => 3, 'tank' => $tank, 'qty' => $qty ];
};
$GLOBALS['fh_tank_answer'] = [
    11 => [ 'tanks' => [ $b100( 121, 1 ) ] ],
    13 => [ 'tanks' => [ $b300( 322, 1 ) ] ],
    14 => [ 'tanks' => [] ],
    15 => [ 'tanks' => [ $b100( 112, 2 ), $b300( 321, 1 ) ], 'held' => [ $b300( 321, 1 ), $b100( 112, 2 ) ] ],
    16 => [ 'tanks' => [ $b100( 121, 1 ) ] ],
    18 => [ 'tanks' => [ $b100( 122, 1 ) ] ],
];
$GLOBALS['fh_tank_build'] = 3;
$GLOBALS['fh_tank_mode']  = 'on';
$GLOBALS['fh_tank_calls'] = [];

$pick_of = function ( $html ) {
    $pick = substr( $html, (int) strpos( $html, 'fh-sd-page--pick' ) );
    return substr( $pick, 0, (int) strpos( $pick, '</section>' ) );
};
/** The table read back: [ 'group', text ] for a tank heading, [ 'row', qty, fish text, order text, destination text ] for a row. */
$table_of = function ( $pick ) {
    $out = [];
    preg_match_all( '/<tr class="([^"]*)">(.*?)<\/tr>/s', $pick, $m, PREG_SET_ORDER );
    foreach ( $m as $tr ) {
        preg_match_all( '/<td[^>]*>(.*?)<\/td>/s', $tr[2], $td );
        $cells = array_map( function ( $c ) { return trim( preg_replace( '/\s+/', ' ', html_entity_decode( strip_tags( str_replace( '<br>', ' | ', $c ) ), ENT_QUOTES, 'UTF-8' ) ) ); }, $td[1] );
        if ( false !== strpos( $tr[1], 'fh-sd-group' ) ) {
            $out[] = [ 'group', $cells[0] ?? '' ];
        } elseif ( count( $cells ) >= 5 ) {
            $out[] = [ 'row', $cells[1], $cells[2], $cells[3], $cells[4] ];
        }
    }
    return $out;
};
$runs_text = function ( $runs ) {
    $s = '';
    foreach ( (array) $runs as $r ) {
        $s .= isset( $r['br'] ) ? ' | ' : ( '' === $s || ' | ' === substr( $s, -3 ) ? '' : ' ' ) . $r['t'];
    }
    return trim( $s );
};

$walk = defined( 'FisHotel_Ship_Day::WALK_HELP' ) ? constant( 'FisHotel_Ship_Day::WALK_HELP' ) : '(no help line yet)';

section( 'Without FisHotel Tools: the list by order, as before' );
$before      = FisHotel_Ship_Day::render( '2026-12-09', true );
$before_html = is_array( $before ) ? $before['html'] : '';
$before_pick = $pick_of( $before_html );
check( 'the day renders: 5 orders, 8 fish', is_array( $before ) && 5 === $before['orders'] && 8 === $before['fish'] );
check( 'no tank heading', false === strpos( $before_pick, 'fh-sd-group' ) );
check( 'no "order you walk the tanks" line', false === strpos( $before_pick, 'walk the tanks' ) );
$before_plan = FisHotel_Ship_Day_Paperwork::plan( '2026-12-09' );

if ( ! function_exists( 'fishotel_cleanroom_line_tanks' ) ) { // Defined from here on only.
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
        $line         = 'none' === $GLOBALS['fh_tank_mode'] ? [ 'tanks' => [] ] : ( $GLOBALS['fh_tank_answer'][ $id ] ?? [ 'tanks' => [] ] );
        $line['fish'] = array_sum( array_column( $line['tanks'], 'qty' ) );
        $lines[ $id ] = $line;
    }
    return [ 'buildings' => $GLOBALS['fh_tank_build'], 'lines' => $lines ];
}
}

section( 'tank_parts() also says which tank and how many (for the blocks)' );
$parts = FisHotel_Ship_Day::tank_parts( $GLOBALS['fh_tank_answer'][15], 3, 3 );
check( 'each known tank: its building id, tank number, fish and name without the count', 2 === count( $parts )
    && 1 === ( $parts[0]['building_id'] ?? null ) && 112 === ( $parts[0]['tank'] ?? null ) && 2 === ( $parts[0]['qty'] ?? null ) && 'Building 100, Tank 112' === ( $parts[0]['head'] ?? null )
    && 3 === ( $parts[1]['building_id'] ?? null ) && 321 === ( $parts[1]['tank'] ?? null ) && 1 === ( $parts[1]['qty'] ?? null ) && 'Building 300, Tank 321' === ( $parts[1]['head'] ?? null ), json_encode( $parts ) );
check( '… the words printed today are unchanged', 'Building 100, Tank 112 (2)' === $parts[0]['text'] && 'Building 300, Tank 321 (1)' === $parts[1]['text'] );
$one = FisHotel_Ship_Day::tank_parts( [ 'tanks' => [ $b100( 121, 1 ) ] ], 1, 1 );
check( 'one building: the name is "Tank 121"', 'Tank 121' === ( $one[0]['head'] ?? null ) && 'Tank 121' === $one[0]['text'], json_encode( $one ) );
$partly = FisHotel_Ship_Day::tank_parts( [ 'tanks' => [ $b100( 121, 2 ) ] ], 3, 1 );
check( 'fish of a line with no known tank: how many', false === $partly[1]['known'] && 1 === ( $partly[1]['qty'] ?? null ), json_encode( $partly ) );

section( 'With FisHotel Tools: the page lists the fish tank by tank' );
$GLOBALS['fh_tank_calls'] = [];
$GLOBALS['fh_writes']     = 0;
$on    = FisHotel_Ship_Day::render( '2026-12-09', true );
$html  = is_array( $on ) ? $on['html'] : '';
$pick  = $pick_of( $html );
$table = $table_of( $pick );
check( 'FisHotel Tools asked ONCE for the whole day (no extra read)', 1 === count( $GLOBALS['fh_tank_calls'] ), json_encode( $GLOBALS['fh_tank_calls'] ) );
$expect = [
    [ 'group', 'Building 100, Tank 112 · 2 fish' ],
    [ 'row', '2', 'Firefish Test - 1-2" Bag: Medium bag | Rest of this line: Building 300, Tank 321 (1)', 'Order #703 | Tess Twotank | Box: Box 2', 'Sampleville, IA | (NOT CHECKED)' ],
    [ 'group', 'Building 100, Tank 121 · 2 fish' ],
    [ 'row', '1', 'Blue Test Tang - 2-3.5"', 'Order #701 | Nora Normalshop', 'Sampleville, IA | (NOT CHECKED)' ],
    [ 'row', '1', 'Blue Test Tang - 2-3.5" Bag: Medium bag', 'Order #704 | Cody Sharetank', 'Mockton, WI | (NOT CHECKED)' ],
    [ 'group', 'Building 100, Tank 122 · 1 fish' ],
    [ 'row', '1', 'Firefish Test - 1-2"', 'Order #704 | Cody Sharetank', 'Mockton, WI | (NOT CHECKED)' ],
    [ 'group', 'Building 300, Tank 321 · 1 fish' ],
    [ 'row', '1', 'Firefish Test - 1-2" Bag: Medium bag | Rest of this line: Building 100, Tank 112 (2)', 'Order #703 | Tess Twotank | Box: Box 2', 'Sampleville, IA | (NOT CHECKED)' ],
    [ 'group', 'Building 300, Tank 322 · 1 fish' ],
    [ 'row', '1', 'Invented Hawkfish | from Sample Invoice', 'Order #702 | Maria Testwell', 'Sampleville, IA | (NOT CHECKED)' ],
    [ 'group', 'Tank not known · 1 fish' ],
    [ 'row', '1', 'Invented Basslet', 'Order #702 | Maria Testwell', 'Sampleville, IA | (NOT CHECKED)' ],
    [ 'group', 'Dry goods and other lines' ],
    [ 'row', '1', 'Sample Copper Test Kit (dry goods)', 'Order #701 | Nora Normalshop', 'Sampleville, IA | (NOT CHECKED)' ],
    [ 'row', '1', 'Sample FisHotel Sticker (dry goods)', 'Order #704 | Cody Sharetank', 'Mockton, WI | (NOT CHECKED)' ],
    [ 'row', '2', 'Sample FisHotel Sticker (dry goods)', 'Order #705 | Ada Aquarist', 'Mockton, WI | (NOT CHECKED)' ],
];
check( 'blocks in Pull today\'s order (Building 100: 112, 121, 122; Building 300: 321, 322), then "Tank not known", then the dry goods; each row with its fish, bag, order, customer, box and destination', $expect === $table, json_encode( $table, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
check( 'every row keeps its Pick tick box (a split line has one under each tank)', 10 === substr_count( $pick, '<td class="fh-sd-col-pick"><span class="fh-sd-box"></span></td>' ), (string) substr_count( $pick, 'fh-sd-box' ) );
$split = 0;
foreach ( $table as $r ) {
    if ( 'row' === $r[0] && 0 === strpos( $r[2], 'Firefish Test' ) && false !== strpos( $r[3], '#703' ) ) {
        $split += (int) $r[1];
    }
}
check( 'the line held in two tanks: under each tank with that tank\'s fish only, adding up to the line\'s 3', 3 === $split, (string) $split );
check( 'the tank is not repeated under each fish (the heading says it)', false === strpos( $pick, '<span class="fh-sd-tank">' ) && false === strpos( $pick, 'fh-sd-tank--unknown' ) );
check( 'a tank heading spans the whole table', 7 === substr_count( $pick, '<tr class="fh-sd-group"><td colspan="5">' ), (string) substr_count( $pick, 'fh-sd-group' ) );
check( 'the heading: the tank name in bold', false !== strpos( $pick, '<tr class="fh-sd-group"><td colspan="5"><strong>Building 100, Tank 112</strong> &middot; 2 fish</td></tr>' ), $pick );
check( 'a help line under the date says the list is in the order you walk the tanks, the same as Pull today', false !== strpos( $pick, '<p class="fh-sd-walk">' . esc_html( $walk ) . '</p>' ) && false !== strpos( $walk, 'the order you walk the tanks' ) && false !== strpos( $walk, 'Pull today' ), $pick );
check( '… plain words: no "release", no "Clean Room", no "Take out today"', 0 === preg_match( '/releas|Clean Room|Take out today/i', $walk ) );
check( '… it claims only the TANK order is Pull today\'s (inside a tank the rows go by fish name and order number)', false !== strpos( $walk, 'the same tank order as Pull today' ), $walk );
check( '… and names what comes last: tank not known, Look up on Pull today, dry goods and other lines', false !== strpos( $walk, 'whose tank is not known' ) && false !== strpos( $walk, 'look up on Pull today' ) && false !== strpos( $walk, 'dry goods and other lines' ), $walk );
check( 'the legend still says what Tank and Tank not known mean', false !== strpos( $pick, esc_html( FisHotel_Ship_Day::TANK_LEGEND ) ) );
check( 'the totals line is unchanged: 8 fish · 4 dry goods · 5 orders', false !== strpos( $pick, '<strong>8 fish &middot; 4 dry goods &middot; 5 orders</strong>' ) && $on['fish'] === $before['fish'] && $on['orders'] === $before['orders'] );
check( 'the on-screen summary above the list is unchanged', substr( $html, 0, (int) strpos( $html, 'fh-sd-print' ) ) === substr( $before_html, 0, (int) strpos( $before_html, 'fh-sd-print' ) ) );
$after_pick = substr( $html, strpos( $html, 'fh-sd-page--pick' ) + strlen( $pick ) );
$before_after_pick = substr( $before_html, strpos( $before_html, 'fh-sd-page--pick' ) + strlen( $before_pick ) );
check( 'the weather page and the packing slips are unchanged', $after_pick === $before_after_pick );
check( 'nothing is written', 0 === $GLOBALS['fh_writes'] );
$css = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-admin.php' );
check( 'the page\'s style: a heading row stands out, prints its grey, and is never left alone at the foot of a printed page', 1 === preg_match( '/\.fh-sd-table tr\.fh-sd-group td \{[^}]*\}/', $css, $rule ) && false !== strpos( $rule[0], 'font-weight:700' ) && false !== strpos( $rule[0], 'background' ) && false !== strpos( $css, '.fh-sd-table tr.fh-sd-group { page-break-after:avoid; break-after:avoid; }' ) && 1 === preg_match( '/print-color-adjust: exact; \}/', $css ) && false !== strpos( $css, '.fh-sd-table tr.fh-sd-group td,' ), $rule[0] ?? '' );
check( '… and the help line has a style', false !== strpos( $css, '.fh-sd-walk {' ) );

section( 'Inside a tank: by fish name, then order number (as Pull today)' );
$GLOBALS['fh_tank_answer'][11] = [ 'tanks' => [ $b100( 112, 1 ) ] ]; // Nora's tang now in tank 112 too
$t2 = $table_of( $pick_of( FisHotel_Ship_Day::render( '2026-12-09', false )['html'] ) );
$in112 = [];
$on112 = false;
foreach ( $t2 as $r ) {
    if ( 'group' === $r[0] ) {
        $on112 = 0 === strpos( $r[1], 'Building 100, Tank 112' );
        continue;
    }
    if ( $on112 ) {
        $in112[] = substr( $r[2], 0, 14 ) . ' ' . substr( $r[3], 0, 10 );
    }
}
check( 'tank 112: Blue Test Tang #701 before Firefish #703 (by name, not by order)', [ 'Blue Test Tang Order #701', 'Firefish Test  Order #703' ] === $in112, json_encode( $in112 ) );
check( '… its heading counts all 3', in_array( [ 'group', 'Building 100, Tank 112 · 3 fish' ], $t2, true ) );
$GLOBALS['fh_tank_answer'][18] = [ 'tanks' => [ $b100( 112, 1 ) ] ]; // and Cody's firefish too
$in112 = [];
$on112 = false;
foreach ( $table_of( $pick_of( FisHotel_Ship_Day::render( '2026-12-09', false )['html'] ) ) as $r ) {
    if ( 'group' === $r[0] ) {
        $on112 = 0 === strpos( $r[1], 'Building 100, Tank 112' );
        continue;
    }
    if ( $on112 ) {
        $in112[] = substr( $r[2], 0, 14 ) . ' ' . substr( $r[3], 0, 10 );
    }
}
check( '… the same fish for two orders: by order number', [ 'Blue Test Tang Order #701', 'Firefish Test  Order #703', 'Firefish Test  Order #704' ] === $in112, json_encode( $in112 ) );
$GLOBALS['fh_tank_answer'][18] = [ 'tanks' => [ $b100( 122, 1 ) ] ];
$GLOBALS['fh_tank_answer'][11] = [ 'tanks' => [ $b100( 121, 1 ) ] ];

section( 'Buildings in the order Pull today uses (the building\'s id), not by their names' );
$GLOBALS['fh_tank_answer'][13] = [ 'tanks' => [ [ 'building' => 'Building 050', 'building_id' => 9, 'tank' => 51, 'qty' => 1 ] ] ];
$t3 = array_values( array_filter( $table_of( $pick_of( FisHotel_Ship_Day::render( '2026-12-09', false )['html'] ) ), function ( $r ) { return 'group' === $r[0]; } ) );
check( 'Building 050 (id 9) comes after Building 300 (id 3)', 'Building 300, Tank 321 · 1 fish' === ( $t3[3][1] ?? '' ) && 'Building 050, Tank 51 · 1 fish' === ( $t3[4][1] ?? '' ), json_encode( $t3 ) );
$GLOBALS['fh_tank_answer'][13] = [ 'tanks' => [ $b300( 322, 1 ) ] ];

section( 'One building: the tank number alone' );
$GLOBALS['fh_tank_build'] = 1;
$t4 = array_values( array_filter( $table_of( $pick_of( FisHotel_Ship_Day::render( '2026-12-09', false )['html'] ) ), function ( $r ) { return 'group' === $r[0]; } ) );
check( 'headings "Tank 112 · 2 fish" … (no building)', 'Tank 112 · 2 fish' === ( $t4[0][1] ?? '' ) && 'Tank 322 · 1 fish' === ( $t4[4][1] ?? '' ), json_encode( $t4 ) );
$GLOBALS['fh_tank_build'] = 3;

section( 'Part of a line with no known tank: the known part under its tank, the rest under "Tank not known"' );
$GLOBALS['fh_tank_answer'][15] = [ 'tanks' => [ $b100( 112, 2 ) ] ];
$t5 = $table_of( $pick_of( FisHotel_Ship_Day::render( '2026-12-09', false )['html'] ) );
check( 'Firefish #703: 2 under tank 112 (naming the other 1), 1 under "Tank not known" (naming tank 112)',
    in_array( [ 'row', '2', 'Firefish Test - 1-2" Bag: Medium bag | Rest of this line: Tank not known (1)', 'Order #703 | Tess Twotank | Box: Box 2', 'Sampleville, IA | (NOT CHECKED)' ], $t5, true )
    && in_array( [ 'row', '1', 'Firefish Test - 1-2" Bag: Medium bag | Rest of this line: Building 100, Tank 112 (2)', 'Order #703 | Tess Twotank | Box: Box 2', 'Sampleville, IA | (NOT CHECKED)' ], $t5, true )
    && in_array( [ 'group', 'Tank not known · 2 fish' ], $t5, true ), json_encode( $t5, JSON_UNESCAPED_SLASHES ) );
$GLOBALS['fh_tank_answer'][15] = [ 'tanks' => [ $b100( 112, 2 ), $b300( 321, 1 ) ], 'held' => [ $b300( 321, 1 ), $b100( 112, 2 ) ] ];

section( 'The printed list (PDF): the same blocks, row for row' );
$GLOBALS['fh_tank_calls'] = [];
$plan = FisHotel_Ship_Day_Paperwork::plan( '2026-12-09' );
check( 'FisHotel Tools asked ONCE for the plan', 1 === count( $GLOBALS['fh_tank_calls'] ), json_encode( $GLOBALS['fh_tank_calls'] ) );
$pdf = [];
foreach ( (array) ( $plan['pages']['pick']['rows'] ?? [] ) as $row ) {
    if ( isset( $row['head'] ) ) {
        $pdf[] = [ 'group', $runs_text( $row['head'] ) ];
    } else {
        $pdf[] = [ 'row', (string) $row['qty'], $runs_text( $row['fish'] ), $runs_text( $row['order'] ), $runs_text( $row['dest'] ) ];
    }
}
check( 'the PDF rows read exactly as the page', $expect === $pdf, json_encode( $pdf, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
$heads = array_values( array_filter( (array) ( $plan['pages']['pick']['rows'] ?? [] ), function ( $r ) { return isset( $r['head'] ); } ) );
check( 'a heading: the tank name bold, then the count', [ [ 't' => 'Building 100, Tank 112', 's' => 'b' ], [ 't' => '· 2 fish', 's' => 'n' ] ] === ( $heads[0]['head'] ?? null ) && [ [ 't' => 'Dry goods and other lines', 's' => 'b' ] ] === ( $heads[6]['head'] ?? null ), json_encode( $heads ) );
check( 'the help line is on the PDF too', $walk === ( $plan['pages']['pick']['help'] ?? null ) );
check( 'the rest of the PDF page is unchanged (title, header, totals, legend)', $plan['pages']['pick']['title'] === $before_plan['pages']['pick']['title'] && $plan['pages']['pick']['head'] === $before_plan['pages']['pick']['head'] && $plan['pages']['pick']['foot'] === $before_plan['pages']['pick']['foot'] && false !== strpos( $plan['pages']['pick']['legend'], FisHotel_Ship_Day::TANK_LEGEND ) && $plan['pages']['weather'] === $before_plan['pages']['weather'] );
check( 'the boxes keep their order', array_column( $plan['boxes'], 'label' ) === array_column( $before_plan['boxes'], 'label' ) );
check( 'nothing is written', 0 === $GLOBALS['fh_writes'] );

section( 'When the list stays by order, exactly as before' );
$GLOBALS['fh_tank_mode'] = 'null';
check( 'FisHotel Tools answers null (switched off): the page byte for byte as without it', FisHotel_Ship_Day::render( '2026-12-09', true )['html'] === $before_html );
check( '… and the PDF rows', FisHotel_Ship_Day_Paperwork::plan( '2026-12-09' )['pages'] === $before_plan['pages'] );
$GLOBALS['fh_tank_mode'] = 'throw';
check( 'FisHotel Tools breaks: the page byte for byte as without it', FisHotel_Ship_Day::render( '2026-12-09', true )['html'] === $before_html );
$GLOBALS['fh_tank_mode'] = 'none';
$none = $pick_of( FisHotel_Ship_Day::render( '2026-12-09', true )['html'] );
check( 'no fish has a known tank: by order (as 10.41: "Tank not known" under each fish), no block, no help line', false === strpos( $none, 'fh-sd-group' ) && false === strpos( $none, 'fh-sd-walk' ) && 6 === substr_count( $none, 'fh-sd-tank--unknown' ), $none );
$none_plan = FisHotel_Ship_Day_Paperwork::plan( '2026-12-09' );
check( '… the PDF too: no heading, no help line', ! isset( $none_plan['pages']['pick']['help'] ) && [] === array_filter( $none_plan['pages']['pick']['rows'], function ( $r ) { return isset( $r['head'] ); } ) );
$GLOBALS['fh_tank_mode'] = 'on';
$GLOBALS['fh_tank_answer_save'] = $GLOBALS['fh_tank_answer'];
$GLOBALS['fh_orders'][706] = new FH_T_Order( 706, 'processing', [ '_fishotel_shipping_date' => '2026-12-10' ], [ 20 => new FH_T_Item( 20, 'Sample FisHotel Sticker', 1, $sticker ) ] );
$GLOBALS['fh_tank_calls'] = [];
$goods = $pick_of( FisHotel_Ship_Day::render( '2026-12-10', true )['html'] );
check( 'a day with only dry goods: Tools not asked, no block', [] === $GLOBALS['fh_tank_calls'] && false === strpos( $goods, 'fh-sd-group' ) );
unset( $GLOBALS['fh_orders'][706] );

section( 'A second day: order-number tie-break, same tank number in two buildings, escaping, EA, empty order, invoice kept as one line' );
$GLOBALS['fh_terms'][40] = [ 'medications' ];
$GLOBALS['fh_terms'][50] = [];
$ea_kit  = new FH_T_Product( 40 );
$kept    = new FH_T_Product( 50 );
if ( ! function_exists( 'fishotel_is_ea_fulfilled_product' ) ) {
    function fishotel_is_ea_fulfilled_product( $pid, $vid = 0 ) {
        return 40 === (int) $pid;
    }
}
$day2 = [ '_fishotel_shipping_date' => '2026-12-11' ];
$GLOBALS['fh_orders'] += [
    801 => new FH_T_Order( 801, 'processing', $day2 + [ '_number' => '801', '_addr' => [ 'Ivy', 'Listedfirst', 'Sampleville', 'IA' ] ], [ 31 => new FH_T_Item( 31, 'Firefish Test - 1-2"', 1, $fish ) ] ),
    802 => new FH_T_Order( 802, 'processing', $day2 + [ '_number' => '699', '_addr' => [ 'Lou', 'Lownumber', 'Sampleville', 'IA' ] ], [ 32 => new FH_T_Item( 32, 'Firefish Test - 1-2"', 1, $fish ) ] ),
    803 => new FH_T_Order( 803, 'processing', $day2 + [ '_addr' => [ 'Otto', 'Otherbuilding', 'Mockton', 'WI' ] ], [ 33 => new FH_T_Item( 33, 'Blue Test Tang - 2-3.5"', 1, $fish ) ] ),
    804 => new FH_T_Order( 804, 'processing', $day2 + [ '_addr' => [ 'Eve', 'Dropship', 'Mockton', 'WI' ] ], [ 34 => new FH_T_Item( 34, 'Sample Drop-shipped Kit', 1, $ea_kit ) ] ),
    805 => new FH_T_Order( 805, 'processing', $day2 + [ '_addr' => [ 'Ned', 'Nothingleft', 'Mockton', 'WI' ] ], [ 35 => new FH_T_Item( 35, 'Firefish Test - 1-2"', 0, $fish ) ] ),
    806 => new FH_T_Order( 806, 'processing', $day2 + [ '_addr' => [ 'Kim', 'Keptinvoice', 'Mockton', 'WI' ] ], [ 36 => new FH_T_Item( 36, 'Kept Invoice (1/1/26)', 1, $kept, [ '_fh_invoice_lines' => '[{"name":"Invented Goby","qty":1,"price":"0","kind":"fish"}]' ] ) ] ),
];
$GLOBALS['fh_tank_answer'][31] = [ 'tanks' => [ $b100( 112, 1 ) ] ];
$GLOBALS['fh_tank_answer'][32] = [ 'tanks' => [ $b100( 112, 1 ) ] ];
$GLOBALS['fh_tank_answer'][33] = [ 'tanks' => [ [ 'building' => 'Building <3> & Co', 'building_id' => 3, 'tank' => 112, 'qty' => 1 ] ] ];
$GLOBALS['fh_tank_calls'] = [];
$p2    = $pick_of( FisHotel_Ship_Day::render( '2026-12-11', true )['html'] );
$t6    = $table_of( $p2 );
$rows6 = [];
$on6   = '';
foreach ( $t6 as $r ) {
    if ( 'group' === $r[0] ) {
        $on6 = $r[1];
        continue;
    }
    $rows6[] = $on6 . ' => ' . $r[2] . ' / ' . explode( ' | ', $r[3] )[0];
}
check( 'inside a tank, the same fish: by order NUMBER (#699 before #801), not by where the order sits in the list', 0 === strpos( $rows6[0] ?? '', 'Building 100, Tank 112 · 2 fish => Firefish Test - 1-2" / Order #699' ) && 0 === strpos( $rows6[1] ?? '', 'Building 100, Tank 112 · 2 fish => Firefish Test - 1-2" / Order #801' ), json_encode( $rows6, JSON_UNESCAPED_SLASHES ) );
check( 'the same tank number in two buildings: two blocks, never one', in_array( [ 'group', 'Building 100, Tank 112 · 2 fish' ], $t6, true ) && in_array( [ 'group', 'Building <3> & Co, Tank 112 · 1 fish' ], $t6, true ), json_encode( $t6, JSON_UNESCAPED_SLASHES ) );
check( 'a building name is escaped in the tank heading', false !== strpos( $p2, '<strong>Building &lt;3&gt; &amp; Co, Tank 112</strong>' ) && false === strpos( $p2, 'Building <3>' ), $p2 );
check( 'a drop-shipped (EA SHIPS) line: in the last block, never "Tank not known"', false === strpos( $p2, '<strong>Tank not known</strong>' ) && false !== strpos( (string) ( $rows6[ count( $rows6 ) - 2 ] ?? '' ), 'Dry goods and other lines => Sample Drop-shipped Kit' ), json_encode( $rows6, JSON_UNESCAPED_SLASHES ) );
check( 'an order with nothing left to ship still shows, in the last block', false !== strpos( (string) end( $rows6 ), 'Dry goods and other lines => Nothing left to ship on this order (CHECK) / Order #805' ), json_encode( $rows6, JSON_UNESCAPED_SLASHES ) );
check( 'a fish of an invoice kept as one line (no tank known to this list): under "Look up on Pull today", not "Tank not known"', in_array( [ 'group', 'Look up on Pull today · 1 fish' ], $t6, true ) && false !== strpos( implode( "\n", $rows6 ), 'Look up on Pull today · 1 fish => Invented Goby' ), json_encode( $t6, JSON_UNESCAPED_SLASHES ) );
$heads6 = array_values( array_filter( $t6, function ( $r ) { return 'group' === $r[0]; } ) );
check( 'block order: Building 100 tank 112, Building <3> tank 112, Look up on Pull today, Dry goods and other lines', [ 'Building 100, Tank 112 · 2 fish', 'Building <3> & Co, Tank 112 · 1 fish', 'Look up on Pull today · 1 fish', 'Dry goods and other lines' ] === array_column( $heads6, 1 ), json_encode( $heads6, JSON_UNESCAPED_SLASHES ) );
$plan6 = FisHotel_Ship_Day_Paperwork::plan( '2026-12-11' );
$pdf6  = [];
foreach ( (array) ( $plan6['pages']['pick']['rows'] ?? [] ) as $row ) {
    $pdf6[] = isset( $row['head'] ) ? [ 'group', $runs_text( $row['head'] ) ] : [ 'row', (string) $row['qty'], $runs_text( $row['fish'] ), $runs_text( $row['order'] ), $runs_text( $row['dest'] ) ];
}
check( 'the PDF reads the same, row for row', $t6 === $pdf6, json_encode( $pdf6, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
foreach ( [ 801, 802, 803, 804, 805, 806 ] as $gone ) {
    unset( $GLOBALS['fh_orders'][ $gone ] );
}

section( 'Elsewhere the rows are unchanged' );
check( 'once the list is built, rows read by other screens carry no tank', [] === array_filter( FisHotel_Ship_Day::rows_for_order( $GLOBALS['fh_orders'][703] ), function ( $r ) { return array_key_exists( 'tank', $r ); } ) );

section( 'The plugin says so on the Plugins screen and in its README' );
$main = (string) file_get_contents( dirname( __DIR__ ) . '/fishotel-batch-manager.php' );
check( 'the 10.41 change stays described in the plugin README (the Description on the Plugins screen now names the newest version\'s change, 10.42)', false !== strpos( (string) file_get_contents( dirname( __DIR__ ) . '/CLAUDE.md' ), '10.41: the **pick list in tank order**' ) && 1 === preg_match( '/^\s*\*\s*Description:\s*v10\.42(\.\d+)? /mi', $main ) );
check( 'the README lists this test', false !== strpos( (string) file_get_contents( __DIR__ . '/README.md' ), '`ship-day-pick-by-tank-test.php`' ) );
check( 'the plugin README (CLAUDE.md) says it under Ship Day', false !== strpos( (string) file_get_contents( dirname( __DIR__ ) . '/CLAUDE.md' ), 'pick list in tank order' ) );

echo "\n{$passes} passed, {$failures} failed.\n";
exit( $failures > 0 ? 1 : 0 );
