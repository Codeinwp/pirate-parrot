<?php
/**
 * Customizer settings of a Themeisle theme.
 *
 * WordPress keeps one set of customizer settings per theme folder
 * (`theme_mods_{stylesheet}`). A product is therefore not one set: Hestia
 * Pro and a child theme each have their own, and a site that switches
 * between them shows the settings of whichever folder is active. This
 * reads the set of the active folder when the product is the active
 * theme, and lists every stored set so a switch between them is visible.
 *
 * Read with core functions only. Values are returned for a theme whose
 * settings were audited, and only for a setting whose name is on that
 * theme's list and whose value is a switch, a number, a colour or a short
 * identifier. Text the site owner wrote is reported by its length.
 *
 * Parse-compatible with legacy PHP: array() syntax, no closures.
 */

// @codingStandardsIgnoreStart
class TI_Parrot_Theme_Settings {
	// @codingStandardsIgnoreEnd

	const MAX_SETS = 20;

	const MAX_VALUES = 300;

	const MAX_LOCATIONS = 20;

	const MAX_LIST_ENTRIES = 50;

	/**
	 * Theme folders of each product, the free theme first.
	 *
	 * @return array<string, list<string>> Product slug => theme folders.
	 */
	static function families() {
		return array(
			'neve'   => array( 'neve' ),
			'hestia' => array( 'hestia', 'hestia-pro' ),
		);
	}

	/**
	 * @param string $product Product slug.
	 *
	 * @return array{stylesheet: string, active: bool, child_theme: bool, stored_sets: list<array{stylesheet: string, settings: int, active: bool}>, names: list<string>, values?: array<string, mixed>, text_settings?: array<string, array{length: int, items?: int}>, menu_locations?: list<array{location: string, registered: bool, assigned: bool, menu_exists: bool, items: int}>}|null
	 *               Null when the product is not a theme or has no stored set.
	 */
	static function collect( $product ) {
		$families = self::families();
		if ( ! isset( $families[ $product ] ) ) {
			return null;
		}
		$family     = $families[ $product ];
		$stylesheet = (string) get_stylesheet();
		$active     = in_array( (string) get_template(), $family, true );
		$reported   = $active ? $stylesheet : self::first_stored( $family );
		if ( null === $reported ) {
			return null;
		}
		$mods = self::mods( $reported );

		$result = array(
			'stylesheet'  => $reported,
			'active'      => $active,
			'child_theme' => $active && ! in_array( $stylesheet, $family, true ),
			'stored_sets' => self::stored_sets( $active ? $stylesheet : '' ),
			'names'       => self::names( $mods ),
		);

		if ( 'hestia' === $product ) {
			$result += self::hestia_values( $mods );
		}
		if ( $active ) {
			$result['menu_locations'] = self::menu_locations( $mods );
		}

		return $result;
	}

	/**
	 * @param string $stylesheet Theme folder.
	 *
	 * @return array<string, mixed>
	 */
	static function mods( $stylesheet ) {
		$mods = get_option( 'theme_mods_' . $stylesheet, array() );

		return is_array( $mods ) ? $mods : array();
	}

	/**
	 * @param list<string> $family Theme folders of one product.
	 *
	 * @return string|null The first folder that has a stored set.
	 */
	static function first_stored( $family ) {
		foreach ( $family as $stylesheet ) {
			$mods = self::mods( $stylesheet );
			if ( ! empty( $mods ) ) {
				return $stylesheet;
			}
		}

		return null;
	}

	/**
	 * Every customizer set stored on the site, whatever theme it belongs
	 * to: a design that "disappeared" is often still stored under the
	 * folder of the theme that was active before.
	 *
	 * @param string $active Active theme folder, empty when the product is not active.
	 *
	 * @return list<array{stylesheet: string, settings: int, active: bool}>
	 */
	static function stored_sets( $active ) {
		global $wpdb;

		$prefix = 'theme_mods_';
		$names  = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name LIMIT %d",
				$wpdb->esc_like( $prefix ) . '%',
				self::MAX_SETS
			)
		);
		$sets   = array();
		foreach ( (array) $names as $name ) {
			$stylesheet = substr( $name, strlen( $prefix ) );
			$sets[]     = array(
				'stylesheet' => $stylesheet,
				'settings'   => count( self::names( self::mods( $stylesheet ) ) ),
				'active'     => '' !== $active && $stylesheet === $active,
			);
		}

		return $sets;
	}

	/**
	 * @param array<string, mixed> $mods Stored set.
	 *
	 * @return list<string> Setting names, without the numeric keys core adds.
	 */
	static function names( $mods ) {
		$names = array();
		foreach ( array_keys( $mods ) as $name ) {
			if ( is_string( $name ) && 0 !== strpos( $name, '0' ) ) {
				$names[] = $name;
			}
		}
		sort( $names );

		return $names;
	}

	/**
	 * Hestia settings that hold contact details, people, shortcodes or
	 * markup. Their names are listed; nothing else about them is.
	 *
	 * @return list<string>
	 */
	static function hestia_withheld() {
		return array(
			'hestia_contact_form_shortcode', 'hestia_contact_content_new', 'hestia_page_editor',
			'hestia_team_content', 'hestia_testimonials_content', 'hestia_shop_shortcode',
			'hestia_cart_custom_icon', 'hestia_mobile_menu_icon', 'hestia_authors_on_blog',
		);
	}

	/**
	 * Hestia settings whose value is a switch, a number, a colour or a
	 * choice from a fixed list: exact names first, then name patterns.
	 *
	 * @return array{names: list<string>, patterns: list<string>}
	 */
	static function hestia_plain() {
		return array(
			'names'    => array(
				'disable_frontpage_sections', 'sections_order', 'accent_color', 'secondary_color',
				'body_color', 'header_overlay_color', 'header_text_color', 'background_color',
				'hestia_navbar_sticky', 'hestia_navbar_transparent', 'hestia_search_in_menu',
				'hestia_full_screen_menu', 'hestia_general_layout', 'hestia_header_image_sitewide',
				'hestia_slider_disable_autoplay', 'hestia_distraction_free_checkout',
				'hestia_hide_related_products', 'hestia_shop_hide_categories', 'hestia_logo_display',
				'hestia_nr_footer_widgets', 'hestia_disable_categories', 'hestia_cart_icon',
				'hestia_scroll_to_top_icon', 'hestia_font_subsets', 'hestia_product_page_elements',
				'hestia_alternative_blog_layout', 'hestia_grid_layout',
			),
			'patterns' => array(
				'/^hestia_[a-z0-9_]+_hide$/',
				'/^hestia_(enable|disable|show)_[a-z0-9_]+$/',
				'/^(hestia|navbar)_[a-z0-9_]+_color(_hover)?$/',
				'/^hestia_[a-z0-9_]+_(fs|items|width|number|length|radius|size|offset|dimensions)$/',
				'/^hestia_[a-z0-9_]+_(layout|alignment|type|style|side|effect|order)$/',
			),
		);
	}

	/**
	 * @param array<string, mixed> $mods Stored set.
	 *
	 * @return array{values: array<string, mixed>, text_settings: array<string, array{length: int, items?: int}>}
	 */
	static function hestia_values( $mods ) {
		$plain    = self::hestia_plain();
		$withheld = self::hestia_withheld();
		$values   = array();
		$text     = array();
		foreach ( self::names( $mods ) as $name ) {
			// has its own, structured report
			if ( 'nav_menu_locations' === $name || in_array( $name, $withheld, true ) ) {
				continue;
			}
			$value = $mods[ $name ];
			if ( self::is_listed( $name, $plain ) && count( $values ) < self::MAX_VALUES ) {
				$shown = self::plain_value( $value, 0 );
				if ( null !== $shown ) {
					$values[ $name ] = $shown;
					continue;
				}
			}
			if ( count( $text ) < self::MAX_VALUES ) {
				$text[ $name ] = self::describe( $value );
			}
		}

		return array(
			'values'        => $values,
			'text_settings' => $text,
		);
	}

	/**
	 * @param string                                             $name Setting name.
	 * @param array{names: list<string>, patterns: list<string>} $list Exact names and name patterns.
	 *
	 * @return bool
	 */
	static function is_listed( $name, $list ) {
		if ( in_array( $name, $list['names'], true ) ) {
			return true;
		}
		foreach ( $list['patterns'] as $pattern ) {
			if ( preg_match( $pattern, $name ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The value when it is a switch, a number, a colour, a short
	 * identifier or a small list of those; null for anything else, so a
	 * listed name that holds text never shows it.
	 *
	 * @param mixed $value Stored value.
	 * @param int   $depth Nesting depth.
	 *
	 * @return mixed|null
	 */
	static function plain_value( $value, $depth ) {
		if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) ) {
			if ( '' === $value || preg_match( '/^(#[0-9a-f]{3,8}|rgba?\([0-9., %]{1,40}\)|[a-z0-9_.-]{1,40})$/i', $value ) ) {
				return $value;
			}
			// font sizes, section order and similar are stored as JSON
			$decoded = in_array( substr( $value, 0, 1 ), array( '{', '[' ), true ) ? json_decode( $value, true ) : null;

			return is_array( $decoded ) ? self::plain_value( $decoded, $depth + 1 ) : null;
		}
		if ( ! is_array( $value ) || $depth > 2 || count( $value ) > self::MAX_LIST_ENTRIES ) {
			return null;
		}
		$list = array();
		foreach ( $value as $name => $entry ) {
			$shown = self::plain_value( $entry, $depth + 1 );
			if ( null === $shown || ( is_string( $name ) && ! preg_match( '/^[a-z0-9_.-]{1,60}$/i', $name ) ) ) {
				return null;
			}
			$list[ $name ] = $shown;
		}

		return $list;
	}

	/**
	 * @param mixed $value Stored value.
	 *
	 * @return array{length: int, items?: int} Size of a value that is not shown.
	 */
	static function describe( $value ) {
		if ( is_array( $value ) ) {
			return array(
				'length' => strlen( (string) wp_json_encode( $value ) ),
				'items'  => count( $value ),
			);
		}
		$text   = is_scalar( $value ) ? (string) $value : '';
		$result = array( 'length' => strlen( $text ) );
		// repeater controls store a JSON list
		$decoded = '[' === substr( $text, 0, 1 ) ? json_decode( $text, true ) : null;
		if ( is_array( $decoded ) ) {
			$result['items'] = count( $decoded );
		}

		return $result;
	}

	/**
	 * Menu assignment of each location the active theme registers, plus
	 * any stored location it does not register (left by another theme).
	 *
	 * @param array<string, mixed> $mods Stored set of the active theme.
	 *
	 * @return list<array{location: string, registered: bool, assigned: bool, menu_exists: bool, items: int}>
	 */
	static function menu_locations( $mods ) {
		$stored     = isset( $mods['nav_menu_locations'] ) && is_array( $mods['nav_menu_locations'] ) ? $mods['nav_menu_locations'] : array();
		$registered = array_keys( (array) get_registered_nav_menus() );
		$locations  = array();
		foreach ( array_unique( array_merge( $registered, array_keys( $stored ) ) ) as $location ) {
			if ( count( $locations ) >= self::MAX_LOCATIONS ) {
				break;
			}
			$menu_id     = isset( $stored[ $location ] ) ? (int) $stored[ $location ] : 0;
			$menu        = $menu_id > 0 ? wp_get_nav_menu_object( $menu_id ) : false;
			$locations[] = array(
				'location'    => (string) $location,
				'registered'  => in_array( $location, $registered, true ),
				'assigned'    => $menu_id > 0,
				'menu_exists' => false !== $menu,
				'items'       => false !== $menu ? (int) $menu->count : 0,
			);
		}

		return $locations;
	}
}
