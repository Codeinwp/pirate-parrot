<?php

/**
 * Tests for the PHP error log part of the crashes section.
 *
 * The log is a file written here and set as PHP's error log for the
 * test; the products are empty folders.
 *
 * @package     Pirate Parrot
 * @subpackage  Tests
 */
class Test_Php_Error_Log extends WP_UnitTestCase {

	/**
	 * @var string
	 */
	private $agent_token;

	/**
	 * @var string
	 */
	private $ini;

	/**
	 * @var string
	 */
	public static $root = '';

	public function set_up() {
		parent::set_up();
		$parrot = new TI_Parrot();
		$parrot->generate_new_parrot();
		$this->agent_token = $parrot->get_agent_token();
		$this->ini         = (string) ini_get( 'error_log' );

		self::$root = sys_get_temp_dir() . '/pp-log-' . uniqid();
		mkdir( self::$root . '/plugins/feedzy-rss-feeds', 0777, true );
		mkdir( self::$root . '/plugins/feedzy-rss-feeds-extra', 0777, true );
		mkdir( self::$root . '/themes/neve', 0777, true );
		add_filter( 'pirate_parrot_integrity_products', array( 'Test_Php_Error_Log', 'products' ) );
	}

	public function tear_down() {
		ini_set( 'error_log', $this->ini );
		foreach ( array( '/php.log', '/themes/linked' ) as $file ) {
			if ( file_exists( self::$root . $file ) || is_link( self::$root . $file ) ) {
				unlink( self::$root . $file );
			}
		}
		foreach ( array( '/plugins/feedzy-rss-feeds', '/plugins/feedzy-rss-feeds-extra', '/plugins', '/themes/neve', '/themes', '' ) as $folder ) {
			rmdir( self::$root . $folder );
		}
		parent::tear_down();
	}

	public static function products( $products ) {
		return array(
			array( 'slug' => 'feedzy-rss-feeds', 'type' => 'plugin', 'dir' => self::$root . '/plugins/feedzy-rss-feeds' ),
			array( 'slug' => 'neve', 'type' => 'theme', 'dir' => self::$root . '/themes/neve' ),
		);
	}

	private function write_log( $lines ) {
		file_put_contents( self::$root . '/php.log', implode( "\n", $lines ) . "\n" );
		ini_set( 'error_log', self::$root . '/php.log' );
	}

	private function log() {
		$request = new WP_REST_Request( 'GET', '/' . TI_Parrot_Agent_API::REST_NAMESPACE . '/crashes' );
		$request->set_header( 'Authorization', 'Bearer ' . $this->agent_token );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();

		return $data['php_error_log'];
	}

	public function test_a_site_without_a_log_file_says_so() {
		$empty = array( 'available' => false, 'reason' => 'no_log_file', 'size_bytes' => 0, 'read_bytes' => 0, 'errors' => array() );

		ini_set( 'error_log', '' );
		$this->assertSame( $empty, $this->log() );

		ini_set( 'error_log', 'syslog' );
		$this->assertSame( $empty, $this->log() );

		$missing           = $empty;
		$missing['reason'] = 'not_readable';
		ini_set( 'error_log', self::$root . '/missing.log' );
		$this->assertSame( $missing, $this->log() );
		// a folder is not a log
		ini_set( 'error_log', self::$root . '/plugins' );
		$this->assertSame( $missing, $this->log() );
	}

	public function test_only_fatal_errors_inside_a_product_folder_are_returned() {
		$feedzy = self::$root . '/plugins/feedzy-rss-feeds';
		$neve   = self::$root . '/themes/neve';
		$this->write_log(
			array(
				'a line without a time',
				'[10-Dec-2026 08:00:00 UTC] PHP Notice:  Undefined index: private_notice in ' . $feedzy . '/includes/a.php on line 3',
				'[10-Dec-2026 08:01:00 UTC] PHP Fatal error:  Uncaught Error: Call to undefined function other_private() in ' . self::$root . '/plugins/other-plugin/main.php:7',
				'Stack trace:',
				'#0 ' . ABSPATH . 'wp-settings.php(400): include_once()',
				'#1 {main}',
				'  thrown in ' . self::$root . '/plugins/other-plugin/main.php on line 7',
				// a folder whose name only starts like a product's
				'[10-Dec-2026 08:02:00 UTC] PHP Fatal error:  Cannot redeclare extra_private() in ' . $feedzy . '-extra/main.php on line 9',
				'[10-Dec-2026 09:00:00 UTC] PHP Fatal error:  Uncaught TypeError: feedzy_run(): Argument #1 ($feed) must be of type array, string given, called in ' . $feedzy . '/includes/admin/import.php on line 88 and defined in ' . $feedzy . '/includes/run.php:12',
				'Stack trace:',
				"#0 " . $feedzy . "/includes/admin/import.php(88): feedzy_run('private-argument')",
				'#1 ' . ABSPATH . WPINC . "/class-wp-hook.php(324): Feedzy_Import->run('secret@example.com')",
				'#2 ' . self::$root . '/plugins/other-plugin/main.php(5): do_action()',
				'#3 {main}',
				'  thrown in ' . $feedzy . '/includes/run.php on line 12',
				'[11-Dec-2026 10:30:00 Europe/Bucharest] PHP Parse error:  syntax error, unexpected token "}" in ' . $neve . '/functions.php on line 40',
				'[12-Dec-2026 07:00:00 UTC] PHP Fatal error:  Uncaught Error: Call to a member function get() on null in ' . ABSPATH . WPINC . '/post.php:99',
				'Stack trace:',
				'#0 ' . $neve . "/inc/views/header.php(15): get_post_meta('private')",
				'#1 {main}',
				'  thrown in ' . ABSPATH . WPINC . '/post.php on line 99',
				'[13-Dec-2026 09:00:00 UTC] PHP Fatal error:  Uncaught TypeError: feedzy_run(): Argument #1 ($feed) must be of type array, string given, called in ' . $feedzy . '/includes/admin/import.php on line 88 and defined in ' . $feedzy . '/includes/run.php:12',
				'Stack trace:',
				'#0 {main}',
				'  thrown in ' . $feedzy . '/includes/run.php on line 12',
				'[13-Dec-2026 09:30:00 UTC] PHP Fatal error:  Allowed memory size exhausted while mailing owner@example.com from /var/spool/private/queue in ' . $feedzy . '/includes/mail.php on line 5',
				'[13-Dec-2026 09:40:00 UTC] PHP Warning:  private warning in ' . $feedzy . '/includes/a.php on line 4',
			)
		);

		$log = $this->log();

		$this->assertTrue( $log['available'] );
		$this->assertSame( '', $log['reason'] );
		$this->assertSame( filesize( self::$root . '/php.log' ), $log['size_bytes'] );
		$this->assertSame( $log['size_bytes'], $log['read_bytes'] );
		$this->assertSame(
			array(
				array(
					'last_seen' => '2026-12-13T09:30:00+00:00',
					'count'     => 1,
					'level'     => 'Fatal error',
					'product'   => 'feedzy-rss-feeds',
					'message'   => 'Allowed memory size exhausted while mailing [address] from other',
					'file'      => 'feedzy-rss-feeds:includes/mail.php',
					'line'      => 5,
					'frames'    => array(),
				),
				array(
					'last_seen' => '2026-12-13T09:00:00+00:00',
					'count'     => 2,
					'level'     => 'Fatal error',
					'product'   => 'feedzy-rss-feeds',
					'message'   => 'Uncaught TypeError: feedzy_run(): Argument #1 ($feed) must be of type array, string given, called in feedzy-rss-feeds:includes/admin/import.php on line 88 and defined',
					'file'      => 'feedzy-rss-feeds:includes/run.php',
					'line'      => 12,
					'frames'    => array(),
				),
				array(
					'last_seen' => '2026-12-12T07:00:00+00:00',
					'count'     => 1,
					'level'     => 'Fatal error',
					// the error is in WordPress, called from the theme
					'product'   => 'neve',
					'message'   => 'Uncaught Error: Call to a member function get() on null',
					'file'      => 'wordpress',
					'line'      => 99,
					'frames'    => array( 'neve:inc/views/header.php:15' ),
				),
				array(
					'last_seen' => '2026-12-11T08:30:00+00:00',
					'count'     => 1,
					'level'     => 'Parse error',
					'product'   => 'neve',
					'message'   => 'syntax error, unexpected token "}"',
					'file'      => 'neve:functions.php',
					'line'      => 40,
					'frames'    => array(),
				),
			),
			$log['errors']
		);
		$json = wp_json_encode( $log );
		foreach ( array( 'private', 'secret', 'example.com', 'other-plugin', 'pp-log-', '/var/' ) as $hidden ) {
			$this->assertStringNotContainsString( $hidden, $json );
		}
	}

	public function test_paths_and_links_inside_an_error_text_are_replaced() {
		$feedzy = self::$root . '/plugins/feedzy-rss-feeds';
		$this->write_log(
			array(
				'[13-Dec-2026 09:00:00 UTC] PHP Fatal error:  Uncaught Exception: cURL error 28 for https://private.example/feed?secret=1, cache ' . $feedzy . '/cache and ' . $feedzy . '/cache/private.xml, C:\\Users\\private\\site\\file.php, class \\Feedzy\\Import in ' . $feedzy . '/a.php:1',
			)
		);

		$log = $this->log();

		$this->assertSame( 'Uncaught Exception: cURL error 28 for [url] cache feedzy-rss-feeds:cache and feedzy-rss-feeds:cache/private.xml, other, class \\Feedzy\\Import', $log['errors'][0]['message'] );
	}

	public function test_a_product_in_a_linked_folder_is_found_by_its_real_path() {
		symlink( self::$root . '/themes/neve', self::$root . '/themes/linked' );
		add_filter( 'pirate_parrot_integrity_products', array( 'Test_Php_Error_Log', 'linked_product' ), 20 );
		$this->write_log(
			array(
				'[13-Dec-2026 09:00:00 UTC] PHP Fatal error:  boom in ' . realpath( self::$root . '/themes/neve' ) . '/functions.php on line 3',
				'[13-Dec-2026 09:01:00 UTC] PHP Fatal error:  bang in ' . self::$root . '/themes/linked/header.php on line 4',
			)
		);

		$log = $this->log();

		$this->assertSame( array( 'hestia:header.php', 'hestia:functions.php' ), wp_list_pluck( $log['errors'], 'file' ) );
	}

	public static function linked_product( $products ) {
		return array( array( 'slug' => 'hestia', 'type' => 'theme', 'dir' => self::$root . '/themes/linked' ) );
	}

	public function test_frames_keep_their_place_and_lose_their_arguments() {
		$feedzy = self::$root . '/plugins/feedzy-rss-feeds';
		$lines  = array(
			'[13-Dec-2026 09:00:00 UTC] PHP Fatal error:  Uncaught Exception: failed in ' . $feedzy . '/a.php:1',
			'Stack trace:',
			'#0 ' . $feedzy . "/b.php(2): run('private-argument')",
			'#1 ' . ABSPATH . "wp-admin/admin.php(3): load('private')",
			'#2 ' . self::$root . "/plugins/other-plugin/main.php(4): other('private')",
		);
		for ( $i = 3; $i <= TI_Parrot_Php_Error_Log::MAX_FRAMES + 1; $i++ ) {
			$lines[] = '#' . $i . ' ' . $feedzy . '/deep.php(' . $i . '): deeper()';
		}
		$this->write_log( $lines );

		$log    = $this->log();
		$frames = $log['errors'][0]['frames'];

		$this->assertSame( array( 'feedzy-rss-feeds:b.php:2', 'wordpress:3', 'other:4', 'feedzy-rss-feeds:deep.php:3' ), array_slice( $frames, 0, 4 ) );
		$this->assertCount( TI_Parrot_Php_Error_Log::MAX_FRAMES, $frames );
		$this->assertStringNotContainsString( 'private', wp_json_encode( $log ) );
	}

	public function test_the_error_list_and_a_long_message_are_cut() {
		$feedzy = self::$root . '/plugins/feedzy-rss-feeds';
		$lines  = array();
		for ( $i = 0; $i <= TI_Parrot_Php_Error_Log::MAX_ERRORS; $i++ ) {
			$lines[] = '[13-Dec-2026 09:00:' . sprintf( '%02d', $i ) . ' UTC] PHP Fatal error:  ' . str_repeat( 'long ', 100 ) . ' in ' . $feedzy . '/a.php on line ' . ( $i + 1 );
		}
		$this->write_log( $lines );

		$log = $this->log();

		$this->assertCount( TI_Parrot_Php_Error_Log::MAX_ERRORS, $log['errors'] );
		// newest first: the oldest one is left out
		$this->assertSame( TI_Parrot_Php_Error_Log::MAX_ERRORS + 1, $log['errors'][0]['line'] );
		$this->assertSame( 2, $log['errors'][ TI_Parrot_Php_Error_Log::MAX_ERRORS - 1 ]['line'] );
		$this->assertSame( TI_Parrot_Php_Error_Log::MAX_MESSAGE_LENGTH + strlen( '…' ), strlen( $log['errors'][0]['message'] ) );
	}

	public function test_only_the_end_of_a_big_log_is_read() {
		$feedzy = self::$root . '/plugins/feedzy-rss-feeds';
		$lines  = array( '[01-Dec-2026 09:00:00 UTC] PHP Fatal error:  old error in ' . $feedzy . '/old.php on line 1' );
		$filler = '[02-Dec-2026 09:00:00 UTC] PHP Notice:  ' . str_repeat( 'x', 1000 );
		for ( $i = 0; $i < 600; $i++ ) {
			$lines[] = $filler;
		}
		$lines[] = '[13-Dec-2026 09:00:00 UTC] PHP Fatal error:  new error in ' . $feedzy . '/new.php on line 2';
		$this->write_log( $lines );

		$log = $this->log();

		$this->assertGreaterThan( TI_Parrot_Php_Error_Log::MAX_BYTES, $log['size_bytes'] );
		$this->assertSame( TI_Parrot_Php_Error_Log::MAX_BYTES, $log['read_bytes'] );
		$this->assertSame( array( 'feedzy-rss-feeds:new.php' ), wp_list_pluck( $log['errors'], 'file' ) );
	}

	public function test_nothing_in_the_answer_is_blanked_by_the_redaction() {
		$this->write_log( array( '[13-Dec-2026 09:00:00 UTC] PHP Fatal error:  boom in ' . self::$root . '/plugins/feedzy-rss-feeds/a.php on line 1' ) );

		$log = $this->log();

		$this->assertCount( 1, $log['errors'] );
		$this->assertStringNotContainsString( '[redacted]', wp_json_encode( $log ) );
	}
}
