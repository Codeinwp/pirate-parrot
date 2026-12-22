<?php
/**
 * Offers a newer Support Parrot on the Plugins screen.
 *
 * The plugin is not on WordPress.org: its ZIP and a one-line version file
 * are published to one bucket on every release. The `Update URI` header of
 * the main file makes WordPress ask this class, and only this class, about
 * updates of the plugin. An update still waits for the site's owner, as
 * every plugin update does.
 *
 * Parse-compatible with legacy PHP: array() syntax, no closures.
 */

// @codingStandardsIgnoreStart
class TI_Parrot_Updater {
	// @codingStandardsIgnoreEnd

	const HOST = 'verti-utils.s3.amazonaws.com';

	const VERSION_URL = 'https://verti-utils.s3.amazonaws.com/pirate-parrot.json';

	const PACKAGE_URL = 'https://verti-utils.s3.amazonaws.com/pirate-parrot.zip';

	// the folder the ZIP unpacks to; an install under another folder name
	// would be replaced by a second copy, so it is left alone
	const PLUGIN_FILE = 'pirate-parrot/pirate-parrot.php';

	static function register() {
		add_filter( 'update_plugins_' . self::HOST, array( 'TI_Parrot_Updater', 'check' ), 10, 3 );
	}

	/**
	 * Answers WordPress's update check for this plugin.
	 *
	 * @param array<string, mixed>|false $update      The answer so far.
	 * @param array<string, mixed>       $plugin_data Plugin headers.
	 * @param string                     $plugin_file Plugin file, relative to the plugins folder.
	 *
	 * @return array<string, mixed>|false The released version and its ZIP; WordPress compares the version with the installed one.
	 */
	static function check( $update, $plugin_data, $plugin_file ) {
		if ( self::PLUGIN_FILE !== $plugin_file ) {
			return $update;
		}

		$version = self::latest_version();
		if ( null === $version ) {
			return $update;
		}

		return array(
			'version' => $version,
			'url'     => 'https://themeisle.com',
			// fixed here, so the version file can never point a site at another download
			'package' => self::PACKAGE_URL,
		);
	}

	/**
	 * The released version, read from the version file.
	 *
	 * @return string|null Null when the file cannot be read or holds no version number.
	 */
	static function latest_version() {
		$response = wp_remote_get( self::VERSION_URL, array( 'timeout' => 5 ) );
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$file = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $file ) || ! isset( $file['version'] ) || ! is_string( $file['version'] ) ) {
			return null;
		}

		return preg_match( '/^\d+(\.\d+){1,3}\z/', $file['version'] ) ? $file['version'] : null;
	}
}
