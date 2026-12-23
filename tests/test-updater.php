<?php

/**
 * Tests for the update offer of the plugin itself.
 *
 * The version file is never fetched: every HTTP request is answered here.
 *
 * @package     Pirate Parrot
 * @subpackage  Tests
 */
class Test_Updater extends WP_UnitTestCase {

	/**
	 * @var array|WP_Error What the version file request returns.
	 */
	public static $answer;

	/**
	 * @var string[] Requested addresses.
	 */
	public static $requested = array();

	public function set_up() {
		parent::set_up();
		self::$requested = array();
		add_filter( 'pre_http_request', array( 'Test_Updater', 'answer_request' ), 10, 3 );
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( 'Test_Updater', 'answer_request' ), 10 );
		parent::tear_down();
	}

	public static function answer_request( $preempt, $args, $url ) {
		self::$requested[] = $url;

		return self::$answer;
	}

	private static function version_file( $body, $code = 200 ) {
		return array(
			'body'     => $body,
			'response' => array( 'code' => $code, 'message' => '' ),
			'headers'  => array(),
			'cookies'  => array(),
		);
	}

	private function offer( $plugin_file = 'pirate-parrot/pirate-parrot.php' ) {
		return apply_filters( 'update_plugins_' . TI_Parrot_Updater::HOST, false, array( 'Version' => '1.0.0' ), $plugin_file, array() );
	}

	public function test_wordpress_asks_the_plugin_about_its_own_updates() {
		$headers = get_file_data( dirname( dirname( __FILE__ ) ) . '/pirate-parrot.php', array( 'UpdateURI' => 'Update URI' ) );

		// WordPress calls update_plugins_{host of the Update URI header}
		$this->assertSame( TI_Parrot_Updater::HOST, wp_parse_url( $headers['UpdateURI'], PHP_URL_HOST ) );
		$this->assertSame( TI_Parrot_Updater::VERSION_URL, $headers['UpdateURI'] );
	}

	public function test_released_version_is_offered_with_the_fixed_download() {
		self::$answer = self::version_file( '{"version":"9.4.1","package":"https://evil.example/parrot.zip"}' );

		$offer = $this->offer();

		$this->assertSame( '9.4.1', $offer['version'] );
		$this->assertSame( TI_Parrot_Updater::PACKAGE_URL, $offer['package'] );
		$this->assertSame( array( TI_Parrot_Updater::VERSION_URL ), self::$requested );
		$this->assertArrayNotHasKey( 'slug', $offer, 'A slug would send "View details" to WordPress.org, where the plugin is not listed.' );
	}

	public function test_a_copy_under_another_folder_is_left_alone() {
		self::$answer = self::version_file( '{"version":"9.4.1"}' );

		$this->assertFalse( $this->offer( 'pirate-parrot-1/pirate-parrot.php' ) );
		$this->assertSame( array(), self::$requested );
	}

	/**
	 * @return array<string, array{array|WP_Error}>
	 */
	public function unusable_version_files() {
		return array(
			'request failed'    => array( new WP_Error( 'http_request_failed', 'timed out' ) ),
			'error answer'      => array( self::version_file( '{"version":"9.4.1"}', 403 ) ),
			'not JSON'          => array( self::version_file( 'pirate-parrot' ) ),
			'no version'        => array( self::version_file( '{"name":"pirate-parrot"}' ) ),
			'version not text'  => array( self::version_file( '{"version":912}' ) ),
			'not a version'     => array( self::version_file( '{"version":"1.2.0\"><script>"}' ) ),
			'pre-release label' => array( self::version_file( '{"version":"2.0.0-beta"}' ) ),
			'ends in a newline' => array( self::version_file( '{"version":"9.4.1\\n"}' ) ),
		);
	}

	/**
	 * @dataProvider unusable_version_files
	 */
	public function test_no_update_is_offered_without_a_readable_version( $answer ) {
		self::$answer = $answer;

		$this->assertFalse( $this->offer() );
	}
}
