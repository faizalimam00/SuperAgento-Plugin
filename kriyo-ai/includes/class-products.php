<?php
/** WooCommerce adapter using only its public product CRUD interface. */
namespace KriyoAI;

defined( 'ABSPATH' ) || exit;

final class Products {
	public static function schema( array $c ): array {
		$s         = Config::get();
		$fields    = array( 'name', 'description', 'short_description', 'sku', 'regular_price', 'sale_price', 'currency', 'category_ids', 'tag_ids', 'image_ids', 'status', 'type' );
		$inventory = $s['inventory'] && in_array( 'inventory:write', $c['scopes'], true ) && in_array( 'inventory:write', $s['scopes'], true );
		if ( $inventory ) {
			$fields = array_merge( $fields, array( 'manage_stock', 'stock_quantity', 'stock_status' ) );
		}
		return array(
			'adapter'           => 'woocommerce-simple/1.0',
			'product_types'     => wc_get_product_types(),
			'mutable_types'     => array( 'simple' ),
			'fields'            => $fields,
			'inventory_allowed' => $inventory,
			'currency'          => get_woocommerce_currency(),
			'price_decimals'    => wc_get_price_decimals(),
			'statuses'          => user_can( $c['publisher'], 'publish_products' ) ? array( 'draft', 'publish' ) : array( 'draft' ),
			'taxonomies'        => Catalog::taxonomies( 'product', $c ),
		);
	}

	public static function prepare( array $data, int $id, array $c ) {
		$schema = self::schema( $c );
		$valid  = Content::only( $data, $schema['fields'] );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		if ( ! user_can( $c['publisher'], 'edit_products' ) || ( ! $id && ! user_can( $c['publisher'], get_post_type_object( 'product' )->cap->create_posts ) ) ) {
			return Access::error( 'product_denied', 'The publishing account cannot create or edit products.', 403 );
		}
		if ( $id ) {
			$post = Access::object( $id, 'product', $c, true );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			$product = wc_get_product( $id );
			if ( ! $product || ! $product->is_type( 'simple' ) || $product->is_downloadable() || ! in_array( $product->get_status(), array( 'draft', 'publish' ), true ) ) {
				return Access::error( 'unsupported_product', 'Only non-downloadable simple products in draft or published status can be changed.', 422 );
			}
		}
		if ( isset( $data['type'] ) && 'simple' !== $data['type'] ) {
			return Access::error( 'unsupported_product', 'This adapter can only create or update simple products.', 422 );
		}
		if ( ! $id && ( empty( $data['name'] ) || ! is_string( $data['name'] ) ) ) {
			return Access::error( 'name_required', 'A product name is required.' );
		}
		foreach ( array(
			'name'              => 500,
			'description'       => 524288,
			'short_description' => 10000,
			'sku'               => 100,
			'regular_price'     => 32,
			'sale_price'        => 32,
			'currency'          => 3,
			'status'            => 20,
			'type'              => 30,
			'stock_status'      => 20,
		) as $field => $max ) {
			if ( array_key_exists( $field, $data ) && is_wp_error( Content::text( $data[ $field ], $max, $field ) ) ) {
				return Content::text( $data[ $field ], $max, $field );
			}
		}
		if ( isset( $data['status'] ) && ! in_array( $data['status'], $schema['statuses'], true ) ) {
			return Access::error( 'status_denied', 'The publishing account cannot use this status.', 403 );
		}
		$price_change = array_key_exists( 'regular_price', $data ) || array_key_exists( 'sale_price', $data );
		if ( $price_change && ( $data['currency'] ?? '' ) !== $schema['currency'] ) {
			return Access::error( 'currency_mismatch', 'Price changes require the exact store currency code.' );
		}
		if ( isset( $data['currency'] ) && $data['currency'] !== $schema['currency'] ) {
			return Access::error( 'currency_mismatch', 'The currency must match the store.' );
		}
		foreach ( array( 'regular_price', 'sale_price' ) as $field ) {
			if ( isset( $data[ $field ] ) && '' !== $data[ $field ] && ! preg_match( '/^\d{1,10}(?:\.\d{1,' . max( 1, $schema['price_decimals'] ) . '})?$/D', $data[ $field ] ) ) {
				return Access::error( 'invalid_price', 'Prices must be nonnegative decimal strings with the store precision, or an empty string to clear.' );
			}
			if ( isset( $data[ $field ] ) && 0 === $schema['price_decimals'] && str_contains( $data[ $field ], '.' ) ) {
				return Access::error( 'invalid_price', 'This store uses whole-number prices.' );
			}
		}
		$regular = $data['regular_price'] ?? ( $id ? $product->get_regular_price() : '' );
		$sale    = $data['sale_price'] ?? ( $id ? $product->get_sale_price() : '' );
		if ( '' !== $sale && ( '' === $regular || (float) $sale > (float) $regular ) ) {
			return Access::error( 'invalid_sale_price', 'Sale price cannot exceed regular price and requires a regular price.' );
		}
		if ( isset( $data['sku'] ) && ( sanitize_text_field( $data['sku'] ) !== $data['sku'] || ( '' !== $data['sku'] && ! wc_product_has_unique_sku( $id, $data['sku'] ) ) ) ) {
			return Access::error( 'invalid_sku', 'SKU must be plain text and unique across products and variations.', 409 );
		}
		foreach ( array(
			'category_ids' => 'product_cat',
			'tag_ids'      => 'product_tag',
		) as $field => $tax ) {
			if ( array_key_exists( $field, $data ) ) {
				$valid = Content::terms( array( $tax => $data[ $field ] ), 'product', $c );
				if ( is_wp_error( $valid ) ) {
					return $valid;
				}
			}
		}
		if ( array_key_exists( 'image_ids', $data ) ) {
			if ( ! is_array( $data['image_ids'] ) || ! array_is_list( $data['image_ids'] ) || count( $data['image_ids'] ) > 10 ) {
				return Access::error( 'invalid_images', 'Images must be an array of at most ten attachment IDs.' );
			}
			foreach ( $data['image_ids'] as $image ) {
				$valid = Content::image( $image, $c );
				if ( is_wp_error( $valid ) ) {
					return $valid;
				}
			}
		}
		if ( array_key_exists( 'manage_stock', $data ) && ! is_bool( $data['manage_stock'] ) ) {
			return Access::error( 'invalid_inventory', 'manage_stock must be a boolean.' );
		}
		if ( array_key_exists( 'stock_quantity', $data ) && ( ! is_int( $data['stock_quantity'] ) || $data['stock_quantity'] < 0 || $data['stock_quantity'] > 100000000 ) ) {
			return Access::error( 'invalid_inventory', 'stock_quantity must be an integer from 0 to 100000000.' );
		}
		if ( isset( $data['stock_status'] ) && ! in_array( $data['stock_status'], array( 'instock', 'outofstock', 'onbackorder' ), true ) ) {
			return Access::error( 'invalid_inventory', 'Unsupported stock status.' );
		}
		return $data;
	}

	public static function write( array $data, int $id, array $c, string $receipt ) {
		$product = $id ? wc_get_product( $id ) : new \WC_Product_Simple();
		if ( ! $id ) {
			$product->set_status( 'draft' );
		}
		$setters = array( 'name', 'description', 'short_description', 'sku', 'regular_price', 'sale_price', 'category_ids', 'tag_ids', 'manage_stock', 'stock_quantity', 'stock_status' );
		foreach ( $setters as $field ) {
			if ( array_key_exists( $field, $data ) ) {
				$value = in_array( $field, array( 'description', 'short_description' ), true ) ? Content::html( $data[ $field ] ) : $data[ $field ];
				if ( 'name' === $field ) {
					$value = sanitize_text_field( $value );
				}
				$product->{'set_' . $field}( $value );
			}
		}
		if ( isset( $data['image_ids'] ) ) {
			$product->set_image_id( $data['image_ids'][0] ?? 0 );
			$product->set_gallery_image_ids( array_slice( $data['image_ids'], 1 ) );
		}
		$new = ! $id;
		$id  = $product->save();
		if ( ! $id ) {
			return Access::error( 'product_failed', 'WooCommerce could not save the product.', 500 );
		}
		Store::mark( $receipt, $id );
		if ( $new ) {
			// WooCommerce has no public product author setter; use WordPress's public post API.
			$result = wp_update_post(
				array(
					'ID'          => $id,
					'post_author' => $c['publisher'],
				),
				true
			);
			if ( is_wp_error( $result ) ) {
				return Access::error( 'author_failed', 'Product was saved but its publishing account could not be assigned.', 500 );
			}
		}
		if ( isset( $data['status'] ) ) {
			$product->set_status( $data['status'] );
			$product->save();
		}
		return Content::summary( $id );
	}

	public static function read( int $id, array $c ): array {
		$p    = wc_get_product( $id );
		$data = Content::summary( $id ) + array(
			'product_type'      => $p->get_type(),
			'name'              => $p->get_name(),
			'description'       => $p->get_description(),
			'short_description' => $p->get_short_description(),
			'sku'               => $p->get_sku(),
			'regular_price'     => $p->get_regular_price(),
			'sale_price'        => $p->get_sale_price(),
			'currency'          => get_woocommerce_currency(),
			'category_ids'      => $p->get_category_ids(),
			'tag_ids'           => $p->get_tag_ids(),
			'image_ids'         => array_map( 'intval', array_values( array_filter( array_merge( array( $p->get_image_id() ), $p->get_gallery_image_ids() ) ) ) ),
		);
		if ( self::schema( $c )['inventory_allowed'] ) {
			$data += array(
				'manage_stock'   => $p->get_manage_stock(),
				'stock_quantity' => $p->get_stock_quantity(),
				'stock_status'   => $p->get_stock_status(),
			);
		}
		return $data;
	}
}
