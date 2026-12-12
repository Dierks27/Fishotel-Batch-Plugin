<?php
/**
 * FisHotel Holidays (10.39) — the days UPS does not work, closed by rule every
 * year, so nobody has to type them into Blocked Dates.
 *
 * THE RULE (UPS's own holiday list, ups.com/holidays, as published for 2026):
 *   UPS has no pickup and no delivery on New Year's Day (January 1), Memorial
 *   Day (last Monday of May), Independence Day (July 4), Labor Day (first
 *   Monday of September), Thanksgiving Day (fourth Thursday of November) and
 *   Christmas Day (December 25). When January 1, July 4 or December 25 falls
 *   on a Sunday the Monday after is closed as well; a Saturday holiday is NOT
 *   moved to the Friday (UPS works that Friday). Easter Sunday is listed so
 *   the rule is complete (a Sunday is never a delivery or pickup day here).
 *   Christmas Eve and New Year's Eve: limited service only (air, by
 *   arrangement; no normal pickup) — closed by default. The day after
 *   Thanksgiving is a normal UPS day — listed, open by default.
 *
 * WHAT "CLOSED" MEANS. A closed holiday is not offered as a delivery date and
 * not offered as a pickup date, exactly like a date on the owner's Blocked
 * Dates list. The shop ships overnight (FisHotel_Ship_Day::ship_date_for():
 * the box leaves the calendar day before it arrives, with no holiday or
 * weekend awareness), so a DELIVERY on the day after a UPS no-pickup day is
 * impossible too: the box could not leave. That day closes delivery only (the
 * shop is open; a pickup is fine). Each holiday is one tick box, the day-after
 * rule is one tick box and the whole part has one master tick box; all on by
 * default because the owner asked for it.
 *
 * ONE PLACE EVERY READER AGREES. The checkout (FisHotel_Delivery_Rules), the
 * theme's own date change (inc/customer/shipping-days-helper.php) and every
 * other reader read the option fishotel_shipping_blacklist. This class filters
 * that option's VALUE (option_ and default_option_ filters) to add the closed
 * delivery dates of the next months, so they all refuse the same days without
 * a change of their own. What is STORED is never touched: it stays the owner's
 * own list (blocked_raw() / save_blocked_raw() read and write it past the
 * filter, and the Delivery page uses them). The pickup rules take the owner's
 * list plus the pickup-closed dates (no day-after) — FisHotel_Pickup.
 *
 * Orders already placed for such a day are never changed: the settings page
 * lists them (orders_on_closed_days()) so the owner can deal with them.
 *
 * All dates are calendar days in the site's time zone. Pure parts need no
 * WordPress (tests/holidays-test.php).
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class FisHotel_Holidays {

    const OPTION         = 'fishotel_holidays';
    const BLOCKED_OPTION = 'fishotel_shipping_blacklist';

    /** How far past the look-ahead the option filter adds dates (a page left open, a slow payment). */
    const EXTRA_DAYS = 31;

    const NOTE = 'UPS publishes its holiday list each year at ups.com/holidays; these rules follow the 2026 list.';

    /** @var bool true while blocked_raw() / save_blocked_raw() read the stored list */
    private static $raw = false;
    /** @var array memo for the option filter: key => dates */
    private static $memo = [];

    /**
     * Every holiday, in the order the settings page lists them.
     * rule: fixed (month, day) | easter | last_monday (month) | nth (month, weekday 1=Mon..7=Sun, n)
     * sunday_to_monday: a Sunday date is also kept on the Monday after.
     * ups_closed: UPS does not collect that day (so the next day closes delivery).
     */
    public static function definitions() {
        return [
            'new_years_day'          => [ 'label' => 'New Year\'s Day', 'when' => 'January 1', 'rule' => [ 'fixed', 1, 1 ], 'sunday_to_monday' => true, 'ups_closed' => true, 'default' => true ],
            'easter'                 => [ 'label' => 'Easter Sunday', 'when' => 'a Sunday', 'rule' => [ 'easter' ], 'sunday_to_monday' => false, 'ups_closed' => false, 'default' => true ],
            'memorial_day'           => [ 'label' => 'Memorial Day', 'when' => 'last Monday of May', 'rule' => [ 'last_monday', 5 ], 'sunday_to_monday' => false, 'ups_closed' => true, 'default' => true ],
            'independence_day'       => [ 'label' => 'Independence Day', 'when' => 'July 4', 'rule' => [ 'fixed', 7, 4 ], 'sunday_to_monday' => true, 'ups_closed' => true, 'default' => true ],
            'labor_day'              => [ 'label' => 'Labor Day', 'when' => 'first Monday of September', 'rule' => [ 'nth', 9, 1, 1 ], 'sunday_to_monday' => false, 'ups_closed' => true, 'default' => true ],
            'thanksgiving'           => [ 'label' => 'Thanksgiving Day', 'when' => 'fourth Thursday of November', 'rule' => [ 'nth', 11, 4, 4 ], 'sunday_to_monday' => false, 'ups_closed' => true, 'default' => true ],
            'day_after_thanksgiving' => [ 'label' => 'Day after Thanksgiving', 'when' => 'a normal UPS day', 'rule' => [ 'nth_plus', 11, 4, 4, 1 ], 'sunday_to_monday' => false, 'ups_closed' => false, 'default' => false ],
            'christmas_eve'          => [ 'label' => 'Christmas Eve', 'when' => 'December 24 — UPS limited service, no regular UPS collection', 'rule' => [ 'fixed', 12, 24 ], 'sunday_to_monday' => false, 'ups_closed' => true, 'default' => true ],
            'christmas_day'          => [ 'label' => 'Christmas Day', 'when' => 'December 25', 'rule' => [ 'fixed', 12, 25 ], 'sunday_to_monday' => true, 'ups_closed' => true, 'default' => true ],
            'new_years_eve'          => [ 'label' => 'New Year\'s Eve', 'when' => 'December 31 — UPS limited service, no regular UPS collection', 'rule' => [ 'fixed', 12, 31 ], 'sunday_to_monday' => false, 'ups_closed' => true, 'default' => true ],
        ];
    }

    /* ─────────────────────────────────────────────
     *  The rule (pure)
     * ───────────────────────────────────────────── */

    /** The holiday's own date in a year, Y-m-d, or '' for an unknown holiday. */
    public static function date_for( $key, $year ) {
        $defs = self::definitions();
        if ( ! isset( $defs[ $key ] ) ) {
            return '';
        }
        $year = (int) $year;
        $rule = $defs[ $key ]['rule'];
        switch ( $rule[0] ) {
            case 'fixed':
                return sprintf( '%04d-%02d-%02d', $year, $rule[1], $rule[2] );
            case 'easter':
                return self::easter( $year );
            case 'last_monday':
                $last = new DateTimeImmutable( sprintf( '%04d-%02d-01', $year, $rule[1] ), new DateTimeZone( 'UTC' ) );
                $last = $last->modify( 'last day of this month' );
                $back = ( (int) $last->format( 'N' ) - 1 + 7 ) % 7;
                return $last->modify( '-' . $back . ' days' )->format( 'Y-m-d' );
            case 'nth':
            case 'nth_plus':
                $first = new DateTimeImmutable( sprintf( '%04d-%02d-01', $year, $rule[1] ), new DateTimeZone( 'UTC' ) );
                $ahead = ( $rule[2] - (int) $first->format( 'N' ) + 7 ) % 7;
                $day   = $first->modify( '+' . ( $ahead + 7 * ( $rule[3] - 1 ) + ( 'nth_plus' === $rule[0] ? $rule[4] : 0 ) ) . ' days' );
                return $day->format( 'Y-m-d' );
        }
        return '';
    }

    /** The Monday a Sunday January 1 / July 4 / December 25 is also kept on, or ''. */
    public static function observed_for( $key, $year ) {
        $defs = self::definitions();
        if ( empty( $defs[ $key ]['sunday_to_monday'] ) ) {
            return '';
        }
        $date = self::date_for( $key, $year );
        $d    = DateTimeImmutable::createFromFormat( '!Y-m-d', $date, new DateTimeZone( 'UTC' ) );
        if ( ! $d || '7' !== $d->format( 'N' ) ) {
            return '';
        }
        return $d->modify( '+1 day' )->format( 'Y-m-d' );
    }

    /** Easter Sunday (Gregorian, anonymous algorithm). */
    private static function easter( $year ) {
        $a = $year % 19;
        $b = intdiv( $year, 100 );
        $c = $year % 100;
        $d = intdiv( $b, 4 );
        $e = $b % 4;
        $f = intdiv( $b + 8, 25 );
        $g = intdiv( $b - $f + 1, 3 );
        $h = ( 19 * $a + $b - $d - $g + 15 ) % 30;
        $i = intdiv( $c, 4 );
        $k = $c % 4;
        $l = ( 32 + 2 * $e + 2 * $i - $h - $k ) % 7;
        $m = intdiv( $a + 11 * $h + 22 * $l, 451 );
        $month = intdiv( $h + $l - 7 * $m + 114, 31 );
        $day   = ( ( $h + $l - 7 * $m + 114 ) % 31 ) + 1;
        return sprintf( '%04d-%02d-%02d', $year, $month, $day );
    }

    /** Settings with nothing saved: everything the owner asked for is closed. */
    public static function defaults() {
        $closed = [];
        foreach ( self::definitions() as $key => $def ) {
            $closed[ $key ] = (bool) $def['default'];
        }
        return [ 'enabled' => true, 'day_after' => true, 'closed' => $closed ];
    }

    /** Saved settings → canonical booleans; junk or nothing gives the defaults. */
    public static function normalize( $raw ) {
        $out = self::defaults();
        if ( ! is_array( $raw ) ) {
            return $out;
        }
        if ( array_key_exists( 'enabled', $raw ) ) {
            $out['enabled'] = self::truthy( $raw['enabled'] );
        }
        if ( array_key_exists( 'day_after', $raw ) ) {
            $out['day_after'] = self::truthy( $raw['day_after'] );
        }
        if ( isset( $raw['closed'] ) && is_array( $raw['closed'] ) ) {
            foreach ( $out['closed'] as $key => $default ) {
                if ( array_key_exists( $key, $raw['closed'] ) ) {
                    $out['closed'][ $key ] = self::truthy( $raw['closed'][ $key ] );
                }
            }
        }
        return $out;
    }

    private static function truthy( $v ) {
        return true === $v || 1 === $v || '1' === $v || 'yes' === $v || 'on' === $v;
    }

    /**
     * Every closed date from $from to $to (Y-m-d, inclusive) with its reason.
     * $kind 'pickup': the holidays only. 'delivery': also the day after each
     * closed UPS no-pickup day (when that tick box is on).
     *
     * @return array<string,array{reason:string,closes:string,key:string}> sorted by date
     */
    public static function closed_map( array $settings, $from, $to, $kind = 'delivery' ) {
        $s = self::normalize( $settings );
        if ( ! $s['enabled'] || ! self::is_ymd( $from ) || ! self::is_ymd( $to ) || $from > $to ) {
            return [];
        }
        $defs    = self::definitions();
        $holiday = [];
        $after   = [];
        for ( $y = (int) substr( $from, 0, 4 ) - 1; $y <= (int) substr( $to, 0, 4 ); $y++ ) {
            foreach ( $defs as $key => $def ) {
                if ( empty( $s['closed'][ $key ] ) ) {
                    continue;
                }
                $days = [ self::date_for( $key, $y ) => $def['label'] ];
                $obs  = self::observed_for( $key, $y );
                if ( '' !== $obs ) {
                    $days[ $obs ] = $def['label'] . ' (kept on the Monday: UPS is closed)';
                }
                foreach ( $days as $date => $reason ) {
                    $holiday[ $date ] = [ 'reason' => $reason, 'closes' => 'both', 'key' => $key ];
                    if ( $def['ups_closed'] && $s['day_after'] && 'delivery' === $kind ) {
                        $next = self::add_days( $date, 1 );
                        if ( ! isset( $after[ $next ] ) ) {
                            $after[ $next ] = [ 'reason' => 'the day after ' . $def['label'] . ': UPS does not collect on the holiday', 'closes' => 'delivery', 'key' => $key ];
                        }
                    }
                }
            }
        }
        $map = $after;
        foreach ( $holiday as $date => $row ) {
            $map[ $date ] = $row; // the holiday itself wins over "the day after"
        }
        $out = [];
        foreach ( $map as $date => $row ) {
            if ( $date >= $from && $date <= $to ) {
                $out[ $date ] = $row;
            }
        }
        ksort( $out );
        return $out;
    }

    /** The closed dates only (see closed_map()). */
    public static function dates( array $settings, $from, $to, $kind = 'delivery' ) {
        return array_keys( self::closed_map( $settings, $from, $to, $kind ) );
    }

    /** The next date a holiday falls on, on or after $from_ymd. */
    public static function next_date( $key, $from_ymd ) {
        $year = (int) substr( (string) $from_ymd, 0, 4 );
        $d    = self::date_for( $key, $year );
        if ( '' !== $d && $d < $from_ymd ) {
            $d = self::date_for( $key, $year + 1 );
        }
        return $d;
    }

    /** Two date lists as one: valid Y-m-d only, each once, in date order. */
    public static function merge( $a, $b ) {
        $out = [];
        foreach ( array_merge( is_array( $a ) ? array_values( $a ) : [], is_array( $b ) ? array_values( $b ) : [] ) as $d ) {
            $d = is_scalar( $d ) ? trim( (string) $d ) : '';
            if ( self::is_ymd( $d ) ) {
                $out[ $d ] = true;
            }
        }
        $out = array_keys( $out );
        sort( $out );
        return $out;
    }

    public static function is_ymd( $ymd ) {
        if ( ! is_string( $ymd ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $ymd, $m ) ) {
            return false;
        }
        return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
    }

    public static function add_days( $ymd, $n ) {
        $d = DateTimeImmutable::createFromFormat( '!Y-m-d', $ymd, new DateTimeZone( 'UTC' ) );
        return $d ? $d->modify( ( $n >= 0 ? '+' : '' ) . (int) $n . ' days' )->format( 'Y-m-d' ) : '';
    }

    /** "Fri Dec 25" for a Y-m-d. */
    public static function short_label( $ymd ) {
        $d = DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $ymd, new DateTimeZone( 'UTC' ) );
        return $d ? $d->format( 'D M j' ) : (string) $ymd;
    }

    /* ─────────────────────────────────────────────
     *  WordPress ends
     * ───────────────────────────────────────────── */

    /** The saved settings. */
    public static function settings() {
        return self::normalize( function_exists( 'get_option' ) ? get_option( self::OPTION, null ) : null );
    }

    /** Today in the site zone (the delivery rules' clock when a test holds it). */
    public static function today() {
        if ( class_exists( 'FisHotel_Delivery_Rules' ) && method_exists( 'FisHotel_Delivery_Rules', 'clock_now' ) ) {
            return FisHotel_Delivery_Rules::clock_now()->format( 'Y-m-d' );
        }
        $tz = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'America/Chicago' );
        return ( new DateTimeImmutable( 'now', $tz ) )->format( 'Y-m-d' );
    }

    /** The checkout's look-ahead (days), as the delivery rules read it. */
    public static function look_ahead() {
        $n = function_exists( 'get_option' ) ? (int) get_option( 'fishotel_shipping_max_ahead', 30 ) : 30;
        return max( 1, $n );
    }

    /** The closed dates of the window every reader looks at: today to the look-ahead and a month more. */
    public static function window_dates( $kind ) {
        $s = self::settings();
        if ( ! $s['enabled'] ) {
            return [];
        }
        $from = self::today();
        $to   = self::add_days( $from, self::look_ahead() + self::EXTRA_DAYS );
        $key  = $kind . '|' . $from . '|' . $to . '|' . md5( serialize( $s ) );
        if ( ! isset( self::$memo[ $key ] ) ) {
            self::$memo[ $key ] = self::dates( $s, $from, $to, $kind );
        }
        return self::$memo[ $key ];
    }

    public static function flush() {
        self::$memo = [];
    }

    /** Hook the option filters and the cache resets. Called once from the main plugin file. */
    public static function register_hooks() {
        if ( ! function_exists( 'add_filter' ) ) {
            return;
        }
        add_filter( 'option_' . self::BLOCKED_OPTION, [ __CLASS__, 'filter_blocked' ], 10, 1 );
        add_filter( 'default_option_' . self::BLOCKED_OPTION, [ __CLASS__, 'filter_blocked_default' ], 10, 1 );
        foreach ( [ 'add_option_', 'update_option_', 'delete_option_' ] as $prefix ) {
            add_action( $prefix . self::OPTION, [ __CLASS__, 'settings_changed' ] );
            add_action( $prefix . self::BLOCKED_OPTION, [ __CLASS__, 'settings_changed' ] );
        }
    }

    /** The holiday settings or the owner's list changed: rebuild the rules on next use. */
    public static function settings_changed() {
        self::flush();
        if ( class_exists( 'FisHotel_Delivery_Rules' ) ) {
            FisHotel_Delivery_Rules::reset_shared();
        }
        if ( class_exists( 'FisHotel_Pickup' ) ) {
            FisHotel_Pickup::flush();
        }
    }

    /** option_fishotel_shipping_blacklist: the owner's dates plus the closed delivery dates. */
    public static function filter_blocked( $value ) {
        if ( self::$raw ) {
            return $value;
        }
        $extra = self::window_dates( 'delivery' );
        if ( ! $extra ) {
            return $value;
        }
        return self::merge( is_array( $value ) ? $value : [], $extra );
    }

    /** default_option_fishotel_shipping_blacklist: never saved — the caller's default plus the closed dates. */
    public static function filter_blocked_default( $default ) {
        if ( self::$raw ) {
            return $default;
        }
        $extra = self::window_dates( 'delivery' );
        if ( ! $extra ) {
            return $default;
        }
        return self::merge( is_array( $default ) ? $default : [], $extra );
    }

    /** The owner's own Blocked Dates, as stored (no holiday in it). */
    public static function blocked_raw() {
        if ( ! function_exists( 'get_option' ) ) {
            return [];
        }
        self::$raw = true;
        try {
            $v = get_option( self::BLOCKED_OPTION, [] );
        } finally {
            self::$raw = false;
        }
        return is_array( $v ) ? array_values( $v ) : [];
    }

    /** Store the owner's own Blocked Dates (never a holiday). */
    public static function save_blocked_raw( array $dates ) {
        self::$raw = true;
        try {
            $r = update_option( self::BLOCKED_OPTION, array_values( $dates ) );
        } finally {
            self::$raw = false;
        }
        return $r;
    }

    /**
     * The Holidays part of the Delivery form, checked. null when the form did
     * not carry the part (a page left open from before the update).
     */
    public static function from_post( array $post ) {
        if ( empty( $post['holidays_present'] ) ) {
            return null;
        }
        $ticked = isset( $post['holidays_closed'] ) && is_array( $post['holidays_closed'] ) ? array_map( 'strval', $post['holidays_closed'] ) : [];
        $closed = [];
        foreach ( array_keys( self::definitions() ) as $key ) {
            $closed[ $key ] = in_array( $key, $ticked, true );
        }
        return [
            'enabled'   => ! empty( $post['holidays_enabled'] ),
            'day_after' => ! empty( $post['holidays_day_after'] ),
            'closed'    => $closed,
        ];
    }

    /** Save the Holidays part when it was posted. True when written. */
    public static function save_from_post( array $post ) {
        $s = self::from_post( $post );
        if ( null === $s ) {
            return false;
        }
        $store = [ 'enabled' => $s['enabled'] ? '1' : '0', 'day_after' => $s['day_after'] ? '1' : '0', 'closed' => [] ];
        foreach ( $s['closed'] as $key => $on ) {
            $store['closed'][ $key ] = $on ? '1' : '0';
        }
        update_option( self::OPTION, $store );
        self::settings_changed();
        return true;
    }

    /**
     * Every closed date from $from for $days days, for the read-only list:
     * holidays, the day after, and the owner's own blocked dates.
     *
     * @return array<int,array{date:string,text:string,closes:string}>
     */
    public static function window_rows( array $settings, array $blocked_raw, $from, $days ) {
        $to   = self::add_days( $from, (int) $days );
        $map  = self::closed_map( $settings, $from, $to, 'delivery' );
        $own  = [];
        foreach ( self::merge( $blocked_raw, [] ) as $d ) {
            if ( $d >= $from && $d <= $to ) {
                $own[ $d ] = true;
            }
        }
        $all = array_unique( array_merge( array_keys( $map ), array_keys( $own ) ) );
        sort( $all );
        $rows = [];
        foreach ( $all as $d ) {
            $mine = isset( $own[ $d ] );
            if ( isset( $map[ $d ] ) ) {
                $text   = $map[ $d ]['reason'] . ( $mine ? ' (also your blocked date)' : '' );
                $closes = $mine ? 'both' : $map[ $d ]['closes'];
            } else {
                $text   = 'your blocked date';
                $closes = 'both';
            }
            $rows[] = [ 'date' => $d, 'text' => self::short_label( $d ) . ' — ' . $text, 'closes' => $closes ];
        }
        return $rows;
    }

    /**
     * The words for one delivery date in the Delivery page's "Next 30 days" table: the holiday
     * (or "the day after …") that closes it, or '' when the owner blocked it by hand (the table
     * keeps "blocked date") or nothing here closes it.
     */
    public static function table_reason( array $settings, array $blocked_raw, $ymd ) {
        if ( ! self::is_ymd( $ymd ) || in_array( $ymd, self::merge( $blocked_raw, [] ), true ) ) {
            return '';
        }
        $map = self::closed_map( $settings, $ymd, $ymd, 'delivery' );
        return isset( $map[ $ymd ] ) ? (string) $map[ $ymd ]['reason'] : '';
    }

    /**
     * Open orders (Processing, On hold) already placed for a day a holiday
     * closes, in the window. Listed only; nothing is written.
     *
     * @return array<int,array{id:int,text:string,url:string}>
     */
    public static function orders_on_closed_days( $from, $days ) {
        if ( ! class_exists( 'FisHotel_Order_Meta' ) ) {
            return [];
        }
        $s   = self::settings();
        $to  = self::add_days( $from, (int) $days );
        $del = self::closed_map( $s, $from, $to, 'delivery' );
        $pu  = self::closed_map( $s, $from, $to, 'pickup' );
        if ( ! $del && ! $pu ) {
            return [];
        }
        $out  = [];
        $seen = [];
        $ways = [
            [ '_fishotel_shipping_date', 'delivery', $del ],
            [ '_fishotel_pickup_date', 'pickup', $pu ],
        ];
        $found = [];
        foreach ( $ways as $way ) {
            $orders = FisHotel_Order_Meta::query( [ 'status' => [ 'processing', 'on-hold' ], 'limit' => -1 ], [ [ 'key' => $way[0], 'compare' => 'EXISTS' ] ] );
            foreach ( $orders as $order ) {
                $date = trim( (string) $order->get_meta( $way[0] ) );
                if ( ! isset( $way[2][ $date ] ) || isset( $seen[ $order->get_id() ] ) ) {
                    continue;
                }
                $seen[ $order->get_id() ] = true;
                $found[]                  = [
                    'id'   => (int) $order->get_id(),
                    'text' => 'Order #' . $order->get_order_number() . ' — ' . $way[1] . ' on ' . self::short_label( $date ) . ' (' . $way[2][ $date ]['reason'] . ')',
                    'url'  => FisHotel_Order_Meta::edit_url( $order ),
                ];
            }
        }
        usort( $found, function ( $a, $b ) { return $a['id'] <=> $b['id']; } );
        return $found;
    }

    /** The Holidays part of the Delivery page (inside its form). */
    public static function settings_html() {
        $s     = self::settings();
        $today = self::today();
        $ahead = self::look_ahead();
        $h  = '<hr style="border-color:#444;margin:20px 0;">';
        $h .= '<h3 id="fishotel-holidays" style="color:#2986cc;margin:0 0 6px;font-size:1em;text-transform:uppercase;letter-spacing:1px;">&#127876; Holidays</h3>'; // id: the Misc "Where is it?" box links here (10.41)
        $h .= '<input type="hidden" name="holidays_present" value="1">';
        $h .= '<p style="color:#aaa;font-size:12px;margin:0 0 10px;">Closed days come back every year by themselves; nobody types dates. A ticked holiday is not offered for delivery or for pickup.</p>';
        $h .= '<label style="color:#ddd;font-size:13px;display:flex;align-items:center;gap:6px;margin-bottom:10px;font-weight:700;"><input type="checkbox" name="holidays_enabled" value="1"' . ( $s['enabled'] ? ' checked' : '' ) . '> Close on these holidays</label>';
        $h .= '<div style="display:flex;flex-direction:column;gap:4px;margin:0 0 10px 22px;">';
        foreach ( self::definitions() as $key => $def ) {
            $next = self::next_date( $key, $today );
            $h   .= '<label style="color:#ddd;font-size:13px;display:flex;align-items:center;gap:6px;"><input type="checkbox" name="holidays_closed[]" value="' . esc_attr( $key ) . '"' . ( ! empty( $s['closed'][ $key ] ) ? ' checked' : '' ) . '> '
                . esc_html( $def['label'] ) . ' <span style="color:#888;font-size:12px;">(' . esc_html( $def['when'] ) . ') — next: ' . esc_html( self::short_label( $next ) . ', ' . substr( $next, 0, 4 ) ) . '</span></label>';
        }
        $h .= '</div>';
        $h .= '<label style="color:#ddd;font-size:13px;display:flex;align-items:center;gap:6px;margin:0 0 4px 22px;"><input type="checkbox" name="holidays_day_after" value="1"' . ( $s['day_after'] ? ' checked' : '' ) . '> Also close delivery the day after a day UPS does not collect (the box could not leave)</label>';
        $h .= '<small style="display:block;margin:0 0 10px 22px;color:#aaa;">Delivery only: the shop is open, so a local pickup on that day is still possible.</small>';

        $rows = self::window_rows( $s, self::blocked_raw(), $today, $ahead );
        $h   .= '<p style="color:#ddd;font-size:13px;margin:10px 0 4px;"><strong>Closed in the next ' . (int) $ahead . ' days</strong> (customers cannot choose these):</p>';
        if ( ! $rows ) {
            $h .= '<p style="color:#888;font-size:12px;margin:0;">None.</p>';
        } else {
            $h .= '<ul style="margin:0 0 6px 18px;color:#ddd;font-size:13px;">';
            foreach ( $rows as $r ) {
                $h .= '<li>' . esc_html( $r['text'] ) . ( 'delivery' === $r['closes'] ? ' <span style="color:#888;font-size:12px;">— delivery only; pickups stay open</span>' : '' ) . '</li>';
            }
            $h .= '</ul>';
        }
        $orders = self::orders_on_closed_days( $today, $ahead );
        if ( $orders ) {
            $h .= '<p style="color:#f0c060;font-size:13px;margin:10px 0 4px;"><strong>Orders already placed for a closed day</strong> — nothing was changed on them; please contact these customers:</p><ul style="margin:0 0 6px 18px;font-size:13px;">';
            foreach ( $orders as $o ) {
                $h .= '<li><a href="' . esc_url( $o['url'] ) . '" style="color:#f0c060;">' . esc_html( $o['text'] ) . '</a></li>';
            }
            $h .= '</ul>';
        }
        $h .= '<small style="display:block;margin-top:6px;color:#aaa;">' . esc_html( self::NOTE ) . '</small>';
        return $h;
    }
}
