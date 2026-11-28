<?php
/** Strict content and image adapter. */
namespace KriyoAI;

defined( 'ABSPATH' ) || exit;

final class Content {
	public static function only( array $data, array $allowed ) {
		return array_diff( array_keys( $data ), $allowed ) ? Access::error( 'unsupported_field', 'The request contains unsupported fields.' ) : true;
	}

	public static function text( $value, int $max, string $field ) {
		if ( ! is_string( $value ) || strlen( $value ) > $max ) {
			return Access::error( 'invalid_field', $field . ' must be a string within the documented size limit.' );
		}
		return $value;
	}

	public static function html( string $value ): string {
		// Dynamic blocks and shortcodes must not execute through externally supplied content.
		return wp_kses_post( strip_shortcodes( preg_replace( '/<!--.*?-->/s', '', $value ) ) );
	}

	public static function image( $id, array $c ) {
		if ( ! is_int( $id ) || $id < 1 || 'attachment' !== get_post_type( $id ) || ! wp_attachment_is_image( $id ) || ! in_array( get_post_mime_type( $id ), array( 'image/jpeg', 'image/png', 'image/webp' ), true ) || ! user_can( $c['publisher'], 'edit_post', $id ) ) {
			return Access::error( 'invalid_image', 'Choose an existing JPEG, PNG or WebP attachment the publishing account can edit.', 403 );
		}
		return true;
	}

	public static function terms( array $data, string $type, array $c ) {
		$allowed = array_column( Catalog::taxonomies( $type, $c ), 'name' );
		foreach ( $data as $taxonomy => $ids ) {
			if ( ! in_array( $taxonomy, $allowed, true ) || ! is_array( $ids ) || ! array_is_list( $ids ) || count( $ids ) > 100 ) {
				return Access::error( 'invalid_taxonomy', 'Taxonomies must belong to this type and permit assignment by the publishing account.' );
			}
			foreach ( $ids as $id ) {
				if ( ! is_int( $id ) || $id < 1 || ! term_exists( $id, $taxonomy ) ) {
					return Access::error( 'invalid_term', 'Every taxonomy ID must identify a term in that taxonomy.' );
				}
			}
		}
		return true;
	}

	public static function prepare( array $data, string $type, int $id, array $c ) {
		$pt = Access::type( $type, $c );
		if ( is_wp_error( $pt ) ) {
			return $pt;
		}
		$descriptor = Catalog::describe( $type, $pt, $c );
		$only       = self::only( $data, $descriptor['fields'] );
		if ( is_wp_error( $only ) ) {
			return $only;
		}
		if ( in_array( null, $data, true ) ) {
			return Access::error( 'invalid_field', 'Null fields are not accepted.' );
		}
		if ( $id ) {
			$post = Access::object( $id, $type, $c, true );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			if ( ! in_array( $post->post_status, array( 'draft', 'publish' ), true ) ) {
				return Access::error( 'unsupported_status', 'Only draft and published content can be changed in this version.', 409 );
			}
		} elseif ( ! user_can( $c['publisher'], $pt->cap->create_posts ) ) {
			return Access::error( 'create_denied', 'The publishing account cannot create this content.', 403 );
		}
		if ( ! $id && ( empty( $data['title'] ) || ! is_string( $data['title'] ) ) ) {
			return Access::error( 'title_required', 'A title is required.' );
		}
		foreach ( array(
			'title'   => 500,
			'body'    => 524288,
			'excerpt' => 10000,
			'slug'    => 200,
			'status'  => 20,
		) as $field => $max ) {
			if ( isset( $data[ $field ] ) && is_wp_error( self::text( $data[ $field ], $max, $field ) ) ) {
				return self::text( $data[ $field ], $max, $field );
			}
			if ( array_key_exists( $field, $data ) && null === $data[ $field ] ) {
				return Access::error( 'invalid_field', 'Null fields are not accepted.' );
			}
		}
		if ( isset( $data['slug'] ) && ( '' === $data['slug'] || sanitize_title( $data['slug'] ) !== $data['slug'] ) ) {
			return Access::error( 'invalid_slug', 'Use a valid lowercase WordPress slug.' );
		}
		if ( isset( $data['status'] ) && ! in_array( $data['status'], $descriptor['statuses'], true ) ) {
			return Access::error( 'status_denied', 'This status is unsupported or the publishing account cannot publish.', 403 );
		}
		if ( isset( $data['taxonomies'] ) ) {
			if ( ! is_array( $data['taxonomies'] ) || ( $data['taxonomies'] && array_is_list( $data['taxonomies'] ) ) ) {
				return Access::error( 'invalid_taxonomy', 'Taxonomies must be an object mapping taxonomy names to integer ID arrays.' );
			}
			$valid = self::terms( $data['taxonomies'], $type, $c );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
		}
		if ( array_key_exists( 'featured_image', $data ) && 0 !== $data['featured_image'] ) {
			$valid = self::image( $data['featured_image'], $c );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
		}
		return $data;
	}

	public static function write( array $data, string $type, int $id, array $c, string $receipt ) {
		$fields = array(
			'title'   => 'post_title',
			'body'    => 'post_content',
			'excerpt' => 'post_excerpt',
			'slug'    => 'post_name',
		);
		$args   = array();
		foreach ( $fields as $key => $field ) {
			if ( isset( $data[ $key ] ) ) {
				$args[ $field ] = in_array( $key, array( 'body', 'excerpt' ), true ) ? self::html( $data[ $key ] ) : sanitize_text_field( $data[ $key ] );
			}
		}
		if ( ! $id ) {
			$args['post_type']   = $type;
			$args['post_author'] = $c['publisher'];
			$args['post_status'] = 'draft';
			$id                  = wp_insert_post( wp_slash( $args ), true );
		} else {
			$args['ID'] = $id;
			$id         = wp_update_post( wp_slash( $args ), true );
		}
		if ( is_wp_error( $id ) ) {
			return Access::error( 'write_failed', 'WordPress could not save the content. Inspect the request outcome before a new attempt.', 500 );
		}
		Store::mark( $receipt, $id );
		foreach ( $data['taxonomies'] ?? array() as $tax => $ids ) {
			if ( is_wp_error( wp_set_object_terms( $id, $ids, $tax, false ) ) ) {
				return Access::error( 'terms_failed', 'Content was saved but taxonomy assignment failed. Inspect it before retrying.', 500 );
			}
		}
		if ( array_key_exists( 'featured_image', $data ) ) {
			if ( 0 === $data['featured_image'] ) {
				delete_post_thumbnail( $id );
			} else {
				set_post_thumbnail( $id, $data['featured_image'] );
				if ( (int) get_post_thumbnail_id( $id ) !== $data['featured_image'] ) {
					return Access::error( 'image_failed', 'Content was saved but the featured image could not be assigned.', 500 );
				}
			}
		}
		if ( isset( $data['status'] ) ) {
			$result = wp_update_post(
				array(
					'ID'          => $id,
					'post_status' => $data['status'],
				),
				true
			);
			if ( is_wp_error( $result ) ) {
				return Access::error( 'status_failed', 'Content was saved but its status could not be changed.', 500 );
			}
		}
		return self::summary( $id );
	}

	public static function summary( int $id ): array {
		return array(
			'id'        => $id,
			'type'      => get_post_type( $id ),
			'status'    => get_post_status( $id ),
			'permalink' => get_permalink( $id ),
		);
	}

	public static function read( \WP_Post $post, array $c ): array {
		$data  = self::summary( $post->ID );
		$data += array(
			'title'          => $post->post_title,
			'body'           => $post->post_content,
			'excerpt'        => $post->post_excerpt,
			'slug'           => $post->post_name,
			'featured_image' => (int) get_post_thumbnail_id( $post->ID ),
			'taxonomies'     => array(),
		);
		foreach ( Catalog::taxonomies( $post->post_type, $c ) as $tax ) {
			$data['taxonomies'][ $tax['name'] ] = wp_get_object_terms( $post->ID, $tax['name'], array( 'fields' => 'ids' ) );
		}
		$data['taxonomies'] = (object) $data['taxonomies'];
		return $data;
	}

	public static function upload_prepare( array $data, array $c ) {
		$only = self::only( $data, array( 'filename', 'mime_type', 'data' ) );
		if ( is_wp_error( $only ) ) {
			return $only;
		}
		if ( ! user_can( $c['publisher'], 'upload_files' ) ) {
			return Access::error( 'upload_denied', 'The publishing account cannot upload media.', 403 );
		}
		if ( ! isset( $data['filename'], $data['mime_type'], $data['data'] ) || ! is_string( $data['filename'] ) || ! is_string( $data['mime_type'] ) || ! is_string( $data['data'] ) || strlen( $data['data'] ) > 6990508 || ! preg_match( '/^[a-zA-Z0-9_-]{1,120}\.(jpe?g|png|webp)$/D', $data['filename'] ) ) {
			return Access::error( 'invalid_upload', 'Supply a safe image filename, MIME type and base64 data, at most 5 MiB decoded.' );
		}
		$binary = base64_decode( $data['data'], true );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid-image warnings are suppressed; failure is checked and returned as a structured error.
		$info    = $binary ? @getimagesizefromstring( $binary ) : false;
		$mime    = $binary ? ( new \finfo( FILEINFO_MIME_TYPE ) )->buffer( $binary ) : '';
		$allowed = array(
			'jpg|jpeg' => 'image/jpeg',
			'png'      => 'image/png',
			'webp'     => 'image/webp',
		);
		$ext     = wp_check_filetype( $data['filename'], $allowed );
		if ( ! $info || strlen( $binary ) > 5 * MB_IN_BYTES || $info[0] > 8000 || $info[1] > 8000 || $info[0] * $info[1] > 16000000 || ! in_array( $mime, $allowed, true ) || $mime !== $data['mime_type'] || $mime !== $info['mime'] || $mime !== $ext['type'] ) {
			return Access::error( 'invalid_image', 'Image content, MIME and extension must match a JPEG, PNG or WebP within the size limits.' );
		}
		return array(
			'filename' => $data['filename'],
			'mime'     => $mime,
			'binary'   => $binary,
		);
	}

	public static function upload( array $data, array $c, string $receipt ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$temp = wp_tempnam( $data['filename'] );
		if ( ! $temp || false === file_put_contents( $temp, $data['binary'] ) ) {
			return Access::error( 'upload_failed', 'The server could not create a temporary image.', 500 );
		}
		$output = null;
		try {
			$editor = wp_get_image_editor( $temp );
			if ( is_wp_error( $editor ) ) {
				return Access::error( 'image_decoder', 'The server cannot decode this image format.', 415 );
			}
			// Re-encode with WordPress rather than copying untrusted original file bytes.
			$output = $editor->save( $temp . '-clean', $data['mime'] );
			if ( is_wp_error( $output ) ) {
				return Access::error( 'image_decoder', 'The server could not re-encode this image.', 415 );
			}
			$file = wp_upload_bits( $data['filename'], null, file_get_contents( $output['path'] ) );
			if ( $file['error'] ) {
				return Access::error( 'upload_failed', 'The uploads directory is not writable.', 500 );
			}
			$id = wp_insert_attachment(
				array(
					'post_mime_type' => $data['mime'],
					'post_title'     => sanitize_text_field( pathinfo( $data['filename'], PATHINFO_FILENAME ) ),
					'post_status'    => 'inherit',
					'post_author'    => $c['publisher'],
				),
				$file['file'],
				0,
				true
			);
			if ( is_wp_error( $id ) ) {
				wp_delete_file( $file['file'] );
				return Access::error( 'upload_failed', 'WordPress could not create an attachment.', 500 );
			}
			Store::mark( $receipt, $id );
			wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file['file'] ) );
			return array(
				'id'        => $id,
				'type'      => 'attachment',
				'status'    => get_post_status( $id ),
				'url'       => wp_get_attachment_url( $id ),
				'mime_type' => $data['mime'],
			);
		} finally {
			wp_delete_file( $temp );
			if ( is_array( $output ) && isset( $output['path'] ) ) {
				wp_delete_file( $output['path'] );
			}
		}
	}
}
