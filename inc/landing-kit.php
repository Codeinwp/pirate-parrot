<?php
/**
 * Stored records of WP Landing Kit: the mapped domains, what each URL path
 * of a domain shows, and the store pages those mappings depend on.
 *
 * Read from wp_posts and wp_options with core functions only. No WP
 * Landing Kit class, constant or function is touched, so it works when
 * the plugin is broken or inactive.
 *
 * A mapped domain is a `mapped-domain` post: its title is the host and
 * its content is JSON with the domain's settings and its ordered
 * mappings. The first mapping serves the domain root, the last one is
 * the fallback for every path no other mapping matches, and each one
 * between them serves one URL path.
 *
 * The licence key and a domain's tracking script are never read out.
 *
 * Parse-compatible with legacy PHP: array() syntax, no closures.
 */

// @codingStandardsIgnoreStart
class TI_Parrot_Landing_Kit {
	// @codingStandardsIgnoreEnd

	const SLUG = 'wp-landing-kit';

	const LABEL = 'WP Landing Kit';

	const POST_TYPE = 'mapped-domain';

	const MAX_DOMAINS = 30;

	const MAX_MAPPINGS = 30;

	// of encoded mappings across all domains, so that the section stays
	// under the response cap whatever the mappings hold
	const MAX_MAPPING_BYTES = 90000;

	const MAX_STORE_PAGES = 20;

	const MAX_TEXT_LENGTH = 200;

	// for values the plugin picks from a fixed list
	const MAX_NAME_LENGTH = 40;

	/**
	 * Whether WP Landing Kit has ever stored its data on this site.
	 *
	 * @return bool
	 */
	static function is_installed() {
		return false !== get_option( 'wp_landing_kit_plugin_db_version', false ) || false !== get_option( 'wplk-map-domains', false );
	}

	/**
	 * Everything /products/wp-landing-kit adds to its response.
	 *
	 * @return array{domain_count: int, domains: list<array<string, mixed>>, store_pages: array<string, list<array<string, mixed>>>}
	 */
	static function collect() {
		global $wpdb;

		$posts = get_posts(
			array(
				'post_type'        => self::POST_TYPE,
				'post_status'      => 'any',
				'numberposts'      => self::MAX_DOMAINS,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'suppress_filters' => true,
			)
		);

		// the lookup the plugin answers a request from; rebuilt on each save
		$served = get_option( 'wplk-map-domains', array() );
		if ( ! is_array( $served ) ) {
			$served = array();
		}

		$domains = array();
		$bytes   = self::MAX_MAPPING_BYTES;
		foreach ( $posts as $post ) {
			$domain    = self::domain( $post, isset( $served[ $post->ID ] ), $bytes );
			$bytes    -= strlen( wp_json_encode( $domain['mappings'] ) );
			$domains[] = $domain;
		}

		return array(
			// counted here: WordPress counts no post of a type that is not registered
			'domain_count' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ( 'trash', 'auto-draft' )", self::POST_TYPE ) ),
			'domains'      => $domains,
			'store_pages'  => self::store_pages(),
		);
	}

	/**
	 * One mapped domain. `mapping_count` is the full count, so a cut list
	 * shows as shorter than it.
	 *
	 * @param WP_Post $post   The `mapped-domain` post.
	 * @param bool    $served Whether the plugin's request lookup holds it.
	 * @param int     $bytes  How many bytes of encoded mappings the section has left.
	 *
	 * @return array<string, mixed>
	 */
	static function domain( $post, $served, $bytes ) {
		$config   = json_decode( $post->post_content, true );
		$readable = is_array( $config );
		$settings = $readable && isset( $config['settings'] ) && is_array( $config['settings'] ) ? $config['settings'] : array();
		$mappings = $readable && isset( $config['mappings'] ) && is_array( $config['mappings'] ) ? array_values( $config['mappings'] ) : array();
		$checked  = get_post_meta( $post->ID, 'wplk_status', true );

		$domain = array(
			'id'                => (int) $post->ID,
			'host'              => self::text( $post->post_title ),
			// only a published domain is active
			'status'            => substr( self::text( $post->post_status ), 0, self::MAX_NAME_LENGTH ),
			'served'            => $served,
			// when false the plugin runs the domain on defaults it never stored
			'mappings_readable' => $readable,
			'enforced_protocol' => self::name( $settings, 'enforced_protocol' ),
			// these keep the main site's address in links on the mapped domain
			'links_kept'        => self::switched_on( $settings, 'skip_links_replacement' ),
			'menu_links_kept'   => self::switched_on( $settings, 'skip_menu_links_replacement' ),
			'tracking_script'   => '' === trim( (string) get_post_meta( $post->ID, '_wplk_gtm_script', true ) ) ? 'not_set' : 'set',
			'connection_check'  => null,
			'mapping_count'     => count( $mappings ),
			'mappings'          => array(),
		);

		if ( is_array( $checked ) && isset( $checked['date'] ) ) {
			$domain['connection_check'] = array(
				'connected' => ! empty( $checked['connected'] ),
				'checked'   => gmdate( 'Y-m-d H:i:s', (int) $checked['date'] ),
			);
		}

		$last = count( $mappings ) - 1;
		foreach ( $mappings as $position => $mapping ) {
			// past the count limit only the fallback is listed: it decides every unmatched path
			if ( ! is_array( $mapping ) || ( $position >= self::MAX_MAPPINGS - 1 && $position !== $last ) ) {
				continue;
			}
			$role = 'path';
			if ( 0 === $position ) {
				$role = 'root';
			} elseif ( $last === $position ) {
				$role = 'fallback';
			}
			$record = self::mapping( $mapping, $role );
			$bytes -= strlen( wp_json_encode( $record ) );
			if ( $bytes < 0 ) {
				break;
			}
			$domain['mappings'][] = $record;
		}

		return $domain;
	}

	/**
	 * One mapping of a domain.
	 *
	 * @param array<string, mixed> $mapping Stored mapping.
	 * @param string               $role    root, path or fallback.
	 *
	 * @return array<string, mixed>
	 */
	static function mapping( $mapping, $role ) {
		$action = self::name( $mapping, 'action' );
		$type   = self::name( $mapping, 'resource_type' );

		$record = array(
			'role'     => $role,
			'url_path' => self::field( $mapping, 'url_path' ),
			'is_regex' => self::switched_on( $mapping, 'is_regex' ),
			'action'   => $action,
		);

		if ( '' !== self::name( $mapping, 'language' ) ) {
			$record['language'] = self::name( $mapping, 'language' );
		}

		if ( 'redirect' === $action ) {
			// the address without its query string, which can carry anything
			$address                   = explode( '?', self::field( $mapping, 'redirect_url' ), 2 );
			$record['redirect_url']    = $address[0];
			$record['redirect_status'] = self::name( $mapping, 'redirect_status' );

			return $record;
		}

		$record['resource_type'] = $type;
		$record['target']        = self::target( $mapping, $type );

		// a checkbox each: stored only when ticked
		$record['options_on'] = array();
		foreach ( array( 'do_pagination', 'map_sub_pages', 'auto_map_all_posts', 'map_woo_pages', 'map_edd_pages', 'map_dokan_pages' ) as $option ) {
			if ( self::switched_on( $mapping, $option ) ) {
				$record['options_on'][] = $option;
			}
		}

		return $record;
	}

	/**
	 * What a mapping shows.
	 *
	 * @param array<string, mixed> $mapping Stored mapping.
	 * @param string               $type    Its resource type.
	 *
	 * @return array<string, mixed>|null Null when the type names no target.
	 */
	static function target( $mapping, $type ) {
		if ( 'post-type-archive' === $type ) {
			return array( 'post_type' => self::name( $mapping, 'post_type' ) );
		}

		if ( 'taxonomy-term-archive' === $type ) {
			$term = get_term( (int) self::field( $mapping, 'term_id' ), self::name( $mapping, 'taxonomy' ) );

			return array(
				'taxonomy' => self::name( $mapping, 'taxonomy' ),
				'term_id'  => (int) self::field( $mapping, 'term_id' ),
				'slug'     => $term instanceof WP_Term ? $term->slug : null,
			);
		}

		if ( 'dokan-store' === $type ) {
			return array( 'vendor_id' => (int) self::field( $mapping, 'vendor' ) );
		}

		if ( 0 !== strpos( $type, 'single-' ) ) {
			return null;
		}

		return self::page( (int) self::field( $mapping, 'single-page' === $type ? 'page_id' : 'p' ) );
	}

	/**
	 * The facts of a page or post that decide what its address shows.
	 *
	 * @param int $id Post id.
	 *
	 * @return array{id: int, post_type: string|null, slug: string|null, status: string}
	 */
	static function page( $id ) {
		$post = $id > 0 ? get_post( $id ) : null;

		return array(
			'id'        => $id,
			'post_type' => $post ? $post->post_type : null,
			'slug'      => $post ? self::text( $post->post_name ) : null,
			// `none` is the plugin's "shows nothing" choice, `missing` a deleted post
			'status'    => $post ? $post->post_status : ( $id > 0 ? 'missing' : 'none' ),
		);
	}

	/**
	 * The pages the store plugins use for cart, checkout and account. A
	 * mapping reaches them only through its `map_edd_pages` or
	 * `map_woo_pages` option, or a mapping of their own.
	 *
	 * @return array<string, list<array<string, mixed>>> Store => its pages; a store with no stored page is left out.
	 */
	static function store_pages() {
		$stores = array();

		$edd = get_option( 'edd_settings', array() );
		if ( is_array( $edd ) ) {
			foreach ( $edd as $setting => $page_id ) {
				// WP Landing Kit takes every setting with `page` in its name
				if ( false === strpos( (string) $setting, 'page' ) || ! is_numeric( $page_id ) || (int) $page_id <= 0 ) {
					continue;
				}
				$stores['edd'][] = array( 'setting' => substr( self::text( $setting ), 0, self::MAX_NAME_LENGTH ) ) + self::page( (int) $page_id );
			}
		}

		foreach ( array( 'shop', 'cart', 'checkout', 'myaccount' ) as $name ) {
			$page_id = (int) get_option( 'woocommerce_' . $name . '_page_id', 0 );
			if ( $page_id > 0 ) {
				$stores['woocommerce'][] = array( 'setting' => $name ) + self::page( $page_id );
			}
		}

		foreach ( $stores as $store => $pages ) {
			$stores[ $store ] = array_slice( $pages, 0, self::MAX_STORE_PAGES );
		}

		return $stores;
	}

	/**
	 * A stored scalar as short plain text.
	 *
	 * @param array<string, mixed> $record Stored record.
	 * @param string               $name   Field name.
	 *
	 * @return string Empty when the field is absent or not a scalar.
	 */
	static function field( $record, $name ) {
		return isset( $record[ $name ] ) && is_scalar( $record[ $name ] ) ? self::text( $record[ $name ] ) : '';
	}

	/**
	 * A stored value the plugin picks from a fixed list (an action, a
	 * resource type, a post type), cut shorter than free text.
	 *
	 * @param array<string, mixed> $record Stored record.
	 * @param string               $name   Field name.
	 *
	 * @return string
	 */
	static function name( $record, $name ) {
		return substr( self::field( $record, $name ), 0, self::MAX_NAME_LENGTH );
	}

	/**
	 * Whether a checkbox field is ticked. The plugin stores a ticked box
	 * as `yes`, `on`, `1` or true, and leaves an empty one out.
	 *
	 * @param array<string, mixed> $record Stored record.
	 * @param string               $name   Field name.
	 *
	 * @return bool
	 */
	static function switched_on( $record, $name ) {
		return ! empty( $record[ $name ] ) && ! in_array( $record[ $name ], array( 'no', 'off', 'false' ), true );
	}

	/**
	 * @param mixed $value Scalar.
	 *
	 * @return string
	 */
	static function text( $value ) {
		return substr( sanitize_text_field( (string) $value ), 0, self::MAX_TEXT_LENGTH );
	}
}
