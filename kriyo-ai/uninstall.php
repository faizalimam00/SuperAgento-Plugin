<?php
/** Remove plugin-owned data only. Website content and media are retained. */
namespace KriyoAI;

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

function uninstall_site(): void {
	global $wpdb;
	delete_option( 'kriyo_ai_settings' );
	delete_option( 'kriyo_ai_credential' );
	delete_option( 'kriyo_ai_taxonomy_revision' );
	foreach ( array( 'receipts', 'activity', 'rates' ) as $suffix ) {
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'kriyo_ai_' . $suffix ) );
	}
}

if ( is_multisite() ) {
	$offset = 0;
	do {
		$sites = get_sites(
			array(
				'fields' => 'ids',
				'number' => 100,
				'offset' => $offset,
			)
		);
		foreach ( $sites as $site_id ) {
			switch_to_blog( $site_id );
			uninstall_site();
			restore_current_blog();
		}
		$offset += 100;
	} while ( count( $sites ) === 100 );
} else {
	uninstall_site();
}
