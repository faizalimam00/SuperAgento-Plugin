<?php
/**
 * Plugin Name: Kriyo AI
 * Description: A scoped, administrator-controlled publishing connection for WordPress and WooCommerce.
 * Version: 1.0.0
 * Requires at least: 6.6
 * Requires PHP: 8.1
 * Author: Kriyo AI
 * License: GPL-2.0-or-later
 * Text Domain: kriyo-ai
 */

namespace KriyoAI;

defined( 'ABSPATH' ) || exit;

const VERSION = '1.0.0';
const FILE    = __FILE__;
const NS      = 'kriyo-ai/v1';

foreach ( array( 'config', 'store', 'access', 'catalog', 'content', 'products', 'api', 'admin' ) as $module ) {
	require_once __DIR__ . '/includes/class-' . $module . '.php';
}

register_activation_hook( __FILE__, array( Store::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Config::class, 'disconnect' ) );
add_action( 'rest_api_init', array( Api::class, 'register' ) );
add_filter( 'rest_pre_dispatch', array( Api::class, 'preflight' ), 10, 3 );
add_action( 'admin_menu', array( Admin::class, 'menu' ) );
add_action( 'admin_enqueue_scripts', array( Admin::class, 'assets' ) );
add_action( 'wp_ajax_kriyo_ai_settings', array( Admin::class, 'save' ) );
add_action( 'wp_ajax_kriyo_ai_key', array( Admin::class, 'key' ) );
add_action( 'wp_ajax_kriyo_ai_users', array( Admin::class, 'users' ) );
add_action( 'created_term', array( Config::class, 'taxonomy_changed' ) );
add_action( 'edited_term', array( Config::class, 'taxonomy_changed' ) );
add_action( 'delete_term', array( Config::class, 'taxonomy_changed' ) );
