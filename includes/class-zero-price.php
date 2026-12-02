<?php
/**
 * No $0.00 fish from a missing Selling Price (10.40).
 *
 * Until 10.39 a Master Fish saved with its "Selling Price" box empty stored 0
 * (floatval('') = 0), and the Master Fish → product sync (sync_price_master_to_woo
 * on updated_post_meta) copied that 0 into the shop product's Regular price and
 * price. WooCommerce sells a product whose price is 0, so the fish could be
 * bought for $0.00. The same 0 came from a PRICE cell left blank in "Import
 * Master Prices", and "Create Woo Product" on a Master Fish with no price made a
 * product priced at 0.
 *
 * From 10.40 the rule is one sentence: only a Selling Price above 0 ever becomes
 * a shop price.
 *
 *   SHOP PRICE      shop_price(): a plain number above 0. Blank, missing, not a
 *                   number, 0, 0.00 or below 0 is "no Selling Price yet".
 *   MASTER BOX      master_box(): what a Master Fish save does with the box.
 *                   Above 0 → stored (and copied to the product, as before);
 *                   anything else → the Master Fish has no Selling Price and the
 *                   product keeps the price it has (none = WooCommerce cannot
 *                   sell it); not posted at all → nothing changes.
 *   IMPORT          import_price(): a PRICE cell with no price above 0 is skipped
 *                   and named on the results. A comma counts only as a thousands
 *                   comma ("1,200"); any other comma ("12,50") is skipped, never
 *                   guessed at.
 *   THE WORDS       after_save_notice(), box_hint(), import_skipped_line(),
 *                   new_product_notice(): what the person saving reads.
 *   $0.00 LIST      sells_for_nothing() / zero_fields() / price_sql() /
 *                   list_html(): "Fish for sale at $0.00" — fish (a Master
 *                   Fish's product or one in Quarantined Fish) that WooCommerce
 *                   would sell at $0.00 or below today (10.39 also copied a
 *                   typed -5). Nothing is changed by the list; each row links to
 *                   the product. At most LIST_MAX lines are printed, and the rest
 *                   are counted.
 *
 * Pure PHP: no WordPress calls. The WordPress ends live in includes/class-admin.php
 * (the Master Fish box, the import, Create Woo Product, the list) and
 * includes/class-woocommerce.php (the sync).
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class FisHotel_Zero_Price {

    /** Anything closer to 0 than half a cent is $0.00 in the shop. */
    const CENT = 0.005;

    /** The most lines "Fish for sale at $0.00" prints; any more are counted in one line. */
    const LIST_MAX = 200;

    /**
     * A stored price as a plain number (what the list's SQL also accepts): optional
     * minus, digits with at most one point. Spaces around it are allowed.
     */
    const NUMBER_PATTERN = '^-?([0-9]+[.]?[0-9]*|[.][0-9]+)$';

    /**
     * Whether a Selling Price may become a shop price: a plain number above 0.
     *
     * @param mixed $value '38.50', 38.5, '', '0', 'abc', null…
     */
    public static function is_shop_price( $value ) {
        if ( is_bool( $value ) || null === $value || is_array( $value ) || is_object( $value ) ) {
            return false;
        }
        if ( is_int( $value ) || is_float( $value ) ) {
            return is_finite( (float) $value ) && $value >= self::CENT;
        }
        $value = trim( (string) $value );
        if ( '' === $value || 1 !== preg_match( '/^\d*\.?\d+$|^\d+\.$/', $value ) ) {
            return false;
        }
        return (float) $value >= self::CENT;
    }

    /**
     * What a Master Fish save does with the posted "Selling Price" box.
     *
     * @param array $post The posted form ($_POST).
     * @return array ['action' => 'keep'] (box not in the form: change nothing),
     *               ['action' => 'write', 'value' => 38.5] (a price above 0), or
     *               ['action' => 'none'] (blank, 0, not a number: no Selling Price).
     */
    public static function master_box( array $post ) {
        if ( ! array_key_exists( 'selling_price', $post ) ) {
            return [ 'action' => 'keep' ];
        }
        $raw = $post['selling_price'];
        if ( is_array( $raw ) || ! self::is_shop_price( is_string( $raw ) ? trim( $raw ) : $raw ) ) {
            return [ 'action' => 'none' ];
        }
        return [ 'action' => 'write', 'value' => floatval( trim( (string) $raw ) ) ];
    }

    /**
     * A PRICE cell of "Import Master Prices": the price to store, or null to skip
     * the row (blank, 0, not a number). "$38.50" and "38.50 " are read as 38.5.
     */
    public static function import_price( $cell ) {
        if ( is_array( $cell ) || null === $cell ) {
            return null;
        }
        $cell = trim( str_replace( '$', '', (string) $cell ) );
        if ( false !== strpos( $cell, ',' ) ) {
            // Only a thousands comma ("1,200", "1,200.50"). "12,50" or "1.234,56" is not
            // guessed at: skipped and named, so nobody's fish becomes $1,250.00.
            if ( 1 !== preg_match( '/^\d{1,3}(,\d{3})+(\.\d+)?$/', $cell ) ) {
                return null;
            }
            $cell = str_replace( ',', '', $cell );
        }
        return self::is_shop_price( $cell ) ? floatval( $cell ) : null;
    }

    /** A price as the shop shows it: "$38.50", "-$5.00" (anything that rounds to 0 is "$0.00"). */
    public static function money( $value ) {
        $cents = round( (float) $value, 2 );
        return ( $cents < 0 ? '-$' : '$' ) . number_format( abs( $cents ), 2, '.', ',' );
    }

    /**
     * A stored price that is there and sells the fish for $0.00 or below: a plain
     * number under half a cent — 0, "0.00", "0.004", "-5". A blank is not: WooCommerce
     * cannot sell a product with no price. Not a number ("abc") is not either.
     */
    public static function sells_for_nothing( $value ) {
        if ( null === $value || is_array( $value ) || is_bool( $value ) || is_object( $value ) ) {
            return false;
        }
        if ( is_int( $value ) || is_float( $value ) ) {
            return is_finite( (float) $value ) && $value < self::CENT;
        }
        $value = trim( (string) $value );
        if ( 1 !== preg_match( '/' . self::NUMBER_PATTERN . '/', $value ) ) {
            return false;
        }
        return (float) $value < self::CENT;
    }

    /**
     * The same test in SQL, for the list's query: the column holds a plain number
     * (NUMBER_PATTERN, spaces around it allowed) under half a cent.
     *
     * @param string $column e.g. "pm.meta_value" (a column name the code writes, never typed input).
     */
    public static function price_sql( $column ) {
        return '( TRIM( ' . $column . " ) REGEXP '" . self::NUMBER_PATTERN . "'"
            . ' AND CAST( TRIM( ' . $column . ' ) AS DECIMAL(30,10) ) < ' . self::CENT . ' )';
    }

    /**
     * Which of a product's prices sell it for $0.00 or below, with the amount.
     *
     * @param array $row ['regular' => .., 'sale' => .., 'price' => ..] as stored.
     * @return string[] e.g. ['Regular price $0.00', 'Price -$5.00'].
     */
    public static function zero_fields( array $row ) {
        $out = [];
        foreach ( [ 'regular' => 'Regular price', 'sale' => 'Sale price', 'price' => 'Price' ] as $key => $label ) {
            if ( array_key_exists( $key, $row ) && self::sells_for_nothing( $row[ $key ] ) ) {
                $out[] = $label . ' ' . self::money( $row[ $key ] );
            }
        }
        return $out;
    }

    /**
     * The sentence after a Master Fish save that had no Selling Price above 0.
     *
     * @param string      $fish          The Master Fish's name.
     * @param string|null $product       The linked shop product's name, or null when there is none.
     * @param mixed       $product_price The shop product's price as WooCommerce has it ('' = none).
     */
    public static function after_save_notice( $fish, $product, $product_price ) {
        $fish  = '' !== trim( (string) $fish ) ? trim( (string) $fish ) : 'This fish';
        $start = $fish . ' has no Selling Price yet, so nothing was copied to the shop.';
        if ( null === $product ) {
            return $start . ' It has no shop product. Type a Selling Price above 0 and press Update when you have one.';
        }
        $product = '"' . trim( (string) $product ) . '"';
        if ( self::is_shop_price( $product_price ) ) {
            // Saving the product copies its price back into the Master Fish (the 10.37 rule): said here so the words stay true.
            return $start . ' Its shop product ' . $product . ' keeps its price of ' . self::money( $product_price ) . '. Type a Selling Price above 0 and press Update to change it. If the shop product is saved later, this Master Fish takes its price (' . self::money( $product_price ) . ') again.';
        }
        if ( self::sells_for_nothing( $product_price ) ) {
            return $start . ' Its shop product ' . $product . ' is still priced at ' . self::money( $product_price ) . ' from before: open it and type its Regular price, or customers can buy it for ' . self::money( $product_price ) . '.';
        }
        return $start . ' Its shop product ' . $product . ' has no price, so it cannot be bought until it has one. Type a Selling Price above 0 and press Update.';
    }

    /** The line beside an empty "Selling Price" box. */
    public static function box_hint() {
        return 'No Selling Price yet. The shop product keeps its own price until you type a Selling Price above 0.';
    }

    /** The "Import Master Prices" results line for rows skipped because their PRICE cell had no price above 0. */
    public static function import_skipped_line( $count ) {
        $count = (int) $count;
        if ( $count <= 0 ) {
            return '';
        }
        return $count . ( 1 === $count ? ' fish was' : ' fish were' ) . ' skipped because the PRICE cell was blank, 0, below 0 or not a plain price like 38.50 or 1,200.00. Their Selling Price and shop price were left as they were:';
    }

    /** The line on a new product made by "Create Woo Product" from a Master Fish with no Selling Price. */
    public static function new_product_notice() {
        return 'This fish has no Selling Price yet, so the new product has no price and cannot be bought. Type a Regular price before you publish it.';
    }

    /**
     * "Fish for sale at $0.00".
     *
     * @param array $rows       Each ['title' => .., 'zero' => [labels], 'edit_url' => .., 'variation' => bool].
     * @param bool  $show_empty Print the box (with "none") when there is nothing to list.
     * @return string HTML ('' when there is nothing to show).
     */
    public static function list_html( array $rows, $show_empty ) {
        if ( empty( $rows ) && ! $show_empty ) {
            return '';
        }
        $h  = '<div class="notice notice-' . ( empty( $rows ) ? 'info' : 'error' ) . ' fishotel-zero-price-list">';
        $h .= '<p><strong>Fish for sale at $0.00</strong></p>';
        if ( empty( $rows ) ) {
            $h .= '<p>None. No fish is for sale at $0.00.</p></div>';
            return $h;
        }
        $n  = count( $rows );
        $h .= '<p>' . $n . ( 1 === $n ? ' fish is' : ' fish are' ) . ' published, in stock and priced at $0.00 or below, so customers can buy ' . ( 1 === $n ? 'it' : 'them' ) . ' for nothing. Nothing here was changed: open each one and type its price.</p>';
        $h .= '<ul style="list-style:disc;margin-left:20px;">';
        foreach ( array_slice( $rows, 0, self::LIST_MAX ) as $row ) {
            $title = self::esc( $row['title'] ?? '' );
            $what  = self::esc( implode( ', ', (array) ( $row['zero'] ?? [] ) ) );
            $url   = self::esc( $row['edit_url'] ?? '' );
            $h    .= '<li>' . $title . ( ! empty( $row['variation'] ) ? ' (a size of this fish)' : '' ) . ' — ' . $what
                . ( '' !== $url ? ' — <a href="' . $url . '">Edit</a>' : '' ) . '</li>';
        }
        $h .= '</ul>';
        if ( $n > self::LIST_MAX ) {
            $more = $n - self::LIST_MAX;
            $h   .= '<p>' . $more . ' more ' . ( 1 === $more ? 'is' : 'are' ) . ' not shown. Fix the ones above and open this page again to see the rest.</p>';
        }
        return $h . '</div>';
    }

    private static function esc( $s ) {
        return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
    }
}
