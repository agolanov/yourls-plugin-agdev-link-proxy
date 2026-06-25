<?php

/*
Plugin Name: Link Proxy
Description: Proxy file URLs from allowed hosts through YOURLS or an external server, while redirecting HTML pages.
Version: 1.2.0
Requires PHP: 8.0.0
License: MIT
Author: Andrey Golanov
Author URI: mailto:dev.andrey@gmail.com
Plugin URI: https://github.com/agolanov/yourls-plugin-agdev-link-proxy
*/

if ( ! defined( 'YOURLS_ABSPATH' ) ) die();

yourls_add_action( 'plugins_loaded', 'agdev_lp_bootstrap_defaults', 1 );
yourls_add_action( 'plugins_loaded', 'agdev_lp_register_page' );
yourls_add_action( 'redirect_shorturl', 'agdev_lp_maybe_proxy', 999, 1 );
yourls_add_action( 'html_head', 'agdev_lp_admin_head_assets' );
yourls_add_action( 'html_footer', 'agdev_lp_admin_footer_assets' );
yourls_add_action( 'activated_plugin', 'agdev_lp_on_plugin_activated' );

function agdev_lp_plugin_basename(): string {
    return yourls_plugin_basename( __FILE__ );
}

function agdev_lp_generate_secret(): string {
    try {
        return bin2hex( random_bytes( 32 ) );
    } catch ( \Throwable $e ) {
        return hash( 'sha256', uniqid( (string) mt_rand(), true ) . microtime( true ) );
    }
}

function agdev_lp_ensure_apache_secret( bool $force = false ): string {
    $secret = trim( (string) yourls_get_option( 'agdev_lp_apache_secret' ) );
    if ( ! $force && '' !== $secret ) {
        return $secret;
    }

    $secret = agdev_lp_generate_secret();
    yourls_update_option( 'agdev_lp_apache_secret', $secret );
    return $secret;
}

function agdev_lp_on_plugin_activated( array|string $plugin ): void {
    if ( is_array( $plugin ) ) {
        $plugin = (string) ( $plugin[0] ?? '' );
    }

    if ( agdev_lp_plugin_basename() !== $plugin ) {
        return;
    }

    if ( false === yourls_get_option( 'agdev_lp_acceleration_mode' ) ) {
        yourls_update_option( 'agdev_lp_acceleration_mode', 'curl' );
    }

    agdev_lp_ensure_apache_secret();
}

function agdev_lp_bootstrap_defaults(): void {
    $stored_mode = yourls_get_option( 'agdev_lp_acceleration_mode' );
    if ( false === $stored_mode ) {
        yourls_update_option( 'agdev_lp_acceleration_mode', 'curl' );
    } else {
        $stored_mode = (string) $stored_mode;
        $mode        = agdev_lp_sanitize_acceleration_mode( $stored_mode );
        if ( $mode !== $stored_mode ) {
            yourls_update_option( 'agdev_lp_acceleration_mode', $mode );
        }
    }

    agdev_lp_ensure_apache_secret();
}

function agdev_lp_register_page(): void {
    yourls_register_plugin_page( 'link_proxy', 'Link Proxy', 'agdev_lp_admin_page' );
}

function agdev_lp_is_plugin_page(): bool {
    return yourls_is_admin() && isset( $_GET['page'] ) && 'link_proxy' === $_GET['page'];
}

function agdev_lp_plugin_version(): string {
    static $version = null;
    if ( null !== $version ) {
        return $version;
    }

    $version = '1.2.0';
    if ( function_exists( 'yourls_get_plugin_data' ) ) {
        $plugin_data = yourls_get_plugin_data( __FILE__ );
        if ( ! empty( $plugin_data['Version'] ) ) {
            $version = (string) $plugin_data['Version'];
        }
    }

    return $version;
}

function agdev_lp_admin_head_assets( array|string $context = '' ): void {
    if ( is_array( $context ) ) {
        $context = (string) ( $context[0] ?? '' );
    }

    if ( ! agdev_lp_is_plugin_page() ) {
        return;
    }

    $css_url = yourls_esc_url( yourls_plugin_url( __DIR__ ) . '/css/admin.css?ver=' . rawurlencode( agdev_lp_plugin_version() ) );
    echo '<link rel="stylesheet" href="' . $css_url . '" type="text/css" media="screen" />';
}

function agdev_lp_admin_footer_assets( array|string $context = '' ): void {
    if ( is_array( $context ) ) {
        $context = (string) ( $context[0] ?? '' );
    }

    if ( ! agdev_lp_is_plugin_page() ) {
        return;
    }

    $js_url = yourls_esc_url( yourls_plugin_url( __DIR__ ) . '/js/admin.js?ver=' . rawurlencode( agdev_lp_plugin_version() ) );
    echo '<script src="' . $js_url . '" type="text/javascript"></script>';
}

function agdev_lp_defaults(): array {
    return [
        'enabled'           => '1',
        'hosts'             => '',
        'proxy_url'         => '',
        'shared_secret'     => '',
        'apache_secret'     => '',
        'acceleration_mode' => 'curl',
        'timeout'           => 60,
        'max_redirs'        => 5,
    ];
}

function agdev_lp_user_agent(): string {
    return 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';
}

function agdev_lp_get_option( string $key ): mixed {
    $defaults = agdev_lp_defaults();
    $value    = yourls_get_option( 'agdev_lp_' . $key );
    if ( false === $value && array_key_exists( $key, $defaults ) ) {
        return $defaults[ $key ];
    }
    return $value;
}

function agdev_lp_enabled(): bool {
    return '1' === agdev_lp_get_option( 'enabled' );
}

function agdev_lp_timeout(): int {
    $timeout = intval( agdev_lp_get_option( 'timeout' ) );
    return $timeout > 0 ? $timeout : 60;
}

function agdev_lp_max_redirs(): int {
    $max = intval( agdev_lp_get_option( 'max_redirs' ) );
    return max( 0, min( 10, $max ) );
}

function agdev_lp_apache_secret(): string {
    return agdev_lp_ensure_apache_secret();
}

function agdev_lp_acceleration_mode(): string {
    return agdev_lp_sanitize_acceleration_mode( (string) agdev_lp_get_option( 'acceleration_mode' ) );
}

function agdev_lp_get_allowed_hosts(): array {
    $raw = trim( (string) agdev_lp_get_option( 'hosts' ) );
    if ( '' === $raw ) {
        return [];
    }
    $hosts = [];
    foreach ( preg_split( '/[\s,]+/', $raw ) as $host ) {
        $host = strtolower( trim( $host ) );
        if ( '' !== $host ) {
            $hosts[] = $host;
        }
    }
    return array_values( array_unique( $hosts ) );
}

function agdev_lp_is_host_allowed( string $host ): bool {
    $host = strtolower( $host );
    foreach ( agdev_lp_get_allowed_hosts() as $allowed ) {
        if ( $allowed === $host ) {
            return true;
        }
        if ( str_starts_with( $allowed, '*.' ) ) {
            $suffix = substr( $allowed, 1 );
            if ( strlen( $host ) > strlen( $suffix ) && str_ends_with( $host, $suffix ) ) {
                return true;
            }
        }
    }
    return false;
}

function agdev_lp_prepare_url( string $url ): string|false {
    $parts = parse_url( $url );
    if ( false === $parts || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
        return false;
    }

    $scheme = strtolower( $parts['scheme'] );
    if ( 'http' !== $scheme && 'https' !== $scheme ) {
        return false;
    }

    if ( ! agdev_lp_is_host_allowed( $parts['host'] ) ) {
        return false;
    }

    return agdev_lp_transform_url( $url, $parts );
}

/**
 * Apply URL transformations before streaming.
 *
 * For SharePoint sharing links, attempts to resolve the URL to a direct
 * pre-authenticated download URL via the Microsoft Graph anonymous shares API.
 * Falls back to appending download=1 if the API call fails or is unavailable.
 */
function agdev_lp_transform_url( string $url, array $parts ): string {
    $resolved = agdev_lp_resolve_sharepoint_download_url( $url, $parts );
    if ( false !== $resolved ) {
        return $resolved;
    }

    $query = $parts['query'] ?? '';
    if ( ! str_contains( $query, 'download=' ) ) {
        $url .= ( '' === $query ? '?' : '&' ) . 'download=1';
    }

    return $url;
}

/**
 * Attempt to resolve a SharePoint sharing URL to a direct pre-authenticated
 * download URL via the Microsoft Graph anonymous shares API.
 */
function agdev_lp_resolve_sharepoint_download_url( string $url, array $parts ): string|false {
    if ( ! agdev_lp_is_sharepoint_sharing_link( $parts ) ) {
        return false;
    }

    $share_id = 'u!' . rtrim( strtr( base64_encode( $url ), '+/', '-_' ), '=' );
    $api_url  = 'https://graph.microsoft.com/v1.0/shares/' . rawurlencode( $share_id ) . '/driveItem';

    $ch = curl_init( $api_url );
    if ( false === $ch ) {
        return false;
    }
    curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
    curl_setopt( $ch, CURLOPT_CONNECTTIMEOUT, 5 );
    curl_setopt( $ch, CURLOPT_TIMEOUT, 10 );
    curl_setopt( $ch, CURLOPT_USERAGENT, agdev_lp_user_agent() );
    curl_setopt( $ch, CURLOPT_HTTPHEADER, [ 'Accept: application/json' ] );
    if ( defined( 'CURLOPT_PROTOCOLS' ) ) {
        curl_setopt( $ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS );
    }

    $raw  = curl_exec( $ch );
    $http = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
    curl_close( $ch );

    if ( false === $raw || $http < 200 || $http >= 300 ) {
        return false;
    }

    $data = json_decode( $raw, true );
    if ( ! is_array( $data ) || empty( $data['@microsoft.graph.downloadUrl'] ) ) {
        return false;
    }

    return (string) $data['@microsoft.graph.downloadUrl'];
}

/**
 * Returns true if the parsed URL looks like a SharePoint sharing link.
 */
function agdev_lp_is_sharepoint_sharing_link( array $parts ): bool {
    $host = strtolower( $parts['host'] ?? '' );
    if ( 'sharepoint.com' !== $host && ! str_ends_with( $host, '.sharepoint.com' ) ) {
        return false;
    }
    $path = $parts['path'] ?? '';
    return (bool) preg_match( '#^/:[a-zA-Z]+:/[sr]/#', $path );
}

function agdev_lp_build_request_headers(): array {
    $forward = [
        'HTTP_RANGE'             => 'Range',
        'HTTP_IF_RANGE'          => 'If-Range',
        'HTTP_IF_MODIFIED_SINCE' => 'If-Modified-Since',
        'HTTP_IF_NONE_MATCH'     => 'If-None-Match',
    ];

    $headers = [];
    foreach ( $forward as $server_key => $header_name ) {
        if ( ! empty( $_SERVER[ $server_key ] ) ) {
            $headers[] = $header_name . ': ' . $_SERVER[ $server_key ];
        }
    }

    return $headers;
}

function agdev_lp_send_no_store_headers(): void {
    if ( headers_sent() ) {
        return;
    }

    if ( function_exists( 'yourls_no_cache_headers' ) ) {
        yourls_no_cache_headers();
    }

    header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0', true );
    header( 'Pragma: no-cache', true );
    header( 'Expires: 0', true );
    header( 'Surrogate-Control: no-store', true );

    header_remove( 'ETag' );
    header_remove( 'Last-Modified' );
}

function agdev_lp_send_headers( array $state, bool $inline = false ): void {
    if ( headers_sent() ) {
        return;
    }

    yourls_robots_tag_header();

    if ( isset( $state['status'] ) && $state['status'] ) {
        http_response_code( $state['status'] );
    }

    $allowed = [
        'content-type'        => 'Content-Type',
        'content-length'      => 'Content-Length',
        'content-disposition' => 'Content-Disposition',
        'content-range'       => 'Content-Range',
        'accept-ranges'       => 'Accept-Ranges',
        'content-encoding'    => 'Content-Encoding',
    ];

    foreach ( $allowed as $header_key => $header_name ) {
        // For inline rendering we override the upstream disposition (often "attachment",
        // which forces a download) with our own "inline" below.
        if ( 'content-disposition' === $header_key && $inline ) {
            continue;
        }
        if ( ! isset( $state['headers'][ $header_key ] ) ) {
            continue;
        }
        $value = $state['headers'][ $header_key ];
        if ( is_array( $value ) ) {
            foreach ( $value as $item ) {
                header( $header_name . ': ' . $item, false );
            }
        } else {
            header( $header_name . ': ' . $value, true );
        }
    }

    if ( $inline ) {
        header( 'Content-Disposition: inline', true );
    }

    agdev_lp_send_no_store_headers();
}

function agdev_lp_stream( string $url, string $acceleration_mode, bool $inline = false ): bool {
    if ( 'nginx' === $acceleration_mode ) {
        agdev_lp_try_accel_redirect( $url );
    }

    if ( ! agdev_lp_curl_available() ) {
        return false;
    }

    $is_head = isset( $_SERVER['REQUEST_METHOD'] ) && 'HEAD' === strtoupper( $_SERVER['REQUEST_METHOD'] );

    set_time_limit( 0 );
    while ( ob_get_level() > 0 ) {
        ob_end_flush();
    }
    ini_set( 'output_buffering', 'off' );
    ini_set( 'zlib.output_compression', '0' );

    $state = [
        'status'       => null,
        'headers'      => [],
        'headers_sent' => false,
    ];

    $ch = curl_init( $url );
    if ( false === $ch ) {
        return false;
    }

    curl_setopt( $ch, CURLOPT_HTTPHEADER, agdev_lp_build_request_headers() );
    curl_setopt( $ch, CURLOPT_FOLLOWLOCATION, true );
    curl_setopt( $ch, CURLOPT_MAXREDIRS, agdev_lp_max_redirs() );
    curl_setopt( $ch, CURLOPT_RETURNTRANSFER, false );
    curl_setopt( $ch, CURLOPT_HEADER, false );
    curl_setopt( $ch, CURLOPT_CONNECTTIMEOUT, 10 );
    curl_setopt( $ch, CURLOPT_TIMEOUT, agdev_lp_timeout() );
    curl_setopt( $ch, CURLOPT_USERAGENT, agdev_lp_user_agent() );
    curl_setopt( $ch, CURLOPT_COOKIEFILE, '' );
    curl_setopt( $ch, CURLOPT_ENCODING, 'identity' );
    if ( $is_head ) {
        curl_setopt( $ch, CURLOPT_NOBODY, true );
    }

    if ( defined( 'CURLOPT_PROTOCOLS' ) ) {
        curl_setopt( $ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS );
    }
    if ( defined( 'CURLOPT_REDIR_PROTOCOLS' ) ) {
        curl_setopt( $ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS );
    }

    curl_setopt( $ch, CURLOPT_HEADERFUNCTION, function ( \CurlHandle $curl, string $header_line ) use ( &$state ): int {
        $line = trim( $header_line );
        if ( '' === $line ) {
            return strlen( $header_line );
        }
        if ( str_starts_with( strtolower( $line ), 'http/' ) ) {
            $parts = explode( ' ', $line, 3 );
            if ( isset( $parts[1] ) ) {
                $state['status']  = (int) $parts[1];
                $state['headers'] = [];
            }
            return strlen( $header_line );
        }
        $pos = strpos( $line, ':' );
        if ( false !== $pos ) {
            $name  = strtolower( trim( substr( $line, 0, $pos ) ) );
            $value = trim( substr( $line, $pos + 1 ) );
            if ( '' !== $name ) {
                if ( ! isset( $state['headers'][ $name ] ) ) {
                    $state['headers'][ $name ] = $value;
                } elseif ( is_array( $state['headers'][ $name ] ) ) {
                    $state['headers'][ $name ][] = $value;
                } else {
                    $state['headers'][ $name ] = [ $state['headers'][ $name ], $value ];
                }
            }
        }
        return strlen( $header_line );
    } );

    curl_setopt( $ch, CURLOPT_WRITEFUNCTION, function ( \CurlHandle $curl, string $data ) use ( &$state, $is_head, $inline ): int {
        if ( ! $state['headers_sent'] ) {
            agdev_lp_send_headers( $state, $inline );
            $state['headers_sent'] = true;
        }
        if ( ! $is_head ) {
            echo $data;
        }
        return strlen( $data );
    } );

    $ok     = curl_exec( $ch );
    $err_no = curl_errno( $ch );
    curl_close( $ch );

    if ( ! $state['headers_sent'] && null !== $state['status'] ) {
        agdev_lp_send_headers( $state, $inline );
        $state['headers_sent'] = true;
    }

    if ( false === $ok || $err_no ) {
        return $state['headers_sent'];
    }

    return true;
}

function agdev_lp_curl_available(): bool {
    return function_exists( 'curl_init' );
}

/**
 * Send X-Accel-Redirect header optimistically.
 * If Nginx is anywhere in the chain, it intercepts the header and proxies the file.
 * On non-Nginx servers the header is ignored; the cURL fallback in agdev_lp_stream()
 * handles the download.
 * Define AGDEV_DD_DISABLE_ACCEL to force-disable.
 */
function agdev_lp_try_accel_redirect( string $url ): void {
    if ( defined( 'AGDEV_DD_DISABLE_ACCEL' ) && AGDEV_DD_DISABLE_ACCEL ) {
        return;
    }
    header( 'X-Accel-Redirect: /_lp_proxy?url=' . rawurlencode( $url ) );
}

/**
 * Send a 302 redirect to /_lp_proxy for Apache mod_proxy acceleration.
 * Apache validates the sig against the secret in .htaccess and proxies the file.
 * Returns true when the redirect was sent.
 * Use only on pure Apache setups - not when Nginx is in front.
 */
function agdev_lp_try_apache_redirect( string $url ): bool {
    $secret = agdev_lp_apache_secret();
    if ( '' === $secret ) {
        return false;
    }
    $location = '/_lp_proxy?url=' . rawurlencode( $url ) . '&sig=' . rawurlencode( $secret );
    yourls_robots_tag_header();
    header( 'Location: ' . $location, true, 302 );
    return true;
}

function agdev_lp_log_click( string $keyword ): void {
    yourls_update_clicks( $keyword );
    yourls_log_redirect( $keyword );
}

function agdev_lp_fail_response( string $message, int $status = 502 ): void {
    if ( ! headers_sent() ) {
        http_response_code( $status );
        header( 'Content-Type: text/plain; charset=utf-8' );
        yourls_robots_tag_header();
    }
    echo $message;
    exit;
}

/**
 * Send a HEAD request and report what the upstream looks like.
 *
 * Returns an array with:
 *  - 'type'      => 'html' when Content-Type is text/html, 'file' otherwise (also on error).
 *  - 'final_url' => effective URL after following redirects (the probed URL on error).
 *  - 'http'      => final HTTP status code (0 on error).
 *
 * Falls back to 'file' on error or when cURL is unavailable.
 */
function agdev_lp_probe( string $url ): array {
    $result = [ 'type' => 'file', 'final_url' => $url, 'http' => 0 ];

    if ( ! agdev_lp_curl_available() ) {
        return $result;
    }

    $ch = curl_init( $url );
    if ( false === $ch ) {
        return $result;
    }
    curl_setopt( $ch, CURLOPT_NOBODY, true );
    curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
    curl_setopt( $ch, CURLOPT_FOLLOWLOCATION, true );
    curl_setopt( $ch, CURLOPT_MAXREDIRS, agdev_lp_max_redirs() );
    curl_setopt( $ch, CURLOPT_CONNECTTIMEOUT, 5 );
    curl_setopt( $ch, CURLOPT_TIMEOUT, 10 );
    curl_setopt( $ch, CURLOPT_USERAGENT, agdev_lp_user_agent() );
    curl_setopt( $ch, CURLOPT_COOKIEFILE, '' );
    if ( defined( 'CURLOPT_PROTOCOLS' ) ) {
        curl_setopt( $ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS );
    }
    if ( defined( 'CURLOPT_REDIR_PROTOCOLS' ) ) {
        curl_setopt( $ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS );
    }

    curl_exec( $ch );
    $content_type = (string) curl_getinfo( $ch, CURLINFO_CONTENT_TYPE );
    $final_url    = (string) curl_getinfo( $ch, CURLINFO_EFFECTIVE_URL );
    $http         = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
    curl_close( $ch );

    $result['http']      = $http;
    $result['final_url'] = '' !== $final_url ? $final_url : $url;

    if ( $http < 200 || $http >= 400 ) {
        return $result;
    }

    $result['type'] = str_starts_with( strtolower( trim( $content_type ) ), 'text/html' ) ? 'html' : 'file';
    return $result;
}

/**
 * Returns true when the URL points to a Microsoft sign-in endpoint. This means the
 * upstream requires authentication this server does not have, so the file cannot be
 * fetched anonymously and we should fall back to a normal redirect instead of
 * streaming the login page back to the visitor.
 */
function agdev_lp_is_auth_redirect( string $url ): bool {
    $host = strtolower( (string) parse_url( $url, PHP_URL_HOST ) );
    if ( '' === $host ) {
        return false;
    }

    $login_hosts = [ 'login.microsoftonline.com', 'login.microsoft.com', 'login.windows.net', 'login.live.com' ];
    foreach ( $login_hosts as $needle ) {
        if ( $host === $needle || str_ends_with( $host, '.' . $needle ) ) {
            return true;
        }
    }

    return str_ends_with( $host, 'microsoftonline.com' );
}

function agdev_lp_maybe_proxy( mixed $args ): void {
    if ( ! is_array( $args ) || ! isset( $args[0], $args[1] ) ) {
        return;
    }

    $url     = $args[0];
    $keyword = $args[1];

    if ( ! is_string( $url ) || '' === $url || ! is_string( $keyword ) || '' === $keyword ) {
        return;
    }

    if ( ! agdev_lp_enabled() ) {
        return;
    }

    $proxy_url     = agdev_lp_get_option( 'proxy_url' );
    $shared_secret = agdev_lp_get_option( 'shared_secret' );
    if ( '' !== $proxy_url && '' !== $shared_secret ) {
        $proxy_link = agdev_lp_build_proxy_link( (string) $proxy_url, $keyword, (string) $shared_secret );
        agdev_lp_log_click( $keyword );
        yourls_robots_tag_header();
        yourls_redirect( $proxy_link, 302 );
        exit;
    }

    $target = agdev_lp_prepare_url( $url );
    if ( false === $target ) {
        return;
    }

    $probe = agdev_lp_probe( $target );

    // Upstream bounced us to a sign-in page: the file is not anonymously accessible,
    // so fall back to a normal redirect and let the visitor's authenticated browser
    // session handle it instead of streaming the login page.
    if ( agdev_lp_is_auth_redirect( $probe['final_url'] ) ) {
        return;
    }

    // Render HTML responses inline in the browser, regardless of target host; serve
    // everything else with its natural disposition (typically a download).
    $inline            = ( 'html' === $probe['type'] );
    $acceleration_mode = agdev_lp_acceleration_mode();

    // Inline rendering relies on the cURL path so we can override Content-Disposition;
    // skip server-side acceleration in that case.
    if ( ! $inline && 'apache' === $acceleration_mode && agdev_lp_try_apache_redirect( $target ) ) {
        agdev_lp_log_click( $keyword );
        exit;
    }

    $stream_mode = $inline ? 'curl' : $acceleration_mode;

    if ( agdev_lp_stream( $target, $stream_mode, $inline ) ) {
        agdev_lp_log_click( $keyword );
        exit;
    }

    if ( ! agdev_lp_curl_available() ) {
        agdev_lp_fail_response( 'Link Proxy requires the PHP cURL extension to stream files.' );
    }

    agdev_lp_fail_response( 'Link Proxy could not fetch the file from the upstream host.' );
}

function agdev_lp_admin_page(): void {
    if ( isset( $_GET['agdev_lp_download'] ) ) {
        yourls_verify_nonce( 'link_proxy' );
        agdev_lp_download_script();
        return;
    }

    if ( isset( $_POST['agdev_lp_regenerate_apache_secret'] ) ) {
        yourls_verify_nonce( 'link_proxy' );
        agdev_lp_ensure_apache_secret( true );
    } elseif ( isset( $_POST['agdev_lp_save'] ) ) {
        yourls_verify_nonce( 'link_proxy' );

        $enabled               = isset( $_POST['agdev_lp_enabled'] ) ? '1' : '0';
        $hosts_raw             = isset( $_POST['agdev_lp_hosts'] ) ? (string) $_POST['agdev_lp_hosts'] : '';
        $proxy_url_raw         = isset( $_POST['agdev_lp_proxy_url'] ) ? (string) $_POST['agdev_lp_proxy_url'] : '';
        $shared_secret_raw     = isset( $_POST['agdev_lp_shared_secret'] ) ? (string) $_POST['agdev_lp_shared_secret'] : '';
        $acceleration_mode_raw = isset( $_POST['agdev_lp_acceleration_mode'] ) ? (string) $_POST['agdev_lp_acceleration_mode'] : 'curl';
        $timeout               = isset( $_POST['agdev_lp_timeout'] ) ? intval( $_POST['agdev_lp_timeout'] ) : 60;
        $max_redirs            = isset( $_POST['agdev_lp_max_redirs'] ) ? intval( $_POST['agdev_lp_max_redirs'] ) : 5;

        $hosts             = agdev_lp_sanitize_hosts( $hosts_raw );
        $proxy_url         = agdev_lp_sanitize_proxy_url( $proxy_url_raw );
        $shared_secret     = agdev_lp_sanitize_shared_secret( $shared_secret_raw );
        $acceleration_mode = agdev_lp_sanitize_acceleration_mode( $acceleration_mode_raw );
        if ( $timeout <= 0 ) {
            $timeout = 60;
        }
        $max_redirs = max( 0, min( 10, $max_redirs ) );

        yourls_update_option( 'agdev_lp_enabled', $enabled );
        yourls_update_option( 'agdev_lp_hosts', $hosts );
        yourls_update_option( 'agdev_lp_proxy_url', $proxy_url );
        yourls_update_option( 'agdev_lp_shared_secret', $shared_secret );
        yourls_update_option( 'agdev_lp_acceleration_mode', $acceleration_mode );
        yourls_update_option( 'agdev_lp_timeout', $timeout );
        yourls_update_option( 'agdev_lp_max_redirs', $max_redirs );
        agdev_lp_ensure_apache_secret();
    }

    $enabled        = agdev_lp_enabled();
    $hosts_value    = (string) agdev_lp_get_option( 'hosts' );
    $hosts          = yourls_esc_textarea( $hosts_value );
    $hosts_empty    = ( '' === trim( $hosts_value ) );
    $proxy_url      = yourls_esc_attr( (string) agdev_lp_get_option( 'proxy_url' ) );
    $shared_secret  = yourls_esc_attr( (string) agdev_lp_get_option( 'shared_secret' ) );
    $timeout        = intval( agdev_lp_get_option( 'timeout' ) );
    $max_redirs     = intval( agdev_lp_get_option( 'max_redirs' ) );
    $accel_mode     = agdev_lp_acceleration_mode();
    $accel_curl     = ( 'curl' === $accel_mode ) ? 'checked' : '';
    $accel_nginx    = ( 'nginx' === $accel_mode ) ? 'checked' : '';
    $accel_apache   = ( 'apache' === $accel_mode ) ? 'checked' : '';
    $apache_secret_raw = agdev_lp_apache_secret();
    $apache_secret_val = yourls_esc_attr( $apache_secret_raw );
    $apache_secret_cfg = $apache_secret_raw;
    $nonce          = yourls_create_nonce( 'link_proxy' );
    $max_exec       = ini_get( 'max_execution_time' );
    if ( false === $max_exec || '' === $max_exec ) {
        $max_exec_display = 'unknown';
    } else {
        $max_exec_int     = intval( $max_exec );
        $max_exec_display = $max_exec_int <= 0 ? '0 (unlimited)' : $max_exec_int . 's';
    }
    $max_exec_display = yourls_esc_html( $max_exec_display );
    $curl_note        = agdev_lp_curl_available()
        ? '<small>PHP cURL: available</small>'
        : '<small><strong>Warning:</strong> PHP cURL is missing. Local proxy streaming will not work.</small>';
    $download_url  = yourls_esc_url( yourls_admin_url( 'plugins.php?page=link_proxy&agdev_lp_download=1&nonce=' . $nonce ) );
    $proxy_ready   = ( '' !== $proxy_url && '' !== $shared_secret );
    $proxy_status  = $proxy_ready ? 'External proxy is active. Clicks will be redirected to your proxy server.' : 'External proxy is inactive. Local streaming will be used.';
    $hosts_note    = $hosts_empty
        ? '<br/><small><strong>Note:</strong> No target domains configured yet.</small>'
        : '<br/><small><strong>Note:</strong> Target domains are used for local streaming and embedded into the proxy script.</small>';
    if ( $proxy_ready ) {
        $download_html = '<button onclick="location.href=\'' . $download_url . '\'">Download agdev-link-proxy.php</button>'
            . '<br/><small>This is the external proxy script you deploy on the download server.</small>'
            . '<br/><small>It uses your current user API signature and the settings above.</small>';
    } else {
        $download_html = '<button disabled>Download agdev-link-proxy.php</button>'
            . '<br/><small>This is the external proxy script you deploy on the download server.</small>'
            . '<br/><small>Link becomes available only after Proxy URL and Shared Secret are filled in and saved.</small>';
    }

    $nginx_config = <<<'NGINX'
# === Link Proxy proxy config (start) ===
location /_lp/ {
    try_files $uri /agdev-link-proxy.php?$args;
}

location = /agdev-link-proxy.php {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;

    # Replace this with your actual PHP-FPM socket or host:port.
    fastcgi_pass unix:/run/php/php8.2-fpm.sock;
}

location = /_lp_proxy {
    internal;
    resolver 1.1.1.1 1.0.0.1 valid=300s;
    set $target $arg_url;
    proxy_pass $target;
    proxy_ssl_server_name on;
    proxy_set_header Host $proxy_host;
    proxy_set_header Range $http_range;
    proxy_set_header If-Range $http_if_range;
    proxy_buffering off;
    proxy_request_buffering off;
    proxy_max_temp_file_size 0;
}
# === Link Proxy proxy config (end) ===
NGINX;

    $apache_vhost_proxy_config = <<<'APACHEVHOSTPROXY'
# === Link Proxy proxy config (start) ===
SSLProxyEngine On
ProxyRequests Off
ProxyPreserveHost On

<Proxy "*">
    Require all granted
</Proxy>

RewriteMap unescape int:unescape
# === Link Proxy proxy config (end) ===
APACHEVHOSTPROXY;

    $apache_htaccess_proxy_config = str_replace( '__SIG__', $apache_secret_cfg, <<<'APACHEHTACCESSPROXY'
# === Link Proxy proxy config (start) ===
RewriteEngine On

# Route /_lp/<keyword> to the script
RewriteRule ^_lp/ /agdev-link-proxy.php [QSA,L]

# Internal proxy endpoint
RewriteCond %{QUERY_STRING} (?:^|&)sig=__SIG__(?:&|$)
RewriteCond %{QUERY_STRING} (^|&)url=([^&]+)
RewriteRule ^_lp_proxy$ ${unescape:%2} [P,L,UnsafeAllow3F]
RewriteRule ^_lp_proxy$ - [F,L]
# === Link Proxy proxy config (end) ===
APACHEHTACCESSPROXY
    );

    $nginx_block  = agdev_lp_build_copy_block( 'server block (nginx.conf)', $nginx_config, 'agdev_lp_nginx', true );
    $apache_vhost_proxy_block   = agdev_lp_build_copy_block( 'VirtualHost (httpd.conf)', $apache_vhost_proxy_config, 'agdev_lp_apache_proxy_vhost', true );
    $apache_htaccess_proxy_block = agdev_lp_build_copy_block( '.htaccess', $apache_htaccess_proxy_config, 'agdev_lp_apache_proxy_htaccess', true );

    $local_accel_config = <<<'NGINX'
# === Link Proxy acceleration (start) ===
location = /_lp_proxy {
    internal;
    resolver 1.1.1.1 1.0.0.1 valid=300s;
    set $target $arg_url;
    proxy_pass $target;
    proxy_ssl_server_name on;
    proxy_set_header Host $proxy_host;
    proxy_set_header Range $http_range;
    proxy_set_header If-Range $http_if_range;
    proxy_buffering off;
    proxy_request_buffering off;
    proxy_max_temp_file_size 0;
}
# === Link Proxy acceleration (end) ===
NGINX;

    $local_accel_block = agdev_lp_build_copy_block( 'server block (nginx.conf)', $local_accel_config, 'agdev_lp_local_nginx', true );

    $apache_vhost_cfg = <<<'APACHEVHOST'
# === Link Proxy acceleration - Apache (start) ===
SSLProxyEngine On
ProxyRequests Off

<Proxy "*">
    Require all granted
</Proxy>

RewriteMap unescape int:unescape
# === Link Proxy acceleration - Apache (end) ===
APACHEVHOST;

    $apache_htaccess_cfg = str_replace( '__SIG__', $apache_secret_cfg, <<<'APACHEHTACCESS'
# === Link Proxy acceleration - Apache (start) ===
RewriteEngine On
RewriteCond %{QUERY_STRING} (?:^|&)sig=__SIG__
RewriteCond %{QUERY_STRING} (?:^|&)url=([^&]+)
RewriteRule ^_lp_proxy$ ${unescape:%1} [P,L,UnsafeAllow3F]
RewriteRule ^_lp_proxy$ - [F,L]
# === Link Proxy acceleration - Apache (end) ===
APACHEHTACCESS
    );

    $apache_vhost_block    = agdev_lp_build_copy_block( 'VirtualHost (httpd.conf)', $apache_vhost_cfg, 'agdev_lp_apache_vhost', true );
    $apache_htaccess_block = agdev_lp_build_copy_block( '.htaccess', $apache_htaccess_cfg, 'agdev_lp_apache_htaccess', true );

    $proxy_help_html =
        '<h4>Proxy Server Configuration</h4>'
        . '<p style="margin-top: 0;">'
        . 'Deploy <code>agdev-link-proxy.php</code> on your proxy host, then apply one of the server configs below.'
        . '<br/><small><strong>Note:</strong> Use Nginx config only for Nginx + PHP-FPM setups. On Apache-based setups, use the Apache config.</small>'
        . '</p>'
        . '<h5 style="margin: 16px 0 4px;">Nginx (for Nginx + PHP-FPM)</h5>'
        . '<p style="margin-top: 0;">'
        . 'Add inside the proxy host <code>server { }</code> block and adjust <code>fastcgi_pass</code> for your environment.'
        . '</p>'
        . $nginx_block
        . '<h5 style="margin: 16px 0 4px;">Apache (for Apache-based proxy hosts)</h5>'
        . '<p style="margin-top: 0;">'
        . 'Apply both snippets below on the proxy host. Requires <code>mod_proxy</code>, <code>mod_proxy_http</code>, and <code>mod_rewrite</code>.'
        . '<br/><small><strong>Important:</strong> This config already includes the generated Apache secret from the Tools section.</small>'
        . '<br/><small>If Apache acceleration is unavailable, the proxy script falls back to direct cURL streaming.</small>'
        . '</p>'
        . $apache_vhost_proxy_block
        . '<br/>'
        . $apache_htaccess_proxy_block;

    $enabled_checked = $enabled ? 'checked' : '';

    echo <<<HTML
        <h2>Link Proxy</h2>
        <p>When enabled, YOURLS will serve matching URLs from allowed hosts directly instead of redirecting.</p>
        <form method="post">
            <input type="hidden" name="nonce" value="$nonce" />
            <p style="margin-top: 0;">
                <label>
                    <input type="checkbox" name="agdev_lp_enabled" $enabled_checked />
                    Enable link proxy
                </label>
                <br/>
                <small>Global switch for both local streaming and external proxy redirect handling.</small>
            </p>
            <p><input type="submit" name="agdev_lp_save" value="Save settings" class="button" /></p>
            <div class="agdev-lp-section">
                <h3>Local Link Proxy</h3>
                <p style="margin-top: 0;">
                    These settings stream files directly from this YOURLS server. This can create load and may be
                    interrupted by PHP execution limits or server timeouts.
                    <br/>
                    <small>Current PHP max_execution_time: $max_exec_display</small>
                    <br/>
                    $curl_note
                </p>
                <p>
                    <label for="agdev_lp_hosts">Target domains (final URL hosts)</label><br/>
                    <textarea id="agdev_lp_hosts" name="agdev_lp_hosts" rows="4" cols="60" placeholder="example.com&#10;*.sharepoint.com&#10;files.example.net">$hosts</textarea>
                    <br/>
                    <small>Comma or newline separated, supports <code>*.domain</code>. Wildcard matches any subdomain depth. Example: <code>*.example.com</code> matches <code>a.example.com</code> and <code>b.c.example.com</code>, but not <code>example.com</code>.</small>
                    $hosts_note
                </p>
                <p>
                    <label for="agdev_lp_timeout">Upstream timeout (seconds)</label><br/>
                    <input type="number" id="agdev_lp_timeout" name="agdev_lp_timeout" value="$timeout" min="1" max="300" />
                    <br/>
                    <small>Maximum time to wait for the upstream server when streaming locally.</small>
                </p>
                <p>
                    <label for="agdev_lp_max_redirs">Max redirects</label><br/>
                    <input type="number" id="agdev_lp_max_redirs" name="agdev_lp_max_redirs" value="$max_redirs" min="0" max="10" />
                    <br/>
                    <small>Limit how many redirects the upstream can return before aborting.</small>
                </p>
                <h4>Download Acceleration</h4>
                <h5 style="margin: 16px 0 4px;">Acceleration mode</h5>
                <label><input type="radio" name="agdev_lp_acceleration_mode" value="curl" $accel_curl /> No acceleration (cURL only)</label><br/>
                <label><input type="radio" name="agdev_lp_acceleration_mode" value="nginx" $accel_nginx /> Acceleration via Nginx</label><br/>
                <label><input type="radio" name="agdev_lp_acceleration_mode" value="apache" $accel_apache /> Acceleration via Apache</label><br/>
                <small>Only one mode can be active at a time. Nginx mode still keeps cURL fallback when Nginx acceleration is not configured.</small>
                <h5 style="margin: 16px 0 4px;">Nginx Acceleration (optional)</h5>
                <p style="margin-top: 0;">
                    Add inside the <code>server { }</code> block for the YOURLS site.
                    Works for Nginx-only and Nginx (front) + Apache (back) setups.
                    <br/><small><strong>Note:</strong> On Apache-only setups, use the Apache Acceleration section below instead.</small>
                </p>
                $local_accel_block
                <h5 style="margin: 16px 0 4px;">Apache Acceleration (optional)</h5>
                <p style="margin-top: 0;">
                    On pure Apache setups (no Nginx in front), you can offload file proxying to Apache's
                    <code>mod_proxy</code> instead of PHP cURL. Apply the two config snippets to your server,
                    and Apache will handle the streaming.
                    Requires <code>mod_proxy</code>, <code>mod_proxy_http</code>, and <code>mod_rewrite</code>.
                    <br/><small><strong>Note:</strong> Do not use this if Nginx is already handling
                    requests - use the Nginx config above instead.</small>
                    <br/><small><strong>Note:</strong> The generated Apache secret from the Tools section is already inserted into this config.</small>
                </p>
                $apache_vhost_block
                <br/>
                $apache_htaccess_block
            </div>
            <hr/>
            <div class="agdev-lp-section">
                <h3>External Proxy</h3>
                <p style="margin-top: 0;">
                    Optional: if you set a Proxy URL and Shared Secret, clicks will be redirected to your external
                    proxy server which downloads the file and serves it to the user. This keeps heavy traffic off the
                    YOURLS host.
                    <br/>
                    <small>$proxy_status</small>
                </p>
                <p>
                    <label for="agdev_lp_proxy_url">Proxy URL (base)</label><br/>
                    <input type="text" id="agdev_lp_proxy_url" name="agdev_lp_proxy_url" value="$proxy_url" size="60" placeholder="https://proxy.example.com" />
                    <br/>
                    <small>The plugin appends <code>/_lp/&lt;keyword&gt;</code> and signs the request.</small>
                </p>
                <p>
                    <label for="agdev_lp_shared_secret">Shared Secret</label><br/>
                    <input type="text" id="agdev_lp_shared_secret" name="agdev_lp_shared_secret" value="$shared_secret" size="60" />
                    <input type="button" id="agdev_lp_generate_secret" value="Generate" class="button" />
                    <input type="button" id="agdev_lp_clear_secret" value="Clear" class="button" />
                    <input type="button" id="agdev_lp_copy_shared_secret" value="Copy" class="button" />
                    <br/>
                    <small>Must match the secret inside <code>agdev-link-proxy.php</code>.</small>
                </p>
                <p>
                    $download_html
                </p>
                $proxy_help_html
            </div>
            <hr/>
            <div class="agdev-lp-section">
                <h3>Tools</h3>
                <p style="margin-top: 0;">
                    Apache Proxy Secret is generated automatically and reused in all Apache snippets in this page.
                    Use this section if you need to rotate the secret.
                </p>
                <p>
                    <label for="agdev_lp_apache_secret">Apache Proxy Secret</label><br/>
                    <input type="text" id="agdev_lp_apache_secret" value="$apache_secret_val" size="60" readonly />
                    <input type="button" id="agdev_lp_copy_apache_secret" value="Copy" class="button" />
                    <br/>
                    <small>After regeneration, update Apache configs on every server where these snippets are used.</small>
                </p>
                <p>
                    <input
                        type="submit"
                        name="agdev_lp_regenerate_apache_secret"
                        value="Regenerate Apache Secret"
                        class="button"
                        onclick="return confirm('Regenerate Apache secret? Existing Apache configs will stop working until updated.');"
                    />
                </p>
            </div>
            <p><input type="submit" name="agdev_lp_save" value="Save settings" class="button" /></p>
        </form>
HTML;
}

function agdev_lp_sanitize_hosts( string $input ): string {
    $hosts = [];
    foreach ( preg_split( '/[\s,]+/', $input ) as $part ) {
        $part = trim( $part );
        if ( '' === $part ) {
            continue;
        }
        if ( str_contains( $part, '://' ) ) {
            $parsed = parse_url( $part );
            if ( false !== $parsed && ! empty( $parsed['host'] ) ) {
                $part = $parsed['host'];
            } else {
                continue;
            }
        }
        $part = preg_replace( '/^([^\\/]+).*/', '$1', $part );
        $part = strtolower( trim( $part ) );
        if ( '' !== $part ) {
            $hosts[] = $part;
        }
    }
    return implode( "\n", array_values( array_unique( $hosts ) ) );
}

function agdev_lp_sanitize_proxy_url( string $input ): string {
    $value = trim( $input );
    if ( '' === $value ) {
        return '';
    }
    return yourls_sanitize_url( rtrim( $value ), 'display' );
}

function agdev_lp_sanitize_shared_secret( string $input ): string {
    return trim( $input );
}

function agdev_lp_sanitize_acceleration_mode( string $input ): string {
    $mode = strtolower( trim( $input ) );
    $allowed = [ 'curl', 'nginx', 'apache' ];
    if ( in_array( $mode, $allowed, true ) ) {
        return $mode;
    }
    return 'curl';
}

function agdev_lp_build_proxy_link( string $proxy_url, string $keyword, string $shared_secret ): string {
    $base = rtrim( $proxy_url, '/' );
    $ts   = time();
    $sig  = hash_hmac( 'sha256', $keyword . '|' . $ts, $shared_secret );
    return $base . '/_lp/' . rawurlencode( $keyword ) . '?ts=' . $ts . '&sig=' . $sig;
}

function agdev_lp_download_script(): void {
    $proxy_url     = trim( (string) agdev_lp_get_option( 'proxy_url' ) );
    $shared_secret = trim( (string) agdev_lp_get_option( 'shared_secret' ) );
    $apache_secret = agdev_lp_apache_secret();
    if ( '' === $proxy_url || '' === $shared_secret ) {
        agdev_lp_fail_response( 'Proxy URL and Shared Secret are required to download this script.', 400 );
    }

    $api_url       = rtrim( yourls_get_yourls_site(), '/' ) . '/yourls-api.php';
    $api_signature = (string) yourls_auth_signature();
    $allowed_hosts = agdev_lp_get_allowed_hosts();

    $template_path = dirname( __FILE__ ) . '/agdev-link-proxy.php';
    if ( ! is_readable( $template_path ) ) {
        agdev_lp_fail_response( 'Template not found', 500 );
    }

    $template = file_get_contents( $template_path );
    if ( false === $template ) {
        agdev_lp_fail_response( 'Template not readable', 500 );
    }

    $script = agdev_lp_fill_proxy_template( $template, $shared_secret, $api_url, $api_signature, $allowed_hosts, $apache_secret );

    header( 'Content-Type: application/x-php' );
    header( 'Content-Disposition: attachment; filename=agdev-link-proxy.php' );
    header( 'Content-Length: ' . strlen( $script ) );
    echo $script;
    exit;
}

function agdev_lp_fill_proxy_template( string $template, string $shared_secret, string $api_url, string $api_signature, array $allowed_hosts, string $apache_secret ): string {
    $hosts_lines = [];
    foreach ( $allowed_hosts as $host ) {
        $hosts_lines[] = "    '" . agdev_lp_php_string( $host ) . "',";
    }

    return strtr( $template, [
        '__AGDEV_LP_SHARED_SECRET__' => agdev_lp_php_string( $shared_secret ),
        '__AGDEV_LP_API_URL__'       => agdev_lp_php_string( $api_url ),
        '__AGDEV_LP_API_SIGNATURE__' => agdev_lp_php_string( $api_signature ),
        '__AGDEV_LP_APACHE_SECRET__' => agdev_lp_php_string( $apache_secret ),
        '__AGDEV_LP_ALLOWED_HOSTS__' => $hosts_lines ? implode( "\n", $hosts_lines ) : '',
        '__AGDEV_LP_USER_AGENT__'    => agdev_lp_php_string( agdev_lp_user_agent() ),
    ] );
}

function agdev_lp_php_string( string $value ): string {
    return str_replace( [ '\\', "'" ], [ '\\\\', "\\'" ], $value );
}

function agdev_lp_build_copy_block( string $title, string $code, string $id, bool $collapsible = false ): string {
    $title_esc = yourls_esc_html( $title );
    $code_esc  = yourls_esc_html( $code );
    $id_esc    = yourls_esc_attr( $id );
    $icon      = agdev_lp_copy_icon();

    $copy_btn = '<button type="button" class="agdev-lp-copy" data-target="' . $id_esc . '">' . $icon . '<span>Copy</span></button>';

    if ( $collapsible ) {
        return
            '<div class="agdev-lp-code">'
            . '<div class="agdev-lp-code-header">'
            . '<button type="button" class="agdev-lp-toggle" aria-expanded="false" data-target="' . $id_esc . '">'
            . '<span class="agdev-lp-toggle-icon">&#9654;</span>'
            . ' <span>' . $title_esc . '</span>'
            . '</button>'
            . $copy_btn
            . '</div>'
            . '<pre id="' . $id_esc . '" style="display:none">' . $code_esc . '</pre>'
            . '</div>';
    }

    return
        '<div class="agdev-lp-code">'
        . '<div class="agdev-lp-code-header">'
        . '<span>' . $title_esc . '</span>'
        . $copy_btn
        . '</div>'
        . '<pre id="' . $id_esc . '">' . $code_esc . '</pre>'
        . '</div>';
}

function agdev_lp_copy_icon(): string {
    return '<svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">'
        . '<rect x="5" y="1" width="10" height="12" rx="1" ry="1" fill="none" stroke="currentColor" stroke-width="1"/>'
        . '<rect x="1" y="5" width="10" height="10" rx="1" ry="1" fill="none" stroke="currentColor" stroke-width="1"/>'
        . '</svg>';
}
