<?php
/**
 * FisHotel Pay Day (10.40.1) — the delivery day on the "pay for order" page.
 *
 * An order placed at the checkout keeps the delivery day picked there. When
 * it was not paid then and is paid later through its pay page (My Account →
 * the order → Pay, or the payment link in an e-mail), that day may have
 * passed, or the shop may no longer deliver on it. Nothing looked at the day
 * on that page, so the order turned Processing and the customer was sent a
 * confirmation for a day that could not happen.
 *
 * What happens now, for an order that still waits for its payment and has a
 * saved delivery day:
 *
 *   the day is still good            nothing is printed, nothing is changed;
 *   the day has passed, or the       the page says so in one sentence and
 *   delivery rules no longer allow   shows the days the checkout would offer
 *   it (inside the notice, blocked,  today. Paying is refused until one of
 *   a closed weekday, fully booked)  them is picked. The picked day is saved
 *                                    on the order before the payment is
 *                                    taken, so every e-mail names it;
 *   …and the logged-in customer has  no list: the order takes the day those
 *   other open orders to the same    orders keep (the theme's answer,
 *   address (theme 1.34.1), and the  FisHotel_Fulfillment::day_for_next_order()),
 *   shop's notice still allows       because it is packed with them once paid.
 *   their day                        A day the delivery rules would not offer
 *                                    today (their box leaves today or tomorrow)
 *                                    is never promised: the customer picks.
 *
 * Left alone: an order with no saved delivery day (dry goods), a group-order
 * invoice order (staff arrange its day), a local pickup (FisHotel_Pickup has
 * its own late-payment note), an order that is already paid, and a day staff
 * arranged that has not passed yet — typed on the order screen (META_STAFF)
 * or on an order staff made by hand in wp-admin: staff may choose a day the
 * rules would refuse.
 *
 * Who is told what: the sentence that names the saved day is printed only
 * inside WooCommerce's own pay form, which WooCommerce shows to the order's
 * customer. A refusal after "Pay for order" is pressed never repeats the
 * saved day, and an account's order pressed by anyone but that account,
 * logged in, is refused with "please log in" and nothing else.
 *
 * Hooks (register()): woocommerce_pay_order_before_payment (WooCommerce 8.2+;
 * woocommerce_pay_order_before_submit when a pay form does not fire it) and
 * woocommerce_before_pay_action — an error notice there stops WooCommerce
 * from taking the payment.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class FisHotel_Pay_Day {

    /** The pay form's own field (not the checkout's fishotel_shipping_date). */
    const FIELD = 'fishotel_pay_day';

    const META_DAY = '_fishotel_shipping_date';
    /** The day staff last typed in the order screen's FisHotel Delivery Date box (YYYY-MM-DD). */
    const META_STAFF = '_fishotel_shipping_date_staff';

    const PASSED     = 'passed';
    const GONE       = 'unavailable';
    const UNREADABLE = 'unreadable';

    const TEXT_PICK    = 'Please pick a new delivery day before you pay.';
    const TEXT_NO_DAYS = 'No delivery days are open right now. Please contact us before you pay.';
    const TEXT_LOG_IN  = 'Please log in to your account to pay for this order.';

    /** The order the block was last printed for (the top hook printed it; the late hook then stays quiet). */
    private static $printed_for = 0;

    public static function register() {
        add_action( 'woocommerce_pay_order_before_payment', [ __CLASS__, 'print_block' ] );
        add_action( 'woocommerce_pay_order_before_submit', [ __CLASS__, 'print_block_late' ] );
        add_action( 'woocommerce_before_pay_action', [ __CLASS__, 'before_pay' ], 5 );
    }

    /* ─────────────────────────────────────────────
     *  The one decision
     * ───────────────────────────────────────────── */

    /**
     * What the pay page has to do about this order's delivery day.
     *
     * @return array{ask:string,day:string,join_day:string,stranger:bool}
     *         ask      '' = nothing; else PASSED, GONE or UNREADABLE;
     *         day      the saved day ('' when it cannot be read);
     *         join_day the day the order takes from the customer's other open
     *                  orders, '' when there is none (then a day is picked);
     *         stranger true when the order belongs to an account and that
     *                  account is not the one logged in.
     */
    public static function state( $order ) {
        $none = [ 'ask' => '', 'day' => '', 'join_day' => '', 'stranger' => false ];
        if ( ! $order instanceof WC_Order || ! $order->needs_payment() ) {
            return $none;
        }
        if ( class_exists( 'FisHotel_Pickup' ) && FisHotel_Pickup::handles( $order ) ) {
            return $none;
        }
        if ( '' !== (string) $order->get_meta( FisHotel_Delivery_Rules::META_FULFILLED_BY ) ) {
            return $none; // already in a combined box: the box carries the day
        }
        if ( 'batch_invoice' === (string) $order->get_meta( '_fishotel_order_type' ) ) {
            return $none; // a group-order invoice order: staff arrange its day, as every other day check leaves it alone
        }
        $day = trim( (string) $order->get_meta( self::META_DAY ) );
        if ( '' === $day ) {
            return $none;
        }

        $rules = fishotel_delivery_rules();
        $why   = $rules->why_not( $day );
        if ( in_array( $why['code'], [ FisHotel_Delivery_Rules::CODE_OK, FisHotel_Delivery_Rules::CODE_TOO_FAR ], true ) ) {
            return $none;
        }
        if ( FisHotel_Delivery_Rules::CODE_INVALID === $why['code'] ) {
            $ask = self::UNREADABLE;
            $day = '';
        } else {
            $passed = strcmp( $day, $rules->today()->format( 'Y-m-d' ) ) < 0;
            if ( ! $passed && self::staff_arranged( $order, $day ) ) {
                return $none; // staff chose this day by hand and it can still happen
            }
            $ask = $passed ? self::PASSED : self::GONE;
        }

        $customer = (int) $order->get_customer_id();
        $stranger = $customer > 0 && ( ! is_user_logged_in() || (int) get_current_user_id() !== $customer );
        return [
            'ask'      => $ask,
            'day'      => $day,
            'join_day' => ( $customer > 0 && ! $stranger ) ? self::join_day( $order ) : '',
            'stranger' => $stranger,
        ];
    }

    /**
     * True when staff arranged this day: they typed it in the order screen's
     * FisHotel Delivery Date box (META_STAFF, written from 10.40.1 on), or
     * the order was made by hand in wp-admin (where only staff can have
     * typed its day, also before 10.40.1).
     */
    private static function staff_arranged( $order, $day ) {
        if ( (string) $day === (string) $order->get_meta( self::META_STAFF ) ) {
            return true;
        }
        return method_exists( $order, 'get_created_via' ) && 'admin' === (string) $order->get_created_via();
    }

    /**
     * The day this order takes from the same customer's other open orders
     * to the same address — the theme puts a paid order in the box they
     * share, and that box keeps this day. '' when the theme has no such
     * answer, combining is switched off, there is no such order, or the
     * delivery rules would not offer that day today (it has passed, it is
     * inside the notice — the box leaves today or tomorrow —, blocked, or a
     * closed weekday): a day the shop cannot keep is never promised. A day
     * that is only fully booked is taken: the order goes in a box that is
     * already counted. Only ever asked for the logged-in customer's own order.
     */
    private static function join_day( $order ) {
        if ( ! class_exists( 'FisHotel_Fulfillment' ) || ! method_exists( 'FisHotel_Fulfillment', 'day_for_next_order' ) ) {
            return '';
        }
        if ( ( defined( 'FISHOTEL_AUTO_FULFILLMENT_OFF' ) && FISHOTEL_AUTO_FULFILLMENT_OFF ) || '0' === (string) get_option( 'fishotel_auto_fulfillment', '1' ) ) {
            return '';
        }
        try {
            $day = (string) FisHotel_Fulfillment::day_for_next_order( $order );
        } catch ( \Throwable $e ) {
            return '';
        }
        if ( ! FisHotel_Delivery_Rules::is_ymd( $day ) ) {
            return '';
        }
        $why = fishotel_delivery_rules()->why_not( $day, null, false ); // false = the daily cap does not count here
        return FisHotel_Delivery_Rules::CODE_OK === $why['code'] ? $day : '';
    }

    /** The days the checkout would offer right now: [ 'YYYY-MM-DD' => 'Thursday, December 3, 2026' ]. */
    public static function open_days() {
        $days = [];
        foreach ( fishotel_delivery_rules()->allowed_dates() as $row ) {
            if ( $row['open'] ) {
                $days[ $row['date'] ] = $row['long_label'];
            }
        }
        return $days;
    }

    /* ─────────────────────────────────────────────
     *  What the pay page prints
     * ───────────────────────────────────────────── */

    /** The order of the pay page being shown, or null. */
    private static function page_order() {
        global $wp;
        $id = ( is_object( $wp ) && isset( $wp->query_vars['order-pay'] ) ) ? abs( (int) $wp->query_vars['order-pay'] ) : 0;
        if ( $id <= 0 || ! function_exists( 'wc_get_order' ) ) {
            return null;
        }
        $order = wc_get_order( $id );
        return $order instanceof WC_Order ? $order : null;
    }

    /** woocommerce_pay_order_before_payment: above the payment methods. */
    public static function print_block() {
        self::$printed_for = 0;
        $order             = self::page_order();
        $html              = $order ? self::block_html( $order ) : '';
        if ( '' !== $html ) {
            self::$printed_for = (int) $order->get_id();
            echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside
        }
    }

    /** woocommerce_pay_order_before_submit: only when the form above did not fire the first hook. */
    public static function print_block_late() {
        $order = self::page_order();
        if ( ! $order || self::$printed_for === (int) $order->get_id() ) {
            return;
        }
        echo self::block_html( $order ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside
    }

    /** "Tuesday, November 24, 2026" for a stored day. */
    private static function words( $ymd ) {
        return fishotel_delivery_rules()->format_label( $ymd );
    }

    /** The first sentence: what is wrong with the saved day ('' when it cannot be read). */
    private static function sentence( array $state ) {
        if ( self::PASSED === $state['ask'] ) {
            return sprintf( 'The delivery day on this order, %s, has passed.', self::words( $state['day'] ) );
        }
        if ( self::GONE === $state['ask'] ) {
            return sprintf( 'The delivery day on this order, %s, is no longer available.', self::words( $state['day'] ) );
        }
        return '';
    }

    /** The block for this order's pay page, '' when there is nothing to say. */
    public static function block_html( $order ) {
        $state = self::state( $order );
        if ( '' === $state['ask'] || $state['stranger'] ) {
            return '';
        }
        $first = self::sentence( $state );
        $box   = 'background:#0f0f0f;border:1px solid #d4a574;border-radius:6px;padding:14px 16px;margin:14px 0 16px;color:#EDE0C0;';
        $line  = 'margin:0 0 10px;font-weight:600;color:#EDE0C0;';

        if ( '' !== $state['join_day'] ) {
            $text = trim( $first . ' ' . sprintf( 'This order will arrive on %s, the same day as your other open order.', self::words( $state['join_day'] ) ) );
            return '<div id="fishotel-pay-day" style="' . esc_attr( $box ) . '"><p style="' . esc_attr( $line ) . 'margin-bottom:0;">' . esc_html( $text ) . '</p></div>';
        }

        $open = self::open_days();
        if ( empty( $open ) ) {
            $text = trim( $first . ' ' . self::TEXT_NO_DAYS );
            return '<div id="fishotel-pay-day" style="' . esc_attr( $box ) . '"><p style="' . esc_attr( $line ) . 'margin-bottom:0;">' . esc_html( $text ) . '</p></div>';
        }

        $text   = '' !== $first ? $first . ' Please pick a new one.' : 'Please pick a delivery day for this order.';
        $posted = isset( $_POST[ self::FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::FIELD ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- only pre-selects the list
        ob_start();
        echo '<div id="fishotel-pay-day" style="' . esc_attr( $box ) . '">';
        echo '<p style="' . esc_attr( $line ) . '">' . esc_html( $text ) . '</p>';
        woocommerce_form_field( self::FIELD, [
            'type'     => 'select',
            'class'    => [ 'form-row-wide' ],
            'label'    => '' !== $first ? 'New delivery day' : 'Delivery day',
            'required' => true,
            'options'  => [ '' => '— Choose a delivery day —' ] + $open,
        ], isset( $open[ $posted ] ) ? $posted : '' );
        echo '</div>';
        return (string) ob_get_clean();
    }

    /* ─────────────────────────────────────────────
     *  "Pay for order" is pressed
     * ───────────────────────────────────────────── */

    /**
     * woocommerce_before_pay_action. WooCommerce takes the payment only when
     * no error notice is waiting, so an error here refuses the payment and
     * shows the pay page again with the sentence.
     */
    public static function before_pay( $order ) {
        $state = self::state( $order );
        if ( '' === $state['ask'] ) {
            return;
        }
        if ( $state['stranger'] ) {
            wc_add_notice( self::TEXT_LOG_IN, 'error' );
            return;
        }
        if ( '' !== $state['join_day'] ) {
            self::save_day( $order, $state, $state['join_day'], true );
            return;
        }
        if ( empty( self::open_days() ) ) {
            wc_add_notice( self::TEXT_NO_DAYS, 'error' );
            return;
        }
        $posted = isset( $_POST[ self::FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::FIELD ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checked the pay form's nonce
        if ( '' === $posted ) {
            wc_add_notice( self::TEXT_PICK, 'error' );
            return;
        }
        $rules = fishotel_delivery_rules();
        $why   = $rules->why_not( $posted );
        if ( FisHotel_Delivery_Rules::CODE_OK !== $why['code'] ) {
            // About the day that was just sent, never about the day saved on the order —
            // and it names no other day (the list on the page holds the days on offer).
            if ( FisHotel_Delivery_Rules::CODE_INVALID === $why['code'] || ! FisHotel_Delivery_Rules::is_ymd( $posted ) ) {
                $text = 'That is not a delivery day.';
            } elseif ( FisHotel_Delivery_Rules::CODE_FULL === $why['code'] ) {
                $text = $rules->format_label( $posted ) . ' is fully booked.';
            } else {
                $text = $rules->format_label( $posted ) . ' is not a day we can deliver on.';
            }
            wc_add_notice( $text . ' Please pick another day.', 'error' );
            return;
        }
        self::save_day( $order, $state, $posted, false );
    }

    /** Put the new day on the order (one save) with a note only staff can read. */
    private static function save_day( $order, array $state, $new, $joined ) {
        $old = (string) $order->get_meta( self::META_DAY );
        $order->update_meta_data( self::META_DAY, $new );
        $order->delete_meta_data( self::META_STAFF );

        $was = 'The date saved before could not be read.';
        if ( self::PASSED === $state['ask'] ) {
            $was = 'The date saved before, ' . FisHotel_US_Dates::show( $old ) . ', had passed.';
        } elseif ( self::GONE === $state['ask'] ) {
            $why = function_exists( 'fishotel_delivery_rules' ) ? fishotel_delivery_rules()->why_not( $old, null, false ) : [ 'code' => '' ];
            $was = 'The date saved before, ' . FisHotel_US_Dates::show( $old )
                . ( FisHotel_Delivery_Rules::CODE_TOO_SOON === ( $why['code'] ?? '' ) ? ', was too soon to ship on.' : ', was no longer a day we deliver on.' );
        }
        $note = $joined
            ? 'FISHOTEL NOTICE (pay page): delivery date set to ' . FisHotel_US_Dates::show( $new ) . ', the day of the customer\'s other open order to the same address. ' . $was
            : 'FISHOTEL NOTICE (pay page): the customer picked a new delivery date, ' . FisHotel_US_Dates::show( $new ) . ', before paying. ' . $was;
        // false = a private note: staff only, never e-mailed, never in My Account.
        $order->add_order_note( $note, false );
        $order->save();
    }

    /* ─────────────────────────────────────────────
     *  The net under it
     * ───────────────────────────────────────────── */

    /**
     * An order has just turned Processing with a delivery day that had
     * already passed — it was paid some way that never showed the pay form
     * (a payment made outside the page, a status set by hand). Nothing is
     * changed and nothing is held: staff get one private note and one e-mail
     * saying what to do. Called once per order by the status check.
     *
     * @return bool true when staff were told.
     */
    public static function note_processing_after_day( $order, $day ) {
        $day = (string) $day;
        if ( ! FisHotel_Delivery_Rules::is_ymd( $day ) ) {
            return false;
        }
        $today = fishotel_delivery_rules()->today()->format( 'Y-m-d' );
        if ( strcmp( $day, $today ) >= 0 ) {
            return false;
        }
        $shown = FisHotel_US_Dates::show( $day );
        $order->add_order_note(
            'FISHOTEL NOTICE: this order turned Processing on ' . FisHotel_US_Dates::show( $today ) . ', but its delivery date (' . $shown . ') had already passed and the customer was not asked for a new one. '
            . 'What to do: agree a new delivery day with the customer and set it in the FisHotel Delivery Date box on this order.',
            false
        );
        wp_mail(
            get_option( 'admin_email' ),
            '[FisHotel] Order #' . $order->get_order_number() . ' turned Processing after its delivery date had passed',
            'Order #' . $order->get_order_number() . ' has the delivery date ' . $shown . ". That day had already passed when the order turned Processing.\n"
            . "Please agree a new delivery day with the customer and set it in the FisHotel Delivery Date box on the order.\n\n"
            . FisHotel_Order_Meta::edit_url( $order )
        );
        return true;
    }
}
