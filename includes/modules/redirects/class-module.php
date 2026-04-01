<?php
/**
 * Redirects Module
 *
 * Performs 301 redirects based on rules stored in the `communitytech_redirects` option.
 * Provides REST API endpoints to manage redirect rules.
 *
 * Option format: { "/old-path/": "/new-path/", ... }
 *
 * Endpoints:
 *   GET    /wp-json/communitytech/v1/redirects          → list all redirects
 *   POST   /wp-json/communitytech/v1/redirects          → add/update redirects
 *   DELETE /wp-json/communitytech/v1/redirects           → remove redirects
 *
 * @package CommunityTech
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CommunityTech_Module_Redirects extends CommunityTech_Module_Base {

	private const REST_NAMESPACE = 'communitytech/v1';
	private const OPTION_KEY     = 'communitytech_redirects';

	public function get_name(): string {
		return 'Redirects';
	}

	public function get_slug(): string {
		return 'redirects';
	}

	public function is_available(): bool {
		return true;
	}

	public function init(): void {
		add_action( 'template_redirect', [ $this, 'maybe_redirect' ], 1 );
	}

	public function get_info(): array {
		return array_merge( parent::get_info(), [
			'description' => '301 redirects managed via the communitytech_redirects option.',
		] );
	}

	// -------------------------------------------------------------------------
	//  Redirect Logic
	// -------------------------------------------------------------------------

	public function maybe_redirect(): void {
		if ( is_admin() ) {
			return;
		}

		$redirects = get_option( self::OPTION_KEY, [] );

		if ( empty( $redirects ) || ! is_array( $redirects ) ) {
			return;
		}

		$request_uri = $_SERVER['REQUEST_URI'] ?? '';
		// Strip query string for matching, but preserve it for the redirect target.
		$path        = strtok( $request_uri, '?' );
		$query       = parse_url( $request_uri, PHP_URL_QUERY );

		// Normalise: ensure trailing slash for comparison.
		$path_normalised = trailingslashit( $path );

		foreach ( $redirects as $from => $to ) {
			$from_normalised = trailingslashit( $from );

			if ( $path_normalised === $from_normalised ) {
				$target = $to;
				if ( $query ) {
					$target .= ( strpos( $target, '?' ) !== false ? '&' : '?' ) . $query;
				}
				wp_redirect( $target, 301 );
				exit;
			}
		}
	}

	// -------------------------------------------------------------------------
	//  REST Route Registration
	// -------------------------------------------------------------------------

	public function register_rest_routes(): void {
		register_rest_route( self::REST_NAMESPACE, '/redirects', [
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'get_redirects' ],
				'permission_callback' => [ $this, 'check_permissions' ],
			],
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'update_redirects' ],
				'permission_callback' => [ $this, 'check_permissions' ],
				'args'                => [
					'redirects' => [
						'required'    => true,
						'type'        => 'object',
						'description' => 'Object of source_path => target_path pairs to add or update.',
					],
				],
			],
			[
				'methods'             => 'DELETE',
				'callback'            => [ $this, 'delete_redirects' ],
				'permission_callback' => [ $this, 'check_permissions' ],
				'args'                => [
					'paths' => [
						'required'    => true,
						'type'        => 'array',
						'items'       => [ 'type' => 'string' ],
						'description' => 'Array of source paths to remove.',
					],
				],
			],
		] );
	}

	// -------------------------------------------------------------------------
	//  Permission Callback
	// -------------------------------------------------------------------------

	public function check_permissions(): bool {
		return current_user_can( 'manage_options' );
	}

	// -------------------------------------------------------------------------
	//  Endpoint Callbacks
	// -------------------------------------------------------------------------

	public function get_redirects( WP_REST_Request $request ): WP_REST_Response {
		$redirects = get_option( self::OPTION_KEY, [] );
		return new WP_REST_Response( $redirects, 200 );
	}

	public function update_redirects( WP_REST_Request $request ): WP_REST_Response {
		$new       = $request->get_param( 'redirects' );
		$existing  = get_option( self::OPTION_KEY, [] );

		if ( ! is_array( $existing ) ) {
			$existing = [];
		}

		foreach ( $new as $from => $to ) {
			$existing[ sanitize_text_field( $from ) ] = sanitize_text_field( $to );
		}

		update_option( self::OPTION_KEY, $existing );

		return new WP_REST_Response( [
			'updated'   => $new,
			'all'       => $existing,
		], 200 );
	}

	public function delete_redirects( WP_REST_Request $request ): WP_REST_Response {
		$paths    = $request->get_param( 'paths' );
		$existing = get_option( self::OPTION_KEY, [] );
		$removed  = [];

		if ( ! is_array( $existing ) ) {
			$existing = [];
		}

		foreach ( $paths as $path ) {
			$path = sanitize_text_field( $path );
			if ( isset( $existing[ $path ] ) ) {
				$removed[] = $path;
				unset( $existing[ $path ] );
			}
		}

		update_option( self::OPTION_KEY, $existing );

		return new WP_REST_Response( [
			'removed' => $removed,
			'all'     => $existing,
		], 200 );
	}
}
