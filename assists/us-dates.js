/**
 * FisHotel Batch Manager — how a date is shown to a person in the browser, and
 * how one a person typed is read (10.38). The twin of
 * includes/class-us-dates.php: same functions, same answers
 * (tests/us-dates-js-test.js runs the same cases as tests/us-dates-test.php).
 *
 *   FisHotelUSDates.show('2026-11-27')                   '11-27-26'
 *   FisHotelUSDates.showDateTime('2026-11-27 14:03:22')  '11-27-26 14:03:22'
 *   FisHotelUSDates.parse('11/27/26')                    '2026-11-27'
 *   FisHotelUSDates.parse('02-30-26')                    null  (refused)
 *   FisHotelUSDates.refusal('02-30-26')                  the sentence to show
 *   FisHotelUSDates.field('0026-11-27')                  '2026-11-27' (a year typed as "26" into a calendar)
 *   FisHotelUSDates.inYears('0026-11-27')                false
 *   FisHotelUSDates.watch(document)                      every calendar on the page reads a typed "26" as 2026
 *
 * A browser's calendar field writes a year typed with two digits as 0026.
 * watch() — on by itself wherever this file is loaded — puts 2026 in the field
 * in front of the person as soon as they leave it, press Enter, click something
 * else or send the form, and tells the page (input + change).
 *
 * Only what a person reads is month-day-year. A calendar field's value, what a
 * form posts and what an AJAX call sends stay YYYY-MM-DD.
 *
 * A date is a calendar day: the digits are moved around as text and the clock
 * is never asked, so a day cannot slip to the one before or after in any time
 * zone. write() is the one place the written form lives.
 */
(function (root) {
    'use strict';

    var EXAMPLE = '11-27-26';
    /* A typed date is refused outside these years (FisHotel_US_Dates::YEAR_FIRST / YEAR_LAST). */
    var YEAR_FIRST = 1900;
    var YEAR_LAST = 2100;
    /* A day picked on a calendar is one of this shop's days (FisHotel_US_Dates::FIRST / LAST). */
    var FIRST = '2000-01-01';
    var LAST = '2099-12-31';

    function text(value) {
        return ('string' === typeof value || 'number' === typeof value) ? String(value).replace(/^\s+|\s+$/g, '') : '';
    }

    function pad(n, width) {
        var s = String(n);
        while (s.length < width) {
            s = '0' + s;
        }
        return s;
    }

    /** A day that exists on the calendar (leap years by the usual rule). */
    function isReal(year, month, day) {
        if (year < 1 || month < 1 || month > 12 || day < 1) {
            return false;
        }
        var leap = (0 === year % 4 && 0 !== year % 100) || 0 === year % 400;
        var days = [31, leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
        return day <= days[month - 1];
    }

    /** [year, month, day] of a strict, real YYYY-MM-DD, or null. */
    function ymdParts(s) {
        var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(s);
        if (!m) {
            return null;
        }
        var year = parseInt(m[1], 10);
        var month = parseInt(m[2], 10);
        var day = parseInt(m[3], 10);
        return isReal(year, month, day) ? [year, month, day] : null;
    }

    /**
     * THE written form. Change it here (and in includes/class-us-dates.php) and
     * every screen follows. A year outside 2000–2099 keeps its four digits, so
     * "99" always means 2099 and parse() reads back exactly what this wrote.
     */
    function write(year, month, day) {
        var yy = (year >= 2000 && year <= 2099) ? pad(year - 2000, 2) : pad(year, 4);
        return pad(month, 2) + '-' + pad(day, 2) + '-' + yy;
    }

    /** A stored YYYY-MM-DD as a person reads it; anything else as it is. */
    function show(ymd) {
        var s = text(ymd);
        var parts = ymdParts(s);
        return parts ? write(parts[0], parts[1], parts[2]) : s;
    }

    /** A stored date-time: the date part as show() writes it, the time part as stored. */
    function showDateTime(stored) {
        var s = text(stored);
        var m = /^(\d{4}-\d{2}-\d{2})(?:[ T](\S.*))?$/.exec(s);
        if (!m) {
            return s;
        }
        var parts = ymdParts(m[1]);
        if (!parts) {
            return s;
        }
        var date = write(parts[0], parts[1], parts[2]);
        return m[2] ? date + ' ' + m[2] : date;
    }

    /**
     * Typed text → the stored YYYY-MM-DD. '' when nothing was typed; null when
     * it is not a real date (never changed into a nearby one). The month is
     * first unless the year is; a two-digit year means 20YY.
     */
    function parse(typed) {
        var s = text(typed);
        if ('' === s) {
            return '';
        }
        var year;
        var month;
        var day;
        var m = /^(\d{4})-(\d{1,2})-(\d{1,2})$/.exec(s);
        if (m) {
            year = parseInt(m[1], 10);
            month = parseInt(m[2], 10);
            day = parseInt(m[3], 10);
        } else {
            m = /^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{2}|\d{4})$/.exec(s);
            if (!m) {
                return null;
            }
            month = parseInt(m[1], 10);
            day = parseInt(m[2], 10);
            year = 2 === m[3].length ? 2000 + parseInt(m[3], 10) : parseInt(m[3], 10);
        }
        if (!isReal(year, month, day)) {
            return null;
        }
        if (year < YEAR_FIRST || year > YEAR_LAST) {
            return null; // the year 26 or 3026: refused, refusal() says so
        }
        return pad(year, 4) + '-' + pad(month, 2) + '-' + pad(day, 2);
    }

    /** The one sentence to show when parse() refuses ('' when it reads fine). Plain text. */
    function refusal(typed) {
        if (null !== parse(typed)) {
            return '';
        }
        var s = text(typed);
        var m = /^(?:(\d{4})-(\d{1,2})-(\d{1,2})|(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4}))$/.exec(s);
        if (m) {
            var ymd = m[1] ? [parseInt(m[1], 10), parseInt(m[2], 10), parseInt(m[3], 10)] : [parseInt(m[6], 10), parseInt(m[4], 10), parseInt(m[5], 10)];
            if (isReal(ymd[0], ymd[1], ymd[2])) {
                return yearRefusal(s); // a real day, in a year nobody means
            }
        }
        return '"' + s + '" is not a real date — type it as month-day-year, like ' + EXAMPLE + '.';
    }

    /** The sentence for a year nobody means (0026, 1126, 3026). */
    function yearRefusal(shown) {
        return shown + ': that year cannot be right — type the year like 26 or 2026.';
    }

    /**
     * What a calendar field holds, as the date it means: a year typed as "26"
     * (the field holds 0026) is 2026. Anything else comes back as it was.
     */
    function field(value) {
        var s = (null === value || 'undefined' === typeof value) ? '' : String(value);
        var m = /^00(\d{2})(-\d{2}-\d{2}(?:T[\d:.]*)?)$/.exec(s);
        return m ? '20' + m[1] + m[2] : s;
    }

    /** Whether a stored date is one of this shop's days (2000–2099). */
    function inYears(value) {
        return isYmd(value) && value >= FIRST && value <= LAST;
    }

    function isCalendar(node) {
        if (!node || 'function' !== typeof node.getAttribute || 'INPUT' !== String(node.tagName || '').toUpperCase()) {
            return false;
        }
        var type = String(node.getAttribute('type') || '').toLowerCase();
        return 'date' === type || 'datetime-local' === type;
    }

    function tell(node, type) {
        var doc = node.ownerDocument;
        var event = null;
        try {
            event = new root.Event(type, { bubbles: true });
        } catch (e) {
            if (doc && 'function' === typeof doc.createEvent) {
                event = doc.createEvent('Event');
                event.initEvent(type, true, false);
            }
        }
        if (event && 'function' === typeof node.dispatchEvent) {
            node.dispatchEvent(event);
        }
    }

    /** Put the year a person meant into a calendar field (0026 → 2026) and tell the page. True when it changed. */
    function tidy(input) {
        if (!isCalendar(input)) {
            return false;
        }
        var fixed = field(input.value);
        if (fixed === input.value) {
            return false;
        }
        input.value = fixed;
        if (input.value !== fixed) {
            return false; // the browser would not take it: leave the field alone
        }
        tell(input, 'input');
        tell(input, 'change');
        return true;
    }

    /**
     * Watch a page: whenever a person leaves a calendar field, presses Enter in
     * it, clicks or taps something else, or sends its form, a year typed as "26"
     * becomes 2026 before anything is saved — never while the year is still
     * being typed. Safe to call more than once.
     */
    function watch(doc) {
        if (!doc || 'function' !== typeof doc.addEventListener || doc.fisHotelDatesWatched) {
            return false;
        }
        doc.fisHotelDatesWatched = true;
        doc.addEventListener('focusout', function (event) { tidy(event.target); }, true);
        doc.addEventListener('keydown', function (event) {
            if ('Enter' === (event.key || '')) {
                tidy(event.target);
            }
        }, true);
        function elsewhere(event) {
            var at = doc.activeElement;
            if (at && at !== event.target && isCalendar(at) && field(at.value) !== at.value) {
                // Leave the field first: a browser scrolls a calendar that still has focus back into view when its
                // value is set, and the press under way (on Update, further up the page) would land on something else.
                if ('function' === typeof at.blur) {
                    at.blur();
                }
                tidy(at);
            }
        }
        doc.addEventListener('mousedown', elsewhere, true);
        doc.addEventListener('touchstart', elsewhere, true);
        doc.addEventListener('submit', function (event) {
            var form = event.target;
            var fields = form && form.elements ? form.elements : [];
            for (var i = 0; i < fields.length; i++) {
                tidy(fields[i]);
            }
        }, true);
        return true;
    }

    function isYmd(value) {
        return 'string' === typeof value && null !== ymdParts(value);
    }

    var api = { show: show, showDateTime: showDateTime, parse: parse, refusal: refusal, yearRefusal: yearRefusal, isYmd: isYmd, field: field, inYears: inYears, tidy: tidy, watch: watch };

    if ('object' === typeof module && module.exports) {
        module.exports = api;
    }
    if (root) {
        root.FisHotelUSDates = api;
    }
    if (root && root.document) {
        watch(root.document); // every calendar on this page reads a typed "26" as 2026
    }
})('undefined' !== typeof window ? window : null);
