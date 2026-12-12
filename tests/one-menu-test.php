<?php
/**
 * The small Batch part of the "One FisHotel menu" (10.41).
 *
 *   php tests/one-menu-test.php
 *
 * The FisHotel Misc plugin's "Where is it?" box links straight to the
 * Holidays and Blocked Dates blocks of the Delivery page, so each block's
 * heading carries an id (`fishotel-holidays`, `fishotel-blocked-dates`) as the
 * Local pickup block already does (`fishotel-local-pickup`). And the Arcade
 * page asks for `manage_options` like every other Group Orders page, so a
 * Shop Manager never sees a "Group Orders" menu holding only "Arcade".
 *
 * The Delivery page and the Arcade menu are run for real through stand-ins
 * (tests/lib/pickup-stubs.php); nothing else changes. Every date and name is
 * invented.
 *
 * CLI only: the plugin zip ships this directory.
 */

if ( 'cli' !== PHP_SAPI ) {
    exit;
}
require __DIR__ . '/lib/pickup-stubs.php';
fh_t_load( [ 'class-helpers.php', 'class-us-dates.php', 'class-delivery-rules.php', 'class-order-meta.php', 'class-holidays.php', 'class-pickup.php', 'class-pickup-admin.php', 'class-admin.php', 'class-arcade.php' ] );

/** The admin trait on a small host, as the main class composes it. */
class FH_One_Menu_Host {
    use FisHotel_Helpers;
    use FisHotel_Admin;
}
if ( ! function_exists( 'wp_enqueue_script' ) ) {
    function wp_enqueue_script() {}
}
if ( ! function_exists( 'wp_enqueue_style' ) ) {
    function wp_enqueue_style() {}
}
if ( ! function_exists( 'wp_register_script' ) ) {
    function wp_register_script() {}
}
if ( ! function_exists( 'wp_script_is' ) ) {
    function wp_script_is() { return true; }
}
if ( ! function_exists( 'wp_localize_script' ) ) {
    function wp_localize_script() {}
}
if ( ! function_exists( 'wp_add_inline_script' ) ) {
    function wp_add_inline_script() {}
}
if ( ! function_exists( 'plugins_url' ) ) {
    function plugins_url( $path = '', $file = '' ) { return 'https://shop.test/wp-content/plugins/fishotel-batch-manager/' . ltrim( $path, '/' ); }
}
if ( ! defined( 'FISHOTEL_PLUGIN_FILE' ) ) {
    define( 'FISHOTEL_PLUGIN_FILE', dirname( __DIR__ ) . '/fishotel-batch-manager.php' );
}
if ( ! defined( 'FISHOTEL_VERSION' ) ) {
    define( 'FISHOTEL_VERSION', 'test' );
}
if ( ! function_exists( 'wp_die' ) ) {
    function wp_die( $m = '' ) { throw new Exception( (string) $m ); }
}

/** The ids a heading carries, by its words. */
function fh_om_heading_id( $html, $words ) {
    if ( ! preg_match_all( '~<h3\b([^>]*)>(.*?)</h3>~s', $html, $m, PREG_SET_ORDER ) ) {
        return null;
    }
    foreach ( $m as $h ) {
        if ( false !== stripos( wp_strip_all_tags( html_entity_decode( $h[2] ) ), $words ) ) {
            return preg_match( '~\bid="([^"]+)"~', $h[1], $id ) ? $id[1] : '';
        }
    }
    return null;
}

section( 'The Delivery page: each block the "Where is it?" box links to has its own id' );
fh_t_world( [ 'options' => [ 'fishotel_holidays' => [ 'enabled' => '1' ], 'fishotel_shipping_blacklist' => [ '2026-12-15' ] ] ] );
$host = new FH_One_Menu_Host();
ob_start();
try {
    $host->shipping_html();
} catch ( Throwable $e ) {
    ob_end_clean();
    check( 'the Delivery page renders', false, get_class( $e ) . ': ' . $e->getMessage() );
    finish();
}
$page = ob_get_clean();
check( 'the Delivery page renders (its heading is there)', false !== strpos( $page, '>Delivery</h1>' ) );
same( 'the Holidays block: id fishotel-holidays', 'fishotel-holidays', fh_om_heading_id( $page, 'Holidays' ) );
same( 'the Blocked Dates block: id fishotel-blocked-dates', 'fishotel-blocked-dates', fh_om_heading_id( $page, 'Blocked Dates' ) );
same( 'the Local pickup block keeps its id', 'fishotel-local-pickup', fh_om_heading_id( $page, 'Local pickup' ) );
foreach ( [ 'fishotel-holidays', 'fishotel-blocked-dates', 'fishotel-local-pickup' ] as $id ) {
    same( "id $id is on the page once", 1, substr_count( $page, 'id="' . $id . '"' ) );
}
same( 'the Holidays block alone carries its id too', 'fishotel-holidays', fh_om_heading_id( FisHotel_Holidays::settings_html(), 'Holidays' ) );
check( 'the blocks keep their words and order (Blocked Dates, then Holidays, then Local pickup)',
    strpos( $page, 'Blocked Dates' ) < strpos( $page, 'Close on these holidays' )
    && strpos( $page, 'Close on these holidays' ) < strpos( $page, 'id="fishotel-local-pickup"' ) );

section( 'Arcade asks for manage_options, like every other Group Orders page' );
$GLOBALS['fh_om_submenu'] = [];
if ( ! function_exists( 'add_submenu_page' ) ) {
    function add_submenu_page( $parent, $page_title, $menu_title, $cap, $slug, $cb = '' ) {
        $GLOBALS['fh_om_submenu'][] = [ 'parent' => $parent, 'title' => $menu_title, 'cap' => $cap, 'slug' => $slug, 'cb' => $cb ];
        return 'hook_' . $slug;
    }
}
$arcade = ( new ReflectionClass( 'FisHotel_Arcade' ) )->newInstanceWithoutConstructor();
$arcade->register_arcade_admin_menu();
same( 'one entry', 1, count( $GLOBALS['fh_om_submenu'] ) );
$e = $GLOBALS['fh_om_submenu'][0];
same( 'under Group Orders', 'fishotel-batch-hq', $e['parent'] );
same( 'slug unchanged', 'fishotel-arcade', $e['slug'] );
same( 'label unchanged', 'Arcade', $e['title'] );
same( 'capability manage_options (was read: a Shop Manager saw Group Orders → Arcade alone)', 'manage_options', $e['cap'] );
check( 'its page callback exists', is_callable( $e['cb'] ) );

section( 'Every Group Orders page now asks for manage_options (source scan of class-admin.php + class-arcade.php)' );
$src = file_get_contents( dirname( __DIR__ ) . '/includes/class-admin.php' ) . file_get_contents( dirname( __DIR__ ) . '/includes/class-arcade.php' );
preg_match_all( "~add_(?:sub)?menu_page\(\s*(?:'fishotel-batch-hq'|null)?\s*,?[^;]*?'(read|manage_options|manage_woocommerce)'~s", $src, $caps );
check( 'menu calls found', count( $caps[1] ) >= 10, (string) count( $caps[1] ) );
same( 'no page under Group Orders asks only for read', [], array_values( array_filter( $caps[1], function ( $c ) { return 'read' === $c; } ) ) );

finish();
