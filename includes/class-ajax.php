<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait FisHotel_Ajax {

    public function ajax_submit_requests() {
        check_ajax_referer( 'fishotel_batch_ajax', 'nonce' );
        $posted_items = json_decode( wp_unslash( $_POST['cart_items'] ?? '' ), true );
        // Decode entities first: gate pages rendered before the JSON-literal fix (or served from an HTML cache) still post "Cebu &amp; Bali" for "Cebu & Bali".
        $batch_name   = sanitize_text_field( html_entity_decode( (string) ( $_POST['batch_name'] ?? '' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );

        if ( empty( $posted_items ) || ! is_array( $posted_items ) ) wp_send_json_error( [ 'message' => 'No items.' ] );

        $user_id = get_current_user_id();
        if ( ! $user_id ) wp_send_json_error( [ 'message' => 'Please log in to submit a request.' ] );

        // ── Rebuild every line server-side ──────────────────────────────────
        // The browser used to supply batch_id / qty / price / fish_name / total verbatim and they
        // were stored as sent: a negative qty *added* stock, an oversized qty silently zeroed it,
        // a batch_id from another or closed batch reserved fish there, and the posted price/name
        // flowed into the boarding pass, Order Summary and supplier Excel. Only batch_id and qty
        // are taken from the client now; everything else comes from the posts.
        // The batch comes from the saved list, whatever the letter case of the posted name, and its
        // saved spelling is used from here on (10.42.1).
        $batch_name = $this->find_saved_batch( $batch_name );
        if ( null === $batch_name || 'open_ordering' !== $this->saved_batch_stage( $batch_name ) ) {
            wp_send_json_error( [ 'message' => 'This batch is no longer open for requests.' ] );
        }
        $deposit_amount = $this->get_deposit_amount( $batch_name );

        $qty_by_batch = [];
        foreach ( $posted_items as $raw ) {
            if ( ! is_array( $raw ) ) continue;
            $batch_id = intval( $raw['batch_id'] ?? 0 );
            if ( $batch_id < 1 ) continue;
            $qty = max( 1, intval( $raw['qty'] ?? 1 ) );
            // Merge duplicate lines for the same fish so the stock check below sees the real total.
            $qty_by_batch[ $batch_id ] = ( $qty_by_batch[ $batch_id ] ?? 0 ) + $qty;
        }
        if ( empty( $qty_by_batch ) ) wp_send_json_error( [ 'message' => 'No items.' ] );

        // One action at a time for one customer: stock, deposit and balance are read, decided on and
        // written while this request holds the customer's lock.
        $this->send_customer_answer( $this->with_customer_lock( $user_id, function () use ( $user_id, $batch_name, $qty_by_batch, $deposit_amount ) {
            return $this->save_customer_request( $user_id, $batch_name, $qty_by_batch, $deposit_amount );
        } ) );
    }

    /** Send what was decided under the customer's lock: [ ok, data ], or null when the lock was not obtained. */
    private function send_customer_answer( $answer ) {
        if ( null === $answer ) {
            wp_send_json_error( [ 'message' => self::$customer_busy ] );
        }
        if ( $answer[0] ) {
            wp_send_json_success( $answer[1] );
        }
        wp_send_json_error( $answer[1] );
    }

    /**
     * Save a request, reserve its stock and take its deposit. Runs under the customer's lock.
     *
     * @return array [ ok, the data of the JSON answer ]
     */
    private function save_customer_request( $user_id, $batch_name, array $qty_by_batch, $deposit_amount ) {
        $cart_items = [];
        $total      = 0.0;
        foreach ( $qty_by_batch as $batch_id => $qty ) {
            $bp = get_post( $batch_id );
            // Letter case and spaces make no difference, like the MySQL meta match the gate page uses to list fish.
            if ( ! $bp || $bp->post_type !== 'fish_batch' || ! $this->is_same_batch_name( get_post_meta( $batch_id, '_batch_name', true ), $batch_name ) ) {
                return [ false, [ 'message' => 'One of the requested fish is not part of this batch. Please reload the page and try again.' ] ];
            }
            // Same display name the gate page renders (title with the " - size" suffix stripped).
            $fish_name = trim( preg_replace( '/\s+[\x{2013}\x{2014}-]\s+.+$/u', '', $bp->post_title ) );
            $stock     = (float) $this->fresh_post_meta( $batch_id, '_stock' );
            if ( $qty > $stock ) {
                return [ false, [ 'message' => 'Only ' . intval( $stock ) . ' of "' . $fish_name . '" available (you requested ' . $qty . '). Please reload the page and try again.' ] ];
            }
            $master_id = (int) get_post_meta( $batch_id, '_master_id', true );
            $price     = $master_id ? (float) get_post_meta( $master_id, '_selling_price', true ) : 0.0;

            // Same keys the rest of the plugin reads from _cart_items.
            $cart_items[] = [
                'batch_id'  => $batch_id,
                'fish_name' => $fish_name,
                'qty'       => $qty,
                'price'     => $price,
            ];
            $total += $price * $qty;
        }

        $is_admin_test = get_option( 'fishotel_admin_test_mode', 0 ) && current_user_can( 'manage_options' );

        $already_paid = $this->is_deposit_paid_for_batch( $user_id, $batch_name );
        $current_balance = $this->get_user_deposit_balance( $user_id );

        if ( $is_admin_test || $already_paid || $current_balance >= $deposit_amount ) {
            $request_id = wp_insert_post( [
                'post_type'   => 'fish_request',
                'post_title'  => 'Request #' . time() . ' - ' . $batch_name,
                'post_status' => 'publish',
            ]);

            if ( $request_id ) {
                $requested_at = current_time( 'mysql' );
                foreach ( $cart_items as &$item ) {
                    $item['requested_at'] = $requested_at;
                }
                unset( $item );

                update_post_meta( $request_id, '_customer_id', $user_id );
                update_post_meta( $request_id, '_batch_name', $batch_name );
                update_post_meta( $request_id, '_cart_items', wp_json_encode( $cart_items ) );
                update_post_meta( $request_id, '_total', $total );
                update_post_meta( $request_id, '_status', 'provisional' );
                update_post_meta( $request_id, '_deposit_verified', 1 );

                // The request is saved first and the deposit settled after it, so a removal at the
                // same moment either sees this request or is seen here (10.42.1). Under the
                // customer's lock none of their removals runs now; this order is the second line.
                if ( ! $is_admin_test && $this->take_deposit_for_request( $user_id, $batch_name, $deposit_amount, $already_paid ) ) {
                    $already_paid = false;
                }
                update_post_meta( $request_id, '_deposit_paid', 1 );

                foreach ( $cart_items as $item ) {
                    $batch_id = intval( $item['batch_id'] );
                    $qty = intval( $item['qty'] );
                    if ( $batch_id ) {
                        $current = (float) $this->fresh_post_meta( $batch_id, '_stock' );
                        update_post_meta( $batch_id, '_stock', max( 0, $current - $qty ) );
                    }
                }
            }

            return [ true, [
                'message' => 'Request saved and stock reserved.' . ( $already_paid ? ' (No additional deposit charged)' : '' )
            ] ];
        } else {
            $needed = $deposit_amount - $current_balance;
            return [ false, [
                'message' => 'Insufficient wallet balance. Please deposit $' . number_format( $needed, 2 ) . ' to reach the minimum.',
                'needs_payment' => true,
                'deposit_due' => $needed
            ] ];
        }
    }

    public function ajax_check_balance() {
        check_ajax_referer( 'fishotel_batch_ajax', 'nonce' );
        $user_id = get_current_user_id();
        // Same entity decode as ajax_submit_requests: an "&amp;" batch name would key the deposit lookup under the wrong slug.
        $batch_name = isset( $_POST['batch_name'] ) ? sanitize_text_field( html_entity_decode( (string) $_POST['batch_name'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) : '';

        $balance = $this->get_user_deposit_balance( $user_id );
        $deposit_amount = $this->get_deposit_amount( $batch_name );
        $already_paid = false;

        if ( ! empty( $batch_name ) ) {
            $already_paid = $this->is_deposit_paid_for_batch( $user_id, $batch_name );
        }

        $enough = $already_paid || ( $balance >= $deposit_amount );

        wp_send_json_success( [
            'enough_balance' => $enough,
            'already_paid'   => $already_paid,
            'needed'         => $enough ? 0 : ( $deposit_amount - $balance )
        ]);
    }

    public function ajax_login() {
        check_ajax_referer( 'fishotel_batch_ajax', 'nonce' );
        $username = sanitize_text_field( $_POST['username'] );
        $password = $_POST['password'];

        $user = wp_signon( [
            'user_login'    => $username,
            'user_password' => $password,
            'remember'      => true
        ], false );

        if ( is_wp_error( $user ) ) {
            wp_send_json_error( [ 'message' => $user->get_error_message() ] );
        } else {
            wp_set_current_user( $user->ID );
            wp_set_auth_cookie( $user->ID, true );
            wp_send_json_success( [ 'message' => 'Logged in successfully.' ] );
        }
    }

    public function ajax_save_hf_username() {
        check_ajax_referer( 'fishotel_batch_ajax', 'nonce' );
        $hf_username = sanitize_text_field( $_POST['hf_username'] );
        $user_id = get_current_user_id();

        if ( $user_id ) {
            update_user_meta( $user_id, '_fishotel_humble_username', $hf_username );
            wp_send_json_success( [ 'message' => 'Username saved.' ] );
        } else {
            wp_send_json_error( [ 'message' => 'Not logged in.' ] );
        }
    }

    public function ajax_get_order_details() {
        check_ajax_referer( 'fishotel_batch_ajax', 'nonce' );
        $request_id = intval( $_POST['request_id'] );
        $request = get_post( $request_id );
        if ( ! $request || (int) get_post_meta( $request_id, '_customer_id', true ) !== get_current_user_id() ) {
            wp_send_json_error( [ 'message' => 'Invalid request.' ] );
        }

        $batch_name = get_post_meta( $request_id, '_batch_name', true );
        $items = json_decode( get_post_meta( $request_id, '_cart_items', true ), true ) ?: [];

        $html = '<table class="modal-table"><thead><tr><th>Fish</th><th style="text-align:center;">Qty</th><th style="text-align:right;">Price</th><th style="text-align:right;">Total</th><th style="width:140px;"></th></tr></thead><tbody>';
        foreach ( $items as $index => $item ) {
            $line_total = $item['price'] * $item['qty'];
            $html .= '<tr>';
            $html .= '<td>' . esc_html( $item['fish_name'] ) . '</td>';
            $html .= '<td style="text-align:center;">' . $item['qty'] . '</td>';
            $html .= '<td style="text-align:right;">$' . number_format( $item['price'], 2 ) . '</td>';
            $html .= '<td style="text-align:right;">$' . number_format( $line_total, 2 ) . '</td>';
            $html .= '<td style="text-align:right;"><button class="remove-fish-btn" onclick="removeFish(' . $request_id . ',' . $index . ',' . intval( $item['batch_id'] ) . ')">Remove Fish</button></td>';
            $html .= '</tr>';
        }
        $html .= '</tbody></table>';

        wp_send_json_success( [ 'batch_name' => $batch_name, 'html' => $html ] );
    }

    public function ajax_remove_request_item() {
        check_ajax_referer( 'fishotel_batch_ajax', 'nonce' );

        $user_id = get_current_user_id();
        if ( ! $user_id ) {
            wp_send_json_error( [ 'message' => 'Not logged in.' ] );
        }

        $request_id = intval( $_POST['request_id'] );
        $batch_id   = intval( $_POST['batch_id'] );

        $this->send_customer_answer( $this->with_customer_lock( $user_id, function () use ( $user_id, $request_id, $batch_id ) {
            if ( ! $this->is_request_of( $user_id, $request_id ) ) {
                return [ false, [ 'message' => 'Invalid request.' ] ];
            }
            $items     = $this->fresh_request_items( $request_id );
            $found_idx = -1;
            foreach ( $items as $i => $it ) {
                if ( intval( $it['batch_id'] ) === $batch_id ) { $found_idx = $i; break; }
            }
            if ( $found_idx === -1 ) {
                return [ false, [ 'message' => 'Item not found.' ] ];
            }
            $batch_name = $this->fresh_post_meta( $request_id, '_batch_name' );
            $left       = $this->take_fish_out( $request_id, $items, $found_idx );
            if ( ! $left ) {
                wp_delete_post( $request_id, true );
            }
            return $this->fish_removed_answer( ! $left && $this->return_deposit_when_last_request_empties( $user_id, $batch_name ) );
        } ) );
    }

    public function ajax_remove_from_order() {
        check_ajax_referer( 'fishotel_batch_ajax', 'nonce' );
        $user_id    = get_current_user_id();
        $request_id = intval( $_POST['request_id'] );
        $fish_index = intval( $_POST['fish_index'] );
        // Which fish the button stood for: the same removal sent twice must not take the next line.
        $batch_id   = isset( $_POST['batch_id'] ) ? intval( $_POST['batch_id'] ) : null;

        $this->send_customer_answer( $this->with_customer_lock( $user_id, function () use ( $user_id, $request_id, $fish_index, $batch_id ) {
            if ( ! $this->is_request_of( $user_id, $request_id ) ) {
                return [ false, [ 'message' => 'Invalid request.' ] ];
            }
            $items = $this->fresh_request_items( $request_id );
            if ( ! isset( $items[ $fish_index ] ) || ( null !== $batch_id && intval( $items[ $fish_index ]['batch_id'] ) !== $batch_id ) ) {
                return $this->fish_removed_answer( false );
            }
            $left = $this->take_fish_out( $request_id, $items, $fish_index );
            return $this->fish_removed_answer( ! $left && $this->return_deposit_when_last_request_empties( $user_id, $this->fresh_post_meta( $request_id, '_batch_name' ) ) );
        } ) );
    }

    /** Whether this is a request of the customer, as it is in the database now. */
    private function is_request_of( $user_id, $request_id ) {
        return get_post( $request_id ) && (int) $this->fresh_post_meta( $request_id, '_customer_id' ) === $user_id;
    }

    /** Take one line out of a request and put its fish back in stock; returns the lines that are left. */
    private function take_fish_out( $request_id, array $items, $index ) {
        $this->restore_stock( $items[ $index ] );
        array_splice( $items, $index, 1 );
        update_post_meta( $request_id, '_cart_items', wp_json_encode( $items ) );
        $new_total = array_reduce( $items, fn( $carry, $it ) => $carry + ( $it['price'] * $it['qty'] ), 0 );
        update_post_meta( $request_id, '_total', $new_total );
        return $items;
    }

    private function fish_removed_answer( $deposit_refunded ) {
        return [ true, [
            'message'          => 'Fish removed and stock restored.' . ( $deposit_refunded ? ' Deposit refunded to wallet.' : '' ),
            'deposit_refunded' => $deposit_refunded,
        ] ];
    }

    public function ajax_save_arrival_field() {
        check_ajax_referer( 'fishotel_arrival_save', 'nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'Permission denied.' ] );
        }

        $fish_id    = intval( $_POST['fish_id'] ?? 0 );
        $field      = sanitize_text_field( $_POST['field'] ?? '' );
        $batch_name = sanitize_text_field( $_POST['batch_name'] ?? '' );

        $valid_fields = [ 'qty_received', 'qty_doa', 'tank', 'status' ];
        if ( ! in_array( $field, $valid_fields, true ) ) {
            wp_send_json_error( [ 'message' => 'Invalid field.' ] );
        }

        $post = get_post( $fish_id );
        if ( ! $post || $post->post_type !== 'fish_batch' ) {
            wp_send_json_error( [ 'message' => 'Invalid fish batch.' ] );
        }
        if ( get_post_meta( $fish_id, '_batch_name', true ) !== $batch_name ) {
            wp_send_json_error( [ 'message' => 'Batch mismatch.' ] );
        }

        if ( in_array( $field, [ 'qty_received', 'qty_doa' ], true ) ) {
            $value = intval( $_POST['value'] ?? 0 );
        } else {
            $value = sanitize_text_field( $_POST['value'] ?? '' );
        }

        update_post_meta( $fish_id, '_arrival_' . $field, $value );
        update_post_meta( $fish_id, '_arrival_updated_at', time() );

        wp_send_json_success( [ 'fish_id' => $fish_id, 'field' => $field, 'value' => $value ] );
    }

    /* ─────────────────────────────────────────────
     *  LAYER DESIGNER AJAX
     * ───────────────────────────────────────────── */

    public function ajax_save_layer_config() {
        check_ajax_referer( 'fishotel_layer_admin', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'Permission denied.' ] );
        }

        $scene_type = sanitize_key( $_POST['scene_type'] ?? '' );
        if ( ! $scene_type ) {
            wp_send_json_error( [ 'message' => 'Missing scene type.' ] );
        }

        $raw    = json_decode( wp_unslash( $_POST['layers'] ?? '[]' ), true );
        $layers = [];
        if ( is_array( $raw ) ) {
            foreach ( $raw as $L ) {
                $layers[] = [
                    'id'        => sanitize_key( $L['id'] ?? ( 'layer_' . wp_rand() ) ),
                    'asset'     => sanitize_file_name( $L['asset'] ?? '' ),
                    'label'     => sanitize_text_field( $L['label'] ?? '' ),
                    'x'         => strval( max( 0, min( 100, intval( $L['x'] ?? 0 ) ) ) ),
                    'y'         => strval( max( 0, min( 100, intval( $L['y'] ?? 0 ) ) ) ),
                    'width'     => strval( max( 1, min( 100, intval( $L['width'] ?? 100 ) ) ) ),
                    'blend'     => in_array( $L['blend'] ?? '', [ 'normal','screen','overlay','multiply','soft-light','hard-light','lighten','color-dodge' ], true ) ? $L['blend'] : 'normal',
                    'opacity'   => strval( max( 0, min( 1, floatval( $L['opacity'] ?? 1 ) ) ) ),
                    'animation' => in_array( $L['animation'] ?? '', [ 'none','drift-left-right','drift-up','sway','shimmer','pulse','float' ], true ) ? $L['animation'] : 'none',
                    'speed'     => strval( max( 1, min( 60, intval( $L['speed'] ?? 10 ) ) ) ),
                    'pause'     => strval( max( 0, min( 30, intval( $L['pause'] ?? 0 ) ) ) ),
                    'z'         => strval( max( 1, min( 20, intval( $L['z'] ?? 1 ) ) ) ),
                    'show_on'   => array_values( array_intersect( (array) ( $L['show_on'] ?? [] ), [ 'morning','afternoon','sunset','night','all' ] ) ),
                ];
            }
        }

        $all = get_option( 'fishotel_layer_configs', [] );
        $all[ $scene_type ] = $layers;
        update_option( 'fishotel_layer_configs', $all );

        wp_send_json_success( [ 'message' => 'Saved.' ] );
    }

    public function ajax_upload_layer_asset() {
        check_ajax_referer( 'fishotel_layer_admin', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'Permission denied.' ] );
        }

        if ( empty( $_FILES['layer_asset'] ) ) {
            wp_send_json_error( [ 'message' => 'No file uploaded.' ] );
        }

        $file = $_FILES['layer_asset'];
        if ( $file['error'] !== UPLOAD_ERR_OK ) {
            wp_send_json_error( [ 'message' => 'Upload error code ' . $file['error'] ] );
        }

        $ext = strtolower( pathinfo( $file['name'], PATHINFO_EXTENSION ) );
        if ( $ext !== 'png' ) {
            wp_send_json_error( [ 'message' => 'Only PNG files allowed.' ] );
        }

        $dest_dir = plugin_dir_path( FISHOTEL_PLUGIN_FILE ) . 'assists/scene-layers/';
        if ( ! is_dir( $dest_dir ) ) {
            wp_mkdir_p( $dest_dir );
        }

        $safe_name = sanitize_file_name( $file['name'] );
        $dest      = $dest_dir . $safe_name;

        if ( ! move_uploaded_file( $file['tmp_name'], $dest ) ) {
            wp_send_json_error( [ 'message' => 'Failed to write file.' ] );
        }

        wp_send_json_success( [ 'filename' => $safe_name ] );
    }

    public function ajax_delete_layer_asset() {
        check_ajax_referer( 'fishotel_layer_admin', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'Permission denied.' ] );
        }

        $filename = sanitize_file_name( $_POST['filename'] ?? '' );
        if ( ! $filename ) {
            wp_send_json_error( [ 'message' => 'Missing filename.' ] );
        }

        $path = plugin_dir_path( FISHOTEL_PLUGIN_FILE ) . 'assists/scene-layers/' . $filename;
        if ( ! file_exists( $path ) ) {
            wp_send_json_error( [ 'message' => 'File not found.' ] );
        }

        if ( ! unlink( $path ) ) {
            wp_send_json_error( [ 'message' => 'Failed to delete file.' ] );
        }

        wp_send_json_success( [ 'filename' => $filename ] );
    }

    public function ajax_get_layer_assets() {
        check_ajax_referer( 'fishotel_layer_admin', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'Permission denied.' ] );
        }

        $dir    = plugin_dir_path( FISHOTEL_PLUGIN_FILE ) . 'assists/scene-layers/';
        $assets = [];
        if ( is_dir( $dir ) ) {
            foreach ( glob( $dir . '*.png' ) as $f ) {
                $assets[] = basename( $f );
            }
            sort( $assets );
        }

        wp_send_json_success( [ 'assets' => $assets ] );
    }

    /* ─────────────────────────────────────────────
     *  SCENE TYPES AJAX
     * ───────────────────────────────────────────── */

    public function ajax_save_scene_types() {
        check_ajax_referer( 'fishotel_scene_types', 'nonce' );
        // Scene types are now derived from the Categories tab — this endpoint is deprecated.
        wp_send_json_error( [ 'message' => 'Scene types are now managed via the Categories tab.' ] );
    }

    /* ─────────────────────────────────────────────
     *  ASSET LIBRARY AJAX
     * ───────────────────────────────────────────── */

    private function asset_library_folders() {
        $base = plugin_dir_path( FISHOTEL_PLUGIN_FILE ) . 'assists/';
        return [
            'scene-layers'      => $base . 'scene-layers/',
            'scene-backgrounds' => $base . 'scene/',
            'stamps'            => $base . 'stamps/',
        ];
    }

    private function asset_library_folder_to_category() {
        return [
            'scene-layers'      => 'layer',
            'scene-backgrounds' => 'background',
            'stamps'            => 'stamp',
        ];
    }

    private function asset_library_get() {
        return get_option( 'fishotel_asset_library', [ 'assets' => [] ] );
    }

    private function asset_library_save( $library ) {
        update_option( 'fishotel_asset_library', $library );
    }

    /**
     * Scan all asset folders and register any files not already in the library.
     */
    public function ajax_scan_assets() {
        check_ajax_referer( 'fishotel_asset_library', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'Permission denied.' ] );
        }

        $library     = $this->asset_library_get();
        $existing    = array_column( $library['assets'], 'filename' );
        $existing_map = [];
        foreach ( $library['assets'] as $a ) {
            $existing_map[ $a['folder'] . '/' . $a['filename'] ] = true;
        }

        $folders  = $this->asset_library_folders();
        $cat_map  = $this->asset_library_folder_to_category();
        $added    = 0;

        foreach ( $folders as $folder_key => $dir_path ) {
            if ( ! is_dir( $dir_path ) ) {
                wp_mkdir_p( $dir_path );
                continue;
            }
            $files = glob( $dir_path . '*.{png,jpg,jpeg,gif,webp}', GLOB_BRACE );
            if ( ! $files ) continue;

            foreach ( $files as $file ) {
                $fname = basename( $file );
                $key   = $folder_key . '/' . $fname;
                if ( isset( $existing_map[ $key ] ) ) continue;

                $info = @getimagesize( $file );
                $library['assets'][] = [
                    'id'          => 'asset_' . wp_rand() . '_' . time(),
                    'filename'    => $fname,
                    'folder'      => $folder_key,
                    'label'       => pathinfo( $fname, PATHINFO_FILENAME ),
                    'category'    => $cat_map[ $folder_key ] ?? 'layer',
                    'scene_types' => [],
                    'time_bands'  => [],
                    'tags'        => [],
                    'uploaded'    => filemtime( $file ),
                    'width'       => $info ? $info[0] : 0,
                    'height'      => $info ? $info[1] : 0,
                    'filesize'    => filesize( $file ),
                ];
                $existing_map[ $key ] = true;
                $added++;
            }
        }

        $this->asset_library_save( $library );
        wp_send_json_success( [ 'added' => $added, 'total' => count( $library['assets'] ) ] );
    }

    /**
     * Return filtered asset list.
     */
    public function ajax_get_assets() {
        check_ajax_referer( 'fishotel_asset_library', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'Permission denied.' ] );
        }

        $library  = $this->asset_library_get();
        $assets   = $library['assets'];
        $category = sanitize_key( $_POST['category'] ?? '' );
        $scene    = sanitize_key( $_POST['scene_type'] ?? '' );
        $band     = sanitize_key( $_POST['time_band'] ?? '' );
        $search   = sanitize_text_field( $_POST['search'] ?? '' );

        if ( $category ) {
            $assets = array_filter( $assets, function( $a ) use ( $category ) {
                return $a['category'] === $category;
            });
        }
        if ( $scene ) {
            $assets = array_filter( $assets, function( $a ) use ( $scene ) {
                return empty( $a['scene_types'] ) || in_array( $scene, $a['scene_types'], true );
            });
        }
        if ( $band ) {
            $assets = array_filter( $assets, function( $a ) use ( $band ) {
                return empty( $a['time_bands'] ) || in_array( $band, $a['time_bands'], true );
            });
        }
        if ( $search ) {
            $search_lower = strtolower( $search );
            $assets = array_filter( $assets, function( $a ) use ( $search_lower ) {
                return strpos( strtolower( $a['filename'] ), $search_lower ) !== false
                    || strpos( strtolower( $a['label'] ), $search_lower ) !== false
                    || $this->asset_tags_match( $a, $search_lower );
            });
        }

        // Add URLs for thumbnails
        $folders = $this->asset_library_folders();
        $base_url = plugins_url( 'assists/', FISHOTEL_PLUGIN_FILE );
        $folder_url_map = [
            'scene-layers'      => $base_url . 'scene-layers/',
            'scene-backgrounds' => $base_url . 'scene/',
            'stamps'            => $base_url . 'stamps/',
        ];

        $result = [];
        foreach ( array_values( $assets ) as $a ) {
            $a['url'] = ( $folder_url_map[ $a['folder'] ] ?? '' ) . $a['filename'];
            $result[] = $a;
        }

        wp_send_json_success( [ 'assets' => $result ] );
    }

    private function asset_tags_match( $asset, $search ) {
        if ( ! empty( $asset['tags'] ) ) {
            foreach ( $asset['tags'] as $tag ) {
                if ( strpos( strtolower( $tag ), $search ) !== false ) return true;
            }
        }
        return false;
    }

    /**
     * Upload asset to correct folder and register in library.
     */
    public function ajax_upload_asset() {
        check_ajax_referer( 'fishotel_asset_library', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'Permission denied.' ] );
        }

        if ( empty( $_FILES['asset_file'] ) ) {
            wp_send_json_error( [ 'message' => 'No file uploaded.' ] );
        }

        $file = $_FILES['asset_file'];
        if ( $file['error'] !== UPLOAD_ERR_OK ) {
            wp_send_json_error( [ 'message' => 'Upload error code ' . $file['error'] ] );
        }

        $ext = strtolower( pathinfo( $file['name'], PATHINFO_EXTENSION ) );
        $allowed = [ 'png', 'jpg', 'jpeg', 'gif', 'webp' ];
        if ( ! in_array( $ext, $allowed, true ) ) {
            wp_send_json_error( [ 'message' => 'File type not allowed. Use: ' . implode( ', ', $allowed ) ] );
        }

        $folder = sanitize_key( $_POST['folder'] ?? 'scene-layers' );
        $folders = $this->asset_library_folders();
        if ( ! isset( $folders[ $folder ] ) ) {
            wp_send_json_error( [ 'message' => 'Invalid folder.' ] );
        }

        $dest_dir = $folders[ $folder ];
        if ( ! is_dir( $dest_dir ) ) {
            wp_mkdir_p( $dest_dir );
        }

        $safe_name = sanitize_file_name( $file['name'] );
        $dest      = $dest_dir . $safe_name;

        // Avoid overwrite — append number if exists
        $counter = 1;
        while ( file_exists( $dest ) ) {
            $name_part = pathinfo( $safe_name, PATHINFO_FILENAME );
            $safe_name = $name_part . '-' . $counter . '.' . $ext;
            $dest      = $dest_dir . $safe_name;
            $counter++;
        }

        if ( ! move_uploaded_file( $file['tmp_name'], $dest ) ) {
            wp_send_json_error( [ 'message' => 'Failed to write file.' ] );
        }

        $info        = @getimagesize( $dest );
        $cat_map     = $this->asset_library_folder_to_category();
        $label       = sanitize_text_field( $_POST['label'] ?? pathinfo( $safe_name, PATHINFO_FILENAME ) );
        $scene_types = array_map( 'sanitize_key', (array) ( $_POST['scene_types'] ?? [] ) );
        $time_bands  = array_map( 'sanitize_key', (array) ( $_POST['time_bands'] ?? [] ) );

        $asset = [
            'id'          => 'asset_' . wp_rand() . '_' . time(),
            'filename'    => $safe_name,
            'folder'      => $folder,
            'label'       => $label,
            'category'    => $cat_map[ $folder ] ?? 'layer',
            'scene_types' => $scene_types,
            'time_bands'  => $time_bands,
            'tags'        => array_map( 'sanitize_text_field', array_filter( explode( ',', $_POST['tags'] ?? '' ) ) ),
            'uploaded'    => time(),
            'width'       => $info ? $info[0] : 0,
            'height'      => $info ? $info[1] : 0,
            'filesize'    => filesize( $dest ),
        ];

        $library = $this->asset_library_get();
        $library['assets'][] = $asset;
        $this->asset_library_save( $library );

        $base_url = plugins_url( 'assists/', FISHOTEL_PLUGIN_FILE );
        $folder_url_map = [
            'scene-layers'      => $base_url . 'scene-layers/',
            'scene-backgrounds' => $base_url . 'scene/',
            'stamps'            => $base_url . 'stamps/',
        ];
        $asset['url'] = ( $folder_url_map[ $folder ] ?? '' ) . $safe_name;

        wp_send_json_success( [ 'asset' => $asset ] );
    }

    /**
     * Update asset metadata.
     */
    public function ajax_save_asset_meta() {
        check_ajax_referer( 'fishotel_asset_library', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'Permission denied.' ] );
        }

        $id = sanitize_text_field( $_POST['asset_id'] ?? '' );
        if ( ! $id ) {
            wp_send_json_error( [ 'message' => 'Missing asset ID.' ] );
        }

        $library = $this->asset_library_get();
        $found   = false;

        foreach ( $library['assets'] as &$asset ) {
            if ( $asset['id'] !== $id ) continue;
            $found = true;

            if ( isset( $_POST['label'] ) ) {
                $asset['label'] = sanitize_text_field( $_POST['label'] );
            }
            if ( isset( $_POST['category'] ) ) {
                $cat = sanitize_key( $_POST['category'] );
                if ( in_array( $cat, [ 'layer', 'background', 'stamp' ], true ) ) {
                    // Move file if category implies different folder
                    $new_folder = array_search( $cat, $this->asset_library_folder_to_category() );
                    if ( $new_folder && $new_folder !== $asset['folder'] ) {
                        $old_path = $this->asset_library_folders()[ $asset['folder'] ] . $asset['filename'];
                        $new_dir  = $this->asset_library_folders()[ $new_folder ];
                        if ( ! is_dir( $new_dir ) ) wp_mkdir_p( $new_dir );
                        $new_path = $new_dir . $asset['filename'];
                        if ( file_exists( $old_path ) && ! file_exists( $new_path ) ) {
                            rename( $old_path, $new_path );
                            $asset['folder'] = $new_folder;
                        }
                    }
                    $asset['category'] = $cat;
                }
            }
            if ( isset( $_POST['scene_types'] ) ) {
                $asset['scene_types'] = array_map( 'sanitize_key', (array) $_POST['scene_types'] );
            }
            if ( isset( $_POST['time_bands'] ) ) {
                $asset['time_bands'] = array_map( 'sanitize_key', (array) $_POST['time_bands'] );
            }
            if ( isset( $_POST['tags'] ) ) {
                $asset['tags'] = array_map( 'sanitize_text_field', array_filter( explode( ',', $_POST['tags'] ) ) );
            }
            break;
        }
        unset( $asset );

        if ( ! $found ) {
            wp_send_json_error( [ 'message' => 'Asset not found.' ] );
        }

        $this->asset_library_save( $library );
        wp_send_json_success( [ 'message' => 'Saved.' ] );
    }

    /**
     * Delete asset file and remove from library.
     */
    public function ajax_delete_asset() {
        check_ajax_referer( 'fishotel_asset_library', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'Permission denied.' ] );
        }

        $id = sanitize_text_field( $_POST['asset_id'] ?? '' );
        if ( ! $id ) {
            wp_send_json_error( [ 'message' => 'Missing asset ID.' ] );
        }

        $library = $this->asset_library_get();
        $folders = $this->asset_library_folders();

        // Check if asset is used in any layer config
        $references = [];
        $target     = null;
        foreach ( $library['assets'] as $a ) {
            if ( $a['id'] === $id ) { $target = $a; break; }
        }

        if ( ! $target ) {
            wp_send_json_error( [ 'message' => 'Asset not found.' ] );
        }

        $all_layers = get_option( 'fishotel_layer_configs', [] );
        foreach ( $all_layers as $scene => $layers ) {
            foreach ( $layers as $L ) {
                if ( ( $L['asset'] ?? '' ) === $target['filename'] ) {
                    $references[] = $scene;
                }
            }
        }

        $force = ! empty( $_POST['force'] );
        if ( ! empty( $references ) && ! $force ) {
            wp_send_json_error( [
                'message'    => 'Asset is used in layer config(s): ' . implode( ', ', array_unique( $references ) ) . '. Send force=1 to delete anyway.',
                'references' => array_unique( $references ),
                'confirm'    => true,
            ] );
        }

        // Delete file
        $file_path = ( $folders[ $target['folder'] ] ?? '' ) . $target['filename'];
        if ( file_exists( $file_path ) ) {
            unlink( $file_path );
        }

        // Remove from library
        $library['assets'] = array_values( array_filter( $library['assets'], function( $a ) use ( $id ) {
            return $a['id'] !== $id;
        }));
        $this->asset_library_save( $library );

        wp_send_json_success( [ 'message' => 'Deleted.' ] );
    }

    /**
     * Bulk update scene_types/time_bands for multiple assets.
     */
    public function ajax_bulk_update_assets() {
        check_ajax_referer( 'fishotel_asset_library', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'Permission denied.' ] );
        }

        $ids         = array_map( 'sanitize_text_field', (array) ( $_POST['asset_ids'] ?? [] ) );
        $action_type = sanitize_key( $_POST['bulk_action'] ?? '' );

        if ( empty( $ids ) ) {
            wp_send_json_error( [ 'message' => 'No assets selected.' ] );
        }

        $library = $this->asset_library_get();

        if ( $action_type === 'delete' ) {
            $folders = $this->asset_library_folders();
            foreach ( $library['assets'] as $a ) {
                if ( in_array( $a['id'], $ids, true ) ) {
                    $path = ( $folders[ $a['folder'] ] ?? '' ) . $a['filename'];
                    if ( file_exists( $path ) ) unlink( $path );
                }
            }
            $library['assets'] = array_values( array_filter( $library['assets'], function( $a ) use ( $ids ) {
                return ! in_array( $a['id'], $ids, true );
            }));
        } elseif ( $action_type === 'set_scene_types' ) {
            $scene_types = array_map( 'sanitize_key', (array) ( $_POST['scene_types'] ?? [] ) );
            foreach ( $library['assets'] as &$a ) {
                if ( in_array( $a['id'], $ids, true ) ) {
                    $a['scene_types'] = $scene_types;
                }
            }
            unset( $a );
        } elseif ( $action_type === 'set_time_bands' ) {
            $time_bands = array_map( 'sanitize_key', (array) ( $_POST['time_bands'] ?? [] ) );
            foreach ( $library['assets'] as &$a ) {
                if ( in_array( $a['id'], $ids, true ) ) {
                    $a['time_bands'] = $time_bands;
                }
            }
            unset( $a );
        } elseif ( $action_type === 'move_folder' ) {
            $new_folder = sanitize_key( $_POST['folder'] ?? '' );
            $folders    = $this->asset_library_folders();
            $cat_map    = $this->asset_library_folder_to_category();
            if ( ! isset( $folders[ $new_folder ] ) ) {
                wp_send_json_error( [ 'message' => 'Invalid folder.' ] );
            }
            $new_dir = $folders[ $new_folder ];
            if ( ! is_dir( $new_dir ) ) wp_mkdir_p( $new_dir );

            foreach ( $library['assets'] as &$a ) {
                if ( ! in_array( $a['id'], $ids, true ) ) continue;
                if ( $a['folder'] === $new_folder ) continue;
                $old_path = ( $folders[ $a['folder'] ] ?? '' ) . $a['filename'];
                $new_path = $new_dir . $a['filename'];
                if ( file_exists( $old_path ) && ! file_exists( $new_path ) ) {
                    rename( $old_path, $new_path );
                    $a['folder']   = $new_folder;
                    $a['category'] = $cat_map[ $new_folder ] ?? $a['category'];
                }
            }
            unset( $a );
        }

        $this->asset_library_save( $library );
        wp_send_json_success( [ 'message' => 'Bulk action completed.', 'total' => count( $library['assets'] ) ] );
    }

    /* ─────────────────────────────────────────────
     *  Verification AJAX — Accept & Pass (Stage 5)
     * ───────────────────────────────────────────── */

    private function verification_load_and_validate() {
        if ( ! wp_verify_nonce( $_POST['nonce'] ?? '', 'fishotel_verification_nonce' ) ) {
            wp_send_json_error( 'invalid_nonce' );
        }

        $fish_id    = intval( $_POST['fish_id'] ?? 0 );
        $batch_name = sanitize_text_field( $_POST['batch_name'] ?? '' );
        $user       = wp_get_current_user();

        if ( ! $user->ID ) wp_send_json_error( 'not_logged_in' );

        $batch_name = $this->find_saved_batch( $batch_name ); // the next customer's e-mail names the saved batch
        if ( null === $batch_name ) wp_send_json_error( 'no_queue' );

        $option_key = 'fishotel_verification_queue_' . sanitize_title( $batch_name );
        $queue      = get_option( $option_key, [] );

        if ( empty( $queue ) || empty( $queue['species'] ) ) wp_send_json_error( 'no_queue' );
        if ( ! isset( $queue['species'][ $fish_id ] ) )       wp_send_json_error( 'species_not_found' );

        $sp    = &$queue['species'][ $fish_id ];
        $index = null;
        foreach ( $sp['queue'] as $i => $entry ) {
            if ( intval( $entry['user_id'] ) === $user->ID ) {
                $index = $i;
                break;
            }
        }
        if ( $index === null ) wp_send_json_error( 'not_in_queue' );

        // Verify it is their turn: must be first pending, all before must be accepted/passed
        for ( $i = 0; $i < $index; $i++ ) {
            if ( ! in_array( $sp['queue'][ $i ]['status'], [ 'accepted', 'passed' ], true ) ) {
                wp_send_json_error( 'not_your_turn' );
            }
        }
        if ( $sp['queue'][ $index ]['status'] !== 'pending' ) {
            wp_send_json_error( 'not_your_turn' );
        }

        return [
            'queue'      => &$queue,
            'option_key' => $option_key,
            'fish_id'    => $fish_id,
            'batch_name' => $batch_name,
            'index'      => $index,
            'user_id'    => $user->ID,
        ];
    }

    public function ajax_verification_accept() {
        $ctx = $this->verification_load_and_validate();

        $fish_id = $ctx['fish_id'];
        $index   = $ctx['index'];
        $queue   = &$ctx['queue'];
        $sp      = &$queue['species'][ $fish_id ];

        $qty = intval( $_POST['qty'] ?? 0 );
        $qty = max( 1, min( $qty, $sp['queue'][ $index ]['requested_qty'], $sp['graduated_qty'] ) );

        $sp['queue'][ $index ]['status']       = 'accepted';
        $sp['queue'][ $index ]['accepted_qty']  = $qty;
        $sp['queue'][ $index ]['decision_at']   = time();

        // Stamp decision_deadline on the next pending entry
        $this->stamp_next_deadline( $sp['queue'], $index );

        update_option( $ctx['option_key'], $queue );

        $this->maybe_notify_next_in_queue( $ctx['batch_name'], $fish_id );

        wp_send_json_success( [ 'status' => 'accepted', 'qty' => $qty ] );
    }

    public function ajax_verification_pass() {
        $ctx = $this->verification_load_and_validate();

        $fish_id = $ctx['fish_id'];
        $index   = $ctx['index'];
        $queue   = &$ctx['queue'];
        $sp      = &$queue['species'][ $fish_id ];

        $sp['queue'][ $index ]['status']       = 'passed';
        $sp['queue'][ $index ]['accepted_qty']  = 0;
        $sp['queue'][ $index ]['decision_at']   = time();

        // Stamp decision_deadline on the next pending entry
        $this->stamp_next_deadline( $sp['queue'], $index );

        update_option( $ctx['option_key'], $queue );

        $this->maybe_notify_next_in_queue( $ctx['batch_name'], $fish_id );

        wp_send_json_success( [ 'status' => 'passed' ] );
    }

    public function ajax_dismiss_notification() {
        if ( ! wp_verify_nonce( $_POST['nonce'] ?? '', 'fishotel_notif_nonce' ) ) {
            wp_send_json_error( 'invalid_nonce' );
        }
        $post_id = intval( $_POST['post_id'] ?? 0 );
        $post    = get_post( $post_id );
        if ( ! $post || $post->post_type !== 'fishotel_notification' ) {
            wp_send_json_error( 'not_found' );
        }
        if ( intval( get_post_meta( $post_id, '_fh_notif_user_id', true ) ) !== get_current_user_id() ) {
            wp_send_json_error( 'not_yours' );
        }
        update_post_meta( $post_id, '_fh_notif_read', 1 );
        wp_send_json_success();
    }

    public function ajax_run_cron_now() {
        // Nonce: without it any page an admin visits could fire this via a cross-site GET/POST.
        check_ajax_referer( 'fishotel_run_cron_now', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'access_denied' );
        $this->run_verification_cron();
        wp_send_json_success( 'Cron ran' );
    }

    private function maybe_notify_next_in_queue( $batch_name, $fish_id ) {
        $option_key = 'fishotel_verification_queue_' . sanitize_title( $batch_name );
        $queue      = get_option( $option_key, [] );

        if ( empty( $queue['species'][ $fish_id ]['queue'] ) ) return;

        $sp = &$queue['species'][ $fish_id ];

        // Find the first pending entry where all before it are resolved
        foreach ( $sp['queue'] as $i => &$entry ) {
            if ( $entry['status'] !== 'pending' ) continue;

            $all_before_resolved = true;
            for ( $j = 0; $j < $i; $j++ ) {
                if ( ! in_array( $sp['queue'][ $j ]['status'], [ 'accepted', 'passed' ], true ) ) {
                    $all_before_resolved = false;
                    break;
                }
            }

            if ( $all_before_resolved && empty( $entry['notified_at'] ) ) {
                $entry['notified_at'] = time();
                update_option( $option_key, $queue );
            }

            // Check if the newly eligible user should be notified (all their species resolvable)
            if ( $all_before_resolved ) {
                $this->check_and_notify_user( $batch_name, intval( $entry['user_id'] ), $queue );
            }
            break;
        }
        unset( $entry );
    }

    private function stamp_next_deadline( &$queue_entries, $current_index ) {
        $response_hours = intval( get_option( 'fishotel_verification_response_hours', 24 ) );
        $deadline       = time() + ( $response_hours * 3600 );

        // Find the next pending entry after the current one
        for ( $i = $current_index + 1; $i < count( $queue_entries ); $i++ ) {
            if ( $queue_entries[ $i ]['status'] === 'pending' ) {
                $queue_entries[ $i ]['decision_deadline'] = $deadline;
                break;
            }
        }
    }

    /* ─────────────────────────────────────────────
     *  Last Call: Save Wishlist (Stage 6)
     * ───────────────────────────────────────────── */

    public function ajax_save_lastcall_wishlist() {
        if ( ! wp_verify_nonce( $_POST['nonce'] ?? '', 'fishotel_lastcall_nonce' ) ) {
            wp_send_json_error( [ 'message' => 'Security check failed.' ] );
        }

        $uid = get_current_user_id();
        if ( ! $uid ) {
            wp_send_json_error( [ 'message' => 'Not logged in.' ] );
        }

        $batch_name = sanitize_text_field( $_POST['batch_name'] ?? '' );
        if ( ! $batch_name ) {
            wp_send_json_error( [ 'message' => 'No batch specified.' ] );
        }

        // Same rules as render_last_call_page(): a saved batch in the Draft Pool stage, before its
        // deadline and before the draft has run (10.42.1).
        $batch_name = $this->find_saved_batch( $batch_name );
        if ( null === $batch_name || 'draft' !== $this->saved_batch_stage( $batch_name ) ) {
            wp_send_json_error( [ 'message' => 'This batch is not taking wishlists.' ] );
        }
        $slug     = sanitize_title( $batch_name );
        $deadline = intval( get_option( 'fishotel_lastcall_deadline_' . $slug, 0 ) );
        if ( $deadline <= time() || ! empty( get_option( 'fishotel_lastcall_results_' . $slug, [] ) ) ) {
            wp_send_json_error( [ 'message' => 'The wishlist window has closed.' ] );
        }

        $raw = json_decode( wp_unslash( $_POST['wishlist'] ?? '[]' ), true );
        if ( ! is_array( $raw ) ) {
            wp_send_json_error( [ 'message' => 'Invalid wishlist data.' ] );
        }

        // The page offers each fish of the pool once, so a list holds pool fish only, each one
        // time, and is never longer than the pool.
        $in_pool = [];
        foreach ( (array) get_option( 'fishotel_lastcall_pool_' . $slug, [] ) as $item ) {
            $in_pool[ intval( $item['fish_id'] ?? 0 ) ] = true;
        }
        unset( $in_pool[0] );

        $wishlist = [];
        foreach ( $raw as $entry ) {
            $fish_id = is_array( $entry ) ? intval( $entry['fish_id'] ?? 0 ) : 0;
            if ( ! isset( $in_pool[ $fish_id ] ) || isset( $wishlist[ $fish_id ] ) ) continue;
            $parent_id            = intval( $entry['is_alternative_to'] ?? 0 );
            $wishlist[ $fish_id ] = [
                'fish_id'           => $fish_id,
                'rank'              => intval( $entry['rank'] ?? 0 ),
                'is_alternative_to' => isset( $in_pool[ $parent_id ] ) ? $parent_id : null,
            ];
            if ( count( $wishlist ) >= count( $in_pool ) ) break;
        }

        // Read only for this batch's page and draft, so not loaded with every page of the shop.
        update_option( 'fishotel_lastcall_wishlist_' . $slug . '_' . $uid, array_values( $wishlist ), false );
        wp_send_json_success( [ 'message' => 'Wishlist saved.' ] );
    }

    /* ─────────────────────────────────────────────
     *  Last Call: Run Draft (admin-only)
     * ───────────────────────────────────────────── */

    public function ajax_run_lastcall_draft() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'Permission denied.' ] );
        }
        if ( ! wp_verify_nonce( $_POST['nonce'] ?? '', 'fishotel_lastcall_draft_nonce' ) ) {
            wp_send_json_error( [ 'message' => 'Security check failed.' ] );
        }

        $batch_name = sanitize_text_field( $_POST['batch_name'] ?? '' );
        if ( ! $batch_name ) {
            wp_send_json_error( [ 'message' => 'No batch specified.' ] );
        }

        $slug    = sanitize_title( $batch_name );
        $results = get_option( 'fishotel_lastcall_results_' . $slug, [] );
        if ( ! empty( $results ) ) {
            wp_send_json_error( [ 'message' => 'Draft has already been run.' ] );
        }

        $results = $this->run_last_call_draft( $batch_name );

        // Enrich picks with display names
        foreach ( $results['picks'] as &$pick ) {
            $user = get_user_by( 'id', $pick['user_id'] );
            $pick['display_name'] = $user ? $user->display_name : 'User #' . $pick['user_id'];
        }
        unset( $pick );

        wp_send_json_success( $results );
    }

    /* ─────────────────────────────────────────────
     *  Last Call: Get Results (public — spectators too)
     * ───────────────────────────────────────────── */

    public function ajax_get_lastcall_results() {
        if ( ! wp_verify_nonce( $_POST['nonce'] ?? '', 'fishotel_lastcall_nonce' ) ) {
            wp_send_json_error( [ 'message' => 'Security check failed.' ] );
        }

        $batch_name = sanitize_text_field( $_POST['batch_name'] ?? '' );
        if ( ! $batch_name ) {
            wp_send_json_error( [ 'message' => 'No batch specified.' ] );
        }

        $slug    = sanitize_title( $batch_name );
        $results = get_option( 'fishotel_lastcall_results_' . $slug, [] );
        if ( empty( $results['picks'] ) ) {
            wp_send_json_success( [ 'picks' => [] ] );
        }

        // Enrich with HF usernames
        foreach ( $results['picks'] as &$pick ) {
            $uid      = intval( $pick['user_id'] );
            $hf_name  = get_user_meta( $uid, '_fishotel_humble_username', true );
            if ( ! $hf_name ) {
                $user    = get_user_by( 'id', $uid );
                $hf_name = $user ? $user->display_name : 'Guest #' . $uid;
            }
            $pick['hf_username'] = $hf_name;
        }
        unset( $pick );

        wp_send_json_success( $results );
    }

    /* ─────────────────────────────────────────────
     *  Last Call: Get Single Draft Pick (for reveal animation)
     * ───────────────────────────────────────────── */

    public function ajax_get_lastcall_pick() {
        // Allow both admins and logged-in users (for customer-side reveal)
        if ( ! is_user_logged_in() ) {
            wp_send_json_error( [ 'message' => 'Not logged in.' ] );
        }
        $nonce_valid = wp_verify_nonce( $_POST['nonce'] ?? '', 'fishotel_lastcall_draft_nonce' )
                    || wp_verify_nonce( $_POST['nonce'] ?? '', 'fishotel_lastcall_nonce' );
        if ( ! $nonce_valid ) {
            wp_send_json_error( [ 'message' => 'Security check failed.' ] );
        }

        $batch_name = sanitize_text_field( $_POST['batch_name'] ?? '' );
        $pick_index = intval( $_POST['pick_index'] ?? -1 );
        $slug       = sanitize_title( $batch_name );
        $results    = get_option( 'fishotel_lastcall_results_' . $slug, [] );

        if ( empty( $results['picks'] ) || $pick_index < 0 || $pick_index >= count( $results['picks'] ) ) {
            wp_send_json_error( [ 'message' => 'Invalid pick index.' ] );
        }

        $pick = $results['picks'][ $pick_index ];
        $user = get_user_by( 'id', $pick['user_id'] );

        // Build wheel fish array (24 segments)
        $pool       = get_option( 'fishotel_lastcall_pool_' . $slug, [] );
        $pool_names = array_column( $pool, 'name' );

        if ( count( $pool_names ) >= 24 ) {
            $wheel_fish = array_slice( $pool_names, 0, 24 );
        } else {
            $filler_count = max( 0, 24 - count( $pool_names ) );
            $fillers      = get_posts( [
                'post_type'      => 'fish_master',
                'posts_per_page' => $filler_count * 2,
                'orderby'        => 'rand',
                'fields'         => 'ids',
            ] );
            $filler_names = [];
            foreach ( $fillers as $fid ) {
                $name = get_the_title( $fid );
                if ( ! in_array( $name, $pool_names, true ) && ! in_array( $name, $filler_names, true ) ) {
                    $filler_names[] = $name;
                }
                if ( count( $filler_names ) >= $filler_count ) break;
            }
            $wheel_fish = array_merge( $pool_names, $filler_names );
            // Pad if still short
            while ( count( $wheel_fish ) < 24 ) {
                $wheel_fish[] = $wheel_fish[ count( $wheel_fish ) % max( 1, count( $pool_names ) ) ];
            }
        }

        // Seeded shuffle so same pick always shows same wheel layout
        $pick_seed = abs( crc32( $batch_name . $pick_index ) );
        mt_srand( $pick_seed );
        shuffle( $wheel_fish );
        mt_srand();

        // Ensure winning fish is in the wheel at a random position
        $winning_name = $pick['fish_name'];
        $winning_key  = array_search( $winning_name, $wheel_fish );
        if ( $winning_key === false ) {
            $winning_key = $pick_seed % 24;
            $wheel_fish[ $winning_key ] = $winning_name;
        }

        wp_send_json_success( [
            'round'         => intval( $pick['round'] ),
            'pick_number'   => $pick_index + 1,
            'customer_name' => $user ? $user->display_name : 'User #' . $pick['user_id'],
            'fish_name'     => $winning_name,
            'qty'           => intval( $pick['qty'] ),
            'is_last'       => $pick_index >= count( $results['picks'] ) - 1,
            'wheel_segment' => $winning_key + 1,
            'wheel_fish'    => array_values( $wheel_fish ),
        ] );
    }

    /* ─────────────────────────────────────────────
     *  Last Call: Mark Reveal Seen
     * ───────────────────────────────────────────── */

    public function ajax_mark_lastcall_seen() {
        if ( ! wp_verify_nonce( $_POST['nonce'] ?? '', 'fishotel_lastcall_nonce' ) ) {
            wp_send_json_error( [ 'message' => 'Security check failed.' ] );
        }

        $uid = get_current_user_id();
        if ( ! $uid ) {
            wp_send_json_error( [ 'message' => 'Not logged in.' ] );
        }

        $batch_name = $this->find_saved_batch( sanitize_text_field( $_POST['batch_name'] ?? '' ) );
        if ( null === $batch_name ) {
            wp_send_json_error( [ 'message' => 'No batch specified.' ] );
        }
        $slug = sanitize_title( $batch_name );

        update_user_meta( $uid, 'fishotel_lastcall_seen_reveal_' . $slug, 1 );
        wp_send_json_success();
    }

    /* ─────────────────────────────────────────────
     *  Stage 7: Generate Invoices
     * ───────────────────────────────────────────── */

    public function ajax_generate_invoices() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'Permission denied.' ] );
        }
        if ( ! wp_verify_nonce( $_POST['nonce'] ?? '', 'fishotel_generate_invoices_nonce' ) ) {
            wp_send_json_error( [ 'message' => 'Security check failed.' ] );
        }

        $batch_name = sanitize_text_field( $_POST['batch_name'] ?? '' );
        if ( ! $batch_name ) {
            wp_send_json_error( [ 'message' => 'No batch specified.' ] );
        }

        $slug     = sanitize_title( $batch_name );
        $statuses = get_option( 'fishotel_batch_statuses', [] );
        if ( ! in_array( $statuses[ $batch_name ] ?? '', [ 'draft', 'casino' ], true ) ) {
            wp_send_json_error( [ 'message' => 'Batch must be in draft or casino stage.' ] );
        }

        $queue_data = get_option( 'fishotel_verification_queue_' . $slug, [] );
        $lc_results = get_option( 'fishotel_lastcall_results_' . $slug, [] );

        if ( empty( $lc_results['picks'] ) && empty( $queue_data['species'] ) ) {
            wp_send_json_error( [ 'message' => 'No draft results or verification data found.' ] );
        }

        // ── Pre-flight: refuse to run twice for the same batch ──────────────
        // Backward stage moves are allowed (and documented), so this handler can be reached again
        // after a run. A second run would create a duplicate pending order per customer and credit
        // zero-fish customers again. Refuse and name the existing orders; whether to skip, update
        // or void them instead is a policy decision and is deliberately not implemented here.
        //
        // Store-agnostic lookup (FisHotel_Order_Meta::query): on the post-based (CPT) order store
        // WooCommerce silently DROPS a caller-supplied 'meta_query', so a plain query would return
        // every order on the site and this guard would block every run; on HPOS 'meta_query' is
        // honoured. The helper sends the clauses the right way for the active store and re-checks
        // every returned order through get_meta() (case-insensitive, like the MySQL '=' it asks
        // for), so the guard can never fire on an unrelated order whatever the backend does.
        $existing_ids = FisHotel_Order_Meta::query(
            [
                'limit'  => -1,
                'return' => 'ids',
                'status' => array_keys( wc_get_order_statuses() ), // every non-trashed status
            ],
            [
                [ 'key' => '_fishotel_batch',      'value' => $batch_name,     'compare' => '=' ],
                [ 'key' => '_fishotel_order_type', 'value' => 'batch_invoice', 'compare' => '=' ],
            ]
        );
        if ( ! empty( $existing_ids ) ) {
            $existing_ids = array_map( 'intval', (array) $existing_ids );
            sort( $existing_ids );
            wp_send_json_error( [
                'message'            => 'Invoices already exist for this batch (order #' . implode( ', #', $existing_ids ) . '). Not re-run, to avoid duplicate orders and double wallet credits.',
                'existing_order_ids' => $existing_ids,
            ] );
        }

        // ── Build customer → fish list ──────────────────────────────────────
        // customer_fish[ user_id ] = [ { fish_id, fish_name, qty, source } ]

        $customer_fish = [];

        // Stage 5: accepted fish from verification queue
        if ( ! empty( $queue_data['species'] ) ) {
            foreach ( $queue_data['species'] as $fish_id => $sp ) {
                foreach ( ( $sp['queue'] ?? [] ) as $entry ) {
                    if ( ( $entry['status'] ?? '' ) !== 'accepted' ) continue;
                    $uid = intval( $entry['user_id'] ?? 0 );
                    $qty = intval( $entry['accepted_qty'] ?? 0 );
                    if ( ! $uid || $qty < 1 ) continue;

                    if ( ! isset( $customer_fish[ $uid ] ) ) $customer_fish[ $uid ] = [];

                    // Check if this fish_id already added from stage 5
                    $found = false;
                    foreach ( $customer_fish[ $uid ] as &$existing ) {
                        if ( $existing['fish_id'] === intval( $fish_id ) ) {
                            $existing['qty'] += $qty;
                            $found = true;
                            break;
                        }
                    }
                    unset( $existing );

                    if ( ! $found ) {
                        $post = get_post( intval( $fish_id ) );
                        $customer_fish[ $uid ][] = [
                            'fish_id'   => intval( $fish_id ),
                            'fish_name' => $post ? $post->post_title : 'Fish #' . $fish_id,
                            'qty'       => $qty,
                            'source'    => 'verification',
                        ];
                    }
                }
            }
        }

        // Stage 6: last call draft picks
        foreach ( ( $lc_results['picks'] ?? [] ) as $pick ) {
            $uid     = intval( $pick['user_id'] ?? 0 );
            $fish_id = intval( $pick['fish_id'] ?? 0 );
            $qty     = intval( $pick['qty'] ?? 0 );
            if ( ! $uid || $qty < 1 ) continue;

            if ( ! isset( $customer_fish[ $uid ] ) ) $customer_fish[ $uid ] = [];

            $found = false;
            foreach ( $customer_fish[ $uid ] as &$existing ) {
                if ( $existing['fish_id'] === $fish_id ) {
                    $existing['qty'] += $qty;
                    $found = true;
                    break;
                }
            }
            unset( $existing );

            if ( ! $found ) {
                $customer_fish[ $uid ][] = [
                    'fish_id'   => $fish_id,
                    'fish_name' => sanitize_text_field( $pick['fish_name'] ?? 'Fish #' . $fish_id ),
                    'qty'       => $qty,
                    'source'    => 'lastcall',
                ];
            }
        }

        // ── Process each customer ───────────────────────────────────────────
        $orders_created     = 0;
        $refunds_issued     = 0;
        $missing_prices     = [];   // global list for the summary message
        $flagged_orders     = [];   // orders with missing prices → admin alert
        $wallet_busy        = [];   // customers whose wallet could not be read

        foreach ( $customer_fish as $uid => $fish_list ) {
            $total_fish = array_sum( array_column( $fish_list, 'qty' ) );

            // Zero fish → refund deposit
            if ( $total_fish < 1 ) {
                $returned = $this->with_customer_lock( $uid, function () use ( $uid ) {
                    $this->update_user_deposit_balance( $uid, 25.00 );
                    return true;
                }, 20 );
                if ( $returned ) {
                    $refunds_issued++;
                } else {
                    $wallet_busy[] = $this->customer_label( $uid );
                }
                continue;
            }

            // ── Build WooCommerce order ──────────────────────────────────────
            $order = wc_create_order( [ 'customer_id' => $uid, 'status' => 'pending' ] );
            if ( is_wp_error( $order ) ) continue;

            $subtotal             = 0.00;
            $order_missing_labels = [];   // missing-price items for THIS order

            foreach ( $fish_list as $item ) {
                $fish_post  = get_post( $item['fish_id'] );
                $label      = $fish_post ? $fish_post->post_title : $item['fish_name'];
                $master_id  = (int) get_post_meta( $item['fish_id'], '_master_id', true );
                // fish_master prices live in '_selling_price' (meta box, CSV import, WC sync all write
                // that key); '_price' is only ever written on WC product posts, so reading it here
                // priced every invoice line at $0 and held every order. Missing-price hold below stays.
                $unit_price = $master_id ? (float) get_post_meta( $master_id, '_selling_price', true ) : 0.0;

                if ( $unit_price <= 0 ) {
                    $order_missing_labels[] = $label;
                    $missing_prices[]       = $label;
                }

                $line_total = $unit_price * $item['qty'];
                $subtotal  += $line_total;

                // Add as custom line item (no WC product required)
                $line_item = new WC_Order_Item_Product();
                $line_item->set_name( $label );
                $line_item->set_quantity( $item['qty'] );
                $line_item->set_subtotal( $line_total );
                $line_item->set_total( $line_total );
                $line_item->add_meta_data( '_fishotel_fish_id', $item['fish_id'] );
                $order->add_item( $line_item );
            }

            // Shipping
            $shipping_cost = $subtotal < 400 ? 45.00 : 9.00;
            $shipping_item = new WC_Order_Item_Shipping();
            $shipping_item->set_name( 'Shipping' );
            $shipping_item->set_total( $shipping_cost );
            $order->add_item( $shipping_item );

            $order_total = $subtotal + $shipping_cost;

            // Wallet credit as negative fee
            // What is taken from the wallet is what the balance holds at that moment.
            $wallet_credit = $this->with_customer_lock( $uid, function () use ( $uid, $order_total ) {
                $credit = min( $this->get_user_deposit_balance( $uid ), $order_total );
                if ( $credit > 0 ) {
                    $this->update_user_deposit_balance( $uid, -$credit );
                }
                return $credit;
            }, 20 );
            if ( $wallet_credit > 0 ) {
                $fee = new WC_Order_Item_Fee();
                $fee->set_name( 'Deposit Credit' );
                $fee->set_total( -$wallet_credit );
                $order->add_item( $fee );
                $order_total -= $wallet_credit;
            }

            // Order meta
            $order->update_meta_data( '_fishotel_batch',      $batch_name );
            $order->update_meta_data( '_fishotel_order_type', 'batch_invoice' );
            $order->update_meta_data( '_fishotel_fish_data',  wp_json_encode( $fish_list ) );
            $order->update_meta_data( '_fishotel_shop_items', wp_json_encode( [] ) );

            $order->set_total( max( 0, $order_total ) );
            $order->calculate_taxes();

            if ( ! empty( $order_missing_labels ) ) {
                // Missing prices: hold the order so it can't be paid until prices are fixed.
                // Never mark these processing — the totals are wrong.
                $order->set_status( 'on-hold' );
                $note = 'FISHOTEL ALERT: Order held — missing prices for: ' . implode( ', ', $order_missing_labels ) . '. Update product prices and recalculate, then take the order off hold.';
                $order->add_order_note( $note, false, false );
                $flagged_orders[] = [
                    'order_id'   => $order->get_id(),
                    'customer'   => $this->customer_label( $uid ),
                    'missing'    => $order_missing_labels,
                ];
            } elseif ( null === $wallet_credit ) {
                $order->set_status( 'on-hold' );
            } elseif ( $order_total <= 0 ) {
                // Fully covered by deposit with correct prices: move to processing.
                // WooCommerce blocks payment on $0 orders; complete happens at ship time.
                $order->set_status( 'processing' );
                $order->add_order_note( 'Order fully covered by deposit credit. Moved to processing — mark complete at ship time.', false, false );
            }

            if ( null === $wallet_credit ) {
                // The wallet was not read, so nothing was taken: held, never sent out without its credit.
                $order->add_order_note( 'FISHOTEL ALERT: Order held — the customer\'s wallet was in use, so no Deposit Credit was applied. Apply the wallet balance by hand, then take the order off hold.', false, false );
                $wallet_busy[] = $this->customer_label( $uid );
            }

            $order->save();

            $orders_created++;
        }

        // ── Admin email alert for held/flagged orders ────────────────────────
        if ( ! empty( $flagged_orders ) ) {
            $admin_email = get_option( 'admin_email' );
            $subject     = '[FisHotel] ' . count( $flagged_orders ) . ' invoice(s) held — missing fish prices (' . $batch_name . ')';
            $body        = "The following orders were placed on-hold during invoice generation for batch \"{$batch_name}\" because one or more fish prices are missing or $0.\n\n";
            foreach ( $flagged_orders as $f ) {
                $body .= "• Order #{$f['order_id']} — {$f['customer']}\n";
                $body .= "  Missing prices: " . implode( ', ', $f['missing'] ) . "\n\n";
            }
            $body .= "Fix the product prices in WooCommerce, then correct these orders by hand and take them off hold.\n";
            wp_mail( $admin_email, $subject, $body );
        }

        // ── Advance batch to invoicing ───────────────────────────────────────
        $statuses[ $batch_name ] = 'invoicing';
        update_option( 'fishotel_batch_statuses', $statuses );

        $msg = $orders_created . ' orders created, ' . $refunds_issued . ' customer(s) refunded $25 deposit.';
        if ( ! empty( $missing_prices ) ) {
            $msg .= ' Warning: missing prices for: ' . implode( ', ', array_unique( $missing_prices ) ) . '.';
        }
        if ( ! empty( $wallet_busy ) ) {
            $msg .= ' Warning: the wallet was in use and was not changed for: ' . implode( ', ', $wallet_busy ) . '. Apply it by hand.';
        }

        wp_send_json_success( [
            'message'        => $msg,
            'orders_created' => $orders_created,
            'refunds_issued' => $refunds_issued,
            'missing_prices' => array_unique( $missing_prices ),
        ] );
    }

    private function customer_label( $user_id ) {
        $user = get_userdata( $user_id );
        return $user ? $user->display_name . ' (' . $user->user_email . ')' : 'User #' . $user_id;
    }

    /* ─────────────────────────────────────────────
     *  Stage 7: Unpaid Invoices List
     * ───────────────────────────────────────────── */

    public function ajax_get_unpaid_invoices() {
        if ( ! current_user_can( 'manage_options' ) || ! wp_verify_nonce( $_POST['nonce'] ?? '', 'fishotel_unpaid_invoices' ) ) {
            wp_send_json_error( [ 'message' => 'Unauthorized.' ] );
        }

        $batch_name = sanitize_text_field( $_POST['batch_name'] ?? '' );
        if ( ! $batch_name ) {
            wp_send_json_error( [ 'message' => 'No batch specified.' ] );
        }

        // Store-agnostic (HPOS honours meta_query, the CPT store drops it — see FisHotel_Order_Meta::query).
        $orders = FisHotel_Order_Meta::query(
            [ 'limit' => -1, 'status' => [ 'pending', 'on-hold' ] ],
            [
                [ 'key' => '_fishotel_batch',      'value' => $batch_name,     'compare' => '=' ],
                [ 'key' => '_fishotel_order_type', 'value' => 'batch_invoice', 'compare' => '=' ],
            ]
        );

        $invoices    = [];
        $forum_lines = [];

        foreach ( $orders as $order ) {
            $user_id     = $order->get_customer_id();
            $user        = get_userdata( $user_id );
            $hf_username = get_user_meta( $user_id, '_fishotel_humble_username', true );
            $display     = $user ? $user->display_name : 'User #' . $user_id;
            $hf_display  = $hf_username ? '@' . $hf_username : $display;
            $amount      = '$' . number_format( (float) $order->get_total(), 2 );
            $link        = $order->get_checkout_payment_url();

            $invoices[] = [
                'customer_name' => $display,
                'hf_username'   => $hf_username,
                'total'         => $order->get_total(),
                'payment_link'  => $link,
                'order_id'      => $order->get_id(),
            ];

            $forum_lines[] = $hf_display . ' - ' . $amount . ' - ' . $link;
        }

        $forum_text  = '**Unpaid Invoices for ' . $batch_name . "**\n\n";
        $forum_text .= implode( "\n", $forum_lines );
        if ( $forum_lines ) {
            $forum_text .= "\n\nPlease complete payment at your earliest convenience.";
        } else {
            $forum_text = 'No unpaid invoices for ' . $batch_name . '.';
        }

        wp_send_json_success( [
            'invoices'   => $invoices,
            'forum_text' => $forum_text,
        ] );
    }

    /* ─────────────────────────────────────────────
     *  Stage 7: Packing List
     * ───────────────────────────────────────────── */

    public function ajax_get_packing_list() {
        if ( ! current_user_can( 'manage_options' ) || ! wp_verify_nonce( $_POST['nonce'] ?? '', 'fishotel_packing_list' ) ) {
            wp_send_json_error( [ 'message' => 'Unauthorized.' ] );
        }

        $shipping_date = sanitize_text_field( $_POST['shipping_date'] ?? '' );
        if ( ! $shipping_date || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $shipping_date ) ) {
            wp_send_json_error( [ 'message' => 'Invalid date.' ] );
        }

        // Store-agnostic (HPOS honours meta_query, the CPT store drops it — see FisHotel_Order_Meta::query).
        $orders = FisHotel_Order_Meta::query(
            [ 'limit' => -1, 'status' => [ 'processing', 'completed' ] ],
            [ [ 'key' => '_fishotel_shipping_date', 'value' => $shipping_date, 'compare' => '=' ] ]
        );

        if ( empty( $orders ) ) {
            wp_send_json_error( [ 'message' => 'No paid orders found for this delivery date.' ] );
        }

        $date_obj    = new DateTime( $shipping_date );
        $display_date = $date_obj->format( 'l, F j, Y' );

        ob_start();
        ?>
        <div class="fh-packing-list">
            <div class="fh-packing-list-header">
                <h1>FisHotel Packing List</h1>
                <h2>Delivery Date: <?php echo esc_html( $display_date ); ?></h2>
                <p>Total Orders: <?php echo count( $orders ); ?></p>
            </div>

            <?php foreach ( $orders as $order ) :
                $user       = get_userdata( $order->get_customer_id() );
                $batch_name = $order->get_meta( '_fishotel_batch' );
                $shop_items = json_decode( $order->get_meta( '_fishotel_shop_items' ), true ) ?: [];
                $addr2      = $order->get_shipping_address_2();
            ?>
            <div class="fh-packing-list-order">
                <div class="fh-packing-order-header">
                    <h3>Order #<?php echo $order->get_order_number(); ?> &mdash; <?php echo esc_html( $user ? $user->display_name : 'Unknown' ); ?></h3>
                    <?php if ( $batch_name ) : ?><p><strong>Batch:</strong> <?php echo esc_html( $batch_name ); ?></p><?php endif; ?>
                    <p><strong>Email:</strong> <?php echo esc_html( $order->get_billing_email() ); ?></p>
                    <p><strong>Phone:</strong> <?php echo esc_html( $order->get_billing_phone() ); ?></p>
                </div>

                <div class="fh-packing-address">
                    <h4>Shipping Address</h4>
                    <p>
                        <?php echo esc_html( trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() ) ); ?><br>
                        <?php echo esc_html( $order->get_shipping_address_1() ); ?><br>
                        <?php if ( $addr2 ) : ?><?php echo esc_html( $addr2 ); ?><br><?php endif; ?>
                        <?php echo esc_html( $order->get_shipping_city() . ', ' . $order->get_shipping_state() . ' ' . $order->get_shipping_postcode() ); ?>
                    </p>
                </div>

                <div class="fh-packing-items">
                    <h4>Fish to Pack</h4>
                    <table class="fh-packing-table">
                        <thead><tr><th>Species</th><th>Qty</th><th style="width:60px;">Packed</th></tr></thead>
                        <tbody>
                        <?php foreach ( $order->get_items( 'line_item' ) as $item ) : ?>
                            <tr>
                                <td><?php echo esc_html( $item->get_name() ); ?></td>
                                <td><?php echo intval( $item->get_quantity() ); ?></td>
                                <td>&#9744;</td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <?php if ( ! empty( $shop_items ) ) : ?>
                <div class="fh-packing-shop-items">
                    <h4>Shop Items</h4>
                    <ul>
                        <?php foreach ( $shop_items as $si ) : ?>
                        <li><?php echo esc_html( $si['name'] ); ?> &times;<?php echo intval( $si['qty'] ); ?> (<?php echo esc_html( $si['source'] ?? '' ); ?>)</li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <?php endif; ?>

                <div class="fh-packing-notes">
                    <h4>Customer Notes</h4>
                    <p><?php echo $order->get_customer_note() ? esc_html( $order->get_customer_note() ) : '<em>None</em>'; ?></p>
                </div>

                <div class="fh-packing-signature">
                    <p>Packed by: ______________________ &nbsp;&nbsp; Date: ______________________</p>
                </div>
            </div>
            <div class="fh-packing-page-break"></div>
            <?php endforeach; ?>
        </div>
        <?php
        wp_send_json_success( [ 'html' => ob_get_clean() ] );
    }

    /* ─────────────────────────────────────────────
     *  Stage 7: Ship Day (pick list + weather overview)
     * ───────────────────────────────────────────── */

    /**
     * Thin wrapper: nonce + capability, then FisHotel_Ship_Day::render() does the work.
     * A build with orders is recorded (FisHotel_Ship_Day::record_built()) for the Today line.
     * POST: delivery_date (Y-m-d), include_slips (0|1).
     */
    public function ajax_get_ship_day() {
        if ( ! current_user_can( 'manage_options' ) || ! wp_verify_nonce( (string) ( $_POST['nonce'] ?? '' ), FisHotel_Ship_Day::NONCE_ACTION ) ) {
            wp_send_json_error( [ 'message' => 'Unauthorized.' ] );
        }
        if ( ! class_exists( 'FisHotel_Ship_Day' ) ) {
            wp_send_json_error( [ 'message' => 'Ship Day module not loaded.' ] );
        }

        $date  = FisHotel_US_Dates::field( sanitize_text_field( wp_unslash( (string) ( $_POST['delivery_date'] ?? '' ) ) ) ); // a year typed as "26" (0026) is 2026
        $slips = '1' === (string) ( $_POST['include_slips'] ?? '0' );

        $result = FisHotel_Ship_Day::render( $date, $slips );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( [ 'message' => $result->get_error_message() ] );
        }
        // "Built for <ship date> at <time>" — the Today line turns calm (a small option; no order is written).
        FisHotel_Ship_Day::record_built( $date, $result['orders'] ?? 0, $result['fish'] ?? 0 );
        wp_send_json_success( $result );
    }

    /**
     * "Print the day's paperwork" (10.35): the plan for one delivery date —
     * boxes in pick-list order, each order's invoice link (the invoice plugin's
     * own), the static PDFs, the product sheets and the two print pages. The
     * browser fetches the invoices and makes the two files. Reads only.
     * POST: delivery_date (Y-m-d). Capability and nonce as the Ship Day page.
     */
    public function ajax_ship_day_paperwork() {
        if ( ! current_user_can( FisHotel_Ship_Day::CAPABILITY ) || ! wp_verify_nonce( (string) ( $_POST['nonce'] ?? '' ), FisHotel_Ship_Day_Paperwork::PLAN_ACTION ) ) {
            wp_send_json_error( [ 'message' => 'Unauthorized.' ] );
        }
        $date = FisHotel_US_Dates::field( sanitize_text_field( wp_unslash( (string) ( $_POST['delivery_date'] ?? '' ) ) ) );
        $plan = FisHotel_Ship_Day_Paperwork::plan( $date );
        if ( is_wp_error( $plan ) ) {
            wp_send_json_error( [ 'message' => $plan->get_error_message() ] );
        }
        wp_send_json_success( $plan );
    }

    /**
     * Local pickups (10.39): the plan for one day's paid pickups (or one order:
     * "Print again"), the same shape as the day's paperwork. Reads only.
     * POST: day (Y-m-d), order_id (optional).
     */
    public function ajax_pickup_paperwork() {
        if ( ! current_user_can( FisHotel_Ship_Day::CAPABILITY ) || ! wp_verify_nonce( (string) ( $_POST['nonce'] ?? '' ), FisHotel_Ship_Day_Paperwork::PICKUP_ACTION ) ) {
            wp_send_json_error( [ 'message' => 'Unauthorized.' ] );
        }
        $day  = FisHotel_US_Dates::field( sanitize_text_field( wp_unslash( (string) ( $_POST['day'] ?? '' ) ) ) );
        $plan = FisHotel_Ship_Day_Paperwork::pickup_plan( $day, (int) ( $_POST['order_id'] ?? 0 ) );
        if ( is_wp_error( $plan ) ) {
            wp_send_json_error( [ 'message' => $plan->get_error_message() ] );
        }
        wp_send_json_success( $plan );
    }

    /**
     * Local pickups (10.39): the browser put these orders' invoices in a file —
     * the "printed" tick on their rows. POST: order_ids[].
     */
    public function ajax_pickup_paperwork_done() {
        if ( ! current_user_can( FisHotel_Ship_Day::CAPABILITY ) || ! wp_verify_nonce( (string) ( $_POST['nonce'] ?? '' ), FisHotel_Ship_Day_Paperwork::PICKUP_ACTION ) ) {
            wp_send_json_error( [ 'message' => 'Unauthorized.' ] );
        }
        $ids = isset( $_POST['order_ids'] ) ? array_map( 'intval', (array) wp_unslash( $_POST['order_ids'] ) ) : [];
        wp_send_json_success( [ 'marked' => FisHotel_Ship_Day_Paperwork::mark_pickups_printed( $ids ), 'at' => current_time( 'mysql' ) ] );
    }

}
