<?php
/*
Plugin Name: OIDC sign-in
Description: Adds "Sign in with Kanidm" (OpenID Connect) to the login page. Configured with environment variables, no Composer needed.
Version: 1.0.0
Author: Pablo Morales
Author URI: https://lifeofpablo.com
*/

// No direct call
if ( !defined( 'YOURLS_ABSPATH' ) ) die();

require_once __DIR__ . '/Jwt.php';
require_once __DIR__ . '/Oidc.php';

/** Read a setting from the environment, or from the file named by NAME_FILE (Docker secrets). */
function pabs_oidc_env( string $name, string $default = '' ): string {
    $file = getenv( $name . '_FILE' );
    if ( is_string( $file ) && $file !== '' ) {
        return is_readable( $file ) ? trim( (string) file_get_contents( $file ) ) : '';
    }
    $value = getenv( $name );
    return is_string( $value ) && trim( $value ) !== '' ? trim( $value ) : $default;
}

/**
 * A list of people, each optionally paired with a YOURLS account: "me@example.com, you@example.com=editor".
 * Returns person => YOURLS user; people without a pairing get $default.
 */
function pabs_oidc_people( string $name, string $default ): array {
    $people = [];
    foreach ( preg_split( '/[\s,]+/', pabs_oidc_env( $name ), -1, PREG_SPLIT_NO_EMPTY ) as $entry ) {
        $at = strrpos( $entry, '=' );
        $people[ $at === false ? $entry : substr( $entry, 0, $at ) ] = $at === false ? $default : substr( $entry, $at + 1 );
    }
    return $people;
}

function pabs_oidc_config(): array {
    global $yourls_user_passwords;
    // The existing YOURLS account people sign in as, so its cookie and API token work as usual.
    $user = pabs_oidc_env( 'YOURLS_OIDC_USER', (string) array_key_first( (array) $yourls_user_passwords ) );
    return [
        'issuer'        => rtrim( pabs_oidc_env( 'YOURLS_OIDC_ISSUER' ), '/' ),
        'client_id'     => pabs_oidc_env( 'YOURLS_OIDC_CLIENT_ID' ),
        'client_secret' => pabs_oidc_env( 'YOURLS_OIDC_CLIENT_SECRET' ),
        'scopes'        => pabs_oidc_env( 'YOURLS_OIDC_SCOPES', 'openid email profile' ),
        'emails'        => array_change_key_case( pabs_oidc_people( 'YOURLS_OIDC_ALLOWED_EMAILS', $user ) ),
        'subjects'      => pabs_oidc_people( 'YOURLS_OIDC_ALLOWED_SUBJECTS', $user ),
        'redirect_uri'  => rtrim( YOURLS_SITE, '/' ) . '/admin/',
    ];
}

/** What is missing from the configuration, or '' when it is complete. */
function pabs_oidc_problem(): string {
    global $yourls_user_passwords;
    $c = pabs_oidc_config();
    foreach ( [ 'issuer', 'client_id', 'client_secret' ] as $key ) {
        if ( $c[$key] === '' ) {
            return 'YOURLS_OIDC_' . strtoupper( $key ) . ' is not set.';
        }
    }
    if ( !$c['emails'] && !$c['subjects'] ) {
        return 'Set YOURLS_OIDC_ALLOWED_EMAILS or YOURLS_OIDC_ALLOWED_SUBJECTS: nobody is allowed in yet.';
    }
    foreach ( [ ...array_values( $c['emails'] ), ...array_values( $c['subjects'] ) ] as $user ) {
        if ( $user === '' || !isset( $yourls_user_passwords[$user] ) ) {
            return 'Someone is paired with "' . $user . '", which is not an existing YOURLS user.';
        }
    }
    return '';
}

/** The page being viewed, without the sign-in and sign-out parameters. Always on this site. */
function pabs_oidc_current_url( array $extra = [] ): string {
    $site  = parse_url( YOURLS_SITE );
    $base  = $site['scheme'] . '://' . $site['host'] . ( isset( $site['port'] ) ? ':' . $site['port'] : '' );
    $path  = explode( '?', (string) ( $_SERVER['REQUEST_URI'] ?? '/admin/' ), 2 )[0];
    $query = $_GET;
    if ( ( $query['action'] ?? '' ) === 'logout' ) {
        unset( $query['action'], $query['nonce'] );
    }
    unset( $query['oidc'], $query['code'], $query['state'], $query['error'], $query['error_description'] );
    $query = http_build_query( $query + $extra );
    return $base . '/' . ltrim( $path, '/' ) . ( $query !== '' ? '?' . $query : '' );
}

// Runs after YOURLS has checked its own cookie, password or API token. Those keep working untouched.
yourls_add_filter( 'is_valid_user', 'pabs_oidc_is_valid_user' );
function pabs_oidc_is_valid_user( $valid ) {
    global $pabs_oidc_error, $pabs_oidc_return;
    if ( $valid || yourls_is_API() || ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'GET' ) {
        return $valid;
    }
    $starting  = ( $_GET['oidc'] ?? '' ) === 'login';
    $returning = isset( $_GET['state'] ) && ( isset( $_GET['code'] ) || isset( $_GET['error'] ) );
    if ( ( !$starting && !$returning ) || pabs_oidc_problem() !== '' ) {
        return $valid;
    }

    try {
        $oidc = new PabsOidc\Oidc( pabs_oidc_config() );
        if ( $starting ) {
            yourls_redirect( $oidc->begin( pabs_oidc_current_url() ), 302 );
            exit;
        }
        [ $user, $pabs_oidc_return ] = $oidc->finish( $_GET );
        yourls_set_user( $user );
        return true; // YOURLS now sets its own login cookie
    } catch ( PabsOidc\UserError $e ) {
        $pabs_oidc_error = $e->getMessage();
    } catch ( Throwable $e ) {
        $pabs_oidc_error = 'Sign-in did not work. Try again, or use your password.';
    }
    error_log( 'YOURLS OIDC: ' . preg_replace( '/[[:cntrl:]]+/', ' ', $e->getMessage() ) );
    return false;
}

// Once signed in, go back to the page that asked for it, which also drops the code from the address bar.
yourls_add_action( 'auth_successful', 'pabs_oidc_go_back' );
function pabs_oidc_go_back() {
    global $pabs_oidc_return;
    if ( !empty( $pabs_oidc_return ) ) {
        yourls_redirect( $pabs_oidc_return, 302 );
        exit;
    }
}

yourls_add_action( 'login_form_top', 'pabs_oidc_show_error' );
function pabs_oidc_show_error() {
    global $pabs_oidc_error;
    if ( !empty( $pabs_oidc_error ) ) {
        echo '<p class="error" role="alert">' . yourls_esc_html( $pabs_oidc_error ) . '</p>';
    }
}

// Above the username and password, below any error
yourls_add_action( 'login_form_top', 'pabs_oidc_button' );
function pabs_oidc_button() {
    if ( pabs_oidc_problem() !== '' ) {
        return;
    }
    $url   = pabs_oidc_current_url( [ 'oidc' => 'login' ] );
    $label = pabs_oidc_env( 'YOURLS_OIDC_LABEL', 'Sign in with Kanidm' );
    echo '<p><a id="oidc-login" href="' . htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' ) . '" style="display: block; box-sizing: border-box; '
        . 'padding: 10px 12px; border-radius: 4px; background: #1f5f8b; color: #fff; font-weight: bold; text-align: center; text-decoration: none;">'
        . yourls_esc_html( $label ) . '</a></p>'
        . '<p style="text-align: center;">or use your password</p>';
}

yourls_add_action( 'admin_init', 'pabs_oidc_notice' );
function pabs_oidc_notice() {
    $problem = pabs_oidc_problem();
    if ( $problem !== '' ) {
        yourls_add_notice( 'OIDC sign-in is off. ' . yourls_esc_html( $problem ) );
    }
}
