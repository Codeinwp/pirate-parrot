<?php
/**
 * Fatal errors of the company's products, read from the end of the PHP
 * error log.
 *
 * A fatal error that stops PHP before a product loads is never recorded
 * by the product's own crash reporter; the PHP error log is the only
 * place it is written. The log also holds every other plugin's errors
 * and whatever those plugins print, so it is never returned as it is.
 * Only fatal and parse errors whose file or stack trace is inside the
 * folder of a detected company product are returned, each as the error
 * text, the file inside the product and the frames of the trace without
 * their arguments.
 *
 * Read with PHP file functions only; nothing is written.
 *
 * Parse-compatible with legacy PHP: array() syntax, no closures.
 */

// @codingStandardsIgnoreStart
class TI_Parrot_Php_Error_Log {
	// @codingStandardsIgnoreEnd

	// the end of the log that is read
	const MAX_BYTES = 524288;

	const MAX_ERRORS = 20;

	const MAX_FRAMES = 8;

	const MAX_MESSAGE_LENGTH = 400;

	/**
	 * @return array{available: bool, reason: string, size_bytes: int, read_bytes: int, errors: list<array{last_seen: string|null, count: int, level: string, product: string, message: string, file: string, line: int, frames: list<string>}>}
	 */
	static function collect() {
		$result = array(
			'available'  => false,
			'reason'     => '',
			'size_bytes' => 0,
			'read_bytes' => 0,
			'errors'     => array(),
		);
		// the file PHP writes to in this request; WordPress points it at
		// its debug log when WP_DEBUG_LOG is on
		$path = (string) ini_get( 'error_log' );
		if ( '' === $path || 'syslog' === $path ) {
			$result['reason'] = 'no_log_file';

			return $result;
		}
		// silenced: PHP warns about a path outside open_basedir
		if ( ! @is_file( $path ) || ! @is_readable( $path ) ) {
			$result['reason'] = 'not_readable';

			return $result;
		}
		$text = self::tail( $path );

		$result['available']  = true;
		$result['size_bytes'] = (int) filesize( $path );
		$result['read_bytes'] = strlen( $text );
		$result['errors']     = self::errors( $text, self::products() );

		return $result;
	}

	/**
	 * @return list<array<string, mixed>> Detected products, each with slug and dir; a product in a linked folder is listed under both paths.
	 */
	static function products() {
		$products = array();
		foreach ( TI_Parrot_Integrity::detect() as $product ) {
			$products[] = $product;
			// PHP logs the real path of a file in a linked folder
			$real = realpath( $product['dir'] );
			if ( false !== $real && wp_normalize_path( $real ) !== wp_normalize_path( $product['dir'] ) ) {
				$product['dir'] = $real;
				$products[]     = $product;
			}
		}

		return $products;
	}

	/**
	 * @param string $path Log file.
	 *
	 * @return string The end of the file.
	 */
	static function tail( $path ) {
		$size   = (int) filesize( $path );
		$handle = fopen( $path, 'rb' );
		if ( false === $handle ) {
			return '';
		}
		if ( $size > self::MAX_BYTES ) {
			// the read can start inside a line: it opens with no time, so it is not an entry
			fseek( $handle, $size - self::MAX_BYTES );
		}
		$text = stream_get_contents( $handle, self::MAX_BYTES );
		fclose( $handle );

		return (string) $text;
	}

	/**
	 * The fatal errors inside a product folder, newest first, each
	 * distinct error once.
	 *
	 * @param string                     $text     Log text.
	 * @param list<array<string, mixed>> $products Detected products, each with slug and dir.
	 *
	 * @return list<array{last_seen: string|null, count: int, level: string, product: string, message: string, file: string, line: int, frames: list<string>}>
	 */
	static function errors( $text, $products ) {
		$errors = array();
		foreach ( array_reverse( self::entries( $text ) ) as $entry ) {
			if ( ! preg_match( '/^\[([^\]]+)\] PHP (Fatal error|Parse error):\s+(.*)$/s', $entry, $match ) ) {
				continue;
			}
			$error = self::describe( $match[3], $products );
			if ( null === $error ) {
				continue;
			}
			$same = md5( $error['product'] . '|' . $error['file'] . '|' . $error['line'] . '|' . $error['message'] );
			if ( isset( $errors[ $same ] ) ) {
				$errors[ $same ]['count']++;
				continue;
			}
			if ( count( $errors ) >= self::MAX_ERRORS ) {
				continue;
			}
			$time            = strtotime( $match[1] );
			$errors[ $same ] = array(
				'last_seen' => false === $time ? null : gmdate( 'c', $time ),
				'count'     => 1,
				'level'     => $match[2],
			) + $error;
		}

		return array_values( $errors );
	}

	/**
	 * @param string $text Log text.
	 *
	 * @return list<string> Log entries, oldest first; an entry starts at a line that opens with a time in brackets.
	 */
	static function entries( $text ) {
		$entries = array();
		foreach ( preg_split( '/\r\n|\n|\r/', $text ) as $line ) {
			if ( preg_match( '/^\[[^\]]+\] /', $line ) || empty( $entries ) ) {
				$entries[] = $line;
				continue;
			}
			$entries[ count( $entries ) - 1 ] .= "\n" . $line;
		}

		return $entries;
	}

	/**
	 * @param string                     $body     A fatal error entry after "PHP Fatal error:".
	 * @param list<array<string, mixed>> $products Detected products, each with slug and dir.
	 *
	 * @return array{product: string, message: string, file: string, line: int, frames: list<string>}|null Null when no file of the entry is inside a product folder.
	 */
	static function describe( $body, $products ) {
		$lines = preg_split( '/\r\n|\n|\r/', $body );
		$first = (string) array_shift( $lines );
		$file  = '';
		$line  = 0;
		// "… in /path/file.php:12" (uncaught) or "… in /path/file.php on line 12"
		if ( preg_match( '#^(.*) in (\S.*?)(?::(\d+)| on line (\d+))$#', $first, $match ) ) {
			$first = $match[1];
			$file  = $match[2];
			$line  = (int) ( '' !== $match[3] ? $match[3] : $match[4] );
		}

		$product = self::product_of( $file, $products );
		$frames  = array();
		foreach ( $lines as $trace_line ) {
			// "#0 /path/file.php(12): function('argument', …)"
			if ( ! preg_match( '/^#\d+ (.+?)\((\d+)\): /', $trace_line, $match ) ) {
				continue;
			}
			$owner = self::product_of( $match[1], $products );
			if ( null === $product && null !== $owner ) {
				$product = $owner;
			}
			if ( count( $frames ) < self::MAX_FRAMES ) {
				$frames[] = self::place( $match[1], $products ) . ':' . $match[2];
			}
		}
		if ( null === $product ) {
			return null;
		}

		return array(
			'product' => $product['slug'],
			'message' => self::message( $first, $products ),
			'file'    => self::place( $file, $products ),
			'line'    => $line,
			'frames'  => $frames,
		);
	}

	/**
	 * @param string                     $file     Absolute path.
	 * @param list<array<string, mixed>> $products Detected products, each with slug and dir.
	 *
	 * @return array<string, mixed>|null The product whose folder holds the file.
	 */
	static function product_of( $file, $products ) {
		$file = wp_normalize_path( $file );
		foreach ( $products as $product ) {
			if ( 0 === strpos( $file, trailingslashit( wp_normalize_path( $product['dir'] ) ) ) ) {
				return $product;
			}
		}

		return null;
	}

	/**
	 * A file without the server's folders: "{product}:{path inside it}"
	 * for a product file, "wordpress" for a core file, "other" for the rest.
	 *
	 * @param string                     $file     Absolute path.
	 * @param list<array<string, mixed>> $products Detected products, each with slug and dir.
	 *
	 * @return string
	 */
	static function place( $file, $products ) {
		$product = self::product_of( $file, $products );
		if ( null !== $product ) {
			return $product['slug'] . ':' . substr( wp_normalize_path( $file ), strlen( trailingslashit( wp_normalize_path( $product['dir'] ) ) ) );
		}
		$file = wp_normalize_path( $file );
		foreach ( array( ABSPATH . 'wp-admin/', ABSPATH . WPINC . '/' ) as $core ) {
			if ( 0 === strpos( $file, wp_normalize_path( $core ) ) ) {
				return 'wordpress';
			}
		}

		return 'other';
	}

	/**
	 * The error text with every path inside it replaced the same way a
	 * file is, without links and email addresses, and cut.
	 *
	 * @param string                     $text     First line of the error, without its own file.
	 * @param list<array<string, mixed>> $products Detected products, each with slug and dir.
	 *
	 * @return string
	 */
	static function message( $text, $products ) {
		$text = preg_replace( '#[a-z][a-z0-9+.-]*://[^\s\'"<>]+#i', '[url]', $text );
		// "/folder/file" and "C:\folder\file"
		$parts = preg_split( '#((?<![\w.])(?:[a-z]:[\\\\/]|/)[^\s:\'"(),]+)#i', (string) $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		foreach ( $parts as $index => $part ) {
			if ( 1 === $index % 2 ) {
				$parts[ $index ] = self::place( $part, $products );
			}
		}
		$text = implode( '', $parts );
		$text = preg_replace( '/\S+@\S+\.\S+/', '[address]', $text );
		$text = trim( preg_replace( '/\s+/', ' ', (string) $text ) );

		return strlen( $text ) > self::MAX_MESSAGE_LENGTH ? substr( $text, 0, self::MAX_MESSAGE_LENGTH ) . '…' : $text;
	}
}
