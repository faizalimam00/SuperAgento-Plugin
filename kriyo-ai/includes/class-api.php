<?php
/** Versioned API transport and idempotent dispatch. */
namespace KriyoAI;

defined( 'ABSPATH' ) || exit;

final class Api {
	public static function preflight( $result, $server, \WP_REST_Request $request ) {
		$route = $request->get_route();
		if ( '/' . NS !== $route && ! str_starts_with( $route, '/' . NS . '/' ) ) {
			return $result;
		}
		if ( strlen( $request->get_body() ) > 8 * MB_IN_BYTES ) {
			return Access::error( 'payload_too_large', 'The JSON payload exceeds 8 MiB.', 413 );
		}
		// Core handles OPTIONS and namespace indexes without dispatching our route callback.
		if ( 'OPTIONS' === $request->get_method() || '/' . NS === rtrim( $route, '/' ) ) {
			$credential = Access::auth( $request, false );
			if ( is_wp_error( $credential ) ) {
				return $credential;
			}
		}
		return $result;
	}

	public static function register(): void {
		$routes = array(
			'/site'                                   => 'GET',
			'/types'                                  => 'GET',
			'/types/(?P<type>[a-z0-9_-]+)/taxonomies' => 'GET',
			'/types/(?P<type>[a-z0-9_-]+)/taxonomies/(?P<taxonomy>[a-z0-9_-]+)/terms' => 'GET',
			'/content/(?P<type>[a-z0-9_-]+)'          => 'GET,POST',
			'/content/(?P<type>[a-z0-9_-]+)/(?P<id>[1-9][0-9]*)' => 'GET,PATCH',
			'/content/(?P<type>[a-z0-9_-]+)/(?P<id>[1-9][0-9]*)/publish' => 'POST',
			'/media'                                  => 'POST',
			'/products/schema'                        => 'GET',
			'/products'                               => 'GET,POST',
			'/products/taxonomies'                    => 'GET',
			'/products/taxonomies/(?P<taxonomy>[a-z0-9_-]+)/terms' => 'GET',
			'/products/(?P<id>[1-9][0-9]*)'           => 'GET,PATCH',
			'/products/(?P<id>[1-9][0-9]*)/publish'   => 'POST',
		);
		foreach ( $routes as $route => $methods ) {
			register_rest_route(
				NS,
				$route,
				array(
					'methods'             => $methods,
					'permission_callback' => array( self::class, 'permission' ),
					'callback'            => array( self::class, 'handle' ),
				)
			);
		}
	}

	public static function permission( \WP_REST_Request $r ) {
		$c = Access::auth( $r, false );
		return is_wp_error( $c ) ? $c : true;
	}

	public static function handle( \WP_REST_Request $r ) {
		$write  = ! in_array( $r->get_method(), array( 'GET', 'HEAD' ), true );
		$result = Store::locked(
			static function () use ( $r, $write ) {
				$c = Access::auth( $r );
				if ( is_wp_error( $c ) ) {
					return $c;
				}
				$q = $r->get_query_params();
				unset( $q['rest_route'] ); // WordPress's plain-permalink REST transport.
				if ( array_diff( array_keys( $q ), $write ? array() : array( 'page', 'per_page' ) ) ) {
					return Access::error( 'unsupported_parameter', 'Unsupported query parameter. Credentials belong only in the Authorization header.' );
				}
				foreach ( array(
					'page'     => 100000,
					'per_page' => 100,
				) as $key => $max ) {
					if ( isset( $q[ $key ] ) && ( ! preg_match( '/^[1-9][0-9]*$/D', (string) $q[ $key ] ) || (int) $q[ $key ] > $max ) ) {
						return Access::error( 'invalid_pagination', 'page must be 1–100000 and per_page must be 1–100.' );
					}
				}
				$route   = substr( $r->get_route(), strlen( '/' . NS ) );
				$path    = $r->get_url_params();
				$id      = isset( $path['id'] ) ? (int) $path['id'] : 0;
				$product = str_starts_with( $route, '/products' );
				$type    = $product ? 'product' : ( $path['type'] ?? '' );
				if ( $type && ! $product ) {
					$valid = Access::type( $type, $c );
					if ( is_wp_error( $valid ) ) {
						return $valid;
					}
				}
				if ( $product && ! user_can( $c['publisher'], 'edit_products' ) ) {
					return Access::error( 'product_denied', 'The publishing account cannot access products.', 403 );
				}
				if ( $id ) {
					$valid = Access::object( $id, $type, $c, $write );
					if ( is_wp_error( $valid ) ) {
						return $valid;
					}
				}
				$revision = Catalog::revision( $c );
				if ( ! $write ) {
					$data = self::read( $route, $path, $c, (int) ( $q['page'] ?? 1 ), (int) ( $q['per_page'] ?? 20 ) );
					if ( is_wp_error( $data ) ) {
						return $data;
					}
					Access::success( $c );
					return new \WP_REST_Response(
						$data,
						200,
						array(
							'X-Kriyo-Revision' => $revision,
							'Cache-Control'    => 'no-store',
						)
					);
				}
				if ( ! hash_equals( $revision, $r->get_header( 'x-kriyo-revision' ) ) ) {
					return Access::error( 'stale_configuration', 'Refresh site discovery and review the permissions before submitting again.', 409, array( 'configuration_revision' => $revision ) );
				}
				$key = $r->get_header( 'idempotency-key' );
				if ( ! preg_match( '/^[A-Za-z0-9._:-]{8,128}$/D', $key ) ) {
					return Access::error( 'idempotency_required', 'Every write requires an Idempotency-Key header of 8–128 safe ASCII characters.' );
				}
				if ( strlen( $r->get_body() ) > 8 * MB_IN_BYTES ) {
					return Access::error( 'payload_too_large', 'The JSON payload exceeds 8 MiB.', 413 );
				}
				if ( ! $r->is_json_content_type() ) {
					return Access::error( 'json_required', 'Use application/json.', 415 );
				}
				$object = json_decode( $r->get_body() );
				if ( ! is_object( $object ) || JSON_ERROR_NONE !== json_last_error() ) {
					return Access::error( 'invalid_json', 'The body must be a JSON object.' );
				}
				$data = json_decode( $r->get_body(), true );
				if ( str_ends_with( $route, '/publish' ) ) {
					if ( $data ) {
						return Access::error( 'unsupported_field', 'The publish operation accepts an empty JSON object only.' );
					}
					$data = array( 'status' => 'publish' );
				}
				// Basic/object authorization happens before replay. Payload validation is repeated only for new receipts.
				$receipt     = hash( 'sha256', get_current_blog_id() . ':' . $key );
				$fingerprint = hash( 'sha256', $c['id'] . $r->get_method() . $route . wp_json_encode( self::canonical( $data ) ) );
				global $wpdb;
				$existing = $wpdb->get_var( $wpdb->prepare( 'SELECT receipt_key FROM %i WHERE receipt_key=%s', Store::table( 'receipts' ), $receipt ) );
				if ( ! $existing ) {
					$prepared = '/media' === $route ? Content::upload_prepare( $data, $c ) : ( $product ? Products::prepare( $data, $id, $c ) : Content::prepare( $data, $type, $id, $c ) );
					if ( is_wp_error( $prepared ) ) {
						return $prepared;
					}
				}
				$prior = Store::receipt( $receipt, $fingerprint );
				if ( is_wp_error( $prior ) ) {
					return $prior;
				}
				if ( $prior ) {
					$cached = json_decode( $prior['response'], true );
					$pt     = $type ? get_post_type_object( $type ) : null;
					if ( ( '/media' === $route && ! user_can( $c['publisher'], 'upload_files' ) ) || ( $pt && ! $id && ! user_can( $c['publisher'], $pt->cap->create_posts ) ) || ( $pt && 'publish' === ( $data['status'] ?? '' ) && ! user_can( $c['publisher'], $pt->cap->publish_posts ) ) || ( $product && array_intersect( array_keys( $data ), array( 'manage_stock', 'stock_quantity', 'stock_status' ) ) && ! Products::schema( $c )['inventory_allowed'] ) ) {
						return Access::error( 'permission_changed', 'Current permissions no longer allow this request.', 403 );
					}
					if ( ! empty( $cached['id'] ) && ! user_can( $c['publisher'], 'edit_post', $cached['id'] ) ) {
						return Access::error( 'object_denied', 'The publishing account can no longer access this result.', 403 );
					}
					Access::success( $c );
					return new \WP_REST_Response(
						$cached,
						(int) $prior['http_status'],
						array(
							'Idempotency-Replayed' => 'true',
							'X-Kriyo-Revision'     => $revision,
							'Cache-Control'        => 'no-store',
						)
					);
				}
				try {
					$result = '/media' === $route ? Content::upload( $prepared, $c, $receipt ) : ( $product ? Products::write( $prepared, $id, $c, $receipt ) : Content::write( $prepared, $type, $id, $c, $receipt ) );
				} catch ( \Throwable $error ) {
					// Never echo exception messages, payloads, file paths or third-party credentials.
					$result = Access::error( 'outcome_unknown', 'The operation was interrupted. Inspect Activity and site content before any new attempt; this key will not run again.', 500 );
				}
				if ( is_wp_error( $result ) ) {
					Store::log( $product ? 'product-write' : 'content-write', $result->get_error_code(), $id );
					return $result;
				}
				$status = $id ? 200 : 201;
				if ( ! Store::complete( $receipt, $result, $status ) ) {
					return Access::error( 'outcome_unknown', 'Content was saved but its receipt could not be completed. Inspect the site before a new attempt.', 500, array( 'object_id' => $result['id'] ) );
				}
				Access::success( $c );
				Store::log( '/media' === $route ? 'media-upload' : ( $product ? 'product-write' : 'content-write' ), 'success', $result['id'] );
				return new \WP_REST_Response(
					$result,
					$status,
					array(
						'X-Kriyo-Revision' => $revision,
						'Cache-Control'    => 'no-store',
					)
				);
			}
		);
		if ( is_wp_error( $result ) ) {
			$response = rest_convert_error_to_response( $result );
			$response->header( 'Cache-Control', 'no-store' );
			if ( 429 === $response->get_status() || 503 === $response->get_status() ) {
				$response->header( 'Retry-After', '60' );
			}
			return $response;
		}
		return $result;
	}

	private static function canonical( array $data ): array {
		if ( ! array_is_list( $data ) ) {
			ksort( $data );
		}
		foreach ( $data as &$value ) {
			if ( is_array( $value ) ) {
				$value = self::canonical( $value );
			}
		}
		return $data;
	}

	private static function read( string $route, array $path, array $c, int $page, int $per_page ) {
		if ( '/site' === $route ) {
			return Catalog::site( $c );
		}
		if ( '/types' === $route ) {
			$items = array();
			foreach ( Catalog::types() as $name => $type ) {
				if ( ! is_wp_error( Access::type( $name, $c ) ) ) {
					$items[] = Catalog::describe( $name, $type, $c );
				}
			}
			return Catalog::page( $items, $page, $per_page );
		}
		if ( '/products/schema' === $route ) {
			return Products::schema( $c );
		}
		$type = str_starts_with( $route, '/products' ) ? 'product' : ( $path['type'] ?? '' );
		if ( str_contains( $route, '/taxonomies' ) ) {
			$taxes = Catalog::taxonomies( $type, $c );
			if ( empty( $path['taxonomy'] ) ) {
				return Catalog::page( $taxes, $page, $per_page );
			}
			if ( ! in_array( $path['taxonomy'], array_column( $taxes, 'name' ), true ) ) {
				return Access::error( 'taxonomy_denied', 'This taxonomy is not available.', 403 );
			}
			$args  = array(
				'taxonomy'   => $path['taxonomy'],
				'hide_empty' => false,
			);
			$count = wp_count_terms( $args );
			$terms = get_terms(
				$args + array(
					'number'  => $per_page,
					'offset'  => ( $page - 1 ) * $per_page,
					'orderby' => 'term_id',
					'order'   => 'ASC',
				)
			);
			if ( is_wp_error( $count ) || is_wp_error( $terms ) ) {
				return Access::error( 'terms_failed', 'Terms could not be read.', 500 );
			}
			return array(
				'items'       => array_map(
					static fn( $t ) => array(
						'id'     => $t->term_id,
						'name'   => $t->name,
						'slug'   => $t->slug,
						'parent' => $t->parent,
					),
					$terms
				),
				'page'        => $page,
				'per_page'    => $per_page,
				'total'       => (int) $count,
				'total_pages' => (int) ceil( $count / $per_page ),
			);
		}
		if ( isset( $path['id'] ) ) {
			return 'product' === $type ? Products::read( (int) $path['id'], $c ) : Content::read( get_post( $path['id'] ), $c );
		}
		$pt   = get_post_type_object( $type );
		$args = array(
			'post_type'      => $type,
			'post_status'    => array( 'publish', 'draft' ),
			'posts_per_page' => $per_page,
			'paged'          => $page,
			'orderby'        => 'ID',
			'order'          => 'DESC',
		);
		if ( ! user_can( $c['publisher'], $pt->cap->edit_others_posts ) ) {
			$args['author'] = $c['publisher'];
		}
		$query = new \WP_Query( $args );
		$items = array();
		foreach ( $query->posts as $post ) {
			if ( user_can( $c['publisher'], 'read_post', $post->ID ) ) {
				$items[] = 'product' === $type ? Products::read( $post->ID, $c ) : Content::read( $post, $c );
			}
		}
		return array(
			'items'       => $items,
			'page'        => $page,
			'per_page'    => $per_page,
			'total'       => (int) $query->found_posts,
			'total_pages' => (int) $query->max_num_pages,
		);
	}
}
