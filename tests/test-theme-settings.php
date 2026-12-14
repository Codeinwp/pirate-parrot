<?php

/**
 * Tests for the customizer settings of a theme product under
 * /products/{slug}: which stored set is read, which values are shown and
 * what the menu locations report.
 *
 * No theme is installed: the active theme folder is set through the
 * options WordPress reads it from.
 *
 * @package     Pirate Parrot
 * @subpackage  Tests
 */
class Test_Theme_Settings extends WP_UnitTestCase {

	/**
	 * @var string
	 */
	private $agent_token;

	/**
	 * @var string
	 */
	public static $stylesheet = '';

	/**
	 * @var string
	 */
	public static $template = '';

	public function set_up() {
		parent::set_up();
		$parrot = new TI_Parrot();
		$parrot->generate_new_parrot();
		$this->agent_token = $parrot->get_agent_token();
		self::$stylesheet  = '';
		self::$template    = '';
		add_filter( 'pre_option_stylesheet', array( 'Test_Theme_Settings', 'stylesheet' ) );
		add_filter( 'pre_option_template', array( 'Test_Theme_Settings', 'template' ) );
	}

	public function tear_down() {
		unregister_nav_menu( 'primary' );
		unregister_nav_menu( 'footer' );
		parent::tear_down();
	}

	public static function stylesheet( $value ) {
		return '' === self::$stylesheet ? $value : self::$stylesheet;
	}

	public static function template( $value ) {
		return '' === self::$template ? $value : self::$template;
	}

	private function activate( $stylesheet, $template ) {
		self::$stylesheet = $stylesheet;
		self::$template   = $template;
	}

	private function settings( $slug ) {
		$request = new WP_REST_Request( 'GET', '/' . TI_Parrot_Agent_API::REST_NAMESPACE . '/products/' . $slug );
		$request->set_header( 'Authorization', 'Bearer ' . $this->agent_token );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();

		return $data['settings'];
	}

	private function set_of( $sets, $stylesheet ) {
		foreach ( $sets as $set ) {
			if ( $stylesheet === $set['stylesheet'] ) {
				return $set;
			}
		}

		return null;
	}

	private function location( $locations, $name ) {
		foreach ( $locations as $location ) {
			if ( $name === $location['location'] ) {
				return $location;
			}
		}

		return null;
	}

	public function test_the_active_pro_theme_is_read_and_not_the_free_theme() {
		update_option( 'theme_mods_hestia', array( 'hestia_big_title_hide' => true, 'hestia_old_free_setting' => 1 ) );
		update_option( 'theme_mods_hestia-pro', array( 'hestia_navbar_sticky' => true ) );
		$this->activate( 'hestia-pro', 'hestia-pro' );

		$settings = $this->settings( 'hestia' );

		$this->assertSame( array( 'hestia_navbar_sticky' ), $settings['customizer_settings_set'] );
		$this->assertSame( 'hestia-pro', $settings['theme_settings']['stylesheet'] );
		$this->assertTrue( $settings['theme_settings']['active'] );
		$this->assertFalse( $settings['theme_settings']['child_theme'] );
		$this->assertArrayNotHasKey( 'names', $settings['theme_settings'] );
	}

	public function test_a_child_theme_is_read_from_its_own_folder() {
		update_option( 'theme_mods_neve', array( 'parent_setting' => 1 ) );
		update_option( 'theme_mods_neve-child', array( 'child_setting' => 1 ) );
		$this->activate( 'neve-child', 'neve' );

		$settings = $this->settings( 'neve' );

		$this->assertSame( array( 'child_setting' ), $settings['customizer_settings_set'] );
		$this->assertSame( 'neve-child', $settings['theme_settings']['stylesheet'] );
		$this->assertTrue( $settings['theme_settings']['child_theme'] );
	}

	public function test_every_stored_set_is_listed_with_its_size() {
		update_option( 'theme_mods_hestia', array( 'a' => 1, 'b' => 2, 'c' => 3 ) );
		update_option( 'theme_mods_hestia-pro', array( 'a' => 1 ) );
		$this->activate( 'hestia-pro', 'hestia-pro' );

		$settings = $this->settings( 'hestia' );
		$sets     = $settings['theme_settings']['stored_sets'];

		$this->assertSame( array( 'stylesheet' => 'hestia', 'settings' => 3, 'active' => false ), $this->set_of( $sets, 'hestia' ) );
		$this->assertSame( array( 'stylesheet' => 'hestia-pro', 'settings' => 1, 'active' => true ), $this->set_of( $sets, 'hestia-pro' ) );
		$this->assertSame( count( $sets ), $settings['theme_settings']['stored_sets_total'] );
	}

	public function test_the_set_of_another_active_theme_is_marked_active() {
		update_option( 'theme_mods_hestia', array( 'a' => 1 ) );
		update_option( 'theme_mods_neve', array( 'b' => 1 ) );
		$this->activate( 'neve', 'neve' );

		$settings = $this->settings( 'hestia' );
		$sets     = $settings['theme_settings']['stored_sets'];

		$this->assertFalse( $settings['theme_settings']['active'] );
		$this->assertSame( array( 'stylesheet' => 'neve', 'settings' => 1, 'active' => true ), $this->set_of( $sets, 'neve' ) );
		$this->assertSame( array( 'stylesheet' => 'hestia', 'settings' => 1, 'active' => false ), $this->set_of( $sets, 'hestia' ) );
	}

	public function test_a_theme_that_is_not_active_reports_its_stored_set_as_inactive() {
		update_option( 'theme_mods_hestia-pro', array( 'hestia_navbar_sticky' => true ) );

		$settings = $this->settings( 'hestia' );

		$this->assertSame( 'hestia-pro', $settings['theme_settings']['stylesheet'] );
		$this->assertFalse( $settings['theme_settings']['active'] );
		$this->assertArrayNotHasKey( 'menu_locations', $settings['theme_settings'] );
		$stored = $this->set_of( $settings['theme_settings']['stored_sets'], 'hestia-pro' );
		$this->assertFalse( $stored['active'] );
	}

	public function test_hestia_shows_switches_numbers_colours_and_choices() {
		update_option(
			'theme_mods_hestia',
			array(
				'hestia_features_hide'        => true,
				'accent_color'                => '#e91e63',
				'hestia_header_gradient_color' => 'rgba(0, 0, 0, 0.5)',
				'hestia_blog_items'           => 6,
				'hestia_page_sidebar_layout'  => 'sidebar-right',
				'hestia_big_title_fs'         => '{"desktop":42,"mobile":18}',
				'hestia_button_padding_dimensions' => '{"desktop":"{\\"desktop_vertical\\":15,\\"desktop_horizontal\\":33}"}',
				'sections_order'              => '{"hestia_features":20,"hestia_about":10}',
				'hestia_font_subsets'         => array( 'latin', 'latin-ext' ),
				'hestia_general_layout'       => 1,
			)
		);
		$this->activate( 'hestia', 'hestia' );

		$settings = $this->settings( 'hestia' );
		$values   = $settings['theme_settings']['values'];

		$this->assertTrue( $values['hestia_features_hide'] );
		$this->assertSame( '#e91e63', $values['accent_color'] );
		$this->assertSame( 'rgba(0, 0, 0, 0.5)', $values['hestia_header_gradient_color'] );
		$this->assertSame( 6, $values['hestia_blog_items'] );
		$this->assertSame( 'sidebar-right', $values['hestia_page_sidebar_layout'] );
		$this->assertSame( array( 'desktop' => 42, 'mobile' => 18 ), $values['hestia_big_title_fs'] );
		$this->assertSame( array( 'desktop' => array( 'desktop_vertical' => 15, 'desktop_horizontal' => 33 ) ), $values['hestia_button_padding_dimensions'] );
		$this->assertSame( array( 'hestia_features' => 20, 'hestia_about' => 10 ), $values['sections_order'] );
		$this->assertSame( array( 'latin', 'latin-ext' ), $values['hestia_font_subsets'] );
		$this->assertSame( 1, $values['hestia_general_layout'] );
		$this->assertSame( array(), $settings['theme_settings']['text_settings'] );
	}

	public function test_hestia_text_is_reported_by_size_only() {
		update_option(
			'theme_mods_hestia',
			array(
				'hestia_general_credits'  => 'Built by Acme Studio',
				'hestia_features_content' => '[{"title":"Fast delivery"},{"title":"Fair prices"}]',
				'hestia_unknown_setting'  => 'plain',
			)
		);
		$this->activate( 'hestia', 'hestia' );

		$settings = $this->settings( 'hestia' );
		$theme    = $settings['theme_settings'];

		$this->assertSame( array( 'length' => 20 ), $theme['text_settings']['hestia_general_credits'] );
		$this->assertSame( array( 'length' => 51, 'items' => 2 ), $theme['text_settings']['hestia_features_content'] );
		// a name nobody audited is never shown, whatever it holds
		$this->assertSame( array( 'length' => 5 ), $theme['text_settings']['hestia_unknown_setting'] );
		$this->assertSame( array(), $theme['values'] );
		$json = wp_json_encode( $settings );
		$this->assertStringNotContainsString( 'Acme', $json );
		$this->assertStringNotContainsString( 'Fast delivery', $json );
	}

	public function test_a_listed_name_that_holds_text_does_not_show_it() {
		$mods = array(
			'hestia_big_title_hide'            => 'Alice',
			'hestia_top_bar_text_color'        => 'alice',
			'hestia_blog_items'                => 'Alice',
			'hestia_big_title_fs'              => '{"Alice":42}',
			'hestia_shop_items'                => '{"desktop":"Alice"}',
			'hestia_button_padding_dimensions' => '{"desktop":"{\\"desktop_vertical\\":\\"{\\\\\\"desktop\\\\\\":1}\\"}"}',
			'hestia_portfolio_items'           => array_fill_keys( array_map( 'strval', range( 1, 51 ) ), 1 ),
			'hestia_page_sidebar_layout'       => 'Call Alice on 555 0100',
			'hestia_font_subsets'              => array( 'Alice Smith' ),
			'sections_order'                   => '{"Alice Smith":1}',
			'hestia_blog_sidebar_layout'       => range( 1, 51 ),
		);
		update_option( 'theme_mods_hestia', $mods );
		$this->activate( 'hestia', 'hestia' );

		$settings = $this->settings( 'hestia' );

		$this->assertSame( array(), $settings['theme_settings']['values'] );
		$names = array_keys( $mods );
		sort( $names );
		$this->assertSame( $names, array_keys( $settings['theme_settings']['text_settings'] ) );
		$this->assertSame( array( 'length' => 5 ), $settings['theme_settings']['text_settings']['hestia_big_title_hide'] );
		$this->assertStringNotContainsStringIgnoringCase( 'alice', wp_json_encode( $settings['theme_settings'] ) );
	}

	public function test_hestia_contact_people_and_markup_settings_are_named_only() {
		$withheld = array(
			'hestia_contact_form_shortcode' => '[form to="owner@example.com"]',
			'hestia_contact_content_new'    => '12 High Street, 555 0100',
			'hestia_page_editor'            => '<p>About us</p>',
			'hestia_team_content'           => '[{"title":"Jane Doe"}]',
			'hestia_testimonials_content'   => '[{"title":"John Roe"}]',
			'hestia_shop_shortcode'         => '[products]',
			'hestia_cart_custom_icon'       => '<svg></svg>',
			'hestia_mobile_menu_icon'       => '<svg></svg>',
			'hestia_authors_on_blog'        => '["Jane Doe"]',
		);
		update_option( 'theme_mods_hestia', $withheld );
		$this->activate( 'hestia', 'hestia' );

		$settings = $this->settings( 'hestia' );

		$names = array_keys( $withheld );
		sort( $names );
		$this->assertSame( $names, $settings['customizer_settings_set'] );
		$this->assertSame( array(), $settings['theme_settings']['values'] );
		$this->assertSame( array(), $settings['theme_settings']['text_settings'] );
	}

	public function test_the_lists_are_capped() {
		global $wpdb;
		$stored_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE 'theme\\_mods\\_%'" );
		$mods          = array();
		for ( $i = 0; $i <= TI_Parrot_Theme_Settings::MAX_VALUES; $i++ ) {
			$mods[ sprintf( 'hestia_s%03d_hide', $i ) ] = true;
		}
		for ( $i = 0; $i <= TI_Parrot_Theme_Settings::MAX_VALUES; $i++ ) {
			$mods[ sprintf( 'hestia_t%03d_title', $i ) ] = 'x';
		}
		for ( $i = 0; $i <= TI_Parrot_Theme_Settings::MAX_LOCATIONS; $i++ ) {
			$mods['nav_menu_locations'][ 'location-' . $i ] = 0;
		}
		update_option( 'theme_mods_zz-top', $mods );
		for ( $i = 0; $i <= TI_Parrot_Theme_Settings::MAX_SETS; $i++ ) {
			update_option( sprintf( 'theme_mods_other-%02d', $i ), array( 'a' => 1 ) );
		}
		$this->activate( 'zz-top', 'hestia' );

		$settings = $this->settings( 'hestia' );
		$theme    = $settings['theme_settings'];

		$this->assertCount( TI_Parrot_Theme_Settings::MAX_VALUES, $theme['values'] );
		// the switch that did not fit comes first; the rest is cut at the cap
		$this->assertCount( TI_Parrot_Theme_Settings::MAX_VALUES, $theme['text_settings'] );
		$this->assertSame( 'hestia_s300_hide', key( $theme['text_settings'] ) );
		// the active set is kept, whatever its place in the alphabet
		$this->assertCount( TI_Parrot_Theme_Settings::MAX_SETS, $theme['stored_sets'] );
		$this->assertSame( 'zz-top', $theme['stored_sets'][0]['stylesheet'] );
		$this->assertTrue( $theme['stored_sets'][0]['active'] );
		$this->assertSame( $stored_before + TI_Parrot_Theme_Settings::MAX_SETS + 2, $theme['stored_sets_total'] );
		$this->assertCount( TI_Parrot_Theme_Settings::MAX_LOCATIONS, $theme['menu_locations'] );
	}

	public function test_neve_values_are_not_shown() {
		update_option( 'theme_mods_neve', array( 'neve_blog_items' => 6, 'accent_color' => '#fff' ) );
		$this->activate( 'neve', 'neve' );

		$settings = $this->settings( 'neve' );

		$this->assertArrayNotHasKey( 'values', $settings['theme_settings'] );
		$this->assertArrayNotHasKey( 'text_settings', $settings['theme_settings'] );
		$this->assertSame( array( 'accent_color', 'neve_blog_items' ), $settings['customizer_settings_set'] );
	}

	public function test_menu_locations_report_assignment_and_item_count() {
		register_nav_menus(
			array(
				'primary' => 'Primary',
				'footer'  => 'Footer',
			)
		);
		$menu_id = wp_create_nav_menu( 'Main' );
		wp_update_nav_menu_item( $menu_id, 0, array( 'menu-item-title' => 'One', 'menu-item-url' => 'https://example.org/one', 'menu-item-status' => 'publish' ) );
		wp_update_nav_menu_item( $menu_id, 0, array( 'menu-item-title' => 'Two', 'menu-item-url' => 'https://example.org/two', 'menu-item-status' => 'publish' ) );
		$deleted = wp_create_nav_menu( 'Gone' );
		wp_delete_nav_menu( $deleted );
		update_option(
			'theme_mods_hestia-pro',
			array(
				'nav_menu_locations' => array(
					'primary'      => $menu_id,
					'top-bar-menu' => $deleted,
				),
			)
		);
		$this->activate( 'hestia-pro', 'hestia-pro' );

		$settings  = $this->settings( 'hestia' );
		$locations = $settings['theme_settings']['menu_locations'];

		$this->assertSame(
			array( 'location' => 'primary', 'registered' => true, 'assigned' => true, 'menu_exists' => true, 'items' => 2 ),
			$this->location( $locations, 'primary' )
		);
		$this->assertSame(
			array( 'location' => 'footer', 'registered' => true, 'assigned' => false, 'menu_exists' => false, 'items' => 0 ),
			$this->location( $locations, 'footer' )
		);
		// a location stored for another theme, pointing at a deleted menu
		$this->assertSame(
			array( 'location' => 'top-bar-menu', 'registered' => false, 'assigned' => true, 'menu_exists' => false, 'items' => 0 ),
			$this->location( $locations, 'top-bar-menu' )
		);
		$this->assertStringNotContainsString( 'example.org', wp_json_encode( $settings ) );
	}

	public function test_the_active_theme_with_no_stored_settings_is_still_reported() {
		update_option( 'theme_mods_hestia', array( 'hestia_navbar_sticky' => true ) );
		$this->activate( 'hestia-pro', 'hestia-pro' );

		$settings = $this->settings( 'hestia' );

		$this->assertSame( array(), $settings['customizer_settings_set'] );
		$this->assertSame( 'hestia-pro', $settings['theme_settings']['stylesheet'] );
		$this->assertSame( array( 'stylesheet' => 'hestia', 'settings' => 1, 'active' => false ), $this->set_of( $settings['theme_settings']['stored_sets'], 'hestia' ) );
	}

	public function test_nothing_in_a_realistic_answer_is_blanked_by_the_redaction() {
		update_option(
			'theme_mods_hestia-pro',
			array(
				'hestia_authors_on_blog_background' => 'https://example.org/bg.jpg',
				'hestia_features_hide'              => false,
				'hestia_general_credits'            => 'Built by Acme Studio',
			)
		);
		$this->activate( 'hestia-pro', 'hestia-pro' );

		$this->assertStringNotContainsString( '[redacted]', wp_json_encode( $this->settings( 'hestia' ) ) );
	}
}
