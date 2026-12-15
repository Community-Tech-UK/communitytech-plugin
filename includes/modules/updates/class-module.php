<?php
/**
 * Updates Module
 *
 * Lets the weekly update routine update plugins and themes over the REST API, one at a time,
 * and undo an update. Before each update the current copy is saved as a zip, so a bad update
 * can be put back in seconds without restoring the whole site.
 *
 * Endpoints:
 *   GET  /wp-json/communitytech/v1/updates                  → fresh list of available updates
 *   POST /wp-json/communitytech/v1/updates/plugin           → { "item": "elementor/elementor.php" }
 *   POST /wp-json/communitytech/v1/updates/theme            → { "item": "hello-elementor" }
 *   POST /wp-json/communitytech/v1/updates/plugin/rollback  → put the saved copy back
 *   POST /wp-json/communitytech/v1/updates/theme/rollback   → put the saved copy back
 *
 * Core WordPress updates are not handled here; minor releases update themselves and major
 * releases are done by hand after testing.
 *
 * @package CommunityTech
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CommunityTech_Module_Updates extends CommunityTech_Module_Base {

	private const REST_NAMESPACE = 'communitytech/v1';
	private const OPTION_KEY     = 'communitytech_update_rollbacks';
	private const SAVE_DIR       = 'communitytech-rollback';
	private const LOCK           = 'communitytech_updates';
	private const LOCK_TIMEOUT   = 15 * MINUTE_IN_SECONDS;
	private const CACHE_OPTION   = 'communitytech_elementor_cache_clear';

	public function get_name(): string {
		return 'Updates';
	}

	public function get_slug(): string {
		return 'updates';
	}

	public function is_available(): bool {
		return class_exists( 'ZipArchive' );
	}

	public function init(): void {
		// Keep WordPress's own background updater out of the way while an update or rollback runs here.
		add_filter( 'automatic_updater_disabled', function ( $disabled ) {
			return $disabled || (int) get_option( self::LOCK . '.lock' ) > time() - self::LOCK_TIMEOUT;
		} );
		add_action( 'wp_loaded', [ $this, 'clear_elementor_cache_if_due' ] );
	}

	public function get_info(): array {
		return array_merge( parent::get_info(), [
			'description' => 'Update plugins and themes one at a time over REST, keeping the previous copy so an update can be undone.',
		] );
	}

	// -------------------------------------------------------------------------
	//  REST Route Registration
	// -------------------------------------------------------------------------

	public function register_rest_routes(): void {
		register_rest_route( self::REST_NAMESPACE, '/updates', [
			'methods'             => 'GET',
			'callback'            => [ $this, 'list_updates' ],
			'permission_callback' => [ $this, 'check_permissions' ],
		] );

		$item_arg = [
			'item' => [
				'required'    => true,
				'type'        => 'string',
				'minLength'   => 1,
				'description' => 'Plugin file (e.g. "elementor/elementor.php") or theme folder (e.g. "hello-elementor").',
			],
		];

		register_rest_route( self::REST_NAMESPACE, '/updates/(?P<type>plugin|theme)', [
			'methods'             => 'POST',
			'callback'            => [ $this, 'update_item' ],
			'permission_callback' => [ $this, 'check_permissions' ],
			'args'                => $item_arg,
		] );

		register_rest_route( self::REST_NAMESPACE, '/updates/(?P<type>plugin|theme)/rollback', [
			'methods'             => 'POST',
			'callback'            => [ $this, 'rollback_item' ],
			'permission_callback' => [ $this, 'check_permissions' ],
			'args'                => $item_arg,
		] );
	}

	public function check_permissions(): bool {
		return current_user_can( 'update_plugins' ) && current_user_can( 'update_themes' );
	}

	// -------------------------------------------------------------------------
	//  Endpoint Callbacks
	// -------------------------------------------------------------------------

	/**
	 * GET /updates — asks WordPress.org (and any paid plugin's own updater) for fresh data.
	 */
	public function list_updates() {
		$this->load_admin_includes();

		wp_clean_update_cache();
		wp_update_plugins();
		wp_update_themes();
		wp_version_check();

		// Never report a failed check as "no updates". Only a successful answer from WordPress.org fills
		// `checked` with every installed plugin and theme (paid-plugin updaters add `response` entries
		// even when it failed), and a successful core check always holds at least one offer.
		$plugin_updates = get_site_transient( 'update_plugins' );
		$theme_updates  = get_site_transient( 'update_themes' );
		$core           = get_site_transient( 'update_core' );
		$checks         = [
			'plugin' => [] === array_diff_key( get_plugins(), (array) ( $plugin_updates->checked ?? [] ) ),
			'theme'  => [] === array_diff_key( wp_get_themes(), (array) ( $theme_updates->checked ?? [] ) ), // The same list core sends (broken themes are left out).
			'core'   => ! empty( $core->updates ),
		];
		foreach ( $checks as $what => $ok ) {
			if ( ! $ok ) {
				return new WP_Error( 'communitytech_check_failed', "Could not check WordPress.org for {$what} updates.", [ 'status' => 502 ] );
			}
		}

		$saved   = get_option( self::OPTION_KEY, [] );
		$plugins = [];
		$themes  = [];

		foreach ( get_plugins() as $file => $data ) {
			$update    = $plugin_updates->response[ $file ] ?? null;
			$plugins[] = [
				'item'              => $file,
				'name'              => $data['Name'],
				'version'           => $data['Version'],
				'active'            => is_plugin_active( $file ),
				'new_version'       => $update->new_version ?? null,
				'package_available' => $update ? ! empty( $update->package ) : null,
				'saved_copy'        => $this->saved_summary( $saved, 'plugin', $file ),
			];
		}

		$active_theme = get_stylesheet();
		$parent_theme = get_template();
		foreach ( wp_get_themes() as $stylesheet => $theme ) {
			$update   = $theme_updates->response[ $stylesheet ] ?? null;
			$themes[] = [
				'item'              => $stylesheet,
				'name'              => $theme->get( 'Name' ),
				'version'           => $theme->get( 'Version' ),
				'active'            => in_array( $stylesheet, [ $active_theme, $parent_theme ], true ),
				'new_version'       => $update['new_version'] ?? null,
				'package_available' => $update ? ! empty( $update['package'] ) : null,
				'saved_copy'        => $this->saved_summary( $saved, 'theme', $stylesheet ),
			];
		}

		$core_offers = [];
		foreach ( $core->updates as $offer ) {
			if ( 'upgrade' === ( $offer->response ?? '' ) ) {
				$core_offers[] = $offer->current;
			}
		}

		return new WP_REST_Response( [
			'core'    => [
				'version'   => get_bloginfo( 'version' ),
				'available' => array_values( array_unique( $core_offers ) ),
			],
			'php'             => PHP_VERSION,
			'plugins'         => $plugins,
			'themes'          => $themes,
			'elementor_cache' => get_option( self::CACHE_OPTION, null ), // The last clear after a rollback.
		], 200 );
	}

	/**
	 * POST /updates/{plugin|theme} — save the current copy, then update.
	 */
	public function update_item( WP_REST_Request $request ) {
		$this->load_admin_includes();
		return $this->locked( fn() => $this->do_update( $request['type'], (string) $request['item'] ) );
	}

	/**
	 * POST /updates/{plugin|theme}/rollback — put the copy saved before the last update back.
	 */
	public function rollback_item( WP_REST_Request $request ) {
		$this->load_admin_includes();
		return $this->locked( fn() => $this->do_rollback( $request['type'], (string) $request['item'] ) );
	}

	private function do_update( string $type, string $item ) {
		$current = $this->find_item( $type, $item );
		if ( is_wp_error( $current ) ) {
			return $current;
		}

		$update = $this->pending_update( $type, $item );
		if ( null === $update ) {
			return new WP_Error( 'communitytech_no_update', "No update is available for {$item}.", [ 'status' => 409 ] );
		}
		if ( empty( $update['package'] ) ) {
			return new WP_Error(
				'communitytech_no_package',
				"An update to {$update['new_version']} exists for {$item}, but no download is available (usually a missing or expired licence).",
				[ 'status' => 409 ]
			);
		}

		$this->allow_long_request();

		// Never update without a copy to go back to.
		$target = $this->key( $type, $item );
		$file   = $this->zip_folder( $type, $item, $current['dir'], $current['version'] );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		$this->record_copy( $target, $file, $current['version'] );

		// Paid add-ons often update their free partner plugin too (e.g. gosmtp-pro updates gosmtp),
		// so save the partner as well and keep that copy only if the update changed it.
		$partner_zips = [];
		foreach ( $this->partners( $type, $item ) as $key => $partner ) {
			$zip = $this->zip_folder( 'plugin', $partner['item'], $partner['dir'], $partner['version'] );
			if ( is_wp_error( $zip ) ) {
				array_map( [ $this, 'delete_zip' ], $partner_zips );
				return $zip;
			}
			$partner_zips[ $key ] = $zip;
		}

		$before   = $this->versions();
		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = 'plugin' === $type ? new Plugin_Upgrader( $skin ) : new Theme_Upgrader( $skin );
		// Some plugins print HTML while updating: the Softaculous add-ons (gosmtp-pro, loginizer-security
		// and others) update their free partner with a default skin, whose show_message() calls
		// wp_ob_end_flush_all(). An ordinary buffer would be flushed straight into the JSON reply, so
		// this one cannot be removed: it keeps what is printed, then lets the reply through.
		$printed   = '';
		$capturing = true;
		$level     = ob_get_level();
		ob_start(
			static function ( string $buffer ) use ( &$printed, &$capturing ): string {
				if ( $capturing ) {
					$printed .= $buffer;
					return '';
				}
				return $buffer;
			},
			0,
			PHP_OUTPUT_HANDLER_CLEANABLE | PHP_OUTPUT_HANDLER_FLUSHABLE
		);
		$reporting = error_reporting( error_reporting() & ~E_NOTICE ); // wp_ob_end_flush_all() notices it cannot remove the buffer.
		try {
			$results = $upgrader->bulk_upgrade( [ $item ] );
		} finally {
			error_reporting( $reporting );
			while ( ob_get_level() > $level + 1 && ob_end_clean() ) {
				// Close buffers a plugin left open above ours.
			}
			ob_clean(); // Passes what was printed to the handler.
			$capturing = false; // From here on (including any fatal error page) output goes out as normal.
			remove_action( 'shutdown', 'wp_ob_end_flush_all', 1 ); // PHP sends the buffer at the end of the request.
		}
		$printed = trim( wp_strip_all_tags( $printed ) );
		$error    = $this->upgrade_error( $results, $item, $skin );
		$after    = $this->versions();

		$also_changed = [];
		$kept         = [];
		foreach ( $before as $key => $version ) {
			if ( $key === $target || ( $after[ $key ] ?? null ) === $version ) {
				continue;
			}
			if ( isset( $partner_zips[ $key ] ) ) {
				$this->record_copy( $key, $partner_zips[ $key ], $version );
				unset( $partner_zips[ $key ] );
				$kept[] = $key;
			}
			[ $changed_type, $changed_item ] = explode( ':', $key, 2 );
			$also_changed[] = [
				'item'       => $changed_item,
				'type'       => $changed_type,
				'from'       => $version,
				'to'         => $after[ $key ] ?? null,
				'saved_copy' => in_array( $key, $kept, true ),
			];
		}
		array_map( [ $this, 'delete_zip' ], $partner_zips ); // Partners the update left alone.
		if ( $kept ) {
			$this->record_copy( $target, $file, $current['version'], $kept );
		}

		if ( $error ) {
			return new WP_Error( 'communitytech_update_failed', $error, [
				'status'       => 500,
				'saved_copy'   => $current['version'],
				'also_changed' => $also_changed,
				'messages'     => $skin->get_upgrade_messages(),
				'printed'      => $printed,
			] );
		}

		return new WP_REST_Response( [
			'item'         => $item,
			'type'         => $type,
			'from'         => $current['version'],
			'to'           => $after[ $target ] ?? null,
			'active'       => 'plugin' === $type ? is_plugin_active( $item ) : $current['active'],
			'saved_copy'   => $current['version'],
			'also_changed' => $also_changed, // Rolling back the item also rolls back those with a saved copy.
		], 200 );
	}

	/**
	 * Puts the item back, then any partner plugin its last update changed.
	 */
	private function do_rollback( string $type, string $item ) {
		$record = get_option( self::OPTION_KEY, [] )[ $this->key( $type, $item ) ] ?? null;
		$result = $this->rollback_one( $type, $item );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$result['partners'] = [];
		foreach ( $record['partners'] ?? [] as $key ) {
			[ $partner_type, $partner_item ] = explode( ':', $key, 2 );
			$partner = $this->rollback_one( $partner_type, $partner_item );
			$result['partners'][] = is_wp_error( $partner )
				? [ 'item' => $partner_item, 'error' => $partner->get_error_message() ]
				: $partner;
		}

		// Elementor stores rendered widget output and CSS. After a rollback those can still hold what the
		// newer version produced (for example an empty widget), and swapping files back does not clear
		// them, unlike a real update. They are cleared at the start of the next request: this request still
		// runs the code that was just replaced, so clearing here fails when Elementor itself was rolled back.
		// The id lets a caller match this rollback to the outcome GET /updates reports later.
		$result['elementor_cache'] = [ 'status' => 'due', 'id' => wp_generate_uuid4(), 'requested' => time() ];
		update_option( self::CACHE_OPTION, $result['elementor_cache'], true ); // Read on every request, so autoloaded.

		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * Runs on every request once WordPress has loaded; does nothing unless a rollback asked for a clear.
	 * The outcome stays in the option, so the update routine can read it from GET /updates:
	 * "cleared", "not active", "error: ...", or "clearing" if the clear never finished.
	 */
	public function clear_elementor_cache_if_due(): void {
		$state = get_option( self::CACHE_OPTION );
		if ( ! is_array( $state ) || 'due' !== ( $state['status'] ?? '' ) ) {
			return;
		}
		$loaded = class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->files_manager );
		if ( ! $loaded && $this->elementor_active() ) {
			return; // Active, but unloaded for this request (some speed plugins do that); a later request clears.
		}
		// Only one request does the clear: it claims it by switching the stored state from due to clearing.
		$claimed = [ 'status' => 'clearing' ] + $state;
		if ( ! $this->swap_cache_state( $state, $claimed ) ) {
			return;
		}
		if ( ! $loaded ) {
			$state['status'] = 'not active';
		} else {
			try {
				\Elementor\Plugin::$instance->files_manager->clear_cache();
				$state['status'] = 'cleared';
			} catch ( \Throwable $e ) {
				$state['status'] = 'error: ' . $e->getMessage();
				error_log( 'CommunityTech: clearing the Elementor cache after a rollback failed: ' . $e->getMessage() );
			}
		}
		$state['done'] = time();
		// If a newer rollback asked for another clear meanwhile, its request stands and this result is dropped.
		$this->swap_cache_state( $claimed, $state );
	}

	/**
	 * Replaces the stored state only if it still is $from, checked in the database itself, so requests
	 * running at the same time (or reading a stale object cache) cannot overwrite each other.
	 */
	private function swap_cache_state( array $from, array $to ): bool {
		global $wpdb;
		$changed = $wpdb->update(
			$wpdb->options,
			[ 'option_value' => maybe_serialize( $to ) ],
			[ 'option_name' => self::CACHE_OPTION, 'option_value' => maybe_serialize( $from ) ]
		);
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( self::CACHE_OPTION, 'options' );
		return 1 === $changed;
	}

	private function elementor_active(): bool {
		$active = (array) get_option( 'active_plugins', [] );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) ) );
		}
		return in_array( 'elementor/elementor.php', $active, true );
	}

	/**
	 * Works from the saved copy alone, so it still runs when an update has left the item
	 * unreadable or missing.
	 *
	 * @return array|WP_Error
	 */
	private function rollback_one( string $type, string $item ) {
		$saved = get_option( self::OPTION_KEY, [] )[ $this->key( $type, $item ) ] ?? null;
		$zip   = $saved ? $this->save_dir() . '/' . $saved['file'] : null;
		if ( ! $zip || ! is_file( $zip ) ) {
			return new WP_Error( 'communitytech_no_saved_copy', "No saved copy of {$item} to go back to.", [ 'status' => 404 ] );
		}

		$this->allow_long_request();

		$fs = $this->filesystem();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}

		$folder  = 'plugin' === $type ? dirname( $item ) : $item;
		$dir     = ( 'plugin' === $type ? WP_PLUGIN_DIR : get_theme_root( $item ) ) . '/' . $folder;
		$before  = $this->find_item( $type, $item );
		$working = WP_CONTENT_DIR . '/upgrade/communitytech-rollback-' . wp_generate_password( 12, false );
		$aside   = WP_CONTENT_DIR . '/upgrade/communitytech-old-' . $folder . '-' . wp_generate_password( 8, false ); // Outside plugins/ and themes/ so a leftover never shows as an installed item.

		$unzipped = unzip_file( $zip, $working );
		if ( is_wp_error( $unzipped ) ) {
			$fs->delete( $working, true );
			return $unzipped;
		}
		if ( ! is_dir( $working . '/' . $folder ) ) {
			$fs->delete( $working, true );
			return new WP_Error( 'communitytech_bad_saved_copy', "The saved copy of {$item} does not contain the {$folder} folder.", [ 'status' => 500 ] );
		}

		// Swap with two renames so the item is missing for as short a time as possible.
		$had_current = is_dir( $dir );
		if ( $had_current && ! $fs->move( $dir, $aside ) ) {
			$fs->delete( $working, true );
			return new WP_Error( 'communitytech_swap_failed', "Could not move the current {$folder} folder aside; nothing was changed.", [ 'status' => 500 ] );
		}
		if ( ! $fs->move( $working . '/' . $folder, $dir ) ) {
			$restored = ! $had_current || $fs->move( $aside, $dir );
			$fs->delete( $working, true );
			return new WP_Error(
				'communitytech_swap_failed',
				$restored
					? "Could not put the saved {$folder} folder in place; the current version was left as it was."
					: "Could not put the saved {$folder} folder in place, and could not move the current one back: it is at wp-content/upgrade/" . basename( $aside ) . '.',
				[ 'status' => 500 ]
			);
		}
		$leftover = $had_current && ! $fs->delete( $aside, true ) ? basename( $aside ) : null;
		$fs->delete( $working, true );
		wp_opcache_invalidate_directory( $dir );

		if ( 'plugin' === $type ) {
			wp_clean_plugins_cache();
		} else {
			wp_clean_themes_cache();
		}

		$after = $this->find_item( $type, $item );

		return [
			'item'     => $item,
			'type'     => $type,
			'from'     => is_wp_error( $before ) ? null : $before['version'],
			'to'       => is_wp_error( $after ) ? null : $after['version'],
			'active'   => is_wp_error( $after ) ? false : $after['active'],
			'leftover' => $leftover, // Old folder left in wp-content/upgrade/ because it could not be deleted, if any.
		];
	}

	/**
	 * Run one update or rollback at a time per site; a retried request must not overlap the first.
	 */
	private function locked( callable $work ) {
		$core_busy = (int) get_option( 'auto_updater.lock' ) > time() - HOUR_IN_SECONDS; // WordPress's own background updater.
		if ( $core_busy || ! WP_Upgrader::create_lock( self::LOCK, self::LOCK_TIMEOUT ) ) {
			return new WP_Error( 'communitytech_busy', 'Another update or rollback is already running on this site; try again in a few minutes.', [ 'status' => 409 ] );
		}
		try {
			return $work();
		} finally {
			WP_Upgrader::release_lock( self::LOCK );
		}
	}

	// -------------------------------------------------------------------------
	//  Helpers
	// -------------------------------------------------------------------------

	private function load_admin_includes(): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/theme.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/update.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-ajax-upgrader-skin.php';
	}

	private function allow_long_request(): void {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- disabled on some hosts.
		}
		ignore_user_abort( true ); // A dropped connection must not stop an update half way.
	}

	/**
	 * @return array{dir: string, version: string, active: bool}|WP_Error
	 */
	private function find_item( string $type, string $item ) {
		if ( 'plugin' === $type ) {
			$plugins = get_plugins();
			if ( ! isset( $plugins[ $item ] ) ) {
				return new WP_Error( 'communitytech_unknown_item', "Plugin {$item} is not installed.", [ 'status' => 404 ] );
			}
			if ( '.' === dirname( $item ) ) {
				return new WP_Error( 'communitytech_single_file_plugin', "{$item} is a single-file plugin; only plugins in their own folder are supported.", [ 'status' => 400 ] );
			}
			return [
				'dir'     => WP_PLUGIN_DIR . '/' . dirname( $item ),
				'version' => $plugins[ $item ]['Version'],
				'active'  => is_plugin_active( $item ),
			];
		}

		$theme = wp_get_theme( $item );
		if ( ! $theme->exists() ) {
			return new WP_Error( 'communitytech_unknown_item', "Theme {$item} is not installed.", [ 'status' => 404 ] );
		}
		return [
			'dir'     => $theme->get_stylesheet_directory(),
			'version' => $theme->get( 'Version' ),
			'active'  => in_array( $item, [ get_stylesheet(), get_template() ], true ),
		];
	}

	/**
	 * Update data WordPress already holds for this item, refreshed once if it holds none.
	 *
	 * @return array{new_version: string, package: string}|null
	 */
	private function pending_update( string $type, string $item ): ?array {
		$read = function () use ( $type, $item ): ?array {
			if ( 'plugin' === $type ) {
				$offer = get_site_transient( 'update_plugins' )->response[ $item ] ?? null;
				return $offer ? [ 'new_version' => (string) $offer->new_version, 'package' => (string) ( $offer->package ?? '' ) ] : null;
			}
			$offer = get_site_transient( 'update_themes' )->response[ $item ] ?? null;
			return $offer ? [ 'new_version' => (string) $offer['new_version'], 'package' => (string) ( $offer['package'] ?? '' ) ] : null;
		};

		$found = $read();
		if ( null === $found ) {
			'plugin' === $type ? wp_update_plugins() : wp_update_themes();
			$found = $read();
		}
		return $found;
	}

	/**
	 * Zip the item's folder into the protected save folder.
	 *
	 * @return string|WP_Error The zip's file name.
	 */
	private function zip_folder( string $type, string $item, string $dir, string $version ) {
		$save_dir = $this->prepare_save_dir();
		if ( is_wp_error( $save_dir ) ) {
			return $save_dir;
		}

		$folder = basename( $dir );
		$file   = sanitize_file_name( "{$type}-{$folder}-{$version}-" . wp_generate_password( 16, false ) . '.zip' );
		$path   = $save_dir . '/' . $file;

		$zip = new ZipArchive();
		if ( true !== $zip->open( $path, ZipArchive::CREATE | ZipArchive::EXCL ) ) {
			return new WP_Error( 'communitytech_save_failed', "Could not create a saved copy of {$item}; nothing was updated.", [ 'status' => 500 ] );
		}

		$base  = dirname( $dir ) . '/';
		$files = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::SELF_FIRST
		);
		$zip->addEmptyDir( $folder );
		foreach ( $files as $entry ) {
			$relative = substr( $entry->getPathname(), strlen( $base ) );
			if ( $entry->isDir() ) {
				$zip->addEmptyDir( $relative );
			} elseif ( ! $zip->addFile( $entry->getPathname(), $relative ) ) {
				$zip->close();
				$this->delete_zip( $file );
				return new WP_Error( 'communitytech_save_failed', "Could not add {$relative} to the saved copy; nothing was updated.", [ 'status' => 500 ] );
			}
		}
		if ( ! $zip->close() || ! is_file( $path ) ) {
			$this->delete_zip( $file );
			return new WP_Error( 'communitytech_save_failed', "Could not finish the saved copy of {$item}; nothing was updated.", [ 'status' => 500 ] );
		}

		return $file;
	}

	/**
	 * Make a zip the saved copy for an item, replacing (and deleting) any older one.
	 *
	 * @param string[] $partners Keys of partner items that the next rollback should also put back.
	 */
	private function record_copy( string $key, string $file, string $version, array $partners = [] ): void {
		$saved = get_option( self::OPTION_KEY, [] );
		if ( isset( $saved[ $key ]['file'] ) && $saved[ $key ]['file'] !== $file ) {
			$this->delete_zip( $saved[ $key ]['file'] );
		}
		$saved[ $key ] = [
			'file'     => $file,
			'version'  => $version,
			'created'  => gmdate( 'c' ),
			'partners' => $partners,
		];
		update_option( self::OPTION_KEY, $saved, false );
	}

	private function delete_zip( string $file ): void {
		@unlink( $this->save_dir() . '/' . $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}

	/**
	 * Installed plugins whose folder name the item's folder extends, e.g. "gosmtp" for
	 * "gosmtp-pro" or "elementor" for "elementor-pro".
	 *
	 * @return array<string, array{item: string, dir: string, version: string}> Keyed like the saved copies.
	 */
	private function partners( string $type, string $item ): array {
		if ( 'plugin' !== $type ) {
			return [];
		}
		$folder   = dirname( $item );
		$partners = [];
		foreach ( get_plugins() as $file => $data ) {
			$other = dirname( $file );
			if ( '.' !== $other && $other !== $folder && str_starts_with( $folder, $other . '-' ) ) {
				$partners[ $this->key( 'plugin', $file ) ] = [
					'item'    => $file,
					'dir'     => WP_PLUGIN_DIR . '/' . $other,
					'version' => $data['Version'],
				];
			}
		}
		return $partners;
	}

	/**
	 * Every installed plugin and theme version, keyed like the saved copies.
	 *
	 * @return array<string, string>
	 */
	private function versions(): array {
		wp_clean_plugins_cache( false );
		wp_clean_themes_cache( false );
		$versions = [];
		foreach ( get_plugins() as $file => $data ) {
			$versions[ $this->key( 'plugin', $file ) ] = $data['Version'];
		}
		// wp_get_themes() keeps its objects for the whole request, so it would return pre-update versions.
		foreach ( array_keys( (array) search_theme_directories( true ) ) as $stylesheet ) {
			$versions[ $this->key( 'theme', $stylesheet ) ] = wp_get_theme( $stylesheet )->get( 'Version' );
		}
		return $versions;
	}

	/**
	 * The save folder sits in wp-content and is closed to web visitors.
	 *
	 * @return string|WP_Error
	 */
	private function prepare_save_dir() {
		$dir = $this->save_dir();
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'communitytech_save_failed', "Could not create {$dir}; nothing was updated.", [ 'status' => 500 ] );
		}
		$guards = [
			'.htaccess'  => "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
			'index.php'  => "<?php\n// Silence is golden.\n",
			'web.config' => "<?xml version=\"1.0\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
		];
		foreach ( $guards as $name => $contents ) {
			if ( ! is_file( "{$dir}/{$name}" ) && false === file_put_contents( "{$dir}/{$name}", $contents ) ) {
				return new WP_Error( 'communitytech_save_failed', "Could not protect {$dir}; nothing was updated.", [ 'status' => 500 ] );
			}
		}
		return $dir;
	}

	private function save_dir(): string {
		return WP_CONTENT_DIR . '/' . self::SAVE_DIR;
	}

	private function key( string $type, string $item ): string {
		return "{$type}:{$item}";
	}

	private function saved_summary( array $saved, string $type, string $item ): ?array {
		$entry = $saved[ $this->key( $type, $item ) ] ?? null;
		if ( ! $entry || ! is_file( $this->save_dir() . '/' . $entry['file'] ) ) {
			return null;
		}
		return [ 'version' => $entry['version'], 'created' => $entry['created'] ];
	}

	/**
	 * @return WP_Filesystem_Base|WP_Error
	 */
	private function filesystem() {
		global $wp_filesystem;
		if ( ! WP_Filesystem() || ! $wp_filesystem ) {
			return new WP_Error( 'communitytech_no_filesystem', 'WordPress could not get direct access to the files on this server.', [ 'status' => 500 ] );
		}
		return $wp_filesystem;
	}

	/**
	 * Mirrors how wp_ajax_update_plugin() reads the result of a one-item bulk upgrade.
	 */
	private function upgrade_error( $results, string $item, WP_Ajax_Upgrader_Skin $skin ): ?string {
		if ( is_wp_error( $skin->result ) ) {
			return $skin->result->get_error_message();
		}
		if ( $skin->get_errors()->has_errors() ) {
			return $skin->get_error_messages();
		}
		if ( false === $results ) {
			global $wp_filesystem;
			if ( $wp_filesystem instanceof WP_Filesystem_Base && is_wp_error( $wp_filesystem->errors ) && $wp_filesystem->errors->has_errors() ) {
				return $wp_filesystem->errors->get_error_message();
			}
			return 'WordPress could not connect to the filesystem.';
		}
		if ( ! is_array( $results ) || ! isset( $results[ $item ] ) ) {
			return 'The update did not report a result.';
		}
		if ( is_wp_error( $results[ $item ] ) ) {
			return $results[ $item ]->get_error_message();
		}
		if ( true === $results[ $item ] ) {
			return 'WordPress reported the item as already up to date.';
		}
		return empty( $results[ $item ] ) ? 'The update failed.' : null;
	}
}
