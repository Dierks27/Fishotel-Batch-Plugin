<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait FisHotel_Helpers {

    /**
     * How a batch name is compared (10.42.1): letter case, extra spaces, the
     * backslashes WordPress adds to posted text and "&amp;" for "&" make no difference.
     */
    private function batch_name_key( $name ) {
        $name = html_entity_decode( str_replace( '\\', '', (string) $name ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $name = trim( preg_replace( '/\s+/', ' ', $name ) );
        return function_exists( 'mb_strtolower' ) ? mb_strtolower( $name, 'UTF-8' ) : strtolower( $name );
    }

    private function is_same_batch_name( $a, $b ) {
        $key = $this->batch_name_key( $a );
        return '' !== $key && $key === $this->batch_name_key( $b );
    }

    /** The saved spelling of a batch, found whatever the letter case of $name; null when it is not in the list. */
    private function find_saved_batch( $name ) {
        $batches = array_filter( array_map( 'trim', explode( "\n", (string) get_option( 'fishotel_batches', '' ) ) ) );
        if ( in_array( $name, $batches, true ) ) {
            return $name;
        }
        foreach ( $batches as $batch ) {
            if ( $this->is_same_batch_name( $batch, $name ) ) {
                return $batch;
            }
        }
        return null;
    }

    /** The stage of a saved batch; open for ordering until one is set, as on the gate page. */
    private function saved_batch_stage( $batch ) {
        $statuses = (array) get_option( 'fishotel_batch_statuses', [] );
        if ( isset( $statuses[ $batch ] ) ) {
            return $statuses[ $batch ];
        }
        foreach ( $statuses as $name => $stage ) {
            if ( $this->is_same_batch_name( $name, $batch ) ) {
                return $stage;
            }
        }
        return 'open_ordering';
    }

    private function get_deposit_amount( $batch_name = '' ) {
        $amounts = get_option( 'fishotel_batch_deposit_amounts', [] );
        if ( ! empty( $batch_name ) ) {
            $key = sanitize_title( $batch_name );
            if ( isset( $amounts[$key] ) && (float) $amounts[$key] > 0 ) {
                return (float) $amounts[$key];
            }
        }
        return 25.0; // Safety fallback — set deposit amount per batch in Section 5
    }
    private function get_deposit_product_id() {
        return (int) get_option( 'fishotel_deposit_product_id', 31985 );
    }

    private function get_paid_deposits( $user_id ) {
        $paid = get_user_meta( $user_id, '_fishotel_paid_deposits', true );
        return is_array( $paid ) ? $paid : [];
    }

    /**
     * Change one user-meta row by comparing it first (10.42.1). $change gets the value as it is
     * in the database now and answers the new one, or null to leave it. The write is one UPDATE
     * that only matches while the old value is still there, so of several requests at the same
     * moment one wins; the others read again and decide again.
     *
     * @return bool True when this call wrote its value.
     */
    private function change_user_meta_row( $user_id, $meta_key, callable $change ) {
        global $wpdb;
        $done = false;
        for ( $try = 0; $try < 25 && ! $done; $try++ ) {
            if ( $try ) {
                usleep( mt_rand( 1000, 8000 ) );
            }
            $row = $wpdb->get_row( $wpdb->prepare(
                "SELECT umeta_id, meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s ORDER BY umeta_id ASC LIMIT 1",
                $user_id, $meta_key
            ) );
            $new = $change( $row ? maybe_unserialize( $row->meta_value ) : '' );
            if ( null === $new ) {
                break;
            }
            if ( ! $row ) {
                $done = (bool) add_user_meta( $user_id, $meta_key, wp_slash( $new ), true );
                continue;
            }
            $value = (string) maybe_serialize( $new );
            $done  = $value === (string) $row->meta_value // nothing to write
                || 1 === (int) $wpdb->query( $wpdb->prepare(
                    "UPDATE {$wpdb->usermeta} SET meta_value = %s WHERE umeta_id = %d AND meta_value = %s",
                    $value, $row->umeta_id, $row->meta_value
                ) );
        }
        wp_cache_delete( $user_id, 'user_meta' ); // the direct UPDATE bypassed WP's meta cache
        return $done;
    }

    /** Take the paid record of a batch away. Only the one call that removed it gets it; null = there was none. */
    private function take_deposit_record( $user_id, $batch_name ) {
        $key    = sanitize_title( $batch_name );
        $record = null;
        $taken  = $this->change_user_meta_row( $user_id, '_fishotel_paid_deposits', function ( $paid ) use ( $key, &$record ) {
            if ( ! is_array( $paid ) || ! isset( $paid[ $key ] ) ) {
                return null;
            }
            $record = $paid[ $key ];
            unset( $paid[ $key ] );
            return $paid;
        } );
        return $taken ? $record : null;
    }

    /** Whether the customer still has a request with fish in it for this batch. */
    private function has_live_request( $user_id, $batch_name ) {
        $requests = get_posts( [
            'post_type'   => 'fish_request',
            'post_status' => 'any',
            'meta_key'    => '_customer_id',
            'meta_value'  => $user_id,
            'numberposts' => -1,
        ] );
        foreach ( $requests as $request ) {
            $name = (string) get_post_meta( $request->ID, '_batch_name', true );
            // The same slug shares one paid record, so it counts as the same batch too.
            if ( ! $this->is_same_batch_name( $name, $batch_name ) && sanitize_title( $name ) !== sanitize_title( $batch_name ) ) continue;
            if ( ! empty( json_decode( (string) get_post_meta( $request->ID, '_cart_items', true ), true ) ) ) return true;
        }
        return false;
    }

    /**
     * The deposit of a batch comes back once, and only what is owed (10.42.1). Called by both
     * remove actions after a request was emptied: nothing while another request of the customer
     * for the batch still holds fish, nothing without a paid record. The record is taken away
     * first and only the call that removed it adds to the balance.
     *
     * @return bool True when the deposit went back to the wallet.
     */
    private function return_deposit_when_last_request_empties( $user_id, $batch_name ) {
        if ( $this->has_live_request( $user_id, $batch_name ) ) {
            return false;
        }
        $record = $this->take_deposit_record( $user_id, $batch_name );
        if ( null === $record || ! empty( $record['found'] ) ) {
            return false; // no record, or one the plugin wrote for a request that had none: nothing was taken
        }
        // The amount taken, whatever the setting is now. A record with amount 0 (marked paid by
        // hand) gives back the amount set for the batch.
        $amount = is_array( $record ) && isset( $record['amount'] ) ? (float) $record['amount'] : 0.0;
        if ( $amount <= 0 ) {
            $amount = $this->get_deposit_amount( $batch_name );
        }
        $added = $this->change_user_meta_row( $user_id, '_fishotel_deposit_balance', function ( $balance ) use ( $amount ) {
            return (float) $balance + $amount;
        } );
        if ( ! $added ) {
            $this->update_user_deposit_balance( $user_id, $amount );
        }

        $line = [ 'date' => current_time( 'mysql' ), 'amount' => $amount, 'reason' => 'Deposit returned: ' . $batch_name, 'admin_id' => 0 ];
        $this->change_user_meta_row( $user_id, '_fishotel_wallet_history', function ( $history ) use ( $line ) {
            $history   = is_array( $history ) ? $history : [];
            $history[] = $line;
            return $history;
        } );
        update_user_meta( $user_id, '_fishotel_wallet_last_updated', $line['date'] );
        return true;
    }

    private function mark_deposit_paid( $user_id, $batch_name, $amount = 0, $order_id = 0, $manual = false, $found = false ) {
        $key = sanitize_title( $batch_name );
        $record = [
            'amount'   => (float) $amount,
            'date'     => current_time( 'mysql' ),
            'order_id' => (int) $order_id,
            'manual'   => (bool) $manual,
            'notes'    => $manual ? 'Manually marked paid by admin' : ''
        ];
        if ( $found ) {
            $record['found'] = true; // written because a request was found without a record: no deposit was taken for it
        }
        // Added to the records as they are now, so a record taken away meanwhile is not written back.
        $this->change_user_meta_row( $user_id, '_fishotel_paid_deposits', function ( $paid ) use ( $key, $record, $found ) {
            $paid = is_array( $paid ) ? $paid : [];
            if ( $found && isset( $paid[ $key ] ) ) {
                return null; // a real record was written in the meantime
            }
            $paid[ $key ] = $record;
            return $paid;
        } );
    }

    private function is_deposit_paid_for_batch( $user_id, $batch_name ) {
        if ( ! $user_id || empty( $batch_name ) ) return false;

        $paid = $this->get_paid_deposits( $user_id );
        $key = sanitize_title( $batch_name );
        if ( isset( $paid[$key] ) ) return true;

        $existing = get_posts([
            'post_type'   => 'fish_request',
            'meta_key'    => '_customer_id',
            'meta_value'  => $user_id,
            'meta_query'  => [
                ['key' => '_batch_name', 'value' => $batch_name],
                ['key' => '_cart_items', 'value' => '[]', 'compare' => '!='],
            ],
            'numberposts' => 1
        ]);

        if ( ! empty( $existing ) ) {
            $this->mark_deposit_paid( $user_id, $batch_name, 0, 0, false, true );
            return true;
        }
        return false;
    }

    private function get_user_deposit_balance( $user_id ) {
        return (float) get_user_meta( $user_id, '_fishotel_deposit_balance', true );
    }

    private function update_user_deposit_balance( $user_id, $amount ) {
        $current = $this->get_user_deposit_balance( $user_id );
        update_user_meta( $user_id, '_fishotel_deposit_balance', $current + $amount );
    }

    /**
     * Load assists/us-dates.js (window.FisHotelUSDates) on the wp-admin page
     * being drawn: the browser's twin of FisHotel_US_Dates, for a page whose own
     * script shows a date. Called while the page renders, so it lands in the footer.
     */
    private function fishotel_enqueue_us_dates() {
        wp_enqueue_script( 'fishotel-us-dates', plugins_url( 'assists/us-dates.js', FISHOTEL_PLUGIN_FILE ), [], FISHOTEL_VERSION, true );
    }

    /**
     * Every wp-admin page (10.38): assists/us-dates.js is on it, so every calendar
     * field there — the order's FisHotel Delivery Date, Blocked Dates, a batch's
     * Closed and Arrival dates, Ship Day, the Last Call deadline — reads a year
     * typed as "26" as 2026 in front of the person. A browser alone keeps 0026.
     * Hooked on admin_enqueue_scripts.
     */
    public function fishotel_enqueue_us_dates_everywhere() {
        $this->fishotel_enqueue_us_dates();
    }

}
