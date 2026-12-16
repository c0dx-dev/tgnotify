<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait C0DX_TGNotify_WooCommerce {
    // Weak keys prevent retaining every order object during large imports.
    private ?WeakMap $wc_save_frames = null;
    private ?WeakMap $wc_rest_creating = null;
    private array $wc_rest_new_ids = [];

    private function is_regular_order( $order ): bool {
        return $order instanceof WC_Order && 'shop_order' === $order->get_type();
    }

    private function is_regular_order_status( string $status ): bool {
        return ! in_array( $status, [ '', 'new', 'draft', 'auto-draft', 'checkout-draft', 'trash' ], true ) &&
            isset( wc_get_order_statuses()[ 'wc-' . $status ] );
    }

    private function wc_status_notifications_enabled(): bool {
        return $this->get_event_sources()['wc_status'];
    }

    /**
     * WC_Data::get_changes contains the changes about to be written.
     * Capture a distinct save occurrence,
     * not a permanent status pair or a time-window deduplication key.
     */
    public function on_order_before_save( $order, $data_store = null ): void {
        if ( ! $this->is_regular_order( $order ) ) { return; }
        try {
            $this->wc_save_frames ??= new WeakMap();
            $frames = $this->wc_save_frames[$order] ?? [];
            $changes = $order->get_changes();
            $transition = (bool) $order->get_id() && array_key_exists( 'status', $changes );
            $from = '';
            if ( $transition && $this->wc_status_notifications_enabled() ) {
                // A WC_Order instance may predate another completed save of this
                // order. Compare against the current saved status, not its stale
                // in-memory snapshot. This is not a cross-request WC write lock.
                $saved = new WC_Order( $order->get_id() );
                $from = (string) $saved->get_status( 'edit' );
            }
            $frames[] = [
                'from' => $from,
                'to' => (string) ( $changes['status'] ?? $order->get_status( 'edit' ) ),
                'transition' => $transition,
                'new' => false,
                'occurrence' => bin2hex( random_bytes( 32 ) ),
            ];
            $this->wc_save_frames[$order] = $frames;
        } catch ( Throwable $error ) {
            $this->record_delivery_error( 'metadata' );
        }
    }

    /** Datastore hook: items may not yet be persisted; never send here. */
    public function on_order_created_candidate( $order_id, $order = null ): void {
        if ( ! $this->is_regular_order( $order ) || ! $this->wc_save_frames ||
            ! isset( $this->wc_save_frames[$order] ) || (int) $order_id !== (int) $order->get_id() ) { return; }
        $frames = $this->wc_save_frames[$order];
        $frames[count( $frames ) - 1]['new'] = true;
        $this->wc_save_frames[$order] = $frames;
    }

    /** After datastore and save_items, consume this save exactly once. */
    public function on_order_after_save( $order, $data_store = null ): void {
        if ( ! $this->is_regular_order( $order ) || ! $this->wc_save_frames ||
            ! isset( $this->wc_save_frames[$order] ) ) { return; }
        $frames = $this->wc_save_frames[$order];
        $frame = array_pop( $frames );
        if ( $frames ) { $this->wc_save_frames[$order] = $frames; }
        else { unset( $this->wc_save_frames[$order] ); }
        try {
            $id = (int) $order->get_id();
            $to = (string) $order->get_status( 'edit' );
            // Classic checkout leaves the in-memory edit status empty when
            // the datastore persisted WooCommerce's default order status.
            if ( $id && $frame['new'] && '' === $to ) {
                $saved = $this->fresh_wc_order( $id );
                if ( ! $saved ) { $this->record_delivery_error( 'metadata' ); return; }
                $to = (string) $saved->get_status( 'edit' );
            }
            if ( ! $id || ! $this->is_regular_order_status( $to ) ) { return; }
            // An inner save of this same object may have completed the pending
            // transition before the outer datastore call. Rebase the enclosing
            // frames only for an observed inner transition, not an item-only save.
            if ( $frames && $frame['transition'] && $frame['to'] === $to && $frame['from'] !== $to ) {
                foreach ( $frames as &$outer ) {
                    if ( $outer['transition'] ) { $outer['from'] = $to; }
                }
                unset( $outer );
                $this->wc_save_frames[$order] = $frames;
            }
            // REST create saves the order before calculate_totals and final status.
            // Remember only the new candidate until the real REST insert hook.
            if ( $this->wc_rest_creating && isset( $this->wc_rest_creating[$order] ) ) {
                if ( $frame['new'] ) { $this->wc_rest_new_ids[$id] = true; }
                return;
            }
            if ( isset( $this->wc_rest_new_ids[$id] ) ) { return; }
            if ( $frame['new'] ) {
                if ( $this->is_wc_new_notifications_enabled() ) {
                    $this->submit_wc_event( $order, null, $to, null );
                }
                // Creation (including checkout-draft exit) never becomes a
                // status event just because new-order notifications are off.
                return;
            }
            // Only a completed CRUD save with a real transition is authoritative.
            // A replay of woocommerce_order_status_changed alone cannot create a job.
            if ( $this->wc_status_notifications_enabled() && $frame['transition'] &&
                $frame['from'] !== $to && $frame['to'] === $to &&
                $this->is_regular_order_status( $frame['from'] ) ) {
                $this->submit_wc_event( $order, $frame['from'], $to, $frame['occurrence'] );
            }
        } catch ( Throwable $error ) {
            $this->record_delivery_error( 'metadata' );
        }
    }

    public function on_rest_order_pre_insert( $order, $request, $creating ) {
        if ( $creating && $this->is_regular_order( $order ) ) {
            $this->wc_rest_creating ??= new WeakMap();
            $this->wc_rest_creating[$order] = true;
        }
        return $order;
    }

    public function on_rest_order_inserted( $order, $request, $creating ): void {
        if ( ! $creating || ! $this->is_regular_order( $order ) ) { return; }
        $id = (int) $order->get_id();
        if ( ! isset( $this->wc_rest_new_ids[$id] ) ) { return; }
        unset( $this->wc_rest_new_ids[$id] );
        try {
            $to = (string) $order->get_status( 'edit' );
            if ( $this->is_wc_new_notifications_enabled() && $this->is_regular_order_status( $to ) ) {
                $this->submit_wc_event( $order, null, $to, null );
            }
        } catch ( Throwable $error ) {
            $this->record_delivery_error( 'metadata' );
        }
    }

    /** Read a separate WC object so force-reading metadata cannot erase caller changes. */
    private function fresh_wc_order( int $id ) {
        if ( ! function_exists( 'wc_get_order' ) ) { return null; }
        $order = wc_get_order( $id );
        if ( ! $this->is_regular_order( $order ) ) { return null; }
        $order = new WC_Order( $id );
        $order->read_meta_data( true );
        return $order;
    }

    /** Accepted is not delivered. The durable event key is the admission fence. */
    private function record_wc_new_metadata( int $id, bool $delivered ): void {
        try {
            if ( ! C0DX_TGNotify_Queue_Schema::transaction_boundary() ) {
                $this->record_delivery_error( 'metadata' );
                return;
            }
            $order = $this->fresh_wc_order( $id );
            if ( ! $order ) { $this->record_delivery_error( 'metadata' ); return; }
            $changed = false;
            if ( ! $order->get_meta( '_tgnotify_new_event', true ) ) {
                $order->update_meta_data( '_tgnotify_new_event', 1 );
                $changed = true;
            }
            if ( $delivered && ! $order->get_meta( '_tgnotify_sent', true ) ) {
                $order->update_meta_data( '_tgnotify_sent', 1 );
                $changed = true;
            }
            if ( $changed ) {
                $order->save_meta_data();
                $verified = $this->fresh_wc_order( $id );
                if ( ! $verified || ! $verified->get_meta( '_tgnotify_new_event', true ) ||
                    ( $delivered && ! $verified->get_meta( '_tgnotify_sent', true ) ) ) {
                    $this->record_delivery_error( 'metadata' );
                }
            }
        } catch ( Throwable $error ) {
            $this->record_delivery_error( 'metadata' );
        }
    }

    private function get_order_edit_url( $order ): string {
        if ( $order instanceof WC_Order ) {
            if ( method_exists( $order, 'get_edit_order_url' ) ) {
                $url = $order->get_edit_order_url();
                if ( is_string( $url ) && '' !== $url ) {
                    return $url;
                }
            }

            return admin_url( 'post.php?post=' . $order->get_id() . '&action=edit' );
        }

        return admin_url( 'edit.php?post_type=shop_order' );
    }

    /** Existing status-code placeholders remain unchanged; new text follows site locale. */
    private function wc_event_template_placeholders( ?string $from_status, string $to_status, string $note, string $parse_mode ): array {
        $title = $this->with_site_locale( static fn() => null === $from_status
            ? __( 'New order', 'tgnotify' )
            : __( 'Order status changed', 'tgnotify' ) );
        $status = $this->with_site_locale( static fn() => function_exists( 'wc_get_order_status_name' )
            ? (string) wc_get_order_status_name( $to_status )
            : $to_status );
        return [
            '{event_title}' => $this->prepare_text_for_parse_mode( $title, $parse_mode ),
            '{status}' => $this->prepare_text_for_parse_mode( $status, $parse_mode ),
            '{customer_note}' => $this->prepare_text_for_parse_mode( $note, $parse_mode ),
        ];
    }

    private function submit_wc_event( WC_Order $order, ?string $from_status, string $to_status, ?string $occurrence ): void {
        $id = (int) $order->get_id();
        $new = null === $from_status;
        if ( $new ) {
            $fresh = $this->fresh_wc_order( $id );
            if ( ! $fresh ) { $this->record_delivery_error( 'metadata' ); return; }
            if ( $fresh->get_meta( '_tgnotify_new_event', true ) || $fresh->get_meta( '_tgnotify_sent', true ) ) { return; }
        }

        $items_arr = [];
        foreach ( $order->get_items() as $item ) {
            $qty = method_exists( $item, 'get_quantity' ) ? $item->get_quantity() : 1;
            $name = method_exists( $item, 'get_name' ) ? $item->get_name() : '';
            $items_arr[] = "{$qty} × {$name}";
        }
        $items_text_raw = implode( "\n", $items_arr );

        $order_total_formatted = $order->get_formatted_order_total();
        $order_total_plain = wp_strip_all_tags( $order_total_formatted );
        $order_total_plain = str_replace( [ '&nbsp;', '&#160;', "\u{00A0}" ], ' ', $order_total_plain );
        $order_total = $this->normalize_plain_text( $order_total_plain );

        $parse_mode = get_option( $this->option_prefix . 'parse_mode', 'HTML' );
        if ( ! in_array( $parse_mode, [ 'HTML', 'MarkdownV2' ], true ) ) {
            $parse_mode = 'HTML';
        }

        $raw_customer = trim( (string) $order->get_formatted_billing_full_name() ?: ( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ) );
        $raw_phone = $order->get_billing_phone();
        $raw_email = $order->get_billing_email();
        $order_link_raw = $this->get_order_edit_url( $order );

        $customer_name = $this->prepare_text_for_parse_mode( $raw_customer, $parse_mode );
        $phone = $this->prepare_text_for_parse_mode( $raw_phone, $parse_mode );
        $email = $this->prepare_text_for_parse_mode( $raw_email, $parse_mode );
        $total = $this->prepare_text_for_parse_mode( $order_total, $parse_mode );
        $items_text = $this->prepare_text_for_parse_mode( $items_text_raw, $parse_mode );
        $order_link = $this->prepare_url_for_parse_mode( $order_link_raw, $parse_mode );
        $to_status_prepared = $this->prepare_text_for_parse_mode( $to_status, $parse_mode );

        $placeholders = [
            '{order_id}'      => $order->get_id(),
            '{from_status}'   => $this->prepare_text_for_parse_mode( $from_status ?? '', $parse_mode ),
            '{to_status}'     => $to_status_prepared,
            '{customer_name}' => $customer_name,
            '{phone}'         => $phone,
            '{email}'         => $email,
            '{total}'         => $total,
            '{items}'         => $items_text,
            '{order_link}'    => $order_link,
        ] + $this->wc_event_template_placeholders( $from_status, $to_status, (string) $order->get_customer_note(), $parse_mode );

        $template = get_option( $this->option_prefix . 'order_template' );
        if ( ! is_string( $template ) || '' === $template ) {
            $template = $this->get_default_order_template( $parse_mode );
        }

        $message = strtr( $template, $placeholders );
        $message = $this->apply_filters_safely( 'tgnotify_order_message', $message, $order );
        if ( ! is_string( $message ) ) { $this->record_delivery_error( 'filter' ); return; }


        $context = [
            'order_id' => $id,
            'from_status' => $from_status,
            'to_status' => $to_status,
        ];
        $key = $new ? hash( 'sha256', 'tgnotify:wc:new:' . $id ) :
            hash( 'sha256', 'tgnotify:wc:status:' . $id . ':' . $occurrence );
        $this->send_message_to_configured_chats( $message, $context, 'wc', $new ? 'new' : 'status', $key );
    }
}
