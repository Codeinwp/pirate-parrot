<?php
/**
 * Easy MCP AI records for the agent API.
 *
 * A connection problem in Easy MCP AI is rarely visible in the site
 * information: its evidence is the plugin's own activity log, its sign-in
 * clients and grants, and the last run of its built-in diagnostics. This
 * collector reads those with core functions and $wpdb only — no Easy MCP AI
 * class, constant or function is touched, so it works on every installed
 * version and a fatal in the product cannot break diagnostics.
 *
 * Nothing secret is read: every query names its columns from an allowlist,
 * and the credential-hash, prefix, credential-name and tool-argument columns
 * are in none of them. The only arguments read are those of the product's own
 * sign-in events, and they pass a key allowlist here as well.
 *
 * Output names avoid "token", "key", "auth" and "secret": the API's
 * key-name redaction would blank a value filed under such a name.
 *
 * This file must stay parse-compatible with legacy PHP (array() syntax,
 * no closures, no type hints) — it loads on unknown customer stacks and
 * has to fail safe rather than fatal.
 */

// @codingStandardsIgnoreStart
class TI_Parrot_Easy_MCP {
	// @codingStandardsIgnoreEnd

	const SLUG = 'easy-mcp-ai';

	const LABEL = 'Easy MCP AI';

	const TABLE_PREFIX = 'easy_mcp_ai_';

	const DIAGNOSTICS_OPTION = 'easy_mcp_ai_diagnostics_last_run';

	const MAX_CONNECTION_ROWS = 20;

	const MAX_REDIRECT_HOSTS = 10;

	const MAX_FAILURE_ROWS = 30;

	const MAX_RECENT_ROWS = 20;

	// failures are searched in the newest rows only: result_status has no
	// index, and a busy site's log is millions of successful calls
	const FAILURE_SCAN_ROWS = 5000;

	const MAX_CHECKS = 100;

	const MAX_TEXT_LENGTH = 300;

	// a check's detail is the sentence that explains its status
	const MAX_DETAIL_LENGTH = 600;

	// a custom grant lists one scope per tool group
	const MAX_SCOPE_LENGTH = 800;

	/**
	 * Whether Easy MCP AI has ever set itself up on this site.
	 *
	 * @return bool
	 */
	public static function is_installed() {
		return false !== get_option( 'easy_mcp_ai_db_version', false );
	}

	/**
	 * Everything /products/easy-mcp-ai adds to its response.
	 *
	 * @return array{settings: array{options: array<string, mixed>}, records: array{diagnostics: array<string, mixed>|null, connections: array<string, array<string, mixed>>, activity: array<string, mixed>}}
	 */
	public static function collect() {
		return array(
			'settings' => array( 'options' => self::settings() ),
			'records'  => array(
				'diagnostics' => self::diagnostics(),
				'connections' => self::connections(),
				'activity'    => self::activity(),
			),
		);
	}

	/**
	 * Output name => option name. Only stored values are emitted, so an
	 * absent name means the product default applies. Credentials (the
	 * Google and SEO-provider account rows) are not in this list; the IP
	 * allowlist is reported as a count only.
	 *
	 * @return array<string, string>
	 */
	public static function settings_map() {
		return array(
			'version_at_last_setup'        => 'easy_mcp_ai_db_version',
			'paused'                       => 'easy_mcp_ai_paused',
			'rate_limit_per_minute'        => 'easy_mcp_ai_rate_limit_per_minute',
			'activity_log_enabled'         => 'easy_mcp_ai_audit_log_enabled',
			'activity_log_retention'       => 'easy_mcp_ai_audit_log_retention',
			'change_history_enabled'       => 'easy_mcp_ai_change_log_enabled',
			'change_history_retention'     => 'easy_mcp_ai_change_log_retention',
			'draft_mode'                   => 'easy_mcp_ai_draft_mode',
			'force_draft_on_create'        => 'easy_mcp_ai_force_draft_on_create',
			'max_title_length'             => 'easy_mcp_ai_max_title_length',
			'dynamic_registration_enabled' => 'easy_mcp_ai_oauth_dcr_enabled',
			'max_clients'                  => 'easy_mcp_ai_oauth_max_clients',
			'access_lifetime'              => 'easy_mcp_ai_oauth_access_token_ttl',
			'refresh_lifetime'             => 'easy_mcp_ai_oauth_refresh_token_ttl',
			'client_retention'             => 'easy_mcp_ai_oauth_client_retention',
			'min_capability_to_connect'    => 'easy_mcp_ai_oauth_min_capability',
			'external_data_min_capability' => 'easy_mcp_ai_external_data_min_capability',
			'enabled_abilities'            => 'easy_mcp_ai_enabled_abilities',
			'enabled_plugin_groups'        => 'easy_mcp_ai_enabled_plugin_groups',
			'enabled_tools'                => 'easy_mcp_ai_enabled_tools',
			'disabled_tools'               => 'easy_mcp_ai_disabled_tools',
			'disabled_plugin_tools'        => 'easy_mcp_ai_disabled_plugin_tools',
			'allowed_tool_patterns'        => 'easy_mcp_ai_allowed_tool_patterns',
			'background_tasks'             => 'easy_mcp_ai_tasks_background',
		);
	}

	/**
	 * @return array<string, mixed> Output name => stored value, trimmed.
	 */
	public static function settings() {
		$settings = array();
		foreach ( self::settings_map() as $name => $option ) {
			$value = get_option( $option, null );
			if ( null === $value ) {
				continue;
			}
			$settings[ $name ] = TI_Parrot_Product_Settings::trim_value( $value, 0 );
		}

		$allowlist = get_option( 'easy_mcp_ai_ip_whitelist', null );
		if ( null !== $allowlist ) {
			// the entries are the owner's own addresses
			$entries                          = is_array( $allowlist ) ? $allowlist : preg_split( '/[\s,]+/', (string) $allowlist, -1, PREG_SPLIT_NO_EMPTY );
			$settings['ip_allowlist_entries'] = count( $entries );
		}

		return $settings;
	}

	/**
	 * Checks whose detail text Easy MCP AI itself lets a site owner copy
	 * into a support thread (Diagnostics_Site_Health::COPY_SAFE_IDS, 2.5.2).
	 * The detail of any other check — a newer one included — can name
	 * WordPress users, API credentials or sibling sites, so only its status
	 * and label are emitted.
	 *
	 * @return list<string>
	 */
	public static function copy_safe_checks() {
		return array(
			'a1', 'a2', 'a3', 'a4', 'a5', 'a6', 'a7', 'a8', 'a9',
			'b1', 'b2', 'b3',
			'c1', 'c2', 'c3', 'c4',
			'd3', 'd4', 'd5', 'd6', 'd7',
			'e1', 'e2', 'e3', 'e4', 'e5',
			'f1', 'f2', 'f3', 'f4', 'f6', 'f8', 'f10',
			'g1', 'g2', 'g3', 'g4',
			'h1', 'h3', 'h4',
			'i2',
		);
	}

	/**
	 * The last run of the product's built-in diagnostics, as it stored it.
	 *
	 * @return array{generated_at: string, invalidated: bool, summary: array<string, int>, checks: list<array<string, mixed>>}|null Null when the checks never ran.
	 */
	public static function diagnostics() {
		$report = get_option( self::DIAGNOSTICS_OPTION, null );
		if ( ! is_array( $report ) || empty( $report['results'] ) || ! is_array( $report['results'] ) ) {
			return null;
		}
		$generated_at   = isset( $report['generated_at'] ) ? (int) $report['generated_at'] : 0;
		$invalidated_at = isset( $report['invalidated_at'] ) ? (int) $report['invalidated_at'] : 0;
		$copy_safe      = self::copy_safe_checks();
		$summary        = array();
		$checks         = array();

		foreach ( array_slice( $report['results'], 0, self::MAX_CHECKS ) as $row ) {
			if ( ! is_array( $row ) || empty( $row['id'] ) || ! is_string( $row['id'] ) ) {
				continue;
			}
			$status             = isset( $row['status'] ) ? self::text( $row['status'] ) : '';
			$summary[ $status ] = isset( $summary[ $status ] ) ? $summary[ $status ] + 1 : 1;
			$check              = array(
				'id'     => self::text( $row['id'] ),
				'status' => $status,
				'label'  => isset( $row['label'] ) ? self::text( $row['label'] ) : '',
			);
			if ( in_array( strtolower( $row['id'] ), $copy_safe, true ) ) {
				$check += self::non_empty(
					array(
						'detail' => isset( $row['detail'] ) ? self::text( $row['detail'], self::MAX_DETAIL_LENGTH ) : '',
						'fix'    => isset( $row['fix'] ) ? self::text( $row['fix'] ) : '',
					)
				);
			} else {
				$check['detail_withheld'] = true;
			}
			$checks[] = $check;
		}

		return array(
			'generated_at' => $generated_at > 0 ? gmdate( 'c', $generated_at ) : '',
			// an address or permalink change after the run: the measured
			// results no longer describe the site. Age is for the reader to
			// judge from generated_at
			'invalidated'  => 0 === $generated_at || $invalidated_at > $generated_at,
			'summary'      => $summary,
			'checks'       => $checks,
		);
	}

	/**
	 * Who can connect: API credentials, registered sign-in clients, the
	 * grants users gave them and the access those grants issued. Credential
	 * hashes, the credential prefix and the credential name (the product withholds names
	 * from what an owner copies to support) are never selected.
	 *
	 * @return array<string, array{total: int, rows: list<array<string, mixed>>}>
	 */
	public static function connections() {
		$limit = ' ORDER BY id DESC LIMIT ' . self::MAX_CONNECTION_ROWS;

		$api_access = self::rows(
			'tokens',
			array( 'id', 'wp_user_id', 'is_active', 'unattended', 'expires_at', 'last_used_at', 'created_at' ),
			array( 'site_host_hash' => 'site_host_hash IS NOT NULL AS bound_to_site_address' ),
			$limit
		);
		$clients    = self::rows(
			'oauth_clients',
			array( 'id', 'client_id', 'client_name', 'redirect_uris', 'grant_types', 'scope', 'software_id', 'token_endpoint_auth_method', 'metadata_url', 'created_at', 'is_active' ),
			array( 'client_secret_hash' => 'client_secret_hash IS NOT NULL AS confidential' ),
			$limit
		);
		$grants     = self::rows(
			'oauth_consents',
			array( 'id', 'wp_user_id', 'client_id', 'scope', 'role_limit', 'ends_at', 'granted_at', 'updated_at' ),
			array(),
			$limit
		);
		$access     = self::rows(
			'oauth_access_tokens',
			array( 'id', 'client_id', 'wp_user_id', 'resource', 'scope', 'expires_at', 'refresh_expires_at', 'is_active', 'created_at', 'last_used_at' ),
			array(),
			$limit
		);

		foreach ( $clients as $index => $client ) {
			if ( isset( $client['redirect_uris'] ) ) {
				$client['redirect_hosts'] = self::hosts( $client['redirect_uris'] );
			}
			if ( isset( $client['metadata_url'] ) ) {
				$client['metadata_host'] = self::host( $client['metadata_url'] );
			}
			unset( $client['redirect_uris'], $client['metadata_url'] );
			$clients[ $index ] = $client;
		}
		foreach ( $access as $index => $row ) {
			if ( isset( $row['resource'] ) ) {
				$access[ $index ]['resource'] = self::endpoint( $row['resource'] );
			}
		}

		return array(
			'api_access' => array(
				'total' => self::count_rows( 'tokens' ),
				'rows'  => self::present( $api_access ),
			),
			'clients'    => array(
				'total' => self::count_rows( 'oauth_clients' ),
				'rows'  => self::present( $clients ),
			),
			'grants'     => array(
				'total' => self::count_rows( 'oauth_consents' ),
				'rows'  => self::present( $grants ),
			),
			'access'     => array(
				'total' => self::count_rows( 'oauth_access_tokens' ),
				'rows'  => self::present( $access ),
			),
		);
	}

	/**
	 * The newest activity-log rows, failures first. A refused or failed
	 * sign-in is written here by the product. A missing row proves nothing:
	 * the product writes none while its log is off, and not one for every
	 * request its rate limits refuse. The product writes created_at in UTC.
	 *
	 * @return array{now: string, last_24h: list<array{status: string, total: int}>, failures: list<array<string, mixed>>, recent: list<array<string, mixed>>}
	 */
	public static function activity() {
		global $wpdb;
		$table   = $wpdb->prefix . self::TABLE_PREFIX . 'audit_log';
		$columns = array( 'id', 'created_at', 'tool_name', 'result_status', 'auth_source', 'oauth_client_id', 'wp_user_id', 'token_id', 'duration_ms', 'error_message', 'ip_address' );
		// tool arguments carry site content; only the arguments of the
		// product's own sign-in events are read. Compared as bytes: the
		// column's collation would also match a client's "_OAuth_Token"
		$computed = array( 'arguments' => "IF( CAST( tool_name AS BINARY ) IN ( '" . implode( "', '", self::sign_in_events() ) . "' ), arguments, NULL ) AS sign_in_details" );

		$previous = $wpdb->suppress_errors( true );
		$newest   = (int) $wpdb->get_var( 'SELECT MAX(id) FROM `' . $table . '`' );
		$counts   = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT result_status, COUNT(*) AS total FROM `' . $table . '` WHERE created_at >= %s GROUP BY result_status',
				gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS )
			),
			ARRAY_A
		);
		$wpdb->suppress_errors( $previous );

		// a list, not a map: "auth_failure" as a name would be redacted
		$last_24h = array();
		foreach ( is_array( $counts ) ? $counts : array() as $count ) {
			$last_24h[] = array(
				'status' => self::text( $count['result_status'] ),
				'total'  => (int) $count['total'],
			);
		}

		$failures = self::rows(
			'audit_log',
			$columns,
			$computed,
			$wpdb->prepare( " WHERE id > %d AND result_status <> 'success' ORDER BY id DESC LIMIT %d", $newest - self::FAILURE_SCAN_ROWS, self::MAX_FAILURE_ROWS )
		);
		$recent   = self::rows( 'audit_log', $columns, $computed, ' ORDER BY id DESC LIMIT ' . self::MAX_RECENT_ROWS );

		$failures   = array_map( array( __CLASS__, 'activity_row' ), $failures );
		$recent     = array_map( array( __CLASS__, 'activity_row' ), $recent );
		$registered = self::registered_clients( array_merge( $failures, $recent ) );

		return array(
			'now'      => gmdate( 'Y-m-d H:i:s' ),
			'last_24h' => $last_24h,
			'failures' => self::present( self::name_registered_clients_only( $failures, $registered ) ),
			'recent'   => self::present( self::name_registered_clients_only( $recent, $registered ) ),
		);
	}

	/**
	 * The events the product itself writes while a client signs in. Their
	 * arguments are its own words about the attempt; every other row's
	 * arguments are what a client sent to a tool.
	 *
	 * @return list<string>
	 */
	public static function sign_in_events() {
		return array( '_auth_failure', '_oauth_authorize', '_oauth_token', '_oauth_refresh', '_oauth_device', '_oauth_rate_limit', '_oauth_grant_revoke' );
	}

	/**
	 * @param array<string, mixed> $row One activity-log row.
	 *
	 * @return array<string, mixed>
	 */
	public static function activity_row( $row ) {
		$details = isset( $row['sign_in_details'] ) ? json_decode( (string) $row['sign_in_details'], true ) : null;

		$row['sign_in_details'] = self::sign_in_details( is_array( $details ) ? $details : array() );
		if ( isset( $row['ip_address'] ) ) {
			$row['network'] = self::network( $row['ip_address'] );
		}
		unset( $row['ip_address'] );

		return $row;
	}

	/**
	 * The audited fields of a sign-in event's stored details.
	 *
	 * @param array<string, mixed> $details The row's decoded arguments.
	 *
	 * @return array<string, string>
	 */
	public static function sign_in_details( $details ) {
		$picked = array();
		foreach ( array( 'stage', 'event', 'endpoint', 'limit', 'grant_type', 'error', 'reason', 'detail', 'redirect_host' ) as $name ) {
			if ( isset( $details[ $name ] ) && '' !== self::text( $details[ $name ] ) ) {
				$picked[ $name ] = self::text( $details[ $name ] );
			}
		}
		if ( isset( $picked['redirect_host'] ) ) {
			// written as scheme and host: "https://claude.ai"
			$parts                   = explode( '://', $picked['redirect_host'], 2 );
			$last                    = count( $parts ) - 1;
			$parts[ $last ]          = self::host_name( $parts[ $last ] );
			$picked['redirect_host'] = implode( '://', $parts );
		}

		return $picked;
	}

	/**
	 * @param list<array<string, mixed>> $rows Activity rows.
	 *
	 * @return list<string>|null The client ids in them that are registered on this site; null when the client table cannot be read.
	 */
	public static function registered_clients( $rows ) {
		global $wpdb;
		$ids = array();
		foreach ( $rows as $row ) {
			if ( isset( $row['oauth_client_id'] ) && '' !== (string) $row['oauth_client_id'] ) {
				$ids[ $row['oauth_client_id'] ] = true;
			}
		}
		if ( empty( $ids ) ) {
			return array();
		}
		$previous = $wpdb->suppress_errors( true );
		$found    = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT client_id FROM `' . $wpdb->prefix . self::TABLE_PREFIX . 'oauth_clients` WHERE client_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%s' ) ) . ')',
				array_map( 'strval', array_keys( $ids ) )
			)
		);
		$failed   = '' !== $wpdb->last_error;
		$wpdb->suppress_errors( $previous );

		return $failed ? null : $found;
	}

	/**
	 * A failed sign-in records the client id as the request sent it, which
	 * is any text. Only an id registered here is emitted; any other becomes
	 * the fact that matters: the client is not known to this site.
	 *
	 * @param list<array<string, mixed>> $rows       Activity rows.
	 * @param list<string>|null          $registered Client ids registered on this site; null when unknown.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function name_registered_clients_only( $rows, $registered ) {
		foreach ( $rows as $index => $row ) {
			if ( ! isset( $row['oauth_client_id'] ) || '' === (string) $row['oauth_client_id'] ) {
				continue;
			}
			if ( null === $registered ) {
				$rows[ $index ]['oauth_client_id'] = null;
			} elseif ( ! in_array( (string) $row['oauth_client_id'], $registered, true ) ) {
				$rows[ $index ]['oauth_client_id']   = null;
				$rows[ $index ]['client_registered'] = false;
			}
		}

		return $rows;
	}

	/**
	 * Read allowlisted columns of one Easy MCP AI table. The columns a
	 * version does not have yet are left out instead of failing the query,
	 * and a missing table yields no rows.
	 *
	 * @param string                $suffix   Table name after the product prefix.
	 * @param list<string>          $columns  Columns to read as they are.
	 * @param array<string, string> $computed Source column => SQL expression read in its place.
	 * @param string                $tail     Trusted SQL after the table name.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function rows( $suffix, $columns, $computed, $tail ) {
		global $wpdb;
		$table    = $wpdb->prefix . self::TABLE_PREFIX . $suffix;
		$previous = $wpdb->suppress_errors( true );
		$existing = $wpdb->get_col( 'SHOW COLUMNS FROM `' . $table . '`', 0 );
		$existing = is_array( $existing ) ? $existing : array();
		$select   = array();
		foreach ( array_intersect( $columns, $existing ) as $column ) {
			$select[] = '`' . $column . '`';
		}
		foreach ( $computed as $column => $expression ) {
			if ( in_array( $column, $existing, true ) ) {
				$select[] = $expression;
			}
		}
		$rows = array();
		if ( ! empty( $select ) ) {
			$rows = $wpdb->get_results( 'SELECT ' . implode( ', ', $select ) . ' FROM `' . $table . '`' . $tail, ARRAY_A );
		}
		$wpdb->suppress_errors( $previous );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * @param string $suffix Table name after the product prefix.
	 *
	 * @return int Zero when the table is missing.
	 */
	public static function count_rows( $suffix ) {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		$total    = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . $wpdb->prefix . self::TABLE_PREFIX . $suffix . '`' );
		$wpdb->suppress_errors( $previous );

		return $total;
	}

	/**
	 * Rename the columns whose own name the API's key-name redaction would
	 * blank, trim the values and drop the empty ones.
	 *
	 * @param list<array<string, mixed>> $rows Database rows.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function present( $rows ) {
		$renamed   = array(
			'wp_user_id'                 => 'user_id',
			'token_id'                   => 'api_access_id',
			'auth_source'                => 'source',
			'oauth_client_id'            => 'client_id',
			'token_endpoint_auth_method' => 'sign_in_method',
			'tool_name'                  => 'event',
			'result_status'              => 'status',
			'error_message'              => 'error',
		);
		$presented = array();
		foreach ( $rows as $row ) {
			$out = array();
			foreach ( $row as $column => $value ) {
				$name = isset( $renamed[ $column ] ) ? $renamed[ $column ] : $column;
				if ( is_string( $value ) ) {
					$value = self::text( $value, 'scope' === $column ? self::MAX_SCOPE_LENGTH : self::MAX_TEXT_LENGTH );
				}
				$out[ $name ] = $value;
			}
			$presented[] = self::non_empty( $out );
		}

		return $presented;
	}

	/**
	 * @param array<string, mixed> $values Values.
	 *
	 * @return array<string, mixed> Without the null, '' and empty-array entries.
	 */
	public static function non_empty( $values ) {
		$kept = array();
		foreach ( $values as $name => $value ) {
			if ( null !== $value && '' !== $value && array() !== $value ) {
				$kept[ $name ] = $value;
			}
		}

		return $kept;
	}

	/**
	 * @param mixed $value  Value.
	 * @param int   $length Longest text kept.
	 *
	 * @return string
	 */
	public static function text( $value, $length = self::MAX_TEXT_LENGTH ) {
		$value = is_scalar( $value ) ? (string) $value : '';
		if ( strlen( $value ) > $length ) {
			return substr( $value, 0, $length ) . '… [trimmed, ' . strlen( $value ) . ' chars]';
		}

		return $value;
	}

	/**
	 * The network an address belongs to: enough to recognise an AI
	 * vendor's range, not enough to identify one visitor.
	 *
	 * @param string $ip IPv4 or IPv6 address.
	 *
	 * @return string "203.0.113.x", "2001:db8:1::/48" or '' for anything else.
	 */
	public static function network( $ip ) {
		$ip = trim( (string) $ip );
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return substr( $ip, 0, strrpos( $ip, '.' ) ) . '.x';
		}
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) && function_exists( 'inet_pton' ) ) {
			$groups = str_split( bin2hex( inet_pton( $ip ) ), 4 );

			return dechex( hexdec( $groups[0] ) ) . ':' . dechex( hexdec( $groups[1] ) ) . ':' . dechex( hexdec( $groups[2] ) ) . '::/48';
		}

		return '';
	}

	/**
	 * @param string $json A JSON list of URLs.
	 *
	 * @return list<string> Their distinct hosts, the first MAX_REDIRECT_HOSTS.
	 */
	public static function hosts( $json ) {
		$urls  = json_decode( (string) $json, true );
		$hosts = array();
		foreach ( is_array( $urls ) ? $urls : array() as $url ) {
			$host = self::host( $url );
			if ( '' !== $host && ! in_array( $host, $hosts, true ) ) {
				$hosts[] = $host;
			}
		}

		return array_slice( $hosts, 0, self::MAX_REDIRECT_HOSTS );
	}

	/**
	 * @param mixed $url URL.
	 *
	 * @return string Its host, or '' when it has none.
	 */
	public static function host( $url ) {
		$host = is_string( $url ) ? parse_url( $url, PHP_URL_HOST ) : '';

		return is_string( $host ) ? self::host_name( $host ) : '';
	}

	/**
	 * @param string $host Host of a URL.
	 *
	 * @return string The host; a literal address is cut to its network.
	 */
	public static function host_name( $host ) {
		$address = trim( $host, '[].' );

		return filter_var( $address, FILTER_VALIDATE_IP ) ? self::network( $address ) : $host;
	}

	/**
	 * Where a URL points, without what a client can hide in it: the login
	 * part and the query are dropped. The REST route of a plain-permalink
	 * site lives in the query, so that one parameter is kept, and the path
	 * beside it, which the product ignores, is not.
	 *
	 * @param mixed $url URL.
	 *
	 * @return string "https://example.org/wp-json/…", or '' when it has no host.
	 */
	public static function endpoint( $url ) {
		$parts = is_string( $url ) ? parse_url( $url ) : false;
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}
		$host      = self::host_name( $parts['host'] );
		$endpoint  = isset( $parts['scheme'] ) ? $parts['scheme'] . '://' : '';
		$endpoint .= false === strpos( $host, ':' ) ? $host : '[' . $host . ']';
		$endpoint .= isset( $parts['port'] ) ? ':' . $parts['port'] : '';

		$query = array();
		parse_str( isset( $parts['query'] ) ? $parts['query'] : '', $query );
		if ( isset( $query['rest_route'] ) && is_string( $query['rest_route'] ) ) {
			return $endpoint . '/?rest_route=' . $query['rest_route'];
		}

		return $endpoint . ( isset( $parts['path'] ) ? $parts['path'] : '' );
	}
}
