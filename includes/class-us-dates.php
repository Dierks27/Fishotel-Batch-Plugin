<?php
/**
 * FisHotel_US_Dates — how this plugin shows a date to a person, and how it
 * reads one a person typed (10.38).
 *
 * In the United States a date is written month-day-year, so everything a person
 * READS in wp-admin, on a printed sheet or in an order note is MM-DD-YY
 * (11-27-26). What is STORED or SENT never changes: order meta, options, form
 * values, AJAX fields, file names and sort keys stay YYYY-MM-DD.
 *
 *   FisHotel_US_Dates::show( '2026-11-27' )                   '11-27-26'
 *   FisHotel_US_Dates::show_datetime( '2026-11-27 14:03:22' ) '11-27-26 14:03:22'
 *   FisHotel_US_Dates::parse( '11/27/26' )                    '2026-11-27'
 *   FisHotel_US_Dates::parse( '02-30-26' )                    null  (refused)
 *   FisHotel_US_Dates::refusal( '02-30-26' )                  the sentence to show
 *   FisHotel_US_Dates::field( '0026-11-27' )                  '2026-11-27' (what a calendar field posted)
 *   FisHotel_US_Dates::in_years( '0026-11-27' )               false (no year the shop cannot mean)
 *
 * This is the one place the written form lives (write() below); the browser's
 * twin is assists/us-dates.js. Dates already written out in words ("Friday,
 * November 27") are not this class's business.
 *
 * A date is a calendar day. Nothing here builds a timestamp, reads the clock or
 * knows a time zone — the digits are moved around as text, so a day can never
 * slip to the one before or after. Pure: no WordPress, no database.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class FisHotel_US_Dates {

    /** What refusal() shows as the way to type a date. */
    const EXAMPLE = '11-27-26';

    /** A typed date is refused outside these years: nobody means the year 26 or 3026. */
    const YEAR_FIRST = 1900;
    const YEAR_LAST  = 2100;

    /** A day picked on a calendar is one of this shop's days: FIRST to LAST (stored form). */
    const FIRST = '2000-01-01';
    const LAST  = '2099-12-31';

    /**
     * A stored YYYY-MM-DD as a person reads it: MM-DD-YY.
     *
     * Empty gives ''. Anything that is not a real stored date (free text, an
     * impossible date) comes back as it is, so nothing is hidden or guessed.
     *
     * @param mixed $ymd
     */
    public static function show( $ymd ) {
        $text  = self::text( $ymd );
        $parts = self::ymd_parts( $text );
        return $parts ? self::write( $parts[0], $parts[1], $parts[2] ) : $text;
    }

    /**
     * A stored date-time ('2026-11-27 14:03:22', '2026-11-27T14:03', with or
     * without a zone after it): the date part as show() writes it, the time part
     * exactly as stored. Anything else comes back as it is.
     *
     * @param mixed $stored
     */
    public static function show_datetime( $stored ) {
        $text = self::text( $stored );
        if ( ! preg_match( '/^(\d{4}-\d{2}-\d{2})(?:[ T](\S.*))?$/', $text, $m ) ) {
            return $text;
        }
        $parts = self::ymd_parts( $m[1] );
        if ( ! $parts ) {
            return $text;
        }
        $date = self::write( $parts[0], $parts[1], $parts[2] );
        return isset( $m[2] ) && '' !== $m[2] ? $date . ' ' . $m[2] : $date;
    }

    /**
     * Text a person typed → the stored YYYY-MM-DD.
     *
     * Reads MM-DD-YY, MM/DD/YY, MM-DD-YYYY, M/D/YY (dots too) and YYYY-MM-DD.
     * The month is always first unless the year is; a two-digit year means 20YY.
     *
     * @param mixed $typed
     * @return string|null '' when nothing was typed; null when it is not a real
     *                     date (02-30-26, month 13, free text) or its year is one
     *                     nobody means (0026, 3026) — never changed into a nearby
     *                     date. refusal() has the sentence.
     */
    public static function parse( $typed ) {
        $text = self::text( $typed );
        if ( '' === $text ) {
            return '';
        }
        if ( preg_match( '/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $text, $m ) ) {
            $year  = (int) $m[1];
            $month = (int) $m[2];
            $day   = (int) $m[3];
        } elseif ( preg_match( '/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{2}|\d{4})$/', $text, $m ) ) {
            $month = (int) $m[1];
            $day   = (int) $m[2];
            $year  = 2 === strlen( $m[3] ) ? 2000 + (int) $m[3] : (int) $m[3];
        } else {
            return null;
        }
        if ( ! self::is_real( $year, $month, $day ) ) {
            return null;
        }
        if ( $year < self::YEAR_FIRST || $year > self::YEAR_LAST ) {
            return null; // the year 26 or 3026: refused, refusal() says so
        }
        return sprintf( '%04d-%02d-%02d', $year, $month, $day );
    }

    /**
     * The one sentence to show when parse() refuses what was typed ('' when it
     * reads fine or nothing was typed). Plain text — escape it where it is printed.
     *
     * @param mixed $typed
     */
    public static function refusal( $typed ) {
        if ( null !== self::parse( $typed ) ) {
            return '';
        }
        $text = self::text( $typed );
        if ( preg_match( '/^(?:(\d{4})-(\d{1,2})-(\d{1,2})|(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4}))$/', $text, $m ) ) {
            $ymd = '' !== $m[1] ? [ (int) $m[1], (int) $m[2], (int) $m[3] ] : [ (int) $m[6], (int) $m[4], (int) $m[5] ];
            if ( self::is_real( $ymd[0], $ymd[1], $ymd[2] ) ) {
                return self::year_refusal( $text ); // a real day, in a year nobody means
            }
        }
        return '"' . $text . '" is not a real date — type it as month-day-year, like ' . self::EXAMPLE . '.';
    }

    /**
     * The sentence for a year nobody means (0026, 1126, 3026).
     *
     * @param string $shown the date as the person sees it
     */
    public static function year_refusal( $shown ) {
        return $shown . ': that year cannot be right — type the year like 26 or 2026.';
    }

    /**
     * What a calendar field posted, as the date it means. A browser's calendar
     * writes a year typed as "26" as 0026; a two-digit year is 20YY, so that is
     * 2026 (assists/us-dates.js does the same in front of the person). Anything
     * else comes back trimmed, as it was.
     *
     * @param mixed $raw YYYY-MM-DD, or with a time: YYYY-MM-DDTHH:MM
     */
    public static function field( $raw ) {
        $text = self::text( $raw );
        if ( preg_match( '/^00(\d{2})(-\d{2}-\d{2}(?:T[\d:.]*)?)$/', $text, $m ) ) {
            return '20' . $m[1] . $m[2];
        }
        return $text;
    }

    /**
     * Whether a stored date is one of this shop's days (FIRST to LAST): a real
     * day whose year is not 0026, 1126 or 3026.
     *
     * @param mixed $ymd
     */
    public static function in_years( $ymd ) {
        return self::is_ymd( $ymd ) && strcmp( $ymd, self::FIRST ) >= 0 && strcmp( $ymd, self::LAST ) <= 0;
    }

    /**
     * Whether a value is a stored date: exactly YYYY-MM-DD and a real day.
     *
     * @param mixed $value
     */
    public static function is_ymd( $value ) {
        return is_string( $value ) && null !== self::ymd_parts( $value );
    }

    /**
     * The dates the Blocked Dates form posted to be added, as stored dates:
     * every pending row's own (an array), or the single value an older page sent.
     * A year typed as "26" is 2026 (field()); what is not one of the shop's days
     * is left out. No duplicates, in the order posted. Pure.
     *
     * @param mixed $posted unslashed $_POST['shipping_blacklist_add']
     * @return string[]
     */
    public static function blocked_dates_posted( $posted ) {
        $out = [];
        foreach ( (array) $posted as $raw ) {
            $date = self::field( $raw );
            if ( self::in_years( $date ) && ! in_array( $date, $out, true ) ) {
                $out[] = $date;
            }
        }
        return $out;
    }

    /* ───────────── inside ───────────── */

    /**
     * THE written form. Change it here (and in assists/us-dates.js) and every
     * screen follows. A year outside 2000–2099 keeps its four digits, so "99"
     * always means 2099 and parse() reads back exactly what this wrote.
     */
    private static function write( $year, $month, $day ) {
        $yy = ( $year >= 2000 && $year <= 2099 ) ? sprintf( '%02d', $year - 2000 ) : sprintf( '%04d', $year );
        return sprintf( '%02d-%02d-%s', $month, $day, $yy );
    }

    /** [ year, month, day ] of a strict, real YYYY-MM-DD, or null. */
    private static function ymd_parts( $text ) {
        if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $text, $m ) ) {
            return null;
        }
        $year  = (int) $m[1];
        $month = (int) $m[2];
        $day   = (int) $m[3];
        return self::is_real( $year, $month, $day ) ? [ $year, $month, $day ] : null;
    }

    /** A day that exists on the calendar (leap years by the usual rule). */
    private static function is_real( $year, $month, $day ) {
        return $year >= 1 && $month >= 1 && $month <= 12 && $day >= 1 && checkdate( $month, $day, $year );
    }

    /** Scalars as trimmed text; anything else as ''. */
    private static function text( $value ) {
        return ( is_string( $value ) || is_int( $value ) || is_float( $value ) ) ? trim( (string) $value ) : '';
    }
}
