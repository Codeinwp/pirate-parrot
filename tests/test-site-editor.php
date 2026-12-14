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
		foreach ( glob( $this->root . '/*/templates/*' ) as $file ) {
			unlink( $file );
		}
		foreach ( glob( $this->root . '/*/templates' ) as $folder ) {
			rmdir( $folder );
		}
		foreach ( glob( $this->root . '/*/*' ) as $file ) {
			unlink( $file );
		}
		foreach ( glob( $this->root . '/*' ) as $folder ) {
			rmdir( $folder );
		}
		rmdir( $this->root );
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
			file_put_contents( $this->root . '/' . $folder . '/templates/index.html', '<!-- wp:post-content /-->' );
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

	private function entry( $entries, $slug ) {
		foreach ( $entries as $entry ) {
			if ( $slug === $entry['slug'] ) {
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
			'main-menu',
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
		$template = $this->entry( $editor['templates'], 'front-page' );

		$this->assertSame( $id, $template['id'] );
		$this->assertSame( 'publish', $template['status'] );
		$this->assertSame( gmdate( 'c', strtotime( get_post( $id )->post_modified_gmt . ' UTC' ) ), $template['modified'] );
		$this->assertSame( 1, $template['revisions'] );
		$this->assertTrue( $template['blocks_complete'] );
		$this->assertArrayNotHasKey( 'area', $template );
		$this->assertSame(
			array(
				array( 'block' => 'core/template-part', 'slug' => 'header_s1' ),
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
		$this->assertSame( 'main-menu', $editor['navigation_menus'][0]['slug'] );
		$json = wp_json_encode( $editor );
		foreach ( array( 'Private', 'example', 'fafafa', 'private-', 'not a slug' ) as $private ) {
			$this->assertStringNotContainsString( $private, $json );
		}
	}

	public function test_only_what_was_saved_for_the_active_theme_folder_is_listed() {
		switch_theme( 'neve-fse-child' );
		$this->save( 'wp_template', 'single', '<!-- wp:post-content /-->', 'neve-fse' );
		$this->save( 'wp_template', 'page', '<!-- wp:post-content /-->', 'neve-fse-child', 'draft' );
		$this->save( 'wp_template', 'archive', '<!-- wp:post-content /-->', 'neve-fse-child', 'trash' );
		$part = $this->save( 'wp_template_part', 'footer', '<!-- wp:site-title /-->', 'neve-fse-child' );
		wp_set_object_terms( $part, 'footer', 'wp_template_part_area' );
		$this->save( 'wp_template_part', 'header', '<!-- wp:site-title /-->', 'neve-fse' );
		$this->save( 'wp_template_part', 'sidebar', '<!-- wp:site-title /-->', 'neve-fse-child' );
		$this->save( 'wp_template', 'search', '<!-- wp:post-content /-->', 'neve-fse-child' );

		// a child theme answers under the slug of its parent
		$editor = $this->site_editor();

		$this->assertSame( array( 'stylesheet' => 'neve-fse-child', 'template' => 'neve-fse', 'child_theme' => true ), $editor['theme'] );
		$templates = wp_list_pluck( $editor['templates'], 'status', 'slug' );
		ksort( $templates );
		$this->assertSame( array( 'page' => 'draft', 'search' => 'publish' ), $templates );
		$parts = wp_list_pluck( $editor['template_parts'], 'area', 'slug' );
		ksort( $parts );
		$this->assertSame( array( 'footer' => 'footer', 'sidebar' => '' ), $parts );
		$this->assertSame(
			array(
				array( 'stylesheet' => 'neve-fse-child', 'entries' => 3 ),
				array( 'stylesheet' => 'neve-fse', 'entries' => 2 ),
			),
			$editor['saved_for_themes']
		);
	}

	public function test_global_styles_report_whether_they_were_saved() {
		switch_theme( 'neve-fse' );
		$this->save( 'wp_global_styles', 'wp-global-styles-other', '{"version":3}', 'other-blocks' );
		$this->assertSame( array( 'saved' => false, 'modified' => null, 'revisions' => 0 ), $this->site_editor()['global_styles'] );

		$id = $this->save( 'wp_global_styles', 'wp-global-styles-neve-fse', '{"version":3,"styles":{"color":{"background":"#123456"}}}' );

		$editor = $this->site_editor();

		$this->assertSame(
			array( 'saved' => true, 'modified' => gmdate( 'c', strtotime( get_post( $id )->post_modified_gmt . ' UTC' ) ), 'revisions' => 0 ),
			$editor['global_styles']
		);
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

		update_post_meta( $front, '_wp_page_template', 'Private text, not a template' );
		$this->assertSame( '', $this->site_editor()['front_page']['page_on_front_template'] );
	}

	public function test_long_and_deep_templates_and_long_lists_are_cut() {
		switch_theme( 'neve-fse' );
		$this->save( 'wp_template', 'long', str_repeat( '<!-- wp:spacer /-->', TI_Parrot_Site_Editor::MAX_BLOCKS + 1 ) );
		$this->save( 'wp_template', 'exact', str_repeat( '<!-- wp:spacer /-->', TI_Parrot_Site_Editor::MAX_BLOCKS ) );
		$levels = TI_Parrot_Site_Editor::MAX_DEPTH + 2;
		$this->save( 'wp_template', 'deep', str_repeat( '<!-- wp:group --><div>', $levels ) . str_repeat( '</div><!-- /wp:group -->', $levels ) );

		$editor = $this->site_editor();
		$long   = $this->entry( $editor['templates'], 'long' );
		$exact  = $this->entry( $editor['templates'], 'exact' );
		$deep   = $this->entry( $editor['templates'], 'deep' );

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

		for ( $i = 0; $i < TI_Parrot_Site_Editor::MAX_POSTS; $i++ ) {
			$this->save( 'wp_template', 'extra-' . $i, '' );
		}
		$this->assertCount( TI_Parrot_Site_Editor::MAX_POSTS, $this->site_editor()['templates'] );
	}

	public function test_nothing_in_a_full_answer_is_blanked_by_the_redaction() {
		switch_theme( 'neve-fse' );
		$this->save( 'wp_template', 'author', '<!-- wp:post-author /--><!-- wp:navigation-link {"kind":"post-type","type":"page","id":1} /-->' );

		$this->assertStringNotContainsString( '[redacted]', wp_json_encode( $this->site_editor() ) );
	}
}
