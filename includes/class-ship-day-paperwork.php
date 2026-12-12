<?php
/**
 * FisHotel Ship Day — "Print the day's paperwork" (10.35).
 *
 * Replaces the browser routine that clicked through every order and dropped
 * files into a print-watcher folder. For one delivery date, in the pick list's
 * box order, the button makes two PDF files the owner prints with one Print
 * each:
 *
 *   BROTHER_shipday_<ship Y-m-d>.pdf   for every box: its invoice (made by the
 *       "PDF Invoices & Packing Slips for WooCommerce" plugin by WP Overnight),
 *       then one acclimation sheet; at the end the pick list and the weather
 *       overview. Which invoice (10.42, box_invoice_orders()): a combined box
 *       with two or more orders to pack prints ONE, the combined
 *       (fulfillment) order's, unless box_invoice_problem() says it cannot be
 *       trusted or the plugin gives none — then each order's own, with a
 *       warning; a box with one order left and an order in no box print that
 *       order's own; an order with nothing to pack (only gift cards / lines
 *       the supplier ships) prints none. The links carry ?fishotel_box_copy=1:
 *       on that request only, packing_copy_items() lists every line the
 *       customer paid for (a combined order's from its orders, in their own
 *       order) and puts a small note after the name of a line that is not in
 *       the box: "(check your e-mail)", "(ships separately)", "(not in this
 *       box)". 10.42.1: on the combined order's packing
 *       copy packing_copy_totals() shows what was paid for the orders in the
 *       box and the note gives their own numbers; every order whose own
 *       invoice is not printed (in a box whose combined invoice prints, or
 *       nothing to pack) is on the box's 'make' list: the browser fetches its
 *       plain link so the invoice plugin makes it (My Account, Today), and
 *       never puts it in the file.
 *   RX106HD_shipday_<ship Y-m-d>.pdf   for every box: the shipping-labels PDF
 *       label_copies times (default 4), then a product sheet for each
 *       invoice in the box that is still kept as one line ("Invoice" in
 *       its name, or in the "invoices" category). An invoice split into one
 *       line per fish at checkout (theme 1.25+) gets no sheet (10.40.2), nor
 *       does a leftover "Invoice" line for it on the same order: its paper
 *       invoice already lists every fish.
 *
 * HOW. The server only plans (one AJAX request, plan()): which boxes, which
 * orders' invoices, which static PDFs, which product sheets, and the pick
 * list / weather pages as data (FisHotel_Ship_Day::print_pages()). The browser
 * (assists/ship-day/paperwork.js, with the vendored pdf-lib) then fetches each
 * invoice one at a time from the invoice plugin's OWN document link — the very
 * request its Create PDF → Invoice button makes — so each invoice is that
 * plugin's own PDF byte for byte, numbered, logged and marked printed by that
 * plugin exactly as a click would, and copies its pages in. Merging in the
 * browser keeps every request small (one invoice each), so a 60-box day never
 * times out or runs a request out of memory, and the page shows progress.
 *
 * INVOICE NUMBERS. The invoice plugin gives an order its number the first
 * time the invoice is made (Invoice::init() → initiate_number(), under a
 * lock) and only when none is stored yet (wcpdf_get_document( ..., true )
 * calls init() only when ! exists(), and exists() means a stored number). So
 * printing the paperwork twice re-uses the same number; this file never
 * creates, numbers or saves an invoice itself.
 *
 * WHICH BOXES. Every box on the pick list, in its order, except: a box whose
 * order is not Processing / Fulfillment (on-hold), one the weather holds, one
 * with nothing left to box, and a combined box whose sources are all dead —
 * each is a warning instead (box_skip()), so no invoice is numbered for a box
 * that is not going out.
 *
 * THE PRINT WATCHER (10.36). The owner's PC runs the FisHotel Print Watcher:
 * a program that prints every PDF dropped into Documents\FisHotel-PrintQueue
 * on the printer its name starts with (BROTHER_ / RX106HD_) and then deletes
 * it. The two files are named for it, so in Chrome / Edge on that PC the page
 * offers "Send to the printers" (assists/ship-day/print-watcher.js): the
 * browser is given that folder once (File System Access API; the folder is
 * kept in that browser's IndexedDB, the tick and "already sent" in its
 * localStorage) and the page writes both files there — each under a temp name
 * first and then renamed, so the Print Watcher can never read a half-written
 * file — then looks in the folder for about 90 seconds and says whether the
 * Print Watcher took them. A file that was already sent, is still in the
 * folder, or also opened in its own print tab is only sent after a question.
 * The server has no part in it: no request, no option, no capability; the
 * plan, the two files' bytes and names, and the Open to print / Download
 * links are as before, and a browser without that API only shows one quiet
 * line.
 *
 * Nothing here writes an order, a note or order meta, and nothing is e-mailed
 * (the invoice plugin numbers the combined order's invoice the first time it
 * is made, as it does for any order, and - 10.42.1 - makes the own invoice of
 * each order on a box's 'make' list when the browser fetches its link: the
 * same invoice-plugin writes that printing each order's own invoice made
 * before 10.42).
 * The only write is this page's own option (the two Media Library PDFs and
 * the label count).
 *
 * The pure helpers (settings, file names, "Invoice" product detection, product
 * sheet lines, prices) need no WordPress, so tests/ship-day-paperwork-test.php
 * runs them with plain php.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class FisHotel_Ship_Day_Paperwork {

    /** Settings: the two Media Library PDFs and the label count. */
    const OPTION         = 'fishotel_ship_day_paperwork';
    const DEFAULT_COPIES = 4;
    const MAX_COPIES     = 20;

    /** The plan request (wp_ajax_) and its nonce. */
    const PLAN_ACTION = 'fishotel_ship_day_paperwork';
    /** Local pickups (10.39): the plan for a day's pickups, and "these were put in a file". */
    const PICKUP_ACTION      = 'fishotel_pickup_paperwork';
    const PICKUP_DONE_ACTION = 'fishotel_pickup_paperwork_done';
    /** The settings form (admin-post.php) and its nonce. */
    const SAVE_ACTION = 'fishotel_ship_day_paperwork_settings';
    /** ?paperwork=saved after the settings form. */
    const SAVED_VAR   = 'paperwork';

    /** The invoice plugin's document type. */
    const INVOICE_DOC = 'invoice';
    /** The mark on the paperwork's invoice links: this PDF is the packing copy (10.42). */
    const COPY_VAR = 'fishotel_box_copy';

    const PDF_MIME       = 'application/pdf';
    const PDF_LIST_LIMIT = 100;
    /** A static PDF bigger than this is skipped with a warning (the browser downloads it whole). */
    const MAX_STATIC_BYTES = 20971520; // 20 MB

    /**
     * Order statuses (unprefixed) whose boxes get paperwork — the old routine
     * ran on Processing and Fulfillment only. The pick list also lists
     * on-hold orders; those are held, so they get none.
     */
    const PRINT_STATUSES = [ 'processing', 'fulfillment' ];

    const LIB_HANDLE    = 'fishotel-pdf-lib';
    const LIB_VERSION   = '1.17.1';
    const SCRIPT_HANDLE = 'fishotel-ship-day-paperwork';
    /** "Send to the printers": the Print Watcher folder, in the browser only (10.36). */
    const WATCHER_HANDLE = 'fishotel-ship-day-print-watcher';

    /* ─────────────────────────────────────────────
     *  Pure helpers (no WordPress)
     * ───────────────────────────────────────────── */

    /**
     * Settings with defaults and bounds: acclimation_id and labels_id are
     * attachment ids (0 = not chosen), label_copies 1..MAX_COPIES.
     *
     * @return array{acclimation_id:int,labels_id:int,label_copies:int}
     */
    public static function normalize_settings( $raw ) {
        $raw    = is_array( $raw ) ? $raw : [];
        $copies = isset( $raw['label_copies'] ) && is_numeric( $raw['label_copies'] ) ? (int) $raw['label_copies'] : self::DEFAULT_COPIES;
        return [
            'acclimation_id' => max( 0, isset( $raw['acclimation_id'] ) && is_numeric( $raw['acclimation_id'] ) ? (int) $raw['acclimation_id'] : 0 ),
            'labels_id'      => max( 0, isset( $raw['labels_id'] ) && is_numeric( $raw['labels_id'] ) ? (int) $raw['labels_id'] : 0 ),
            'label_copies'   => min( self::MAX_COPIES, max( 1, $copies ) ),
        ];
    }

    /**
     * The settings form's POST, checked: an attachment id is kept only when
     * $is_pdf says it is a PDF in the Media Library; anything else is 0.
     *
     * @param array    $post   The submitted fields.
     * @param callable $is_pdf fn( int $attachment_id ): bool
     * @return array{acclimation_id:int,labels_id:int,label_copies:int}
     */
    public static function settings_from_post( array $post, callable $is_pdf ) {
        $out = [];
        foreach ( [ 'acclimation_id', 'labels_id' ] as $key ) {
            $id          = isset( $post[ $key ] ) && is_scalar( $post[ $key ] ) ? (int) $post[ $key ] : 0;
            $out[ $key ] = ( $id > 0 && $is_pdf( $id ) ) ? $id : 0;
        }
        $out['label_copies'] = isset( $post['label_copies'] ) && is_scalar( $post['label_copies'] ) ? trim( (string) $post['label_copies'] ) : '';
        return self::normalize_settings( $out );
    }

    /**
     * The two file names for a delivery date. Named by the SHIP date (the day
     * the paperwork is printed and the boxes go out), like the routine's own
     * pick list file.
     *
     * @return array{brother:string,rx:string}|null
     */
    public static function file_names( $delivery_ymd ) {
        $ship = FisHotel_Ship_Day::ship_date_for( $delivery_ymd );
        if ( '' === $ship ) {
            return null;
        }
        return [
            'brother' => 'BROTHER_shipday_' . $ship . '.pdf',
            'rx'      => 'RX106HD_shipday_' . $ship . '.pdf',
        ];
    }

    /** Whether a product name is an "Invoice" product: "Invoice" anywhere in it, any case (as the old routine matched). */
    public static function is_invoice_name( $name ) {
        return is_scalar( $name ) && false !== stripos( (string) $name, 'invoice' );
    }

    /** Whether a line's product is in the shop's "invoices" category (slug 'invoices', as the theme and the pick list read it). */
    public static function is_invoice_category( $slugs ) {
        foreach ( (array) $slugs as $slug ) {
            if ( is_scalar( $slug ) && 'invoices' === strtolower( trim( (string) $slug ) ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * The "Invoice" products one order holds, in line order, each once — the
     * products that get a product sheet. $lines are the order's line items as
     * plain arrays: name, product_name, product_id, variation_id, categories
     * (the product's category slugs), qty (after refunds) and meta (keyed by
     * meta name). A line counts when its own name or its product's name has
     * the word Invoice, or its product is in the "invoices" category: an
     * invoice kept as one line (the theme kept it whole, or an order paid
     * before invoices were split).
     * A line that is one fish of an invoice split at checkout (theme 1.25+:
     * _fh_invoice_fish) is skipped outright (10.40.2): the paper invoice
     * already lists that fish, so a sheet would only repeat it — also when
     * the fish line's own name or shop product happens to say "Invoice".
     * An "Invoice" line whose invoice (_fh_invoice_product_id of a split
     * line on the same order) is split on this order is skipped too: its
     * fish are already listed, and the pick list drops that line the same way.
     * Lines that already shipped (_fishotel_line_status shipped), never ship
     * (na) or are fully refunded are skipped, as on the pick list.
     *
     * @return int[]
     */
    public static function invoice_product_ids( array $lines ) {
        // The invoices split into fish lines on this order (every split line, shipped or not, as the pick list reads them).
        $split = [];
        foreach ( $lines as $line ) {
            $meta = is_array( $line ) && isset( $line['meta'] ) && is_array( $line['meta'] ) ? $line['meta'] : [];
            if ( FisHotel_Ship_Day::is_truthy_meta( $meta[ FisHotel_Ship_Day::META_INV_FISH ] ?? '' ) ) {
                $inv = (int) FisHotel_Ship_Day::scalar_meta( $meta[ FisHotel_Ship_Day::META_INV_PRODUCT_ID ] ?? '' );
                if ( $inv > 0 ) {
                    $split[ $inv ] = true;
                }
            }
        }
        $out = [];
        foreach ( $lines as $line ) {
            if ( ! is_array( $line ) ) {
                continue;
            }
            $meta   = isset( $line['meta'] ) && is_array( $line['meta'] ) ? $line['meta'] : [];
            $status = FisHotel_Ship_Day::scalar_meta( $meta[ FisHotel_Ship_Day::META_LINE_STATUS ] ?? '' );
            if ( 'shipped' === $status || 'na' === $status ) {
                continue;
            }
            if ( isset( $line['qty'] ) && (int) $line['qty'] <= 0 ) {
                continue;
            }
            if ( FisHotel_Ship_Day::is_truthy_meta( $meta[ FisHotel_Ship_Day::META_INV_FISH ] ?? '' ) ) {
                continue; // one fish of a split invoice: the paper invoice lists it
            }
            $pid = 0;
            if ( self::is_invoice_name( $line['name'] ?? '' ) || self::is_invoice_name( $line['product_name'] ?? '' ) || self::is_invoice_category( $line['categories'] ?? [] ) ) {
                $pid = (int) ( $line['product_id'] ?? 0 );
            }
            $vid = (int) ( $line['variation_id'] ?? 0 );
            if ( ( $pid > 0 && isset( $split[ $pid ] ) ) || ( $vid > 0 && isset( $split[ $vid ] ) ) ) {
                continue; // this invoice's fish are split on this order: the paper invoice lists them
            }
            if ( $pid > 0 && ! in_array( $pid, $out, true ) ) {
                $out[] = $pid;
            }
        }
        return $out;
    }

    /**
     * The description lines a product sheet lists: each <li> when the
     * description has a list, otherwise each non-empty text line; a lone
     * "Description" heading line is dropped (the sheet prints its own).
     *
     * @return string[]
     */
    public static function sheet_lines( $html ) {
        $html = (string) $html;
        if ( '' === trim( $html ) ) {
            return [];
        }
        if ( preg_match_all( '/<li\b[^>]*>(.*?)<\/li>/is', $html, $m ) && ! empty( $m[1] ) ) {
            $raw = $m[1];
        } else {
            $text = preg_replace( '/<\s*(br|\/p|\/div|\/li|\/tr|\/h[1-6])\s*\/?\s*>/i', "\n", $html );
            $raw  = preg_split( '/\r\n|\r|\n/', (string) $text );
        }
        $out = [];
        foreach ( (array) $raw as $line ) {
            $line = FisHotel_Ship_Day::clean_text( $line );
            if ( '' === $line || 'DESCRIPTION' === strtoupper( $line ) ) {
                continue;
            }
            $out[] = $line;
        }
        return $out;
    }

    /** Price HTML (wc_price()) → plain text: "$39.00". */
    public static function price_text( $html ) {
        return FisHotel_Ship_Day::clean_text( (string) $html );
    }

    /**
     * Why a box on the pick list gets no paperwork, or '' when it gets it:
     * 'held' (the order is not Processing / Fulfillment, e.g. on-hold),
     * 'weather_hold' (the weather says HOLD — wait / no ship; a high exactly
     * on a band line stays the owner's call and is printed) or
     * 'nothing_to_ship' (no fish or dry-goods row left: every line already
     * shipped, is drop-shipped by EverythingAquatic, never ships or is
     * refunded). Invoices are numbered for good when first made, so a box
     * that is not going out today must not get one.
     *
     * @param string $status The box's order status (the wrapper's for a combined box).
     * @param array  $dest   FisHotel_Ship_Day::build_destination() output.
     */
    public static function box_skip( $status, array $dest ) {
        $status = (string) $status;
        if ( 0 === strpos( $status, 'wc-' ) ) {
            $status = substr( $status, 3 );
        }
        if ( ! in_array( $status, self::PRINT_STATUSES, true ) ) {
            return 'held';
        }
        $w = is_array( $dest['weather'] ?? null ) ? $dest['weather'] : [];
        if ( 'checked' === (string) ( $w['status'] ?? '' ) && empty( $w['at_line'] ) && in_array( (string) ( $w['action'] ?? '' ), [ 'hold_cold', 'hold_hot' ], true ) ) {
            return 'weather_hold';
        }
        foreach ( (array) ( $dest['rows'] ?? [] ) as $row ) {
            $kind = (string) ( $row['kind'] ?? '' );
            if ( ( FisHotel_Ship_Day::KIND_FISH === $kind || FisHotel_Ship_Day::KIND_DRY === $kind ) && (int) ( $row['qty'] ?? 0 ) > 0 ) {
                return '';
            }
        }
        return 'nothing_to_ship';
    }

    /** One plain warning line per problem; never a failure. */
    public static function box_warning( $state, $label, $status = '' ) {
        if ( 'held' === $state ) {
            $status = (string) $status;
            $status = 0 === strpos( $status, 'wc-' ) ? substr( $status, 3 ) : $status;
            return $label . ': held (' . ( '' !== $status ? str_replace( '-', ' ', $status ) : 'not Processing or Fulfillment' ) . ') — no paperwork for this box.';
        }
        if ( 'weather_hold' === $state ) {
            return $label . ': held for weather (HOLD) — no paperwork for this box.';
        }
        if ( 'nothing_to_ship' === $state ) {
            return $label . ': nothing left to box (every line already shipped, drop-shipped by EverythingAquatic, refunded, or not shipped) — no paperwork for this box.';
        }
        if ( 'no_live_source' === $state ) {
            return $label . ': every source order is cancelled, refunded or failed — nothing ships, so no paperwork for this box.';
        }
        if ( 'sources_missing' === $state ) {
            return $label . ': the orders in this box could not be loaded, so its combined invoice cannot be checked — no invoice for this box. Acclimation sheet and labels are included.';
        }
        return '';
    }

    /* ─────────────────────────────────────────────
     *  WordPress
     * ───────────────────────────────────────────── */

    /** The saved settings. */
    public static function settings() {
        return self::normalize_settings( function_exists( 'get_option' ) ? get_option( self::OPTION, [] ) : [] );
    }

    /** Whether an attachment is a PDF in the Media Library. */
    public static function is_pdf_attachment( $id ) {
        $id = (int) $id;
        return $id > 0 && function_exists( 'get_post_mime_type' ) && self::PDF_MIME === get_post_mime_type( $id );
    }

    /**
     * A chosen static PDF, or null when none is chosen, it is gone from the
     * Media Library, is not a PDF or is over MAX_STATIC_BYTES ($problem is
     * then 'too_big', else 'missing').
     *
     * @return array{id:int,url:string,title:string}|null
     */
    public static function static_file( $id, &$problem = null ) {
        $problem = 'missing';
        $id      = (int) $id;
        if ( $id <= 0 || ! self::is_pdf_attachment( $id ) || ! function_exists( 'wp_get_attachment_url' ) ) {
            return null;
        }
        if ( function_exists( 'get_attached_file' ) ) {
            $path = get_attached_file( $id );
            if ( ! is_string( $path ) || '' === $path || ! file_exists( $path ) ) {
                return null;
            }
            $size = @filesize( $path );
            if ( false !== $size && $size > self::MAX_STATIC_BYTES ) {
                $problem = 'too_big';
                return null;
            }
        }
        $problem = '';
        $url = (string) wp_get_attachment_url( $id );
        if ( '' === $url ) {
            return null;
        }
        $title = function_exists( 'get_the_title' ) ? (string) get_the_title( $id ) : '';
        return [ 'id' => $id, 'url' => $url, 'title' => '' !== $title ? $title : basename( (string) parse_url( $url, PHP_URL_PATH ) ) ];
    }

    /** Whether the WP Overnight invoice plugin is active (its PHP API is loaded). */
    public static function invoice_plugin_active() {
        return function_exists( 'WPO_WCPDF' ) && function_exists( 'wcpdf_get_document' );
    }

    /**
     * The invoice plugin's own document link for an order's invoice — the one
     * its Create PDF → Invoice button opens — or '' when it gives none.
     * get_document_link() returns it esc_url()'d for HTML; the browser fetches
     * it, so the entities are decoded back.
     */
    public static function invoice_url( $order ) {
        if ( ! self::invoice_plugin_active() || ! is_object( $order ) ) {
            return '';
        }
        try {
            $wpo = WPO_WCPDF();
            if ( ! is_object( $wpo ) || ! isset( $wpo->endpoint ) || ! is_object( $wpo->endpoint ) || ! method_exists( $wpo->endpoint, 'get_document_link' ) ) {
                return '';
            }
            $url = (string) $wpo->endpoint->get_document_link( $order, self::INVOICE_DOC );
        } catch ( \Throwable $e ) {
            return '';
        }
        return html_entity_decode( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
    }

    /**
     * Which orders' invoices go in the Brother file for one box (10.42), each
     * once, in box order. Warnings are added to $warnings.
     *
     *   - An order with nothing to pack (only gift cards and/or lines the
     *     supplier ships: FisHotel_Ship_Day::pack_counts()) gets no invoice
     *     and one line "No invoice: nothing to pack in #N" — which adds that
     *     the Today page keeps showing no invoice for it, unless the box's
     *     combined invoice is printed (Today then counts the whole box done).
     *   - A combined box with TWO OR MORE orders left to pack: ONE invoice,
     *     the combined (fulfillment) order's — it lists every line of every
     *     order in the box — unless box_invoice_problem() finds a reason not
     *     to trust it, or the invoice plugin gives no invoice for it; then
     *     each order's own invoice, with one warning saying why.
     *   - A combined box with one order left to pack, an order in no box: that
     *     order's own invoice, as before.
     *
     * $make (10.42.1) gets the orders whose own invoice is MADE but not
     * printed: every order of a box whose combined invoice prints, and every
     * order with nothing to pack. So the customer keeps the Invoice button in
     * My Account (the invoice plugin shows it once the invoice exists) and
     * FisHotel Tools' Today page counts the order done, as when each order's
     * own invoice was printed.
     *
     * @param array  $in_box   FisHotel_Ship_Day::box_orders() output.
     * @param string $label    The box's label on the pick list.
     * @param array  $warnings Warnings so far (added to).
     * @param array  $make     Orders to make an invoice for without printing it (added to).
     * @return object[]
     */
    public static function box_invoice_orders( array $in_box, $label, array &$warnings, array &$make = [] ) {
        $live    = array_values( (array) ( $in_box['orders'] ?? [] ) );
        $wrapper = $in_box['wrapper'] ?? null;
        $pack    = [];
        $none    = [];
        foreach ( $live as $o ) {
            if ( FisHotel_Ship_Day::pack_counts( $o )['pack'] > 0 ) {
                $pack[] = $o;
            } else {
                $none[] = $o;
            }
        }
        $why  = ' — only gift cards, items the supplier ships, or items already sent or not going out.';
        $made = ' Its own invoice is still made, for the customer\'s account.';
        if ( ! $pack ) {
            if ( $live ) {
                $warnings[] = 'No invoice printed for ' . $label . ': nothing to pack' . $why . $made . ' Its acclimation sheet and labels are in the files too: if no box goes out for it, set them aside.';
                foreach ( $live as $o ) {
                    $make[] = $o;
                }
            }
            return [];
        }
        $result      = $pack;
        $box_warning = '';
        if ( is_object( $wrapper ) && count( $pack ) >= 2 ) {
            $problem = self::box_invoice_problem( $wrapper, $live );
            if ( '' === $problem['reason'] && ! self::invoice_allowed( $wrapper ) ) {
                $problem = [ 'reason' => 'no_link', 'order' => '' ];
            }
            if ( '' === $problem['reason'] && ! empty( self::invoice_settings()['archive_pdf'] ) ) {
                // A stored copy is never changed by packing_copy_totals(): its total would be the items only.
                $problem = [ 'reason' => 'stored_copies', 'order' => '' ];
            }
            if ( '' === $problem['reason'] ) {
                $result = [ $wrapper ];
                foreach ( $pack as $o ) {
                    $make[] = $o;
                }
            } else {
                $box_warning = self::box_invoice_warning( $problem, $label, (string) $wrapper->get_order_number() );
            }
        }
        foreach ( $none as $o ) {
            $warnings[] = 'No invoice printed for #' . $o->get_order_number() . ': nothing to pack in it' . $why . $made;
        }
        foreach ( $none as $o ) { // after the packed ones, in box order
            $make[] = $o;
        }
        if ( '' !== $box_warning ) {
            $warnings[] = $box_warning;
        }
        return $result;
    }

    /**
     * Whether the combined order's ONE invoice can stand for the box (10.42):
     * reason '' when it can, else
     *   'dead'      a listed order is cancelled / refunded / failed / trashed
     *               (the theme leaves such an order in the box once part of
     *               it was packed or refunded, with its lines, its customer
     *               note and its medication line on the combined invoice);
     *               'order' is its number.
     *   'lines'     the combined order's lines are not exactly the live
     *               orders' lines: every copied line must name its order
     *               (_fishotel_source_order) and line (_fishotel_source_line_item_id)
     *               with the same quantity, and every line of every live
     *               order must be there (a line added or changed after the
     *               order joined the box is not on the copy).
     *   'customers' the live orders belong to different customers (billing
     *               e-mail or customer account differ): the combined
     *               invoice shows the first order's name and address only.
     *   'addresses' the live orders go to different addresses, or to different
     *               names at one address.
     *   'combined_details' (10.42.1) the combined order's OWN billing e-mail,
     *               billing name or ship-to name and address — what its invoice
     *               prints — differ from the live orders'. The theme copies them
     *               from one order when the box is made and never updates them:
     *               an address changed later, or a first order taken out of the
     *               box, leaves them wrong.
     * Reads only.
     *
     * @param object   $wrapper The fulfillment order.
     * @param object[] $live    Its live orders (box_orders()).
     * @return array{reason:string,order:string}
     */
    public static function box_invoice_problem( $wrapper, array $live ) {
        $ok = [ 'reason' => '', 'order' => '' ];
        foreach ( FisHotel_Ship_Day::source_ids( $wrapper ) as $sid ) {
            $o = function_exists( 'wc_get_order' ) ? wc_get_order( $sid ) : null;
            if ( is_object( $o ) && method_exists( $o, 'has_status' ) && $o->has_status( FisHotel_Ship_Day::DEAD_STATUSES ) ) {
                return [ 'reason' => 'dead', 'order' => (string) $o->get_order_number() ];
            }
        }
        // Lines: source order id => [ source line id => qty ] on the copy, and on each live order.
        $copy = [];
        foreach ( (array) $wrapper->get_items( 'line_item' ) as $item ) {
            if ( ! is_object( $item ) || ! method_exists( $item, 'get_meta' ) ) {
                continue;
            }
            $sid = (int) FisHotel_Ship_Day::scalar_meta( $item->get_meta( '_fishotel_source_order' ) );
            $lid = (int) FisHotel_Ship_Day::scalar_meta( $item->get_meta( '_fishotel_source_line_item_id' ) );
            if ( $sid <= 0 || $lid <= 0 || isset( $copy[ $sid ][ $lid ] ) ) {
                return [ 'reason' => 'lines', 'order' => '' ];
            }
            $copy[ $sid ][ $lid ] = method_exists( $item, 'get_quantity' ) ? (int) $item->get_quantity() : 1;
        }
        $own = [];
        foreach ( $live as $o ) {
            $sid         = (int) $o->get_id();
            $own[ $sid ] = [];
            foreach ( (array) $o->get_items( 'line_item' ) as $item_id => $item ) {
                if ( ! is_object( $item ) ) {
                    continue;
                }
                $lid = method_exists( $item, 'get_id' ) ? (int) $item->get_id() : (int) $item_id;
                if ( ! isset( $copy[ $sid ][ $lid ] ) && ! FisHotel_Ship_Day::item_copied_into_box( $item ) ) {
                    continue; // a gift card / item not shipped / an N/A line: the theme (1.36.0) no longer copies it into the box
                }
                $own[ $sid ][ $lid ] = method_exists( $item, 'get_quantity' ) ? (int) $item->get_quantity() : 1;
            }
        }
        ksort( $copy );
        ksort( $own );
        foreach ( $copy as &$lines ) {
            ksort( $lines );
        }
        unset( $lines );
        foreach ( $own as &$lines ) {
            ksort( $lines );
        }
        unset( $lines );
        if ( $copy !== $own ) {
            return [ 'reason' => 'lines', 'order' => '' ];
        }
        $emails = [];
        $people = [];
        $places = [];
        foreach ( $live as $o ) {
            $email = strtolower( trim( (string) ( is_callable( [ $o, 'get_billing_email' ] ) ? $o->get_billing_email() : '' ) ) );
            if ( '' !== $email ) {
                $emails[ $email ] = true;
            }
            $cid = (int) ( is_callable( [ $o, 'get_customer_id' ] ) ? $o->get_customer_id() : 0 );
            if ( $cid > 0 ) {
                $people[ $cid ] = true;
            }
            $places[ self::address_key( $o ) ] = true;
        }
        if ( count( $emails ) > 1 || count( $people ) > 1 ) {
            return [ 'reason' => 'customers', 'order' => '' ];
        }
        if ( count( $places ) > 1 ) {
            return [ 'reason' => 'addresses', 'order' => '' ];
        }
        $first = $live[0] ?? null;
        if ( is_object( $first ) ) {
            $w_email = strtolower( trim( (string) ( is_callable( [ $wrapper, 'get_billing_email' ] ) ? $wrapper->get_billing_email() : '' ) ) );
            if ( ( $emails && ! isset( $emails[ $w_email ] ) ) || self::address_key( $wrapper ) !== self::address_key( $first ) || self::billing_name_key( $wrapper ) !== self::billing_name_key( $first ) ) {
                return [ 'reason' => 'combined_details', 'order' => '' ];
            }
        }
        return $ok;
    }

    /** The billing name, as a comparable text. */
    private static function billing_name_key( $o ) {
        return strtolower( trim( (string) $o->get_billing_first_name() ) . '|' . trim( (string) $o->get_billing_last_name() ) );
    }

    /** One order's ship-to name and address as a comparable text (the shipping address, the billing one when it has none). */
    private static function address_key( $o ) {
        $use = '' !== trim( (string) $o->get_shipping_postcode() ) || '' !== trim( (string) $o->get_shipping_city() ) || '' !== trim( (string) $o->get_shipping_address_1() );
        $p   = $use ? 'shipping' : 'billing';
        $out = [];
        foreach ( [ 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' ] as $part ) {
            $out[] = strtolower( (string) preg_replace( '/\s+/u', ' ', trim( (string) $o->{"get_{$p}_{$part}"}() ) ) );
        }
        return implode( '|', $out );
    }

    /** The one warning line for box_invoice_problem() / no invoice from the plugin. */
    public static function box_invoice_warning( array $problem, $label, $wrapper_number ) {
        $instead = ', so each order\'s own invoice is printed instead of the combined one.';
        switch ( $problem['reason'] ?? '' ) {
            case 'dead':
                return $label . ': order #' . $problem['order'] . ' is cancelled, refunded or failed but is still listed in this box' . $instead . ' Check the box before packing.';
            case 'lines':
                return $label . ': the items on the combined invoice do not match the orders in this box' . $instead;
            case 'customers':
                return $label . ': the orders in this box belong to different customers' . $instead;
            case 'addresses':
                return $label . ': the orders in this box go to different names or addresses' . $instead;
            case 'combined_details':
                return $label . ': the combined order #' . $wrapper_number . ' shows a different name, e-mail or address than the orders in this box (it was copied when the box was made)' . $instead;
            case 'stored_copies':
                return $label . ': the invoice plugin keeps a stored copy of every invoice, so the combined invoice could not show what the customer paid; each order\'s own invoice is printed instead.';
            case 'no_link':
                return $label . ': the invoice plugin gave no invoice for the combined order #' . $wrapper_number . ', so each order\'s own invoice is printed instead.';
        }
        return '';
    }

    /**
     * The invoice plugin's own invoice settings (its option
     * wpo_wcpdf_documents_settings_invoice: 'enabled', 'disable_for_statuses',
     * 'archive_pdf', ...), read as stored. Read here instead of building the
     * plugin's document object, because building one stores a copy of the
     * invoice settings on the order the first time (OrderDocument's
     * constructor → save_settings()): the plan writes nothing.
     */
    public static function invoice_settings() {
        $s = function_exists( 'get_option' ) ? get_option( 'wpo_wcpdf_documents_settings_invoice', [] ) : [];
        return is_array( $s ) ? $s : [];
    }

    /**
     * Whether the invoice plugin would make an invoice for this order, by its
     * own rules (OrderDocument::is_allowed()): the invoice is switched on, and
     * — for an order with no invoice yet — its status is not one the settings
     * "disable for" (the combined order's status is Fulfillment). Plus a
     * link. Reads only.
     */
    public static function invoice_allowed( $order ) {
        if ( ! self::invoice_plugin_active() || ! is_object( $order ) ) {
            return false;
        }
        $settings = self::invoice_settings();
        if ( empty( $settings['enabled'] ) ) {
            return false;
        }
        $made = method_exists( $order, 'get_meta' ) && '' !== trim( (string) FisHotel_Ship_Day::scalar_meta( $order->get_meta( '_wcpdf_invoice_number' ) ) );
        if ( ! $made && ! empty( $settings['disable_for_statuses'] ) && method_exists( $order, 'get_status' ) ) {
            $status = (string) $order->get_status();
            foreach ( (array) $settings['disable_for_statuses'] as $off ) {
                $off = (string) $off;
                if ( ( 0 === strpos( $off, 'wc-' ) ? substr( $off, 3 ) : $off ) === $status ) {
                    return false;
                }
            }
        }
        return '' !== self::invoice_url( $order );
    }

    /**
     * The invoice link of the day's paperwork, marked as the PACKING copy
     * (?fishotel_box_copy=1): only that request lists every line with a small
     * note on a line that is not in the box (packing_copy_items()). The link
     * is otherwise the plugin's own; the invoice the customer gets by e-mail
     * or opens in My Account never carries the mark.
     */
    public static function packing_copy_url( $url ) {
        $url = (string) $url;
        return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . self::COPY_VAR . '=1';
    }

    /** Whether this request is the paperwork's packing copy: the mark, and a person who may run the paperwork. */
    private static function is_packing_copy_request() {
        return isset( $_GET[ self::COPY_VAR ] ) && '1' === (string) $_GET[ self::COPY_VAR ]
            && function_exists( 'current_user_can' ) && current_user_can( 'manage_options' );
    }

    /** A combined order's live orders, per combined order id, once its packing copy's lines were read (10.42.1). */
    private static $box_live = [];

    /** The small note's words for a kind from FisHotel_Ship_Day::item_box_note_kind() ('' for none). */
    public static function box_copy_note_text( $kind ) {
        $words = [ 'gift_card' => 'check your e-mail', 'ea' => 'ships separately', 'not_in_box' => 'not in this box' ];
        return $words[ (string) $kind ] ?? '';
    }

    /** One line's data with the small note after its name (in smaller, lighter type), when it has one. */
    private static function with_note( array $data, $kind ) {
        $text = self::box_copy_note_text( $kind );
        if ( '' !== $text ) {
            $data['name'] = (string) ( $data['name'] ?? '' ) . ' <span class="fishotel-box-copy-note" style="font-size:8pt;font-weight:normal;color:#555555;">' . esc_html( '(' . $text . ')' ) . '</span>';
        }
        return $data;
    }

    /**
     * A line's details (a choice, a gift card's recipient) as the invoice
     * plugin prints them under any line it lists itself
     * (wpo_ips_display_item_meta(), echo off), so a line read from its own
     * order looks like a copied one. '' when the plugin's function is
     * missing or fails on the line.
     */
    private static function source_line_meta( $li ) {
        if ( ! function_exists( 'wpo_ips_display_item_meta' ) ) {
            return '';
        }
        try {
            $html = wpo_ips_display_item_meta( $li, [ 'echo' => false ] );
        } catch ( \Throwable $e ) {
            return '';
        }
        return is_string( $html ) ? $html : '';
    }

    /**
     * The invoice plugin's data for a line of a source order that the
     * combined order holds no copy of (the theme 1.36.0 does not copy a gift
     * card or a line not shipped): its name (escaped), details, quantity and price —
     * that order's own line subtotal, as the plugin prints it — then the
     * plugin's own per-line filter with that order, as for any line.
     */
    private static function source_line_data( $o, $li, $lid ) {
        $product  = method_exists( $li, 'get_product' ) ? $li->get_product() : null;
        $product  = is_object( $product ) ? $product : null;
        $qty      = method_exists( $li, 'get_quantity' ) ? $li->get_quantity() : 1;
        $price    = method_exists( $o, 'get_formatted_line_subtotal' ) ? (string) $o->get_formatted_line_subtotal( $li ) : '';
        $data     = [
            'item_id'      => (int) $lid,
            'row_class'    => 'item-' . (int) $lid,
            'product_id'   => method_exists( $li, 'get_product_id' ) ? (int) $li->get_product_id() : 0,
            'variation_id' => method_exists( $li, 'get_variation_id' ) ? (int) $li->get_variation_id() : 0,
            'name'         => esc_html( method_exists( $li, 'get_name' ) ? (string) $li->get_name() : '' ),
            'quantity'     => $qty,
            'line_subtotal' => $price,
            'line_total'   => $price,
            'price'        => $price,
            'order_price'  => $price,
            'item'         => $li,
            'product'      => $product,
            'sku'          => null !== $product && method_exists( $product, 'get_sku' ) ? (string) $product->get_sku() : '',
            'weight'       => null !== $product && method_exists( $product, 'get_weight' ) ? (string) $product->get_weight() : '',
            'thumbnail'    => '',
            'meta'         => self::source_line_meta( $li ),
        ];
        $data = function_exists( 'apply_filters' ) ? apply_filters( 'wpo_wcpdf_order_item_data', $data, $o, self::INVOICE_DOC ) : $data;
        return is_array( $data ) ? $data : [];
    }

    /**
     * wpo_wcpdf_order_items_data (the invoice plugin's list of lines, built
     * fresh for each PDF it makes): on the packing copy only, EVERY line the
     * customer paid for is listed, with its quantity and price, so the list
     * adds up to the subtotal; a line that is not in the box gets a small
     * note after its name (FisHotel_Ship_Day::item_box_note_kind(): a gift
     * card "(check your e-mail)", a line the supplier ships "(ships
     * separately)", anything else not in the box "(not in this box)"). On a
     * COMBINED order's copy the lines are its live orders' lines in their own
     * order: the combined order's copy of a line when it has one, else the
     * line read from its own order (the theme 1.36.0 does not copy a gift
     * card or a line not shipped) — each once. The totals are not touched
     * here. Every other request — the e-mail attachment, My Account, the
     * order screen's own button, a packing slip — gets the list as it came.
     * Also as it came when the plugin keeps a stored copy of its PDFs
     * ("archive_pdf"): that stored copy could be the one e-mailed later.
     *
     * @param array  $items         Line data keyed by item id (each with 'item').
     * @param object $order         The order.
     * @param string $document_type 'invoice', 'packing-slip', ...
     * @return array
     */
    public static function packing_copy_items( $items, $order, $document_type = '' ) {
        if ( ! is_array( $items ) || self::INVOICE_DOC !== (string) $document_type || ! is_object( $order ) || ! method_exists( $order, 'get_id' ) || ! self::is_packing_copy_request() ) {
            return $items;
        }
        if ( ! empty( self::invoice_settings()['archive_pdf'] ) ) {
            return $items; // the plugin keeps a stored copy of its PDFs: that copy could be the one e-mailed later
        }
        $item_of = function ( $data ) {
            return is_array( $data ) && isset( $data['item'] ) && is_object( $data['item'] ) ? $data['item'] : null;
        };
        $in_box = FisHotel_Ship_Day::box_orders( $order );
        if ( ! is_object( $in_box['wrapper'] ?? null ) || ! $in_box['orders'] ) {
            $out = [];
            foreach ( $items as $key => $data ) {
                $item        = $item_of( $data );
                $out[ $key ] = null === $item ? $data : self::with_note( $data, FisHotel_Ship_Day::item_box_note_kind( $item ) );
            }
            return $out;
        }
        self::$box_live[ (int) $order->get_id() ] = $in_box['orders'];
        // The combined order's copies, by the order line they were copied from.
        $copy_of = [];
        foreach ( $items as $key => $data ) {
            $item = $item_of( $data );
            if ( null === $item || ! method_exists( $item, 'get_meta' ) ) {
                continue;
            }
            $src = (int) FisHotel_Ship_Day::scalar_meta( $item->get_meta( '_fishotel_source_order' ) ) . ':' . (int) FisHotel_Ship_Day::scalar_meta( $item->get_meta( '_fishotel_source_line_item_id' ) );
            if ( '0:0' !== $src && ! isset( $copy_of[ $src ] ) ) {
                $copy_of[ $src ] = $key;
            }
        }
        $out  = [];
        $used = [];
        foreach ( $in_box['orders'] as $o ) {
            foreach ( (array) $o->get_items( 'line_item' ) as $iid => $li ) {
                if ( ! is_object( $li ) ) {
                    continue;
                }
                $lid  = method_exists( $li, 'get_id' ) ? (int) $li->get_id() : (int) $iid;
                $src  = (int) $o->get_id() . ':' . $lid;
                $kind = FisHotel_Ship_Day::item_box_note_kind( $li ); // read on the customer's own line (an N/A mark is not copied)
                if ( isset( $copy_of[ $src ] ) ) {
                    $key          = $copy_of[ $src ];
                    $used[ $key ] = true;
                    $out[ $key ]  = self::with_note( $items[ $key ], $kind );
                    continue;
                }
                $data = self::source_line_data( $o, $li, $lid );
                if ( $data ) {
                    $out[ 'fishotel-' . $src ] = self::with_note( $data, $kind );
                }
            }
        }
        foreach ( $items as $key => $data ) { // anything else on the combined order stays, after them, as it came
            if ( ! isset( $used[ $key ] ) ) {
                $out[ $key ] = $data;
            }
        }
        return $out;
    }

    /**
     * wpo_wcpdf_woocommerce_totals, priority 30 — after the theme's refund
     * rows (20) (10.42.1): on the packing copy of a COMBINED
     * order's invoice only (its lines were read by packing_copy_items() in
     * this request), the totals are what was paid for the orders in the box —
     * each summed over them: subtotal, discount, shipping, fees and credits,
     * tax, payment method, total, refunds. The combined order's own total is
     * its items' subtotal only (the theme sets it so), with no shipping,
     * discount, tax or payment. Every other order, request or document gets
     * its totals as they came. The rows are the whole list (the combined
     * order's own rows, refunds included, would be its items only); new rows
     * have fishotel_* keys (the plugin hides a "payment_method" row).
     *
     * @param array  $totals The invoice plugin's totals rows (label, value).
     * @param object $order  The order.
     * @return array
     */
    public static function packing_copy_totals( $totals, $order ) {
        if ( ! is_array( $totals ) || ! is_object( $order ) || ! method_exists( $order, 'get_id' ) || ! self::is_packing_copy_request() || ! empty( self::invoice_settings()['archive_pdf'] ) ) {
            return $totals;
        }
        $live = self::$box_live[ (int) $order->get_id() ] ?? [];
        if ( ! $live || ! function_exists( 'wc_price' ) ) {
            return $totals;
        }
        $sum = [ 'subtotal' => 0.0, 'discount' => 0.0, 'shipping' => 0.0, 'fees' => 0.0, 'tax' => 0.0, 'total' => 0.0, 'refunded' => 0.0 ];
        $pay = [];
        foreach ( $live as $o ) {
            $sum['subtotal'] += (float) $o->get_subtotal();
            $sum['discount'] += (float) $o->get_total_discount();
            $sum['shipping'] += (float) $o->get_shipping_total();
            $sum['fees']     += (float) $o->get_total_fees();
            $sum['tax']      += (float) $o->get_total_tax();
            $sum['total']    += (float) $o->get_total();
            $sum['refunded'] += (float) $o->get_total_refunded();
            $title            = trim( (string) $o->get_payment_method_title() );
            if ( '' !== $title ) {
                $pay[ $title ] = true;
            }
        }
        $money = function ( $amount ) use ( $order ) {
            $currency = method_exists( $order, 'get_currency' ) ? (string) $order->get_currency() : '';
            return $amount < 0 ? '-' . wc_price( -$amount, [ 'currency' => $currency ] ) : wc_price( $amount, [ 'currency' => $currency ] );
        };
        $out = [ 'cart_subtotal' => [ 'label' => 'Subtotal', 'value' => $money( $sum['subtotal'] ) ] ];
        if ( $sum['discount'] > 0.004 ) {
            $out['discount'] = [ 'label' => 'Discount', 'value' => $money( -$sum['discount'] ) ];
        }
        $out['shipping'] = [ 'label' => 'Shipping', 'value' => $money( $sum['shipping'] ) ];
        if ( abs( $sum['fees'] ) > 0.004 ) {
            $out['fishotel_fees'] = [ 'label' => 'Fees and credits', 'value' => $money( $sum['fees'] ) ];
        }
        if ( $sum['tax'] > 0.004 ) {
            $out['fishotel_tax'] = [ 'label' => 'Tax', 'value' => $money( $sum['tax'] ) ];
        }
        if ( $pay ) {
            $out['fishotel_payment'] = [ 'label' => 'Payment method', 'value' => esc_html( implode( ', ', array_keys( $pay ) ) ) ];
        }
        $out['fishotel_total'] = [ 'label' => 'Total', 'value' => $money( $sum['total'] ) ];
        if ( $sum['refunded'] > 0.004 ) {
            $out['fishotel_refunded'] = [ 'label' => 'Refunded', 'value' => $money( -$sum['refunded'] ) ];
            $out['fishotel_net']      = [ 'label' => 'Total after refunds', 'value' => $money( $sum['total'] - $sum['refunded'] ) ];
        }
        return $out;
    }

    /**
     * wpo_wcpdf_after_order_details: under the totals of the packing copy of
     * a COMBINED order's invoice, one plain line naming the orders in the box
     * and that the totals are what was paid for them. Nothing is left off
     * the list any more, so nothing else is said. Nothing on any other
     * document or request.
     */
    public static function packing_copy_note( $document_type, $order ) {
        if ( self::INVOICE_DOC !== (string) $document_type || ! is_object( $order ) || ! method_exists( $order, 'get_id' ) ) {
            return;
        }
        $live = self::$box_live[ (int) $order->get_id() ] ?? [];
        if ( ! $live ) {
            return;
        }
        $numbers = [];
        foreach ( $live as $o ) {
            $numbers[] = '#' . $o->get_order_number();
        }
        // (Their customer notes are already on it: the theme prints them on the combined invoice.)
        $text = 'In this box: orders ' . implode( ', ', $numbers ) . '. The totals above are what was paid for those orders, shipping included.';
        echo '<p class="fishotel-packing-copy-note" style="margin-top:4mm;font-size:9pt;">' . esc_html( $text ) . '</p>';
    }

    /** One order's line items as the plain arrays invoice_product_ids() reads. */
    public static function order_lines( $order ) {
        $lines = [];
        if ( ! is_object( $order ) || ! method_exists( $order, 'get_items' ) ) {
            return $lines;
        }
        foreach ( (array) $order->get_items( 'line_item' ) as $item_id => $item ) {
            if ( ! is_object( $item ) ) {
                continue;
            }
            $meta = [];
            foreach ( [ FisHotel_Ship_Day::META_LINE_STATUS, FisHotel_Ship_Day::META_INV_FISH, FisHotel_Ship_Day::META_INV_PRODUCT_ID ] as $key ) {
                $v            = method_exists( $item, 'get_meta' ) ? $item->get_meta( $key ) : '';
                $meta[ $key ] = is_scalar( $v ) ? $v : '';
            }
            $qty = method_exists( $item, 'get_quantity' ) ? (int) $item->get_quantity() : 1;
            if ( method_exists( $order, 'get_qty_refunded_for_item' ) ) {
                $qty -= abs( (int) $order->get_qty_refunded_for_item( method_exists( $item, 'get_id' ) ? (int) $item->get_id() : (int) $item_id ) );
            }
            $product = method_exists( $item, 'get_product' ) ? $item->get_product() : null;
            $lines[] = [
                'name'         => method_exists( $item, 'get_name' ) ? (string) $item->get_name() : '',
                'product_name' => is_object( $product ) && method_exists( $product, 'get_name' ) ? (string) $product->get_name() : '',
                'product_id'   => method_exists( $item, 'get_product_id' ) ? (int) $item->get_product_id() : 0,
                'variation_id' => method_exists( $item, 'get_variation_id' ) ? (int) $item->get_variation_id() : 0,
                'categories'   => FisHotel_Ship_Day::product_category_slugs( $product ),
                'qty'          => $qty,
                'meta'         => $meta,
            ];
        }
        return $lines;
    }

    /**
     * What one product sheet prints (Step 7c of the old routine): the
     * product's title, image, price and description lines. null when the
     * product is gone.
     *
     * @return array{title:string,price:string,image:string,lines:string[]}|null
     */
    public static function product_sheet( $product_id ) {
        if ( ! function_exists( 'wc_get_product' ) ) {
            return null;
        }
        $product = wc_get_product( (int) $product_id );
        if ( ! is_object( $product ) ) {
            return null;
        }
        $price = '';
        if ( method_exists( $product, 'get_price' ) && '' !== (string) $product->get_price() ) {
            $amount = function_exists( 'wc_get_price_to_display' ) ? wc_get_price_to_display( $product ) : (float) $product->get_price();
            $price  = function_exists( 'wc_price' ) ? self::price_text( wc_price( $amount ) ) : '$' . number_format( (float) $amount, 2 );
        }
        $image    = '';
        $image_id = method_exists( $product, 'get_image_id' ) ? (int) $product->get_image_id() : 0;
        if ( $image_id > 0 && function_exists( 'wp_get_attachment_image_url' ) ) {
            $image = (string) wp_get_attachment_image_url( $image_id, 'large' );
        }
        $desc = method_exists( $product, 'get_description' ) ? (string) $product->get_description() : '';
        return [
            'title' => FisHotel_Ship_Day::clean_text( method_exists( $product, 'get_name' ) ? (string) $product->get_name() : '' ),
            'price' => $price,
            'image' => $image,
            'lines' => self::sheet_lines( $desc ),
        ];
    }

    /**
     * Everything the browser needs to make the two files for a delivery date,
     * boxes in the pick list's order (FisHotel_Ship_Day::load_orders() +
     * build_destination(), exactly as the pick list builds them).
     *
     * @return array|WP_Error
     */
    public static function plan( $delivery_ymd ) {
        $ymd = trim( (string) $delivery_ymd );
        if ( ! FisHotel_Ship_Day::is_ymd( $ymd ) ) {
            return new WP_Error( 'fishotel_paperwork_date', 'Pick a valid delivery date.' );
        }
        if ( ! function_exists( 'wc_get_orders' ) ) {
            return new WP_Error( 'fishotel_paperwork_wc', 'WooCommerce is not active.' );
        }

        $settings = self::settings();
        $warnings = [];

        $wpo = self::invoice_plugin_active();
        if ( ! $wpo ) {
            $warnings[] = 'The "PDF Invoices & Packing Slips for WooCommerce" plugin is not active, so the Brother file has no invoices — only the acclimation sheets, the pick list and the weather overview.';
        }
        $too_big     = ' is over ' . (int) ( self::MAX_STATIC_BYTES / 1048576 ) . ' MB — skipped. Is it the right file? Choose it under Paperwork settings.';
        $acclimation = self::static_file( $settings['acclimation_id'], $problem );
        if ( ! $acclimation ) {
            $warnings[] = 'too_big' === $problem ? 'The chosen acclimation sheet PDF' . $too_big : 'No acclimation sheet PDF is chosen (or it is gone from the Media Library) — skipped. Choose it under Paperwork settings.';
        }
        $labels = self::static_file( $settings['labels_id'], $problem );
        if ( ! $labels ) {
            $warnings[] = 'too_big' === $problem ? 'The chosen shipping-labels PDF' . $too_big : 'No shipping-labels PDF is chosen (or it is gone from the Media Library) — skipped. Choose it under Paperwork settings.';
        }

        $loaded = FisHotel_Ship_Day::load_orders( $ymd );
        if ( $loaded['truncated'] ) {
            $warnings[] = 'Only the first ' . (int) FisHotel_Ship_Day::LIMIT . ' orders of this delivery date are included — the pick list stops there too.';
        }

        $dests     = [];
        $boxes     = [];
        $sheets    = [];
        $built     = [];
        $make_only = [];
        FisHotel_Ship_Day::tanks_begin( $loaded['orders'] ); // the tank beside each fish, as on the printed pick list
        try {
            foreach ( $loaded['orders'] as $order ) {
                $built[] = FisHotel_Ship_Day::build_destination( $order, $ymd );
            }
        } finally {
            FisHotel_Ship_Day::tanks_end();
        }
        foreach ( $loaded['orders'] as $index => $order ) {
            $dest    = $built[ $index ];
            $dests[] = $dest;
            $in_box  = FisHotel_Ship_Day::box_orders( $order );
            $status  = method_exists( $order, 'get_status' ) ? (string) $order->get_status() : '';
            // Held, nothing to box, or every source dead: on the pick list,
            // but no invoice (it would be numbered for good), labels or sheet.
            $skip = 'no_live_source' === $in_box['state'] ? 'no_live_source' : self::box_skip( $status, $dest );
            if ( '' !== $skip ) {
                // Only gift cards or other items that are not shipped (the pick
                // list's own rule leaves them off): no box goes out, so no
                // invoice printed, no labels, no sheet — but each such order's
                // own invoice is still MADE, so the customer keeps the Invoice
                // button in My Account and the Today page counts it.
                $made_only = [];
                if ( 'nothing_to_ship' === $skip && $wpo ) {
                    foreach ( $in_box['orders'] as $o ) {
                        $counts = FisHotel_Ship_Day::pack_counts( $o );
                        if ( 0 === $counts['pack'] && $counts['gift_card'] > 0 ) {
                            $url = self::invoice_url( $o );
                            if ( '' !== $url ) {
                                $made_only[] = [ 'order_id' => (int) $o->get_id(), 'number' => (string) $o->get_order_number(), 'url' => $url ];
                            }
                        }
                    }
                }
                if ( $made_only ) {
                    $warnings[] = 'No invoice printed for ' . $dest['label'] . ': nothing to pack — only gift cards or other items that are not shipped, so no box goes out and it has no paperwork. Its own invoice is still made, for the customer\'s account.';
                    foreach ( $made_only as $m ) {
                        $make_only[] = $m;
                    }
                } else {
                    $warnings[] = self::box_warning( $skip, $dest['label'], $status );
                }
                continue;
            }
            $note = self::box_warning( $in_box['state'], $dest['label'] );
            if ( '' !== $note ) {
                $warnings[] = $note;
            }
            $invoices = [];
            $products = [];
            $make     = [];
            if ( $wpo ) {
                $to_make = [];
                foreach ( self::box_invoice_orders( $in_box, $dest['label'], $warnings, $to_make ) as $o ) {
                    $number = (string) $o->get_order_number();
                    $url    = self::invoice_url( $o );
                    if ( '' === $url ) {
                        $warnings[] = 'Order #' . $number . ': the invoice plugin gave no invoice link — its invoice is not in the file.';
                    } else {
                        $invoices[] = [ 'order_id' => (int) $o->get_id(), 'number' => $number, 'url' => self::packing_copy_url( $url ) ];
                    }
                }
                // Made, not printed: the plugin's plain link (never the packing copy).
                foreach ( $to_make as $o ) {
                    $url = self::invoice_url( $o );
                    if ( '' !== $url ) {
                        $make[] = [ 'order_id' => (int) $o->get_id(), 'number' => (string) $o->get_order_number(), 'url' => $url ];
                    }
                }
            }
            // Product sheets: still read from the live orders inside the box (their own lines, with their line status).
            foreach ( $in_box['orders'] as $o ) {
                $number = (string) $o->get_order_number();
                foreach ( self::invoice_product_ids( self::order_lines( $o ) ) as $pid ) {
                    if ( ! array_key_exists( $pid, $sheets ) ) {
                        $sheets[ $pid ] = self::product_sheet( $pid );
                        if ( null === $sheets[ $pid ] ) {
                            $warnings[] = 'Order #' . $number . ': invoice product #' . $pid . ' no longer exists — no product sheet for it.';
                        }
                    }
                    if ( null !== $sheets[ $pid ] && ! in_array( $pid, $products, true ) ) {
                        $products[] = $pid;
                    }
                }
            }
            $boxes[] = [
                'label'    => $dest['label'],
                'customer' => $dest['customer'],
                'invoices' => $invoices,
                'make'     => $make,
                'sheets'   => $products,
            ];
        }

        $sheet_map = [];
        foreach ( $sheets as $pid => $sheet ) {
            if ( null !== $sheet ) {
                $sheet_map[ (string) $pid ] = $sheet;
            }
        }

        return [
            'delivery'       => $ymd,
            'ship'           => FisHotel_Ship_Day::ship_date_for( $ymd ),
            'files'          => self::file_names( $ymd ),
            'label_copies'   => $settings['label_copies'],
            'invoice_plugin' => $wpo,
            'acclimation'    => $acclimation,
            'labels'         => $labels,
            'boxes'          => $boxes,
            'make'           => $make_only,
            'sheets'         => (object) $sheet_map,
            'pages'          => $dests ? FisHotel_Ship_Day::print_pages( $ymd, $dests, FisHotel_Ship_Day::totals( $dests ) ) : null,
            'warnings'       => $warnings,
        ];
    }

    /**
     * Local pickups (10.39): the same plan shape for a day's PAID pickups —
     * each order once (not yet printed), oldest first — or for one order
     * ($order_id, "Print again"). Each pickup is a "box" of its own: its
     * invoice (the invoice plugin's own link, as for a shipped box) and one
     * acclimation sheet. Nothing for the carrier or the box: no shipping
     * labels, no product sheets, no pick list. One Brother file, named for
     * the Print Watcher (BROTHER_ prefix). Reads only; the browser reports
     * what it put in the file (mark_pickups_printed()).
     *
     * @return array|WP_Error
     */
    public static function pickup_plan( $day, $order_id = 0 ) {
        $day      = trim( (string) $day );
        $order_id = (int) $order_id;
        if ( ! class_exists( 'FisHotel_Pickup' ) ) {
            return new WP_Error( 'fishotel_pickup_off', 'Local pickup is not loaded.' );
        }
        $settings = self::settings();
        $wpo      = self::invoice_plugin_active();
        $warnings = [];
        if ( ! $wpo ) {
            $warnings[] = 'The "PDF Invoices & Packing Slips for WooCommerce" plugin is not active, so there are no invoices to print.';
        }
        $acclimation = self::static_file( $settings['acclimation_id'], $problem );
        if ( ! $acclimation ) {
            $warnings[] = 'No acclimation sheet PDF is chosen (or it is gone from the Media Library) — skipped. Choose it under Paperwork settings.';
        }
        $orders = [];
        if ( $order_id > 0 ) {
            $o = FisHotel_Order_Meta::order( $order_id );
            if ( ! $o || ! FisHotel_Pickup::handles( $o ) ) {
                return new WP_Error( 'fishotel_pickup_not', 'Order #' . $order_id . ' is not a local pickup.' );
            }
            if ( ! FisHotel_Pickup::is_paid( $o ) ) {
                return new WP_Error( 'fishotel_pickup_unpaid', 'Order #' . $o->get_order_number() . ' is not paid yet — its invoice is printed once it is paid.' );
            }
            $orders = [ $o ];
        } elseif ( ! FisHotel_Delivery_Rules::is_ymd( $day ) ) {
            return new WP_Error( 'fishotel_pickup_day', 'That is not a pickup day.' );
        } else {
            $found = FisHotel_Order_Meta::query( [ 'status' => [ 'processing', 'on-hold' ], 'limit' => -1 ], [ [ 'key' => FisHotel_Pickup::META, 'value' => '1', 'compare' => '=' ] ] );
            foreach ( $found as $o ) {
                if ( FisHotel_Pickup::date( $o ) !== $day ) {
                    continue;
                }
                if ( 'processing' !== $o->get_status() || ! FisHotel_Pickup::is_paid( $o ) ) {
                    $warnings[] = 'Order #' . $o->get_order_number() . ': not paid yet — left out.';
                    continue;
                }
                if ( '' !== trim( (string) $o->get_meta( FisHotel_Pickup::META_PRINTED ) ) ) {
                    continue; // each order once; "Print again" on its row
                }
                $orders[] = $o;
            }
            usort( $orders, function ( $a, $b ) { return $a->get_id() <=> $b->get_id(); } );
        }
        $boxes = [];
        $ids   = [];
        foreach ( $orders as $o ) {
            $number   = (string) $o->get_order_number();
            $invoices = [];
            if ( $wpo ) {
                $url = self::invoice_url( $o );
                if ( '' === $url ) {
                    $warnings[] = 'Order #' . $number . ': the invoice plugin gave no invoice link — its invoice is not in the file.';
                } else {
                    $invoices[] = [ 'order_id' => (int) $o->get_id(), 'number' => $number, 'url' => $url ];
                }
            }
            $ids[]   = (int) $o->get_id();
            $boxes[] = [
                'label'    => 'Order #' . $number . ' — local pickup',
                'customer' => trim( $o->get_billing_first_name() . ' ' . $o->get_billing_last_name() ),
                'invoices' => $invoices,
                'sheets'   => [],
            ];
        }
        if ( $order_id > 0 ) {
            $name = 'BROTHER_pickup_' . $order_id . '.pdf';
        } else {
            $part = count( $ids ) > 6 ? $ids[0] . '-to-' . end( $ids ) : implode( '-', $ids );
            $name = 'BROTHER_pickups_' . $day . ( '' !== $part ? '_' . $part : '' ) . '.pdf';
        }
        return [
            'kind'           => 'pickups',
            'delivery'       => $day,
            'ship'           => $day,
            'files'          => [ 'brother' => $name, 'rx' => '' ],
            'label_copies'   => 1,
            'invoice_plugin' => $wpo,
            'acclimation'    => $acclimation,
            'labels'         => null,
            'boxes'          => $boxes,
            'sheets'         => (object) [],
            'pages'          => null,
            'orders'         => $ids,
            'warnings'       => $warnings,
        ];
    }

    /**
     * The browser put these pickups' invoices in a file: remember it on each
     * order (the "printed" tick on its row), so the day's button prints each
     * order once. Only marked local pickups are written.
     *
     * @return int[] the ids marked
     */
    public static function mark_pickups_printed( array $ids ) {
        $done = [];
        $now  = function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' );
        foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
            $o = $id > 0 ? FisHotel_Order_Meta::order( $id ) : null;
            if ( ! $o || ! class_exists( 'FisHotel_Pickup' ) || '1' !== (string) $o->get_meta( FisHotel_Pickup::META ) || ! FisHotel_Pickup::is_paid( $o ) ) {
                continue;
            }
            FisHotel_Order_Meta::update( $o, FisHotel_Pickup::META_PRINTED, $now );
            $done[] = $id;
        }
        return $done;
    }

    /** PDFs in the Media Library, newest first (attachment id => label). */
    public static function pdf_choices() {
        if ( ! function_exists( 'get_posts' ) ) {
            return [];
        }
        $posts = get_posts( [
            'post_type'      => 'attachment',
            'post_mime_type' => self::PDF_MIME,
            'post_status'    => 'inherit',
            'posts_per_page' => self::PDF_LIST_LIMIT,
            'orderby'        => 'date',
            'order'          => 'DESC',
        ] );
        $out = [];
        foreach ( (array) $posts as $p ) {
            if ( is_object( $p ) && isset( $p->ID ) ) {
                $file           = function_exists( 'get_attached_file' ) ? basename( (string) get_attached_file( (int) $p->ID ) ) : '';
                $title          = isset( $p->post_title ) ? (string) $p->post_title : '';
                $out[ (int) $p->ID ] = trim( $title . ( '' !== $file && $file !== $title ? ' (' . $file . ')' : '' ) );
            }
        }
        return $out;
    }

    /** Load the PDF library, the Print Watcher hand-over and the button's script on the Ship Day page only. */
    public static function enqueue() {
        if ( ! function_exists( 'wp_enqueue_script' ) || ! function_exists( 'plugins_url' ) || ! defined( 'FISHOTEL_PLUGIN_FILE' ) ) {
            return;
        }
        wp_enqueue_script( self::LIB_HANDLE, plugins_url( 'assists/vendor/pdf-lib/pdf-lib.min.js', FISHOTEL_PLUGIN_FILE ), [], self::LIB_VERSION, true );
        $ver = defined( 'FISHOTEL_VERSION' ) ? FISHOTEL_VERSION : false;
        wp_enqueue_script( self::WATCHER_HANDLE, plugins_url( 'assists/ship-day/print-watcher.js', FISHOTEL_PLUGIN_FILE ), [], $ver, true );
        wp_enqueue_script( self::SCRIPT_HANDLE, plugins_url( 'assists/ship-day/paperwork.js', FISHOTEL_PLUGIN_FILE ), [ self::LIB_HANDLE, self::WATCHER_HANDLE ], $ver, true );
    }

    /** The button beside Build Ship Day. Its request carries its own nonce. */
    public static function button_html( $ajax_url ) {
        return '<button type="button" id="fh-sd-paperwork" data-ajax="' . esc_attr( $ajax_url ) . '" data-action="' . esc_attr( self::PLAN_ACTION ) . '" data-nonce="' . esc_attr( wp_create_nonce( self::PLAN_ACTION ) ) . '" style="background:#2e7d32;color:#fff;font-weight:700;border:none;border-radius:6px;padding:8px 24px;font-size:13px;cursor:pointer;">Print the day&rsquo;s paperwork</button>';
    }

    /**
     * Progress + result area, the "Send to the printers" box (empty here:
     * print-watcher.js fills it, in the browser only, and leaves it hidden
     * where it has nothing to say), and the settings form (admin-only: the
     * page is manage_options already, and the form posts to admin-post.php
     * with its own nonce).
     *
     * @param array      $settings normalize_settings() output.
     * @param array      $choices  pdf_choices() output.
     * @param bool       $saved    Show "Saved." (after the form).
     */
    public static function panel_html( array $settings, array $choices, $saved = false ) {
        $h  = '<div id="fh-sd-paperwork-status" style="display:none;margin:4px 0 10px;font-size:13px;color:#ddd;"></div>';
        $h .= '<ul id="fh-sd-paperwork-warnings" style="display:none;margin:0 0 10px 18px;padding:0;font-size:13px;color:#f0c060;"></ul>';
        $h .= '<div id="fh-sd-paperwork-files" style="display:none;margin:0 0 12px;font-size:13px;"></div>';
        $h .= '<div id="fh-sd-paperwork-send" style="display:none;margin:0 0 12px;padding:10px 12px;border:1px solid #444;border-radius:6px;font-size:13px;color:#ddd;"></div>';

        $h .= '<details style="margin-top:6px;color:#ddd;font-size:13px;"' . ( $saved ? ' open' : '' ) . '>';
        $h .= '<summary style="cursor:pointer;color:#2986cc;">Paperwork settings</summary>';
        if ( $saved ) {
            $h .= '<p style="color:#7bd88f;margin:8px 0;">Saved.</p>';
        }
        $h .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:10px;">';
        $h .= '<input type="hidden" name="action" value="' . esc_attr( self::SAVE_ACTION ) . '">';
        $h .= wp_nonce_field( self::SAVE_ACTION, '_wpnonce', true, false );
        $h .= self::pdf_select_html( 'acclimation_id', 'Acclimation sheet (Brother, one per box)', (int) $settings['acclimation_id'], $choices );
        $h .= self::pdf_select_html( 'labels_id', 'Shipping labels (RX106HD)', (int) $settings['labels_id'], $choices );
        $h .= '<p style="margin:8px 0;"><label for="fh-sd-label-copies" style="display:block;color:#aaa;font-size:12px;margin-bottom:4px;">Shipping labels per box</label>';
        $h .= '<input type="number" id="fh-sd-label-copies" name="label_copies" min="1" max="' . (int) self::MAX_COPIES . '" value="' . (int) $settings['label_copies'] . '" style="width:80px;padding:5px 8px;border-radius:4px;border:1px solid #555;background:#2a2a2a;color:#fff;"></p>';
        $h .= '<p style="color:#aaa;font-size:12px;margin:6px 0;">Upload the PDFs once under <a href="' . esc_url( admin_url( 'media-new.php' ) ) . '" style="color:#2986cc;">Media &rarr; Add New</a>, then choose them here. A file that is not chosen is skipped with a warning.</p>';
        $h .= '<p style="color:#aaa;font-size:12px;margin:6px 0;">Print Watcher: in Chrome or Edge on the shop PC, <strong>Send to the printers</strong> puts the two files straight into the Print Watcher&rsquo;s folder (Documents &rarr; FisHotel-PrintQueue), and the Print Watcher prints each on its own printer. Choose the folder once; that browser remembers it (&ldquo;change&rdquo; picks another, &ldquo;forget&rdquo; stops using it). The Print Watcher must be running &mdash; the fish icon near the clock. Nothing about it is saved on the website, and the links to open or download each file stay as they are.</p>';
        $h .= '<p style="color:#aaa;font-size:12px;margin:6px 0;">Invoices (Brother): A combined box gets ONE invoice, the combined order&rsquo;s, which lists every order in the box. A box with only one order left, an order on its own and a local pickup get that order&rsquo;s own invoice. On the printed combined invoice the totals are what was paid for the orders in the box (shipping, discounts and payment included), and a line under them gives the customer&rsquo;s own order numbers. Each order&rsquo;s own invoice is still made (not printed), so the customer keeps the Invoice button in My Account and the Today page counts it. When the combined invoice cannot be trusted (an order in the box was cancelled, the orders are for different customers, names or addresses, the combined order&rsquo;s own name or address is not the orders&rsquo;, the items do not match, the invoice plugin keeps stored copies, or it gives none), each order&rsquo;s own invoice is printed and a line above says why. An order with nothing to pack (only gift cards or items the supplier ships) gets no printed invoice; its own invoice is still made. On the printed invoice, gift cards and items the supplier ships are left off, with one line under the totals naming them; the invoice the customer gets by e-mail or opens in My Account is not changed.</p>';
        $h .= '<p style="color:#aaa;font-size:12px;margin:6px 0;">Invoice product sheets (RX106HD): an invoice that checkout split into one line per fish gets no product sheet, because its paper invoice already lists every fish. An invoice kept as one line still gets its product sheet after the shipping labels.</p>';
        $h .= '<p style="color:#aaa;font-size:12px;margin:6px 0;">Only Processing and Fulfillment boxes with something to box get paperwork; on-hold boxes, weather HOLD boxes and boxes with nothing left to ship are listed as warnings instead. The pick list and weather overview at the end of the Brother file are drawn from the same rows and words as the printed pick list, so they read the same but the layout is close, not identical.</p>';
        $h .= '<button type="submit" style="background:#1e6fa5;color:#fff;font-weight:700;border:none;border-radius:6px;padding:6px 18px;font-size:13px;cursor:pointer;">Save paperwork settings</button>';
        $h .= '</form></details>';
        return $h;
    }

    /** One "choose a PDF" select. The current choice is listed even when it is older than the list. */
    private static function pdf_select_html( $name, $label, $current, array $choices ) {
        if ( $current > 0 && ! isset( $choices[ $current ] ) ) {
            $choices = [ $current => 'Current choice (#' . $current . ')' ] + $choices;
        }
        $id  = 'fh-sd-' . str_replace( '_', '-', $name );
        $h   = '<p style="margin:8px 0;"><label for="' . esc_attr( $id ) . '" style="display:block;color:#aaa;font-size:12px;margin-bottom:4px;">' . esc_html( $label ) . '</label>';
        $h  .= '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" style="min-width:320px;padding:5px 8px;border-radius:4px;border:1px solid #555;background:#2a2a2a;color:#fff;">';
        $h  .= '<option value="0">&mdash; none &mdash;</option>';
        foreach ( $choices as $aid => $text ) {
            $h .= '<option value="' . (int) $aid . '"' . ( (int) $aid === $current ? ' selected' : '' ) . '>' . esc_html( $text ) . '</option>';
        }
        $h .= '</select></p>';
        return $h;
    }
}
