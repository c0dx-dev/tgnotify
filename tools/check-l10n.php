<?php
// Development-only consistency checks for the currently supported singular gettext catalog.
// WP-CLI i18n commands may be used for external extraction/compilation; no runtime tooling.
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
$regenerate = in_array( '--regenerate', $argv, true );
$arguments = array_values( array_filter( array_slice( $argv, 1 ), static fn( $arg ) => '--regenerate' !== $arg ) );
$root = rtrim( $arguments[0] ?? __DIR__ . '/../tgnotify', '/\\' );
function need( bool $ok, string $message ): void {
    if ( ! $ok ) { throw new RuntimeException( $message ); }
}
function catalog( string $path ): array {
    $text = file_get_contents( $path );
    need( is_string( $text ), 'Missing catalog: ' . $path );
    // This project's generated catalog uses singular entries, including escaped newlines.
    $entries = [];
    $blocks = preg_split( '/\r?\n\r?\n/', trim( $text ) );
    foreach ( $blocks as $block ) {
        need( 1 === preg_match( '/^msgid ("[^\r\n]*")\r?\nmsgstr ("[^\r\n]*")$/D', $block, $m ), 'Unexpected catalog entry in ' . $path );
        $id = json_decode( $m[1], true, 512, JSON_THROW_ON_ERROR );
        $value = json_decode( $m[2], true, 512, JSON_THROW_ON_ERROR );
        need( is_string( $id ) && is_string( $value ) && ! array_key_exists( $id, $entries ), 'Invalid or duplicate catalog entry' );
        $entries[$id] = $value;
    }
    return $entries;
}
function binary_catalog( string $path ): array {
    $raw = file_get_contents( $path );
    need( is_string( $raw ) && strlen( $raw ) >= 28, 'Missing MO catalog' );
    $head = unpack( 'Vmagic/Vrevision/Vcount/Voriginal/Vtranslated/Vhashsize/Vhashoffset', substr( $raw, 0, 28 ) );
    need( $head['magic'] === 0x950412de && $head['revision'] === 0 && $head['count'] < 10000, 'Invalid MO header' );
    $entries = [];
    for ( $i = 0; $i < $head['count']; ++$i ) {
        $parts = [];
        foreach ( ['original', 'translated'] as $table ) {
            $pos = $head[$table] + 8 * $i;
            need( $pos + 8 <= strlen( $raw ), 'MO table outside file' );
            $entry = unpack( 'Vlength/Voffset', substr( $raw, $pos, 8 ) );
            need( $entry['offset'] + $entry['length'] < strlen( $raw ), 'MO entry outside file' );
            need( "\0" === $raw[$entry['offset'] + $entry['length']], 'MO entry not terminated' );
            $parts[] = substr( $raw, $entry['offset'], $entry['length'] );
        }
        need( ! array_key_exists( $parts[0], $entries ), 'Duplicate MO entry' );
        $entries[$parts[0]] = $parts[1];
    }
    return $entries;
}
function literal( string $value ): string {
    $quote = $value[0];
    $inner = substr( $value, 1, -1 );
    return "'" === $quote ? str_replace( ["\\\\", "\\'"], ["\\", "'"], $inner ) : stripcslashes( $inner );
}
$po = catalog( $root . '/languages/tgnotify-ru_RU.po' );
if ( $regenerate ) {
    ksort( $po, SORT_STRING );
    need( isset( $po[''] ) && preg_match( '/^Plural-Forms: (.+)$/m', $po[''], $plural ), 'Missing plural-form metadata' );
    $php = "<?php\nreturn [\n    'language' => 'ru_RU',\n    'plural-forms' => " . var_export( $plural[1], true ) . ",\n    'messages' => [\n";
    $pot_header = preg_replace( '/^(?:Language|Plural-Forms):[^\n]*\n/m', '', $po[''] );
    $pot_source = 'msgid ""' . "\nmsgstr " . json_encode( $pot_header, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n\n";
    $ids = array_keys( $po );
    $values = array_values( $po );
    $count = count( $ids );
    $table = '';
    $body = '';
    $offset = 28 + 16 * $count;
    foreach ( [ $ids, $values ] as $strings ) {
        foreach ( $strings as $string ) {
            $table .= pack( 'V2', strlen( $string ), $offset );
            $body .= $string . "\0";
            $offset += strlen( $string ) + 1;
        }
    }
    foreach ( $po as $id => $translated ) {
        if ( '' === $id ) { continue; }
        $php .= '        ' . var_export( $id, true ) . ' => ' . var_export( $translated, true ) . ",\n";
        $pot_source .= 'msgid ' . json_encode( $id, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\nmsgstr \"\"\n\n";
    }
    $php .= "    ],\n];\n";
    $mo_bytes = pack( 'V7', 0x950412de, 0, $count, 28, 28 + 8 * $count, 0, 0 ) . $table . $body;
    foreach ( [ 'tgnotify.pot' => rtrim( $pot_source ) . "\n", 'tgnotify-ru_RU.l10n.php' => $php, 'tgnotify-ru_RU.mo' => $mo_bytes ] as $file => $content ) {
        need( strlen( $content ) === file_put_contents( $root . '/languages/' . $file, $content ), 'Unable to regenerate ' . $file );
    }
    echo "Regenerated POT, PHP and MO from Russian PO.\n";
}
$pot = catalog( $root . '/languages/tgnotify.pot' );
$mo = binary_catalog( $root . '/languages/tgnotify-ru_RU.mo' );
need( $po === $mo, 'PO and MO catalogs differ' );
unset( $po[''], $pot[''] );
need( array_keys( $po ) === array_keys( $pot ), 'POT and PO source entries differ' );
need( ! array_filter( $pot, static fn( $v ) => '' !== $v ), 'POT must contain untranslated entries' );
$php = require $root . '/languages/tgnotify-ru_RU.l10n.php';
need( $po === $php['messages'] && 'ru_RU' === $php['language'], 'PO and PHP catalogs differ' );
$used = [];
$files = array_merge( glob( $root . '/*.php' ), glob( $root . '/includes/*.php' ), glob( $root . '/views/*.php' ) );
$names = ['__', 'esc_html__', 'esc_attr__', 'esc_html_e', 'esc_attr_e', '_e'];
foreach ( $files as $file ) {
    $tokens = array_values( array_filter( token_get_all( file_get_contents( $file ) ), static fn( $t ) => ! is_array( $t ) || ! in_array( $t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true ) ) );
    for ( $i = 0; $i < count( $tokens ); ++$i ) {
        $t = $tokens[$i];
        if ( ! is_array( $t ) || T_STRING !== $t[0] || ! in_array( $t[1], $names, true ) || '(' !== ( $tokens[$i+1] ?? null ) ) { continue; }
        $msg = $tokens[$i+2] ?? null;
        $domain = $tokens[$i+4] ?? null;
        need( is_array( $msg ) && T_CONSTANT_ENCAPSED_STRING === $msg[0] && ',' === ( $tokens[$i+3] ?? null ) && is_array( $domain ) && T_CONSTANT_ENCAPSED_STRING === $domain[0], 'Non-literal gettext call: ' . $file );
        if ( 'tgnotify' !== literal( $domain[1] ) ) { continue; }
        $id = literal( $msg[1] );
        need( ! preg_match( '/[А-Яа-яЁё]/u', $id ), 'Non-English gettext source: ' . $id );
        $used[$id] = true;
    }
}
ksort( $used, SORT_STRING );
need( array_keys( $used ) === array_keys( $po ), 'Catalog coverage differs from actual gettext source' );
foreach ( $po as $id => $translated ) {
    need( '' !== $translated, 'Missing translation: ' . $id );
    preg_match_all( '/%(?:\d+\$)?[sd]/', $id, $a );
    preg_match_all( '/%(?:\d+\$)?[sd]/', $translated, $b );
    sort( $a[0] ); sort( $b[0] );
    need( $a[0] === $b[0], 'Translation placeholders differ: ' . $id );
    if ( str_contains( $id, '{order_id}' ) || str_contains( $id, '{all_fields}' ) ) {
        preg_match_all( '/\{[a-z_]+\}/', $id, $a );
        preg_match_all( '/\{[a-z_]+\}/', $translated, $b );
        sort( $a[0] ); sort( $b[0] );
        need( $a[0] === $b[0], 'Notification template placeholders differ: ' . $id );
    }
}
echo 'Localization catalog checks passed: ' . count( $po ) . " strings\n";
