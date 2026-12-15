<?php
define( 'ABSPATH', __DIR__ );
define( 'DAY_IN_SECONDS', 86400 );
$wp_version = '7.0';
require __DIR__ . '/../tgnotify/updater.php';
function ensure( $condition, string $message ): void {
    if ( ! $condition ) { throw new RuntimeException( $message ); }
}
function release( string $tag, bool $pre = false ): array {
    return [
        'tag_name' => $tag, 'draft' => false, 'prerelease' => $pre, 'published_at' => '2026-01-01',
        'assets' => [ [ 'name' => 'tgnotify.zip', 'state' => 'uploaded', 'digest' => 'sha256:' . str_repeat( 'a', 64 ),
            'label' => 'wp=6.8;php=8.0', 'browser_download_url' => 'https://github.com/c0dx-dev/tgnotify/releases/download/' . $tag . '/tgnotify.zip' ] ],
    ];
}
$stable = release( 'v2.3.1' );
$pre = release( 'v2.4.0-beta.2', true );
$draft = release( 'v99.0.0' ); $draft['draft'] = true;
ensure( C0DX_TGNotify_Updater::select( [ $stable, $pre, $draft ], 'stable' )['version'] === '2.3.1', 'stable excludes pre/draft' );
ensure( C0DX_TGNotify_Updater::select( [ $stable, $pre, $draft ], 'testing' )['version'] === '2.4.0-beta.2', 'testing highest version' );
ensure( C0DX_TGNotify_Updater::select( [ release( 'v2.4.0-beta.10', true ), $pre ], 'testing' )['version'] === '2.4.0-beta.10', 'numeric prerelease comparison' );
ensure( C0DX_TGNotify_Updater::select( [ $pre, release( 'v2.4.0' ) ], 'testing' )['version'] === '2.4.0', 'stable supersedes beta' );
foreach ( [ 'digest', 'label', 'browser_download_url', 'state', 'name' ] as $key ) {
    $bad = $stable; $bad['assets'][0][$key] = 'invalid';
    ensure( null === C0DX_TGNotify_Updater::select( [ $bad ], 'stable' ), 'reject bad ' . $key );
}
ensure( null === C0DX_TGNotify_Updater::select( [ release( 'v2.4.0-beta.1' ) ], 'testing' ), 'reject mismatched flag' );
ensure( null === C0DX_TGNotify_Updater::select( [], 'stable' ), 'empty list' );
ensure( C0DX_TGNotify_Updater::check( 'unchanged', [], 'other/plugin.php' ) === 'unchanged', 'other plugins unchanged' );
ensure( C0DX_TGNotify_Updater::channel() === 'stable', 'stable default' );
$updates = (object) [ 'response' => [ 'tgnotify/tgnotify.php' => (object) C0DX_TGNotify_Updater::select( [ $pre ], 'testing' ), 'other/plugin.php' => (object) [] ] ];
$filtered = C0DX_TGNotify_Updater::filter_cached( $updates );
ensure( ! isset( $filtered->response['tgnotify/tgnotify.php'] ) && isset( $filtered->response['other/plugin.php'] ), 'channel switch filters cached update' );
echo "Updater selection checks passed.\n";
