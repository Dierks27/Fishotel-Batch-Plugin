<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait FisHotel_WooCommerce {

    public function mark_deposit_paid_handler() {
        if ( ! current_user_can( 'manage_options' ) || ! wp_verify_nonce( $_GET['_wpnonce'] ?? '', 'mark_deposit_paid' ) ) wp_die( 'Security check failed.' );
        $user_id = intval( $_GET['user_id'] ?? 0 );
        $batch_raw = sanitize_text_field( urldecode( $_GET['batch'] ?? '' ) );
        if ( ! $user_id || empty( $batch_raw ) ) wp_die( 'Invalid params' );

        $this->mark_deposit_paid( $user_id, $batch_raw, 0, 0, true );

        wp_redirect( admin_url( 'admin.php?page=fishotel-batch-orders&updated=1' ) );
        exit;
    }

    public function mark_deposit_unpaid_handler() {
        if ( ! current_user_can( 'manage_options' ) || ! wp_verify_nonce( $_GET['_wpnonce'] ?? '', 'mark_deposit_unpaid' ) ) wp_die( 'Security check failed.' );
        $user_id = intval( $_GET['user_id'] ?? 0 );
        $batch_raw = sanitize_text_field( urldecode( $_GET['batch'] ?? '' ) );
        if ( ! $user_id || empty( $batch_raw ) ) wp_die( 'Invalid params' );

        $paid = $this->get_paid_deposits( $user_id );
        $key = sanitize_title( $batch_raw );
        if ( isset( $paid[$key] ) ) unset( $paid[$key] );
        update_user_meta( $user_id, '_fishotel_paid_deposits', $paid );

        wp_redirect( admin_url( 'admin.php?page=fishotel-batch-orders&updated=1' ) );
        exit;
    }

    public function fully_delete_deposit_handler() {
        if ( ! current_user_can( 'manage_options' ) || ! wp_verify_nonce( $_GET['_wpnonce'] ?? '', 'fully_delete_deposit' ) ) wp_die( 'Security check failed.' );
        $user_id = intval( $_GET['user_id'] ?? 0 );
        $batch_raw = sanitize_text_field( urldecode( $_GET['batch'] ?? '' ) );
        if ( ! $user_id || empty( $batch_raw ) ) wp_die( 'Invalid params' );

        $paid = $this->get_paid_deposits( $user_id );
        $key = sanitize_title( $batch_raw );
        if ( isset( $paid[$key] ) ) unset( $paid[$key] );
        update_user_meta( $user_id, '_fishotel_paid_deposits', $paid );

        $all_requests = get_posts([
            'post_type'   => 'fish_request',
            'meta_key'    => '_customer_id',
            'meta_value'  => $user_id,
            'meta_query'  => [
                ['key' => '_batch_name', 'value' => $batch_raw],
            ],
            'numberposts' => -1
        ]);
        foreach ( $all_requests as $r ) wp_delete_post( $r->ID, true );

        wp_redirect( admin_url( 'admin.php?page=fishotel-batch-orders&updated=1' ) );
        exit;
    }

    public function create_test_requests_handler() {
        if ( ! current_user_can( 'manage_options' ) || ! wp_verify_nonce( $_POST['_wpnonce'] ?? '', 'fishotel_create_test_requests' ) ) wp_die( 'Security check failed.' );

        $batch_statuses = get_option( 'fishotel_batch_statuses', [] );
        $transit_batch  = '';
        foreach ( $batch_statuses as $name => $stage ) {
            if ( $stage === 'orders_closed' ) { $transit_batch = $name; break; }
        }
        if ( ! $transit_batch ) {
            foreach ( $batch_statuses as $name => $stage ) {
                if ( in_array( $stage, [ 'arrived', 'orders_closed' ], true ) ) { $transit_batch = $name; break; }
            }
        }
        if ( ! $transit_batch ) {
            $transit_batch = get_option( 'fishotel_current_batch', '' );
        }
        if ( ! $transit_batch ) {
            wp_die( 'No active batch found. Create a batch first.' );
        }

        $batch_fish = get_posts( [ 'post_type' => 'fish_batch', 'meta_key' => '_batch_name', 'meta_value' => $transit_batch, 'numberposts' => -1 ] );
        if ( count( $batch_fish ) < 2 ) {
            wp_die( 'Need at least 2 batch fish in "' . esc_html( $transit_batch ) . '" to create test requests.' );
        }

        $fake_users = [
            [ 'name' => 'TestUser_Alpha',   'hf' => 'AlphaReef' ],
            [ 'name' => 'TestUser_Bravo',   'hf' => 'BravoTank' ],
            [ 'name' => 'TestUser_Charlie', 'hf' => 'CharlieMarine' ],
        ];
        $created = 0;

        for ( $i = 0; $i < 3; $i++ ) {
            shuffle( $batch_fish );
            $pick_count = min( rand( 2, 4 ), count( $batch_fish ) );
            $cart_items = [];
            $total = 0;

            for ( $j = 0; $j < $pick_count; $j++ ) {
                $bf    = $batch_fish[ $j ];
                $price = round( rand( 800, 4500 ) / 100, 2 );
                $qty   = rand( 1, 3 );
                $cart_items[] = [
                    'batch_id'     => $bf->ID,
                    'fish_name'    => preg_replace( '/\s+[\x{2013}\x{2014}-]\s+.+$/u', '', $bf->post_title ),
                    'qty'          => $qty,
                    'price'        => $price,
                    'requested_at' => current_time( 'mysql' ),
                ];
                $total += $price * $qty;
            }

            $request_id = wp_insert_post( [
                'post_type'   => 'fish_request',
                'post_title'  => $fake_users[ $i ]['name'] . ' — ' . $transit_batch,
                'post_status' => 'publish',
            ] );

            if ( $request_id ) {
                update_post_meta( $request_id, '_customer_id',    1 );
                update_post_meta( $request_id, '_customer_name',  $fake_users[ $i ]['name'] );
                update_post_meta( $request_id, '_hf_username',    $fake_users[ $i ]['hf'] );
                update_post_meta( $request_id, '_batch_name',     $transit_batch );
                update_post_meta( $request_id, '_cart_items',     wp_json_encode( $cart_items ) );
                update_post_meta( $request_id, '_total',          $total );
                update_post_meta( $request_id, '_status',         'provisional' );
                update_post_meta( $request_id, '_is_admin_order', 0 );
                $created++;
            }
        }

        wp_redirect( admin_url( 'admin.php?page=fishotel-batch-orders&updated=1&test_created=' . $created ) );
        exit;
    }

    public function force_deposit_purchasable( $purchasable, $product ) {
        if ( $product->get_id() === $this->get_deposit_product_id() ) return true;
        return $purchasable;
    }

    public function force_deposit_order_item_name( $name, $item, $order ) {
        if ( $item->get_product_id() === $this->get_deposit_product_id() ) return 'Wallet Refill';
        return $name;
    }

    public function record_last_login( $user_login, $user ) {
        update_user_meta( $user->ID, '_fishotel_last_login', current_time( 'mysql' ) );
    }

    public function add_hf_username_field() {
        $hf_username = get_user_meta( get_current_user_id(), '_fishotel_humble_username', true );
        ?>
        <p class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide">
            <label for="humblefish_username">Humble.Fish Username</label>
            <input type="text" class="woocommerce-Input woocommerce-Input--text input-text" name="humblefish_username" id="humblefish_username" value="<?php echo esc_attr( $hf_username ); ?>" />
            <span style="font-size:0.9em;color:#777;">(Leave blank if you are not a Humble.Fish member)</span>
        </p>
        <?php
    }

    public function save_hf_username_field( $user_id ) {
        if ( isset( $_POST['humblefish_username'] ) ) {
            $hf_username = sanitize_text_field( $_POST['humblefish_username'] );
            update_user_meta( $user_id, '_fishotel_humble_username', $hf_username );
        }
    }

    public function handle_deposit_add_to_cart() {
        // audit core-21: the wallet-refill link is built by wallet_deposit_shortcode()
        // (class-shortcodes.php). Stamp a nonce onto that link via the shortcode
        // output filter so the nonce contract lives next to the handler verifying it.
        add_filter( 'do_shortcode_tag', [ $this, 'deposit_link_add_nonce' ], 10, 2 );

        if ( ! isset( $_GET['add-to-cart'] ) || $_GET['add-to-cart'] !== 'deposit' || ! isset( $_GET['amount'] ) ) return;
        // core-21: outside the front end (wp-admin, REST, cron) WC()->cart is null and
        // the calls below would fatal; there is nothing to do there anyway.
        if ( ! function_exists( 'WC' ) || ! WC()->cart ) return;
        // core-21: this ran on ANY request carrying ?add-to-cart=deposit, so a crafted
        // link in an email/forum post emptied the victim's cart. Require the nonce the
        // deposit page put on its own link; never touch the cart without it.
        $nonce = sanitize_text_field( wp_unslash( $_GET['_fhnonce'] ?? '' ) );
        if ( ! wp_verify_nonce( $nonce, 'fishotel_deposit_add' ) ) {
            wc_add_notice( 'Your wallet refill link has expired. Please try again.', 'error' );
            wp_safe_redirect( home_url( '/wallet-deposit' ) );
            exit;
        }
        $amount = floatval( $_GET['amount'] );
        if ( $amount <= 0 ) {
            wc_add_notice( 'Please enter a valid amount.', 'error' );
            wp_redirect( home_url( '/wallet-deposit' ) );
            exit;
        }
        $product_id = $this->get_deposit_product_id();
        WC()->cart->empty_cart();
        WC()->session->__unset( 'fishotel_deposit_amount' );
        WC()->session->set( 'fishotel_deposit_amount', $amount );
        $cart_item_data = [ 'deposit_amount' => $amount, 'is_deposit' => true ];
        WC()->cart->add_to_cart( $product_id, 1, 0, [], $cart_item_data );
        wc_add_notice( 'Wallet Refill of $' . number_format( $amount, 2 ) . ' added to cart.', 'success' );
        wp_redirect( wc_get_checkout_url() );
        exit;
    }

    /**
     * audit core-21: inject the nonce into the [fishotel_wallet_deposit] redirect
     * URL. Matches the literal built in wallet_deposit_shortcode(); becomes a
     * no-op once that markup carries `_fhnonce` itself.
     */
    public function deposit_link_add_nonce( $output, $tag ) {
        if ( 'fishotel_wallet_deposit' !== $tag || ! is_string( $output ) ) return $output;
        return str_replace(
            '?add-to-cart=deposit&amount=',
            '?add-to-cart=deposit&_fhnonce=' . rawurlencode( wp_create_nonce( 'fishotel_deposit_add' ) ) . '&amount=',
            $output
        );
    }

    public function restore_deposit_cart_item( $cart_item, $values, $key ) {
        if ( isset( $values['is_deposit'] ) ) {
            $cart_item['is_deposit'] = true;
            $cart_item['deposit_amount'] = $values['deposit_amount'] ?? WC()->session->get( 'fishotel_deposit_amount' );
        }
        return $cart_item;
    }

    public function set_deposit_cart_price( $cart ) {
        if ( is_admin() && ! defined( 'DOING_AJAX' ) ) return;
        $session_amount = WC()->session->get( 'fishotel_deposit_amount' );
        foreach ( $cart->get_cart() as $cart_item ) {
            if ( isset( $cart_item['is_deposit'] ) && $cart_item['is_deposit'] === true ) {
                $amount = $cart_item['deposit_amount'] ?? $session_amount ?? 0;
                $cart_item['data']->set_price( $amount );
                $cart_item['data']->set_regular_price( $amount );
            }
        }
    }

    public function deposit_cart_item_name( $name, $cart_item, $cart_item_key ) {
        if ( isset( $cart_item['is_deposit'] ) && $cart_item['is_deposit'] === true ) return 'Wallet Refill';
        return $name;
    }

    public function deposit_cart_item_price( $price, $cart_item, $cart_item_key ) {
        if ( isset( $cart_item['is_deposit'] ) && $cart_item['is_deposit'] === true ) {
            $amount = $cart_item['deposit_amount'] ?? WC()->session->get( 'fishotel_deposit_amount' ) ?? 0;
            return wc_price( $amount );
        }
        return $price;
    }

    public function deposit_cart_item_subtotal( $subtotal, $cart_item, $cart_item_key ) {
        if ( isset( $cart_item['is_deposit'] ) && $cart_item['is_deposit'] === true ) {
            $amount = $cart_item['deposit_amount'] ?? WC()->session->get( 'fishotel_deposit_amount' ) ?? 0;
            return wc_price( $amount );
        }
        return $subtotal;
    }

    public function add_return_to_fish_button( $order_id = null ) {
        $has_deposit = false;
        if ( $order_id ) {
            $order = wc_get_order( $order_id );
            if ( $order ) {
                foreach ( $order->get_items() as $item ) {
                    if ( $item->get_product_id() === $this->get_deposit_product_id() || stripos( $item->get_name(), 'Wallet Refill' ) !== false ) {
                        $has_deposit = true;
                        break;
                    }
                }
            }
        } elseif ( WC()->cart && ! empty( WC()->cart->get_cart() ) ) {
            foreach ( WC()->cart->get_cart() as $cart_item ) {
                if ( isset( $cart_item['is_deposit'] ) ) {
                    $has_deposit = true;
                    break;
                }
            }
        }
        if ( $has_deposit ) {
            echo '<div style="text-align:center;margin:40px 0 60px 0;">
                <a href="' . home_url( '/live-fish-list/' ) . '" class="button button-primary" style="background:#e67e22;color:#000;font-weight:700;padding:18px 50px;font-size:20px;">← Return to Fish List</a>
            </div>';
        }
    }

    public function credit_wallet_on_payment( $order_id ) {
        // Order meta through the CRUD API (HPOS-safe): the marker must live in
        // whichever store is authoritative or a sync could credit the wallet twice.
        $order = FisHotel_Order_Meta::order( $order_id );
        if ( ! $order ) return;
        if ( $order->get_meta( '_fishotel_wallet_credited' ) ) return;
        $user_id = $order->get_user_id();
        if ( ! $user_id ) return;
        $amount = 0;
        $deposit_product_id = $this->get_deposit_product_id();
        foreach ( $order->get_items() as $item ) {
            if ( $item->get_product_id() === $deposit_product_id || stripos( $item->get_name(), 'Wallet Refill' ) !== false ) $amount += (float) $item->get_total();
        }
        if ( $amount > 0 ) {
            FisHotel_Order_Meta::update( $order, '_fishotel_wallet_credited', 1 );
            $this->update_user_deposit_balance( $user_id, $amount );
            $batch_name = $order->get_meta( '_deposit_batch_name' ) ?: 'Unknown Batch';
            $this->mark_deposit_paid( $user_id, $batch_name, $amount, $order_id, false );
            $history = get_user_meta( $user_id, '_fishotel_wallet_history', true );
            if ( ! is_array( $history ) ) $history = [];
            $history[] = [ 'date' => current_time( 'mysql' ), 'amount' => $amount, 'reason' => 'Wallet Refill via Order #' . $order_id, 'order_id' => $order_id, 'admin_id' => 0 ];
            update_user_meta( $user_id, '_fishotel_wallet_history', $history );
            update_user_meta( $user_id, '_fishotel_wallet_last_updated', current_time( 'mysql' ) );
        }
    }

    public function add_wallet_menu_item( $items ) { $items['wallet'] = 'My Wallet'; return $items; }

    public function wallet_endpoint_content() {
        $user_id = get_current_user_id();
        $balance = floatval( get_user_meta( $user_id, '_fishotel_deposit_balance', true ) );

        echo '<h2 style="font-family:Teko,sans-serif;text-transform:uppercase;letter-spacing:1px;color:#96885f;font-size:28px;font-weight:500;">My Wallet</h2>';
        echo '<div style="background:transparent;padding:20px 0;border:none;border-left:4px solid #96885f;padding-left:20px;margin-bottom:25px;box-shadow:none;border-radius:0;">';
        echo '<h3 style="margin:0 0 8px 0;color:#96885f;font-family:Teko,sans-serif;font-size:20px;text-transform:uppercase;letter-spacing:1px;font-weight:500;">Current Balance</h3>';
        echo '<p style="font-size:32px;font-weight:700;color:#fff;margin:0 0 16px 0;font-family:Montserrat,sans-serif;">$' . number_format( $balance, 2 ) . '</p>';
        echo '<p style="color:#999;font-size:14px;margin:0;font-family:Montserrat,sans-serif;">Your wallet balance is applied automatically toward batch deposits and final invoices.</p>';
        echo '</div>';
    }

    public function add_custom_orders_menu_item( $items ) { $items['my-requests'] = 'Custom Orders'; return $items; }

    public function custom_orders_endpoint_content() {
        $user_id = get_current_user_id();
        $hf_username = get_user_meta( $user_id, '_fishotel_humble_username', true );

        echo '<h2>Custom Orders</h2>';

        echo '<div style="background:transparent;padding:20px 0;border:none;border-left:4px solid #96885f;padding-left:20px;margin-bottom:25px;box-shadow:none;border-radius:0;">';
        echo '<h3 style="margin:0 0 12px 0;color:#96885f;font-family:Teko,sans-serif;font-size:22px;text-transform:uppercase;letter-spacing:1px;font-weight:500;">Humble.Fish Username</h3>';
        echo '<form id="hf-username-form-inline" style="display:flex;gap:12px;align-items:center;flex-wrap:wrap;">';
        echo '<input type="text" id="hf-username-input" value="' . esc_attr( $hf_username ) . '" placeholder="Humble.Fish Username" style="flex:1 1 200px;padding:10px 14px;background:#1a1a1a;border:2px solid #96885f;color:#fff;border-radius:4px;font-size:15px;font-family:Montserrat,sans-serif;">';
        echo '<button type="submit" class="button button-primary" style="padding:10px 24px;background:#96885f;color:#1a1a1a;font-weight:700;border:none;border-radius:4px;font-family:Montserrat,sans-serif;text-transform:uppercase;font-size:13px;letter-spacing:1px;cursor:pointer;">Save Username</button>';
        echo '<span id="hf-save-msg" style="margin-left:10px;color:#27ae60;font-weight:700;"></span>';
        echo '</form></div>';

        $requests = get_posts( [ 'post_type' => 'fish_request', 'meta_key' => '_customer_id', 'meta_value' => $user_id, 'numberposts' => -1, 'orderby' => 'date', 'order' => 'DESC' ] );

        if ( empty( $requests ) ) {
            echo '<p>You have no custom orders yet.</p>';
        } else {
            echo '<table class="widefat fixed striped" style="width:100%;"><thead><tr><th>Req #</th><th>Batch</th><th>Date</th><th>Total</th><th>Status</th><th style="width:140px;">Action</th></tr></thead><tbody>';
            foreach ( $requests as $req ) {
                $batch_name = get_post_meta( $req->ID, '_batch_name', true );
                $total = get_post_meta( $req->ID, '_total', true );
                $status = get_post_meta( $req->ID, '_status', true ) ?: 'provisional';
                $date_short = wp_date( 'M j', strtotime( $req->post_date ) );
                echo '<tr><td>#' . $req->ID . '</td><td>' . esc_html( $batch_name ) . '</td><td>' . $date_short . '</td><td>$' . number_format( $total, 2 ) . '</td><td><strong>' . ucfirst( $status ) . '</strong></td><td>';
                echo '<button class="button button-small details-btn" data-request-id="' . $req->ID . '" style="background:#e67e22;color:#000;font-weight:700;padding:9px 24px;border-radius:6px;border:none;">Details</button>';
                echo '</td></tr>';
            }
            echo '</tbody></table>';
        }

        // PREMIUM CENTERED MODAL
        echo '<div id="change-order-modal" style="display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,0.92);z-index:99999;align-items:center;justify-content:center;overflow:auto;">
            <div style="background:#1e1e1e;width:90%;max-width:920px;margin:40px auto;border-radius:16px;box-shadow:0 25px 80px rgba(0,0,0,0.85);overflow:hidden;">
                <div style="background:#2a2a2a;padding:25px 35px;border-bottom:1px solid #444;">
                    <h2 id="modal-batch-name" style="margin:0;color:#e67e22;font-size:28px;text-align:center;"></h2>
                </div>
                <div style="padding:35px;" id="modal-fish-list"></div>
                <div style="padding:25px 35px;background:#252525;border-top:1px solid #444;text-align:center;">
                    <button onclick="closeChangeOrderModal()" class="button button-primary" style="background:#e67e22;color:#000;padding:16px 60px;font-size:18px;font-weight:700;border:none;border-radius:8px;">CLOSE WINDOW</button>
                </div>
            </div>
        </div>';

        ?>
        <style>
        #change-order-modal .modal-table { width:100%; border-collapse:collapse; }
        #change-order-modal .modal-table th { background:#e67e22;color:#000;padding:14px 18px;text-align:left;font-weight:700; }
        #change-order-modal .modal-table td { padding:14px 18px;border-bottom:1px solid #444;vertical-align:middle; }
        #change-order-modal .remove-fish-btn { background:#e74c3c;color:#fff;padding:9px 20px;border:none;border-radius:6px;cursor:pointer;font-size:14px;font-weight:700; }
        #change-order-modal .remove-fish-btn:hover { background:#c0392b; }
        .details-btn { font-size:14px; }
        </style>
        <script>
        function openChangeOrderModal(requestId) {
            jQuery.ajax({
                url: "<?php echo admin_url( 'admin-ajax.php' ); ?>",
                type: "POST",
                data: {
                    action: "fishotel_get_order_details",
                    request_id: requestId,
                    nonce: '<?php echo wp_create_nonce( 'fishotel_batch_ajax' ); ?>'
                },
                success: function(r) {
                    if (r.success) {
                        jQuery('#modal-batch-name').text(r.data.batch_name + ' – REQUEST #' + requestId);
                        jQuery('#modal-fish-list').html(r.data.html);
                        jQuery('#change-order-modal').fadeIn(300);
                    } else alert('Could not load order.');
                }
            });
        }
        function closeChangeOrderModal() { jQuery('#change-order-modal').fadeOut(200); location.reload(); }
        jQuery(document).ready(function($) {
            $('.details-btn').click(function() { openChangeOrderModal($(this).data('request-id')); });
            $('#hf-username-form-inline').submit(function(e) {
                e.preventDefault();
                $.ajax({
                    url: "<?php echo admin_url( 'admin-ajax.php' ); ?>",
                    type: "POST",
                    data: {
                        action: "fishotel_save_hf_username",
                        hf_username: $('#hf-username-input').val().trim(),
                        nonce: '<?php echo wp_create_nonce( 'fishotel_batch_ajax' ); ?>'
                    },
                    success: function() { $('#hf-save-msg').html('✅ Saved!'); setTimeout(() => $('#hf-save-msg').html(''), 2000); }
                });
            });
        });
        function removeFish(requestId, fishIndex) {
            if (!confirm('Remove this fish and restore stock?')) return;
            jQuery.ajax({
                url: "<?php echo admin_url( 'admin-ajax.php' ); ?>",
                type: "POST",
                data: {
                    action: "fishotel_remove_from_order",
                    request_id: requestId,
                    fish_index: fishIndex,
                    nonce: '<?php echo wp_create_nonce( 'fishotel_batch_ajax' ); ?>'
                },
                success: function() { openChangeOrderModal(requestId); }
            });
        }
        </script>
        <?php
    }

    /* ─────────────────────────────────────────────
     *  Shipping Date — Checkout Integration
     * ───────────────────────────────────────────── */

    private function fishotel_cart_contains_fish() {
        if ( ! WC()->cart ) return false;

        $fish_cats = [ 'quarantined-fish', 'inverts', 'invoices' ];

        foreach ( WC()->cart->get_cart() as $cart_item ) {

            // 1. Check the primary product_id (works for normal cart items)
            if ( has_term( $fish_cats, 'product_cat', $cart_item['product_id'] ) ) {
                return true;
            }

            // 2. Check variation parent (variable products)
            if ( ! empty( $cart_item['variation_id'] ) ) {
                $parent_id = wp_get_post_parent_id( $cart_item['variation_id'] );
                if ( $parent_id && has_term( $fish_cats, 'product_cat', $parent_id ) ) {
                    return true;
                }
            }

            // 3. Check the WC_Product object — WooCommerce always populates $item['data'],
            //    even for bundle child items. This catches bundle plugins where product_id
            //    points to the bundle wrapper instead of the actual fish product.
            $product = $cart_item['data'] ?? null;
            if ( $product instanceof WC_Product ) {
                if ( has_term( $fish_cats, 'product_cat', $product->get_id() ) ) {
                    return true;
                }
                $parent_id = $product->get_parent_id();
                if ( $parent_id && has_term( $fish_cats, 'product_cat', $parent_id ) ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Check whether a finalized WC_Order contains fish/invert/invoice products.
     * Operates on order items (not the cart), so it works regardless of how
     * the order was created (checkout, REST API, bundle plugin, admin).
     */
    private function fishotel_order_contains_fish( $order ) {
        $fish_cats = [ 'quarantined-fish', 'inverts', 'invoices' ];

        foreach ( $order->get_items() as $item ) {
            $product_id = $item->get_product_id();
            if ( $product_id && has_term( $fish_cats, 'product_cat', $product_id ) ) {
                return true;
            }

            $variation_id = $item->get_variation_id();
            if ( $variation_id ) {
                $parent_id = wp_get_post_parent_id( $variation_id );
                if ( $parent_id && has_term( $fish_cats, 'product_cat', $parent_id ) ) {
                    return true;
                }
            }

            $product = $item->get_product();
            if ( $product ) {
                $parent_id = $product->get_parent_id();
                if ( $parent_id && has_term( $fish_cats, 'product_cat', $parent_id ) ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Dates the checkout dropdown offers: [ 'Y-m-d' => 'Monday, October 13, 2026', ... ].
     * All rules (weekdays, blacklist, lead time, horizon, per-day capacity, site
     * timezone) live in FisHotel_Delivery_Rules — this only maps allowed_dates()
     * onto the dropdown's shape and drops full days.
     */
    private function fishotel_get_available_shipping_dates() {
        $dates = [];
        foreach ( fishotel_delivery_rules()->allowed_dates() as $row ) {
            if ( ! $row['open'] ) {
                continue;
            }
            $dates[ $row['date'] ] = $row['long_label'];
        }
        return $dates;
    }

    /**
     * Checkout validation message for a posted delivery date, or '' when it is fine.
     * Both checkout validators use this so they produce (and de-duplicate) the same text.
     */
    private function fishotel_shipping_date_problem( $date, $way = 'delivery' ) {
        if ( 'pickup' === $way && class_exists( 'FisHotel_Pickup' ) ) {
            return FisHotel_Pickup::date_problem( $date );
        }
        if ( '' === $date ) {
            return 'Please select a delivery date.';
        }
        $why = fishotel_delivery_rules()->why_not( $date );
        if ( FisHotel_Delivery_Rules::CODE_OK === $why['code'] ) {
            return '';
        }
        return 'The selected delivery date is not available. ' . $why['message'];
    }

    /**
     * Add an order note when a stored delivery date breaks a delivery rule. Never
     * changes the order (admin overrides and re-order inheritance are legitimate);
     * it only leaves a visible trail for whoever processes the order.
     *
     * @param bool $already_accepted true when the date was accepted earlier and the
     *             order is now changing status (processing/on-hold → processing or
     *             completed). Then capacity is skipped (the order is part of its own
     *             day's booked count, so a day it fills is not "full") and so are the
     *             lead-time/horizon checks, which describe the checkout window at the
     *             moment of booking, not the date: a re-order that inherited today's
     *             date, or an on-hold order confirmed on its delivery day, is not a
     *             rule break. Only the rules that mean the box cannot go out that day
     *             (closed weekday, blocked date, invalid) are noted.
     */
    private function fishotel_note_shipping_date_rule_break( $order, $date, $context, $already_accepted = false ) {
        $why    = fishotel_delivery_rules()->why_not( $date, null, ! $already_accepted );
        $ignore = $already_accepted
            ? [ FisHotel_Delivery_Rules::CODE_OK, FisHotel_Delivery_Rules::CODE_TOO_SOON, FisHotel_Delivery_Rules::CODE_TOO_FAR ]
            : [ FisHotel_Delivery_Rules::CODE_OK ];
        if ( in_array( $why['code'], $ignore, true ) ) {
            return;
        }
        $order->add_order_note(
            'FISHOTEL NOTICE (' . $context . '): delivery date ' . FisHotel_US_Dates::show( $date ) . ' breaks a delivery rule — '
            . $why['message'] . ' Left as-is; review before packing.'
        );
    }

    /**
     * The logged-in customer's open unshipped order, or null. Mirrors the
     * theme's re-order lock and honors the unified kill switch. Cached per request.
     *
     * 10.40.1: asked for a logged-in customer only, by their account id. A
     * visitor who is not logged in has no open order here, whatever e-mail is
     * in the checkout session — an e-mail typed into a form proves nothing —
     * so they get the ordinary day picker and the ordinary delivery rules.
     */
    private function fishotel_reorder_open_order() {
        if ( defined( 'FISHOTEL_REORDER_CHECKOUT_LOCK_OFF' ) && FISHOTEL_REORDER_CHECKOUT_LOCK_OFF ) {
            return null;
        }
        if ( ! function_exists( 'fishotel_get_open_unshipped_order_for_customer' ) ) {
            return null;
        }
        static $cache = [];

        $uid = is_user_logged_in() ? (int) get_current_user_id() : 0;
        if ( $uid <= 0 ) {
            return null;
        }
        if ( ! array_key_exists( $uid, $cache ) ) {
            $cache[ $uid ] = fishotel_get_open_unshipped_order_for_customer( $uid );
        }
        return $cache[ $uid ];
    }

    /**
     * The inherited delivery date (raw stored key) from the open order, or ''.
     *
     * 10.40.1: the theme (1.34.1) has ONE answer for this — the day the customer's
     * combined box will keep once the new order has joined it, '' when that day has
     * passed or the box can take no more orders. It is the day on the theme's card,
     * so the hidden field, the validators and the card never disagree. Asked for a
     * logged-in customer only; next to an older theme the day is worked out here as before.
     */
    private function fishotel_reorder_inherited_date() {
        if ( class_exists( 'FisHotel_Reorder_Checkout_Lock' ) && method_exists( 'FisHotel_Reorder_Checkout_Lock', 'inherited_delivery_day' ) ) {
            if ( ( defined( 'FISHOTEL_REORDER_CHECKOUT_LOCK_OFF' ) && FISHOTEL_REORDER_CHECKOUT_LOCK_OFF ) || ! is_user_logged_in() || (int) get_current_user_id() <= 0 ) {
                return '';
            }
            return (string) FisHotel_Reorder_Checkout_Lock::inherited_delivery_day();
        }
        $order = $this->fishotel_reorder_open_order();
        if ( ! $order instanceof WC_Order ) {
            return '';
        }
        $date = function_exists( 'fishotel_get_effective_delivery_date' )
            ? (string) fishotel_get_effective_delivery_date( $order )
            : (string) $order->get_meta( '_fishotel_shipping_date' );

        // audit core-6 (conservative part): a stale open order (shipped but never
        // marked, or a lapsed on-hold payment) can carry a delivery date that has
        // already passed; inheriting it stamped that past date onto the new order
        // and skipped the picker. Only lock onto dates that are today or later
        // (site time zone, same calendar as the theme's self-serve picker) and
        // fall through to the normal picker otherwise. Whether dates inside the
        // lead-time window should also fall through is Jeff's call — left as-is.
        if ( '' !== $date ) {
            $tz    = wp_timezone();
            $day   = DateTimeImmutable::createFromFormat( '!Y-m-d', $date, $tz );
            $today = new DateTimeImmutable( 'today', $tz );
            if ( $day && $day < $today ) {
                return '';
            }
        }
        return $date;
    }

    /**
     * Local pickup (10.39): the date zone is drawn only while pickup is switched
     * on and the theme knows pickups; otherwise the field is exactly 10.38's.
     */
    private function fishotel_pickup_zone_on() {
        return class_exists( 'FisHotel_Pickup' ) && FisHotel_Pickup::enabled() && FisHotel_Pickup::theme_ready()
            && function_exists( 'WC' ) && WC()->cart && WC()->cart->needs_shipping();
    }

    /** The delivery date inherited from an open order (for FisHotel_Pickup::decide()). */
    public function fishotel_pickup_inherited_date() {
        return $this->fishotel_reorder_inherited_date();
    }

    /**
     * The checkout's date zone (10.39): <div id="fishotel-date-zone"> printed
     * whenever the cart needs shipping, so WooCommerce can refresh it as a
     * fragment. Inside: the Ship to me / Local pickup choice when pickup is
     * offered (or the one line saying why not), then the pickup date field
     * when pickup is chosen, else today's delivery field unchanged.
     */
    private function fishotel_date_zone_html( $checkout, $selected = null ) {
        $state = FisHotel_Pickup::checkout_state();
        ob_start();
        echo '<div id="fishotel-date-zone">';
        // Posted back by every refresh, so a page drawn with the zone is known even after pickup is switched off.
        echo '<input type="hidden" name="fishotel_date_zone" value="1">';
        if ( $state['offer'] ) {
            echo FisHotel_Pickup::choice_html( $state ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside
        } elseif ( '' !== $state['line'] ) {
            echo '<p class="fh-pickup-unavailable" style="margin:0 0 12px;">' . esc_html( $state['line'] ) . '</p>';
        }
        if ( $state['pickup'] ) {
            echo FisHotel_Pickup::chosen_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside
            $value = null !== $selected ? $selected : (string) $checkout->get_value( 'fishotel_shipping_date' );
            echo FisHotel_Pickup::date_field_html( $value ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside
        } else {
            $this->fishotel_shipping_date_field_today( $checkout, $selected );
        }
        echo '</div>';
        return (string) ob_get_clean();
    }

    /** woocommerce_update_order_review_fragments: the zone follows the address and the chosen way. */
    public function fishotel_date_zone_fragment( $fragments ) {
        if ( ! $this->fishotel_pickup_zone_on() ) {
            // Pickup was switched off (or the theme rolled back) while this checkout was open with the zone on it:
            // put today's field in the zone's place, so no stale "Local pickup" choice stays on the page. A page
            // drawn without the zone posts no marker and gets nothing added, exactly as before.
            $vars = [];
            if ( isset( $_POST['post_data'] ) && is_string( $_POST['post_data'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checked the refresh's nonce
                parse_str( wp_unslash( $_POST['post_data'] ), $vars ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only compared below
            }
            if ( is_array( $fragments ) && isset( $vars['fishotel_date_zone'] ) && '1' === (string) $vars['fishotel_date_zone'] && function_exists( 'WC' ) && WC()->cart && WC()->cart->needs_shipping() ) {
                ob_start();
                $this->fishotel_shipping_date_field_today( method_exists( WC(), 'checkout' ) ? WC()->checkout() : null );
                $fragments['#fishotel-date-zone'] = (string) ob_get_clean();
            }
            return $fragments;
        }
        $fragments = is_array( $fragments ) ? $fragments : [];
        $selected  = FisHotel_Pickup::refresh_posted_date( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checked the refresh's nonce
        $fragments['#fishotel-date-zone'] = $this->fishotel_date_zone_html( function_exists( 'WC' ) && method_exists( WC(), 'checkout' ) ? WC()->checkout() : null, $selected );
        return $fragments;
    }

    public function fishotel_shipping_date_field( $checkout ) {
        if ( $this->fishotel_pickup_zone_on() ) {
            echo $this->fishotel_date_zone_html( $checkout ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside
            return;
        }
        $this->fishotel_shipping_date_field_today( $checkout );
    }

    /** The delivery-date field exactly as 10.38 printed it. $selected (a refresh) overrides the form's value. */
    private function fishotel_shipping_date_field_today( $checkout, $selected = null ) {
        if ( ! $this->fishotel_cart_contains_fish() ) return;

        // ── Re-order lock (Piece 1): inherit the open order's date, read-only. ──
        $inherited = $this->fishotel_reorder_inherited_date();
        if ( '' !== $inherited ) {
            // The theme's 2a lock card already renders ONE unified notice with the
            // inherited address AND date. When active, just submit the date silently.
            $theme_card = class_exists( 'FisHotel_Reorder_Checkout_Lock' )
                && FisHotel_Reorder_Checkout_Lock::anchor_order() instanceof WC_Order;
            if ( $theme_card ) {
                echo '<input type="hidden" name="fishotel_shipping_date" value="' . esc_attr( $inherited ) . '" />';
                return;
            }

            // Standalone block (older theme without the 2a card).
            $ts     = strtotime( $inherited );
            $pretty = $ts ? date_i18n( 'l, F j, Y', $ts ) : $inherited;
            echo '<div id="fishotel-shipping-date-field" class="fh-reorder-date-lock" style="background:#0f0f0f;border:1px solid #d4a574;border-radius:6px;padding:14px 16px;margin:0 0 16px;color:#EDE0C0;">';
            echo '<p style="margin:0 0 8px;font-weight:600;color:#EDE0C0;">' . esc_html__( "We will use your current shipping Address and Requested Delivery Date from any previous Order. If you need to change anything please visit 'My Account' after checkout.", 'fishotel' ) . '</p>';
            echo '<p style="margin:0;"><span style="font-size:11px;letter-spacing:.12em;text-transform:uppercase;color:#a8895f;">' . esc_html__( 'Requested delivery', 'fishotel' ) . '</span><br><span style="color:#d4a574;font-weight:600;">' . esc_html( $pretty ) . '</span></p>';
            echo '<input type="hidden" name="fishotel_shipping_date" value="' . esc_attr( $inherited ) . '" />';
            echo '</div>';
            return;
        }

        // ── Normal picker (unchanged) ──
        $available = $this->fishotel_get_available_shipping_dates();
        if ( empty( $available ) ) {
            echo '<div id="fishotel-shipping-date-field"><p style="color:#e74c3c;font-weight:700;">No delivery dates are currently available. Please contact us before placing your order.</p></div>';
            return;
        }

        echo '<div id="fishotel-shipping-date-field">';
        woocommerce_form_field( 'fishotel_shipping_date', [
            'type'     => 'select',
            'class'    => [ 'form-row-wide' ],
            'label'    => 'Select Delivery Day',
            'required' => true,
            'options'  => array_merge( [ '' => '— Choose a delivery date —' ], $available ),
        ], null !== $selected ? $selected : ( is_object( $checkout ) ? $checkout->get_value( 'fishotel_shipping_date' ) : '' ) );
        echo '</div>';
    }

    public function fishotel_shipping_date_validate() {
        // Local pickup (10.39): at this hook the address and rates of this request are not
        // calculated yet, so a posted pickup is left to the second validator.
        if ( class_exists( 'FisHotel_Pickup' ) && ( FisHotel_Pickup::enabled() || FisHotel_Pickup::posted_is_ours( $_POST ) ) && FisHotel_Pickup::posted_is_pickup( $_POST ) ) return; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checked the checkout nonce
        if ( ! $this->fishotel_cart_contains_fish() ) return;

        $date = sanitize_text_field( $_POST['fishotel_shipping_date'] ?? '' );

        // Re-order lock: accept the inherited date even when it's no longer in the
        // currently available list (older lead time / a date no longer offered).
        $inherited = $this->fishotel_reorder_inherited_date();
        if ( '' !== $inherited && $date === $inherited ) {
            return;
        }

        $problem = $this->fishotel_shipping_date_problem( $date );
        if ( '' !== $problem ) {
            wc_add_notice( $problem, 'error' );
        }
    }

    /**
     * Secondary validation via woocommerce_after_checkout_validation.
     * Catches orders that bypass the woocommerce_checkout_process hook
     * (e.g. Block-based checkout, off-site payment gateways).
     */
    public function fishotel_shipping_date_validate_backup( $data, $errors ) {
        // Local pickup (10.39): the session's chosen method is the truth after WooCommerce
        // recalculated. A pickup that is no longer on offer was silently swapped for
        // shipping by WooCommerce: say so, reload, save nothing.
        // Also when pickup was switched off under an open checkout that still posts our own rate id.
        if ( class_exists( 'FisHotel_Pickup' ) && ( FisHotel_Pickup::enabled() || FisHotel_Pickup::posted_is_ours( $_POST ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
            $posted = FisHotel_Pickup::posted_is_pickup( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
            $chosen = FisHotel_Pickup::chosen_is_pickup();
            if ( $posted && ! $chosen ) {
                $errors->add( 'shipping_method', FisHotel_Pickup::NOT_AVAILABLE );
                if ( WC()->session ) {
                    WC()->session->set( 'reload_checkout', true );
                }
                return;
            }
            if ( $chosen ) {
                $problem = $this->fishotel_shipping_date_problem( sanitize_text_field( $_POST['fishotel_shipping_date'] ?? '' ), 'pickup' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
                if ( '' !== $problem && ! ( function_exists( 'wc_has_notice' ) && wc_has_notice( $problem, 'error' ) ) ) {
                    $errors->add( 'shipping_date', $problem );
                }
                return;
            }
        }
        if ( ! $this->fishotel_cart_contains_fish() ) return;

        $date = sanitize_text_field( $_POST['fishotel_shipping_date'] ?? '' );

        // Re-order lock: accept the inherited date even when it's no longer in the
        // currently available list (older lead time / a date no longer offered).
        $inherited = $this->fishotel_reorder_inherited_date();
        if ( '' !== $inherited && $date === $inherited ) {
            return;
        }

        $problem = $this->fishotel_shipping_date_problem( $date );
        if ( '' === $problem ) {
            return;
        }

        // audit core-18: on the classic checkout both hooks fire inside the same
        // process_checkout() call (woocommerce_checkout_process first, then this
        // one from validate_checkout) and WC turns $errors into notices too, so the
        // primary validator's message was listed twice. Skip when it already
        // flagged the delivery date with this exact message (both validators build
        // it from the same rules instance); this hook still catches anything that
        // bypassed it.
        if ( function_exists( 'wc_has_notice' ) && wc_has_notice( $problem, 'error' ) ) {
            return;
        }
        $errors->add( 'shipping_date', $problem );
    }

    /**
     * Classic checkout: stamp the chosen delivery date on the order object BEFORE
     * WooCommerce saves it (woocommerce_checkout_create_order), so the meta lands
     * in whichever order store is authoritative (HPOS or posts) in the same save.
     */
    public function fishotel_shipping_date_create_order( $order, $data = [] ) {
        $date = sanitize_text_field( $_POST['fishotel_shipping_date'] ?? '' );
        // Local pickup (10.39): each way writes its own keys and deletes the other's — a
        // resumed order (failed payment, same cart) keeps its meta otherwise.
        if ( class_exists( 'FisHotel_Pickup' ) ) {
            if ( FisHotel_Pickup::enabled() && FisHotel_Pickup::line_is_pickup( $order ) ) {
                FisHotel_Pickup::write_pickup( $order, $date ); // WC saves right after
                return;
            }
            FisHotel_Pickup::clear_pickup( $order );
        }
        if ( $date ) {
            FisHotel_Order_Meta::update( $order, '_fishotel_shipping_date', $date, false ); // WC saves right after
        }
    }

    /**
     * Fallback for the same posted field after the order is saved
     * (woocommerce_checkout_update_order_meta). Normally a no-op: the value is
     * already there from fishotel_shipping_date_create_order().
     */
    public function fishotel_shipping_date_save( $order_id ) {
        $date = sanitize_text_field( $_POST['fishotel_shipping_date'] ?? '' );
        if ( ! $date ) {
            return;
        }
        $order = FisHotel_Order_Meta::order( $order_id );
        if ( $order && class_exists( 'FisHotel_Pickup' ) && FisHotel_Pickup::enabled() && FisHotel_Pickup::line_is_pickup( $order ) ) {
            if ( '1' !== (string) $order->get_meta( FisHotel_Pickup::META ) || FisHotel_Pickup::date( $order ) !== $date || '' !== (string) $order->get_meta( '_fishotel_shipping_date' ) ) {
                FisHotel_Pickup::write_pickup( $order, $date );
                $order->save();
            }
            return;
        }
        if ( $order && (string) $order->get_meta( '_fishotel_shipping_date' ) !== $date ) {
            FisHotel_Order_Meta::update( $order, '_fishotel_shipping_date', $date );
        }
    }

    /**
     * Safety net: After an order is created via checkout, verify that fish orders
     * have a shipping date. If not, put the order on-hold with an admin note.
     *
     * Catches any bypass — bundle plugins, block checkout, express payments, etc.
     * Hooked to woocommerce_checkout_order_processed (fires after order meta is saved).
     */
    public function fishotel_shipping_date_safety_net( $order_id ) {
        $order = wc_get_order( $order_id );
        if ( ! $order ) return;

        if ( $order->get_meta( '_fishotel_order_type' ) === 'batch_invoice' ) return;

        // Local pickup (10.39), first: a pickup is never "no delivery date".
        if ( class_exists( 'FisHotel_Pickup' ) && FisHotel_Pickup::handles( $order ) ) {
            if ( '1' !== (string) $order->get_meta( FisHotel_Pickup::META ) ) {
                $order->update_meta_data( FisHotel_Pickup::META, '1' );
                $order->save_meta_data();
            }
            if ( '' === FisHotel_Pickup::date( $order ) ) {
                FisHotel_Pickup::hold_missing_date( $order, 'checkout' );
            }
            return;
        }

        $shipping_date = $order->get_meta( '_fishotel_shipping_date' );
        if ( ! empty( $shipping_date ) ) {
            // A date that slipped past the validators (block checkout, express
            // payments) or was inherited from an open order may break a rule.
            // Same rules instance as the validators; note only, never hold.
            if ( $shipping_date !== $this->fishotel_reorder_inherited_date() ) {
                $this->fishotel_note_shipping_date_rule_break( $order, $shipping_date, 'checkout' );
            }
            return;
        }

        if ( ! $this->fishotel_order_contains_fish( $order ) ) return;

        $order->set_status( 'on-hold' );
        $order->add_order_note(
            'FISHOTEL ALERT: This order contains quarantined fish but no delivery date was selected at checkout. '
            . 'Order placed on hold automatically. Please contact the customer to confirm a delivery date before releasing.'
        );
        $order->save();

        $admin_email = get_option( 'admin_email' );
        wp_mail(
            $admin_email,
            '[FisHotel] Order #' . $order_id . ' held — missing delivery date',
            "Order #{$order_id} contains fish products but was placed without a delivery date.\n\n"
            . "Customer: {$order->get_billing_first_name()} {$order->get_billing_last_name()} ({$order->get_billing_email()})\n"
            . "Order total: {$order->get_formatted_order_total()}\n\n"
            . "The order has been placed on-hold. Please set a delivery date and release the order.\n\n"
            . FisHotel_Order_Meta::edit_url( $order ) // wc-orders on HPOS, post.php on the CPT store
        );
    }

    /**
     * Belt-and-suspenders: When an order transitions to processing or completed,
     * verify fish orders have a shipping date. Absolute last line of defense.
     */
    public function fishotel_shipping_date_status_check( $order_id ) {
        $order = wc_get_order( $order_id );
        if ( ! $order ) return;

        if ( $order->get_meta( '_fishotel_order_type' ) === 'batch_invoice' ) return;
        if ( $order->get_meta( '_fishotel_shipping_date_checked' ) ) return;

        $order->update_meta_data( '_fishotel_shipping_date_checked', '1' );
        $order->save_meta_data();

        // Local pickup (10.39), first: no day = held; a checkout pickup paid when its day
        // has passed (or is inside the notice) = a note and an admin e-mail, no hold.
        if ( class_exists( 'FisHotel_Pickup' ) && FisHotel_Pickup::handles( $order ) ) {
            if ( '1' !== (string) $order->get_meta( FisHotel_Pickup::META ) ) {
                // Known only by its line (a side door such as the Store API): marked, as net 1 does,
                // so it is on the Local pickups list.
                $order->update_meta_data( FisHotel_Pickup::META, '1' );
                $order->save_meta_data();
            }
            $pickup_date = FisHotel_Pickup::date( $order );
            if ( '' === $pickup_date ) {
                FisHotel_Pickup::hold_missing_date( $order, 'status change' );
            } elseif ( 'processing' === $order->get_status() && 'checkout' === $order->get_created_via() ) {
                FisHotel_Pickup::note_paid_late( $order, $pickup_date );
            }
            return;
        }

        $shipping_date = $order->get_meta( '_fishotel_shipping_date' );
        if ( ! empty( $shipping_date ) ) {
            // Already-accepted date: skip capacity (this order is part of its own
            // day's booked count) and the lead-time/horizon checks (the window has
            // moved on since checkout); only note closed/blocked/invalid dates.
            $this->fishotel_note_shipping_date_rule_break( $order, $shipping_date, 'status change', true );
            // 10.40.1: paid without the pay form (which asks for a new day) while its day had already passed: staff are told.
            if ( 'processing' === $order->get_status() && class_exists( 'FisHotel_Pay_Day' ) ) {
                FisHotel_Pay_Day::note_processing_after_day( $order, (string) $shipping_date );
            }
            return;
        }

        if ( ! $this->fishotel_order_contains_fish( $order ) ) return;

        $order->set_status( 'on-hold',
            'FISHOTEL: Order held automatically — contains fish products but no delivery date. '
            . 'Please contact the customer and set a delivery date before releasing.'
        );
        $order->save();

        wp_mail(
            get_option( 'admin_email' ),
            '[FisHotel] Order #' . $order_id . ' held — missing delivery date',
            "Order #{$order_id} was transitioning to processing/completed but has no delivery date.\n"
            . "It has been placed on-hold.\n\n"
            . FisHotel_Order_Meta::edit_url( $order )
        );
    }

    /**
     * Editable shipping date field on the admin Edit Order screen.
     */
    public function fishotel_shipping_date_display( $order ) {
        // Local pickup (10.39): with pickup on (or on a marked pickup) the box carries the tick
        // box, and on a pickup the date is the pickup day.
        $pickup_box = class_exists( 'FisHotel_Pickup_Admin' ) && FisHotel_Pickup_Admin::box_wanted( $order );
        if ( $pickup_box && FisHotel_Pickup::handles( $order ) ) {
            $p_date = FisHotel_Pickup::date( $order );
            wp_nonce_field( 'fishotel_save_shipping_date', 'fishotel_shipping_date_nonce' );
            echo '<p class="form-field form-field-wide">';
            echo '<label for="fishotel_shipping_date_admin"><strong>FisHotel Pickup Date:</strong></label><br>';
            echo '<input type="date" id="fishotel_shipping_date_admin" name="fishotel_shipping_date_admin" value="' . esc_attr( $p_date ) . '" style="width:100%;max-width:220px;">';
            if ( '' !== $p_date ) {
                echo '<br><span style="color:#999;font-size:12px;">' . esc_html( FisHotel_Pickup::day_label( $p_date ) ) . '</span>';
                $why = FisHotel_Pickup::rules()->why_not( $p_date, null, false );
                if ( ! in_array( $why['code'], [ FisHotel_Delivery_Rules::CODE_OK, FisHotel_Delivery_Rules::CODE_TOO_SOON, FisHotel_Delivery_Rules::CODE_TOO_FAR ], true ) ) {
                    echo '<br><span style="color:#d63638;font-size:12px;font-weight:600;">&#9888; ' . esc_html( $why['message'] ) . '</span>';
                }
            } else {
                echo '<br><span style="color:#d63638;font-size:12px;font-weight:600;">No pickup day chosen.</span>';
            }
            echo FisHotel_Pickup_Admin::order_box_html( $order ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside
            echo '</p>';
            return;
        }
        $date  = $order->get_meta( '_fishotel_shipping_date' );
        $value = $date ? esc_attr( $date ) : '';
        wp_nonce_field( 'fishotel_save_shipping_date', 'fishotel_shipping_date_nonce' );
        echo '<p class="form-field form-field-wide">';
        echo '<label for="fishotel_shipping_date_admin"><strong>FisHotel Delivery Date:</strong></label><br>';
        echo '<input type="date" id="fishotel_shipping_date_admin" name="fishotel_shipping_date_admin" value="' . $value . '" style="width:100%;max-width:220px;">';
        if ( $date ) {
            $rules  = fishotel_delivery_rules();
            $pretty = $rules->format_label( $date );
            echo '<br><span style="color:#999;font-size:12px;">' . esc_html( '' !== $pretty ? $pretty : FisHotel_US_Dates::show( $date ) ) . '</span>';

            // Admin override is allowed (any Y-m-d saves), but say when the date
            // itself is one we cannot deliver on (closed weekday, blocked date, or
            // not a real date). The lead-time/horizon checks are deliberately NOT
            // shown here: a stored date is in the past or inside the lead time on
            // every completed, shipped or same-day order, and that is not a rule
            // break. Capacity is shown separately: this order is already part of
            // its own day's booked count.
            $why = $rules->why_not( $date, null, false );
            if ( ! in_array( $why['code'], [ FisHotel_Delivery_Rules::CODE_OK, FisHotel_Delivery_Rules::CODE_TOO_SOON, FisHotel_Delivery_Rules::CODE_TOO_FAR ], true ) ) {
                echo '<br><span style="color:#d63638;font-size:12px;font-weight:600;">&#9888; ' . esc_html( $why['message'] ) . '</span>';
            }
            $cap = $rules->capacity_for( $date );
            if ( $cap['capacity'] > 0 ) {
                $over = $cap['booked'] > $cap['capacity'];
                echo '<br><span style="color:' . ( $over ? '#d63638' : '#999' ) . ';font-size:12px;">'
                    . esc_html( sprintf( '%d of %d deliveries booked for this date', $cap['booked'], $cap['capacity'] ) )
                    . ( $over ? ' &mdash; over capacity' : '' ) . '</span>';
            } else {
                echo '<br><span style="color:#999;font-size:12px;">' . esc_html( sprintf( '%d deliveries booked for this date (no daily cap)', $cap['booked'] ) ) . '</span>';
            }
        }
        if ( $pickup_box ) {
            echo FisHotel_Pickup_Admin::order_box_html( $order ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside
        }
        echo '</p>';
    }

    /**
     * Save admin-edited shipping date from the Edit Order screen.
     * Any Y-m-d is accepted (admin override); a date that breaks a delivery rule
     * is still saved but gets an order note saying which rule it breaks.
     */
    /**
     * Hooked to woocommerce_process_shop_order_meta with 2 args. On the HPOS
     * screen (admin.php?page=wc-orders) the second argument is the WC_Order
     * WooCommerce is about to save; on the legacy post screen it is the WP_Post.
     * Either way the date is read and written through the order object.
     */
    public function fishotel_shipping_date_admin_save( $order_id, $order_or_post = null ) {
        if ( ! isset( $_POST['fishotel_shipping_date_nonce'] ) ) return;
        if ( ! wp_verify_nonce( $_POST['fishotel_shipping_date_nonce'], 'fishotel_save_shipping_date' ) ) return;
        if ( ! current_user_can( 'edit_shop_orders' ) ) return;

        // A year typed as "26" reaches here as 0026 only if the page's own fix-up did not run: it is 2026.
        $date = FisHotel_US_Dates::field( sanitize_text_field( $_POST['fishotel_shipping_date_admin'] ?? '' ) );
        if ( '' !== $date && ! FisHotel_Delivery_Rules::is_ymd( $date ) ) {
            return; // not a real Y-m-d (the date input always posts one) — keep what is stored
        }
        $order = FisHotel_Order_Meta::order( $order_or_post );
        if ( ! $order ) {
            $order = FisHotel_Order_Meta::order( $order_id );
        }
        if ( ! $order ) return;
        $previous = (string) $order->get_meta( '_fishotel_shipping_date' );
        if ( '' !== $date && ! FisHotel_US_Dates::in_years( $date ) ) {
            // The year 1126 or 3026: never stored. The date stays as it was, and the order says why.
            if ( $date !== $previous && ! ( class_exists( 'FisHotel_Pickup' ) && FisHotel_Pickup::handles( $order ) && $date === FisHotel_Pickup::date( $order ) ) ) {
                $order->add_order_note(
                    'FISHOTEL NOTICE (admin): the delivery date was not changed — '
                    . FisHotel_US_Dates::year_refusal( FisHotel_US_Dates::show( $date ) )
                );
            }
            return;
        }

        // Local pickup (10.39): the tick box decides first. A pickup's day is its pickup date;
        // unticking (allowed once the shipping line no longer says Local pickup) makes the
        // posted day the delivery date below.
        if ( class_exists( 'FisHotel_Pickup_Admin' ) && isset( $_POST['fishotel_pickup_admin_present'] ) ) {
            $way = FisHotel_Pickup_Admin::admin_save( $order, ! empty( $_POST['fishotel_pickup_admin'] ), $date );
            if ( 'pickup' === $way || 'refused' === $way ) {
                return;
            }
        }

        if ( $date ) {
            if ( $date !== $previous ) {
                // 10.40.1: remember that staff chose this day, so the pay page does not ask the customer to
                // replace a day the rules would refuse (FisHotel_Pay_Day). Written with the day, in the same save.
                if ( class_exists( 'FisHotel_Pay_Day' ) ) {
                    $order->update_meta_data( FisHotel_Pay_Day::META_STAFF, $date );
                }
                FisHotel_Order_Meta::update( $order, '_fishotel_shipping_date', $date ); // one save
                $why = fishotel_delivery_rules()->why_not( $date, null, false );
                if ( FisHotel_Delivery_Rules::CODE_OK !== $why['code'] ) {
                    $order->add_order_note(
                        'FISHOTEL NOTICE (admin override): delivery date set to ' . FisHotel_US_Dates::show( $date ) . ', which breaks a delivery rule — '
                        . $why['message'] . ' Saved as entered.'
                    );
                }
            }
        } elseif ( '' !== $previous || FisHotel_Order_Meta::has( $order, '_fishotel_shipping_date' ) ) {
            if ( class_exists( 'FisHotel_Pay_Day' ) ) {
                $order->delete_meta_data( FisHotel_Pay_Day::META_STAFF ); // saved by the delete below
            }
            FisHotel_Order_Meta::delete( $order, '_fishotel_shipping_date' );
        }
    }

    /*
     * FisHotel Selling Price (10.37): no box on the product screen any more — Regular
     * price is the one price people type. The rules are FisHotel_Selling_Price's
     * (includes/class-selling-price.php); these are the WordPress ends.
     */

    /** Stored prices before a product save, by product id (save_post_product, priority 5). */
    private $fishotel_prices_before_save = [];

    public function remember_prices_before_save( $post_id ) {
        $post_id = (int) $post_id;
        if ( $post_id <= 0 ) return;
        $this->fishotel_prices_before_save[ $post_id ] = [
            'selling' => (string) get_post_meta( $post_id, FisHotel_Selling_Price::META, true ),
            'regular' => (string) get_post_meta( $post_id, '_regular_price', true ),
        ];
    }

    /**
     * woocommerce_process_product_meta, priority 20 — after WooCommerce has saved the
     * posted prices. Writes the Selling Price only when the form posted it; otherwise a
     * copy of the old Regular price follows the new one. Then the Master Fish price.
     */
    public function save_fishotel_price_field( $post_id ) {
        $post_id = (int) $post_id;
        $post    = isset( $_POST[ FisHotel_Selling_Price::META ] ) && ! is_array( $_POST[ FisHotel_Selling_Price::META ] )
            ? [ FisHotel_Selling_Price::META => wc_clean( wp_unslash( $_POST[ FisHotel_Selling_Price::META ] ) ) ]
            : [];
        $posted  = FisHotel_Selling_Price::posted( $post );
        if ( 'write' === $posted['action'] ) {
            update_post_meta( $post_id, FisHotel_Selling_Price::META, $posted['value'] );
        } elseif ( 'delete' === $posted['action'] ) {
            delete_post_meta( $post_id, FisHotel_Selling_Price::META );
        } else {
            $this->selling_price_follows_regular( $post_id );
        }
        unset( $this->fishotel_prices_before_save[ $post_id ] );
        $this->refresh_master_price( $post_id );
    }

    /** woocommerce_product_quick_edit_save / woocommerce_product_bulk_edit_save (the products list). */
    public function selling_price_after_list_edit( $product ) {
        if ( ! is_object( $product ) || ! method_exists( $product, 'get_id' ) ) return;
        $post_id = (int) $product->get_id();
        if ( $post_id <= 0 ) return;
        $this->selling_price_follows_regular( $post_id );
        unset( $this->fishotel_prices_before_save[ $post_id ] );
        $this->refresh_master_price( $post_id );
    }

    private function selling_price_follows_regular( $post_id ) {
        if ( ! isset( $this->fishotel_prices_before_save[ $post_id ] ) ) return;
        $before = $this->fishotel_prices_before_save[ $post_id ];
        $next   = FisHotel_Selling_Price::follow(
            $before['selling'],
            $before['regular'],
            (string) get_post_meta( $post_id, '_regular_price', true )
        );
        if ( null === $next ) return;
        if ( FisHotel_Selling_Price::keep_copy( $before['selling'], $before['regular'], $next ) ) {
            // A Selling Price set apart from Regular price once: kept, never lost.
            add_post_meta( $post_id, FisHotel_Selling_Price::REPLACED_META, $before['selling'] );
        }
        update_post_meta( $post_id, FisHotel_Selling_Price::META, $next ); // the updated_post_meta sync carries it to the Master Fish
    }

    /**
     * woocommerce_product_options_pricing — the one line under Regular price when a
     * Selling Price from before 10.37 still differs from it, so the price the Master
     * Fish Library and the public list use is never out of sight.
     */
    public function selling_price_note() {
        global $post;
        $post_id = is_object( $post ) && isset( $post->ID ) ? (int) $post->ID : 0;
        if ( $post_id <= 0 ) return;
        $note = FisHotel_Selling_Price::note(
            (string) get_post_meta( $post_id, FisHotel_Selling_Price::META, true ),
            (string) get_post_meta( $post_id, '_regular_price', true )
        );
        if ( '' === $note ) return;
        echo '<p class="form-field fishotel-selling-price-note"><span class="description">' . esc_html( $note ) . '</span></p>';
    }

    /**
     * The linked Master Fish's price, worked out again once WooCommerce has saved
     * (quick and bulk edit reach here before wp_insert_post has finished).
     * Same rule and same fish as sync_wc_to_master; a blank price never overwrites it.
     */
    private function refresh_master_price( $post_id ) {
        $master_id = (int) get_post_meta( $post_id, '_linked_fish_master', true );
        if ( $master_id <= 0 || 'fish_master' !== get_post_type( $master_id ) ) return;
        $categories = wp_get_post_terms( $post_id, 'product_cat', [ 'fields' => 'slugs' ] );
        if ( ! is_array( $categories ) || ! in_array( 'quarantined-fish', $categories, true ) ) return;
        $product = function_exists( 'wc_get_product' ) ? wc_get_product( $post_id ) : false;
        if ( ! $product ) return;

        $price = FisHotel_Selling_Price::master_price(
            (string) get_post_meta( $post_id, FisHotel_Selling_Price::META, true ),
            (string) $product->get_price()
        );
        if ( ! FisHotel_Selling_Price::needs_master_update( get_post_meta( $master_id, '_selling_price', true ), $price ) ) return;
        $this->is_syncing = true; // product → master only: never echoed back into the product
        update_post_meta( $master_id, '_selling_price', floatval( $price ) );
        $this->is_syncing = false;
    }

    /**
     * Product → Master Fish Library (name, scientific name, price). Runs on
     * wp_after_insert_post: after every save_post callback has saved its part —
     * WooCommerce's prices, and a scientific name written into the short
     * description by another plugin's box (FisHotel Misc's Fish essentials) — so
     * one save files the fish under its new name and price, not the ones from
     * before the save (until 10.37 it ran on save_post_product, ahead of them all).
     */
    public function sync_wc_to_master( $post_id, $post, $update = true ) {
        if ( wp_is_post_revision( $post_id ) ) return;
        if ( ! is_object( $post ) || $post->post_type !== 'product' ) return;

        $categories = wp_get_post_terms( $post_id, 'product_cat', [ 'fields' => 'slugs' ] );
        if ( ! in_array( 'quarantined-fish', $categories ) ) return;

        $product = function_exists( 'wc_get_product' ) ? wc_get_product( $post_id ) : false;
        if ( ! $product ) return;

        $sci_name = wp_strip_all_tags( $product->get_short_description() );
        if ( empty( $sci_name ) ) $sci_name = wp_strip_all_tags( $product->get_description() );
        $sci_name = ucwords( strtolower( $sci_name ) );

        $common_name = ucwords( strtolower( $product->get_name() ) );
        $price = FisHotel_Selling_Price::master_price( $product->get_meta( '_fishotel_selling_price' ), $product->get_price() ); // product CRUD: the WC_Product is already in hand

        $master = get_posts( [
            'post_type'   => 'fish_master',
            'meta_query'  => [ [ 'key' => '_scientific_name', 'value' => $sci_name, 'compare' => '=' ] ],
            'numberposts' => 1,
        ]);

        if ( $master ) {
            $master_id = $master[0]->ID;
            wp_update_post( [ 'ID' => $master_id, 'post_title' => $common_name ] );
        } else {
            $master_id = wp_insert_post( [
                'post_type'   => 'fish_master',
                'post_title'  => $common_name,
                'post_status' => 'publish',
            ]);
        }

        if ( $master_id ) {
            update_post_meta( $master_id, '_scientific_name', $sci_name );
            // 10.37: product → master only. Before, this write was echoed straight back
            // (sync_price_master_to_woo) into the product's Selling Price, _price and
            // _regular_price with the price from BEFORE the save — it overwrote Regular
            // price with a sale price and left a stale Selling Price behind.
            $this->is_syncing = true;
            update_post_meta( $master_id, '_selling_price', floatval( $price ) );
            $this->is_syncing = false;
            update_post_meta( $master_id, '_wc_product_id', $post_id );
            update_post_meta( $post_id, '_linked_fish_master', $master_id );
        }
    }

    public function sync_price_master_to_woo( $meta_id, $post_id, $meta_key, $meta_value ) {
        if ( $this->is_syncing || $meta_key !== '_selling_price' || get_post_type( $post_id ) !== 'fish_master' ) return;
        // 10.40: only a Selling Price above 0 becomes the shop price. A blank, 0 or junk value
        // (10.39 stored 0 for an empty box) leaves the product's price as it is — never $0.00.
        if ( ! FisHotel_Zero_Price::is_shop_price( $meta_value ) ) return;
        $woo_id = get_post_meta( $post_id, '_wc_product_id', true );
        if ( $woo_id ) {
            $this->is_syncing = true;
            update_post_meta( $woo_id, '_fishotel_selling_price', $meta_value );
            update_post_meta( $woo_id, '_price', $meta_value );
            update_post_meta( $woo_id, '_regular_price', $meta_value );
            $this->is_syncing = false;
        }
    }

    public function sync_price_woo_to_master( $meta_id, $post_id, $meta_key, $meta_value ) {
        if ( $this->is_syncing || $meta_key !== '_fishotel_selling_price' || get_post_type( $post_id ) !== 'product' ) return;
        $master_id = get_post_meta( $post_id, '_linked_fish_master', true );
        if ( $master_id ) {
            $this->is_syncing = true;
            update_post_meta( $master_id, '_selling_price', $meta_value );
            $this->is_syncing = false;
        }
    }

}
