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

    /** Exact CF7 names take precedence; keep only unambiguous legacy aliases. */
    private function format_cf7_message( string $template, string $title, array $fields, string $parse_mode ): string {
        $map = [ '{form_title}' => $this->prepare_text_for_parse_mode( $title, $parse_mode ) ];
        $lines = [];
        $aliases = [];
        $ambiguous = [];
        foreach ( $fields as $name => $value ) {
            if ( ! is_string( $name ) || '' === $name || str_starts_with( $name, '_' ) || ! is_string( $value ) ) {
                continue;
            }
            $lines[] = $name . ': ' . $value;
            $prepared = $this->prepare_text_for_parse_mode( $value, $parse_mode );
            $map[ '{field_' . $name . '}' ] = $prepared;
            $alias = sanitize_key( $name );
            if ( '' !== $alias ) {
                $key = '{field_' . $alias . '}';
                if ( array_key_exists( $key, $aliases ) ) { $ambiguous[$key] = true; }
                $aliases[$key] = $prepared;
            }
        }
        foreach ( $aliases as $key => $value ) {
            if ( ! isset( $ambiguous[$key] ) && ! array_key_exists( $key, $map ) ) {
                $map[$key] = $value;
            }
        }
        $map['{all_fields}'] = $this->prepare_text_for_parse_mode( implode( "\r\n", $lines ), $parse_mode );
        // strtr(array) never rescans replacement text.
        return strtr( $template, $map );
    }

    private function apply_filters_safely( string $tag, string $value, ...$args ): ?string {
        if ( ! has_filter( $tag ) ) {
            return $value;
        }

        try {
            $filtered = apply_filters( $tag, $value, ...$args );
            if ( ! is_string( $filtered ) ) {
                $this->record_delivery_error( 'filter' );
                return null;
            }
            return $filtered;
        } catch ( TypeError $e ) {
            $this->record_delivery_error( 'filter' );
        } catch ( Throwable $e ) {
            $this->record_delivery_error( 'filter' );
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
