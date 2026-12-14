<?php
/**
 * Customizer settings of a Themeisle theme.
 *
 * WordPress keeps one set of customizer settings per theme folder
 * (`theme_mods_{stylesheet}`). A product is therefore not one set: Hestia
 * Pro and a child theme each have their own, and a site that switches
 * between them shows the settings of whichever folder is active. This
 * reads the set of the active folder when the product is the active
 * theme, and lists the stored sets so a switch between them is visible.
 *
 * Read with core functions and one query on the options table. Values
 * are returned for a theme whose settings were audited, and only for a
 * setting whose name is on that theme's list and whose value has the
 * form that kind of setting holds: a switch, a colour, a number or a
 * choice. Everything else is reported by its length.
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
	 * @return array{stylesheet: string, active: bool, child_theme: bool, stored_sets: list<array{stylesheet: string, settings: int, active: bool}>, stored_sets_total: int, names: list<string>, values?: array<string, mixed>, text_settings?: array<string, array{length: int, items?: int}>, menu_locations?: list<array{location: string, registered: bool, assigned: bool, menu_exists: bool, items: int}>}|null
	 *               Null when the product is not a theme, or is not active and has no stored set.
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
			'names'       => self::names( $mods ),
		);
		$result     += self::stored_sets( $stylesheet );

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
	 * The customizer sets stored on the site, whatever theme they belong
	 * to: a design that "disappeared" is often still stored under the
	 * folder of the theme that was active before. The set of the active
	 * theme is first, so the cap never drops it.
	 *
	 * @param string $active Active theme folder.
	 *
	 * @return array{stored_sets: list<array{stylesheet: string, settings: int, active: bool}>, stored_sets_total: int}
	 */
	static function stored_sets( $active ) {
		global $wpdb;

		$prefix = 'theme_mods_';
		$names  = (array) $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name",
				$wpdb->esc_like( $prefix ) . '%'
			)
		);
		$position = array_search( $prefix . $active, $names, true );
		if ( false !== $position ) {
			unset( $names[ $position ] );
			array_unshift( $names, $prefix . $active );
		}
		$sets = array();
		foreach ( array_slice( $names, 0, self::MAX_SETS ) as $name ) {
			$stylesheet = substr( $name, strlen( $prefix ) );
			$sets[]     = array(
				'stylesheet' => $stylesheet,
				'settings'   => count( self::names( self::mods( $stylesheet ) ) ),
				'active'     => $stylesheet === $active,
			);
		}

		return array(
			'stored_sets'       => $sets,
			'stored_sets_total' => count( $names ),
		);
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
	 * Hestia settings whose value is shown, by the kind of value each one
	 * holds: exact names first, then name patterns.
	 *
	 * @return array<string, array{names: list<string>, patterns: list<string>}> Kind => settings.
	 */
	static function hestia_kinds() {
		return array(
			'switch' => array(
				'names'    => array(
					'disable_frontpage_sections', 'hestia_navbar_sticky', 'hestia_navbar_transparent',
					'hestia_search_in_menu', 'hestia_full_screen_menu', 'hestia_general_layout',
					'hestia_header_image_sitewide', 'hestia_slider_disable_autoplay',
					'hestia_distraction_free_checkout', 'hestia_hide_related_products',
					'hestia_shop_hide_categories',
				),
				'patterns' => array( '/^hestia_[a-z0-9_]+_hide$/', '/^hestia_(enable|disable|show)_[a-z0-9_]+$/' ),
			),
			'colour' => array(
				'names'    => array( 'accent_color', 'secondary_color', 'body_color', 'header_overlay_color', 'header_text_color', 'background_color' ),
				'patterns' => array( '/^(hestia|navbar)_[a-z0-9_]+_color(_hover)?$/' ),
			),
			'number' => array(
				'names'    => array( 'hestia_nr_footer_widgets' ),
				'patterns' => array( '/^hestia_[a-z0-9_]+_(fs|items|width|number|length|radius|size|offset|dimensions)$/' ),
			),
			'choice' => array(
				'names'    => array(
					'sections_order', 'hestia_logo_display', 'hestia_disable_categories', 'hestia_cart_icon',
					'hestia_scroll_to_top_icon', 'hestia_font_subsets', 'hestia_product_page_elements',
					'hestia_alternative_blog_layout', 'hestia_grid_layout',
				),
				'patterns' => array( '/^hestia_[a-z0-9_]+_(layout|alignment|type|style|side|effect|order)$/' ),
			),
		);
	}

	/**
	 * @param string $name Setting name.
	 *
	 * @return string The kind of value the setting holds, empty when its value is not shown.
	 */
	static function hestia_kind( $name ) {
		$kinds = self::hestia_kinds();
		foreach ( $kinds as $kind => $list ) {
			if ( in_array( $name, $list['names'], true ) ) {
				return $kind;
			}
		}
		foreach ( $kinds as $kind => $list ) {
			foreach ( $list['patterns'] as $pattern ) {
				if ( preg_match( $pattern, $name ) ) {
					return $kind;
				}
			}
		}

		return '';
	}

	/**
	 * @param array<string, mixed> $mods Stored set.
	 *
	 * @return array{values: array<string, bool|int|float|string|array<int|string, mixed>>, text_settings: array<string, array{length: int, items?: int}>}
	 */
	static function hestia_values( $mods ) {
		$withheld = self::hestia_withheld();
		$values   = array();
		$text     = array();
		foreach ( self::names( $mods ) as $name ) {
			// has its own, structured report
			if ( 'nav_menu_locations' === $name || in_array( $name, $withheld, true ) ) {
				continue;
			}
			$value = $mods[ $name ];
			$shown = count( $values ) < self::MAX_VALUES ? self::value_of_kind( self::hestia_kind( $name ), $value ) : null;
			if ( null !== $shown ) {
				$values[ $name ] = $shown;
				continue;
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
	 * The value when it has the form its kind allows; null for anything
	 * else, so a listed name that holds text never shows it.
	 *
	 * @param string $kind  switch, colour, number or choice; empty for a setting that is not listed.
	 * @param mixed  $value Stored value.
	 *
	 * @return bool|int|float|string|array<int|string, mixed>|null
	 */
	static function value_of_kind( $kind, $value ) {
		if ( 'switch' === $kind ) {
			return is_bool( $value ) || in_array( $value, array( 0, 1, '', '0', '1', 'true', 'false', 'yes', 'no', 'on', 'off' ), true ) ? $value : null;
		}
		if ( 'colour' === $kind ) {
			return is_string( $value ) && preg_match( '/^(|#[0-9a-f]{3,8}|rgba?\([0-9., %]{1,40}\))$/i', $value ) ? $value : null;
		}
		if ( 'number' === $kind ) {
			return self::sizes( $value, 0 );
		}
		if ( 'choice' === $kind ) {
			return self::choices( $value );
		}

		return null;
	}

	/**
	 * A number, or the per-device numbers the range and dimension
	 * controls store, as an array or as JSON (dimensions nest JSON).
	 *
	 * @param mixed $value Stored value.
	 * @param int   $depth Nesting depth.
	 *
	 * @return int|float|string|array<string, mixed>|null
	 */
	static function sizes( $value, $depth ) {
		if ( is_int( $value ) || is_float( $value ) || ( is_string( $value ) && strlen( $value ) <= 20 && is_numeric( $value ) ) ) {
			return $value;
		}
		if ( is_string( $value ) && '{' === substr( $value, 0, 1 ) ) {
			$value = json_decode( $value, true );
		}
		if ( ! is_array( $value ) || $depth > 1 ) {
			return null;
		}
		$sizes = array();
		foreach ( $value as $name => $entry ) {
			$shown = self::sizes( $entry, $depth + 1 );
			if ( null === $shown || ! preg_match( '/^(desktop|tablet|mobile)(_(vertical|horizontal|top|right|bottom|left))?$/', (string) $name ) ) {
				return null;
			}
			$sizes[ $name ] = $shown;
		}

		return $sizes;
	}

	/**
	 * One choice, or a list or an ordered map of choices, as an array or
	 * as JSON. A choice is a lowercase identifier, a number or a switch.
	 *
	 * @param mixed $value Stored value.
	 *
	 * @return bool|int|float|string|array<int|string, bool|int|float|string>|null
	 */
	static function choices( $value ) {
		if ( self::is_choice( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) && in_array( substr( $value, 0, 1 ), array( '{', '[' ), true ) ) {
			$value = json_decode( $value, true );
		}
		if ( ! is_array( $value ) || count( $value ) > self::MAX_LIST_ENTRIES ) {
			return null;
		}
		foreach ( $value as $name => $entry ) {
			if ( ! self::is_choice( $entry ) || ( is_string( $name ) && ! self::is_choice( $name ) ) ) {
				return null;
			}
		}

		return $value;
	}

	/**
	 * @param mixed $value Value.
	 *
	 * @return bool
	 */
	static function is_choice( $value ) {
		return is_bool( $value ) || is_int( $value ) || is_float( $value ) || ( is_string( $value ) && preg_match( '/^[a-z0-9_-]{0,40}$/', $value ) );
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
