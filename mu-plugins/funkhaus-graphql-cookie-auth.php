<?php
/**
 * Plugin Name: Funkhaus GraphQL cookie auth
 * Description: Lets the site's own headless frontend use an editor's login for read-only GraphQL queries (frontend toolbar, draft previews), and runs every other cookie-only GraphQL request as a guest. Same rule on every WPGraphQL version.
 * Version:     1.0.0
 *
 * A must-use plugin: upload it to wp-content/mu-plugins/ and it runs, no activation.
 * Delete the file to undo. Source and the list of sites running it: fuxt-backend, mu-plugins/.
 *
 * Background
 * ----------
 * Our Nuxt 2 frontends send GraphQL requests with the WordPress login cookie and no nonce.
 *
 * - WPGraphQL before 2.5.4 checked the nonce only after running the query, so those requests ran
 *   as the editor. That made the toolbar and previews work, but it also let any other website an
 *   editor opens read drafts and run mutations as them, whenever the browser sends the login
 *   cookie cross-site (SameSite=None in Chrome).
 * - WPGraphQL 2.5.4 and later check first, and run them as a guest: the toolbar disappears and
 *   draft previews 404 or render blank.
 *   SEE https://github.com/wp-graphql/wp-graphql/pull/3448
 *
 * The rule, on every version
 * --------------------------
 * A request authenticated only by the login cookie (no nonce, no Authorization header) keeps the
 * user only when:
 *   1. its Origin header is the site's frontend (home_url). Browsers set Origin themselves, so
 *      another website can't claim to be the frontend.
 *   2. every operation in it is a query, checked on the parsed GraphQL document.
 * Everything else runs as a guest, including anything this file can't read with certainty: no
 * Origin, a persisted query id, a non-JSON body, a document that doesn't parse.
 *
 * A request with a nonce keeps the user only when the nonce is valid (older WPGraphQL ran the
 * query first and checked afterwards). Requests with an Authorization header (Application
 * Passwords, JWT) are left to WPGraphQL.
 *
 * This trusts code running on the frontend origin (our app, GTM, Klaviyo) to read as the editor.
 * WordPress core already trusts that origin: admin-ajax.php hands it a REST nonce on request.
 */

namespace Funkhaus\GraphQLCookieAuth;

defined( 'ABSPATH' ) || exit;

/**
 * Origins that may use the login cookie without a nonce. By default only the frontend (home_url).
 *
 * @return string[] Lowercase origins, like https://example.com.
 */
function allowed_origins() {
	$origins = array();
	$home    = wp_parse_url( home_url() );

	if ( ! empty( $home['scheme'] ) && ! empty( $home['host'] ) ) {
		$port      = empty( $home['port'] ) ? '' : ':' . $home['port'];
		$origins[] = strtolower( $home['scheme'] . '://' . $home['host'] . $port );
	}

	/**
	 * Filters the origins that may use the login cookie for read-only GraphQL queries without a nonce.
	 *
	 * @param string[] $origins Lowercase origins, like https://example.com. Default: the home_url origin.
	 */
	return array_map( 'strtolower', (array) apply_filters( 'funkhaus_graphql_cookie_auth_origins', $origins ) );
}

/**
 * Whether the request's Origin header is one of the allowed origins.
 *
 * @return bool
 */
function is_from_frontend() {
	$origin = strtolower( untrailingslashit( (string) get_http_origin() ) );

	return '' !== $origin && in_array( $origin, allowed_origins(), true );
}

/**
 * The GraphQL documents this HTTP request will run. Null when they can't be read with certainty.
 *
 * @return string[]|null
 */
function request_documents() {
	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';

	if ( 'GET' === $method ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only parsed, never output.
		$query = isset( $_GET['query'] ) ? wp_unslash( $_GET['query'] ) : null;

		return is_string( $query ) ? array( $query ) : null;
	}

	if ( 'POST' !== $method ) {
		return null;
	}

	// WPGraphQL reads the same body. php://input can be read more than once.
	$body = json_decode( (string) file_get_contents( 'php://input' ), true ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsRemoteFile
	if ( ! is_array( $body ) || empty( $body ) ) {
		return null;
	}

	// One operation is an object. A batch is a list of them.
	$is_single  = array_key_exists( 'query', $body ) || array_key_exists( 'queryId', $body ) || array_key_exists( 'id', $body );
	$operations = $is_single ? array( $body ) : $body;
	$documents  = array();

	foreach ( $operations as $operation ) {
		if ( ! is_array( $operation ) || ! isset( $operation['query'] ) || ! is_string( $operation['query'] ) ) {
			return null;
		}
		$documents[] = $operation['query'];
	}

	return $documents;
}

/**
 * Whether every operation in every document is a query (no mutations, no subscriptions).
 *
 * @param string[] $documents GraphQL documents.
 * @return bool
 */
function is_read_only( array $documents ) {
	if ( ! class_exists( '\GraphQL\Language\Parser' ) ) {
		return false;
	}

	foreach ( $documents as $document ) {
		try {
			$ast = \GraphQL\Language\Parser::parse( $document );
		} catch ( \Throwable $e ) {
			return false;
		}

		$has_operation = false;
		foreach ( $ast->definitions as $definition ) {
			if ( ! $definition instanceof \GraphQL\Language\AST\OperationDefinitionNode ) {
				continue;
			}
			if ( 'query' !== $definition->operation ) {
				return false;
			}
			$has_operation = true;
		}

		if ( ! $has_operation ) {
			return false;
		}
	}

	return true;
}

/**
 * Whether this request may keep the logged-in user without a nonce: a read-only request from the frontend.
 *
 * @return bool
 */
function frontend_may_use_cookie() {
	static $allowed = null;

	if ( null === $allowed ) {
		$documents = is_from_frontend() ? request_documents() : null;
		$allowed   = null !== $documents && is_read_only( $documents );
	}

	return $allowed;
}

/**
 * The nonce sent with the request, or null. Empty-ish values count as none, as in WPGraphQL.
 *
 * @return string|null
 */
function request_nonce() {
	$nonce = null;

	// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Verified below with wp_verify_nonce().
	if ( isset( $_REQUEST['_wpnonce'] ) ) {
		$nonce = wp_unslash( $_REQUEST['_wpnonce'] );
	} elseif ( isset( $_SERVER['HTTP_X_WP_NONCE'] ) ) {
		$nonce = wp_unslash( $_SERVER['HTTP_X_WP_NONCE'] );
	}
	// phpcs:enable

	if ( ! is_string( $nonce ) || in_array( $nonce, array( '', 'null', 'undefined', 'false', '0' ), true ) ) {
		return null;
	}

	return $nonce;
}

/**
 * Whether the request carries an Authorization header (Application Passwords, JWT, OAuth).
 *
 * @return bool
 */
function has_authorization_header() {
	return ! empty( $_SERVER['HTTP_AUTHORIZATION'] ) || ! empty( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] );
}

/*
 * WPGraphQL 2.5.4 and later: its own check runs first and would make a cookie-only request a
 * guest. Let read-only requests from the frontend through. Older versions never call this filter.
 */
add_filter(
	'graphql_cookie_auth_require_nonce',
	static function ( $require_nonce ) {
		return frontend_may_use_cookie() ? false : $require_nonce;
	}
);

/*
 * Every version: runs after WPGraphQL's own check (2.5.4+) and before the query executes (all
 * versions), so older versions get the same rule they lacked.
 */
add_action(
	'graphql_process_http_request',
	static function () {
		if ( ! is_user_logged_in() || has_authorization_header() ) {
			return;
		}

		$nonce = request_nonce();
		if ( null !== $nonce ) {
			if ( ! wp_verify_nonce( $nonce, 'wp_rest' ) && ! wp_verify_nonce( $nonce, 'wp_graphql' ) ) {
				wp_set_current_user( 0 );
			}
			return;
		}

		if ( ! frontend_may_use_cookie() ) {
			wp_set_current_user( 0 );
		}
	}
);
