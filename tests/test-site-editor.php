<?php

/**
 * Tests for the Site Editor records under /products/{block theme}.
 *
 * The themes are empty folders made here: a block theme is a folder with
 * templates/index.html, and no theme code is loaded.
 *
 * @package     Pirate Parrot
 * @subpackage  Tests
 */
class Test_Site_Editor extends WP_UnitTestCase {

	/**
	 * @var string
	 */
	private $agent_token;

	/**
	 * @var string
	 */
	private $root;

	public function set_up() {
		parent::set_up();
		$parrot = new TI_Parrot();
		$parrot->generate_new_parrot();
		$this->agent_token = $parrot->get_agent_token();

		$this->root = sys_get_temp_dir() . '/pp-themes-' . uniqid();
		$this->make_theme( 'neve-fse', "Theme Name: Neve FSE\n", true );
		$this->make_theme( 'neve-fse-child', "Theme Name: Neve FSE Child\nTemplate: neve-fse\n", false );
		$this->make_theme( 'other-blocks', "Theme Name: Other Blocks\n", true );
		$this->make_theme( 'raft', "Theme Name: Raft Classic\n", false );
		register_theme_directory( $this->root );
		wp_clean_themes_cache();
		search_theme_directories( true );
	}

	public function tear_down() {
		global $wp_theme_directories;
		$wp_theme_directories = array_values( array_diff( (array) $wp_theme_directories, array( $this->root ) ) );
		foreach ( array( '/*/*/*', '/*/*', '/*', '' ) as $level ) {
			foreach ( glob( $this->root . $level ) as $path ) {
				is_dir( $path ) ? rmdir( $path ) : unlink( $path );
			}
		}
		wp_clean_themes_cache();
		search_theme_directories( true );
		parent::tear_down();
	}

	private function make_theme( $folder, $header, $block_theme ) {
		mkdir( $this->root . '/' . $folder, 0777, true );
		file_put_contents( $this->root . '/' . $folder . '/style.css', "/*\n" . $header . "*/\n" );
		file_put_contents( $this->root . '/' . $folder . '/index.php', "<?php\n" );
		if ( $block_theme ) {
			mkdir( $this->root . '/' . $folder . '/templates' );
			mkdir( $this->root . '/' . $folder . '/parts' );
			mkdir( $this->root . '/' . $folder . '/templates/sub' );
			mkdir( $this->root . '/' . $folder . '/block-template-parts' );
			mkdir( $this->root . '/' . $folder . '/block-templates' );
			foreach ( array( 'templates/index', 'templates/template-plain', 'parts/footer', 'parts/header_s1', 'block-template-parts/old-sidebar', 'block-templates/old-landing' ) as $file ) {
				file_put_contents( $this->root . '/' . $folder . '/' . $file . '.html', '<!-- wp:post-content /-->' );
			}
		}
	}

	private function request( $route ) {
		$request = new WP_REST_Request( 'GET', '/' . TI_Parrot_Agent_API::REST_NAMESPACE . $route );
		$request->set_header( 'Authorization', 'Bearer ' . $this->agent_token );

		return rest_do_request( $request );
	}

	private function site_editor( $slug = 'neve-fse' ) {
		$response = $this->request( '/products/' . $slug );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();

		return $data['records']['site_editor'];
	}

	private function save( $type, $name, $content, $stylesheet = 'neve-fse', $status = 'publish' ) {
		$id = self::factory()->post->create(
			array(
				'post_type'    => $type,
				'post_name'    => $name,
				'post_title'   => 'Private title of ' . $name,
				'post_status'  => $status,
				'post_content' => $content,
			)
		);
		if ( '' !== $stylesheet ) {
			wp_set_object_terms( $id, $stylesheet, 'wp_theme' );
		}

		return $id;
	}

	private function entry( $entries, $id ) {
		foreach ( $entries as $entry ) {
			if ( $id === $entry['id'] ) {
				return $entry;
			}
		}

		return null;
	}

	public function test_the_section_exists_for_an_active_company_block_theme_only() {
		$this->assertSame( 404, $this->request( '/products/neve-fse' )->get_status() );

		// a block theme of another company
		switch_theme( 'other-blocks' );
		$this->assertSame( 404, $this->request( '/products/other-blocks' )->get_status() );

		// a company folder name on a theme that is not a block theme
		switch_theme( 'raft' );
		$this->assertSame( 404, $this->request( '/products/raft' )->get_status() );

		switch_theme( 'neve-fse' );
		$this->assertSame( 404, $this->request( '/products/raft' )->get_status() );
		$editor = $this->site_editor();
		$this->assertSame( array( 'stylesheet' => 'neve-fse', 'template' => 'neve-fse', 'child_theme' => false ), $editor['theme'] );
		$index = $this->request( '/products' )->get_data();
		$this->assertContains( array( 'slug' => 'neve-fse', 'label' => 'Neve FSE', 'route' => '/products/neve-fse' ), $index['products'] );
	}

	public function test_a_template_is_returned_as_an_outline_without_its_content() {
		switch_theme( 'neve-fse' );
		$page    = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'draft' ) );
		$deleted = self::factory()->post->create( array( 'post_type' => 'page' ) );
		wp_delete_post( $deleted, true );
		$menu = $this->save(
			'wp_navigation',
			'',
			'<!-- wp:navigation-link {"label":"Private label","type":"page","id":' . $page . ',"url":"https://example.org/private-page","kind":"post-type"} /-->'
			. '<!-- wp:navigation-submenu {"label":"Shop","type":"page","id":' . $deleted . ',"kind":"post-type"} -->'
			. '<!-- wp:navigation-link {"label":"Out","url":"https://elsewhere.example/x","kind":"custom","id":' . $page . '} /-->'
			. '<!-- /wp:navigation-submenu -->',
			''
		);
		$id   = $this->save(
			'wp_template',
			'front-page',
			'<!-- wp:template-part {"slug":"header_s1","tagName":"header","theme":"neve-fse"} /-->' . "\n\n"
			. '<!-- wp:template-part {"slug":"promo-for-private-client","theme":"neve-fse"} /-->'
			. '<!-- wp:template-part {"slug":"old-sidebar"} /-->'
			. '<!-- wp:template-part {"slug":["private"]} /-->'
			. '<!-- wp:group {"style":{"color":{"background":"#fafafa"}},"className":"private-class","slug":"private-anchor"} --><div class="wp-block-group">'
			. '<!-- wp:pattern {"slug":"neve-fse/hero"} /-->'
			. '<!-- wp:heading --><h2>Private heading text</h2><!-- /wp:heading -->'
			. '<!-- wp:navigation {"ref":' . $menu . '} /-->'
			. '<!-- wp:block {"ref":77} /-->'
			. '<!-- wp:pattern {"slug":"not a slug!"} /-->'
			. '</div><!-- /wp:group -->'
			. '<p>Private loose markup</p>'
		);
		wp_update_post( array( 'ID' => $id, 'post_content' => get_post( $id )->post_content . '<!-- wp:spacer /-->' ) );

		$editor   = $this->site_editor();
		$template = $this->entry( $editor['templates'], $id );

		$this->assertSame( 'front-page', $template['slug'] );
		// WordPress names this template; the theme ships no file for it
		$this->assertFalse( $template['in_theme'] );
		$this->assertSame( 'publish', $template['status'] );
		$this->assertSame( gmdate( 'c', strtotime( get_post( $id )->post_modified_gmt . ' UTC' ) ), $template['modified'] );
		$this->assertSame( 1, $template['revisions'] );
		$this->assertTrue( $template['blocks_complete'] );
		$this->assertArrayNotHasKey( 'area', $template );
		$this->assertSame(
			array(
				array( 'block' => 'core/template-part', 'in_theme' => true, 'slug' => 'header_s1' ),
				// a part the site owner created: the name they gave it is not returned
				array( 'block' => 'core/template-part', 'in_theme' => false, 'slug' => '' ),
				// a part in the folder block themes had before WordPress 5.9
				array( 'block' => 'core/template-part', 'in_theme' => true, 'slug' => 'old-sidebar' ),
				array( 'block' => 'core/template-part', 'in_theme' => false, 'slug' => '' ),
				array(
					'block' => 'core/group',
					'inner' => array(
						array( 'block' => 'core/pattern', 'slug' => 'neve-fse/hero' ),
						array( 'block' => 'core/heading' ),
						array( 'block' => 'core/navigation', 'ref' => $menu ),
						array( 'block' => 'core/block', 'ref' => 77 ),
						array( 'block' => 'core/pattern', 'slug' => '' ),
					),
				),
				array( 'block' => 'html' ),
				array( 'block' => 'core/spacer' ),
			),
			$template['blocks']
		);
		$this->assertSame(
			array(
				array( 'block' => 'core/navigation-link', 'kind' => 'post-type', 'type' => 'page', 'target' => $page, 'target_status' => 'draft' ),
				array(
					'block'         => 'core/navigation-submenu',
					'kind'          => 'post-type',
					'type'          => 'page',
					'target'        => $deleted,
					'target_status' => 'missing',
					'inner'         => array( array( 'block' => 'core/navigation-link', 'kind' => 'custom', 'type' => '' ) ),
				),
			),
			$editor['navigation_menus'][0]['blocks']
		);
		// a menu is named by its owner: it is listed by id
		$this->assertSame( $menu, $editor['navigation_menus'][0]['id'] );
		$this->assertArrayNotHasKey( 'slug', $editor['navigation_menus'][0] );
		$this->assertArrayNotHasKey( 'in_theme', $editor['navigation_menus'][0] );
		$json = wp_json_encode( $editor );
		foreach ( array( 'Private', 'private', 'example', 'fafafa', 'not a slug' ) as $private ) {
			$this->assertStringNotContainsString( $private, $json );
		}
	}

	public function test_only_what_was_saved_for_the_active_theme_folder_is_listed() {
		switch_theme( 'neve-fse-child' );
		$this->save( 'wp_template', 'single', '<!-- wp:post-content /-->', 'neve-fse' );
		$draft = $this->save( 'wp_template', 'page', '<!-- wp:post-content /-->', 'neve-fse-child', 'draft' );
		$this->save( 'wp_template', 'archive', '<!-- wp:post-content /-->', 'neve-fse-child', 'trash' );
		$footer = $this->save( 'wp_template_part', 'footer', '<!-- wp:site-title /-->', 'neve-fse-child' );
		wp_set_object_terms( $footer, 'footer', 'wp_template_part_area' );
		$this->save( 'wp_template_part', 'header', '<!-- wp:site-title /-->', 'neve-fse' );
		$own    = $this->save( 'wp_template_part', 'promo-for-private-client', '<!-- wp:site-title /-->', 'neve-fse-child' );
		$search = $this->save( 'wp_template', 'search', '<!-- wp:post-content /-->', 'neve-fse-child' );

		// a child theme answers under the slug of its parent
		$editor = $this->site_editor();

		$this->assertSame( array( 'stylesheet' => 'neve-fse-child', 'template' => 'neve-fse', 'child_theme' => true ), $editor['theme'] );
		$templates = wp_list_pluck( $editor['templates'], 'status', 'id' );
		ksort( $templates );
		$this->assertSame( array( $draft => 'draft', $search => 'publish' ), $templates );
		// a file of the parent theme counts: the saved part overrides it
		$part = $this->entry( $editor['template_parts'], $footer );
		$this->assertSame( array( 'footer', true, 'footer' ), array( $part['slug'], $part['in_theme'], $part['area'] ) );
		// a part the site owner created is listed without the name they gave it
		$part = $this->entry( $editor['template_parts'], $own );
		$this->assertSame( array( '', false, '' ), array( $part['slug'], $part['in_theme'], $part['area'] ) );
		$this->assertCount( 2, $editor['template_parts'] );
		$this->assertSame(
			array(
				array( 'stylesheet' => 'neve-fse-child', 'entries' => 3 ),
				array( 'stylesheet' => 'neve-fse', 'entries' => 2 ),
			),
			$editor['saved_for_themes']
		);
		$this->assertStringNotContainsString( 'private', wp_json_encode( $editor ) );
	}

	public function test_revisions_are_counted_when_the_site_no_longer_keeps_them() {
		switch_theme( 'neve-fse' );
		$id = $this->save( 'wp_template', 'single', '<!-- wp:post-content /-->' );
		wp_update_post( array( 'ID' => $id, 'post_content' => '<!-- wp:post-title /-->' ) );
		wp_update_post( array( 'ID' => $id, 'post_content' => '<!-- wp:post-date /-->' ) );
		$other = $this->save( 'wp_template', 'page', '<!-- wp:post-content /-->' );
		wp_update_post( array( 'ID' => $other, 'post_content' => '<!-- wp:post-title /-->' ) );
		add_filter( 'wp_revisions_to_keep', '__return_zero' );

		$editor = $this->site_editor();

		$this->assertSame( 2, $this->entry( $editor['templates'], $id )['revisions'] );
		$this->assertSame( 1, $this->entry( $editor['templates'], $other )['revisions'] );
	}

	public function test_global_styles_report_whether_they_change_the_site() {
		switch_theme( 'neve-fse' );
		$this->save( 'wp_global_styles', 'wp-global-styles-other', '{"version":3,"styles":{"color":{"text":"#111111"}}}', 'other-blocks' );
		$this->assertSame( array( 'customized' => false, 'modified' => null, 'revisions' => 0 ), $this->site_editor()['global_styles'] );

		// what WordPress stores when the Site Editor is opened
		$id       = $this->save( 'wp_global_styles', 'wp-global-styles-neve-fse', '{"version":3,"isGlobalStylesUserThemeJSON":true}' );
		$modified = gmdate( 'c', strtotime( get_post( $id )->post_modified_gmt . ' UTC' ) );
		$this->assertSame( array( 'customized' => false, 'modified' => $modified, 'revisions' => 0 ), $this->site_editor()['global_styles'] );

		wp_update_post( array( 'ID' => $id, 'post_content' => '{"version":3,"isGlobalStylesUserThemeJSON":true,"styles":{"color":{"background":"#123456"}}}' ) );
		$editor = $this->site_editor();
		$this->assertTrue( $editor['global_styles']['customized'] );
		$this->assertSame( 1, $editor['global_styles']['revisions'] );

		wp_update_post( array( 'ID' => $id, 'post_content' => '{"version":3,"settings":{"layout":{"contentSize":"900px"}}}' ) );
		$this->assertTrue( $this->site_editor()['global_styles']['customized'] );
		$this->assertStringNotContainsString( '123456', wp_json_encode( $editor ) );
	}

	public function test_front_page_settings_are_reported() {
		switch_theme( 'neve-fse' );
		$this->assertSame(
			array( 'show_on_front' => 'posts', 'page_on_front' => 0, 'page_on_front_status' => '', 'page_on_front_template' => '', 'page_for_posts' => 0, 'page_for_posts_status' => '' ),
			$this->site_editor()['front_page']
		);

		$front = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$gone  = self::factory()->post->create( array( 'post_type' => 'page' ) );
		wp_delete_post( $gone, true );
		update_post_meta( $front, '_wp_page_template', 'template-plain' );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $front );
		update_option( 'page_for_posts', $gone );

		$this->assertSame(
			array( 'show_on_front' => 'page', 'page_on_front' => $front, 'page_on_front_status' => 'publish', 'page_on_front_template' => 'template-plain', 'page_for_posts' => $gone, 'page_for_posts_status' => 'missing' ),
			$this->site_editor()['front_page']
		);

		$expected = array(
			''                                    => '',
			'Private text, not a template'        => 'custom',
			'default'                             => 'default',
			'template-plain'                      => 'template-plain',
			'old-landing'                         => 'old-landing',
			'front-page'                          => 'front-page',
			// a template the site owner created and named
			'wp-custom-template-for-private-club' => 'custom',
			'wp-custom-template-' . str_repeat( 'a', 120 ) => 'custom',
			// a path is not looked up in the theme's files
			'sub/../index'                        => 'custom',
		);
		foreach ( $expected as $stored => $shown ) {
			update_post_meta( $front, '_wp_page_template', $stored );
			$this->assertSame( $shown, $this->site_editor()['front_page']['page_on_front_template'] );
		}
	}

	public function test_long_and_deep_templates_and_long_lists_are_cut() {
		switch_theme( 'neve-fse' );
		$long   = $this->save( 'wp_template', 'long', str_repeat( '<!-- wp:spacer /-->', TI_Parrot_Site_Editor::MAX_BLOCKS + 1 ) );
		$exact  = $this->save( 'wp_template', 'exact', str_repeat( '<!-- wp:spacer /-->', TI_Parrot_Site_Editor::MAX_BLOCKS ) );
		$levels = TI_Parrot_Site_Editor::MAX_DEPTH + 2;
		$deep   = $this->save( 'wp_template', 'deep', str_repeat( '<!-- wp:group --><div>', $levels ) . str_repeat( '</div><!-- /wp:group -->', $levels ) );
		$edge   = $this->save( 'wp_template', 'edge', str_repeat( '<!-- wp:group --><div>', $levels - 1 ) . str_repeat( '</div><!-- /wp:group -->', $levels - 1 ) );

		$editor = $this->site_editor();
		$long   = $this->entry( $editor['templates'], $long );
		$exact  = $this->entry( $editor['templates'], $exact );
		$deep   = $this->entry( $editor['templates'], $deep );
		$edge   = $this->entry( $editor['templates'], $edge );

		$this->assertCount( TI_Parrot_Site_Editor::MAX_BLOCKS, $long['blocks'] );
		$this->assertFalse( $long['blocks_complete'] );
		$this->assertCount( TI_Parrot_Site_Editor::MAX_BLOCKS, $exact['blocks'] );
		$this->assertTrue( $exact['blocks_complete'] );
		$node  = $deep['blocks'][0];
		$depth = 0;
		while ( isset( $node['inner'] ) ) {
			$node = $node['inner'][0];
			$depth++;
		}
		$this->assertSame( TI_Parrot_Site_Editor::MAX_DEPTH, $depth );
		$this->assertFalse( $deep['blocks_complete'] );
		$this->assertTrue( $edge['blocks_complete'] );

		for ( $i = 0; $i < TI_Parrot_Site_Editor::MAX_POSTS; $i++ ) {
			$this->save( 'wp_template', 'extra-' . $i, '' );
		}
		$this->assertCount( TI_Parrot_Site_Editor::MAX_POSTS, $this->site_editor()['templates'] );
	}

	public function test_a_site_full_of_saved_entries_still_fits_the_section() {
		switch_theme( 'neve-fse' );
		$link = '<!-- wp:navigation-link {"label":"Private","kind":"post-type","type":"page","id":1} /-->';
		for ( $i = 0; $i < TI_Parrot_Site_Editor::MAX_POSTS; $i++ ) {
			$this->save( 'wp_template', 'template-' . $i, str_repeat( '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->', TI_Parrot_Site_Editor::MAX_BLOCKS ) );
			$this->save( 'wp_template_part', 'part-' . $i, str_repeat( '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->', TI_Parrot_Site_Editor::MAX_BLOCKS ) );
			$this->save( 'wp_navigation', 'menu-' . $i, str_repeat( $link, TI_Parrot_Site_Editor::MAX_BLOCKS ), '' );
		}

		$response = $this->request( '/products/neve-fse' );
		$editor   = $this->site_editor();

		$this->assertLessThan( TI_Parrot_Agent_API::MAX_SECTION_BYTES, strlen( wp_json_encode( $response->get_data() ) ) );
		$listed = 0;
		$cut    = 0;
		foreach ( array( 'templates', 'template_parts', 'navigation_menus' ) as $list ) {
			$this->assertCount( TI_Parrot_Site_Editor::MAX_POSTS, $editor[ $list ] );
			foreach ( $editor[ $list ] as $entry ) {
				$listed += count( $entry['blocks'] );
				$cut    += $entry['blocks_complete'] ? 0 : 1;
			}
		}
		$this->assertSame( TI_Parrot_Site_Editor::MAX_BLOCKS_TOTAL, $listed );
		$this->assertSame( 3 * TI_Parrot_Site_Editor::MAX_POSTS - TI_Parrot_Site_Editor::MAX_BLOCKS_TOTAL / TI_Parrot_Site_Editor::MAX_BLOCKS, $cut );
	}

	public function test_nothing_in_a_full_answer_is_blanked_by_the_redaction() {
		switch_theme( 'neve-fse' );
		$this->save( 'wp_template', 'author', '<!-- wp:post-author /--><!-- wp:navigation-link {"kind":"post-type","type":"page","id":1} /-->' );

		$this->assertStringNotContainsString( '[redacted]', wp_json_encode( $this->site_editor() ) );
	}
}
