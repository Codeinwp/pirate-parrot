<?php

/**
 * Tests for the WP Landing Kit records under /products/wp-landing-kit.
 *
 * The posts and options are written here in the shape WP Landing Kit 1.5
 * stores them: the plugin is not loaded.
 *
 * @package     Pirate Parrot
 * @subpackage  Tests
 */
class Test_Landing_Kit extends WP_UnitTestCase {

	/**
	 * @var string
	 */
	private $agent_token;

	public function set_up() {
		parent::set_up();
		$parrot = new TI_Parrot();
		$parrot->generate_new_parrot();
		$this->agent_token = $parrot->get_agent_token();
	}

	private function request( $route ) {
		$request = new WP_REST_Request( 'GET', '/' . TI_Parrot_Agent_API::REST_NAMESPACE . $route );
		$request->set_header( 'Authorization', 'Bearer ' . $this->agent_token );

		return rest_do_request( $request );
	}

	private function product() {
		$response = $this->request( '/products/wp-landing-kit' );
		$this->assertSame( 200, $response->get_status() );

		return $response->get_data();
	}

	/**
	 * @param string               $host     Mapped host.
	 * @param array<string, mixed> $mappings Mappings keyed by mapping id, in order.
	 * @param array<string, mixed> $settings Domain settings.
	 * @param string               $status   Post status.
	 *
	 * @return int Domain post id.
	 */
	private function domain( $host, $mappings, $settings = array(), $status = 'publish' ) {
		return wp_insert_post(
			array(
				'post_type'    => 'mapped-domain',
				'post_title'   => $host,
				'post_status'  => $status,
				'post_content' => wp_slash( wp_json_encode( array( 'settings' => $settings, 'mappings' => $mappings ) ) ),
			)
		);
	}

	private function install() {
		update_option( 'wp_landing_kit_plugin_db_version', '1.5.4' );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public function stored_markers() {
		return array(
			'database version' => array( 'wp_landing_kit_plugin_db_version' ),
			'domain lookup'    => array( 'wplk-map-domains' ),
		);
	}

	/**
	 * @dataProvider stored_markers
	 */
	public function test_section_appears_once_the_plugin_stores_something( $option ) {
		$this->assertSame( 404, $this->request( '/products/wp-landing-kit' )->get_status() );
		$this->assertNotContains( 'wp-landing-kit', wp_list_pluck( $this->request( '/products' )->get_data()['products'], 'slug' ) );

		update_option( $option, 'wplk-map-domains' === $option ? array() : '1.5.4' );

		$this->assertSame( 200, $this->request( '/products/wp-landing-kit' )->get_status() );
		$this->assertContains( 'wp-landing-kit', wp_list_pluck( $this->request( '/products' )->get_data()['products'], 'slug' ) );
	}

	public function test_redirect_without_a_path_keeps_nothing_of_its_query() {
		$this->install();
		$this->domain(
			'q.example.test',
			array(
				'm1' => array( 'action' => 'redirect', 'redirect_url' => '?campaign=SECRET-CAMPAIGN', 'redirect_status' => '301' ),
			)
		);

		$data = $this->product();

		$this->assertSame( '', $data['records']['domains'][0]['mappings'][0]['redirect_url'] );
		$this->assertStringNotContainsString( 'SECRET-CAMPAIGN', wp_json_encode( $data ) );
	}

	public function test_site_with_many_long_mappings_still_answers() {
		$this->install();
		// two bytes a letter, six once encoded: a count of mappings alone does not bound the size
		$long     = str_repeat( 'я', 300 );
		$mappings = array();
		for ( $i = 0; $i < TI_Parrot_Landing_Kit::MAX_MAPPINGS; $i++ ) {
			$mappings[ 'm' . $i ] = array( 'action' => $long, 'resource_type' => 'single-' . $long, 'url_path' => $long, 'language' => $long, 'p' => '0', 'map_edd_pages' => 'yes', 'map_woo_pages' => 'yes', 'map_sub_pages' => 'yes', 'do_pagination' => 'yes' );
		}
		for ( $i = 0; $i < TI_Parrot_Landing_Kit::MAX_DOMAINS; $i++ ) {
			$this->domain( $long . $i . '.example.test', $mappings, array( 'enforced_protocol' => $long ) );
		}

		update_option( 'edd_settings', array( 'purchase_page_' . $long => self::factory()->post->create( array( 'post_type' => 'page' ) ) ) );

		$data    = $this->product();
		$domains = $data['records']['domains'];
		$this->assertSame( TI_Parrot_Landing_Kit::MAX_NAME_LENGTH, strlen( $data['records']['store_pages']['edd'][0]['setting'] ) );
		foreach ( $domains as $domain ) {
			$this->assertSame( TI_Parrot_Landing_Kit::MAX_MAPPINGS, $domain['mapping_count'] );
		}

		$this->assertCount( TI_Parrot_Landing_Kit::MAX_MAPPINGS, $domains[0]['mappings'] );
		$this->assertSame( array(), $domains[ TI_Parrot_Landing_Kit::MAX_DOMAINS - 1 ]['mappings'] );
		$this->assertLessThanOrEqual( TI_Parrot_Landing_Kit::MAX_MAPPING_BYTES, strlen( wp_json_encode( wp_list_pluck( $domains, 'mappings' ) ) ) - 2 * count( $domains ) );
		$this->assertLessThan( 200000, strlen( wp_json_encode( $data ) ) );
	}

	public function test_domain_lists_what_each_path_shows_and_the_store_pages() {
		$this->install();
		$download = self::factory()->post->create( array( 'post_type' => 'download', 'post_name' => 'course' ) );
		$landing  = self::factory()->post->create( array( 'post_type' => 'page', 'post_name' => 'offer' ) );
		$checkout = self::factory()->post->create( array( 'post_type' => 'page', 'post_name' => 'checkout-2' ) );
		$domain   = $this->domain(
			'shop.example.test',
			array(
				'm1' => array( 'mapping_id' => 'm1', 'url_path' => '', 'action' => 'map_to_resource', 'resource_type' => 'single-download', 'post_type' => 'download', 'p' => (string) $download, 'map_edd_pages' => 'yes', 'language' => 'de_DE' ),
				'm2' => array( 'mapping_id' => 'm2', 'url_path' => 'offer', 'is_regex' => 'yes', 'action' => 'map_to_resource', 'resource_type' => 'single-page', 'page_id' => (string) $landing, 'map_sub_pages' => 'yes' ),
				'm3' => array( 'mapping_id' => 'm3', 'action' => 'redirect', 'redirect_url' => 'https://example.test/sale?coupon=SECRET-COUPON', 'redirect_status' => '302' ),
			),
			array( 'enforced_protocol' => 'https', 'skip_links_replacement' => 'yes' )
		);
		update_post_meta( $domain, '_wplk_gtm_script', '<script>track("PRIVATE-ID")</script>' );
		update_post_meta( $domain, 'wplk_status', array( 'connected' => true, 'date' => gmmktime( 9, 30, 0, 12, 20, 2026 ) ) );
		update_option( 'wplk-map-domains', array( $domain => 'shop.example.test' ) );
		update_option( 'edd_settings', array( 'purchase_page' => $checkout, 'success_page' => '', 'gateways' => array( 'stripe' => 1 ), 'test_mode' => '1' ) );
		update_option( 'woocommerce_checkout_page_id', $checkout );

		$data    = $this->product();
		$records = $data['records'];
		$mapped  = $records['domains'][0];

		$this->assertSame( 1, $records['domain_count'] );
		$this->assertSame( 'shop.example.test', $mapped['host'] );
		$this->assertSame( 'publish', $mapped['status'] );
		$this->assertTrue( $mapped['served'] );
		$this->assertTrue( $mapped['mappings_readable'] );
		$this->assertSame( 'https', $mapped['enforced_protocol'] );
		$this->assertTrue( $mapped['links_kept'] );
		$this->assertFalse( $mapped['menu_links_kept'] );
		$this->assertSame( 'set', $mapped['tracking_script'] );
		$this->assertSame( array( 'connected' => true, 'checked' => '2026-12-20 09:30:00' ), $mapped['connection_check'] );
		$this->assertSame( 3, $mapped['mapping_count'] );

		$this->assertSame(
			array(
				'role'          => 'root',
				'url_path'      => '',
				'is_regex'      => false,
				'action'        => 'map_to_resource',
				'language'      => 'de_DE',
				'resource_type' => 'single-download',
				'target'        => array( 'id' => $download, 'post_type' => 'download', 'slug' => 'course', 'status' => 'publish' ),
				'options_on'    => array( 'map_edd_pages' ),
			),
			$mapped['mappings'][0]
		);
		$this->assertSame( 'path', $mapped['mappings'][1]['role'] );
		$this->assertSame( 'offer', $mapped['mappings'][1]['url_path'] );
		$this->assertTrue( $mapped['mappings'][1]['is_regex'] );
		$this->assertSame( 'offer', $mapped['mappings'][1]['target']['slug'] );
		$this->assertSame( array( 'map_sub_pages' ), $mapped['mappings'][1]['options_on'] );
		$this->assertSame(
			array( 'role' => 'fallback', 'url_path' => '', 'is_regex' => false, 'action' => 'redirect', 'redirect_url' => 'https://example.test/sale', 'redirect_status' => '302' ),
			$mapped['mappings'][2]
		);

		$page = array( 'id' => $checkout, 'post_type' => 'page', 'slug' => 'checkout-2', 'status' => 'publish' );
		$this->assertSame(
			array(
				'edd'         => array( array( 'setting' => 'purchase_page' ) + $page ),
				'woocommerce' => array( array( 'setting' => 'checkout' ) + $page ),
			),
			$records['store_pages']
		);

		$json = wp_json_encode( $data );
		$this->assertStringNotContainsString( 'PRIVATE-ID', $json );
		$this->assertStringNotContainsString( 'SECRET-COUPON', $json );
		$this->assertStringNotContainsString( '[redacted]', $json );
	}

	public function test_settings_and_licence_state_are_read_without_the_licence() {
		$this->install();
		update_option(
			'wp_landing_kit_plugin_settings',
			array( 'mappable_post_types' => array( 'page', 'download' ), 'redirect_mapped_urls_to_domain' => false, 'license_key' => 'WPLK-LICENCE-1234' )
		);
		// the product SDK stores the licence row as an object
		update_option( 'wp_landing_kit_license_data', (object) array( 'license' => 'expired', 'key' => 'WPLK-LICENCE-1234', 'plan' => 2, 'is_expired' => 'yes' ) );

		$data    = $this->product();
		$options = $data['settings']['options'];

		$this->assertSame( array( 'page', 'download' ), $options['wp_landing_kit_plugin_settings']['mappable_post_types'] );
		$this->assertFalse( $options['wp_landing_kit_plugin_settings']['redirect_mapped_urls_to_domain'] );
		$this->assertSame( array( 'license' => 'expired', 'plan' => 2, 'is_expired' => 'yes' ), $options['wp_landing_kit_license_data'] );
		$this->assertStringNotContainsString( 'WPLK-LICENCE-1234', wp_json_encode( $data ) );
		$this->assertStringNotContainsString( '[redacted]', wp_json_encode( $data ) );
	}

	public function test_inactive_unserved_and_unreadable_domains_are_told_apart() {
		$this->install();
		$draft  = $this->domain( 'old.example.test', array( 'm1' => array( 'action' => 'map_to_resource', 'resource_type' => 'single-page', 'page_id' => '0' ) ), array(), 'draft' );
		$broken = wp_insert_post( array( 'post_type' => 'mapped-domain', 'post_title' => 'new.example.test', 'post_status' => 'publish', 'post_content' => 'not json' ) );
		$gone   = $this->domain( 'gone.example.test', array( 'm1' => array( 'action' => 'map_to_resource', 'resource_type' => 'single-page', 'page_id' => '987654' ) ) );
		wp_trash_post( $this->domain( 'trashed.example.test', array() ) );
		update_option( 'wplk-map-domains', array( $gone => 'gone.example.test' ) );

		$records = $this->product()['records'];
		$domains = array();
		foreach ( $records['domains'] as $domain ) {
			$domains[ $domain['id'] ] = $domain;
		}

		$this->assertSame( 3, $records['domain_count'] );
		$this->assertSame( array( $draft, $broken, $gone ), array_keys( $domains ) );

		$this->assertSame( 'draft', $domains[ $draft ]['status'] );
		$this->assertFalse( $domains[ $draft ]['served'] );
		$this->assertSame( 'none', $domains[ $draft ]['mappings'][0]['target']['status'] );
		$this->assertSame( 'not_set', $domains[ $draft ]['tracking_script'] );
		$this->assertNull( $domains[ $draft ]['connection_check'] );

		$this->assertFalse( $domains[ $broken ]['mappings_readable'] );
		$this->assertFalse( $domains[ $broken ]['served'] );
		$this->assertSame( array(), $domains[ $broken ]['mappings'] );

		$this->assertTrue( $domains[ $gone ]['served'] );
		$this->assertSame( array( 'id' => 987654, 'post_type' => null, 'slug' => null, 'status' => 'missing' ), $domains[ $gone ]['mappings'][0]['target'] );
	}

	public function test_archive_term_and_vendor_targets() {
		$this->install();
		$term = self::factory()->term->create( array( 'taxonomy' => 'category', 'slug' => 'guides' ) );
		$this->domain(
			'docs.example.test',
			array(
				'm1' => array( 'action' => 'map_to_resource', 'resource_type' => 'post-type-archive', 'post_type' => 'download', 'do_pagination' => 'yes' ),
				'm2' => array( 'action' => 'map_to_resource', 'resource_type' => 'taxonomy-term-archive', 'url_path' => 'guides', 'taxonomy' => 'category', 'term_id' => (string) $term ),
				'm3' => array( 'action' => 'map_to_resource', 'resource_type' => 'dokan-store', 'url_path' => 'store', 'vendor' => '7' ),
				'm4' => array( 'action' => 'map_to_resource', 'resource_type' => 'something-new', 'url_path' => 'x' ),
				'm5' => array( 'action' => 'redirect', 'redirect_url' => '/', 'redirect_status' => '302' ),
			)
		);

		$mappings = $this->product()['records']['domains'][0]['mappings'];

		$this->assertSame( array( 'post_type' => 'download' ), $mappings[0]['target'] );
		$this->assertSame( array( 'do_pagination' ), $mappings[0]['options_on'] );
		$this->assertSame( array( 'taxonomy' => 'category', 'term_id' => $term, 'slug' => 'guides' ), $mappings[1]['target'] );
		$this->assertSame( array( 'vendor_id' => 7 ), $mappings[2]['target'] );
		$this->assertNull( $mappings[3]['target'] );
		$this->assertSame( array( 'root', 'path', 'path', 'path', 'fallback' ), wp_list_pluck( $mappings, 'role' ) );
	}

	public function test_long_mapping_list_is_cut_but_keeps_its_fallback() {
		$this->install();
		$mappings = array();
		for ( $i = 0; $i < TI_Parrot_Landing_Kit::MAX_MAPPINGS + 5; $i++ ) {
			$mappings[ 'm' . $i ] = array( 'action' => 'map_to_resource', 'resource_type' => 'single-page', 'url_path' => 'p' . $i, 'page_id' => '0' );
		}
		$mappings['last'] = array( 'action' => 'redirect', 'redirect_url' => '/', 'redirect_status' => '301' );
		$this->domain( 'big.example.test', $mappings );

		$domain = $this->product()['records']['domains'][0];

		$this->assertSame( TI_Parrot_Landing_Kit::MAX_MAPPINGS + 6, $domain['mapping_count'] );
		$this->assertCount( TI_Parrot_Landing_Kit::MAX_MAPPINGS, $domain['mappings'] );
		$this->assertSame( 'fallback', $domain['mappings'][ TI_Parrot_Landing_Kit::MAX_MAPPINGS - 1 ]['role'] );
		$this->assertSame( 'p' . ( TI_Parrot_Landing_Kit::MAX_MAPPINGS - 2 ), $domain['mappings'][ TI_Parrot_Landing_Kit::MAX_MAPPINGS - 2 ]['url_path'] );
	}

	public function test_domain_list_is_capped_and_the_full_count_is_kept() {
		$this->install();
		for ( $i = 0; $i < TI_Parrot_Landing_Kit::MAX_DOMAINS + 2; $i++ ) {
			$this->domain( 'd' . $i . '.example.test', array() );
		}

		$records = $this->product()['records'];

		$this->assertSame( TI_Parrot_Landing_Kit::MAX_DOMAINS + 2, $records['domain_count'] );
		$this->assertCount( TI_Parrot_Landing_Kit::MAX_DOMAINS, $records['domains'] );
	}
}
