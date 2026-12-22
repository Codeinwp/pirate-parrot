<?php
/**
 * Read-only REST API consumed by the ThemeIsle support agent.
 *
 * Every route requires the agent token minted alongside the parrot
 * account and shares its 5-day lifetime. Responses are sectioned so the
 * agent fetches only what it needs: /manifest for discovery, /site for
 * environment data, /products/{slug} for product settings, stored product
 * records and provider-registered details, and /logs for the parrot log
 * buffer.
 *
 * This file must stay parse-compatible with legacy PHP (array() syntax,
 * no closures, no type hints) — it loads on unknown customer stacks and
 * has to fail safe rather than fatal.
 */

// @codingStandardsIgnoreStart
class TI_Parrot_Agent_API {
	// @codingStandardsIgnoreEnd

	const REST_NAMESPACE = 'pirate-parrot/v1';

	const SCHEMA_VERSION = '1.1';

	const BEARER_PATTERN = '/^Bearer\s+(\S+)$/i';

	// hard cap for a single section payload, in bytes
	const MAX_SECTION_BYTES = 262144;

	const RATE_LIMIT = 60;

	const RATE_WINDOW = 3600;

	// more matching options than any real fleet of products would create
	const MAX_CRASH_PRODUCTS = 20;

	private $parrot;

	function __construct( $parrot ) {
		$this->parrot = $parrot;
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'rest_pre_dispatch', array( $this, 'count_request' ), 10, 3 );
	}

	function register_routes() {
		if ( ! function_exists( 'register_rest_route' ) ) {
			// WordPress < 4.7 — the agent endpoints are simply unavailable.
			return;
		}

		$routes = array(
			'/manifest'                            => 'get_manifest',
			'/site'                                => 'get_site',
			'/products'                            => 'get_products_index',
			'/products/(?P<slug>[a-z0-9_-]+)'      => 'get_product',
			'/logs'                                => 'get_logs',
			'/crashes'                             => 'get_crashes',
			'/integrity'                           => 'get_integrity_index',
			'/integrity/(?P<slug>[a-z0-9_.-]+)'      => 'get_integrity_product',
			'/integrity/(?P<slug>[a-z0-9_.-]+)/file' => 'get_integrity_file',
			'/child-theme'                         => 'get_child_theme',
			'/child-theme/file'                    => 'get_child_theme_file',
		);
		foreach ( $routes as $route => $callback ) {
			register_rest_route(
				self::REST_NAMESPACE,
				$route,
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, $callback ),
					'permission_callback' => array( $this, 'check_auth' ),
				)
			);
		}
	}

	function check_auth( $request ) {
		if ( $this->is_rate_limited() ) {
			return new WP_Error( 'pp_rate_limited', __( 'Too many requests.', 'pirate-parrot' ), array( 'status' => 429 ) );
		}

		$token  = $this->get_request_token( $request );
		$stored = $this->parrot->get_agent_token_hash();
		if ( '' === $token || '' === $stored || ! $this->parrot->is_grant_active() || ! hash_equals( $stored, hash( 'sha256', $token ) ) ) {
			return new WP_Error( 'pp_invalid_token', __( 'Missing, invalid or expired agent token.', 'pirate-parrot' ), array( 'status' => 401 ) );
		}

		return true;
	}

	function get_request_token( $request ) {
		$header = $request->get_header( 'authorization' );
		if ( $header && preg_match( self::BEARER_PATTERN, trim( $header ), $matches ) ) {
			return $matches[1];
		}
		// fallback for servers that strip the Authorization header
		$header = $request->get_header( 'x-parrot-token' );

		return $header ? trim( $header ) : '';
	}

	/**
	 * Rate accounting happens here, on `rest_pre_dispatch`, because WordPress
	 * invokes a route's permission callback twice per request (once in
	 * dispatch(), again in rest_send_allow_header()) — counting there
	 * silently halved the advertised limit.
	 */
	function count_request( $result, $server, $request ) {
		if ( ! is_object( $request ) || ! method_exists( $request, 'get_route' ) ) {
			return $result;
		}
		if ( 0 !== strpos( $request->get_route(), '/' . self::REST_NAMESPACE . '/' ) ) {
			return $result;
		}
		$count = (int) get_transient( 'ti_parrot_agent_rate' );
		set_transient( 'ti_parrot_agent_rate', $count + 1, self::RATE_WINDOW );

		return $result;
	}

	function is_rate_limited() {
		return (int) get_transient( 'ti_parrot_agent_rate' ) > self::RATE_LIMIT;
	}

	function get_manifest( $request ) {
		$sections = array(
			array(
				'slug'  => 'site',
				'label' => __( 'Site information', 'pirate-parrot' ),
				'route' => '/site',
			),
			array(
				'slug'    => 'logs',
				'label'   => __( 'Plugin logs', 'pirate-parrot' ),
				'route'   => '/logs',
				'plugins' => $this->parrot->get_registered_log_plugins(),
			),
			array(
				'slug'  => 'crashes',
				'label' => __( 'Product crash reports', 'pirate-parrot' ),
				'route' => '/crashes',
			),
			array(
				'slug'     => 'integrity',
				'label'    => __( 'Product integrity', 'pirate-parrot' ),
				'route'    => '/integrity',
				'products' => wp_list_pluck( TI_Parrot_Integrity::detect(), 'slug' ),
			),
		);
		$child = TI_Parrot_Child_Theme::detect();
		if ( null !== $child ) {
			$sections[] = array(
				'slug'   => 'child-theme',
				'label'  => __( 'Active child theme', 'pirate-parrot' ),
				'route'  => '/child-theme',
				'theme'  => $child['slug'],
				'parent' => $child['parent_slug'],
			);
		}
		foreach ( $this->get_product_sections() as $slug => $label ) {
			$sections[] = array(
				'slug'  => $slug,
				'label' => $label,
				'route' => '/products/' . $slug,
			);
		}

		return $this->respond(
			array(
				'schema_version' => self::SCHEMA_VERSION,
				'plugin_version' => $this->parrot->get_version(),
				'expires'        => gmdate( 'c', $this->parrot->get_expiration_timestamp() ),
				'scopes'         => $this->parrot->get_agent_scopes(),
				'sections'       => $sections,
			)
		);
	}

	function get_site( $request ) {
		global $wpdb;
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$active_plugins = array();
		foreach ( get_plugins() as $file => $data ) {
			if ( ! is_plugin_active( $file ) ) {
				continue;
			}
			$active_plugins[] = array(
				'file'    => $file,
				'name'    => $data['Name'],
				'version' => $data['Version'],
			);
		}
		$theme  = wp_get_theme();
		$parent = $theme->parent();

		return $this->respond(
			array(
				'wp_version'          => get_bloginfo( 'version' ),
				'php_version'         => phpversion(),
				'db_version'          => $wpdb->db_version(),
				'locale'              => get_locale(),
				'home_url'            => home_url(),
				'is_multisite'        => is_multisite(),
				'is_ssl'              => is_ssl(),
				'timezone'            => get_option( 'timezone_string' ),
				'gmt_offset'          => get_option( 'gmt_offset' ),
				'permalink_structure' => get_option( 'permalink_structure' ),
				'memory_limit'        => (string) ini_get( 'memory_limit' ),
				'wp_memory_limit'     => defined( 'WP_MEMORY_LIMIT' ) ? WP_MEMORY_LIMIT : '',
				'wp_debug'            => defined( 'WP_DEBUG' ) && WP_DEBUG,
				'wp_debug_log'        => defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG,
				'active_theme'        => array(
					'name'    => $theme->get( 'Name' ),
					'version' => $theme->get( 'Version' ),
					'parent'  => $parent ? $parent->get( 'Name' ) : '',
				),
				'active_plugins'      => $active_plugins,
				'server'              => $this->get_server_facts(),
				'scheduler'           => TI_Parrot_Scheduler::facts(),
			)
		);
	}

	/**
	 * How this request reached PHP. The support agent sends its token both
	 * as a Bearer header and as X-Parrot-Token, and no Basic login, so on
	 * its request these facts show what this server does to the request of
	 * an external API client. They are facts about this one request: a
	 * caller that sends other headers gets other values.
	 *
	 * @return array{software: string, php_sapi: string, openssl: string, bearer_header_via: string, basic_login_present: bool, proxy_headers: list<string>}
	 */
	function get_server_facts() {
		// which server variable carries a Bearer value; 'none' on a request
		// that sent one means the server dropped it before PHP
		$bearer_via = 'none';
		foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ) as $name ) {
			if ( isset( $_SERVER[ $name ] ) && preg_match( self::BEARER_PATTERN, trim( (string) $_SERVER[ $name ] ) ) ) {
				$bearer_via = $name;
				break;
			}
		}

		// names only: the values are visitor and edge addresses
		$proxy_headers = array();
		foreach ( array( 'HTTP_CF_RAY', 'HTTP_CF_CONNECTING_IP', 'HTTP_CDN_LOOP', 'HTTP_TRUE_CLIENT_IP', 'HTTP_FASTLY_CLIENT_IP', 'HTTP_X_SUCURI_CLIENTIP', 'HTTP_X_AMZ_CF_ID', 'HTTP_X_VARNISH', 'HTTP_VIA', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_FORWARDED_PROTO' ) as $name ) {
			if ( isset( $_SERVER[ $name ] ) ) {
				$proxy_headers[] = $name;
			}
		}

		return array(
			'software'             => isset( $_SERVER['SERVER_SOFTWARE'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ), 0, 100 ) : '',
			'php_sapi'             => php_sapi_name(),
			'openssl'              => defined( 'OPENSSL_VERSION_TEXT' ) ? OPENSSL_VERSION_TEXT : '',
			'bearer_header_via'    => $bearer_via,
			// PHP holds a Basic username or password for this request: on a
			// request that sent none, the server attached it
			'basic_login_present'  => isset( $_SERVER['PHP_AUTH_USER'] ) || isset( $_SERVER['PHP_AUTH_PW'] ),
			'proxy_headers'        => $proxy_headers,
		);
	}

	/**
	 * Product providers registered via the `pirate_parrot_register_diagnostics`
	 * filter: `slug => array( 'label' => ..., 'callback' => callable )`.
	 * Callbacks only run when their own /products/{slug} route is hit.
	 */
	function get_providers() {
		$providers = apply_filters( 'pirate_parrot_register_diagnostics', array() );
		$valid     = array();
		if ( ! is_array( $providers ) ) {
			return $valid;
		}
		foreach ( $providers as $slug => $provider ) {
			$slug = sanitize_key( $slug );
			if ( '' === $slug || ! is_array( $provider ) || empty( $provider['callback'] ) ) {
				continue;
			}
			$valid[ $slug ] = array(
				'label'    => isset( $provider['label'] ) ? (string) $provider['label'] : $slug,
				'callback' => $provider['callback'],
			);
		}

		return $valid;
	}

	/**
	 * Every product section available on this site: the slugs whose
	 * settings or stored records the plugin can read itself, plus
	 * filter-registered providers. All answer under /products/{slug}.
	 *
	 * @return array Slug => label.
	 */
	function get_product_sections() {
		$sections = TI_Parrot_Product_Settings::available();
		if ( TI_Parrot_Easy_MCP::is_installed() ) {
			$sections[ TI_Parrot_Easy_MCP::SLUG ] = TI_Parrot_Easy_MCP::LABEL;
		}
		if ( TI_Parrot_Revive_Social::is_installed() ) {
			$sections[ TI_Parrot_Revive_Social::SLUG ] = TI_Parrot_Revive_Social::LABEL;
		}
		if ( null !== TI_Parrot_Site_Editor::slug() ) {
			$sections[ TI_Parrot_Site_Editor::slug() ] = TI_Parrot_Site_Editor::label();
		}
		if ( TI_Parrot_Landing_Kit::is_installed() ) {
			$sections[ TI_Parrot_Landing_Kit::SLUG ] = TI_Parrot_Landing_Kit::LABEL;
		}
		if ( TI_Parrot_Hyve::is_installed() ) {
			$sections[ TI_Parrot_Hyve::SLUG ] = TI_Parrot_Hyve::LABEL;
		}
		foreach ( $this->get_providers() as $slug => $provider ) {
			$sections[ $slug ] = $provider['label'];
		}
		ksort( $sections );

		return $sections;
	}

	function get_products_index( $request ) {
		$index = array();
		foreach ( $this->get_product_sections() as $slug => $label ) {
			$index[] = array(
				'slug'  => $slug,
				'label' => $label,
				'route' => '/products/' . $slug,
			);
		}

		return $this->respond( array( 'products' => $index ) );
	}

	function get_product( $request ) {
		$slug      = sanitize_key( $request['slug'] );
		$providers = $this->get_providers();
		$settings  = TI_Parrot_Product_Settings::collect( $slug );
		$easy_mcp  = TI_Parrot_Easy_MCP::SLUG === $slug && TI_Parrot_Easy_MCP::is_installed();
		$revive    = TI_Parrot_Revive_Social::SLUG === $slug && TI_Parrot_Revive_Social::is_installed();
		$editor    = TI_Parrot_Site_Editor::slug() === $slug;
		$domains   = TI_Parrot_Landing_Kit::SLUG === $slug && TI_Parrot_Landing_Kit::is_installed();
		$hyve      = TI_Parrot_Hyve::SLUG === $slug && TI_Parrot_Hyve::is_installed();

		if ( null === $settings && ! isset( $providers[ $slug ] ) && ! $easy_mcp && ! $revive && ! $editor && ! $domains && ! $hyve ) {
			return new WP_Error( 'pp_unknown_section', __( 'No diagnostics available under this slug.', 'pirate-parrot' ), array( 'status' => 404 ) );
		}

		$response = array( 'slug' => $slug );

		if ( null !== $settings ) {
			// read from wp_options with core functions only; allowlisted
			// per product, credentials and blobs excluded at the source
			$response['settings'] = $settings;
		}

		if ( $easy_mcp ) {
			// its settings and its stored records (last diagnostics run,
			// connections, activity log), read without any product code
			$response += TI_Parrot_Easy_MCP::collect();
		}

		if ( $revive ) {
			// its stored records (sharing state, accounts, queue, log);
			// accounts are named by network and number in the settings too
			if ( isset( $response['settings'] ) ) {
				$response['settings'] = TI_Parrot_Revive_Social::name_accounts( $response['settings'], TI_Parrot_Revive_Social::aliases() );
			}
			$response['records'] = TI_Parrot_Revive_Social::collect();
		}

		if ( $editor ) {
			// the active block theme: what was saved in the Site Editor
			$response['records'] = array( 'site_editor' => TI_Parrot_Site_Editor::collect() );
		}

		if ( $domains ) {
			// the mapped domains, what each path shows, the store pages
			$response['records'] = TI_Parrot_Landing_Kit::collect();
		}

		if ( $hyve ) {
			// the answering service, the knowledge base counts, chat use
			$response['records'] = TI_Parrot_Hyve::collect();
		}

		if ( isset( $providers[ $slug ] ) ) {
			if ( ! is_callable( $providers[ $slug ]['callback'] ) ) {
				return new WP_Error( 'pp_provider_error', __( 'The diagnostics provider for this product is broken.', 'pirate-parrot' ), array( 'status' => 500 ) );
			}
			try {
				$data = call_user_func( $providers[ $slug ]['callback'] );
			} catch ( Exception $e ) {
				$data = new WP_Error( 'pp_provider_exception', $e->getMessage() );
			}
			if ( is_wp_error( $data ) ) {
				return new WP_Error( 'pp_provider_error', __( 'The diagnostics provider for this product failed.', 'pirate-parrot' ), array( 'status' => 500 ) );
			}
			$response['data'] = $data;
		}

		return $this->respond( $response );
	}

	function get_logs( $request ) {
		$registered = $this->parrot->get_registered_log_plugins();
		$plugin     = $request->get_param( 'plugin' );
		$plugin     = is_string( $plugin ) ? trim( $plugin ) : '';
		if ( '' === $plugin && ! empty( $registered ) ) {
			$plugin = $registered[0];
		}
		if ( '' === $plugin || ! in_array( $plugin, $registered, true ) ) {
			return new WP_Error( 'pp_unknown_plugin', __( 'Unknown log source.', 'pirate-parrot' ), array( 'status' => 404 ) );
		}
		$per_page = (int) $request->get_param( 'per_page' );
		if ( $per_page < 1 ) {
			$per_page = 50;
		}
		if ( $per_page > 100 ) {
			$per_page = 100;
		}
		$page = (int) $request->get_param( 'page' );
		if ( $page < 1 ) {
			$page = 1;
		}
		// newest first
		$logs  = array_reverse( $this->parrot->get_plugin_logs( $plugin ) );
		$total = count( $logs );

		return $this->respond(
			array(
				'plugin'   => $plugin,
				'total'    => $total,
				'page'     => $page,
				'per_page' => $per_page,
				'entries'  => array_slice( $logs, ( $page - 1 ) * $per_page, $per_page ),
			)
		);
	}

	/**
	 * Crash summaries captured by the ThemeIsle SDK crash reporter, which
	 * stores per-product `{product_key}_crash_data` options (reports already
	 * redacted and size-capped client-side by the SDK). Reads the options
	 * directly — no SDK classes involved — so sites without the SDK, without
	 * crash-capable product versions, or without any recorded crash all get
	 * an empty product list, never an error.
	 */
	function get_crashes( $request ) {
		global $wpdb;

		$suffix   = '_crash_data';
		$products = array();
		$names    = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name LIMIT %d",
				'%' . $wpdb->esc_like( $suffix ),
				self::MAX_CRASH_PRODUCTS
			)
		);

		foreach ( (array) $names as $name ) {
			$data = get_option( $name, array() );
			if ( ! is_array( $data ) ) {
				continue;
			}
			// "product", not "product_key" — the redaction backstop blanks
			// any key name matching /key/
			$products[] = array(
				'product' => substr( $name, 0, 0 - strlen( $suffix ) ),
				'reports' => isset( $data['reports'] ) && is_array( $data['reports'] ) ? array_values( $data['reports'] ) : array(),
				'meta'    => isset( $data['meta'] ) && is_array( $data['meta'] ) ? $data['meta'] : array(),
			);
		}

		return $this->respond(
			array(
				'products'      => $products,
				// fatal errors of the company's products in the PHP error log
				'php_error_log' => TI_Parrot_Php_Error_Log::collect(),
			)
		);
	}

	function get_integrity_index( $request ) {
		return $this->respond( TI_Parrot_Integrity::index() );
	}

	function get_integrity_product( $request ) {
		$product = TI_Parrot_Integrity::find( $request['slug'], (string) $request->get_param( 'type' ) );
		if ( null === $product ) {
			return new WP_Error( 'pp_unknown_product', __( 'No ThemeIsle product with this slug is installed.', 'pirate-parrot' ), array( 'status' => 404 ) );
		}

		return $this->respond( TI_Parrot_Integrity::check( $product ) );
	}

	function get_integrity_file( $request ) {
		$product = TI_Parrot_Integrity::find( $request['slug'], (string) $request->get_param( 'type' ) );
		if ( null === $product ) {
			return new WP_Error( 'pp_unknown_product', __( 'No ThemeIsle product with this slug is installed.', 'pirate-parrot' ), array( 'status' => 404 ) );
		}
		$result = TI_Parrot_Integrity::read_chunk(
			$product,
			$request->get_param( 'path' ),
			(int) $request->get_param( 'offset' ),
			(int) $request->get_param( 'length' )
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return $this->respond( $result );
	}

	function get_child_theme( $request ) {
		$info = TI_Parrot_Child_Theme::detect();
		if ( null === $info ) {
			return new WP_Error( 'pp_no_child_theme', __( 'The active theme is not a child of a ThemeIsle theme.', 'pirate-parrot' ), array( 'status' => 404 ) );
		}

		return $this->respond( TI_Parrot_Child_Theme::report( $info ) );
	}

	function get_child_theme_file( $request ) {
		$info = TI_Parrot_Child_Theme::detect();
		if ( null === $info ) {
			return new WP_Error( 'pp_no_child_theme', __( 'The active theme is not a child of a ThemeIsle theme.', 'pirate-parrot' ), array( 'status' => 404 ) );
		}
		$result = TI_Parrot_Child_Theme::read_chunk(
			$info,
			$request->get_param( 'path' ),
			(int) $request->get_param( 'offset' ),
			(int) $request->get_param( 'length' )
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return $this->respond( $result );
	}

	function respond( $data ) {
		$data    = $this->redact( $data );
		$encoded = wp_json_encode( $data );
		if ( false !== $encoded && strlen( $encoded ) > self::MAX_SECTION_BYTES ) {
			return new WP_Error( 'pp_section_too_large', __( 'Section payload exceeds the size cap.', 'pirate-parrot' ), array( 'status' => 500 ) );
		}
		$response = rest_ensure_response( $data );
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * Backstop only — providers must not include secrets in the first place.
	 * Redacts by key name so a leaked license key or password never leaves
	 * the site even if a provider misbehaves.
	 */
	function redact( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}
		$redacted = array();
		foreach ( $data as $key => $value ) {
			if ( is_string( $key ) && preg_match( '/(key|secret|password|credential|token|auth(?!or))/i', $key ) ) {
				$redacted[ $key ] = '[redacted]';
			} else {
				$redacted[ $key ] = $this->redact( $value );
			}
		}

		return $redacted;
	}
}
