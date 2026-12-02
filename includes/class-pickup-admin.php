<?php
/**
 * FisHotel Local Pickup (10.39) — the staff side.
 *
 *   - the "Local pickup" section of Batch HQ → Delivery (settings_html(),
 *     save_from_post(); the hidden pickup_settings_present field means a page
 *     left open from before the update can never blank the pickup options);
 *   - the order screen's tick box "Local pickup — the customer collects"
 *     (order_box_html(), admin_save());
 *   - the one-time tidy of open orders that already carry a Local pickup line
 *     (tidy(): only once pickup is switched on AND the theme knows pickups);
 *   - the "Local pickups" panel at the top of Ship Day (list_orders(),
 *     groups(), panel_html()), whose paperwork buttons send the invoices
 *     through Ship Day's own route (FisHotel_Ship_Day_Paperwork::pickup_plan()
 *     and assists/ship-day/paperwork.js);
 *   - the line on the Misc plugin's Today page (today_lines());
 *   - the "PICKUP Sat, Dec 5" badge in ShipTracker's date column (list_column()).
 *
 * Order meta only through FisHotel_Order_Meta or the order object.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class FisHotel_Pickup_Admin {

    const OPT_TIDY      = 'fishotel_pickup_tidy_done';
    const COLLECTED_DAYS = 7;
    const DAY_NAMES     = [ 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday' ];
    /** The theme's Shipments box (theme inc/order-fulfillment/class-fishotel-shipments-metabox.php). */
    const SHIPMENTS_ANCHOR = '#fishotel-shipments';

    /* ─────────────────────────────────────────────
     *  Settings (Batch HQ → Delivery)
     * ───────────────────────────────────────────── */

    /** Town and address from WooCommerce's store address, for the form until the section is saved once. */
    public static function prefill() {
        $country = (string) get_option( 'woocommerce_default_country', '' );
        $state   = false !== strpos( $country, ':' ) ? substr( $country, strpos( $country, ':' ) + 1 ) : '';
        $city    = trim( (string) get_option( 'woocommerce_store_city', '' ) );
        $lines   = array_filter( [
            trim( (string) get_option( 'woocommerce_store_address', '' ) ),
            trim( (string) get_option( 'woocommerce_store_address_2', '' ) ),
            trim( $city . ( '' !== $state ? ', ' . $state : '' ) . ' ' . trim( (string) get_option( 'woocommerce_store_postcode', '' ) ) ),
        ], 'strlen' );
        return [
            'town'    => trim( $city . ( '' !== $state && '' !== $city ? ', ' . $state : '' ) ),
            'address' => implode( "\n", $lines ),
        ];
    }

    /** The state of the feature: [ reason, text ]. */
    public static function status() {
        if ( ! FisHotel_Pickup::enabled() ) {
            $r = 'off';
        } elseif ( ! FisHotel_Pickup::theme_ready() ) {
            $r = 'theme';
        } elseif ( null === FisHotel_Pickup::rules()->next_available() ) {
            $r = 'no_days';
        } else {
            $r = 'ok';
        }
        if ( 'off' === $r && ! FisHotel_Pickup::theme_ready() ) {
            return [ 'theme', 'Off — and waiting for theme 1.33.0: nothing is offered until the theme is updated.' ];
        }
        return [ $r, FisHotel_Pickup::reason_text( $r ) ];
    }

    /** Open (Processing, On hold) marked pickups. */
    public static function open_pickups() {
        return FisHotel_Order_Meta::query( [ 'status' => [ 'processing', 'on-hold' ], 'limit' => -1 ], [ [ 'key' => FisHotel_Pickup::META, 'value' => '1', 'compare' => '=' ] ] );
    }

    /** The section inside the Delivery form. */
    public static function settings_html() {
        $saved   = null !== fh_pickup_stored( FisHotel_Pickup::OPT_ENABLED );
        $pre     = self::prefill();
        $enabled = FisHotel_Pickup::enabled();
        $days    = FisHotel_Pickup::days();
        $town    = $saved ? FisHotel_Pickup::town() : (string) get_option( FisHotel_Pickup::OPT_TOWN, $pre['town'] );
        $address = $saved ? FisHotel_Pickup::address() : (string) get_option( FisHotel_Pickup::OPT_ADDRESS, $pre['address'] );
        $hours   = FisHotel_Pickup::hours();
        $notes   = FisHotel_Pickup::notes();
        $status  = self::status();
        $notice  = FisHotel_Pickup::notice_days();
        $in      = 'padding:5px 8px;border-radius:4px;border:1px solid #555;background:#2a2a2a;color:#fff;';

        $h  = '<hr style="border-color:#444;margin:20px 0;">';
        $h .= '<h3 id="fishotel-local-pickup" style="color:#2986cc;margin:0 0 14px;font-size:1em;text-transform:uppercase;letter-spacing:1px;">&#127968; Local pickup</h3>';
        $h .= '<input type="hidden" name="pickup_settings_present" value="1">';
        $colour = 'ok' === $status[0] ? '#2ecc71' : ( 'off' === $status[0] ? '#aaa' : '#f0c060' );
        $h .= '<p style="margin:0 0 10px;font-size:13px;color:' . $colour . ';"><strong>' . esc_html( $status[1] ) . '</strong></p>';
        if ( ! FisHotel_Pickup::theme_ready() && self::open_pickups() ) {
            $h .= '<p style="margin:0 0 10px;font-size:13px;color:#ff6b6b;font-weight:700;">Open local pickups exist but the theme is older than 1.33.0 (rolled back?): a customer&rsquo;s next order could be locked onto their open pickup, shipped for $0 and put in a box with it. Put the theme back to 1.33.0; until then, check each new order from these customers.</p>';
        }
        $h .= '<table class="form-table">';
        $h .= '<tr><th style="color:#ddd;">Offer local pickup</th><td><label style="color:#ddd;font-size:13px;display:flex;align-items:center;gap:6px;"><input type="checkbox" name="pickup_enabled" value="1"' . ( $enabled ? ' checked' : '' ) . '> Offer local pickup at checkout</label>'
            . ( $enabled ? '' : '<small style="display:block;margin-top:5px;color:#aaa;">Nothing changes for customers until this is ticked and saved.</small>' ) . '</td></tr>';
        $h .= '<tr><th style="color:#ddd;vertical-align:top;padding-top:10px;">Pickup days</th><td><div style="display:flex;gap:16px;flex-wrap:wrap;">';
        foreach ( self::DAY_NAMES as $d ) {
            $h .= '<label style="color:#ddd;font-size:13px;display:flex;align-items:center;gap:6px;"><input type="checkbox" name="pickup_days[]" value="' . esc_attr( $d ) . '"' . ( in_array( $d, $days, true ) ? ' checked' : '' ) . '>' . esc_html( substr( $d, 0, 3 ) ) . '</label>';
        }
        $h .= '</div><small style="display:block;margin-top:6px;color:#aaa;">Days customers can choose to collect. Saturday and Sunday are unticked — tick them if you want customers to come on weekends.</small></td></tr>';
        $h .= '<tr><th style="color:#ddd;">Pickup hours</th><td><input type="text" name="pickup_hours" value="' . esc_attr( $hours ) . '" style="width:260px;' . $in . '">'
            . '<small style="display:block;margin-top:5px;color:#aaa;">Typed once here. Customers choose a day, not a time: they see &ldquo;Pickup hours: ' . esc_html( '' !== $hours ? $hours : '…' ) . '&rdquo; beside the pickup date at checkout, in the confirmation and in the e-mails. Left empty, each pickup e-mail to you says &ldquo;Agree a time with this customer&rdquo;.</small></td></tr>';
        $h .= '<tr><th style="color:#ddd;">Town shown at checkout</th><td><input type="text" name="pickup_town" value="' . esc_attr( $town ) . '" style="width:260px;' . $in . '">'
            . '<small style="display:block;margin-top:5px;color:#aaa;">&ldquo;Local pickup in &hellip; — free&rdquo;. Only the town is shown before an order is paid.</small></td></tr>';
        $h .= '<tr><th style="color:#ddd;vertical-align:top;padding-top:10px;">Pickup address</th><td><textarea name="pickup_address" rows="3" style="width:320px;' . $in . '">' . esc_html( $address ) . '</textarea>'
            . '<small style="display:block;margin-top:5px;color:#aaa;">Sent only to customers who have paid for a pickup (order page and e-mail). Never shown at checkout.</small></td></tr>';
        $h .= '<tr><th style="color:#ddd;vertical-align:top;padding-top:10px;">Notes with the address</th><td><textarea name="pickup_notes" rows="2" style="width:320px;' . $in . '">' . esc_html( $notes ) . '</textarea>'
            . '<small style="display:block;margin-top:5px;color:#aaa;">Optional, sent with the address only (for example which door to use).</small></td></tr>';
        $h .= '</table>';
        $h .= '<ul style="margin:6px 0 0 18px;color:#aaa;font-size:12px;">';
        $h .= '<li>Offered to: ' . esc_html( implode( ', ', FisHotel_Pickup::states() ) ) . ' (by the billing address, or the shipping address when the customer ships elsewhere).</li>';
        $h .= '<li>Earliest pickup: ' . ( 1 === $notice ? 'tomorrow' : 'in ' . (int) $notice . ' days' ) . ' (Min Advance Days minus one: a pickup spends no day in transit). Never the same day.</li>';
        $h .= '<li>Blocked dates and the holidays above also close pickups (the day after a holiday does not).</li>';
        $h .= '<li>Pickups do not count toward Max Deliveries Per Day.</li>';
        $h .= '<li>No shipping label; the invoice prints from the Local pickups list on Ship Day.</li>';
        $h .= '<li>Pickup is free. A cart with an item our supplier posts, or one that travels with an open order, is not offered pickup.</li>';
        $h .= '</ul>';
        return $h;
    }

    /** The section's POST, checked; null when the section was not in the form. */
    public static function from_post( array $post ) {
        if ( empty( $post['pickup_settings_present'] ) ) {
            return null;
        }
        $days = [];
        foreach ( self::DAY_NAMES as $d ) {
            if ( isset( $post['pickup_days'] ) && is_array( $post['pickup_days'] ) && in_array( $d, array_map( 'strval', $post['pickup_days'] ), true ) ) {
                $days[] = $d;
            }
        }
        $text = function ( $k ) use ( $post ) {
            return isset( $post[ $k ] ) && is_scalar( $post[ $k ] ) ? sanitize_text_field( (string) $post[ $k ] ) : '';
        };
        $area = function ( $k ) use ( $post ) {
            if ( ! isset( $post[ $k ] ) || ! is_scalar( $post[ $k ] ) ) {
                return '';
            }
            $lines = preg_split( '/\R/', sanitize_textarea_field( (string) $post[ $k ] ) );
            return implode( "\n", array_filter( array_map( 'trim', $lines ), 'strlen' ) );
        };
        return [
            FisHotel_Pickup::OPT_ENABLED => ! empty( $post['pickup_enabled'] ) ? '1' : '0',
            FisHotel_Pickup::OPT_DAYS    => $days,
            FisHotel_Pickup::OPT_TOWN    => $text( 'pickup_town' ),
            FisHotel_Pickup::OPT_ADDRESS => $area( 'pickup_address' ),
            FisHotel_Pickup::OPT_HOURS   => $text( 'pickup_hours' ),
            FisHotel_Pickup::OPT_NOTES   => $area( 'pickup_notes' ),
        ];
    }

    /** Save the section when it was posted. True when written. */
    public static function save_from_post( array $post ) {
        $values = self::from_post( $post );
        if ( null === $values ) {
            return false;
        }
        foreach ( $values as $option => $value ) {
            update_option( $option, $value );
        }
        FisHotel_Pickup::flush();
        return true;
    }

    /* ─────────────────────────────────────────────
     *  The order screen
     * ───────────────────────────────────────────── */

    /** Whether the tick box is drawn on this order. */
    public static function box_wanted( $order ) {
        return FisHotel_Pickup::enabled() || FisHotel_Pickup::handles( $order );
    }

    /** The tick box under the date (inside the date box's paragraph). */
    public static function order_box_html( $order ) {
        $on    = FisHotel_Pickup::handles( $order );
        $ready = FisHotel_Pickup::theme_ready();
        $h     = '<input type="hidden" name="fishotel_pickup_admin_present" value="1">';
        $h    .= '<br><label style="display:inline-flex;align-items:center;gap:6px;margin-top:6px;"><input type="checkbox" name="fishotel_pickup_admin" value="1" style="width:auto;margin:0;"' . ( $on ? ' checked' : '' ) . ( $ready ? '' : ' disabled' ) . '> <strong>Local pickup — the customer collects</strong></label>';
        if ( ! $ready ) {
            $h .= '<br><span style="color:#999;font-size:12px;">(waiting for theme 1.33.0)</span>';
            if ( $on ) {
                $h .= '<input type="hidden" name="fishotel_pickup_admin" value="1">'; // a disabled box posts nothing: keep the order as it is
            }
        } else {
            $h .= '<br><span style="color:#999;font-size:12px;">Ticked: the date above is the pickup day. No shipping label; the invoice prints from the Local pickups list on Ship Day.</span>';
        }
        if ( $on ) {
            $charged = method_exists( $order, 'get_shipping_total' ) ? (float) $order->get_shipping_total() : 0.0;
            if ( $charged > 0 ) {
                $money = function_exists( 'wc_price' ) ? wp_strip_all_tags( wc_price( $charged ) ) : '$' . number_format( $charged, 2 );
                $h    .= '<br><span style="color:#d63638;font-size:12px;font-weight:600;">' . esc_html( 'Shipping charged: ' . $money . ' — refund it if you are not charging for it.' ) . '</span>';
            }
        }
        return $h;
    }

    /** Why this order cannot become a pickup, or ''. */
    public static function refusal( $order ) {
        if ( ! FisHotel_Pickup::theme_ready() ) {
            return 'the theme is older than 1.33.0 (waiting for theme 1.33.0)';
        }
        if ( '' !== trim( (string) $order->get_meta( '_fishotel_fulfilled_by_order' ) ) ) {
            return 'it is in a combined box (order #' . trim( (string) $order->get_meta( '_fishotel_fulfilled_by_order' ) ) . ')';
        }
        if ( in_array( strtolower( trim( (string) $order->get_meta( '_fishotel_is_fulfillment' ) ) ), [ '1', 'yes', 'true' ], true ) ) {
            return 'it is a combined box';
        }
        if ( class_exists( 'FST_Shipment' ) && method_exists( 'FST_Shipment', 'get_by_order' ) ) {
            try {
                if ( ! empty( FST_Shipment::get_by_order( $order->get_id() ) ) ) {
                    return 'it already has a shipment (a label or tracking number)';
                }
            } catch ( \Throwable $e ) {
                // ShipTracker could not answer: no refusal from it.
            }
        }
        $riders = FisHotel_Order_Meta::query( [ 'status' => [ 'processing', 'on-hold', 'pending' ], 'limit' => 20 ], [ [ 'key' => '_fishotel_piggyback_of', 'value' => (string) $order->get_id(), 'compare' => '=' ] ] );
        if ( $riders ) {
            return 'order #' . $riders[0]->get_order_number() . ' was given free shipping to ride with it';
        }
        return '';
    }

    /**
     * The order screen's save, before the delivery date is saved.
     *
     * @return string 'pickup' (done), 'refused' (nothing changed), 'unticked' (pickup removed:
     *                save the posted day as the delivery date), 'none' (not involved)
     */
    public static function admin_save( $order, $ticked, $date ) {
        $is = FisHotel_Pickup::handles( $order );
        if ( $ticked && ! $is ) {
            $why = self::refusal( $order );
            if ( '' !== $why ) {
                self::refuse( $order, 'Not made a local pickup — ' . $why . '. Nothing was changed.' );
                return 'refused';
            }
            FisHotel_Pickup::write_pickup( $order, $date );
            foreach ( FisHotel_Ship_Day::WEATHER_META_KEYS as $k ) {
                $order->delete_meta_data( $k );
            }
            $order->save();
            $order->add_order_note( 'FISHOTEL NOTICE (admin): made a local pickup — ' . ( FisHotel_Delivery_Rules::is_ymd( (string) $date ) ? 'pickup day ' . FisHotel_US_Dates::show( $date ) : 'no pickup day yet' ) . '. The delivery date and its weather check were removed.' );
            return 'pickup';
        }
        if ( $ticked && $is ) {
            $changed = false;
            if ( '1' !== (string) $order->get_meta( FisHotel_Pickup::META ) ) {
                $order->update_meta_data( FisHotel_Pickup::META, '1' );
                $changed = true;
            }
            if ( '' !== (string) $order->get_meta( FisHotel_Pickup::META_DELIVERY ) ) {
                $order->delete_meta_data( FisHotel_Pickup::META_DELIVERY );
                $changed = true;
            }
            $previous = FisHotel_Pickup::date( $order );
            if ( '' === (string) $date ) {
                if ( '' !== (string) $order->get_meta( FisHotel_Pickup::META_DATE ) ) {
                    $order->delete_meta_data( FisHotel_Pickup::META_DATE );
                    $changed = true;
                }
            } elseif ( $date !== $previous ) {
                $order->update_meta_data( FisHotel_Pickup::META_DATE, $date );
                $changed = true;
                $why = FisHotel_Pickup::rules()->why_not( $date, null, false );
                if ( ! in_array( $why['code'], [ FisHotel_Delivery_Rules::CODE_OK, FisHotel_Delivery_Rules::CODE_TOO_SOON, FisHotel_Delivery_Rules::CODE_TOO_FAR ], true ) ) {
                    $order->add_order_note( 'FISHOTEL NOTICE (admin override): pickup day set to ' . FisHotel_US_Dates::show( $date ) . ', which breaks a pickup rule — ' . $why['message'] . ' Saved as entered.' );
                }
            }
            if ( $changed ) {
                $order->save();
            }
            return 'pickup';
        }
        if ( ! $ticked && $is ) {
            if ( FisHotel_Pickup::line_is_pickup( $order ) ) {
                self::refuse( $order, 'Local pickup was not removed — the shipping line still says Local pickup. To ship it instead: set the order On hold, replace the Local pickup line with the shipping charge, set it Processing, then untick Local pickup and Update.' );
                return 'refused';
            }
            $order->delete_meta_data( FisHotel_Pickup::META );
            $order->delete_meta_data( FisHotel_Pickup::META_DATE );
            $order->save();
            $order->add_order_note( 'FISHOTEL NOTICE (admin): Local pickup removed — this order ships.' );
            return 'unticked';
        }
        return 'none';
    }

    /** A refused order-screen change: an order note, and the same words at the top of the screen (WooCommerce shows it on the next load). */
    private static function refuse( $order, $sentence ) {
        $order->add_order_note( 'FISHOTEL NOTICE (admin): ' . lcfirst( $sentence ) );
        if ( class_exists( 'WC_Admin_Meta_Boxes' ) && method_exists( 'WC_Admin_Meta_Boxes', 'add_error' ) ) {
            WC_Admin_Meta_Boxes::add_error( 'Order #' . $order->get_order_number() . ': ' . $sentence );
        }
    }

    /* ─────────────────────────────────────────────
     *  The one-time tidy
     * ───────────────────────────────────────────── */

    /**
     * Open orders that already carry a Local pickup shipping line and no
     * marker get the marker and their date moved to the pickup date. Runs
     * once, on the first admin load with pickup switched on and the theme
     * ready. Folded sources and combined-box wrappers are skipped.
     *
     * @return int orders marked
     */
    public static function tidy() {
        if ( ! FisHotel_Pickup::enabled() || ! FisHotel_Pickup::theme_ready() || get_option( self::OPT_TIDY, '' ) ) {
            return 0;
        }
        if ( ! function_exists( 'wc_get_orders' ) ) {
            return 0;
        }
        $n = 0;
        foreach ( (array) wc_get_orders( [ 'type' => 'shop_order', 'status' => [ 'processing', 'on-hold' ], 'limit' => -1, 'return' => 'objects' ] ) as $order ) {
            if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
                continue;
            }
            if ( '1' === (string) $order->get_meta( FisHotel_Pickup::META ) || ! FisHotel_Pickup::line_is_pickup( $order ) ) {
                continue;
            }
            if ( '' !== trim( (string) $order->get_meta( '_fishotel_fulfilled_by_order' ) ) || '' !== trim( (string) $order->get_meta( '_fishotel_is_fulfillment' ) ) ) {
                continue;
            }
            $date = trim( (string) $order->get_meta( FisHotel_Pickup::META_DELIVERY ) );
            FisHotel_Pickup::write_pickup( $order, $date );
            $order->save();
            $order->add_order_note( 'FISHOTEL NOTICE: marked as a local pickup (it has a Local pickup shipping line)' . ( FisHotel_Delivery_Rules::is_ymd( $date ) ? '; its day ' . FisHotel_US_Dates::show( $date ) . ' is now the pickup day.' : '; no pickup day yet.' ) );
            $n++;
        }
        update_option( self::OPT_TIDY, gmdate( 'Y-m-d H:i:s' ) );
        return $n;
    }

    /* ─────────────────────────────────────────────
     *  The Local pickups list (Ship Day)
     * ───────────────────────────────────────────── */

    /** Marked pickups: open ones, and completed ones of the last 7 days. */
    public static function list_orders() {
        $clause = [ [ 'key' => FisHotel_Pickup::META, 'value' => '1', 'compare' => '=' ] ];
        $open   = FisHotel_Order_Meta::query( [ 'status' => [ 'processing', 'on-hold' ], 'limit' => -1 ], $clause );
        $since  = FisHotel_Delivery_Rules::clock_now()->modify( '-' . self::COLLECTED_DAYS . ' days' )->getTimestamp();
        $done   = FisHotel_Order_Meta::query( [ 'status' => [ 'completed' ], 'limit' => 100, 'date_completed' => '>' . $since ], $clause );
        $done   = array_values( array_filter( $done, function ( $o ) use ( $since ) {
            $d = method_exists( $o, 'get_date_completed' ) ? $o->get_date_completed() : null;
            return ! $d || $d->getTimestamp() > $since;
        } ) );
        return array_merge( $open, $done );
    }

    /**
     * Pure: the list's groups, each oldest first.
     *
     * @return array{none:array,missed:array,today:array,tomorrow:array,later:array,collected:array}
     */
    public static function groups( array $orders, $today ) {
        $tomorrow = FisHotel_Holidays::add_days( $today, 1 );
        $g        = [ 'none' => [], 'missed' => [], 'today' => [], 'tomorrow' => [], 'later' => [], 'collected' => [] ];
        foreach ( $orders as $o ) {
            if ( 'completed' === $o->get_status() ) {
                $g['collected'][] = $o;
                continue;
            }
            $d = FisHotel_Pickup::date( $o );
            if ( '' === $d ) {
                $g['none'][] = $o;
            } elseif ( $d < $today ) {
                $g['missed'][] = $o;
            } elseif ( $d === $today ) {
                $g['today'][] = $o;
            } elseif ( $d === $tomorrow ) {
                $g['tomorrow'][] = $o;
            } else {
                $g['later'][] = $o;
            }
        }
        $by = function ( $a, $b ) {
            $c = strcmp( FisHotel_Pickup::date( $a ), FisHotel_Pickup::date( $b ) );
            return 0 !== $c ? $c : $a->get_id() <=> $b->get_id();
        };
        foreach ( [ 'none', 'missed', 'today', 'tomorrow', 'later' ] as $k ) {
            usort( $g[ $k ], $by );
        }
        usort( $g['collected'], function ( $a, $b ) {
            $x = $a->get_date_completed();
            $y = $b->get_date_completed();
            return ( $y ? $y->getTimestamp() : 0 ) <=> ( $x ? $x->getTimestamp() : 0 );
        } );
        return $g;
    }

    /** The items of one order as Ship Day reads them, and its fish count. */
    public static function items( $order ) {
        $out  = [];
        $fish = 0;
        try {
            $rows = FisHotel_Ship_Day::rows_for_order( $order );
        } catch ( \Throwable $e ) {
            $rows = [];
        }
        foreach ( $rows as $row ) {
            $qty = (int) ( $row['qty'] ?? 0 );
            if ( FisHotel_Ship_Day::KIND_FISH === ( $row['kind'] ?? '' ) ) {
                $fish += max( 0, $qty );
            }
            $out[] = (string) ( $row['name'] ?? '' ) . ' × ' . $qty;
        }
        return [ 'lines' => $out, 'fish' => $fish ];
    }

    private static function row_html( $o, $today, $group ) {
        $num   = (string) $o->get_order_number();
        $url   = FisHotel_Order_Meta::edit_url( $o ) . self::SHIPMENTS_ANCHOR;
        $date  = FisHotel_Pickup::date( $o );
        $items = self::items( $o );
        $flags = [];
        if ( 'on-hold' === $o->get_status() ) {
            $flags[] = '<strong style="color:#f0c060;">ON HOLD — not paid</strong>';
        } elseif ( 'processing' === $o->get_status() && ! FisHotel_Pickup::is_paid( $o ) ) {
            $flags[] = '<strong style="color:#f0c060;">NOT PAID YET — pays at pickup</strong>'; // cash on delivery
        }
        if ( '' === FisHotel_Pickup::hours() && 'collected' !== $group ) {
            $flags[] = '<span style="color:#f0c060;">Agree a time</span>';
        }
        $printed = trim( (string) $o->get_meta( FisHotel_Pickup::META_PRINTED ) );
        $inv     = FisHotel_Ship_Day_Paperwork::invoice_url( $o );
        $h  = '<tr style="border-bottom:1px solid #2e2e2e;vertical-align:top;">';
        $h .= '<td style="padding:6px 8px;">' . esc_html( '' !== $date ? FisHotel_Pickup::day_label( $date, 'D, M j' ) : '—' ) . '</td>';
        $h .= '<td style="padding:6px 8px;"><a href="' . esc_url( $url ) . '" style="color:#2986cc;">#' . esc_html( $num ) . '</a></td>';
        $h .= '<td style="padding:6px 8px;">' . esc_html( trim( $o->get_billing_first_name() . ' ' . $o->get_billing_last_name() ) ) . '<br><span style="color:#aaa;">' . esc_html( (string) $o->get_billing_phone() ) . '</span></td>';
        $h .= '<td style="padding:6px 8px;">' . esc_html( implode( ', ', $items['lines'] ) );
        $note = trim( (string) $o->get_customer_note() );
        if ( '' !== $note ) {
            $h .= '<br><em style="color:#aaa;">' . esc_html( $note ) . '</em>';
        }
        if ( $flags ) {
            $h .= '<br>' . implode( ' · ', $flags );
        }
        $h .= '</td><td style="padding:6px 8px;">';
        $printable = 'collected' !== $group && 'processing' === $o->get_status() && FisHotel_Pickup::is_paid( $o );
        if ( '' !== $inv ) {
            $h .= '<a href="' . esc_url( $inv ) . '" target="_blank" rel="noopener" style="color:#2986cc;">Invoice</a>' . ( $printable ? ' · ' : '' );
        }
        if ( $printable ) {
            $h .= '<button type="button" class="fh-pu-paperwork button-link" data-order="' . (int) $o->get_id() . '" data-day="' . esc_attr( $date ) . '" style="color:#2986cc;background:none;border:none;cursor:pointer;font-size:12px;text-decoration:underline;padding:0;">' . ( '' !== $printed ? 'Print again' : 'Print' ) . '</button>';
            $h .= '<br><span data-pu-printed="' . (int) $o->get_id() . '" style="color:#7bd88f;font-size:12px;">' . ( '' !== $printed ? '&#10003; ' . esc_html( 'printed ' . FisHotel_US_Dates::show( substr( $printed, 0, 10 ) ) . ' ' . self::time_text( $printed ) ) : '' ) . '</span>';
        }
        $h .= '</td></tr>';
        return $h;
    }

    private static function time_text( $mysql ) {
        $d = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', (string) $mysql );
        return $d ? $d->format( 'g:i A' ) : '';
    }

    /**
     * The day the evening-before button prints: the first day after $today that is an
     * open pickup day (a ticked weekday, not blocked, not a holiday), or that already has
     * an open pickup on it (a day set by hand). Friday evening: Monday. Within 14 days,
     * else tomorrow.
     */
    public static function next_print_day( $today, array $orders ) {
        $limit = FisHotel_Holidays::add_days( $today, 14 );
        $have  = [];
        foreach ( $orders as $o ) {
            $d = FisHotel_Pickup::date( $o );
            if ( '' !== $d && $d > $today && 'completed' !== $o->get_status() ) {
                $have[ $d ] = true;
            }
        }
        $ok = [ FisHotel_Delivery_Rules::CODE_OK, FisHotel_Delivery_Rules::CODE_TOO_SOON, FisHotel_Delivery_Rules::CODE_TOO_FAR ];
        for ( $d = FisHotel_Holidays::add_days( $today, 1 ); $d <= $limit; $d = FisHotel_Holidays::add_days( $d, 1 ) ) {
            if ( isset( $have[ $d ] ) || in_array( FisHotel_Pickup::rules()->why_not( $d, null, false )['code'], $ok, true ) ) {
                return $d;
            }
        }
        return FisHotel_Holidays::add_days( $today, 1 );
    }

    /** Paid pickups of a day whose paperwork has not been printed yet (what the day's button prints). */
    private static function waiting_count( array $orders, $day ) {
        $n = 0;
        foreach ( $orders as $o ) {
            if ( FisHotel_Pickup::date( $o ) === $day && 'processing' === $o->get_status() && FisHotel_Pickup::is_paid( $o ) && '' === trim( (string) $o->get_meta( FisHotel_Pickup::META_PRINTED ) ) ) {
                $n++;
            }
        }
        return $n;
    }

    /** Whether the panel is shown: pickup on, or marked pickups exist. */
    public static function panel_wanted( array $orders ) {
        return FisHotel_Pickup::enabled() || ! empty( $orders );
    }

    /** The "Local pickups" panel at the top of Ship Day. */
    public static function panel_html( $today = '' ) {
        $today  = '' !== $today ? $today : FisHotel_Delivery_Rules::clock_now()->format( 'Y-m-d' );
        $orders = self::list_orders();
        if ( ! self::panel_wanted( $orders ) ) {
            return '';
        }
        $g        = self::groups( $orders, $today );
        $tomorrow = FisHotel_Holidays::add_days( $today, 1 );
        $next     = self::next_print_day( $today, $orders );
        $nonce    = function_exists( 'wp_create_nonce' ) ? wp_create_nonce( FisHotel_Ship_Day_Paperwork::PICKUP_ACTION ) : '';
        $ajax     = admin_url( 'admin-ajax.php' );
        $btn      = 'background:#2e7d32;color:#fff;font-weight:700;border:none;border-radius:6px;padding:8px 18px;font-size:13px;cursor:pointer;';

        $h  = '<style>@media (max-width:782px){#fh-pickups table{table-layout:auto!important}#fh-pickups col{width:auto!important}#fh-pickups{padding:14px 12px!important}}</style>';
        $h .= '<div id="fh-pickups" data-ajax="' . esc_attr( $ajax ) . '" data-action="' . esc_attr( FisHotel_Ship_Day_Paperwork::PICKUP_ACTION ) . '" data-done="' . esc_attr( FisHotel_Ship_Day_Paperwork::PICKUP_DONE_ACTION ) . '" data-nonce="' . esc_attr( $nonce ) . '" style="background:#1e1e1e;border:1px solid #444;border-radius:8px;padding:20px 24px;max-width:960px;margin:0 0 16px;color:#ddd;" class="fh-no-print">';
        $h .= '<h2 style="color:#2986cc;margin:0 0 4px;font-size:1.1em;">&#127968; Local pickups</h2>';
        $h .= '<p style="color:#aaa;font-size:13px;margin:0 0 10px;">Customers who collect at the shop. No shipping label; the invoice prints from this list.';
        $acc = FisHotel_Ship_Day_Paperwork::static_file( FisHotel_Ship_Day_Paperwork::settings()['acclimation_id'] );
        if ( $acc ) {
            $h .= ' <a href="' . esc_url( $acc['url'] ) . '" target="_blank" rel="noopener" style="color:#2986cc;">Acclimation sheet</a>';
        }
        $h .= '</p>';
        $h .= '<div style="display:flex;gap:10px;flex-wrap:wrap;margin:0 0 10px;">';
        $h .= '<button type="button" class="fh-pu-paperwork" data-day="' . esc_attr( $today ) . '" style="' . $btn . '">Print paperwork for today&rsquo;s pickups (' . self::waiting_count( $orders, $today ) . ')</button>';
        $name = $next === $tomorrow ? 'tomorrow' : FisHotel_Pickup::day_label( $next, ( $next <= FisHotel_Holidays::add_days( $today, 6 ) ? 'l' : 'D, M j' ) );
        $h .= '<button type="button" class="fh-pu-paperwork" data-day="' . esc_attr( $next ) . '" style="' . $btn . '">Print paperwork for ' . esc_html( $name ) . '&rsquo;s pickups (' . self::waiting_count( $orders, $next ) . ')</button>';
        $h .= '</div>';
        $h .= '<p style="color:#aaa;font-size:12px;margin:0 0 10px;">Each paid pickup of the day once, oldest first: its invoice and an acclimation sheet, in one file for the Brother printer, sent the same way as Ship Day&rsquo;s paperwork. A pickup with no day or not paid yet is left out.</p>';
        $h .= '<div id="fh-pu-paperwork-status" style="display:none;margin:4px 0 10px;font-size:13px;color:#ddd;"></div>';
        $h .= '<ul id="fh-pu-paperwork-warnings" style="display:none;margin:0 0 10px 18px;padding:0;font-size:13px;color:#f0c060;"></ul>';
        $h .= '<div id="fh-pu-paperwork-files" style="display:none;margin:0 0 12px;font-size:13px;"></div>';
        $h .= '<div id="fh-pu-paperwork-send" style="display:none;margin:0 0 12px;padding:10px 12px;border:1px solid #444;border-radius:6px;font-size:13px;color:#ddd;"></div>';

        $titles = [
            'none'      => [ 'No day chosen', '#ff6b6b' ],
            'missed'    => [ 'Not collected yet', '#f0c060' ],
            'today'     => [ 'Today', '#7bd88f' ],
            'tomorrow'  => [ 'Tomorrow', '#ddd' ],
            'later'     => [ 'Later', '#ddd' ],
            'collected' => [ 'Collected, last 7 days', '#888' ],
        ];
        $any = false;
        foreach ( $titles as $k => $t ) {
            if ( ! $g[ $k ] ) {
                continue;
            }
            $any = true;
            $h  .= '<h3 style="color:' . $t[1] . ';margin:14px 0 4px;font-size:.95em;">' . esc_html( $t[0] ) . ' (' . count( $g[ $k ] ) . ')</h3>';
            $h  .= '<table style="width:100%;border-collapse:collapse;font-size:13px;color:#ddd;table-layout:fixed;"><colgroup><col style="width:11%"><col style="width:9%"><col style="width:18%"><col style="width:34%"><col style="width:28%"></colgroup><tbody>';
            foreach ( $g[ $k ] as $o ) {
                $h .= self::row_html( $o, $today, $k );
            }
            $h .= '</tbody></table>';
        }
        if ( ! $any ) {
            $h .= '<p style="color:#888;font-size:13px;margin:6px 0 0;">No local pickups right now.</p>';
        }
        return $h . '</div>';
    }

    /* ─────────────────────────────────────────────
     *  The Today line (Misc's Today page, fishotel_today_lines)
     * ───────────────────────────────────────────── */

    public static function register() {
        add_filter( FisHotel_Ship_Day_Today_Line::FILTER, [ __CLASS__, 'today_filter' ], 21, 1 );
    }

    public static function today_filter( $lines = [] ) {
        $lines = is_array( $lines ) ? $lines : [];
        if ( ! function_exists( 'current_user_can' ) || ! current_user_can( FisHotel_Ship_Day::CAPABILITY ) ) {
            return $lines;
        }
        try {
            return self::today_lines( $lines );
        } catch ( \Throwable $e ) {
            return $lines;
        }
    }

    /** The lines with "Customer coming today" (and the red "not marked collected") added. */
    public static function today_lines( array $lines, $today = '' ) {
        $today  = '' !== $today ? $today : FisHotel_Delivery_Rules::clock_now()->format( 'Y-m-d' );
        $orders = self::list_orders();
        if ( ! $orders ) {
            return $lines;
        }
        $g    = self::groups( $orders, $today );
        $fish = 0;
        foreach ( $g['today'] as $o ) {
            $fish += self::items( $o )['fish'];
        }
        $collected = 0;
        foreach ( $g['collected'] as $o ) {
            $d = $o->get_date_completed();
            if ( $d && $d->setTimezone( function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' ) )->format( 'Y-m-d' ) === $today ) {
                $collected++;
            }
        }
        $out = [];
        foreach ( $lines as $l ) {
            if ( is_array( $l ) && in_array( (string) ( $l['key'] ?? '' ), [ 'pickups', 'pickups-missed' ], true ) ) {
                continue;
            }
            $out[] = $l;
        }
        $url = FisHotel_Ship_Day::page_url( '' );
        $n   = count( $g['today'] );
        if ( $n > 0 || $collected > 0 ) {
            $out[] = [
                'key'    => 'pickups',
                'group'  => FisHotel_Ship_Day_Today_Line::GROUP,
                'url'    => $url,
                'text'   => ( $n > 1 ? 'Customers' : 'Customer' ) . ' coming today: ' . $n . ' local pickup' . ( 1 === $n ? '' : 's' ) . ' · ' . $fish . ' fish' . ( $collected ? ' · ' . $collected . ' collected' : '' ),
                'detail' => '',
                'count'  => $n,
                'tone'   => $n > 0 ? 'todo' : 'done',
            ];
        }
        if ( $g['missed'] ) {
            $days = [];
            foreach ( $g['missed'] as $o ) {
                $days[ FisHotel_Pickup::date( $o ) ] = FisHotel_Pickup::day_label( FisHotel_Pickup::date( $o ), 'D, M j' );
            }
            $m     = count( $g['missed'] );
            $out[] = [
                'key'    => 'pickups-missed',
                'group'  => FisHotel_Ship_Day_Today_Line::GROUP,
                'url'    => $url,
                'text'   => $m . ' pickup' . ( 1 === $m ? '' : 's' ) . ' not marked collected (' . implode( ', ', $days ) . ')',
                'detail' => '',
                'count'  => $m,
                'tone'   => 'bad',
            ];
        }
        return $out;
    }

    /* ─────────────────────────────────────────────
     *  The orders list: a badge in ShipTracker's date column
     * ───────────────────────────────────────────── */

    public static function register_columns() {
        add_action( 'manage_woocommerce_page_wc-orders_custom_column', [ __CLASS__, 'list_column' ], 20, 2 );
        add_action( 'manage_shop_order_posts_custom_column', [ __CLASS__, 'list_column_legacy' ], 20, 2 );
    }

    public static function list_column( $column, $order ) {
        if ( 'fst_ship_date' !== $column || ! is_object( $order ) || ! FisHotel_Pickup::handles( $order ) ) {
            return;
        }
        $d    = FisHotel_Pickup::date( $order );
        $text = '' !== $d ? 'PICKUP ' . FisHotel_Pickup::day_label( $d, 'D, M j' ) : 'PICKUP — no day';
        echo '<span class="fh-pickup-badge" style="display:inline-block;margin-left:4px;padding:1px 6px;border-radius:3px;background:#2e7d32;color:#fff;font-size:11px;font-weight:700;white-space:nowrap;">' . esc_html( $text ) . '</span>';
    }

    public static function list_column_legacy( $column, $post_id ) {
        if ( 'fst_ship_date' !== $column ) {
            return;
        }
        $order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $post_id ) : null;
        if ( $order ) {
            self::list_column( $column, $order );
        }
    }
}

if ( ! function_exists( 'fh_pickup_stored' ) ) {
    /** An option's stored value, or null when it was never saved (no default, no filter guess). */
    function fh_pickup_stored( $name ) {
        $sentinel = '__fh_pickup_never_saved__';
        $v        = get_option( $name, $sentinel );
        return $sentinel === $v ? null : $v;
    }
}
