<?php
/**
 * Plugin Name: Funkhaus login cookies
 * Description: Stops the fuxt backend theme's cookie manager from bouncing wp-admin logins. Safe on any host; does nothing harmful when the theme is not active.
 *
 * The fuxt backend theme (functions/class-cookiemanager.php, or functions/cookie-manager.php in
 * older copies) writes the WordPress login cookies itself, with the Domain and SameSite stored in
 * the fuxt_cookie_domain and fuxt_cookie_samesite options, and stops core from writing or clearing
 * its own. Login then bounces back to wp-login.php when:
 *
 *   1. SameSite=None is sent without Secure (older copies default to None). Browsers drop it.
 *   2. The stored domain is not a parent of the host being used (temporary or staging domains,
 *      database copies), or is a domain shared between sites (.kinsta.cloud). Browsers drop it.
 *   3. A copy of the cookie exists on another domain (e.g. a host-only one that core set while a
 *      default theme was active). The theme only clears its configured domain, the browser sends
 *      the oldest copy first and PHP keeps the first, so a stale copy shadows every new login.
 *
 * The same fixes are in fuxt-backend itself (branch login-cookies). Remove this file from a site
 * once its theme has them.
 */

/**
 * Parent domains of a host that a cookie may be set on, e.g. api.example.com gives
 * .api.example.com and .example.com.
 */
function funkhaus_login_cookie_wildcards( $host ) {
	$host = strtolower( (string) $host );
	if ( '' === $host || filter_var( $host, FILTER_VALIDATE_IP ) ) {
		return array();
	}

	// Domains shared between unrelated sites. Not a full public-suffix check.
	$shared_suffixes = apply_filters( 'fuxt_cookie_shared_suffixes', array( 'kinsta.cloud', 'flywheelsites.com', 'flywheelstaging.com' ) );

	$parts     = explode( '.', $host );
	$wildcards = array();
	for ( $i = count( $parts ) - 2; $i >= 0; $i-- ) {
		$domain = implode( '.', array_slice( $parts, $i ) );
		if ( ! in_array( $domain, $shared_suffixes, true ) ) {
			$wildcards[] = '.' . $domain;
		}
	}

	return $wildcards;
}

/**
 * Host of the current request without port. Empty under WP-CLI.
 */
function funkhaus_login_cookie_request_host() {
	if ( empty( $_SERVER['HTTP_HOST'] ) ) {
		return '';
	}

	return (string) preg_replace( '/:\d+$/', '', strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) ) );
}

/**
 * Every domain a login cookie could be stored on for this site. Empty string is a host-only cookie.
 */
function funkhaus_login_cookie_domains() {
	return array_values(
		array_unique(
			array_merge(
				array( '', (string) COOKIE_DOMAIN ),
				funkhaus_login_cookie_wildcards( wp_parse_url( site_url(), PHP_URL_HOST ) ),
				funkhaus_login_cookie_wildcards( funkhaus_login_cookie_request_host() )
			)
		)
	);
}

/**
 * Expire the login cookies on every candidate domain.
 */
function funkhaus_login_cookie_expire_all() {
	if ( headers_sent() ) {
		return;
	}

	$time = time() - YEAR_IN_SECONDS;
	foreach ( funkhaus_login_cookie_domains() as $domain ) {
		setcookie( AUTH_COOKIE, ' ', $time, ADMIN_COOKIE_PATH, $domain );
		setcookie( SECURE_AUTH_COOKIE, ' ', $time, ADMIN_COOKIE_PATH, $domain );
		setcookie( AUTH_COOKIE, ' ', $time, PLUGINS_COOKIE_PATH, $domain );
		setcookie( SECURE_AUTH_COOKIE, ' ', $time, PLUGINS_COOKIE_PATH, $domain );
		setcookie( LOGGED_IN_COOKIE, ' ', $time, COOKIEPATH, $domain );
		setcookie( LOGGED_IN_COOKIE, ' ', $time, SITECOOKIEPATH, $domain );
	}
}

// Cause 3. On login this runs before the theme (priority 10) and core write the new cookies, so the
// new ones follow the expiries in the response and win. On logout it clears what the theme skips.
add_action( 'set_auth_cookie', 'funkhaus_login_cookie_expire_all', 1, 0 );
add_action( 'clear_auth_cookie', 'funkhaus_login_cookie_expire_all', 20, 0 );

/**
 * Cause 1. SameSite=None only when both the auth cookie (is_ssl) and the logged-in cookie
 * (https home) will be Secure. Empty means no SameSite attribute, which browsers treat as Lax.
 */
function funkhaus_login_cookie_samesite( $value ) {
	if ( 'None' === $value && ! ( is_ssl() && 'https' === wp_parse_url( get_option( 'home' ), PHP_URL_SCHEME ) ) ) {
		return '';
	}

	return $value;
}
add_filter( 'option_fuxt_cookie_samesite', 'funkhaus_login_cookie_samesite' );
add_filter( 'default_option_fuxt_cookie_samesite', 'funkhaus_login_cookie_samesite' );

/**
 * Cause 2. Ignore a stored domain the current host is not part of. Empty makes the theme fall
 * back to COOKIE_DOMAIN. The settings screen is left alone so saving it does not wipe the value.
 */
function funkhaus_login_cookie_domain( $value ) {
	global $pagenow;

	$host = funkhaus_login_cookie_request_host();
	if ( empty( $value ) || '' === $host || in_array( $pagenow, array( 'options-general.php', 'options.php' ), true ) ) {
		return $value;
	}

	return in_array( $value, funkhaus_login_cookie_wildcards( $host ), true ) ? $value : '';
}
add_filter( 'option_fuxt_cookie_domain', 'funkhaus_login_cookie_domain' );
