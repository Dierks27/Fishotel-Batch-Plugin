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

    /** Shown when another action of the same customer is still running; nothing was changed. */
    private static $customer_busy = 'Please try again in a moment.';

    /** The customers whose lock this request holds: user id => true. */
    private $customer_locks = [];

    /**
     * One customer, one money action at a time (10.42.1). Everything that reads a customer's
     * wallet balance, paid-deposit records or requests and then changes them does it in $work,
     * while this request holds the customer's lock: a named lock of the database, so it counts for
     * every request on the site. $work reads what it decides on inside (get_paid_deposits(),
     * get_user_deposit_balance() and fresh_post_meta() then read the database, not a cache) and
     * RETURNS its answer; it never sends it or ends the request itself, so the lock is always given
     * back here. Asked for again by the same request, $work just runs: the outermost call holds
     * the lock and gives it back.
     *
     * @param callable $work Must not return null.
     * @param int      $wait Seconds to wait for another request.
     * @return mixed What $work returned; null when the lock was not obtained: $work did not run.
     */
    private function with_customer_lock( $user_id, callable $work, $wait = 5 ) {
        global $wpdb;
        $user_id = (int) $user_id;
        if ( isset( $this->customer_locks[ $user_id ] ) ) {
            return $work();
        }
        // The lock's name is known to the whole database server and at most 64 characters long.
        $name = 'fishotel_' . md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . $wpdb->base_prefix ) . '_' . $user_id;
        if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $name, $wait ) ) ) {
            return null;
        }
        $this->customer_locks[ $user_id ] = true;
        try {
            return $work();
        } finally {
            unset( $this->customer_locks[ $user_id ] );
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $name ) );
        }
    }

    /** A change staff make to a customer's wallet, deposits or requests: under the customer's lock, or not at all. */
    private function change_as_staff( $user_id, callable $change ) {
        $done = $this->with_customer_lock( $user_id, function () use ( $change ) {
            $change();
            return true;
        } );
        if ( ! $done ) wp_die( esc_html( self::$customer_busy ) );
    }

    /** The row of one user-meta key as it is in the database now; null when there is none. */
    private function fresh_user_meta_row( $user_id, $meta_key ) {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare(
            "SELECT umeta_id, meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s ORDER BY umeta_id ASC LIMIT 1",
            $user_id, $meta_key
        ) );
    }

    /** A user-meta value: from the database while this request holds the customer's lock, else as WordPress has it. */
    private function customer_meta( $user_id, $meta_key ) {
        if ( ! isset( $this->customer_locks[ (int) $user_id ] ) ) {
            return get_user_meta( $user_id, $meta_key, true );
        }
        $row = $this->fresh_user_meta_row( $user_id, $meta_key );
        return $row ? maybe_unserialize( $row->meta_value ) : '';
    }

    /** One post-meta value as it is in the database now ('' when there is none); WordPress's copy is dropped too. */
    private function fresh_post_meta( $post_id, $meta_key ) {
        global $wpdb;
        wp_cache_delete( $post_id, 'post_meta' );
        $value = $wpdb->get_var( $wpdb->prepare(
            "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 1",
            $post_id, $meta_key
        ) );
        return null === $value ? '' : maybe_unserialize( $value );
    }

    /** The fish of a request as they are in the database now. */
    private function fresh_request_items( $request_id ) {
        $items = json_decode( (string) $this->fresh_post_meta( $request_id, '_cart_items' ), true );
        return is_array( $items ) ? $items : [];
    }

    /** Put the fish of a request line back in stock. */
    private function restore_stock( $item ) {
        $batch_id = intval( $item['batch_id'] );
        if ( $batch_id ) {
            update_post_meta( $batch_id, '_stock', (float) $this->fresh_post_meta( $batch_id, '_stock' ) + intval( $item['qty'] ) );
        }
    }

    private function get_paid_deposits( $user_id ) {
        $paid = $this->customer_meta( $user_id, '_fishotel_paid_deposits' );
        return is_array( $paid ) ? $paid : [];
    }

    /**
     * Change one user-meta row by comparing it first (10.42.1). $change gets the value as it is
     * in the database now and answers the new one, or null to leave it. The write is one UPDATE
     * that only matches while the old value is still there, so of several requests at the same
     * moment one wins; the others read again and decide again. A row that is not there yet is
     * added under the customer's lock: WordPress counts first and inserts after.
     *
     * @return bool True when this call wrote its value.
     */
    private function change_user_meta_row( $user_id, $meta_key, callable $change ) {
        global $wpdb;
        $user_id = (int) $user_id;
        $done    = false;
        for ( $try = 0; $try < 25 && ! $done; $try++ ) {
            if ( $try ) {
                usleep( mt_rand( 1000, 8000 ) );
            }
            $row = $this->fresh_user_meta_row( $user_id, $meta_key );
            $new = $change( $row ? maybe_unserialize( $row->meta_value ) : '' );
            if ( null === $new ) {
                break;
            }
            if ( ! $row ) {
                $done = $this->with_customer_lock( $user_id, function () use ( $user_id, $meta_key, $new ) {
                    return (bool) add_user_meta( $user_id, $meta_key, wp_slash( $new ), true );
                } );
                if ( null === $done ) {
                    $done = false;
                    break;
                }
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
            'post_type'     => 'fish_request',
            'post_status'   => 'any',
            'meta_key'      => '_customer_id',
            'meta_value'    => $user_id,
            'numberposts'   => -1,
            'cache_results' => false, // as it is in the database now, not as this request read it before
        ] );
        foreach ( $requests as $request ) {
            $name = (string) $this->fresh_post_meta( $request->ID, '_batch_name' );
            // The same slug shares one paid record, so it counts as the same batch too.
            if ( ! $this->is_same_batch_name( $name, $batch_name ) && sanitize_title( $name ) !== sanitize_title( $batch_name ) ) continue;
            if ( $this->fresh_request_items( $request->ID ) ) return true;
        }
        return false;
    }

    /**
     * The deposit of a batch comes back once, and only what is owed (10.42.1). Called by both
     * remove actions after a request was emptied: nothing while another request of the customer
     * for the batch still holds fish, nothing without a paid record. The record is taken away
     * first and only the call that removed it adds to the balance. A request sent meanwhile was
     * told that the deposit is paid, so the requests are looked at once more: when there is one
     * the record is put back for it. The remove actions hold the customer's lock, so a customer's
     * own new request waits; the second look is for a request that did not (one staff made).
     *
     * @return bool True when the deposit went back to the wallet.
     */
    private function return_deposit_when_last_request_empties( $user_id, $batch_name ) {
        $record = null;
        for ( $try = 0; $try < 10 && null === $record; $try++ ) {
            if ( $this->has_live_request( $user_id, $batch_name ) ) {
                return false;
            }
            $record = $this->take_deposit_record( $user_id, $batch_name );
            if ( null === $record ) {
                return false; // nothing was taken, or it already went back
            }
            if ( $this->has_live_request( $user_id, $batch_name )
                && $this->write_deposit_record( $user_id, $batch_name, $record, true ) ) {
                $record = null; // put back; look again, that request may be emptied by now
            }
            // Not put back: the new request has a deposit of its own by now, so this one is owed.
        }
        if ( ! $this->is_deposit_record_owed( $record ) ) {
            return false;
        }
        // The amount taken, whatever the setting is now. A record with amount 0 (marked paid by
        // hand) gives back the amount set for the batch.
        $amount = (float) ( $record['amount'] ?? 0 );
        if ( $amount <= 0 ) {
            $amount = $this->get_deposit_amount( $batch_name );
        }
        $this->update_user_deposit_balance( $user_id, $amount );

        $this->add_wallet_history_line( $user_id, [ 'amount' => $amount, 'reason' => 'Deposit returned: ' . $batch_name, 'admin_id' => 0 ] );
        return true;
    }

    /** Add one line, dated now, to the customer's wallet history. */
    private function add_wallet_history_line( $user_id, array $line ) {
        $line = [ 'date' => current_time( 'mysql' ) ] + $line;
        $this->change_user_meta_row( $user_id, '_fishotel_wallet_history', function ( $history ) use ( $line ) {
            $history   = is_array( $history ) ? $history : [];
            $history[] = $line;
            return $history;
        } );
        update_user_meta( $user_id, '_fishotel_wallet_last_updated', $line['date'] );
    }

    /**
     * Whether a paid record stands for a deposit: an amount was taken, or staff marked it paid by
     * hand. A record with amount 0 and no hand mark is one the plugin wrote by itself for a
     * request that had none: no deposit was taken for it.
     */
    private function is_deposit_record_owed( $record ) {
        return is_array( $record ) && ( (float) ( $record['amount'] ?? 0 ) > 0 || ! empty( $record['manual'] ) );
    }

    /**
     * Write the paid record of a batch, unless there is one already (with $replace_empty: unless
     * there is one that stands for a deposit). Of several calls at the same moment one writes.
     *
     * @return bool True when this call wrote the record.
     */
    private function write_deposit_record( $user_id, $batch_name, $record, $replace_empty ) {
        $key = sanitize_title( $batch_name );
        // Added to the records as they are now, so a record taken away meanwhile is not written back.
        return $this->change_user_meta_row( $user_id, '_fishotel_paid_deposits', function ( $paid ) use ( $key, $record, $replace_empty ) {
            $paid = is_array( $paid ) ? $paid : [];
            if ( isset( $paid[ $key ] ) && ( ! $replace_empty || $this->is_deposit_record_owed( $paid[ $key ] ) ) ) {
                return null;
            }
            $paid[ $key ] = $record;
            return $paid;
        } );
    }

    /**
     * Take the deposit of a batch for a request that was just saved: the record first, and only
     * the call that wrote it takes the amount, so a batch has one deposit. $covered says that the
     * customer already had a record when the request came in; then the deposit is taken only when
     * that record went away meanwhile.
     *
     * @return bool True when the amount was taken from the wallet.
     */
    private function take_deposit_for_request( $user_id, $batch_name, $amount, $covered ) {
        if ( ! $this->write_deposit_record( $user_id, $batch_name, $this->new_deposit_record( $amount ), ! $covered ) ) {
            return false;
        }
        $this->update_user_deposit_balance( $user_id, -$amount );
        // Goes back at once when the request was emptied before its record was written.
        $this->return_deposit_when_last_request_empties( $user_id, $batch_name );
        return true;
    }

    private function new_deposit_record( $amount = 0, $order_id = 0, $manual = false ) {
        return [
            'amount'   => (float) $amount,
            'date'     => current_time( 'mysql' ),
            'order_id' => (int) $order_id,
            'manual'   => (bool) $manual,
            'notes'    => $manual ? 'Manually marked paid by admin' : ''
        ];
    }

    private function mark_deposit_paid( $user_id, $batch_name, $amount = 0, $order_id = 0, $manual = false ) {
        $key    = sanitize_title( $batch_name );
        $record = $this->new_deposit_record( $amount, $order_id, $manual );
        $this->change_user_meta_row( $user_id, '_fishotel_paid_deposits', function ( $paid ) use ( $key, $record ) {
            $paid         = is_array( $paid ) ? $paid : [];
            $paid[ $key ] = $record;
            return $paid;
        } );
    }

    private function is_deposit_paid_for_batch( $user_id, $batch_name ) {
        if ( ! $user_id || empty( $batch_name ) ) return false;

        $paid = $this->get_paid_deposits( $user_id );
        $key = sanitize_title( $batch_name );
        if ( isset( $paid[$key] ) ) return true;
        if ( ! $this->has_covering_request( $user_id, $batch_name ) ) return false;

        // Covered, but no deposit was taken for it: a record with amount 0 and no hand mark. Both are
        // looked at once more under the customer's lock, so no record is written for a request that
        // is being emptied. Not obtained: nothing is written; the request was there a moment ago.
        $covered = $this->with_customer_lock( $user_id, function () use ( $user_id, $batch_name, $key ) {
            if ( isset( $this->get_paid_deposits( $user_id )[ $key ] ) ) return true;
            if ( ! $this->has_covering_request( $user_id, $batch_name ) ) return false;
            $this->write_deposit_record( $user_id, $batch_name, $this->new_deposit_record(), false );
            return true;
        } );
        return null === $covered || $covered;
    }

    /** Whether a request with fish of the customer covers this batch without a paid record. */
    private function has_covering_request( $user_id, $batch_name ) {
        return ! empty( get_posts([
            'post_type'   => 'fish_request',
            'meta_key'    => '_customer_id',
            'meta_value'  => $user_id,
            'meta_query'  => [
                ['key' => '_batch_name', 'value' => $batch_name],
                ['key' => '_cart_items', 'value' => '[]', 'compare' => '!='],
            ],
            'numberposts' => 1,
            'cache_results' => false,
        ]) );
    }

    private function get_user_deposit_balance( $user_id ) {
        return (float) $this->customer_meta( $user_id, '_fishotel_deposit_balance' );
    }

    /** Add to the wallet balance as it is in the database now, so two changes at the same moment both count. */
    private function update_user_deposit_balance( $user_id, $amount ) {
        $written = $this->change_user_meta_row( $user_id, '_fishotel_deposit_balance', function ( $balance ) use ( $amount ) {
            return (float) $balance + $amount;
        } );
        if ( ! $written ) {
            update_user_meta( $user_id, '_fishotel_deposit_balance', $this->get_user_deposit_balance( $user_id ) + $amount );
        }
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
