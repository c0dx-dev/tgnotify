<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** GitHub release updates. Uses WordPress' native plugin upgrader. */
final class C0DX_TGNotify_Updater {
    private const URI = 'https://github.com/c0dx-dev/tgnotify';
    private const API = 'https://api.github.com/repos/c0dx-dev/tgnotify/releases';
    private const PLUGIN = 'tgnotify/tgnotify.php';
    private const TAG = '/^v(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(?:-(?:alpha|beta|rc)\.[1-9][0-9]*)?$/D';

    public static function register(): void {
        add_filter( 'update_plugins_github.com', [ self::class, 'check' ], 10, 4 );
        add_filter( 'site_transient_update_plugins', [ self::class, 'filter_cached' ] );
        add_filter( 'upgrader_pre_download', [ self::class, 'download' ], 10, 4 );
        add_filter( 'upgrader_source_selection', [ self::class, 'validate_source' ], 10, 4 );
        add_filter( 'auto_update_plugin', [ self::class, 'auto_update' ], 10, 2 );
        add_filter( 'plugin_action_links_' . self::PLUGIN, [ self::class, 'action_link' ] );
        add_filter( 'network_admin_plugin_action_links_' . self::PLUGIN, [ self::class, 'action_link' ] );
        add_action( 'admin_post_tgnotify_check_updates', [ self::class, 'force_check' ] );
    }

    public static function channel(): string {
        return defined( 'TGNOTIFY_UPDATE_CHANNEL' ) && 'testing' === TGNOTIFY_UPDATE_CHANNEL ? 'testing' : 'stable';
    }

    private static function cache_key(): string {
        return 'tgnotify_update_' . self::channel() . '_v1';
    }

    /** Reject unrecognized versions, metadata and assets. */
    public static function select( array $releases, string $channel ): ?array {
        $best = null;
        foreach ( $releases as $release ) {
            if ( ! is_array( $release ) || false !== ( $release['draft'] ?? null ) || ! is_bool( $release['prerelease'] ?? null ) || empty( $release['published_at'] ) ) {
                continue;
            }
            $tag = $release['tag_name'] ?? null;
            if ( ! is_string( $tag ) || ! preg_match( self::TAG, $tag ) ) {
                continue;
            }
            $pre = str_contains( $tag, '-' );
            if ( $pre !== $release['prerelease'] || ( $pre && 'testing' !== $channel ) ) {
                continue;
            }
            $assets = $release['assets'] ?? [];
            if ( ! is_array( $assets ) ) {
                continue;
            }
            foreach ( $assets as $asset ) {
                if ( ! is_array( $asset ) || 'tgnotify.zip' !== ( $asset['name'] ?? null ) || 'uploaded' !== ( $asset['state'] ?? null ) ) {
                    continue;
                }
                $url = self::URI . '/releases/download/' . $tag . '/tgnotify.zip';
                $digest = $asset['digest'] ?? null;
                $label = $asset['label'] ?? null;
                if ( $url !== ( $asset['browser_download_url'] ?? null ) || ! is_string( $digest ) || ! preg_match( '/^sha256:[a-f0-9]{64}$/D', $digest ) ||
                    ! is_string( $label ) || ! preg_match( '/^wp=([0-9]+\.[0-9]+(?:\.[0-9]+)?);php=([0-9]+\.[0-9]+(?:\.[0-9]+)?)$/D', $label, $requirements ) ) {
                    continue;
                }
                $version = substr( $tag, 1 );
                if ( null === $best || version_compare( $version, $best['version'], '>' ) ) {
                    $best = [
                        'id' => self::URI, 'slug' => 'tgnotify', 'version' => $version,
                        'url' => self::URI . '/releases/tag/' . $tag, 'package' => $url,
                        'requires' => $requirements[1], 'requires_php' => $requirements[2],
                        'tgnotify_channel' => $channel, 'tgnotify_digest' => substr( $digest, 7 ),
                        'tgnotify_prerelease' => $pre,
                    ];
                }
            }
        }
        return $best;
    }

    private static function release(): ?array {
        $key = self::cache_key();
        $cached = get_site_transient( $key );
        if ( is_array( $cached ) && array_key_exists( 'release', $cached ) ) {
            return is_array( $cached['release'] ) ? $cached['release'] : null;
        }
        $channel = self::channel();
        $url = self::API . ( 'testing' === $channel ? '?per_page=100' : '/latest' );
        $response = wp_safe_remote_get( $url, [
            'timeout' => 10, 'redirection' => 0, 'limit_response_size' => 4 * 1024 * 1024,
            'headers' => [ 'Accept' => 'application/vnd.github+json', 'User-Agent' => 'TGNotify-Updater', 'X-GitHub-Api-Version' => '2022-11-28' ],
        ] );
        $candidate = null;
        if ( ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) ) {
            $data = json_decode( wp_remote_retrieve_body( $response ), true );
            if ( is_array( $data ) ) {
                $candidate = self::select( 'testing' === $channel ? $data : [ $data ], $channel );
            }
        }
        // Cache empty and failed checks too; an explicit admin check can bypass this.
        set_site_transient( $key, [ 'release' => $candidate ], DAY_IN_SECONDS );
        return $candidate;
    }

    private static function compatible( array $candidate ): bool {
        global $wp_version;
        return isset( $candidate['requires'], $candidate['requires_php'] )
            && version_compare( $wp_version, $candidate['requires'], '>=' )
            && version_compare( PHP_VERSION, $candidate['requires_php'], '>=' );
    }

    public static function check( $update, array $plugin_data, string $plugin_file, array $locales = [] ) {
        if ( self::PLUGIN !== $plugin_file || self::URI !== ( $plugin_data['UpdateURI'] ?? null ) ) {
            return $update;
        }
        $candidate = self::release();
        if ( ! $candidate || ! self::compatible( $candidate ) || ! version_compare( $candidate['version'], $plugin_data['Version'], '>' ) ) {
            return false;
        }
        return $candidate;
    }

    /** Never offer a previously cached testing update after switching channels. */
    public static function filter_cached( $updates ) {
        if ( is_object( $updates ) && isset( $updates->response[ self::PLUGIN ] ) ) {
            $item = $updates->response[ self::PLUGIN ];
            if ( ! is_object( $item ) || self::channel() !== ( $item->tgnotify_channel ?? null ) ||
                ( 'stable' === self::channel() && ! empty( $item->tgnotify_prerelease ) ) || ! self::compatible( (array) $item ) ) {
                unset( $updates->response[ self::PLUGIN ] );
            }
        }
        return $updates;
    }

    public static function auto_update( $update, $item ) {
        if ( self::PLUGIN === ( $item->plugin ?? null ) && ( 'testing' === self::channel() || ! empty( $item->tgnotify_prerelease ) ) ) {
            return false;
        }
        return $update;
    }

    /** Verify GitHub's published digest before passing a local ZIP to WordPress. */
    public static function download( $reply, string $package, $upgrader, array $extra ) {
        if ( self::PLUGIN !== ( $extra['plugin'] ?? null ) || 'update' !== ( $extra['action'] ?? null ) ) {
            return $reply;
        }
        $updates = get_site_transient( 'update_plugins' );
        $item = $updates->response[ self::PLUGIN ] ?? null;
        if ( ! is_object( $item ) || $package !== ( $item->package ?? null ) ||
            self::channel() !== ( $item->tgnotify_channel ?? null ) || ! self::compatible( (array) $item ) ||
            ! is_string( $item->tgnotify_digest ?? null ) || ! preg_match( '/^[a-f0-9]{64}$/D', $item->tgnotify_digest ) ||
            ! is_string( $item->new_version ?? null ) || ! preg_match( self::TAG, 'v' . $item->new_version ) ||
            self::URI . '/releases/download/v' . $item->new_version . '/tgnotify.zip' !== $package ||
            ( 'stable' === self::channel() && str_contains( $item->new_version, '-' ) ) ) {
            return new WP_Error( 'tgnotify_update_metadata', __( 'TGNotify update metadata is missing or invalid. Check for updates again.', 'tgnotify' ) );
        }
        if ( is_wp_error( $reply ) ) {
            return $reply;
        }
        if ( false !== $reply ) {
            return new WP_Error( 'tgnotify_update_download', __( 'TGNotify cannot verify an overridden update download.', 'tgnotify' ) );
        }
        $file = download_url( $package, 120 );
        if ( is_wp_error( $file ) ) {
            return $file;
        }
        $hash = hash_file( 'sha256', $file );
        if ( ! is_string( $hash ) || ! hash_equals( $item->tgnotify_digest, $hash ) ) {
            @unlink( $file );
            return new WP_Error( 'tgnotify_update_checksum', __( 'TGNotify update checksum does not match.', 'tgnotify' ) );
        }
        return $file;
    }

    /** Validate the unpacked package before WordPress replaces the installed files. */
    public static function validate_source( $source, $remote_source, $upgrader, array $extra ) {
        if ( self::PLUGIN !== ( $extra['plugin'] ?? null ) || 'update' !== ( $extra['action'] ?? null ) || is_wp_error( $source ) ) {
            return $source;
        }
        global $wp_filesystem;
        $updates = get_site_transient( 'update_plugins' );
        $item = $updates->response[ self::PLUGIN ] ?? null;
        $path = rtrim( $source, '/\\' ) . '/';
        $header = $wp_filesystem->get_contents( $path . 'tgnotify.php' );
        if ( 'tgnotify' !== basename( rtrim( $source, '/\\' ) ) || ! is_object( $item ) ||
            ! is_string( $header ) || ! $wp_filesystem->is_file( $path . 'updater.php' ) ||
            ! preg_match( '/^\s*\*\s*Plugin Name:\s*c0dx: TGNotify\s*$/m', $header ) ||
            ! preg_match( '/^\s*\*\s*Version:\s*([^\r\n]+)$/m', $header, $version ) ||
            trim( $version[1] ) !== ( $item->new_version ?? null ) ||
            ! preg_match( '/^\s*\*\s*Requires at least:\s*([^\r\n]+)$/m', $header, $wp ) ||
            trim( $wp[1] ) !== ( $item->requires ?? null ) ||
            ! preg_match( '/^\s*\*\s*Requires PHP:\s*([^\r\n]+)$/m', $header, $php ) ||
            trim( $php[1] ) !== ( $item->requires_php ?? null ) ) {
            return new WP_Error( 'tgnotify_update_package', __( 'The TGNotify update package has an unexpected structure or version.', 'tgnotify' ) );
        }
        return $source;
    }

    public static function action_link( array $links ): array {
        if ( current_user_can( 'update_plugins' ) ) {
            $url = wp_nonce_url( admin_url( 'admin-post.php?action=tgnotify_check_updates' ), 'tgnotify_check_updates' );
            $links[] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Check for updates', 'tgnotify' ) . '</a>';
        }
        return $links;
    }

    public static function force_check(): void {
        if ( ! current_user_can( 'update_plugins' ) ) {
            wp_die( esc_html__( 'You are not allowed to update plugins.', 'tgnotify' ), '', [ 'response' => 403 ] );
        }
        check_admin_referer( 'tgnotify_check_updates' );
        delete_site_transient( self::cache_key() );
        delete_site_transient( 'update_plugins' );
        wp_update_plugins();
        wp_safe_redirect( is_multisite() ? network_admin_url( 'plugins.php' ) : admin_url( 'plugins.php' ) );
        exit;
    }
}
