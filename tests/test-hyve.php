<?php

/**
 * Tests for the Hyve records under /products/hyve-lite.
 *
 * The options, post meta and the chunk table are written here in the
 * shape Hyve Lite 2.0 stores them: the plugin is not loaded.
 *
 * @package     Pirate Parrot
 * @subpackage  Tests
 */
class Test_Hyve extends WP_UnitTestCase {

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

	public function tear_down() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . $wpdb->prefix . 'hyve`' );
		delete_transient( 'hyve_connect_stats' );
		parent::tear_down();
	}

	private function request( $route ) {
		$request = new WP_REST_Request( 'GET', '/' . TI_Parrot_Agent_API::REST_NAMESPACE . $route );
		$request->set_header( 'Authorization', 'Bearer ' . $this->agent_token );

		return rest_do_request( $request );
	}

	private function product() {
		$response = $this->request( '/products/hyve-lite' );
		$this->assertSame( 200, $response->get_status() );

		return $response->get_data();
	}

	/**
	 * @param bool                       $with_store Whether the table has the column a later Hyve added.
	 * @param array<int, array<string>>  $rows       Status and store of each chunk.
	 */
	private function chunk_table( $with_store, $rows ) {
		global $wpdb;

		$wpdb->query( 'CREATE TABLE `' . $wpdb->prefix . 'hyve` ( id bigint(20) NOT NULL AUTO_INCREMENT, post_content longtext, post_status varchar(255) NOT NULL DEFAULT "scheduled"' . ( $with_store ? ', storage varchar(255) NOT NULL DEFAULT "WordPress"' : '' ) . ', PRIMARY KEY (id) )' );

		foreach ( $rows as $row ) {
			$wpdb->insert( $wpdb->prefix . 'hyve', array( 'post_content' => 'PRIVATE CHUNK TEXT', 'post_status' => $row[0] ) + ( $with_store ? array( 'storage' => $row[1] ) : array() ) );
		}
	}

	/**
	 * @return array<string, array{string}>
	 */
	public function stored_markers() {
		return array(
			'settings'         => array( 'hyve_settings' ),
			'database version' => array( 'hyve_db_version' ),
		);
	}

	/**
	 * @dataProvider stored_markers
	 */
	public function test_section_appears_once_hyve_stores_something( $option ) {
		global $wpdb;

		$this->assertSame( 404, $this->request( '/products/hyve-lite' )->get_status() );
		$this->assertNotContains( 'hyve-lite', wp_list_pluck( $this->request( '/products' )->get_data()['products'], 'slug' ) );

		// Hyve stores the version of its table under the site's table prefix
		update_option( 'hyve_db_version' === $option ? $wpdb->prefix . $option : $option, 'hyve_settings' === $option ? array() : '1.0.0' );

		$this->assertSame( 200, $this->request( '/products/hyve-lite' )->get_status() );
		$this->assertContains( 'hyve-lite', wp_list_pluck( $this->request( '/products' )->get_data()['products'], 'slug' ) );
	}

	public function test_saved_qdrant_account_that_hyve_stopped_using_is_not_the_store() {
		update_option( 'hyve_settings', array( 'qdrant_api_key' => 'QDRANT-SECRET', 'qdrant_endpoint' => 'https://cluster-1234.qdrant.example' ) );
		update_option( 'hyve_qdrant_status', 'inactive' );

		$service = $this->product()['records']['service'];

		$this->assertSame( 'set', $service['qdrant_account'] );
		$this->assertSame( 'site_database', $service['knowledge_base_store'] );
	}

	public function test_self_hosted_site_reports_its_service_knowledge_base_and_chat() {
		update_option(
			'hyve_settings',
			array(
				'api_key'                    => 'sk-OPENAI-SECRET',
				'qdrant_api_key'             => 'QDRANT-SECRET',
				'qdrant_endpoint'            => 'https://cluster-1234.qdrant.example',
				'chat_model'                 => 'gpt-5.4-nano',
				'similarity_score_threshold' => 0.4,
				'display_mode'               => 'manual',
				'welcome_message'            => 'PRIVATE WELCOME',
				'system_prompt'              => 'PRIVATE PROMPT',
				'webhook_url'                => 'https://hooks.example/PRIVATE-HOOK',
				'assistant_id'               => 'asst_PRIVATE',
			)
		);
		update_option( 'hyve_qdrant_status', 'active' );
		update_option( 'hyve_open_ai_api_error', array( 'code' => 'invalid_api_key', 'message' => 'Incorrect API key provided: sk-OPEN****CRET', 'date' => '2026-12-18T08:00:00+00:00', 'provider' => 'OpenAI' ) );
		update_option( 'hyve_license_data', (object) array( 'license' => 'valid', 'key' => 'HYVE-LICENCE-1234', 'plan' => 3 ) );
		update_option( 'hyve_search_access_tokens', array( array( 'id' => 't1', 'token' => 'SEARCH-SECRET' ) ) );
		update_option( 'hyve_webhook_secret', 'whsec_PRIVATE' );
		update_option( 'hyve_unanswered_questions', array( array( 'question' => 'PRIVATE QUESTION', 'count' => 4 ), array( 'question' => 'ANOTHER ONE', 'count' => 1 ) ) );

		$posts = self::factory()->post->create_many( 3 );
		foreach ( $posts as $post ) {
			update_post_meta( $post, '_hyve_added', 1 );
		}
		update_post_meta( $posts[0], '_hyve_needs_update', 1 );
		update_post_meta( $posts[1], '_hyve_moderation_failed', 1 );
		update_post_meta( $posts[2], '_hyve_processing_error', 'PRIVATE ERROR TEXT' );

		$thread = self::factory()->post->create( array( 'post_type' => 'hyve_threads' ) );
		update_post_meta( $thread, '_hyve_thread_count', 6 );
		update_post_meta( $thread, '_hyve_thread_data', array( array( 'sender' => 'user', 'message' => 'PRIVATE MESSAGE' ) ) );
		update_post_meta( self::factory()->post->create( array( 'post_type' => 'hyve_threads' ) ), '_hyve_thread_count', 2 );
		self::factory()->post->create( array( 'post_type' => 'hyve_threads', 'post_status' => 'draft' ) );

		$this->chunk_table( true, array( array( 'processed', 'Qdrant' ), array( 'processed', 'Qdrant' ), array( 'failed', 'WordPress' ) ) );

		$data    = $this->product();
		$records = $data['records'];

		$this->assertSame(
			array(
				'mode'                      => 'self_hosted',
				'openai_account'            => 'set',
				'qdrant_account'            => 'set',
				'knowledge_base_store'      => 'qdrant',
				'saved_accounts_unreadable' => null,
				'connect_site_registered'   => false,
				'connect_deletes_waiting'   => 0,
				'connect_last_answer'       => null,
			),
			$records['service']
		);
		$this->assertSame(
			array( 'added' => 3, 'changed_since' => 1, 'moderation_failed' => 1, 'processing_error' => 1, 'being_processed' => 0, 'synced_to_connect' => 0 ),
			$records['knowledge_base']['sources']
		);
		$chunks = array();
		foreach ( $records['knowledge_base']['chunks'] as $group ) {
			$chunks[ $group['status'] . '/' . $group['store'] ] = $group['count'];
		}
		ksort( $chunks );
		$this->assertSame( array( 'failed/wordpress' => 1, 'processed/qdrant' => 2 ), $chunks );
		$this->assertSame( array( 'threads' => 2, 'messages' => 8, 'unanswered_questions' => 2 ), $records['chat'] );

		$options = $data['settings']['options'];
		$this->assertSame( array( 'chat_model' => 'gpt-5.4-nano', 'similarity_score_threshold' => 0.4, 'display_mode' => 'manual' ), $options['hyve_settings'] );
		$this->assertSame( array( 'code' => 'invalid_api_key', 'date' => '2026-12-18T08:00:00+00:00' ), $options['hyve_open_ai_api_error'] );
		$this->assertSame( array( 'license' => 'valid', 'plan' => 3 ), $options['hyve_license_data'] );

		$json = wp_json_encode( $data );
		foreach ( array( 'SECRET', 'PRIVATE', 'qdrant.example', 'sk-OPEN', 'HYVE-LICENCE', 'ANOTHER ONE', '[redacted]' ) as $leak ) {
			$this->assertStringNotContainsString( $leak, $json );
		}
	}

	public function test_hyve_connect_site_reports_its_sync_and_the_last_answer_of_the_service() {
		update_option( 'hyve_settings', array( 'ai_mode' => 'hyve_connect' ) );
		update_option( 'hyve_connect_site_token', 'CONNECT-SITE-SECRET' );
		update_option( 'hyve_connect_identity', 'IDENTITY-SECRET' );
		update_option( 'hyve_connect_pending_deletes', array( 11, 12 ) );
		update_option(
			'hyve_connect_sync',
			array( 'total' => 40, 'current' => 12, 'in_progress' => true, 'blocked' => true, 'message' => 'Storage limit reached.', 'heartbeat' => 1766000000, 'quota' => array( 'kind' => 'storage', 'limit' => 500, 'used' => 500 ) )
		);
		set_transient( 'hyve_connect_stats', array( 'service' => 'ok', 'kb' => array( 'chunks' => 480, 'state' => 'ready', 'storage' => array( 'limit' => 500, 'used' => 480 ) ) ), 300 );
		$post = self::factory()->post->create();
		update_post_meta( $post, '_hyve_added', 1 );
		update_post_meta( $post, '_hyve_connect_synced_hash', 'abc' );

		$data    = $this->product();
		$service = $data['records']['service'];

		$this->assertSame( 'hyve_connect', $service['mode'] );
		$this->assertSame( 'not_set', $service['openai_account'] );
		$this->assertSame( 'hyve_connect', $service['knowledge_base_store'] );
		$this->assertTrue( $service['connect_site_registered'] );
		$this->assertSame( 2, $service['connect_deletes_waiting'] );
		$this->assertSame( array( 'reachable' => true, 'chunks' => 480, 'state' => 'ready', 'storage_limit' => 500, 'storage_used' => 480 ), $service['connect_last_answer'] );
		$this->assertSame( 1, $data['records']['knowledge_base']['sources']['synced_to_connect'] );
		$this->assertNull( $data['records']['knowledge_base']['chunks'], 'No chunk table on this site.' );
		$this->assertTrue( $data['settings']['options']['hyve_connect_sync']['blocked'] );
		$this->assertSame( array( 'kind' => 'storage', 'limit' => 500, 'used' => 500 ), $data['settings']['options']['hyve_connect_sync']['quota'] );

		$json = wp_json_encode( $data );
		$this->assertStringNotContainsString( 'SECRET', $json );
		$this->assertStringNotContainsString( '[redacted]', $json );
	}

	public function test_failed_call_to_the_hosted_service_is_reported() {
		update_option( 'hyve_settings', array( 'ai_mode' => 'hyve_connect' ) );
		set_transient( 'hyve_connect_stats', array( 'service' => 'error' ), 60 );

		$this->assertSame( array( 'reachable' => false ), $this->product()['records']['service']['connect_last_answer'] );
	}

	public function test_chunk_table_of_an_older_hyve_is_counted_as_stored_on_the_site() {
		update_option( 'hyve_settings', array() );
		$this->chunk_table( false, array( array( 'scheduled' ), array( 'scheduled' ) ) );

		$this->assertSame(
			array( array( 'status' => 'scheduled', 'store' => 'wordpress', 'count' => 2 ) ),
			$this->product()['records']['knowledge_base']['chunks']
		);
	}

	public function test_hyve_is_asked_whether_its_saved_accounts_can_still_be_read() {
		update_option( 'hyve_settings', array( 'api_key' => 'hyve:v1:ENCRYPTED' ) );
		require_once dirname( __FILE__ ) . '/fixtures/hyve-encryption.php';

		\ThemeIsle\HyveLite\Encryption::$changed = true;
		$this->assertTrue( $this->product()['records']['service']['saved_accounts_unreadable'] );

		\ThemeIsle\HyveLite\Encryption::$changed = false;
		$this->assertFalse( $this->product()['records']['service']['saved_accounts_unreadable'] );
	}
}
