<?php
/** Runtime discovery of compatible content, capabilities and taxonomies. */
namespace KriyoAI;

defined( 'ABSPATH' ) || exit;

final class Catalog {
	public static function types(): array {
		$out = array();
		foreach ( get_post_types(
			array(
				'public'       => true,
				'show_in_rest' => true,
			),
			'objects'
		) as $name => $type ) {
			$controller = $type->rest_controller_class ? $type->rest_controller_class : 'WP_REST_Posts_Controller';
			if ( ! in_array( $name, array( 'attachment', 'product', 'product_variation' ), true ) && 'WP_REST_Posts_Controller' === ltrim( $controller, '\\' ) && post_type_supports( $name, 'title' ) && post_type_supports( $name, 'editor' ) ) {
				$out[ $name ] = $type;
			}
		}
		return $out;
	}

	public static function revision( array $credential ): string {
		$s     = Config::get();
		$user  = get_userdata( $credential['publisher'] );
		$types = array();
		foreach ( self::types() as $name => $type ) {
			$types[ $name ] = array( $type->cap, get_all_post_type_supports( $name ), get_object_taxonomies( $name, 'objects' ), self::registered( $name ) );
		}
		$woo = Config::woo_active() ? array( get_woocommerce_currency(), wc_get_price_decimals(), wc_get_product_types(), get_object_taxonomies( 'product', 'objects' ) ) : false;
		return $s['revision'] . '-' . substr( hash( 'sha256', wp_json_encode( array( VERSION, $types, $woo, $user ? $user->allcaps : array(), $credential['id'], $s, get_option( 'kriyo_ai_taxonomy_revision', '' ) ) ) ), 0, 20 );
	}

	public static function registered( string $type ): array {
		$out  = array();
		$meta = array_merge( get_registered_meta_keys( 'post' ), get_registered_meta_keys( 'post', $type ) );
		foreach ( $meta as $name => $args ) {
			if ( ! is_protected_meta( $name, 'post' ) && ! empty( $args['show_in_rest'] ) && in_array( $args['type'], array( 'string', 'integer', 'number', 'boolean' ), true ) ) {
				$out[] = array(
					'name'             => $name,
					'type'             => $args['type'],
					'writable'         => false,
					'adapter_required' => true,
				);
			}
		}
		global $wp_rest_additional_fields;
		foreach ( $wp_rest_additional_fields[ $type ] ?? array() as $name => $field ) {
			$schema = $field['schema'] ?? array();
			if ( ! is_protected_meta( $name, 'post' ) && ! empty( $schema['type'] ) && in_array( $schema['type'], array( 'string', 'integer', 'number', 'boolean' ), true ) && in_array( 'view', $schema['context'] ?? array( 'view' ), true ) ) {
				$out[] = array(
					'name'             => $name,
					'type'             => $schema['type'],
					'writable'         => false,
					'adapter_required' => true,
				);
			}
		}
		return $out;
	}

	public static function describe( string $name, $type, array $c ): array {
		$fields = array( 'title', 'body', 'slug', 'status', 'taxonomies' );
		if ( post_type_supports( $name, 'excerpt' ) ) {
			$fields[] = 'excerpt';
		}
		if ( post_type_supports( $name, 'thumbnail' ) ) {
			$fields[] = 'featured_image';
		}
		$statuses = array( 'draft' );
		if ( user_can( $c['publisher'], $type->cap->publish_posts ) ) {
			$statuses[] = 'publish';
		}
		return array(
			'name'              => $name,
			'label'             => $type->label,
			'fields'            => $fields,
			'statuses'          => $statuses,
			'registered_fields' => self::registered( $name ),
			'can_create'        => user_can( $c['publisher'], $type->cap->create_posts ),
			'taxonomies'        => self::taxonomies( $name, $c ),
		);
	}

	public static function taxonomies( string $type, array $c ): array {
		$out = array();
		foreach ( get_object_taxonomies( $type, 'objects' ) as $tax ) {
			if ( $tax->show_in_rest && $tax->public && user_can( $c['publisher'], $tax->cap->assign_terms ) ) {
				$out[] = array(
					'name'         => $tax->name,
					'label'        => $tax->label,
					'hierarchical' => (bool) $tax->hierarchical,
				);
			}
		}
		return $out;
	}

	public static function site( array $c ): array {
		$s = Config::get();
		return array(
			'schema_version'         => '1.0',
			'plugin_version'         => VERSION,
			'configuration_revision' => self::revision( $c ),
			'site'                   => array(
				'name'     => get_bloginfo( 'name' ),
				'url'      => home_url(),
				'timezone' => wp_timezone_string(),
				'locale'   => get_locale(),
			),
			'modules'                => array_merge( array( 'content' ), Config::woo_active() && $s['woo'] ? array( 'woocommerce' ) : array() ),
			'publishing_allowed'     => (bool) $s['publishing'],
			'scopes'                 => array_values( array_intersect( $c['scopes'], $s['scopes'] ) ),
			'limits'                 => array(
				'per_page'          => 100,
				'image_bytes'       => 5 * MB_IN_BYTES,
				'image_pixels'      => 16000000,
				'body_bytes'        => 8 * MB_IN_BYTES,
				'writes_per_minute' => 30,
				'reads_per_minute'  => 120,
				'receipt_capacity'  => 10000,
			),
		);
	}

	public static function page( array $items, int $page, int $per_page ): array {
		return array(
			'items'       => array_slice( array_values( $items ), ( $page - 1 ) * $per_page, $per_page ),
			'page'        => $page,
			'per_page'    => $per_page,
			'total'       => count( $items ),
			'total_pages' => (int) ceil( count( $items ) / $per_page ),
		);
	}
}
