<?php

/**
 * Tests for the Revive Social records under /products/tweet-old-post and
 * for the scheduler facts of the site section.
 *
 * The options and the Action Scheduler table are written here in the
 * shape Revive Social 9.4 and Action Scheduler 3 store them: neither is
 * loaded.
 *
 * @package     Pirate Parrot
 * @subpackage  Tests
 */
class Test_Revive_Social extends WP_UnitTestCase {

	/**
	 * @var int
	 */
	public static $wall_clock = 0;

	const TWITTER = 'twitter_111222333_111222333';

	const TWITTER_OWN = 'twitter_444555666_444555666';

	const FACEBOOK = 'facebook_9988776655_1029384756';

	/**
	 * @var string
	 */
	private $agent_token;

	public function set_up() {
		parent::set_up();
		$parrot = new TI_Parrot();
		$parrot->generate_new_parrot();
		$this->agent_token = $parrot->get_agent_token();
		update_option( 'gmt_offset', 2 );
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . $wpdb->prefix . 'actionscheduler_actions`' );
		parent::tear_down();
	}

	private function request( $route ) {
		$request = new WP_REST_Request( 'GET', '/' . TI_Parrot_Agent_API::REST_NAMESPACE . $route );
		$request->set_header( 'Authorization', 'Bearer ' . $this->agent_token );

		return rest_do_request( $request );
	}

	private function product() {
		$response = $this->request( '/products/tweet-old-post' );
		$this->assertSame( 200, $response->get_status() );

		return $response->get_data();
	}

	private function scheduler() {
		$data = $this->request( '/site' )->get_data();

		return $data['scheduler'];
	}

	private function connect_accounts() {
		update_option(
			'rop_data',
			array(
				'services'        => array(
					'twitter_111222333'   => array(
						'id'                 => '111222333',
						'service'            => 'twitter',
						'credentials'        => array( 'rop_auth_token' => 'ROP-AUTH-SECRET', 'consumer_key' => 'BUILT-IN-SECRET' ),
						'available_accounts' => array(
							array( 'id' => '111222333', 'user' => 'Jane Roe', 'account' => '@janeroe', 'service' => 'twitter', 'active' => true, 'created' => '03/11/2026 09:15', 'img' => 'https://pbs.example/jane.jpg' ),
						),
					),
					'twitter_444555666'   => array(
						'id'                 => '444555666',
						'service'            => 'twitter',
						'credentials'        => array( 'oauth_token' => 'OAUTH-SECRET', 'consumer_key' => 'CONSUMER-SECRET' ),
						'available_accounts' => array(
							array( 'id' => '444555666', 'user' => 'Shop', 'service' => 'twitter', 'active' => false, 'created' => 'yesterday at noon' ),
						),
					),
					'facebook_9988776655' => array(
						'id'                 => '9988776655',
						'service'            => 'facebook',
						'credentials'        => null,
						'available_accounts' => array(
							array( 'id' => '1029384756', 'user' => 'Acme Page', 'service' => 'facebook', 'active' => '1', 'account_type' => 'facebook_group', 'is_company' => true, 'access_token' => 'PAGE-SECRET' ),
						),
					),
					'linkedin_ab_cd'      => array(
						'id'                 => 'ab_cd',
						'service'            => 'linkedin',
						'credentials'        => 'LINKEDIN-SECRET',
						'available_accounts' => array(
							array( 'id' => 'ef_gh', 'user' => 'Acme BV', 'service' => 'linkedin', 'active' => true, 'account_type' => '<b>Acme</b>' ),
						),
					),
					'buffer_77'           => array(
						'id'                 => '77',
						'service'            => 'buffer',
						'available_accounts' => array( array( 'id' => '88', 'active' => true ) ),
					),
					'twitter_777'         => array(
						'id'                 => '777',
						'service'            => 'twitter',
						'credentials'        => array(),
						'available_accounts' => array( array( 'id' => '777', 'active' => true ) ),
					),
					'broken'              => 'not a connection',
				),
				'active_accounts' => array( self::TWITTER => array( 'access_token' => 'ACTIVE-SECRET' ) ),
				'posts_buffer'    => array( self::TWITTER => array( 12, 15 ) ),
				// the plugin writes "!sp!" for "_" in a LinkedIn id
				'posts_blocked'   => array( 'linkedin_ab!sp!cd_ef!sp!gh' => array( 7 ) ),
			)
		);
	}

	private function create_actions_table( $columns = 'hook varchar(191), status varchar(20), scheduled_date_gmt datetime, last_attempt_gmt datetime' ) {
		global $wpdb;
		$wpdb->query( 'CREATE TABLE `' . $wpdb->prefix . 'actionscheduler_actions` ( action_id bigint(20) unsigned NOT NULL AUTO_INCREMENT, ' . $columns . ', PRIMARY KEY (action_id) )' );
	}

	private function action( $hook, $status, $scheduled_minutes_from_now, $last_attempt_minutes_ago = null ) {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'actionscheduler_actions',
			array(
				'hook'               => $hook,
				'status'             => $status,
				'scheduled_date_gmt' => gmdate( 'Y-m-d H:i:s', time() + $scheduled_minutes_from_now * 60 ),
				'last_attempt_gmt'   => null === $last_attempt_minutes_ago ? '0000-00-00 00:00:00' : gmdate( 'Y-m-d H:i:s', time() - $last_attempt_minutes_ago * 60 ),
			)
		);
	}

	private function event_of( $events, $hook ) {
		foreach ( $events as $event ) {
			if ( $hook === $event['hook'] ) {
				return $event;
			}
		}

		return null;
	}

	// ------------------------------------------------------------ scheduler

	public function test_site_counts_cron_events_and_lists_the_product_ones() {
		$before = $this->scheduler();
		$due    = time() - 30 * 60 - 5;
		wp_schedule_event( $due, 'hourly', 'rop_cron_job' );
		wp_schedule_single_event( time() - 5 * 60, 'feedzy_cron' );
		wp_schedule_single_event( time() - 90 * 60 - 5, 'another_plugin_job' );

		$after = $this->scheduler();

		$this->assertSame( $before['events'] + 3, $after['events'] );
		$this->assertSame( $before['overdue_events'] + 2, $after['overdue_events'] );
		$this->assertSame( 90, $after['longest_overdue_minutes'] );
		$this->assertSame(
			array( 'hook' => 'rop_cron_job', 'next_run' => gmdate( 'c', $due ), 'overdue_minutes' => 30, 'schedule' => 'hourly' ),
			$this->event_of( $after['product_events'], 'rop_cron_job' )
		);
		// five minutes late is a normal wait for the next visit
		$feedzy = $this->event_of( $after['product_events'], 'feedzy_cron' );
		$this->assertSame( 0, $feedzy['overdue_minutes'] );
		$this->assertSame( '', $feedzy['schedule'] );
		$this->assertNull( $this->event_of( $after['product_events'], 'another_plugin_job' ) );
		$this->assertSame( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON, $after['wp_cron_disabled'] );
	}

	public function test_the_product_event_list_is_capped() {
		for ( $i = 0; $i <= TI_Parrot_Scheduler::MAX_EVENTS; $i++ ) {
			wp_schedule_single_event( time() + 3600 + $i, 'optml_job_' . $i );
		}

		$scheduler = $this->scheduler();

		$this->assertCount( TI_Parrot_Scheduler::MAX_EVENTS, $scheduler['product_events'] );
	}

	public function test_site_counts_action_scheduler_actions() {
		$this->create_actions_table();
		$this->action( 'rop_cron_job', 'pending', 5 );
		$this->action( 'other_job', 'pending', -40 );
		$this->action( 'other_job', 'pending', -5 );
		// failed half an hour ago, scheduled long before
		$this->action( 'other_job', 'failed', -10 * DAY_IN_SECONDS / 60, 30 );
		$this->action( 'other_job', 'failed', -10 * DAY_IN_SECONDS / 60, 10 * DAY_IN_SECONDS / 60 );
		$this->action( 'other_job', 'complete', -60, 59 );

		$scheduler = $this->scheduler();

		$this->assertSame(
			array( 'pending' => 3, 'overdue' => 1, 'longest_overdue_minutes' => 40, 'failed_recently' => 1 ),
			$scheduler['action_scheduler']
		);
	}

	public function test_an_action_table_of_another_layout_is_not_read() {
		$this->create_actions_table( 'hook varchar(191), status varchar(20)' );

		$scheduler = $this->scheduler();

		$this->assertNull( $scheduler['action_scheduler'] );
	}

	// -------------------------------------------------------------- records

	public function test_records_appear_once_the_plugin_stored_its_data() {
		$this->assertSame( 404, $this->request( '/products/tweet-old-post' )->get_status() );

		update_option( 'rop_data', array( 'services' => array() ) );

		$product = $this->product();
		$this->assertSame( array( 'sharing', 'accounts', 'queue', 'log' ), array_keys( $product['records'] ) );
		$this->assertArrayNotHasKey( 'settings', $product );
		$index = $this->request( '/products' )->get_data();
		$this->assertContains( array( 'slug' => 'tweet-old-post', 'label' => 'Revive Social', 'route' => '/products/tweet-old-post' ), $index['products'] );
	}

	public function test_accounts_are_named_by_network_and_number() {
		$this->connect_accounts();

		$product  = $this->product();
		$accounts = $product['records']['accounts'];

		$this->assertSame(
			array( 'account' => 'twitter_1', 'network' => 'twitter', 'active' => true, 'account_type' => '', 'is_company' => false, 'connected' => '03/11/2026 09:15', 'own_app' => false ),
			$accounts[0]
		);
		$this->assertSame(
			array( 'account' => 'twitter_2', 'network' => 'twitter', 'active' => false, 'account_type' => '', 'is_company' => false, 'connected' => '', 'own_app' => true ),
			$accounts[1]
		);
		$this->assertSame(
			array( 'account' => 'facebook_1', 'network' => 'facebook', 'active' => true, 'account_type' => 'facebook_group', 'is_company' => true, 'connected' => '' ),
			$accounts[2]
		);
		$this->assertSame(
			array( 'account' => 'linkedin_1', 'network' => 'linkedin', 'active' => true, 'account_type' => '', 'is_company' => false, 'connected' => '' ),
			$accounts[3]
		);
		// a network this version does not know
		$this->assertSame( 'other', $accounts[4]['account'] );
		$this->assertSame( 'other', $accounts[4]['network'] );
		// connected, with neither the Revive Social app nor own keys stored
		$this->assertSame( 'twitter_3', $accounts[5]['account'] );
		$this->assertFalse( $accounts[5]['own_app'] );
		$this->assertCount( 6, $accounts );
		$this->assertSame( array( 7 ), $product['settings']['options']['rop_data']['posts_blocked']['linkedin_1'] );

		$json = wp_json_encode( $product );
		foreach ( array( 'SECRET', '111222333', '444555666', '1029384756', '9988776655', 'ab_cd', 'ef_gh', '!sp!', '777', 'Jane', 'janeroe', 'Acme', 'pbs.example', 'yesterday', 'buffer_' ) as $private ) {
			$this->assertStringNotContainsString( $private, $json );
		}
	}

	public function test_the_account_list_is_capped() {
		$accounts = array();
		for ( $i = 0; $i <= TI_Parrot_Revive_Social::MAX_ACCOUNTS; $i++ ) {
			$accounts[] = array( 'id' => 'page' . $i, 'active' => true );
		}
		update_option( 'rop_data', array( 'services' => array( 'facebook_1' => array( 'id' => '1', 'service' => 'facebook', 'available_accounts' => $accounts ) ) ) );
		$timeline = array();
		foreach ( $accounts as $account ) {
			$timeline[ 'facebook_1_' . $account['id'] ] = array( time() );
		}
		update_option( 'rop_schedules_data', array( 'rop_events_timeline' => $timeline ) );

		$product = $this->product();

		$this->assertCount( TI_Parrot_Revive_Social::MAX_ACCOUNTS, $product['records']['accounts'] );
		$this->assertCount( TI_Parrot_Revive_Social::MAX_ACCOUNTS, $product['records']['queue'] );
	}

	public function test_settings_name_accounts_the_same_way() {
		$this->connect_accounts();
		update_option(
			'rop_schedules_data',
			array(
				'schedules'           => array( self::FACEBOOK => array( 'type' => 'recurring', 'interval_r' => 6 ) ),
				'rop_events_timeline' => array( self::TWITTER => array( 1765000000 ) ),
			)
		);

		$product  = $this->product();
		$settings = $product['settings']['options'];

		$this->assertSame( array( 'type' => 'recurring', 'interval_r' => 6 ), $settings['rop_schedules_data']['schedules']['facebook_1'] );
		$this->assertSame( array( 1765000000 ), $settings['rop_schedules_data']['rop_events_timeline']['twitter_1'] );
		$this->assertSame( array( 12, 15 ), $settings['rop_data']['posts_buffer']['twitter_1'] );
		$this->assertStringNotContainsString( '111222333', wp_json_encode( $settings ) );
		$this->assertStringNotContainsString( '1029384756', wp_json_encode( $settings ) );
	}

	public function test_queue_reports_counts_and_slot_times_in_utc() {
		$this->connect_accounts();
		$now   = time();
		$local = $now + 2 * HOUR_IN_SECONDS;
		$slots = array( $local + 3600, $local - 20 * 60, $local - 5 * 60, 'soon' );
		update_option( 'rop_schedules_data', array( 'rop_events_timeline' => array( self::TWITTER => $slots, self::FACEBOOK => 'broken' ) ) );
		update_option( 'rop_queue', array( 'queue' => array( self::TWITTER => array( array( 12, 15, 18 ), array( 21 ), 24 ), 'default' => array( 1 ) ) ) );

		$product = $this->product();
		$queue   = $product['records']['queue'];

		$this->assertSame(
			array(
				'account'        => 'twitter_1',
				'queued_batches' => 3,
				'queued_posts'   => 5,
				'planned_slots'  => 3,
				// more than 15 minutes late: the plugin drops it unshared
				'late_slots'     => 1,
				'next_slots'     => array( gmdate( 'c', $now - 20 * 60 ), gmdate( 'c', $now - 5 * 60 ), gmdate( 'c', $now + 3600 ) ),
			),
			$queue[1]
		);
		$this->assertSame( array( 'account' => 'facebook_1', 'queued_batches' => 0, 'queued_posts' => 0, 'planned_slots' => 0, 'late_slots' => 0, 'next_slots' => array() ), $queue[0] );
		$this->assertCount( 2, $queue );
	}

	public function test_queue_lists_the_next_slots_only() {
		$slots = array();
		for ( $i = 0; $i <= TI_Parrot_Revive_Social::MAX_SLOTS; $i++ ) {
			$slots[] = time() + 2 * HOUR_IN_SECONDS + 3600 * $i;
		}
		update_option( 'rop_data', array( 'services' => array() ) );
		update_option( 'rop_schedules_data', array( 'rop_events_timeline' => array( self::TWITTER => $slots ) ) );

		$product = $this->product();

		$this->assertSame( TI_Parrot_Revive_Social::MAX_SLOTS + 1, $product['records']['queue'][0]['planned_slots'] );
		$this->assertCount( TI_Parrot_Revive_Social::MAX_SLOTS, $product['records']['queue'][0]['next_slots'] );
	}

	public function test_sharing_reads_the_wp_cron_job() {
		update_option( 'rop_data', array( 'services' => array() ) );

		$product = $this->product();
		$sharing = $product['records']['sharing'];

		$this->assertSame( 'wp_cron', $sharing['runs_on'] );
		$this->assertSame( '', $sharing['start_flag'] );
		$this->assertSame( array( 'hook' => 'rop_cron_job', 'next_run' => null, 'overdue_minutes' => 0, 'schedule' => '' ), $sharing['job'] );
		$this->assertSame( array(), $sharing['one_time_jobs'] );
		$this->assertSame( wp_get_environment_type(), $sharing['environment_type'] );
		$this->assertSame( array( 'enabled' => false, 'registered' => false, 'terms_agreed' => false ), $sharing['remote_cron'] );
		$this->assertFalse( $sharing['linkedin_reconnect_notice'] );

		$due = time() - 70 * 60 - 5;
		wp_schedule_event( $due, 'hourly', 'rop_cron_job' );
		wp_schedule_single_event( time() + 600, 'rop_cron_job_once' );
		update_option( 'rop_is_sharing_cron_active', 'yes' );
		update_option( 'rop_linkedin_refresh_token_notice', array( 'notice' => 'reconnect' ) );

		$product = $this->product();
		$sharing = $product['records']['sharing'];

		$this->assertSame( 'yes', $sharing['start_flag'] );
		$this->assertSame( array( 'hook' => 'rop_cron_job', 'next_run' => gmdate( 'c', $due ), 'overdue_minutes' => 70, 'schedule' => 'hourly' ), $sharing['job'] );
		$this->assertSame( array( 'rop_cron_job_once' ), wp_list_pluck( $sharing['one_time_jobs'], 'hook' ) );
		$this->assertTrue( $sharing['linkedin_reconnect_notice'] );
	}

	public function test_sharing_with_the_remote_cron_has_no_job_on_the_site() {
		update_option( 'rop_data', array( 'services' => array() ) );
		update_option( 'rop_use_remote_cron', '1' );
		update_option( 'rop_access_token', 'REMOTE-SECRET' );
		update_option( 'rop_remote_cron_terms_agree', true );
		update_option( 'rop_is_sharing_cron_active', 'maybe' );
		wp_schedule_event( time() + 60, 'hourly', 'rop_cron_job' );
		wp_schedule_single_event( time() + 10, 'rop_cron_job_publish_now' );

		$product = $this->product();
		$sharing = $product['records']['sharing'];

		$this->assertSame( 'remote_cron', $sharing['runs_on'] );
		$this->assertNull( $sharing['job'] );
		// "Share now" is scheduled on the site in every mode
		$this->assertSame( array( 'rop_cron_job_publish_now' ), wp_list_pluck( $sharing['one_time_jobs'], 'hook' ) );
		$this->assertSame( '', $sharing['start_flag'] );
		$this->assertSame( array( 'enabled' => true, 'registered' => true, 'terms_agreed' => true ), $sharing['remote_cron'] );
		$this->assertStringNotContainsString( 'REMOTE-SECRET', wp_json_encode( $product ) );
	}

	public function test_a_job_is_read_from_action_scheduler() {
		global $wpdb;
		$this->create_actions_table( 'hook varchar(191)' );
		$this->assertNull( TI_Parrot_Revive_Social::job( 'rop_cron_job', 'action_scheduler' ) );

		$wpdb->query( 'DROP TABLE `' . $wpdb->prefix . 'actionscheduler_actions`' );
		$this->create_actions_table();
		$this->action( 'rop_cron_job', 'pending', -45 );
		$this->action( 'rop_cron_job', 'pending', 5 );
		$this->action( 'rop_cron_job', 'complete', -50, 49 );
		$this->action( 'rop_cron_job', 'complete', -110, 109 );
		$this->action( 'rop_cron_job', 'failed', -120, 10 );
		$this->action( 'rop_cron_job_once', 'complete', -10 );
		$this->action( 'another_job', 'pending', -300 );
		$this->action( 'another_job', 'failed', -30 );

		$job = TI_Parrot_Revive_Social::job( 'rop_cron_job', 'action_scheduler' );

		$this->assertSame( 'rop_cron_job', $job['hook'] );
		$this->assertSame( 45, $job['overdue_minutes'] );
		$this->assertEqualsWithDelta( time() - 45 * 60, strtotime( $job['next_run'] ), 2 );
		$this->assertEqualsWithDelta( time() - 49 * 60, strtotime( $job['last_completed'] ), 2 );
		$this->assertSame( 2, $job['pending'] );
		$this->assertSame( 1, $job['failed_recently'] );

		$never = TI_Parrot_Revive_Social::job( 'rop_cron_job_once', 'action_scheduler' );
		$this->assertNull( $never['next_run'] );
		$this->assertNull( $never['last_completed'] );
		$this->assertSame( 0, $never['overdue_minutes'] );
	}

	public function test_log_shows_time_type_and_network_and_never_the_message() {
		update_option( 'rop_data', array( 'services' => array() ) );
		$now   = time();
		$local = $now + 2 * HOUR_IN_SECONDS;
		update_option(
			'rop_logs',
			array(
				array( 'channel' => 'rop_logs', 'type' => 'error', 'time' => $local - 500, 'message' => 'Bluesky create session API Error: {"accessJwt":"JWT-SECRET","handle":"jane.bsky.social"}' ),
				array( 'channel' => 'rop_logs', 'type' => 'success', 'time' => $local - 400, 'message' => 'Successfully shared My private facebook title to @janeroe on twitter ' ),
				array( 'channel' => 'rop_logs', 'type' => 'info', 'time' => $local - 350, 'message' => 'Fetching posts for twitter' ),
				array( 'channel' => 'rop_logs', 'type' => 'success', 'time' => $local - 300, 'message' => 'Successfully shared Invalid parameter guide to Acme on Vkontakte ' ),
				array( 'channel' => 'rop_logs', 'type' => 'success', 'time' => $local - 250, 'message' => 'Successfully shared Hello to Acme on X ' ),
				array( 'channel' => 'rop_logs', 'type' => 'success', 'time' => $local - 240, 'message' => 'Successfully shared Hello to Acme on Mars ' ),
				array( 'channel' => 'rop_logs', 'type' => 'error', 'time' => $local - 200, 'message' => 'Unable to share post for facebook. (#200) If posting to a group, requires app being installed in the group {"access_token":"PAGE-SECRET"}' ),
				array( 'channel' => 'rop_logs', 'type' => 'error', 'time' => 'never', 'message' => 'Something failed for My private title, ' . str_repeat( 'z', 60 ) . ' twitter' ),
				'not an entry',
				array( 'channel' => 'rop_logs', 'type' => 'error', 'time' => $local - 150, 'message' => 'Error posting on X: User 987654321 did something odd, see https://x.example/help?u=janeroe | Additional info: {"note":"Too Many Requests"}' ),
				array( 'channel' => 'rop_logs', 'type' => 'error', 'time' => $local - 100, 'message' => 'Error posting on X: User 123456789: You are NOT permitted to perform this action. | Additional info: {"oauth_token":"X-SECRET"}' ),
			)
		);

		$product = $this->product();
		$log     = $product['records']['log'];

		$this->assertSame( 11, $log['stored_entries'] );
		$this->assertSame( 4, $log['successes'] );
		$this->assertSame( 5, $log['errors'] );
		$this->assertSame( gmdate( 'c', $now - 240 ), $log['last_success'] );
		$this->assertSame( gmdate( 'c', $now - 100 ), $log['last_error'] );
		$this->assertSame(
			array(
				array( 'time' => gmdate( 'c', $now - 100 ), 'type' => 'error', 'network' => 'twitter', 'x_error' => 'not permitted to perform this action' ),
				// an X error text that is not a known one is not returned
				array( 'time' => gmdate( 'c', $now - 150 ), 'type' => 'error', 'network' => 'twitter' ),
				array( 'time' => null, 'type' => 'error', 'network' => '' ),
				array( 'time' => gmdate( 'c', $now - 200 ), 'type' => 'error', 'network' => 'facebook', 'known_issue' => 'If posting to a page, then you might have to reconnect your Facebook account. If posting to a group then you need to install the Revive Social App on the group.' ),
				array( 'time' => gmdate( 'c', $now - 240 ), 'type' => 'success', 'network' => '' ),
				array( 'time' => gmdate( 'c', $now - 250 ), 'type' => 'success', 'network' => 'twitter' ),
				array( 'time' => gmdate( 'c', $now - 300 ), 'type' => 'success', 'network' => 'vk' ),
				array( 'time' => gmdate( 'c', $now - 400 ), 'type' => 'success', 'network' => 'twitter' ),
				array( 'time' => gmdate( 'c', $now - 500 ), 'type' => 'error', 'network' => 'bluesky' ),
			),
			$log['entries']
		);
		$json = wp_json_encode( $product );
		foreach ( array( 'SECRET', 'private', 'jane', 'Acme', 'Hello', 'Fetching', 'x.example', '123456789', '987654321', 'odd' ) as $private ) {
			$this->assertStringNotContainsString( $private, $json );
		}
	}

	public function test_the_log_entry_list_is_capped() {
		update_option( 'rop_data', array( 'services' => array() ) );
		update_option( 'rop_logs', array_fill( 0, TI_Parrot_Revive_Social::MAX_LOG_ENTRIES + 1, array( 'type' => 'error', 'time' => time(), 'message' => 'Error posting on X: Too Many Requests | Additional info: []' ) ) );

		$product = $this->product();
		$log     = $product['records']['log'];

		$this->assertSame( TI_Parrot_Revive_Social::MAX_LOG_ENTRIES + 1, $log['errors'] );
		$this->assertCount( TI_Parrot_Revive_Social::MAX_LOG_ENTRIES, $log['entries'] );
		$this->assertSame( 'too many requests', $log['entries'][0]['x_error'] );
	}

	public function test_times_use_the_offset_of_their_own_date() {
		update_option( 'rop_data', array( 'services' => array() ) );
		update_option( 'timezone_string', 'Europe/Bucharest' );
		// the plugin stores the site's wall clock: 15:00 in summer, 14:00 in winter
		update_option(
			'rop_logs',
			array(
				array( 'type' => 'success', 'time' => gmmktime( 15, 0, 0, 7, 1, 2026 ), 'message' => 'Successfully shared A to B on twitter ' ),
				array( 'type' => 'error', 'time' => gmmktime( 14, 0, 0, 12, 1, 2026 ), 'message' => 'Unable to share' ),
			)
		);
		update_option( 'rop_schedules_data', array( 'rop_events_timeline' => array( self::TWITTER => array( gmmktime( 15, 0, 0, 7, 1, 2036 ) ) ) ) );

		$product = $this->product();

		$this->assertSame( '2026-07-01T12:00:00+00:00', $product['records']['log']['last_success'] );
		$this->assertSame( '2026-12-01T12:00:00+00:00', $product['records']['log']['last_error'] );
		$this->assertSame( array( '2036-07-01T12:00:00+00:00' ), $product['records']['queue'][0]['next_slots'] );
	}

	public function test_a_slot_is_late_by_the_wall_clock_the_plugin_uses() {
		update_option( 'rop_data', array( 'services' => array() ) );
		update_option( 'timezone_string', 'Europe/Bucharest' );
		// 03:30 on the night the clocks jump from 03:00 to 04:00: read as a real
		// moment it is 01:30 UTC, which is still ahead of 01:10 UTC
		$skipped = gmmktime( 3, 30, 0, 3, 29, 2026 );
		update_option( 'rop_schedules_data', array( 'rop_events_timeline' => array( self::TWITTER => array( $skipped ) ) ) );
		add_filter( 'pre_option_gmt_offset', array( $this, 'frozen_offset' ) );
		self::$wall_clock = $skipped + 40 * MINUTE_IN_SECONDS;

		$product = $this->product();

		// the site's clock shows 04:10: the plugin drops the slot as 40 minutes late
		$this->assertSame( 1, $product['records']['queue'][0]['late_slots'] );

		self::$wall_clock = $skipped + 10 * MINUTE_IN_SECONDS;
		$product          = $this->product();
		$this->assertSame( 0, $product['records']['queue'][0]['late_slots'] );
	}

	/**
	 * current_time( 'timestamp' ) is time() plus this offset: the offset that
	 * puts the wall clock at self::$wall_clock.
	 */
	public function frozen_offset() {
		return ( self::$wall_clock - time() ) / HOUR_IN_SECONDS;
	}

	public function test_nothing_in_a_full_answer_is_blanked_by_the_redaction() {
		$this->connect_accounts();
		update_option( 'rop_logs', array( array( 'type' => 'error', 'time' => time(), 'message' => 'Error posting on X: Forbidden | Additional info: []' ) ) );
		update_option( 'rop_queue', array( 'queue' => array( self::TWITTER => array( array( 12 ) ) ) ) );
		wp_schedule_event( time() + 60, 'hourly', 'rop_cron_job' );

		$product = $this->product();
		$site    = $this->request( '/site' )->get_data();

		$this->assertStringNotContainsString( '[redacted]', wp_json_encode( $product['records'] ) );
		$this->assertStringNotContainsString( '[redacted]', wp_json_encode( $site['scheduler'] ) );
	}

	/**
	 * Keep this test last: the function and the constant it defines stay
	 * for the rest of the process, and the tests above read the site
	 * without them.
	 */
	public function test_sharing_uses_action_scheduler_and_staging_marks_when_the_site_has_them() {
		foreach ( array( 'as_schedule_recurring_action', 'as_schedule_single_action' ) as $function ) {
			if ( ! function_exists( $function ) ) {
				eval( 'function ' . $function . '() { return 0; }' );
			}
		}
		if ( ! defined( 'KINSTA_DEV_ENV' ) ) {
			define( 'KINSTA_DEV_ENV', true );
		}
		update_option( 'rop_data', array( 'services' => array() ) );
		$this->create_actions_table();
		$this->action( 'rop_cron_job', 'pending', 5 );
		$this->action( 'rop_cron_job_publish_now', 'pending', 1 );

		$product = $this->product();
		$sharing = $product['records']['sharing'];

		$this->assertSame( 'action_scheduler', $sharing['runs_on'] );
		$this->assertSame( 1, $sharing['job']['pending'] );
		$this->assertSame( array( 'rop_cron_job_publish_now' ), wp_list_pluck( $sharing['one_time_jobs'], 'hook' ) );
		$this->assertSame( array( 'KINSTA_DEV_ENV' ), $sharing['staging_constants'] );
	}
}
