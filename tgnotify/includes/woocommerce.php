<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait C0DX_TGNotify_WooCommerce {
    private function resolve_order( int $order_id, $order = null ) {
        if ( $order instanceof WC_Order ) {
            return $order;
        }

        if ( ! function_exists( 'wc_get_order' ) ) {
            return null;
        }

        $resolved = wc_get_order( $order_id );
        return $resolved instanceof WC_Order ? $resolved : null;
    }

    private function get_order_meta_value( $order, string $key ) {
        if ( $order instanceof WC_Order ) {
            return $order->get_meta( $key, true );
        }

        return get_post_meta( (int) $order, $key, true );
    }

    private function update_order_meta_value( $order, string $key, $value ): void {
        if ( $order instanceof WC_Order ) {
            $order->update_meta_data( $key, $value );
            $order->save_meta_data();
            return;
        }

        update_post_meta( (int) $order, $key, $value );
    }

    private function delete_order_meta_value( $order, string $key ): void {
        if ( $order instanceof WC_Order ) {
            $order->delete_meta_data( $key );
            $order->save_meta_data();
            return;
        }

        delete_post_meta( (int) $order, $key );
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

    private function build_order_queue_context( WC_Order $order, string $to_status, ?string $from_status, bool $is_new_order ): array {
        return [
            'type'         => 'order',
            'order_id'     => (int) $order->get_id(),
            'to_status'    => $to_status,
            'from_status'  => $from_status,
            'is_new_order' => $is_new_order,
        ];
    }

    private function finalize_order_notification( WC_Order $order, string $to_status, ?string $from_status, bool $is_new_order ): void {
        $this->mark_sent_for_status( (int) $order->get_id(), $to_status, $from_status, $order );

        if ( $is_new_order ) {
            $this->update_order_meta_value( $order, '_tgnotify_sent', 1 );
            $this->update_order_meta_value( $order, '_tgnotify_skip_once_status', $to_status );

            if ( 'pending' === $to_status ) {
                $this->update_order_meta_value( $order, '_tgnotify_skip_processing_once', 1 );
            }
            return;
        }

        if ( 'pending' === $to_status ) {
            $this->update_order_meta_value( $order, '_tgnotify_skip_processing_once', 1 );
            $this->update_order_meta_value( $order, '_tgnotify_skip_once_status', 'pending' );
        }
    }

    private function finalize_queued_job( array $job ): void {
        $context = isset( $job['context'] ) && is_array( $job['context'] ) ? $job['context'] : [];
        if ( 'order' !== ( $context['type'] ?? '' ) ) {
            return;
        }

        $order_id = isset( $context['order_id'] ) ? absint( $context['order_id'] ) : 0;
        $to_status = isset( $context['to_status'] ) ? sanitize_key( $context['to_status'] ) : '';
        $from_status = isset( $context['from_status'] ) && null !== $context['from_status']
            ? sanitize_key( $context['from_status'] )
            : null;
        $is_new_order = ! empty( $context['is_new_order'] );

        if ( $order_id <= 0 || '' === $to_status ) {
            return;
        }

        $order = $this->resolve_order( $order_id );
        if ( ! $order ) {
            $this->debug_log( "finalize_queued_job: заказ {$order_id} не найден" );
            return;
        }

        $this->finalize_order_notification( $order, $to_status, $from_status, $is_new_order );
    }

    public function on_order_status_changed( $order_id, $from_status, $to_status, $order ) {
        if ( ! $this->is_wc_notifications_enabled() ) {
            return;
        }

        $this->debug_log( "on_order_status_changed called: order_id={$order_id}, from={$from_status}, to={$to_status}" );

        $order = $this->resolve_order( (int) $order_id, $order );
        if ( ! $order ) {
            return;
        }

        $skip_once = $this->get_order_meta_value( $order, '_tgnotify_skip_once_status' );
        if ( $skip_once && $skip_once === $to_status ) {
            $this->delete_order_meta_value( $order, '_tgnotify_skip_once_status' );
            $this->debug_log( "on_order_status_changed: пропускаем статус {$to_status} по флагу skip_once" );
            return;
        }

        if ( 'pending' === $from_status && 'processing' === $to_status ) {
            $skip_processing = $this->get_order_meta_value( $order, '_tgnotify_skip_processing_once' );
            if ( $skip_processing ) {
                $this->delete_order_meta_value( $order, '_tgnotify_skip_processing_once' );
                $this->debug_log( "on_order_status_changed: пропускаем переход pending → processing для заказа {$order_id}" );
                return;
            }
        }

        if ( $this->has_sent_for_status( (int) $order_id, (string) $to_status, (string) $from_status, $order ) ) {
            $this->debug_log( "on_order_status_changed: уже отправлено для заказа {$order_id} ({$from_status} → {$to_status})" );
            return;
        }

        $items_text_arr = [];
        foreach ( $order->get_items() as $item ) {
            $qty = $item->get_quantity();
            $name = wp_strip_all_tags( $item->get_name() );
            $items_text_arr[] = $qty . ' × ' . $name;
        }
        $items_text = implode( "\n", $items_text_arr );

        $customer_name = trim( (string) $order->get_formatted_billing_full_name() ?: ( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ) );
        $email = $order->get_billing_email();
        $phone = $order->get_billing_phone();

        $raw_total = (float) $order->get_total();
        $currency = method_exists( $order, 'get_currency' ) ? $order->get_currency() : get_woocommerce_currency();
        $total_html = wc_price( $raw_total, [ 'currency' => $currency ] );
        $total_plain = wp_strip_all_tags( $total_html );
        $total_plain = str_replace( [ '&nbsp;', '&#160;', "\u{00A0}" ], ' ', $total_plain );
        $total = $this->normalize_plain_text( $total_plain );
        $order_link = $this->get_order_edit_url( $order );

        $parse_mode = get_option( $this->option_prefix . 'parse_mode', 'HTML' );
        if ( ! in_array( $parse_mode, [ 'HTML', 'MarkdownV2' ], true ) ) {
            $parse_mode = 'HTML';
        }

        $customer_name = $this->prepare_text_for_parse_mode( $customer_name, $parse_mode );
        $email = $this->prepare_text_for_parse_mode( $email, $parse_mode );
        $phone = $this->prepare_text_for_parse_mode( $phone, $parse_mode );
        $total = $this->prepare_text_for_parse_mode( $total, $parse_mode );
        $items_text = $this->prepare_text_for_parse_mode( $items_text, $parse_mode );
        $order_link = $this->prepare_url_for_parse_mode( $order_link, $parse_mode );
        $from_status_prepared = $this->prepare_text_for_parse_mode( (string) $from_status, $parse_mode );
        $to_status_prepared = $this->prepare_text_for_parse_mode( (string) $to_status, $parse_mode );

        $template = get_option( $this->option_prefix . 'order_template' );
        if ( ! $template ) {
            $template = $this->get_default_order_template();
        }

        $placeholders = [
            '{order_id}'      => $order->get_id(),
            '{from_status}'   => $from_status_prepared,
            '{to_status}'     => $to_status_prepared,
            '{customer_name}' => $customer_name,
            '{phone}'         => $phone,
            '{email}'         => $email,
            '{total}'         => $total,
            '{items}'         => $items_text,
            '{order_link}'    => $order_link,
        ];

        $message = strtr( $template, $placeholders );
        $message = $this->apply_filters_safely( 'tgnotify_order_message', $message, $order );

        $context = $this->build_order_queue_context( $order, (string) $to_status, (string) $from_status, false );
        $res = $this->send_message_to_configured_chats( $message, $context );

        if ( is_wp_error( $res ) ) {
            $this->debug_log( "on_order_status_changed: ошибка отправки для заказа {$order_id}: " . $res->get_error_message() );
            return;
        }

        if ( empty( $res['queued'] ) ) {
            $this->finalize_order_notification( $order, (string) $to_status, (string) $from_status, false );
        }
    }

    public function on_order_created_fallback( $order_id, $arg2 = null, $arg3 = null ) {
        if ( ! $this->is_wc_notifications_enabled() ) {
            return;
        }

        $order = $this->resolve_order( (int) $order_id );
        if ( ! $order ) {
            $this->debug_log( "on_order_created_fallback: не удалось получить WC_Order для ID {$order_id}" );
            return;
        }

        $to_status = (string) $order->get_status();
        if ( $this->has_sent_for_status( (int) $order->get_id(), $to_status, null, $order ) ) {
            $this->debug_log( "on_order_created_fallback: уже отправлено для заказа {$order->get_id()} (to_status={$to_status})" );
            return;
        }

        $this->debug_log( "on_order_created_fallback called: order_id={$order->get_id()}, status={$to_status}" );

        if ( $this->get_order_meta_value( $order, '_tgnotify_sent' ) ) {
            $this->debug_log( "on_order_created_fallback: уже отправлено для заказа {$order->get_id()}" );
            return;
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
            '{from_status}'   => '',
            '{to_status}'     => $to_status_prepared,
            '{customer_name}' => $customer_name,
            '{phone}'         => $phone,
            '{email}'         => $email,
            '{total}'         => $total,
            '{items}'         => $items_text,
            '{order_link}'    => $order_link,
        ];

        $template = get_option( $this->option_prefix . 'order_template' );
        if ( ! $template ) {
            $template = $this->get_default_order_template();
        }

        $message = strtr( $template, $placeholders );
        $message = $this->apply_filters_safely( 'tgnotify_order_message', $message, $order );

        $context = $this->build_order_queue_context( $order, $to_status, null, true );
        $res = $this->send_message_to_configured_chats( $message, $context );

        if ( is_wp_error( $res ) ) {
            $this->debug_log( "on_order_created_fallback: ошибка отправки для заказа {$order->get_id()}: " . $res->get_error_message() );
            return;
        }

        if ( empty( $res['queued'] ) ) {
            $this->finalize_order_notification( $order, $to_status, null, true );
        }

        $this->debug_log( "on_order_created_fallback: уведомление принято к отправке для заказа {$order->get_id()}" );
    }

    private function build_status_key( string $to_status ): string {
        return 'status:' . sanitize_key( $to_status );
    }

    /**
     * Checks if a notification has already been sent for the order and status.
     */
    private function has_sent_for_status( int $order_id, string $to_status, ?string $from_status = null, $order = null ): bool {
        $order = $this->resolve_order( $order_id, $order );
        $storage = $order ?: $order_id;

        $sent = $this->get_order_meta_value( $storage, '_tgnotify_sent_statuses' );
        if ( ! is_array( $sent ) ) {
            $sent = [];
        }

        $normalized_key = $this->build_status_key( $to_status );
        if ( in_array( $normalized_key, $sent, true ) ) {
            return true;
        }

        $needs_upgrade = false;
        foreach ( $sent as $idx => $stored_key ) {
            if ( $stored_key === $to_status ) {
                unset( $sent[ $idx ] );
                $needs_upgrade = true;
                continue;
            }

            if ( is_string( $stored_key ) && false !== strpos( $stored_key, ':' ) ) {
                [ $stored_to ] = explode( ':', $stored_key, 2 );
                if ( $stored_to === $to_status ) {
                    unset( $sent[ $idx ] );
                    $needs_upgrade = true;
                }
            }
        }

        if ( $needs_upgrade ) {
            $sent[] = $normalized_key;
            $sent = array_values( array_unique( $sent ) );
            $this->update_order_meta_value( $storage, '_tgnotify_sent_statuses', $sent );
            return true;
        }

        return false;
    }

    private function mark_sent_for_status( int $order_id, string $to_status, ?string $from_status = null, $order = null ): void {
        $order = $this->resolve_order( $order_id, $order );
        $storage = $order ?: $order_id;

        $sent = $this->get_order_meta_value( $storage, '_tgnotify_sent_statuses' );
        if ( ! is_array( $sent ) ) {
            $sent = [];
        }

        $normalized_key = $this->build_status_key( $to_status );

        foreach ( $sent as $idx => $stored_key ) {
            if ( $stored_key === $to_status ) {
                unset( $sent[ $idx ] );
                continue;
            }

            if ( is_string( $stored_key ) && false !== strpos( $stored_key, ':' ) ) {
                [ $stored_to ] = explode( ':', $stored_key, 2 );
                if ( $stored_to === $to_status ) {
                    unset( $sent[ $idx ] );
                }
            }
        }

        if ( ! in_array( $normalized_key, $sent, true ) ) {
            $sent[] = $normalized_key;
            $sent = array_values( array_unique( $sent ) );
            $this->update_order_meta_value( $storage, '_tgnotify_sent_statuses', $sent );
        }
    }
}
