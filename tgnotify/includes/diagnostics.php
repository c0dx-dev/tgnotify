<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait C0DX_TGNotify_Diagnostics {
    private function debug_log( string $text ) {
        try {
            $entries = get_transient( $this->debug_transient_key );
            if ( ! is_array( $entries ) ) {
                $entries = [];
            }
            $stamp = gmdate( 'd-m-Y H:i:s' );
            array_unshift( $entries, "{$stamp} - {$text}" );
            $entries = array_slice( $entries, 0, 50 );
            $payload = implode( "\n", $entries );
            if ( strlen( $payload ) > 5000 ) {
                $payload = substr( $payload, 0, 5000 );
                $entries = explode( "\n", $payload );
            }
            set_transient( $this->debug_transient_key, $entries, $this->debug_storage_ttl );
        } catch ( Throwable $e ) {
            // ignore
        }
    }

    private function clear_debug_log(): void {
        delete_transient( $this->debug_transient_key );
    }

    private function get_debug_log(): string {
        $entries = get_transient( $this->debug_transient_key );
        if ( is_array( $entries ) ) {
            return implode( "\n", $entries );
        }
        $legacy = get_option( $this->option_prefix . 'last_debug', '' );
        if ( $legacy ) {
            $normalized = explode( "\n", str_replace( "\r", '', $legacy ) );
            $normalized = array_slice( array_filter( $normalized ), 0, 50 );
            set_transient( $this->debug_transient_key, $normalized, $this->debug_storage_ttl );
            delete_option( $this->option_prefix . 'last_debug' );
            return implode( "\n", $normalized );
        }
        return '';
    }
}
