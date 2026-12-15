<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait C0DX_TGNotify_Transport {
    private function do_send( array $chats, string $text, string $parse_mode, bool $blocking = true ) {
        $token = get_option( $this->option_prefix . 'bot_token' );
        if ( defined( 'TGNOTIFY_BOT_TOKEN' ) && TGNOTIFY_BOT_TOKEN ) {
            $token = TGNOTIFY_BOT_TOKEN;
        }

        if ( empty( $token ) ) {
            return new WP_Error( 'tgnotify_no_token', __( 'Bot token not configured', 'tgnotify' ) );
        }

        $sent = 0;
        $failed_chats = [];
        $errors = [];

        foreach ( $chats as $chat ) {
            $chat = trim( (string) $chat );
            if ( '' === $chat ) {
                continue;
            }

            $url = 'https://api.telegram.org/bot' . rawurlencode( $token ) . '/sendMessage';
            $body = [
                'chat_id'                  => $chat,
                'text'                     => $text,
                'parse_mode'               => $parse_mode,
                'disable_web_page_preview' => true,
            ];
            $args = [
                'headers'  => [ 'Content-Type' => 'application/json; charset=utf-8' ],
                'body'     => wp_json_encode( $body ),
                'timeout'  => 15,
                'blocking' => $blocking,
            ];

            $response = wp_remote_post( $url, $args );

            if ( is_wp_error( $response ) ) {
                $message = 'HTTP error: ' . $response->get_error_message();
                $failed_chats[] = $chat;
                $errors[] = "{$chat}: {$message}";
                $this->debug_log( "do_send error: {$message} (chat={$chat})" );
                continue;
            }

            if ( true === $response && ! $blocking ) {
                $sent++;
                $this->debug_log( "do_send non-blocking request queued: chat={$chat}" );
                continue;
            }

            $code = (int) wp_remote_retrieve_response_code( $response );
            $response_body = wp_remote_retrieve_body( $response );
            $decoded = json_decode( $response_body, true );

            if ( 200 !== $code || ! is_array( $decoded ) || empty( $decoded['ok'] ) ) {
                $description = is_array( $decoded ) && isset( $decoded['description'] )
                    ? sanitize_text_field( $decoded['description'] )
                    : sprintf( 'HTTP %d', $code );

                $failed_chats[] = $chat;
                $errors[] = "{$chat}: {$description}";
                $this->debug_log( "do_send api_error: chat={$chat}, {$description}" );
                continue;
            }

            $sent++;
            $this->debug_log( "do_send success: chat={$chat}, http={$code}" );
        }

        if ( ! empty( $failed_chats ) ) {
            $message = sprintf(
                /* translators: %s: one or more Telegram delivery errors */
                __( 'Telegram delivery failed: %s', 'tgnotify' ),
                implode( '; ', $errors )
            );
            update_option( $this->option_prefix . 'last_error', $message );

            return new WP_Error(
                'tgnotify_send_failed',
                $message,
                [
                    'failed_chats' => array_values( array_unique( $failed_chats ) ),
                    'sent'         => $sent,
                ]
            );
        }

        delete_option( $this->option_prefix . 'last_error' );
        if ( $blocking ) {
            $this->clear_debug_log();
        }

        return [ 'sent' => $sent ];
    }

    private function send_message_to_configured_chats( string $message, array $context = [] ) {
        $chats = $this->get_configured_chat_ids();
        if ( empty( $chats ) ) {
            return new WP_Error( 'tgnotify_no_chat', __( 'Chat ID(s) not configured', 'tgnotify' ) );
        }

        $parse_mode = get_option( $this->option_prefix . 'parse_mode' );
        if ( ! in_array( $parse_mode, [ 'HTML', 'MarkdownV2' ], true ) ) {
            $parse_mode = 'HTML';
        }

        // When HTML is selected, sanitize the message with wp_kses to keep only safe tags accepted by Telegram.
        if ( 'HTML' === $parse_mode ) {
            $allowed_tags = [
                'b' => [],
                'strong' => [],
                'i' => [],
                'em' => [],
                'u' => [],
                'code' => [],
                'pre' => [],
                'a' => [ 'href' => [] ],
                'br' => [],
            ];
            $message = wp_kses( $message, $allowed_tags );
        }

        $message = $this->apply_filters_safely( 'tgnotify_final_message', $message );

        $send_async = get_option( $this->option_prefix . 'send_async' );
        $send_async = $send_async ? true : false;

        if ( $send_async ) {
            return $this->enqueue_message( $chats, $message, $parse_mode, $context );
        }

        return $this->do_send( $chats, $message, $parse_mode, true );
    }
}
