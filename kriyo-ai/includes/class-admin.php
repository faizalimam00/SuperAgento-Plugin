<?php
/** Local administrator interface. Nonces protect CSRF; capabilities authorize. */
namespace KriyoAI;

defined( 'ABSPATH' ) || exit;

final class Admin {
	public static function menu(): void {
		$brand = Config::brand();
		add_menu_page( $brand['name'], $brand['name'], 'manage_options', 'kriyo-ai', array( self::class, 'render' ), 'dashicons-admin-links', 58 );
	}

	public static function assets( string $hook ): void {
		if ( 'toplevel_page_kriyo-ai' !== $hook ) {
			return;
		}
		wp_enqueue_style( 'kriyo-ai-admin', plugins_url( 'assets/admin.css', FILE ), array(), VERSION );
		wp_enqueue_script( 'kriyo-ai-admin', plugins_url( 'assets/admin.js', FILE ), array(), VERSION, true );
		wp_localize_script(
			'kriyo-ai-admin',
			'kriyoAdmin',
			array(
				'ajax'     => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( 'kriyo_ai_admin' ),
				'revision' => Config::get()['revision'],
			)
		);
	}

	private static function guard(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Administrator permission is required.' ), 403 );
		}
		check_ajax_referer( 'kriyo_ai_admin', 'nonce' );
		nocache_headers();
	}

	private static function reply( $result ): void {
		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				array(
					'message' => $result->get_error_message(),
					'code'    => $result->get_error_code(),
				),
				$result->get_error_data()['status'] ?? 400
			);
		}
		wp_send_json_success( $result );
	}

	public static function save(): void {
		self::guard();
		// All settings input is strictly validated below; never passed through to options wholesale.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- guard() verifies capability and nonce; JSON fields have strict typed validation below.
		$raw  = isset( $_POST['settings'] ) ? wp_unslash( $_POST['settings'] ) : '';
		$data = is_string( $raw ) && strlen( $raw ) < 20000 ? json_decode( $raw, true ) : null;
		if ( ! is_array( $data ) ) {
			self::reply( Access::error( 'invalid_settings', 'Settings must be a JSON object.' ) );
		}
		self::reply(
			Store::locked(
				static function () use ( $data ) {
					$s = Config::get();
					if ( ( $data['revision'] ?? null ) !== $s['revision'] ) {
						return Access::error( 'settings_changed', 'Settings changed in another window. Reload this page before saving.', 409 );
					}
					$valid = Content::only( $data, array( 'revision', 'enabled', 'publishing', 'types', 'publisher', 'woo', 'inventory', 'scopes' ) );
					if ( is_wp_error( $valid ) ) {
						return $valid;
					}
					foreach ( array( 'enabled', 'publishing', 'woo', 'inventory' ) as $key ) {
						if ( array_key_exists( $key, $data ) ) {
							if ( ! is_bool( $data[ $key ] ) ) {
								return Access::error( 'invalid_settings', 'Switches must be boolean values.' );
							}
							if ( in_array( $key, array( 'woo', 'inventory' ), true ) && $data[ $key ] && ! Config::woo_active() ) {
								return Access::error( 'integration_unavailable', 'WooCommerce is no longer active. Reload this page.' );
							}
							$s[ $key ] = $data[ $key ];
						}
					}
					foreach ( array(
						'types'  => array_keys( Catalog::types() ),
						'scopes' => Config::scopes(),
					) as $field => $allowed ) {
						if ( array_key_exists( $field, $data ) ) {
							if ( ! is_array( $data[ $field ] ) || ! array_is_list( $data[ $field ] ) || array_filter( $data[ $field ], static fn( $v ) => ! is_string( $v ) ) || array_diff( $data[ $field ], $allowed ) ) {
								return Access::error( 'invalid_settings', 'Choose only supported content and permissions.' );
							}
							$s[ $field ] = array_values( array_unique( $data[ $field ] ) );
						}
					}
					if ( isset( $data['publisher'] ) ) {
						if ( ! is_int( $data['publisher'] ) || ! get_userdata( $data['publisher'] ) || ! user_can( $data['publisher'], 'edit_posts' ) ) {
							return Access::error( 'invalid_publisher', 'Choose an existing WordPress account with editing permissions.' );
						}
						if ( $s['publisher'] !== $data['publisher'] ) {
							delete_option( 'kriyo_ai_credential' );
						}
						$s['publisher'] = $data['publisher'];
					}
					++$s['revision'];
					if ( ! update_option( 'kriyo_ai_settings', $s, false ) ) {
						return Access::error( 'save_failed', 'Settings could not be saved. Reload and try again.', 500 );
					}
					Store::log( 'settings', 'saved' );
					return array(
						'revision' => $s['revision'],
						'message'  => 'Changes saved. Requests will use these permissions immediately.',
					);
				}
			)
		);
	}

	public static function key(): void {
		self::guard();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() verifies the administrator nonce before input access.
		$mode = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : '';
		self::reply(
			Store::locked(
				static function () use ( $mode ) {
					if ( 'revoke' === $mode ) {
						delete_option( 'kriyo_ai_credential' );
						Store::log( 'connection', 'revoked' );
						return array( 'message' => 'Connection revoked. The old key no longer works.' );
					}
					if ( 'generate' !== $mode ) {
						return Access::error( 'invalid_action', 'Choose generate or revoke.' );
					}
					return Config::generate();
				}
			)
		);
	}

	public static function users(): void {
		self::guard();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() verifies the administrator nonce before input access.
		$search = isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '';
		$args   = array(
			'number'     => 30,
			'capability' => 'edit_posts',
			'orderby'    => 'display_name',
		);
		if ( $search ) {
			$args['search']         = '*' . $search . '*';
			$args['search_columns'] = array( 'display_name', 'user_login' );
		}
		$items = array();
		foreach ( get_users( $args ) as $user ) {
			if ( user_can( $user, 'edit_posts' ) ) {
				$items[] = array(
					'id'   => $user->ID,
					'name' => $user->display_name,
				);
			}
		}
		self::reply( $items );
	}

	private static function toggle( string $key, string $label, string $help, bool $value ): void {
		?>
		<label class="kriyo-switch" for="kriyo-<?php echo esc_attr( $key ); ?>"><span><strong><?php echo esc_html( $label ); ?></strong><span class="kriyo-help"><?php echo esc_html( $help ); ?></span></span><input type="checkbox" role="switch" id="kriyo-<?php echo esc_attr( $key ); ?>" name="<?php echo esc_attr( $key ); ?>" <?php checked( $value ); ?> /></label>
		<?php
	}

	private static function submit(): void {
		?>
		<div class="kriyo-actions"><button class="button button-primary" type="submit">Save changes</button><span class="kriyo-save-state" role="status" aria-live="polite"></span></div>
		<?php
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s     = Config::get();
		$c     = get_option( 'kriyo_ai_credential', array() );
		$brand = Config::brand();
		$tabs  = array(
			'overview'     => 'Overview',
			'connection'   => 'Connection',
			'content'      => 'Content permissions',
			'integrations' => 'Integrations',
			'activity'     => 'Activity',
			'settings'     => 'Settings',
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only allowlisted navigation without state changes.
		$tab = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : 'overview';
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'overview';
		}
		$health = ! $s['enabled'] ? 'Connection disabled' : ( ! $c ? 'Key needed' : ( empty( $c['last_success'] ) ? 'Waiting for first request' : 'Request received' ) );
		?>
		<div class="wrap kriyo-admin" id="kriyo-admin">
		<header class="kriyo-header"><div class="kriyo-brand"><img src="<?php echo esc_url( $brand['logo'] ); ?>" alt="" width="38" height="38" /><div><span class="kriyo-eyebrow">YOUR SITE. YOUR PERMISSIONS.</span><h1><?php echo esc_html( $brand['name'] ); ?></h1></div></div><span class="kriyo-pill <?php echo $s['enabled'] && $c ? 'kriyo-pill-green' : ''; ?>"><?php echo esc_html( $health ); ?></span></header>
		<nav class="kriyo-nav" aria-label="Connection settings sections">
		<?php
		foreach ( $tabs as $key => $label ) :
			?>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=kriyo-ai&section=' . $key ) ); ?>" <?php echo $tab === $key ? 'aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a><?php endforeach; ?></nav>
		<div id="kriyo-notice" class="kriyo-notice" role="status" aria-live="polite" hidden></div>
		<div class="kriyo-layout"><main class="kriyo-main"><h2><?php echo esc_html( $tabs[ $tab ] ); ?></h2>
		<?php if ( 'overview' === $tab ) : ?>
		<section class="kriyo-health"><span class="kriyo-eyebrow">CONNECTION HEALTH</span><h3><?php echo esc_html( $health ); ?></h3><p><?php echo empty( $c['last_success'] ) ? 'No successful external request has been received with the current key.' : 'Last successful request: ' . esc_html( $c['last_success'] ); ?></p><a class="kriyo-link" href="<?php echo esc_url( admin_url( 'admin.php?page=kriyo-ai&section=connection' ) ); ?>">Set up your connection <span aria-hidden="true">→</span></a></section>
		<form class="kriyo-form kriyo-panel">
			<?php
			self::toggle( 'enabled', 'Enable ' . $brand['name'] . ' connection', 'OFF blocks every external request. You can always manage these settings here.', $s['enabled'] );
			self::toggle( 'publishing', 'Allow publishing', 'OFF permits discovery and reading only. ON allows permitted content and media changes immediately.', $s['publishing'] );
			self::submit();
			?>
		</form>
		<?php elseif ( 'connection' === $tab ) : ?>
		<ol class="kriyo-steps"><li><strong>Enable connection</strong><span>Use the switch on Overview.</span></li><li><strong>Choose permissions</strong><span>Pick content and an account below.</span></li><li><strong>Generate your key</strong><span>Copy it to your trusted client.</span></li></ol>
		<form class="kriyo-form kriyo-panel"><h3>Publishing account</h3><p>Requests use this account’s current WordPress permissions. Changing it revokes the existing key.</p><label for="kriyo-user-search">Find a publishing account</label><input type="search" id="kriyo-user-search" placeholder="Search by display name or username" autocomplete="off" /><span id="kriyo-user-state" role="status" class="kriyo-help"></span><label for="kriyo-publisher">Publishing account</label><select id="kriyo-publisher" name="publisher" required><option value="">Choose an account</option>
			<?php
			$users = get_users(
				array(
					'number'     => 30,
					'capability' => 'edit_posts',
				)
			);
			if ( $s['publisher'] && get_userdata( $s['publisher'] ) ) {
				array_unshift( $users, get_userdata( $s['publisher'] ) );
			} $seen = array();
			foreach ( $users as $user ) :
				if ( isset( $seen[ $user->ID ] ) ) {
					continue;
				} $seen[ $user->ID ] = true;
				?>
																																																																																																																																																	<option value="<?php echo esc_attr( $user->ID ); ?>" <?php selected( $s['publisher'], $user->ID ); ?>><?php echo esc_html( $user->display_name ); ?></option><?php endforeach; ?></select>
		<details><summary>Connection scopes</summary><p>New keys receive the selected scopes. To expand an existing key’s access, save and generate a new key.</p><div class="kriyo-checks" data-array="scopes">
			<?php
			foreach ( Config::scopes() as $scope ) :
				if ( str_starts_with( $scope, 'products:' ) || 'inventory:write' === $scope ) {
					if ( ! Config::woo_active() || ! $s['woo'] ) {
						continue; }
				}
				?>
			<label><input type="checkbox" name="scopes[]" value="<?php echo esc_attr( $scope ); ?>" <?php checked( in_array( $scope, $s['scopes'], true ) ); ?> /><?php echo esc_html( $scope ); ?></label><?php endforeach; ?></div></details><?php self::submit(); ?></form>
		<section class="kriyo-panel"><h3>Connection key</h3><p><?php echo $c ? 'A key is configured. Generating another immediately revokes it.' : 'Save your publishing account and permissions, then generate a key.'; ?></p><label for="kriyo-site-url">Site URL</label><div class="kriyo-copy"><input id="kriyo-site-url" readonly value="<?php echo esc_url( home_url() ); ?>" /><button class="button" type="button" data-copy="kriyo-site-url">Copy URL</button></div><div class="kriyo-actions"><button class="button button-primary" type="button" id="kriyo-generate">Generate connection key</button>
			<?php
			if ( $c ) :
				?>
			<button class="button kriyo-danger" type="button" id="kriyo-revoke">Revoke key</button><?php endif; ?></div></section>
		<?php elseif ( 'content' === $tab ) : ?>
		<form class="kriyo-form kriyo-panel"><h3>Content this connection can use</h3><p>Only compatible public, REST-enabled content types appear. Pages and custom types require your explicit selection. New selections require a new key.</p><label for="kriyo-type-search">Find a content type</label><input type="search" id="kriyo-type-search" placeholder="Filter available types" /><div class="kriyo-checks" data-array="types">
			<?php
			foreach ( Catalog::types() as $name => $type ) :
				?>
			<label class="kriyo-type-row"><input type="checkbox" name="types[]" value="<?php echo esc_attr( $name ); ?>" <?php checked( in_array( $name, $s['types'], true ) ); ?> /><span><strong><?php echo esc_html( $type->label ); ?></strong><span class="kriyo-help"><?php echo esc_html( $name ); ?> · Title, body and supported taxonomies</span></span></label><?php endforeach; ?></div><p id="kriyo-no-types" hidden>No matching content types.</p><?php self::submit(); ?></form>
		<?php elseif ( 'integrations' === $tab ) : ?>
			<?php
			if ( Config::woo_active() ) :
				?>
				<form class="kriyo-form kriyo-panel"><div class="kriyo-panel-title"><h3>WooCommerce</h3><span class="kriyo-pill kriyo-pill-green">Active plugin</span></div><?php self::toggle( 'woo', 'Enable product connection', 'Allow the dedicated simple-product adapter. Product scopes must also be added to the connection key.', $s['woo'] ); ?><div id="kriyo-woo-options" <?php echo $s['woo'] ? '' : 'hidden'; ?>><p>Simple products: name, descriptions, SKU, prices, categories, tags and images. Other product types can be discovered but cannot be changed.</p><?php self::toggle( 'inventory', 'Allow inventory changes', 'Also requires the inventory:write connection scope and product editing permission.', $s['inventory'] ); ?></div><?php self::submit(); ?></form>
				<?php
else :
	?>
				<section class="kriyo-panel kriyo-empty"><span class="dashicons dashicons-admin-plugins" aria-hidden="true"></span><h3>No supported active integrations</h3><p>When WooCommerce is active, its product connection settings appear here. This connection never activates another plugin.</p></section><?php endif; ?>
			<?php
		elseif ( 'activity' === $tab ) :
			$rows = Store::activity();
			?>
		<section class="kriyo-panel"><h3>Recent site activity</h3><p>Up to 200 events from the last 30 days. No keys, content bodies or request headers are logged.</p>
			<?php
			if ( ! $rows ) :
				?>
			<div class="kriyo-empty"><h3>No activity yet</h3><p>Save your settings or send an authorized request to start.</p></div>
				<?php
else :
	?>
			<div class="kriyo-table-wrap" role="region" aria-label="Recent activity table" tabindex="0"><table class="widefat striped"><caption class="screen-reader-text">Recent connection activity, newest first</caption><thead><tr><th>Time (UTC)</th><th>Action</th><th>Result</th><th>Content ID</th></tr></thead><tbody>
			<?php
			foreach ( $rows as $row ) :
				?>
	<tr><td><?php echo esc_html( $row['created'] ); ?></td><td><?php echo esc_html( $row['action'] ); ?></td><td><?php echo esc_html( $row['result'] ); ?></td><td><?php echo $row['object_id'] ? esc_html( $row['object_id'] ) : '—'; ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
		<?php else : ?>
		<section class="kriyo-panel"><h3>Site diagnostics</h3><dl class="kriyo-diagnostics"><div><dt>Secure connection</dt><dd><?php echo is_ssl() && 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME ) ? 'HTTPS configured' : 'Action needed: configure HTTPS for the site and administration.'; ?></dd></div><div><dt>Publishing account</dt><dd><?php echo $s['publisher'] && user_can( $s['publisher'], 'edit_posts' ) ? 'Available' : 'Choose an account with editing permissions in Connection.'; ?></dd></div><div><dt>API endpoint</dt><dd><code><?php echo esc_url( rest_url( NS ) ); ?></code></dd></div><div><dt>Configuration revision</dt><dd><?php echo esc_html( $s['revision'] ); ?></dd></div><div><dt>Version</dt><dd><?php echo esc_html( VERSION ); ?> · API schema 1.0</dd></div></dl></section><section class="kriyo-panel"><h3>Disconnecting and removing</h3><p>Revoke the key in Connection to stop that client immediately. Deactivation invalidates the connection; reactivation requires a new key. Uninstall removes this plugin’s settings, credentials and logs, while your website content and media remain.</p></section>
		<?php endif; ?>
		</main><aside class="kriyo-aside"><section class="kriyo-panel"><span class="kriyo-eyebrow">YOU STAY IN CONTROL</span><h3>Publish when you choose</h3><p>With publishing enabled, an authorized Post request publishes immediately. There is no approval queue.</p><p>Turning permissions back on never replays earlier requests automatically.</p></section><section class="kriyo-aside-note"><h3>Ready for your client</h3><p>This plugin provides the connection API. A Superagento connection has not been paired in this release.</p><p>Keep the key private. Send it only in an HTTPS Authorization header.</p></section></aside></div>
		<dialog id="kriyo-key-dialog" aria-labelledby="kriyo-key-title"><h2 id="kriyo-key-title">Copy your connection key</h2><p>This key is shown once. Store it in your trusted client’s secret storage.</p><label for="kriyo-key-value">Connection key</label><textarea id="kriyo-key-value" readonly rows="3" spellcheck="false" autocomplete="off"></textarea><div class="kriyo-actions"><button class="button button-primary" type="button" data-copy="kriyo-key-value">Copy key</button><button class="button" type="button" id="kriyo-key-done">I’ve saved the key</button></div><span id="kriyo-key-copy-state" role="status"></span></dialog>
		<footer class="kriyo-footer">Site-local permissions · No automatic publishing queue · <?php echo esc_html( $brand['name'] ); ?> <?php echo esc_html( VERSION ); ?></footer>
		</div>
		<?php
	}
}
