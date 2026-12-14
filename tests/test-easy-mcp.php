<?php

/**
 * Tests for the Easy MCP AI records under /products/easy-mcp-ai and for the
 * server facts of the site section.
 *
 * The tables are created here with the columns Easy MCP AI 2.5.2 creates:
 * the product itself is never loaded.
 *
 * @package     Pirate Parrot
 * @subpackage  Tests
 */
class Test_Easy_Mcp extends WP_UnitTestCase {

	/**
	 * @var TI_Parrot
	 */
	private $parrot;

	/**
	 * @var string
	 */
	private $agent_token;

	/**
	 * $_SERVER as it was before a test changed it.
	 *
	 * @var array
	 */
	private $server;

	public function set_up() {
		parent::set_up();
		$this->server = $_SERVER;
		$this->parrot = new TI_Parrot();
		$this->parrot->generate_new_parrot();
		$this->agent_token = $this->parrot->get_agent_token();
	}

	public function tear_down() {
		global $wpdb;
		$_SERVER = $this->server;
		foreach ( array( 'tokens', 'audit_log', 'oauth_clients', 'oauth_consents', 'oauth_access_tokens' ) as $suffix ) {
			$wpdb->query( 'DROP TABLE IF EXISTS `' . $wpdb->prefix . 'easy_mcp_ai_' . $suffix . '`' );
		}
		parent::tear_down();
	}

	private function request( $route, $headers = null ) {
		$request = new WP_REST_Request( 'GET', '/' . TI_Parrot_Agent_API::REST_NAMESPACE . $route );
		if ( null === $headers ) {
			$headers = array( 'Authorization' => 'Bearer ' . $this->agent_token );
		}
		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}

		return rest_do_request( $request );
	}

	private function product() {
		$response = $this->request( '/products/easy-mcp-ai' );
		$this->assertSame( 200, $response->get_status() );

		return $response->get_data();
	}

	private function create_table( $suffix, $columns ) {
		global $wpdb;
		$wpdb->query( 'CREATE TABLE `' . $wpdb->prefix . 'easy_mcp_ai_' . $suffix . '` ( id bigint(20) unsigned NOT NULL AUTO_INCREMENT, ' . $columns . ', PRIMARY KEY (id) )' );
	}

	private function create_audit_table() {
		$this->create_table(
			'audit_log',
			'token_id bigint(20) unsigned NOT NULL, tool_name varchar(255) NOT NULL, arguments longtext DEFAULT NULL,
			result_status varchar(20) NOT NULL, ip_address varchar(45) DEFAULT NULL, auth_source varchar(16) DEFAULT NULL,
			wp_user_id bigint(20) unsigned DEFAULT NULL, oauth_client_id varchar(191) DEFAULT NULL,
			duration_ms int(10) unsigned DEFAULT NULL, error_message text DEFAULT NULL, created_at datetime NOT NULL'
		);
	}

	private function log( $row ) {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'easy_mcp_ai_audit_log',
			$row + array(
				'token_id'      => 0,
				'result_status' => 'success',
				'created_at'    => gmdate( 'Y-m-d H:i:s' ),
			)
		);
	}

	public function test_section_appears_once_easy_mcp_has_set_itself_up_even_without_its_tables() {
		$manifest = $this->request( '/manifest' )->get_data();
		$this->assertNotContains( 'easy-mcp-ai', wp_list_pluck( $manifest['sections'], 'slug' ) );
		$this->assertSame( 404, $this->request( '/products/easy-mcp-ai' )->get_status() );

		update_option( 'easy_mcp_ai_db_version', '2.1.0' );

		$manifest = $this->request( '/manifest' )->get_data();
		$this->assertContains( 'easy-mcp-ai', wp_list_pluck( $manifest['sections'], 'slug' ) );
		$index = $this->request( '/products' )->get_data();
		$this->assertContains( 'easy-mcp-ai', wp_list_pluck( $index['products'], 'slug' ) );

		$data = $this->product();
		$this->assertSame( '2.1.0', $data['settings']['options']['version_at_last_setup'] );
		$this->assertNull( $data['records']['diagnostics'] );
		$this->assertSame( array( 'total' => 0, 'rows' => array() ), $data['records']['connections']['clients'] );
		$this->assertSame( array(), $data['records']['activity']['failures'] );
		$this->assertSame( array(), $data['records']['activity']['recent'] );
	}

	public function test_settings_use_names_the_redaction_keeps_and_never_read_credentials() {
		update_option( 'easy_mcp_ai_db_version', '2.5.2' );
		update_option( 'easy_mcp_ai_rate_limit_per_minute', 60 );
		update_option( 'easy_mcp_ai_oauth_dcr_enabled', '1' );
		update_option( 'easy_mcp_ai_oauth_access_token_ttl', 3600 );
		update_option( 'easy_mcp_ai_oauth_min_capability', 'publish_posts' );
		update_option( 'easy_mcp_ai_disabled_tools', array( 'wp_delete_post', 'wp_run_cli' ) );
		update_option( 'easy_mcp_ai_ip_whitelist', array( '198.51.100.7', '198.51.100.8' ) );
		update_option( 'easy_mcp_ai_ga_service_account_json', 'ENCRYPTED-GOOGLE-ACCOUNT' );

		$data    = $this->product();
		$options = $data['settings']['options'];

		$this->assertSame( 60, $options['rate_limit_per_minute'] );
		$this->assertSame( '1', $options['dynamic_registration_enabled'] );
		$this->assertSame( 3600, $options['access_lifetime'] );
		$this->assertSame( 'publish_posts', $options['min_capability_to_connect'] );
		$this->assertSame( array( 'wp_delete_post', 'wp_run_cli' ), $options['disabled_tools'] );
		$this->assertSame( 2, $options['ip_allowlist_entries'] );
		// a value never stored is left to the product default
		$this->assertArrayNotHasKey( 'paused', $options );

		$json = wp_json_encode( $data );
		$this->assertStringNotContainsString( '198.51.100', $json );
		$this->assertStringNotContainsString( 'ENCRYPTED-GOOGLE-ACCOUNT', $json );
		$this->assertStringNotContainsString( '[redacted]', $json );
	}

	public function test_diagnostics_withhold_the_details_the_product_itself_withholds() {
		update_option( 'easy_mcp_ai_db_version', '2.5.2' );
		update_option(
			'easy_mcp_ai_diagnostics_last_run',
			array(
				'generated_at' => 1794000000,
				'results'      => array(
					array( 'id' => 'e3', 'status' => 'WARN', 'label' => 'REST API authentication unmodified', 'detail' => 'Another plugin filters REST authentication.', 'fix' => 'Check the named callback.', 'evidence' => array( 'user' => 'evidence-of-jane' ) ),
					array( 'id' => 'a2', 'status' => 'PASS', 'label' => 'PHP server interface', 'detail' => str_repeat( 'd', 700 ) ),
					array( 'id' => 'd1', 'status' => 'PASS', 'label' => 'Every API token can see tools', 'detail' => 'Token of user jane sees 12 tools.', 'fix' => 'Ask jane.' ),
					array( 'id' => 'z9', 'status' => 'FAIL', 'label' => 'A check added after this allowlist', 'detail' => 'Names the user bob.' ),
					'not-a-row',
				),
			)
		);

		$data        = $this->product();
		$diagnostics = $data['records']['diagnostics'];
		$checks      = $diagnostics['checks'];

		$this->assertSame( gmdate( 'c', 1794000000 ), $diagnostics['generated_at'] );
		$this->assertFalse( $diagnostics['invalidated'] );
		$this->assertSame( array( 'WARN' => 1, 'PASS' => 2, 'FAIL' => 1 ), $diagnostics['summary'] );
		$this->assertSame(
			array( 'id' => 'e3', 'status' => 'WARN', 'label' => 'REST API authentication unmodified', 'detail' => 'Another plugin filters REST authentication.', 'fix' => 'Check the named callback.' ),
			$checks[0]
		);
		$this->assertSame( str_repeat( 'd', TI_Parrot_Easy_MCP::MAX_DETAIL_LENGTH ) . '… [trimmed, 700 chars]', $checks[1]['detail'] );
		$this->assertSame( array( 'id' => 'd1', 'status' => 'PASS', 'label' => 'Every API token can see tools', 'detail_withheld' => true ), $checks[2] );
		$this->assertSame( array( 'id' => 'z9', 'status' => 'FAIL', 'label' => 'A check added after this allowlist', 'detail_withheld' => true ), $checks[3] );
		$this->assertCount( 4, $checks );

		$json = wp_json_encode( $data );
		$this->assertStringNotContainsString( 'jane', $json );
		$this->assertStringNotContainsString( 'bob', $json );
	}

	public function test_diagnostics_report_is_invalidated_after_the_product_invalidated_it() {
		update_option( 'easy_mcp_ai_db_version', '2.5.2' );
		$results = array( array( 'id' => 'a1', 'status' => 'PASS', 'label' => 'Login credentials reach WordPress' ) );

		update_option( 'easy_mcp_ai_diagnostics_last_run', array( 'generated_at' => 1794000000, 'invalidated_at' => 1794000500, 'results' => $results ) );
		$data = $this->product();
		$this->assertTrue( $data['records']['diagnostics']['invalidated'] );

		update_option( 'easy_mcp_ai_diagnostics_last_run', array( 'generated_at' => 0, 'results' => $results ) );
		$data = $this->product();
		$this->assertTrue( $data['records']['diagnostics']['invalidated'] );
		$this->assertSame( '', $data['records']['diagnostics']['generated_at'] );
	}

	public function test_connections_never_select_hashes_or_credential_names_and_show_hosts_only() {
		global $wpdb;
		update_option( 'easy_mcp_ai_db_version', '2.5.2' );
		$this->create_table( 'tokens', 'name varchar(255) NOT NULL, token_hash varchar(64) NOT NULL, token_prefix varchar(14) NOT NULL, allowed_tools longtext NOT NULL, wp_user_id bigint(20) unsigned NOT NULL, site_host_hash varchar(64) DEFAULT NULL, last_used_at datetime DEFAULT NULL, expires_at datetime DEFAULT NULL, is_active tinyint(1) NOT NULL DEFAULT 1, unattended tinyint(1) NOT NULL DEFAULT 0, created_at datetime NOT NULL' );
		$this->create_table( 'oauth_clients', 'client_id varchar(64) NOT NULL, client_name varchar(255) NOT NULL, redirect_uris longtext NOT NULL, grant_types varchar(255) NOT NULL, scope varchar(255) NOT NULL, software_id varchar(255) DEFAULT NULL, client_secret_hash char(64) DEFAULT NULL, token_endpoint_auth_method varchar(32) NOT NULL, metadata_url varchar(1024) DEFAULT NULL, created_at datetime NOT NULL, created_by_ip varchar(45) NOT NULL, is_active tinyint(1) NOT NULL DEFAULT 1' );
		$this->create_table( 'oauth_consents', 'wp_user_id bigint(20) unsigned NOT NULL, client_id varchar(64) NOT NULL, scope text NOT NULL, role_limit text DEFAULT NULL, ends_at datetime DEFAULT NULL, granted_at datetime NOT NULL, updated_at datetime DEFAULT NULL' );
		$this->create_table( 'oauth_access_tokens', 'token_hash char(64) NOT NULL, refresh_hash char(64) DEFAULT NULL, client_id varchar(64) NOT NULL, wp_user_id bigint(20) unsigned NOT NULL, resource text NOT NULL, scope text NOT NULL, expires_at datetime NOT NULL, refresh_expires_at datetime DEFAULT NULL, is_active tinyint(1) NOT NULL DEFAULT 1, created_at datetime NOT NULL, last_used_at datetime DEFAULT NULL' );

		$wpdb->insert( $wpdb->prefix . 'easy_mcp_ai_tokens', array( 'name' => 'NAME-OF-JANE-CREDENTIAL', 'token_hash' => 'HASH-OF-API-CREDENTIAL', 'token_prefix' => 'wpmcp_PREFIX', 'allowed_tools' => '[]', 'wp_user_id' => 7, 'site_host_hash' => 'HASH-OF-HOST', 'created_at' => '2026-11-30 10:00:00' ) );
		$wpdb->insert( $wpdb->prefix . 'easy_mcp_ai_oauth_clients', array( 'client_id' => 'client-abc', 'client_name' => 'Claude', 'redirect_uris' => wp_json_encode( array( 'https://claude.ai/api/mcp/auth_callback?state=PRIVATE-STATE', 'https://claude.ai/other', 'https://198.51.100.77/callback', 'http://[2001:db8:85a3::8a2e:370:7334]:8080/cb' ) ), 'grant_types' => 'authorization_code refresh_token', 'scope' => 'mcp:read', 'client_secret_hash' => 'HASH-OF-CLIENT-SECRET', 'token_endpoint_auth_method' => 'none', 'metadata_url' => 'https://claude.ai/oauth/mcp-oauth-client-metadata', 'created_at' => '2026-11-30 09:00:00', 'created_by_ip' => '203.0.113.99' ) );
		$wpdb->insert( $wpdb->prefix . 'easy_mcp_ai_oauth_consents', array( 'wp_user_id' => 7, 'client_id' => 'client-abc', 'scope' => str_repeat( 'mcp:abilities:rank_math ', 60 ), 'granted_at' => '2026-11-30 09:05:00' ) );
		$wpdb->insert( $wpdb->prefix . 'easy_mcp_ai_oauth_access_tokens', array( 'token_hash' => 'HASH-OF-ACCESS', 'refresh_hash' => 'HASH-OF-REFRESH', 'client_id' => 'client-abc', 'wp_user_id' => 7, 'resource' => 'https://RESOURCE-USER:RESOURCE-PASS@example.org:8443/wp-json/easy-mcp-ai/v1/mcp?session=RESOURCE-QUERY#RESOURCE-FRAGMENT', 'scope' => 'mcp:read', 'expires_at' => '2026-11-30 10:05:00', 'created_at' => '2026-11-30 09:05:00' ) );

		$data        = $this->product();
		$connections = $data['records']['connections'];

		$this->assertSame( 1, $connections['api_access']['total'] );
		$this->assertSame(
			array( 'id' => '1', 'user_id' => '7', 'is_active' => '1', 'unattended' => '0', 'created_at' => '2026-11-30 10:00:00', 'bound_to_site_address' => '1' ),
			$connections['api_access']['rows'][0]
		);
		$client = $connections['clients']['rows'][0];
		$this->assertSame( 'none', $client['sign_in_method'] );
		$this->assertSame( '1', $client['confidential'] );
		$this->assertSame( array( 'claude.ai', '198.51.100.x', '2001:db8:85a3::/48' ), $client['redirect_hosts'] );
		$this->assertSame( 'claude.ai', $client['metadata_host'] );
		$this->assertSame( 'client-abc', $connections['grants']['rows'][0]['client_id'] );
		$this->assertStringContainsString( '[trimmed, 1440 chars]', $connections['grants']['rows'][0]['scope'] );
		$this->assertSame( 'example.org', $connections['access']['rows'][0]['resource_host'] );
		$this->assertArrayNotHasKey( 'resource', $connections['access']['rows'][0] );

		$json = wp_json_encode( $data );
		foreach ( array( 'HASH-OF', 'wpmcp_PREFIX', 'NAME-OF-JANE', 'PRIVATE-STATE', 'RESOURCE-', '203.0.113.99', '198.51.100.77', '370:7334', '[redacted]' ) as $leak ) {
			$this->assertStringNotContainsString( $leak, $json );
		}
	}

	public function test_connection_lists_are_capped_and_report_their_total() {
		global $wpdb;
		update_option( 'easy_mcp_ai_db_version', '2.5.2' );
		$this->create_table( 'oauth_consents', 'wp_user_id bigint(20) unsigned NOT NULL, client_id varchar(64) NOT NULL, scope text NOT NULL, granted_at datetime NOT NULL' );
		for ( $i = 1; $i <= TI_Parrot_Easy_MCP::MAX_CONNECTION_ROWS + 3; $i++ ) {
			$wpdb->insert( $wpdb->prefix . 'easy_mcp_ai_oauth_consents', array( 'wp_user_id' => $i, 'client_id' => 'c' . $i, 'scope' => 'mcp:read', 'granted_at' => '2026-11-30 09:05:00' ) );
		}

		$data   = $this->product();
		$grants = $data['records']['connections']['grants'];

		$this->assertSame( TI_Parrot_Easy_MCP::MAX_CONNECTION_ROWS + 3, $grants['total'] );
		$this->assertCount( TI_Parrot_Easy_MCP::MAX_CONNECTION_ROWS, $grants['rows'] );
		// newest first
		$this->assertSame( 'c' . ( TI_Parrot_Easy_MCP::MAX_CONNECTION_ROWS + 3 ), $grants['rows'][0]['client_id'] );
	}

	public function test_redirect_hosts_are_distinct_and_capped() {
		$this->assertSame( array( '192.0.2.x' ), TI_Parrot_Easy_MCP::hosts( wp_json_encode( array( 'https://192.0.2.1./callback' ) ) ) );

		$urls = array( 'https://first.example/a', 'https://first.example/b' );
		for ( $i = 0; $i < TI_Parrot_Easy_MCP::MAX_REDIRECT_HOSTS + 2; $i++ ) {
			$urls[] = 'https://host' . $i . '.example/callback';
		}

		$hosts = TI_Parrot_Easy_MCP::hosts( wp_json_encode( $urls ) );

		$this->assertCount( TI_Parrot_Easy_MCP::MAX_REDIRECT_HOSTS, $hosts );
		$this->assertSame( array( 'first.example', 'host0.example' ), array_slice( $hosts, 0, 2 ) );
	}

	public function test_a_host_that_is_neither_an_address_nor_a_plain_name_is_withheld() {
		$this->assertSame( '', TI_Parrot_Easy_MCP::host_name( '[fe80::1234%25en0]' ) );
		// addresses in spellings PHP's validator refuses and a browser accepts
		foreach ( array( '192.0.2.001', '3221225985', '0xC0000201', '192.0x.2.1', '192.0.2.001.' ) as $address ) {
			$this->assertSame( '', TI_Parrot_Easy_MCP::host_name( $address ), $address );
		}
		$this->assertSame( 'claude.ai', TI_Parrot_Easy_MCP::host_name( 'claude.ai' ) );
		foreach ( array( '3d-print.example', 'vendor.3dtools', '3dprinter' ) as $name ) {
			$this->assertSame( $name, TI_Parrot_Easy_MCP::host_name( $name ) );
		}
		$this->assertSame( array(), TI_Parrot_Easy_MCP::sign_in_details( array( 'redirect_host' => 'https://[fe80::1234%25en0]' ) ) );
	}

	public function test_activity_lists_sign_in_failures_without_tool_arguments_or_full_addresses() {
		global $wpdb;
		update_option( 'easy_mcp_ai_db_version', '2.5.2' );
		$this->create_audit_table();
		$this->create_table( 'oauth_clients', 'client_id varchar(64) NOT NULL' );
		$wpdb->insert( $wpdb->prefix . 'easy_mcp_ai_oauth_clients', array( 'client_id' => 'client-abc' ) );
		$this->log( array( 'tool_name' => 'wp_update_post', 'arguments' => wp_json_encode( array( 'content' => 'PRIVATE-POST-BODY', 'reason' => 'TOOL-ARGUMENT' ) ), 'ip_address' => '160.79.106.160', 'auth_source' => 'oauth', 'wp_user_id' => 7, 'oauth_client_id' => 'client-abc', 'duration_ms' => 42, 'token_id' => 3 ) );
		$this->log(
			array(
				'tool_name'       => '_oauth_token',
				'arguments'       => wp_json_encode( array( 'stage' => 'token', 'grant_type' => 'authorization_code', 'error' => 'invalid_client', 'reason' => 'This client is registered as a public client.', 'client_id' => 'https://claude.ai/DETAILS-CLIENT-URL', 'redirect_host' => 'https://198.51.100.77', 'wp_user_id' => 7, 'unlisted' => 'UNLISTED-DETAIL' ) ),
				'result_status'   => 'auth_failure',
				'ip_address'      => '2001:db8:85a3::8a2e:370:7334',
				'auth_source'     => 'oauth',
				'oauth_client_id' => 'client-abc',
			)
		);
		$this->log( array( 'tool_name' => 'wp_ability_rank_math_get_top_keywords', 'arguments' => wp_json_encode( array( 'q' => 'PRIVATE-QUERY' ) ), 'result_status' => 'refused', 'error_message' => str_repeat( 'x', 400 ), 'token_id' => 3 ) );

		$data     = $this->product();
		$activity = $data['records']['activity'];

		$this->assertCount( 2, $activity['failures'] );
		$this->assertCount( 3, $activity['recent'] );
		// newest first
		$refused = $activity['failures'][0];
		$this->assertSame( 'wp_ability_rank_math_get_top_keywords', $refused['event'] );
		$this->assertSame( 'refused', $refused['status'] );
		$this->assertSame( '3', $refused['api_access_id'] );
		$this->assertStringContainsString( '[trimmed, 400 chars]', $refused['error'] );
		$this->assertArrayNotHasKey( 'sign_in_details', $refused );

		$sign_in = $activity['failures'][1];
		$this->assertSame( '_oauth_token', $sign_in['event'] );
		$this->assertSame( 'oauth', $sign_in['source'] );
		$this->assertSame( 'client-abc', $sign_in['client_id'] );
		$this->assertSame( '2001:db8:85a3::/48', $sign_in['network'] );
		$this->assertArrayNotHasKey( 'client_registered', $sign_in );
		$this->assertSame(
			array( 'stage' => 'token', 'grant_type' => 'authorization_code', 'error' => 'invalid_client', 'reason' => 'This client is registered as a public client.', 'redirect_host' => 'https://198.51.100.x' ),
			$sign_in['sign_in_details']
		);

		$call = $activity['recent'][2];
		$this->assertSame( 'wp_update_post', $call['event'] );
		$this->assertSame( '160.79.106.x', $call['network'] );
		$this->assertSame( '42', $call['duration_ms'] );

		$totals = wp_list_pluck( $activity['last_24h'], 'total', 'status' );
		ksort( $totals );
		$this->assertSame( array( 'auth_failure' => 1, 'refused' => 1, 'success' => 1 ), $totals );
		$this->assertSame( 1, preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $activity['now'] ) );

		$json = wp_json_encode( $data );
		foreach ( array( 'PRIVATE-POST-BODY', 'TOOL-ARGUMENT', 'PRIVATE-QUERY', 'UNLISTED-DETAIL', 'DETAILS-CLIENT-URL', '160.79.106.160', '198.51.100.77', '370:7334', '[redacted]' ) as $leak ) {
			$this->assertStringNotContainsString( $leak, $json );
		}
	}

	public function test_activity_withholds_a_client_id_that_is_not_registered_here() {
		global $wpdb;
		update_option( 'easy_mcp_ai_db_version', '2.5.2' );
		$this->create_audit_table();
		$this->create_table( 'oauth_clients', 'client_id varchar(64) NOT NULL' );
		$wpdb->insert( $wpdb->prefix . 'easy_mcp_ai_oauth_clients', array( 'client_id' => 'client-known' ) );
		// the token endpoint records the client id as the request sent it
		$this->log( array( 'tool_name' => '_oauth_token', 'arguments' => wp_json_encode( array( 'stage' => 'token', 'error' => 'invalid_client', 'client_id' => 'SENT-AS-CLIENT-ID' ) ), 'result_status' => 'auth_failure', 'oauth_client_id' => 'SENT-AS-CLIENT-ID' ) );
		$this->log( array( 'tool_name' => '_oauth_token', 'arguments' => wp_json_encode( array( 'stage' => 'token', 'error' => 'invalid_client', 'client_id' => '0' ) ), 'result_status' => 'auth_failure', 'oauth_client_id' => '0' ) );
		$this->log( array( 'tool_name' => '_oauth_refresh', 'arguments' => wp_json_encode( array( 'event' => 'reuse_revoked', 'chain_id' => 4, 'client_id' => 'client-known' ) ), 'result_status' => 'reuse_revoked', 'oauth_client_id' => 'client-known' ) );
		// a row from before the client column was filled
		$this->log( array( 'tool_name' => '_oauth_refresh', 'arguments' => wp_json_encode( array( 'event' => 'race_refused', 'client_id' => 'client-known' ) ), 'result_status' => 'race_refused' ) );

		$data     = $this->product();
		$failures = $data['records']['activity']['failures'];

		foreach ( array( $failures[0], $failures[1] ) as $registered ) {
			$this->assertSame( 'client-known', $registered['client_id'] );
			$this->assertArrayNotHasKey( 'client_registered', $registered );
		}
		$this->assertSame( array( 'event' => 'reuse_revoked' ), $failures[1]['sign_in_details'] );
		foreach ( array( $failures[2], $failures[3] ) as $unregistered ) {
			$this->assertArrayNotHasKey( 'client_id', $unregistered );
			$this->assertFalse( $unregistered['client_registered'] );
		}
		$this->assertStringNotContainsString( 'SENT-AS-CLIENT-ID', wp_json_encode( $data ) );
	}

	public function test_activity_makes_no_claim_about_a_client_when_the_client_table_cannot_be_read() {
		update_option( 'easy_mcp_ai_db_version', '2.5.2' );
		$this->create_audit_table();
		$this->log( array( 'tool_name' => '_oauth_token', 'result_status' => 'auth_failure', 'oauth_client_id' => 'client-abc' ) );

		$data    = $this->product();
		$failure = $data['records']['activity']['failures'][0];

		$this->assertArrayNotHasKey( 'client_id', $failure );
		$this->assertArrayNotHasKey( 'client_registered', $failure );
	}

	public function test_activity_reads_no_arguments_of_a_refused_call_to_a_made_up_tool() {
		update_option( 'easy_mcp_ai_db_version', '2.5.2' );
		$this->create_audit_table();
		// an unknown tool name is logged as the client sent it, with its arguments
		$this->log( array( 'tool_name' => '_made_up_tool', 'arguments' => wp_json_encode( array( 'reason' => 'CLIENT-SENT-REASON', 'detail' => 'CLIENT-SENT-DETAIL' ) ), 'result_status' => 'refused', 'token_id' => 3 ) );
		// the column's collation takes this for the product's _oauth_token
		$this->log( array( 'tool_name' => '_OAuth_Token', 'arguments' => wp_json_encode( array( 'reason' => 'CLIENT-SENT-REASON' ) ), 'result_status' => 'refused', 'token_id' => 3 ) );

		$data     = $this->product();
		$failures = $data['records']['activity']['failures'];

		$this->assertSame( array( '_OAuth_Token', '_made_up_tool' ), wp_list_pluck( $failures, 'event' ) );
		$this->assertArrayNotHasKey( 'sign_in_details', $failures[0] );
		$this->assertArrayNotHasKey( 'sign_in_details', $failures[1] );
		$this->assertStringNotContainsString( 'CLIENT-SENT', wp_json_encode( $data ) );
	}

	public function test_a_provider_under_the_same_slug_adds_its_data_to_the_records() {
		update_option( 'easy_mcp_ai_db_version', '2.5.2' );
		add_filter( 'pirate_parrot_register_diagnostics', array( 'Test_Easy_Mcp', 'register_easy_mcp_provider' ) );

		$data = $this->product();

		$this->assertSame( array( 'from_provider' => true ), $data['data'] );
		$this->assertArrayHasKey( 'activity', $data['records'] );
		$manifest = $this->request( '/manifest' )->get_data();
		$this->assertSame( array( 'easy-mcp-ai' ), array_values( array_intersect( wp_list_pluck( $manifest['sections'], 'slug' ), array( 'easy-mcp-ai' ) ) ) );
	}

	public static function register_easy_mcp_provider( $providers ) {
		$providers['easy-mcp-ai'] = array(
			'label'    => 'Easy MCP AI',
			'callback' => array( 'Test_Easy_Mcp', 'provide' ),
		);

		return $providers;
	}

	public static function provide() {
		return array( 'from_provider' => true );
	}

	public function test_activity_searches_failures_in_the_newest_rows_only() {
		update_option( 'easy_mcp_ai_db_version', '2.5.2' );
		$this->create_audit_table();
		$this->log( array( 'id' => 1, 'tool_name' => '_auth_failure', 'result_status' => 'auth_failure' ) );
		$this->log( array( 'id' => 2, 'tool_name' => '_auth_failure', 'result_status' => 'auth_failure' ) );
		$this->log( array( 'id' => TI_Parrot_Easy_MCP::FAILURE_SCAN_ROWS + 1, 'tool_name' => 'wp_get_posts' ) );

		$data     = $this->product();
		$failures = $data['records']['activity']['failures'];

		$this->assertSame( array( '2' ), wp_list_pluck( $failures, 'id' ) );
	}

	public function test_activity_counts_only_the_last_day() {
		update_option( 'easy_mcp_ai_db_version', '2.5.2' );
		$this->create_audit_table();
		$this->log( array( 'tool_name' => '_auth_failure', 'result_status' => 'auth_failure', 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ) ) );
		$this->log( array( 'tool_name' => '_auth_failure', 'result_status' => 'auth_failure' ) );

		$data = $this->product();

		$this->assertSame( array( array( 'status' => 'auth_failure', 'total' => 1 ) ), $data['records']['activity']['last_24h'] );
		$this->assertCount( 2, $data['records']['activity']['failures'] );
	}

	public function test_activity_reads_a_table_from_a_version_without_the_newer_columns() {
		update_option( 'easy_mcp_ai_db_version', '2.1.0' );
		$this->create_table( 'audit_log', 'token_id bigint(20) unsigned NOT NULL, tool_name varchar(255) NOT NULL, result_status varchar(20) NOT NULL, ip_address varchar(45) DEFAULT NULL, created_at datetime NOT NULL' );
		$this->log( array( 'tool_name' => '_auth_failure', 'result_status' => 'auth_failure', 'ip_address' => '203.0.113.9', 'created_at' => '2026-10-07 23:00:00' ) );

		$data = $this->product();

		$this->assertSame(
			array( array( 'id' => '1', 'created_at' => '2026-10-07 23:00:00', 'event' => '_auth_failure', 'status' => 'auth_failure', 'api_access_id' => '0', 'network' => '203.0.113.x' ) ),
			$data['records']['activity']['failures']
		);
	}

	public function test_network_keeps_the_range_and_drops_the_host() {
		$this->assertSame( '160.79.106.x', TI_Parrot_Easy_MCP::network( ' 160.79.106.160 ' ) );
		$this->assertSame( '2001:db8:0::/48', TI_Parrot_Easy_MCP::network( '2001:db8::1' ) );
		$this->assertSame( '', TI_Parrot_Easy_MCP::network( 'not-an-address' ) );
		$this->assertSame( '', TI_Parrot_Easy_MCP::network( null ) );
	}

	public function test_site_section_reports_how_the_request_reached_php() {
		$_SERVER['SERVER_SOFTWARE']             = 'Apache/2.4.69 (Unix)';
		$_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'Bearer ' . $this->agent_token;
		$_SERVER['HTTP_CF_RAY']                 = 'PRIVATE-RAY-ID';
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'], $_SERVER['HTTP_X_FORWARDED_FOR'] );

		$response = $this->request( '/site' );
		$data     = $response->get_data();

		$this->assertSame(
			array(
				'software'             => 'Apache/2.4.69 (Unix)',
				'php_sapi'             => php_sapi_name(),
				'openssl'              => OPENSSL_VERSION_TEXT,
				'bearer_header_via'    => 'REDIRECT_HTTP_AUTHORIZATION',
				'basic_login_present'  => false,
				'proxy_headers'        => array( 'HTTP_CF_RAY' ),
			),
			$data['server']
		);
		$this->assertStringNotContainsString( 'PRIVATE-RAY-ID', wp_json_encode( $data ) );
	}

	public function test_site_section_tells_a_missing_bearer_header_and_a_basic_login_in_php() {
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] );
		$_SERVER['PHP_AUTH_USER'] = '';
		$_SERVER['PHP_AUTH_PW']   = '';

		$data = $this->request( '/site', array( 'X-Parrot-Token' => $this->agent_token ) )->get_data();

		$this->assertSame( 'none', $data['server']['bearer_header_via'] );
		$this->assertTrue( $data['server']['basic_login_present'] );
	}

	public function test_site_section_reads_a_bearer_header_the_way_the_api_authenticates_one() {
		unset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] );
		$fallback = array( 'X-Parrot-Token' => $this->agent_token );

		foreach ( array( 'Basic dGVzdGVyOnB3', 'Bearer ' ) as $not_a_bearer_credential ) {
			$_SERVER['HTTP_AUTHORIZATION'] = $not_a_bearer_credential;
			$data                          = $this->request( '/site', $fallback )->get_data();
			$this->assertSame( 'none', $data['server']['bearer_header_via'], $not_a_bearer_credential );
		}

		// the same header, and no fallback: it must also authenticate
		$_SERVER['HTTP_AUTHORIZATION'] = "Bearer\t" . $this->agent_token;
		$response                      = $this->request( '/site', array( 'Authorization' => "Bearer\t" . $this->agent_token ) );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'HTTP_AUTHORIZATION', $data['server']['bearer_header_via'] );
	}
}
