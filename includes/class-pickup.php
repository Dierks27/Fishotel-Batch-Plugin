<?php
/**
 * FisHotel Local Pickup (10.39) — the offer, the marker, the pickup days and
 * the customer's texts.
 *
 * WHO. A customer whose destination is in MN, WI, SD, ND or IA (option
 * fishotel_pickup_states, kept in code) may choose "Local pickup" at the
 * classic checkout instead of shipping. decide() is the one pure answer.
 *
 * THE MARKER every plugin reads (the shared contract, DESIGN.md section 2):
 *   order meta _fishotel_pickup = '1' and _fishotel_pickup_date (YYYY-MM-DD).
 *   Without the marker: a shipping line whose method id is local_pickup or
 *   pickup_location. A pickup never carries _fishotel_shipping_date, so every
 *   list that means "a box lands at the door on this day" (Ship Day, the
 *   paperwork, weather, the daily cap, ShipTracker's column) ignores it.
 *
 * OFF UNTIL TICKED. fishotel_pickup_enabled absent = off. With it off the
 * checkout, the validators, the saves and every order that is not already
 * marked behave exactly as before. handles() is what Batch acts on: a marked
 * order always (so a pickup never falls off the list if the switch is turned
 * off again), an order known only by its shipping line only while the switch
 * is on and theme_ready() passes.
 *
 * THE THEME. theme_ready() is true when the theme says it knows pickups
 * (FISHOTEL_THEME_PICKUP_AWARE, theme 1.33.0) or has no open-order code at
 * all; theme 1.32.1 would let the next order ride on a pickup for $0 and fold
 * it into a box, so nothing is offered, ticked or tidied beside it.
 *
 * The pure parts (decide(), the rules, the texts) run under plain php:
 * tests/pickup-*-test.php.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class FisHotel_Pickup {

    const META         = '_fishotel_pickup';
    const META_DATE    = '_fishotel_pickup_date';
    const META_PRINTED = '_fishotel_pickup_printed';
    const META_DELIVERY = '_fishotel_shipping_date';

    const RATE_ID    = 'local_pickup:fishotel';
    const METHOD_ID  = 'local_pickup';
    const METHOD_IDS = [ 'local_pickup', 'pickup_location' ];
    const RATE_LABEL = 'Local pickup';

    const OPT_ENABLED = 'fishotel_pickup_enabled';
    const OPT_DAYS    = 'fishotel_pickup_days';
    const OPT_TOWN    = 'fishotel_pickup_town';
    const OPT_ADDRESS = 'fishotel_pickup_address';
    const OPT_HOURS   = 'fishotel_pickup_hours';
    const OPT_NOTES   = 'fishotel_pickup_notes';
    const OPT_STATES  = 'fishotel_pickup_states';

    const OPTION_NAMES = [ self::OPT_ENABLED, self::OPT_DAYS, self::OPT_STATES, 'fishotel_shipping_min_advance', 'fishotel_shipping_max_ahead', 'fishotel_shipping_blacklist', 'fishotel_holidays' ];

    /** The owner's answer: "Only Monday - Friday from 10AM until 4PM". */
    const DEFAULT_DAYS   = [ 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday' ];
    const DEFAULT_HOURS  = '10 AM to 4 PM';
    const DEFAULT_STATES = [ 'MN', 'WI', 'SD', 'ND', 'IA' ];

    /** The fixed closing line: in an e-mail, and on a web page (where there is no "this e-mail"). True for every cart. */
    const LINE_LATE      = 'Running late or can\'t make it? Reply to this e-mail and we will move your day. We keep your order here until you come.';
    const LINE_LATE_PAGE = 'Running late or can\'t make it? Reply to your order e-mail or contact us and we will move your day. We keep your order here until you come.';
    const LINE_UNPAID    = 'The address is sent as soon as your payment is received.';
    const LINE_PICKED_UP = 'Local pickup — picked up. Thank you for coming by!';
    const LINE_CANCELLED = 'This pickup was cancelled — there is nothing to collect.';
    const NOT_AVAILABLE = 'Local pickup is not available for this order. Shipping has been selected instead — please check the total and choose a delivery date.';

    /** @var bool|null forced by a test */
    private static $theme_ready = null;
    /** @var FisHotel_Delivery_Rules|null */
    private static $rules = null;
    /** @var FisHotel_Delivery_Rules|null the same pickup rules with the live-fish notice (10.41) */
    private static $fish_rules = null;
    /** @var callable|null fn(): string — the delivery date inherited from an open order (the main class) */
    private static $inherited = null;
    /** @var array per-request memo */
    private static $memo = [];

    /* ─────────────────────────────────────────────
     *  Settings
     * ───────────────────────────────────────────── */

    public static function enabled() {
        return function_exists( 'get_option' ) && '1' === (string) get_option( self::OPT_ENABLED, '' );
    }

    public static function set_theme_ready( $ready ) {
        self::$theme_ready = null === $ready ? null : (bool) $ready;
        self::$memo        = [];
    }

    /** The theme knows pickups (1.33.0+), or it has no open-order code at all. */
    public static function theme_ready() {
        if ( null !== self::$theme_ready ) {
            return self::$theme_ready;
        }
        if ( defined( 'FISHOTEL_THEME_PICKUP_AWARE' ) ) {
            return true;
        }
        return ! function_exists( 'fishotel_get_open_unshipped_order_for_customer' ) && ! class_exists( 'FisHotel_Checkout_Reuse' );
    }

    public static function set_inherited_source( $source ) {
        self::$inherited = is_callable( $source ) ? $source : null;
    }

    public static function states() {
        $s = function_exists( 'get_option' ) ? get_option( self::OPT_STATES, self::DEFAULT_STATES ) : self::DEFAULT_STATES;
        $s = is_array( $s ) && $s ? $s : self::DEFAULT_STATES;
        return array_values( array_unique( array_map( function ( $x ) { return strtoupper( trim( (string) $x ) ); }, $s ) ) );
    }

    public static function days() {
        $d = function_exists( 'get_option' ) ? get_option( self::OPT_DAYS, self::DEFAULT_DAYS ) : self::DEFAULT_DAYS;
        return is_array( $d ) ? array_values( $d ) : self::DEFAULT_DAYS;
    }

    public static function town() {
        return trim( (string) get_option( self::OPT_TOWN, '' ) );
    }

    public static function address() {
        return trim( (string) get_option( self::OPT_ADDRESS, '' ) );
    }

    /** The hours customers see (not private): typed once by the owner. */
    public static function hours() {
        return trim( (string) get_option( self::OPT_HOURS, self::DEFAULT_HOURS ) );
    }

    /** Notes sent with the address (only to a paid pickup), e.g. "ring the side bell". */
    public static function notes() {
        return trim( (string) get_option( self::OPT_NOTES, '' ) );
    }

    /** Pickup notice: shipping's Min Advance Days minus one (a box spends a day in transit), never less than 1. */
    public static function notice_days() {
        return max( 1, (int) get_option( 'fishotel_shipping_min_advance', FisHotel_Delivery_Rules::DEFAULT_MIN_ADVANCE ) - 1 );
    }

    /**
     * The pickup rules: a second instance of the delivery rules class, kind = pickup, no daily cap.
     * $fish = true (10.41): the same list for a cart with a live fish, which also needs the
     * 24 hours of notice before the pickup day (FisHotel_Delivery_Rules::FISH_NOTICE_HOURS;
     * the pickup day is the day the fish leave the shop).
     */
    public static function rules( $fresh = false, $fish = false ) {
        if ( $fish ) {
            if ( $fresh || ! self::$fish_rules instanceof FisHotel_Delivery_Rules ) {
                $s                       = self::rules( $fresh )->settings();
                $s['fish_notice']        = true;
                self::$fish_rules        = new FisHotel_Delivery_Rules( $s, self::rules()->timezone(), null );
            }
            return self::$fish_rules;
        }
        if ( $fresh || ! self::$rules instanceof FisHotel_Delivery_Rules ) {
            $tz      = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'America/Chicago' );
            $blocked = class_exists( 'FisHotel_Holidays' )
                ? FisHotel_Holidays::merge( FisHotel_Holidays::blocked_raw(), FisHotel_Holidays::window_dates( 'pickup' ) )
                : get_option( 'fishotel_shipping_blacklist', [] );
            self::$rules = new FisHotel_Delivery_Rules( [
                'kind'        => 'pickup',
                'days'        => self::days(),
                'blacklist'   => $blocked,
                'min_advance' => self::notice_days(),
                'max_ahead'   => get_option( 'fishotel_shipping_max_ahead', FisHotel_Delivery_Rules::DEFAULT_MAX_AHEAD ),
                'max_per_day' => 0,
            ], $tz, null );
        }
        return self::$rules;
    }

    /** The pickup rules for what is in the cart now: with the fish notice when it holds a live fish. */
    public static function cart_rules() {
        return self::rules( false, FisHotel_Delivery_Rules::cart_holds_fish() );
    }

    public static function flush() {
        self::$rules      = null;
        self::$fish_rules = null;
        self::$memo  = [];
    }

    public static function register_hooks() {
        foreach ( self::OPTION_NAMES as $option ) {
            add_action( 'add_option_' . $option, [ __CLASS__, 'flush' ] );
            add_action( 'update_option_' . $option, [ __CLASS__, 'flush' ] );
            add_action( 'delete_option_' . $option, [ __CLASS__, 'flush' ] );
        }
    }

    /** The open pickup days: [ 'Y-m-d' => 'Friday, December 4, 2026' ]. */
    public static function available_dates() {
        $out = [];
        foreach ( self::cart_rules()->allowed_dates() as $row ) {
            $out[ $row['date'] ] = $row['long_label'];
        }
        return $out;
    }

    /** Checkout message for a pickup date, or '' when it is fine. */
    public static function date_problem( $date ) {
        if ( '' === (string) $date ) {
            return 'Please select a pickup date.';
        }
        $why = self::cart_rules()->why_not( $date );
        return FisHotel_Delivery_Rules::CODE_OK === $why['code'] ? '' : 'The selected pickup date is not available. ' . $why['message'];
    }

    /* ─────────────────────────────────────────────
     *  The marker
     * ───────────────────────────────────────────── */

    public static function is_pickup_id( $id ) {
        $id = (string) $id;
        foreach ( self::METHOD_IDS as $m ) {
            if ( $id === $m || 0 === strpos( $id, $m . ':' ) ) {
                return true;
            }
        }
        return false;
    }

    private static function as_order( $order ) {
        if ( is_object( $order ) && method_exists( $order, 'get_meta' ) ) {
            return $order;
        }
        if ( is_numeric( $order ) && (int) $order > 0 && function_exists( 'wc_get_order' ) ) {
            $o = wc_get_order( (int) $order );
            return is_object( $o ) && method_exists( $o, 'get_meta' ) ? $o : null;
        }
        return null;
    }

    /** A shipping line on the order is one of WooCommerce's two pickup methods. */
    public static function line_is_pickup( $order ) {
        $order = self::as_order( $order );
        if ( ! $order || ! method_exists( $order, 'get_shipping_methods' ) ) {
            return false;
        }
        foreach ( (array) $order->get_shipping_methods() as $line ) {
            if ( is_object( $line ) && method_exists( $line, 'get_method_id' ) && in_array( (string) $line->get_method_id(), self::METHOD_IDS, true ) ) {
                return true;
            }
        }
        return false;
    }

    /** The contract's read rule: the marker, else a pickup shipping line. */
    public static function is_pickup( $order ) {
        $order = self::as_order( $order );
        if ( ! $order ) {
            return false;
        }
        if ( '1' === (string) $order->get_meta( self::META ) ) {
            return true;
        }
        return self::line_is_pickup( $order );
    }

    /**
     * What Batch acts on: a marked order always; one known only by its line while the switch is on
     * and the theme knows pickups (the same gate as the offer, the tick box and the tidy).
     */
    public static function handles( $order ) {
        $order = self::as_order( $order );
        if ( ! $order ) {
            return false;
        }
        if ( '1' === (string) $order->get_meta( self::META ) ) {
            return true;
        }
        return self::enabled() && self::theme_ready() && self::line_is_pickup( $order );
    }

    /**
     * Money has arrived: Processing or Completed AND WooCommerce has a payment date. Cash on delivery
     * ("Pay at pickup") puts an order in Processing with no payment date: not paid (review: checkout,
     * finding 2). WooCommerce sets the date for a real payment, a $0 order, and when staff set an order
     * Processing or Completed by hand.
     */
    public static function is_paid( $order ) {
        $order = self::as_order( $order );
        if ( ! $order || ! in_array( (string) $order->get_status(), [ 'processing', 'completed' ], true ) ) {
            return false;
        }
        return ! method_exists( $order, 'get_date_paid' ) || null !== $order->get_date_paid();
    }

    /** The pickup day (YYYY-MM-DD) or ''. */
    public static function date( $order ) {
        $order = self::as_order( $order );
        if ( ! $order ) {
            return '';
        }
        $d = trim( (string) $order->get_meta( self::META_DATE ) );
        return FisHotel_Delivery_Rules::is_ymd( $d ) ? $d : '';
    }

    /* ─────────────────────────────────────────────
     *  Who is offered pickup (pure)
     * ───────────────────────────────────────────── */

    /**
     * @param array $f enabled, theme_ready, classic, packages, other_rates, country, state, states,
     *                 supplier_item (product name or ''), host_order (order number or ''),
     *                 inherited_date, open_days
     * @return array{offer:bool,reason:string,line:string}
     */
    public static function decide( array $f ) {
        $no = function ( $reason, $line = '' ) {
            return [ 'offer' => false, 'reason' => $reason, 'line' => $line ];
        };
        if ( empty( $f['enabled'] ) ) {
            return $no( 'off' );
        }
        if ( empty( $f['theme_ready'] ) ) {
            return $no( 'theme' );
        }
        if ( empty( $f['classic'] ) ) {
            return $no( 'block' );
        }
        if ( 1 !== (int) ( $f['packages'] ?? 0 ) ) {
            return $no( 'packages' );
        }
        if ( (int) ( $f['other_rates'] ?? 0 ) < 1 ) {
            return $no( 'no_rate' );
        }
        $states = array_map( 'strtoupper', (array) ( $f['states'] ?? self::DEFAULT_STATES ) );
        if ( 'US' !== strtoupper( (string) ( $f['country'] ?? '' ) ) || ! in_array( strtoupper( trim( (string) ( $f['state'] ?? '' ) ) ), $states, true ) ) {
            return $no( 'region' );
        }
        $item = trim( (string) ( $f['supplier_item'] ?? '' ) );
        if ( '' !== $item ) {
            return $no( 'supplier', sprintf( 'Local pickup isn\'t available while %1$s is in the cart, because our supplier posts it to you. Remove it, finish this order as a pickup, then order %1$s on its own.', $item ) );
        }
        $host = trim( (string) ( $f['host_order'] ?? '' ) );
        if ( '' !== $host || '' !== trim( (string) ( $f['inherited_date'] ?? '' ) ) ) {
            return $no( 'rides', '' !== $host
                ? sprintf( 'This order will travel with your open order #%s, so local pickup isn\'t offered. Contact us if you would rather collect.', $host )
                : 'This order will travel with your open order, so local pickup isn\'t offered. Contact us if you would rather collect.' );
        }
        if ( empty( $f['open_days'] ) ) {
            return $no( 'no_days' );
        }
        return [ 'offer' => true, 'reason' => 'ok', 'line' => '' ];
    }

    /** Plain words for a reason, for the Delivery page. */
    public static function reason_text( $reason ) {
        $map = [
            'ok'       => 'Live — offered at checkout in the five states.',
            'off'      => 'Off — tick to start.',
            'theme'    => 'Waiting for theme 1.33.0 — nothing is offered until the theme is updated.',
            'no_days'  => 'No pickup day is open in the look-ahead — tick at least one pickup day.',
            'block'    => 'Only the classic checkout offers pickup.',
        ];
        return $map[ $reason ] ?? '';
    }

    /** True for a classic cart or checkout request (not the block checkout or the Store API). */
    public static function is_classic() {
        if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
            return false;
        }
        if ( function_exists( 'WC' ) && is_object( WC() ) ) {
            foreach ( [ 'is_store_api_request', 'is_rest_api_request' ] as $m ) {
                if ( method_exists( WC(), $m ) && WC()->$m() ) {
                    return false;
                }
            }
        }
        return true;
    }

    /** The cart line the supplier posts (theme helper), by name, or ''. */
    private static function supplier_item( array $contents ) {
        if ( ! function_exists( 'fishotel_is_ea_fulfilled_product' ) ) {
            return '';
        }
        foreach ( $contents as $item ) {
            $pid = (int) ( $item['product_id'] ?? 0 );
            $vid = (int) ( $item['variation_id'] ?? 0 );
            if ( $pid && fishotel_is_ea_fulfilled_product( $pid, $vid ) ) {
                $p = $item['data'] ?? null;
                return is_object( $p ) && method_exists( $p, 'get_name' ) ? (string) $p->get_name() : 'a supplier-shipped item';
            }
        }
        return '';
    }

    /** The open order this cart rides on for $0 (theme 1.33.0), or null. */
    private static function host_order( array $destination ) {
        if ( ! is_callable( [ 'FisHotel_Checkout_Reuse', 'host_order_for_cart' ] ) ) {
            return null;
        }
        try {
            $o = FisHotel_Checkout_Reuse::host_order_for_cart( $destination );
        } catch ( \Throwable $e ) {
            return null;
        }
        return is_object( $o ) && method_exists( $o, 'get_id' ) ? $o : null;
    }

    /** The destination is one of the pickup states (the only place an open-order look-up or the calendar is worth asking). */
    private static function in_region( array $dest ) {
        return 'US' === strtoupper( (string) ( $dest['country'] ?? '' ) ) && in_array( strtoupper( trim( (string) ( $dest['state'] ?? '' ) ) ), self::states(), true );
    }

    /** decide()'s facts for one WooCommerce shipping package. */
    public static function facts_for_package( array $package ) {
        $rates = isset( $package['rates'] ) && is_array( $package['rates'] ) ? $package['rates'] : [];
        $other = 0;
        foreach ( $rates as $id => $rate ) {
            $mid = is_object( $rate ) && method_exists( $rate, 'get_method_id' ) ? (string) $rate->get_method_id() : '';
            if ( ! self::is_pickup_id( $id ) && ! in_array( $mid, self::METHOD_IDS, true ) ) {
                $other++;
            }
        }
        $dest = isset( $package['destination'] ) && is_array( $package['destination'] ) ? $package['destination'] : [];
        $f    = [
            'enabled'        => self::enabled(),
            'theme_ready'    => self::theme_ready(),
            'classic'        => self::is_classic(),
            'packages'       => (int) ( $package['fishotel_pickup_packages'] ?? 1 ),
            'other_rates'    => $other,
            'country'        => (string) ( $dest['country'] ?? '' ),
            'state'          => (string) ( $dest['state'] ?? '' ),
            'states'         => self::states(),
            'supplier_item'  => '',
            'host_order'     => '',
            'inherited_date' => '',
            'open_days'      => false,
        ];
        if ( ! $f['enabled'] || ! $f['theme_ready'] || ! $f['classic'] || ! self::in_region( $dest ) ) {
            return $f; // nothing else is asked while it cannot be offered (decide() says why)
        }
        $f['supplier_item'] = self::supplier_item( isset( $package['contents'] ) && is_array( $package['contents'] ) ? $package['contents'] : [] );
        $host               = self::host_order( $dest );
        $f['host_order']    = $host ? (string) ( method_exists( $host, 'get_order_number' ) ? $host->get_order_number() : $host->get_id() ) : '';
        if ( null !== self::$inherited ) {
            try {
                $f['inherited_date'] = (string) call_user_func( self::$inherited );
            } catch ( \Throwable $e ) {
                $f['inherited_date'] = '';
            }
        }
        $f['open_days'] = null !== self::cart_rules()->next_available();
        return $f;
    }

    /* ─────────────────────────────────────────────
     *  The two shipping filters
     * ───────────────────────────────────────────── */

    /**
     * woocommerce_cart_shipping_packages, priority 30: tag each package so
     * WooCommerce's per-session rate cache (keyed by a hash of the package)
     * is not reused when a pickup setting or the open-order answer changes.
     */
    public static function filter_packages( $packages ) {
        if ( ! is_array( $packages ) || ! self::enabled() ) {
            return $packages;
        }
        $count = count( $packages );
        foreach ( $packages as $i => $package ) {
            if ( ! is_array( $package ) ) {
                continue;
            }
            $dest    = isset( $package['destination'] ) && is_array( $package['destination'] ) ? $package['destination'] : [];
            $ready   = self::theme_ready();
            $classic = self::is_classic();
            // Only a classic request in one of the five states can be offered pickup: only then is the
            // theme's open-order scan or the calendar asked (review: nothing else changed, finding 5).
            $ask  = $ready && $classic && self::in_region( $dest );
            $host = $ask ? self::host_order( $dest ) : null;
            $packages[ $i ]['fishotel_pickup_packages'] = $count;
            $packages[ $i ]['fishotel_pickup']          = substr( md5( fishotel_pickup_json( [
                'on'      => 1,
                'states'  => self::states(),
                'ready'   => $ready,
                // A Store API request (block checkout, express buttons) must not reuse the rates a classic
                // page stored in the session, or it is offered our pickup rate (review: checkout, finding 1).
                'classic' => $classic,
                'state'   => strtoupper( (string) ( $dest['country'] ?? '' ) . ':' . (string) ( $dest['state'] ?? '' ) ),
                'host'    => $host ? (int) $host->get_id() : 0,
                'days'    => $ask ? null !== self::cart_rules()->next_available() : false,
                'today'   => FisHotel_Delivery_Rules::clock_now()->format( 'Y-m-d' ),
            ] ) ), 0, 12 );
        }
        return $packages;
    }

    /**
     * woocommerce_package_rates, priority 20 (before the theme's $0 rule at 100):
     * while pickup is switched on, every pickup row of the owner's zones goes,
     * and ours is added last when decide() says yes — never the only rate,
     * never the default.
     */
    public static function filter_rates( $rates, $package = [] ) {
        if ( ! is_array( $rates ) || ! self::enabled() ) {
            return $rates;
        }
        foreach ( $rates as $id => $rate ) {
            $mid = is_object( $rate ) && method_exists( $rate, 'get_method_id' ) ? (string) $rate->get_method_id() : '';
            if ( self::is_pickup_id( $id ) || in_array( $mid, self::METHOD_IDS, true ) ) {
                unset( $rates[ $id ] );
            }
        }
        $package          = is_array( $package ) ? $package : [];
        $package['rates'] = $rates;
        if ( self::decide( self::facts_for_package( $package ) )['offer'] && class_exists( 'WC_Shipping_Rate' ) ) {
            $rates[ self::RATE_ID ] = new WC_Shipping_Rate( self::RATE_ID, self::RATE_LABEL, 0, [], self::METHOD_ID, 0, 'none' );
        }
        return $rates;
    }

    /* ─────────────────────────────────────────────
     *  The checkout's state
     * ───────────────────────────────────────────── */

    /** The calculated package 0, or []. */
    public static function package0() {
        if ( ! function_exists( 'WC' ) || ! is_object( WC() ) || ! method_exists( WC(), 'shipping' ) ) {
            return [];
        }
        $packages = WC()->shipping()->get_packages();
        return isset( $packages[0] ) && is_array( $packages[0] ) ? $packages[0] : [];
    }

    /** The method WooCommerce has chosen for package 0 (the truth after it recalculated). */
    public static function chosen() {
        if ( ! function_exists( 'WC' ) || ! is_object( WC() ) || ! isset( WC()->session ) || ! is_object( WC()->session ) ) {
            return '';
        }
        $c = WC()->session->get( 'chosen_shipping_methods' );
        return is_array( $c ) && isset( $c[0] ) ? (string) $c[0] : '';
    }

    public static function chosen_is_pickup() {
        return self::RATE_ID === self::chosen();
    }

    /** The posted shipping_method[0] is exactly Batch's own pickup rate: only a page drawn with pickup on posts it. */
    public static function posted_is_ours( array $post ) {
        $m = isset( $post['shipping_method'] ) ? $post['shipping_method'] : null;
        $v = is_array( $m ) ? ( $m[0] ?? '' ) : $m;
        return is_string( $v ) && self::RATE_ID === $v;
    }

    /** The posted shipping_method[0] is a pickup id. */
    public static function posted_is_pickup( array $post ) {
        $m = $post['shipping_method'] ?? null;
        $v = is_array( $m ) ? ( $m[0] ?? '' ) : $m;
        return is_scalar( $v ) && self::is_pickup_id( (string) $v );
    }

    /**
     * What the date zone at checkout shows: offer (radios), line (a refusal),
     * pickup (pickup chosen and offered), ship_value (the first rate that is
     * not pickup).
     */
    public static function checkout_state() {
        $pkg   = self::package0();
        $rates = isset( $pkg['rates'] ) && is_array( $pkg['rates'] ) ? $pkg['rates'] : [];
        $d     = self::decide( self::facts_for_package( $pkg ) );
        $ship  = '';
        foreach ( $rates as $id => $rate ) {
            if ( ! self::is_pickup_id( $id ) ) {
                $ship = (string) $id;
                break;
            }
        }
        $offered = $d['offer'] && isset( $rates[ self::RATE_ID ] );
        return [
            'offer'      => $offered,
            'line'       => $d['line'],
            'pickup'     => $offered && self::chosen_is_pickup(),
            'ship_value' => $ship,
            'ship_label' => '' !== $ship ? self::rate_label_html( $rates[ $ship ] ) : '',
        ];
    }

    /** "UPS Next Day Air: $59.99" for "Ship to me" (WooCommerce's own label, taxes as the shop shows them), as safe HTML. */
    private static function rate_label_html( $rate ) {
        if ( ! is_object( $rate ) || ! method_exists( $rate, 'get_label' ) ) {
            return '';
        }
        if ( function_exists( 'wc_cart_totals_shipping_method_label' ) ) {
            return wp_kses_post( wc_cart_totals_shipping_method_label( $rate ) );
        }
        return esc_html( (string) $rate->get_label() ) . ': ' . wp_kses_post( wc_price( (float) $rate->get_cost() ) );
    }

    /** The two radio buttons (shipping_method[0]) and the line under them. */
    public static function choice_html( array $state ) {
        $town  = self::town();
        $h     = '<div class="fh-pickup-choice" style="margin:0 0 12px;">';
        $h    .= '<p style="margin:0 0 6px;"><label for="fh-pickup-ship"><input type="radio" id="fh-pickup-ship" class="shipping_method" name="shipping_method[0]" data-index="0" value="' . esc_attr( $state['ship_value'] ) . '"' . ( $state['pickup'] ? '' : ' checked="checked"' ) . '> Ship to me' . ( ! empty( $state['ship_label'] ) ? ' — ' . $state['ship_label'] : '' ) . '</label></p>';
        $h    .= '<p style="margin:0;"><label for="fh-pickup-collect"><input type="radio" id="fh-pickup-collect" class="shipping_method" name="shipping_method[0]" data-index="0" value="' . esc_attr( self::RATE_ID ) . '"' . ( $state['pickup'] ? ' checked="checked"' : '' ) . '> '
            . esc_html( '' !== $town ? 'Local pickup in ' . $town . ' — free' : 'Local pickup — free' ) . '</label></p>';
        $h    .= '</div>';
        return $h;
    }

    /** Under the choice once pickup is chosen: the hours (not private) and where the address comes. */
    public static function chosen_html() {
        $hours = self::hours();
        $h     = '<p class="fh-pickup-hours" style="margin:0 0 10px;">';
        if ( '' !== $hours ) {
            $h .= '<strong>' . esc_html( 'Pickup hours: ' . $hours ) . '</strong><br>';
        }
        $h .= esc_html( 'The address comes with your order confirmation.' ) . '</p>';
        return $h;
    }

    /** The pickup date select inside #fishotel-shipping-date-field. */
    public static function date_field_html( $selected ) {
        $dates = self::available_dates();
        if ( ! $dates ) {
            return '<div id="fishotel-shipping-date-field"><p style="color:#e74c3c;font-weight:700;">No pickup days are open right now. Please choose Ship to me or contact us.</p></div>';
        }
        ob_start();
        echo '<div id="fishotel-shipping-date-field">';
        woocommerce_form_field( 'fishotel_shipping_date', [
            'type'     => 'select',
            'class'    => [ 'form-row-wide' ],
            'label'    => 'Pickup date',
            'required' => true,
            'options'  => array_merge( [ '' => '— Choose a pickup date —' ], $dates ),
        ], isset( $dates[ $selected ] ) ? $selected : '' );
        echo '</div>';
        return (string) ob_get_clean();
    }

    /** The date posted inside the checkout refresh (post_data), or ''. */
    public static function refresh_posted_date( array $post ) {
        if ( empty( $post['post_data'] ) || ! is_string( $post['post_data'] ) ) {
            return '';
        }
        $vars = [];
        parse_str( $post['post_data'], $vars );
        $d = isset( $vars['fishotel_shipping_date'] ) && is_string( $vars['fishotel_shipping_date'] ) ? trim( $vars['fishotel_shipping_date'] ) : '';
        return FisHotel_Delivery_Rules::is_ymd( $d ) ? $d : '';
    }

    /* ─────────────────────────────────────────────
     *  Saving
     * ───────────────────────────────────────────── */

    /** Write the pickup branch on an order object (not saved): marker, day, never a delivery date. */
    public static function write_pickup( $order, $date ) {
        $order->update_meta_data( self::META, '1' );
        if ( FisHotel_Delivery_Rules::is_ymd( (string) $date ) ) {
            $order->update_meta_data( self::META_DATE, (string) $date );
        }
        $order->delete_meta_data( self::META_DELIVERY );
    }

    /** The shipped branch: a shipped order never carries the two pickup keys. */
    public static function clear_pickup( $order ) {
        $had = false;
        foreach ( [ self::META, self::META_DATE ] as $k ) {
            if ( ( method_exists( $order, 'meta_exists' ) && $order->meta_exists( $k ) ) || '' !== (string) $order->get_meta( $k ) ) {
                $order->delete_meta_data( $k );
                $had = true;
            }
        }
        return $had;
    }

    /** Admin e-mail for a pickup held for a missing day. */
    public static function hold_missing_date( $order, $context ) {
        self::write_pickup( $order, '' ); // marked, so it is in the list's "No day chosen" whatever way it came
        $order->set_status( 'on-hold', 'FISHOTEL: Local pickup held automatically — no pickup date. Please contact the customer and set the pickup day, then take the order off hold.' );
        $order->save();
        wp_mail(
            get_option( 'admin_email' ),
            '[FisHotel] Order #' . $order->get_order_number() . ' held — missing pickup date',
            'Order #' . $order->get_order_number() . ' is a local pickup but has no pickup date (' . $context . ").\n"
            . "It has been placed on-hold. Please set the pickup day in the order's date box, then take the order off hold.\n\n"
            . FisHotel_Order_Meta::edit_url( $order )
        );
    }

    /** A pickup paid when its day has passed or is inside the notice: a note and an admin e-mail, no hold. */
    public static function note_paid_late( $order, $date ) {
        $today    = FisHotel_Delivery_Rules::clock_now()->format( 'Y-m-d' );
        $earliest = FisHotel_Holidays::add_days( $today, self::notice_days() );
        if ( '' === $date || $date >= $earliest ) {
            return false;
        }
        $shown = FisHotel_US_Dates::show( $date );
        $order->add_order_note( 'FISHOTEL NOTICE: this local pickup was paid late — its pickup day (' . $shown . ') has passed or is too soon. Confirm the pickup day with the customer.' );
        wp_mail(
            get_option( 'admin_email' ),
            '[FisHotel] Order #' . $order->get_order_number() . ' paid late — confirm the pickup day with the customer',
            'Order #' . $order->get_order_number() . ' is a local pickup for ' . $shown . ". Its payment arrived when that day had passed or was too soon.\n"
            . "Please confirm the pickup day with the customer and change it in the order's date box if needed.\n\n"
            . FisHotel_Order_Meta::edit_url( $order )
        );
        return true;
    }

    /* ─────────────────────────────────────────────
     *  What the customer reads
     * ───────────────────────────────────────────── */

    /** "Saturday, December 5, 2026" for a pickup day. */
    public static function day_label( $ymd, $format = FisHotel_Delivery_Rules::LABEL_LONG ) {
        $d = FisHotel_Delivery_Rules::is_ymd( (string) $ymd ) ? DateTimeImmutable::createFromFormat( '!Y-m-d', $ymd, new DateTimeZone( 'UTC' ) ) : null;
        return $d ? $d->format( $format ) : '';
    }

    /**
     * The customer block's lines (plain text). $where: page | email | admin_email.
     * The street address only on a paid (Processing / Completed) pickup;
     * never at checkout.
     *
     * @return string[] empty when the order is not a pickup
     */
    public static function customer_lines( $order, $where = 'page', $email_id = '', $partial_refund = false ) {
        if ( ! self::handles( $order ) ) {
            return [];
        }
        $date   = self::date( $order );
        $day    = '' !== $date ? self::day_label( $date ) : 'day not chosen yet';
        $status = (string) $order->get_status();
        $hours  = self::hours();
        if ( 'admin_email' === $where ) {
            $lines = [ 'LOCAL PICKUP — ' . ( '' !== $date ? self::day_label( $date, 'l, F j' ) : 'no day chosen' ) ];
            $lines[] = '' !== $hours ? 'Pickup hours: ' . $hours : 'Agree a time with this customer.';
            return $lines;
        }
        // Cancelled, or refunded in full (the refund e-mail is drawn while the order still reads
        // Processing): nothing about coming and no address. Collected before that: nothing at all.
        $gone = in_array( $status, [ 'cancelled', 'refunded' ], true ) || 'customer_cancelled_order' === $email_id
            || ( 'customer_refunded_order' === $email_id && ! $partial_refund );
        if ( $gone ) {
            $collected = 'completed' === $status || ( method_exists( $order, 'get_date_completed' ) && null !== $order->get_date_completed() );
            return $collected ? [] : [ self::LINE_CANCELLED ];
        }
        if ( 'completed' === $status || 'customer_completed_order' === $email_id ) {
            return [ self::LINE_PICKED_UP ];
        }
        $lines = [ 'Local pickup — ' . $day ];
        if ( '' !== $hours ) {
            $lines[] = 'Pickup hours: ' . $hours;
        }
        $paid = self::is_paid( $order ) && 'customer_on_hold_order' !== $email_id;
        if ( $paid ) {
            $address = self::address();
            if ( '' !== $address ) {
                $lines[] = 'Address: ' . preg_replace( '/\s*\R\s*/', ', ', $address );
            }
            $notes = self::notes();
            if ( '' !== $notes ) {
                $lines[] = $notes;
            }
        } else {
            $lines[] = self::LINE_UNPAID;
        }
        $lines[] = 'page' === $where ? self::LINE_LATE_PAGE : self::LINE_LATE;
        return $lines;
    }

    /** The lines as HTML (escaped) or plain text. */
    public static function render_lines( array $lines, $plain = false ) {
        if ( ! $lines ) {
            return '';
        }
        if ( $plain ) {
            return "\n" . implode( "\n", $lines ) . "\n\n";
        }
        $h = '<section class="fh-pickup-block" style="margin:0 0 20px;padding:12px 16px;border:1px solid #d4a574;border-radius:6px;">';
        foreach ( $lines as $i => $line ) {
            $h .= 0 === $i ? '<h2 style="margin:0 0 6px;font-size:1.1em;">' . esc_html( $line ) . '</h2>' : '<p style="margin:0 0 4px;">' . esc_html( $line ) . '</p>';
        }
        return $h . '</section>';
    }

    /** woocommerce_order_details_before_order_table (order received page, My Account → the order). */
    public static function order_page_block( $order ) {
        echo self::render_lines( self::customer_lines( $order, 'page' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside
    }

    /** woocommerce_email_after_order_table, HTML and plain. */
    public static function email_block( $order, $sent_to_admin = false, $plain_text = false, $email = null ) {
        $id      = is_object( $email ) && isset( $email->id ) ? (string) $email->id : '';
        $partial = is_object( $email ) && ! empty( $email->partial_refund );
        echo self::render_lines( self::customer_lines( $order, $sent_to_admin ? 'admin_email' : 'email', $id, $partial ), (bool) $plain_text ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside
    }

    /** The completed e-mail's subject for a pickup ("…is on its way!" otherwise). */
    public static function completed_subject( $subject, $order = null ) {
        if ( ! is_object( $order ) || ! self::handles( $order ) ) {
            return $subject;
        }
        $site = function_exists( 'wp_specialchars_decode' ) ? wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) : get_bloginfo( 'name' );
        return sprintf( 'Your %s order #%s was picked up', $site, $order->get_order_number() );
    }

    public static function completed_heading( $heading, $order = null ) {
        if ( ! is_object( $order ) || ! self::handles( $order ) ) {
            return $heading;
        }
        return 'Thanks for coming by';
    }
}

if ( ! function_exists( 'fishotel_pickup_json' ) ) {
    /** json_encode for a hash key (wp_json_encode when WordPress is loaded). */
    function fishotel_pickup_json( $data ) {
        return function_exists( 'wp_json_encode' ) ? (string) wp_json_encode( $data ) : (string) json_encode( $data );
    }
}

if ( ! function_exists( 'fishotel_is_pickup_order' ) ) {
    /**
     * The shared contract: is this order a local pickup? The marker always; a bare Local pickup
     * shipping line only while pickup is switched on and the theme is ready — what Batch itself acts
     * on (handles()), so the theme and Misc never treat an order as a pickup that Batch ships.
     */
    function fishotel_is_pickup_order( $order ) {
        return FisHotel_Pickup::handles( $order );
    }
}

if ( ! function_exists( 'fishotel_pickup_date' ) ) {
    /** The shared contract: the pickup day, YYYY-MM-DD, or ''. */
    function fishotel_pickup_date( $order ) {
        return FisHotel_Pickup::date( $order );
    }
}

if ( ! function_exists( 'fishotel_pickup_rules' ) ) {
    /** The shared contract: the pickup-date rules (a FisHotel_Delivery_Rules of kind pickup). */
    function fishotel_pickup_rules( $fresh = false ) {
        return FisHotel_Pickup::rules( $fresh );
    }
}
