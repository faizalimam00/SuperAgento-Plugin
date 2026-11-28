<?php
/** Route-local bearer authorization; never installs a global authentication hook. */
namespace KriyoAI;

defined( 'ABSPATH' ) || exit;

final class Access {
	public static function error( string $code, string $message, int $status = 400, array $extra = array() ): \WP_Error {
		return new \WP_Error( 'kriyo_' . $code, $message, array_merge( array( 'status' => $status ), $extra ) );
	}

	public static function auth( \WP_REST_Request $request, bool $rate = true ) {
		if ( ! is_ssl() || 'https' !== wp_parse_url( home_url(), PHP_URL_SCHEME ) ) {
			return self::error( 'https_required', 'HTTPS is required.', 403 );
		}
		$s = Config::get();
		if ( ! $s['enabled'] ) {
			return self::error( 'connection_disabled', 'The administrator has disabled this connection.', 403 );
		}
		$header = $request->get_header( 'authorization' );
		$c      = get_option( 'kriyo_ai_credential', array() );
		if ( ! preg_match( '/^Bearer (kriyo_[a-f0-9]{64})$/D', $header, $match ) || empty( $c['hash'] ) || ! hash_equals( $c['hash'], hash( 'sha256', $match[1] ) ) ) {
			$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
			if ( ! Store::rate( 'anonymous:' . hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) ), 30 ) ) {
				return self::error( 'rate_limited', 'Too many requests. Retry after one minute.', 429 );
			}
			return self::error( 'invalid_key', 'A valid connection key is required in the Authorization header.', 401 );
		}
		if ( $c['publisher'] !== $s['publisher'] || ! get_userdata( $c['publisher'] ) || ! user_can( $c['publisher'], 'edit_posts' ) ) {
			return self::error( 'publisher_unavailable', 'The publishing account is no longer permitted. Reconfigure the connection.', 403 );
		}
		$write = ! in_array( $request->get_method(), array( 'GET', 'HEAD', 'OPTIONS' ), true );
		if ( $write && ! $s['publishing'] ) {
			return self::error( 'publishing_disabled', 'Publishing is disabled. Content and media cannot be changed.', 403 );
		}
		$route = $request->get_route();
		$scope = 'discover';
		if ( str_contains( $route, '/content/' ) ) {
			$scope = $write ? 'content:write' : 'content:read';
		} elseif ( str_contains( $route, '/products' ) && ! str_ends_with( $route, '/schema' ) ) {
			$scope = $write ? 'products:write' : 'products:read';
		} elseif ( str_ends_with( $route, '/media' ) ) {
			$scope = 'media:write';
		}
		if ( ! in_array( $scope, $c['scopes'], true ) || ! in_array( $scope, $s['scopes'], true ) ) {
			return self::error( 'scope_denied', 'This connection does not permit this operation.', 403 );
		}
		if ( str_contains( $route, '/products' ) && ( ! Config::woo_active() || ! $s['woo'] ) ) {
			return self::error( 'integration_unavailable', 'WooCommerce must be active and its integration enabled.', 403 );
		}
		if ( $rate && ! Store::rate( $c['id'] . ( $write ? ':write' : ':read' ), $write ? 30 : 120 ) ) {
			return self::error( 'rate_limited', 'Too many requests. Retry after one minute with the same request key.', 429 );
		}
		return $c;
	}

	public static function type( string $name, array $credential ) {
		$s     = Config::get();
		$types = Catalog::types();
		if ( ! isset( $types[ $name ] ) || ! in_array( $name, $s['types'], true ) || ! in_array( $name, $credential['types'], true ) || ! user_can( $credential['publisher'], $types[ $name ]->cap->edit_posts ) ) {
			return self::error( 'type_denied', 'This content type is not available to this connection.', 403 );
		}
		return $types[ $name ];
	}

	public static function object( int $id, string $type, array $credential, bool $write ) {
		$post = get_post( $id );
		if ( ! $post || $post->post_type !== $type || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
			return self::error( 'not_found', 'Content was not found for this type.', 404 );
		}
		if ( ! user_can( $credential['publisher'], $write ? 'edit_post' : 'read_post', $id ) ) {
			return self::error( 'object_denied', 'The publishing account cannot access this object.', 403 );
		}
		return $post;
	}

	public static function success( array $credential ): void {
		$current = get_option( 'kriyo_ai_credential', array() );
		if ( isset( $current['id'] ) && $current['id'] === $credential['id'] ) {
			$current['last_success'] = gmdate( 'c' );
			update_option( 'kriyo_ai_credential', $current, false );
		}
	}
}
