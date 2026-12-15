<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait C0DX_TGNotify_Formatter {
    private function normalize_plain_text( string $text ): string {
        $decoded = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $stripped = wp_strip_all_tags( $decoded );
        return preg_replace( '/\s+/u', ' ', trim( $stripped ) );
    }
    private function prepare_text_for_parse_mode( string $text, string $parse_mode ): string {
        if ( 'MarkdownV2' === $parse_mode ) {
            return $this->escape_markdown_v2( sanitize_textarea_field( $text ) );
        }

        return esc_html( $text );
    }

    private function prepare_url_for_parse_mode( string $url, string $parse_mode ): string {
        if ( 'MarkdownV2' === $parse_mode ) {
            $sanitized = esc_url_raw( $url );
            return $this->escape_markdown_v2( (string) $sanitized );
        }

        return esc_url( $url );
    }

    private function apply_filters_safely( string $tag, $value, ...$args ) {
        if ( ! has_filter( $tag ) ) {
            return $value;
        }

        try {
            return apply_filters( $tag, $value, ...$args );
        } catch ( TypeError $e ) {
            $this->debug_log( sprintf( '%s TypeError: %s', $tag, $e->getMessage() ) );
        } catch ( Throwable $e ) {
            $this->debug_log( sprintf( '%s exception: %s', $tag, $e->getMessage() ) );
        }

        return $value;
    }

    private function escape_markdown_v2( string $text ): string {
        return strtr( $text, [
            '\\' => '\\\\',
            '_'  => '\_',
            '*'  => '\*',
            '['  => '\[',
            ']'  => '\]',
            '('  => '\(',
            ')'  => '\)',
            '~'  => '\~',
            '`'  => '\`',
            '>'  => '\>',
            '#'  => '\#',
            '+'  => '\+',
            '-'  => '\-',
            '='  => '\=',
            '|'  => '\|',
            '{'  => '\{',
            '}'  => '\}',
            '.'  => '\.',
            '!'  => '\!',
        ] );
    }
}
