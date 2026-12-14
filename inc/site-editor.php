<?php
/**
 * What the site owner changed in the Site Editor of a company block
 * theme: the saved templates, template parts, navigation menus and
 * global styles, and the front page settings they depend on.
 *
 * A saved template, template part or set of global styles is a post
 * tied to the theme folder that was active when it was saved, so it
 * "disappears" when the folder changes, and it overrides the theme's
 * own file through every later theme update. Navigation menus are posts
 * of the site, not of a theme.
 *
 * Read with core functions and one count query. A template is returned
 * as an outline: block names, how they nest and which part, pattern or
 * menu each one points to. Text, links, images and styles are never
 * returned, and a name the site owner chose is not either: a template
 * the owner created is listed without its slug, a menu by its id.
 *
 * Parse-compatible with legacy PHP: array() syntax, no closures.
 */

// @codingStandardsIgnoreStart
class TI_Parrot_Site_Editor {
	// @codingStandardsIgnoreEnd

	const MAX_POSTS = 30;

	// blocks of one template, template part or menu
	const MAX_BLOCKS = 120;

	const MAX_DEPTH = 8;

	// blocks of the whole answer, which keeps it under the section size cap
	const MAX_BLOCKS_TOTAL = 1200;

	const MAX_THEMES = 20;

	/**
	 * Theme folders of the company's block themes.
	 *
	 * @return list<string>
	 */
	static function themes() {
		return array( 'neve-fse', 'raft', 'riverbank', 'jaxon', 'fork', 'church-fse', 'lmscourse-fse', 'non-profit-fse', 'eduacademy' );
	}

	/**
	 * The product slug of the active block theme: the folder of the
	 * theme itself, also when a child theme of it is active.
	 *
	 * @return string|null Null when the active theme is not a company block theme.
	 */
	static function slug() {
		if ( ! function_exists( 'wp_is_block_theme' ) || ! wp_is_block_theme() ) {
			return null;
		}
		$template = (string) get_template();

		return in_array( $template, self::themes(), true ) ? $template : null;
	}

	/**
	 * @return string Name of the active block theme.
	 */
	static function label() {
		return (string) wp_get_theme( get_template() )->get( 'Name' );
	}

	/**
	 * Everything /products/{block theme} returns under records.site_editor.
	 *
	 * @return array{theme: array{stylesheet: string, template: string, child_theme: bool}, front_page: array<string, mixed>, templates: list<array<string, mixed>>, template_parts: list<array<string, mixed>>, navigation_menus: list<array<string, mixed>>, global_styles: array{customized: bool, modified: string|null, revisions: int}, saved_for_themes: list<array{stylesheet: string, entries: int}>}
	 */
	static function collect() {
		$stylesheet = (string) get_stylesheet();
		$styles     = self::saved( 'wp_global_styles', $stylesheet );
		$stored     = empty( $styles ) ? null : json_decode( $styles[0]->post_content, true );
		$left       = self::MAX_BLOCKS_TOTAL;

		return array(
			'theme'            => array(
				'stylesheet'  => $stylesheet,
				'template'    => (string) get_template(),
				'child_theme' => get_template() !== $stylesheet,
			),
			'front_page'       => self::front_page(),
			// saved in the Site Editor for the active theme folder, the
			// latest changes first
			'templates'        => self::entries( self::saved( 'wp_template', $stylesheet ), $left ),
			'template_parts'   => self::entries( self::saved( 'wp_template_part', $stylesheet ), $left ),
			'navigation_menus' => self::entries( self::saved( 'wp_navigation', '' ), $left ),
			'global_styles'    => array(
				// opening the Site Editor stores an empty set; only a set
				// with styles or settings changes how the site looks
				'customized' => is_array( $stored ) && ( ! empty( $stored['styles'] ) || ! empty( $stored['settings'] ) ),
				'modified'   => empty( $styles ) ? null : self::modified( $styles[0] ),
				'revisions'  => empty( $styles ) ? 0 : self::revisions( $styles[0] ),
			),
			'saved_for_themes' => self::saved_for_themes(),
		);
	}

	/**
	 * Posts of one Site Editor type, newest change first.
	 *
	 * @param string $type       Post type.
	 * @param string $stylesheet Theme folder the posts were saved for, empty for a type that is not tied to a theme.
	 *
	 * @return list<WP_Post>
	 */
	static function saved( $type, $stylesheet ) {
		$query = array(
			'post_type'        => $type,
			'post_status'      => array( 'publish', 'draft' ),
			'posts_per_page'   => self::MAX_POSTS,
			'orderby'          => 'modified',
			'order'            => 'DESC',
			'no_found_rows'    => true,
			'suppress_filters' => true,
		);
		if ( '' !== $stylesheet ) {
			$query['tax_query'] = array(
				array(
					'taxonomy' => 'wp_theme',
					'field'    => 'name',
					'terms'    => $stylesheet,
				),
			);
		}

		return get_posts( $query );
	}

	/**
	 * @param list<WP_Post> $posts Templates, template parts or menus.
	 * @param int           $left  Blocks the whole answer may still list.
	 *
	 * @return list<array{id: int, status: string, modified: string|null, revisions: int, slug?: string, in_theme?: bool, area?: string, blocks: list<array<string, mixed>>, blocks_complete: bool}>
	 */
	static function entries( $posts, &$left ) {
		$entries = array();
		foreach ( $posts as $post ) {
			$state  = array(
				'left'     => min( self::MAX_BLOCKS, $left ),
				'complete' => true,
			);
			$blocks = self::outline( parse_blocks( $post->post_content ), 0, $state );
			$left  -= min( self::MAX_BLOCKS, $left ) - $state['left'];
			$entry  = array(
				'id'        => (int) $post->ID,
				'status'    => $post->post_status,
				'modified'  => self::modified( $post ),
				'revisions' => self::revisions( $post ),
			);
			if ( 'wp_navigation' !== $post->post_type ) {
				$folder            = 'wp_template' === $post->post_type ? 'templates' : 'parts';
				$entry['in_theme'] = self::in_theme( $folder, $post->post_name );
				// the slug of one the site owner created is a name they chose
				$entry['slug'] = $entry['in_theme'] || self::is_core_template( $post->post_name ) ? self::identifier( $post->post_name ) : '';
			}
			if ( 'wp_template_part' === $post->post_type ) {
				$areas         = get_the_terms( $post, 'wp_template_part_area' );
				$entry['area'] = is_array( $areas ) && ! empty( $areas ) ? self::identifier( $areas[0]->name ) : '';
			}
			$entry['blocks']          = $blocks;
			$entry['blocks_complete'] = $state['complete'];
			$entries[]                = $entry;
		}

		return $entries;
	}

	/**
	 * @param string $folder templates or parts.
	 * @param mixed  $slug   Template or part slug.
	 *
	 * @return bool Whether the active theme, or its parent, ships a file for it.
	 */
	static function in_theme( $folder, $slug ) {
		// a file name, never a path
		if ( ! is_string( $slug ) || ! preg_match( '/^[a-z0-9_-]+$/i', $slug ) ) {
			return false;
		}
		// WordPress also reads the folder names block themes had before 5.9
		$folders = 'templates' === $folder ? array( 'templates', 'block-templates' ) : array( 'parts', 'block-template-parts' );
		foreach ( array_unique( array( get_stylesheet_directory(), get_template_directory() ) ) as $theme ) {
			foreach ( $folders as $name ) {
				if ( is_file( $theme . '/' . $name . '/' . $slug . '.html' ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @param string $slug Template slug.
	 *
	 * @return bool Whether WordPress itself gives the template this name.
	 */
	static function is_core_template( $slug ) {
		return in_array( $slug, array( 'index', 'home', 'front-page', 'singular', 'single', 'page', 'archive', 'author', 'category', 'tag', 'taxonomy', 'date', 'search', '404', 'attachment', 'privacy-policy' ), true );
	}

	/**
	 * Block names and nesting, with the reference a block holds: the
	 * part or pattern it loads, the menu or reusable block it shows, the
	 * page a menu link opens.
	 *
	 * @param array<int, array<string, mixed>>   $blocks Parsed blocks.
	 * @param int                                $depth  Nesting depth.
	 * @param array{left: int, complete: bool}   $state  Blocks still to list, and whether every block was listed.
	 *
	 * @return list<array<string, mixed>>
	 */
	static function outline( $blocks, $depth, &$state ) {
		$outline = array();
		foreach ( $blocks as $block ) {
			$name = isset( $block['blockName'] ) ? $block['blockName'] : null;
			if ( null === $name && '' === trim( isset( $block['innerHTML'] ) ? (string) $block['innerHTML'] : '' ) ) {
				// the line breaks between two blocks
				continue;
			}
			if ( $state['left'] <= 0 ) {
				$state['complete'] = false;
				break;
			}
			$state['left']--;
			// markup outside any block is listed as "html"
			$node  = array( 'block' => null === $name ? 'html' : self::identifier( $name ) );
			$node += self::references( $name, isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array() );
			if ( ! empty( $block['innerBlocks'] ) ) {
				if ( $depth < self::MAX_DEPTH ) {
					$node['inner'] = self::outline( $block['innerBlocks'], $depth + 1, $state );
				} else {
					$state['complete'] = false;
				}
			}
			$outline[] = $node;
		}

		return $outline;
	}

	/**
	 * @param string|null          $name  Block name.
	 * @param array<string, mixed> $attrs Block attributes.
	 *
	 * @return array<string, int|string> The identifiers the block points to; never its text, link or style.
	 */
	static function references( $name, $attrs ) {
		$references = array();
		if ( 'core/template-part' === $name && isset( $attrs['slug'] ) ) {
			// a part the site owner created carries the name they gave it
			$references['in_theme'] = self::in_theme( 'parts', $attrs['slug'] );
			$references['slug']     = $references['in_theme'] ? $attrs['slug'] : '';
		}
		if ( 'core/pattern' === $name && isset( $attrs['slug'] ) ) {
			$references['slug'] = self::identifier( $attrs['slug'] );
		}
		if ( in_array( $name, array( 'core/navigation', 'core/block' ), true ) && isset( $attrs['ref'] ) ) {
			$references['ref'] = (int) $attrs['ref'];
		}
		if ( in_array( $name, array( 'core/navigation-link', 'core/navigation-submenu' ), true ) ) {
			$references['kind'] = isset( $attrs['kind'] ) ? self::identifier( $attrs['kind'] ) : '';
			$references['type'] = isset( $attrs['type'] ) ? self::identifier( $attrs['type'] ) : '';
			if ( 'post-type' === $references['kind'] && isset( $attrs['id'] ) ) {
				$status                      = get_post_status( (int) $attrs['id'] );
				$references['target']        = (int) $attrs['id'];
				$references['target_status'] = false === $status ? 'missing' : $status;
			}
		}

		return $references;
	}

	/**
	 * @param mixed $value A slug, a block name or another machine name.
	 *
	 * @return string The value when it is an identifier, empty otherwise.
	 */
	static function identifier( $value ) {
		return is_string( $value ) && preg_match( '#^[a-z0-9][a-z0-9_/.-]{0,99}$#i', $value ) ? $value : '';
	}

	/**
	 * @param WP_Post $post Post.
	 *
	 * @return string|null Last change, UTC.
	 */
	static function modified( $post ) {
		$timestamp = strtotime( $post->post_modified_gmt . ' UTC' );

		return false === $timestamp || $timestamp <= 0 ? null : gmdate( 'c', $timestamp );
	}

	/**
	 * @param WP_Post $post Post.
	 *
	 * @return int Stored revisions, also when the site no longer keeps new ones.
	 */
	static function revisions( $post ) {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'revision' AND post_parent = %d", $post->ID ) );
	}

	/**
	 * The reading settings that decide which template the home page uses.
	 *
	 * @return array{show_on_front: string, page_on_front: int, page_on_front_status: string, page_on_front_template: string, page_for_posts: int, page_for_posts_status: string}
	 */
	static function front_page() {
		$front = (int) get_option( 'page_on_front', 0 );
		$posts = (int) get_option( 'page_for_posts', 0 );

		return array(
			'show_on_front'          => 'page' === get_option( 'show_on_front' ) ? 'page' : 'posts',
			'page_on_front'          => $front,
			'page_on_front_status'   => self::page_status( $front ),
			// the template chosen for that page in the editor: its slug when the
			// theme or WordPress names it, "custom" for any other, empty or "default" for none
			'page_on_front_template' => self::page_template( get_post_meta( $front, '_wp_page_template', true ) ),
			'page_for_posts'         => $posts,
			'page_for_posts_status'  => self::page_status( $posts ),
		);
	}

	/**
	 * @param mixed $slug Stored page template.
	 *
	 * @return string
	 */
	static function page_template( $slug ) {
		if ( ! is_string( $slug ) || '' === $slug ) {
			return '';
		}
		if ( 'default' === $slug || self::in_theme( 'templates', $slug ) || self::is_core_template( $slug ) ) {
			return $slug;
		}

		return 'custom';
	}

	/**
	 * @param int $page_id Page id, 0 for none.
	 *
	 * @return string Post status, "missing" for a deleted page, empty for none.
	 */
	static function page_status( $page_id ) {
		if ( $page_id <= 0 ) {
			return '';
		}
		$status = get_post_status( $page_id );

		return false === $status ? 'missing' : $status;
	}

	/**
	 * How many published templates, parts and style sets are saved for a
	 * theme folder: the folders with the most entries, and only folders
	 * that have a published one.
	 *
	 * @return list<array{stylesheet: string, entries: int}>
	 */
	static function saved_for_themes() {
		$terms = get_terms(
			array(
				'taxonomy'   => 'wp_theme',
				'hide_empty' => true,
				'number'     => self::MAX_THEMES,
				'orderby'    => 'count',
				'order'      => 'DESC',
			)
		);
		$themes = array();
		foreach ( (array) ( is_wp_error( $terms ) ? array() : $terms ) as $term ) {
			$themes[] = array(
				'stylesheet' => self::identifier( $term->name ),
				'entries'    => (int) $term->count,
			);
		}

		return $themes;
	}
}
