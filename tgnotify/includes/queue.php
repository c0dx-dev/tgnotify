<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait C0DX_TGNotify_Queue {
    public function handle_clear_queue() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Нет доступа' );
        }

        check_admin_referer( 'tgnotify_clear_queue', 'tgnotify_clear_queue_nonce' );

        $deleted_queue = delete_transient( $this->queue_transient_key );
        $deleted_lock  = delete_transient( $this->queue_lock_transient_key );

        if ( $deleted_queue || $deleted_lock ) {
            $this->set_admin_notice( __( 'Очередь сообщений очищена.', 'tgnotify' ), 'success' );
        } else {
            $this->set_admin_notice( __( 'Очередь уже пуста.', 'tgnotify' ), 'info' );
        }

        wp_safe_redirect( $this->get_settings_page_url() );
        exit;
    }

    private function enqueue_message( array $chats, string $text, string $parse_mode, array $context = [] ) {
        $queue = $this->get_queue();
        $now = time();

        $queue = array_filter( $queue, function( $job ) use ( $now ) {
            return isset( $job['created'] ) && ( $now - (int) $job['created'] ) < $this->queue_job_ttl;
        } );

        if ( count( $queue ) >= $this->queue_limit ) {
            return new WP_Error( 'tgnotify_queue_full', __( 'Очередь отправки переполнена.', 'tgnotify' ) );
        }

        $queue[] = [
            'chats'        => $chats,
            'text'         => $text,
            'parse_mode'   => $parse_mode,
            'attempts'     => 0,
            'created'      => $now,
            'next_attempt' => $now,
            'context'      => $context,
        ];

        $this->set_queue( $queue );
        $this->schedule_queue_processing( $now + 5, 'enqueue' );

        return [
            'queued'     => true,
            'chat_count' => count( $chats ),
        ];
    }

    public function process_message_queue() {
        if ( ! $this->acquire_queue_lock() ) {
            return;
        }

        $queue = $this->get_queue();
        if ( empty( $queue ) ) {
            $this->release_queue_lock();
            return;
        }

        $now = time();
        $new_queue = [];
        $next_run_timestamp = null;

        foreach ( $queue as $job ) {
            if ( ! isset( $job['chats'], $job['text'], $job['parse_mode'] ) ) {
                continue;
            }

            $job['attempts'] = isset( $job['attempts'] ) && is_int( $job['attempts'] ) ? $job['attempts'] : 0;
            $job['created'] = isset( $job['created'] ) ? (int) $job['created'] : $now;
            $job['next_attempt'] = isset( $job['next_attempt'] ) ? (int) $job['next_attempt'] : $now;

            if ( ( $now - $job['created'] ) > $this->queue_job_ttl ) {
                $this->debug_log( 'process_queue drop: ttl exceeded' );
                continue;
            }

            if ( $job['attempts'] >= 3 ) {
                $this->debug_log( 'process_queue drop: max attempts reached' );
                continue;
            }

            if ( $job['next_attempt'] > $now ) {
                $new_queue[] = $job;
                $next_run_timestamp = is_null( $next_run_timestamp ) ? $job['next_attempt'] : min( $next_run_timestamp, $job['next_attempt'] );
                continue;
            }

            $res = $this->do_send( $job['chats'], $job['text'], $job['parse_mode'], true );
            if ( is_wp_error( $res ) ) {
                $error_data = $res->get_error_data();
                if ( is_array( $error_data ) && ! empty( $error_data['failed_chats'] ) && is_array( $error_data['failed_chats'] ) ) {
                    $job['chats'] = array_values( array_unique( array_filter( array_map( 'strval', $error_data['failed_chats'] ) ) ) );
                }

                $job['attempts']++;
                $job['next_attempt'] = $now + $this->get_queue_retry_delay( $job['attempts'] );
                $new_queue[] = $job;
                $next_run_timestamp = is_null( $next_run_timestamp ) ? $job['next_attempt'] : min( $next_run_timestamp, $job['next_attempt'] );
                update_option( $this->option_prefix . 'last_error', $res->get_error_message() );
                $this->debug_log( 'process_queue retry: ' . $res->get_error_message() );
                continue;
            }

            $this->finalize_queued_job( $job );
        }

        $this->set_queue( $new_queue );
        $this->release_queue_lock();

        if ( ! empty( $new_queue ) ) {
            if ( is_null( $next_run_timestamp ) ) {
                $next_run_timestamp = $now + $this->get_queue_retry_delay( 1 );
            }
            $this->schedule_queue_processing( $next_run_timestamp, 'process' );
        }
    }

    private function acquire_queue_lock(): bool {
        if ( get_transient( $this->queue_lock_transient_key ) ) {
            return false;
        }
        set_transient( $this->queue_lock_transient_key, 1, $this->queue_lock_ttl );
        return true;
    }

    private function release_queue_lock(): void {
        delete_transient( $this->queue_lock_transient_key );
    }

    private function schedule_queue_processing( int $timestamp, string $context = '' ) {
        $existing = wp_next_scheduled( 'tgnotify_send_queued_messages' );
        if ( ! $existing || $existing > $timestamp ) {
            wp_schedule_single_event( $timestamp, 'tgnotify_send_queued_messages' );
            $this->debug_log( 'queue scheduled (' . $context . ') at ' . gmdate( 'c', $timestamp ) );
        }
    }

    private function get_queue(): array {
        $queue = get_transient( $this->queue_transient_key );
        if ( ! is_array( $queue ) ) {
            $queue = [];
        }
        return $queue;
    }

    private function set_queue( array $queue ): void {
        if ( empty( $queue ) ) {
            delete_transient( $this->queue_transient_key );
            return;
        }
        set_transient( $this->queue_transient_key, $queue, $this->queue_storage_ttl );
    }

    private function get_queue_retry_delay( int $attempt ): int {
        $attempt = max( 1, $attempt );
        return min( 300, 30 * $attempt );
    }

    private function get_queue_status_overview(): array {
        $queue = $this->get_queue();
        $count = count( $queue );
        $now = time();
        $earliest_attempt = null;

        foreach ( $queue as $job ) {
            if ( ! isset( $job['next_attempt'] ) ) {
                $earliest_attempt = $now;
                break;
            }

            $attempt_time = (int) $job['next_attempt'];
            if ( $attempt_time <= 0 ) {
                $attempt_time = $now;
            }

            if ( is_null( $earliest_attempt ) || $attempt_time < $earliest_attempt ) {
                $earliest_attempt = $attempt_time;
            }
        }

        $scheduled = wp_next_scheduled( 'tgnotify_send_queued_messages' );

        return [
            'count'            => $count,
            'earliest_attempt' => $earliest_attempt,
            'scheduled'        => $scheduled ? (int) $scheduled : null,
        ];
    }
}
