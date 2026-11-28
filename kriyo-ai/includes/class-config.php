<?php
/** Site-local configuration and branding. */
namespace KriyoAI;

defined( 'ABSPATH' ) || exit;

final class Config {
	public static function taxonomy_changed(): void {
		update_option( 'kriyo_ai_taxonomy_revision', wp_generate_uuid4(), false );
	}
	public static function brand(): array {
		static $source = null;
		if ( null === $source ) {
			$source         = json_decode( file_get_contents( dirname( FILE ) . '/branding.json' ), true );
			$source['logo'] = plugins_url( $source['logo'], FILE );
		}
		return array_merge( $source, (array) apply_filters( 'kriyo_ai_brand', array() ) );
	}

	public static function get(): array {
		return array_merge(
			array(
				'enabled'    => false,
				'publishing' => false,
				'types'      => array( 'post' ),
				'publisher'  => 0,
				'woo'        => false,
				'inventory'  => false,
				'scopes'     => array( 'discover', 'content:read', 'content:write', 'media:write' ),
				'revision'   => 1,
			),
			(array) get_option( 'kriyo_ai_settings', array() )
		);
	}

	public static function scopes(): array {
		return array( 'discover', 'content:read', 'content:write', 'media:write', 'products:read', 'products:write', 'inventory:write' );
	}

	public static function fresh(): void {
		wp_cache_delete( 'kriyo_ai_settings', 'options' );
		wp_cache_delete( 'kriyo_ai_credential', 'options' );
	}

	public static function disconnect(): void {
		Store::locked(
			static function () {
				delete_option( 'kriyo_ai_credential' );
				$settings               = self::get();
				$settings['enabled']    = false;
				$settings['publishing'] = false;
				++$settings['revision'];
				update_option( 'kriyo_ai_settings', $settings, false );
				return true;
			}
		);
	}

	public static function generate() {
		$s = self::get();
		if ( ! is_ssl() || 'https' !== wp_parse_url( home_url(), PHP_URL_SCHEME ) ) {
			return Access::error( 'https_required', 'Configure this site and administration to use HTTPS before generating a key.', 400 );
		}
		if ( ! $s['enabled'] || ! $s['publisher'] || ! get_userdata( $s['publisher'] ) || ! user_can( $s['publisher'], 'edit_posts' ) ) {
			return Access::error( 'setup_required', 'Enable the connection and save a publishing account with editing permissions first.', 400 );
		}
		$token = 'kriyo_' . bin2hex( random_bytes( 32 ) );
		update_option(
			'kriyo_ai_credential',
			array(
				'hash'         => hash( 'sha256', $token ),
				'id'           => wp_generate_uuid4(),
				'publisher'    => $s['publisher'],
				'scopes'       => $s['scopes'],
				'types'        => $s['types'],
				'created'      => gmdate( 'c' ),
				'last_success' => null,
			),
			false
		);
		Store::log( 'connection', 'rotated' );
		return array(
			'key'      => $token,
			'site_url' => home_url(),
			'api_url'  => rest_url( NS ),
			'message'  => 'Copy this key now. It will not be shown again. The previous key is revoked.',
		);
	}

	public static function woo_active(): bool {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		return ( is_plugin_active( 'woocommerce/woocommerce.php' ) || is_plugin_active_for_network( 'woocommerce/woocommerce.php' ) ) && class_exists( '\WooCommerce' ) && function_exists( 'wc_get_product' );
	}
}
