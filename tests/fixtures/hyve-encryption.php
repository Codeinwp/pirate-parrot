<?php
/**
 * Stand-in for Hyve's own check that its encrypted values can be read.
 *
 * @package     Pirate Parrot
 * @subpackage  Tests
 */

namespace ThemeIsle\HyveLite;

class Encryption {

	/**
	 * @var bool
	 */
	public static $changed = false;

	public static function has_key_changed() {
		return self::$changed;
	}
}
