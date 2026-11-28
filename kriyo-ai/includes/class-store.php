<?php
/** Durable receipts, bounded audit and rate storage. */
namespace KriyoAI;

defined( 'ABSPATH' ) || exit;

final class Store {
	public static function table( string $suffix ): string {
		global $wpdb;
		return $wpdb->prefix . 'kriyo_ai_' . $suffix;
	}

	public static function activate( bool $network_wide ): void {
		if ( $network_wide ) {
			wp_die( esc_html__( 'Kriyo AI requires individual site activation. Network activation is not supported.', 'kriyo-ai' ) );
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$collate  = $wpdb->get_charset_collate();
		$receipts = self::table( 'receipts' );
		$activity = self::table( 'activity' );
		$rates    = self::table( 'rates' );
		dbDelta(
			"CREATE TABLE $receipts (
		 receipt_key char(64) NOT NULL,
		 fingerprint char(64) NOT NULL,
		 state varchar(16) NOT NULL,
		 object_id bigint unsigned NOT NULL DEFAULT 0,
		 response longtext NULL,
		 http_status smallint NOT NULL DEFAULT 0,
		 created datetime NOT NULL,
		 PRIMARY KEY  (receipt_key)
		) $collate;"
		);
		dbDelta(
			"CREATE TABLE $activity (
		 id bigint unsigned NOT NULL AUTO_INCREMENT,
		 created datetime NOT NULL,
		 action varchar(40) NOT NULL,
		 result varchar(60) NOT NULL,
		 object_id bigint unsigned NOT NULL DEFAULT 0,
		 PRIMARY KEY  (id)
		) $collate;"
		);
		dbDelta(
			"CREATE TABLE $rates (
		 bucket char(64) NOT NULL,
		 counter int NOT NULL,
		 window_start bigint NOT NULL,
		 PRIMARY KEY  (bucket)
		) $collate;"
		);
		add_option( 'kriyo_ai_settings', Config::get(), '', false );
		delete_option( 'kriyo_ai_credential' );
	}

	public static function locked( callable $operation ) {
		global $wpdb;
		$name = 'kriyo:' . substr( hash( 'sha256', DB_NAME . $wpdb->prefix ), 0, 48 );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $name ) ) ) {
			return Access::error( 'busy', 'Another operation is finishing. Retry this same request and key.', 503 );
		}
		try {
			Config::fresh();
			return $operation();
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
	}

	public static function rate( string $identity, int $limit ): bool {
		global $wpdb;
		$table  = self::table( 'rates' );
		$now    = time();
		$window = (int) floor( $now / 60 ) * 60;
		$key    = hash( 'sha256', $identity );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE window_start < %d', $table, $now - 3600 ) );
		if ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) ) >= 1000 && ! $wpdb->get_var( $wpdb->prepare( 'SELECT bucket FROM %i WHERE bucket = %s', $table, $key ) ) ) {
			return false;
		}
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (bucket,counter,window_start) VALUES (%s,1,%d) ON DUPLICATE KEY UPDATE counter=IF(window_start=%d,counter+1,1),window_start=%d', $table, $key, $window, $window, $window ) );
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT counter FROM %i WHERE bucket=%s', $table, $key ) ) <= $limit;
	}

	public static function log( string $action, string $result, int $object_id = 0 ): void {
		global $wpdb;
		$table = self::table( 'activity' );
		$wpdb->insert(
			$table,
			array(
				'created'   => current_time( 'mysql', true ),
				'action'    => substr( sanitize_key( $action ), 0, 40 ),
				'result'    => substr( sanitize_key( $result ), 0, 60 ),
				'object_id' => $object_id,
			)
		);
		$cutoff = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i ORDER BY id DESC LIMIT 1 OFFSET 199', $table ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id < %d OR created < %s', $table, $cutoff, gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ) );
	}

	public static function activity(): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT created,action,result,object_id FROM %i ORDER BY id DESC LIMIT 200', self::table( 'activity' ) ), ARRAY_A );
	}

	public static function receipt( string $key, string $fingerprint ) {
		global $wpdb;
		$table = self::table( 'receipts' );
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE receipt_key=%s', $table, $key ), ARRAY_A );
		if ( $row ) {
			if ( ! hash_equals( $row['fingerprint'], $fingerprint ) ) {
				return Access::error( 'idempotency_conflict', 'This key already belongs to a different request. Do not reuse it.', 409 );
			}
			if ( 'complete' !== $row['state'] ) {
				return Access::error( 'outcome_unknown', 'This request may have changed content. An administrator must inspect Activity and the WordPress content list before any new attempt. This key will never execute again.', 409, array( 'object_id' => (int) $row['object_id'] ) );
			}
			return $row;
		}
		if ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) ) >= 10000 ) {
			return Access::error( 'receipt_capacity', 'The site has reached its 10,000 durable request limit. Contact the administrator; no content was changed.', 507 );
		}
		$inserted = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (receipt_key,fingerprint,state,created) VALUES (%s,%s,%s,%s)', $table, $key, $fingerprint, 'pending', current_time( 'mysql', true ) ) );
		return 1 === $inserted ? null : Access::error( 'receipt_unavailable', 'Unable to reserve this request. Retry with the same key.', 503 );
	}

	public static function mark( string $key, int $id ): void {
		global $wpdb;
		$wpdb->update( self::table( 'receipts' ), array( 'object_id' => $id ), array( 'receipt_key' => $key ) );
	}

	public static function complete( string $key, array $data, int $status ): bool {
		global $wpdb;
		return false !== $wpdb->update(
			self::table( 'receipts' ),
			array(
				'state'       => 'complete',
				'response'    => wp_json_encode( $data ),
				'http_status' => $status,
			),
			array( 'receipt_key' => $key )
		);
	}
}
