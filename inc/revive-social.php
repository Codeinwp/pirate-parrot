<?php
/**
 * Stored records of Revive Social (tweet-old-post): whether sharing runs
 * and what runs it, the connected accounts, the queue and the sharing log.
 *
 * Read from wp_options with core functions only. No Revive Social class,
 * constant or function is touched, so it works when the plugin is broken
 * or inactive.
 *
 * The plugin stores access credentials beside every fact read here, and
 * its log messages hold API responses, post titles and account handles.
 * So nothing is copied through: each output field is a count, a time, a
 * switch or a value from a fixed list. Accounts are named by network and
 * number ("twitter_1"), never by their id on the network.
 *
 * Parse-compatible with legacy PHP: array() syntax, no closures.
 */

// @codingStandardsIgnoreStart
class TI_Parrot_Revive_Social {
	// @codingStandardsIgnoreEnd

	const SLUG = 'tweet-old-post';

	const LABEL = 'Revive Social';

	const MAX_ACCOUNTS = 50;

	const MAX_SLOTS = 10;

	const MAX_LOG_ENTRIES = 30;

	// the plugin drops a share that is this late, without sharing it
	const LATE_SLOT_SECONDS = 900;

	/**
	 * Whether Revive Social has ever stored its data on this site.
	 *
	 * @return bool
	 */
	static function is_installed() {
		return false !== get_option( 'rop_data', false );
	}

	/**
	 * Everything /products/tweet-old-post adds to its response.
	 *
	 * @return array{sharing: array<string, mixed>, accounts: list<array<string, mixed>>, queue: list<array<string, mixed>>, log: array<string, mixed>}
	 */
	static function collect() {
		$aliases = self::aliases();

		return array(
			'sharing'  => self::sharing(),
			'accounts' => self::accounts( $aliases ),
			'queue'    => self::queue( $aliases ),
			'log'      => self::log(),
		);
	}

	/**
	 * Networks the plugin shares to, as it names them in account ids.
	 *
	 * @return list<string>
	 */
	static function networks() {
		return array( 'bluesky', 'facebook', 'gmb', 'linkedin', 'mastodon', 'pinterest', 'telegram', 'tumblr', 'twitter', 'vk', 'webhook' );
	}

	/**
	 * @param string $name Option name.
	 * @param string $key  Key inside the option, empty for the option itself.
	 *
	 * @return array<int|string, mixed> Empty when absent or not an array.
	 */
	static function stored( $name, $key = '' ) {
		$value = get_option( $name, array() );
		if ( '' !== $key ) {
			$value = is_array( $value ) && isset( $value[ $key ] ) ? $value[ $key ] : array();
		}

		return is_array( $value ) ? $value : array();
	}

	/**
	 * Every connected account, with the id the plugin gives it:
	 * {network}_{connection id}_{account id}.
	 *
	 * @return list<array{id: string, network: string, account: array<string, mixed>, credentials: mixed}>
	 */
	static function stored_accounts() {
		$accounts = array();
		foreach ( self::stored( 'rop_data', 'services' ) as $connection ) {
			if ( empty( $connection['service'] ) || empty( $connection['available_accounts'] ) || ! is_array( $connection['available_accounts'] ) ) {
				continue;
			}
			$network       = (string) $connection['service'];
			$connection_id = isset( $connection['id'] ) ? (string) $connection['id'] : '';
			foreach ( $connection['available_accounts'] as $account ) {
				if ( ! is_array( $account ) ) {
					continue;
				}
				$account_id = isset( $account['id'] ) ? (string) $account['id'] : '';
				// the plugin's own escaping of LinkedIn ids
				$parts      = 'linkedin' === $network ? str_replace( '_', '!sp!', array( $connection_id, $account_id ) ) : array( $connection_id, $account_id );
				$accounts[] = array(
					'id'          => $network . '_' . $parts[0] . '_' . $parts[1],
					'network'     => $network,
					'account'     => $account,
					'credentials' => isset( $connection['credentials'] ) ? $connection['credentials'] : null,
				);
			}
		}

		return $accounts;
	}

	/**
	 * A name for every account id found in the stored data. The ids hold
	 * the account's id on the network, so the output uses these names.
	 *
	 * @return array<string, string> Account id => "{network}_{number}".
	 */
	static function aliases() {
		$ids = array();
		foreach ( self::stored_accounts() as $account ) {
			$ids[] = $account['id'];
		}
		$keyed = array(
			self::stored( 'rop_data', 'active_accounts' ),
			self::stored( 'rop_data', 'posts_buffer' ),
			self::stored( 'rop_data', 'posts_blocked' ),
			self::stored( 'rop_data', 'post_format' ),
			self::stored( 'rop_schedules_data', 'schedules' ),
			self::stored( 'rop_schedules_data', 'rop_events_timeline' ),
			self::stored( 'rop_queue', 'queue' ),
		);
		foreach ( $keyed as $by_account ) {
			foreach ( array_keys( $by_account ) as $id ) {
				$ids[] = (string) $id;
			}
		}
		$ids = array_unique( $ids );
		sort( $ids, SORT_STRING );

		$aliases = array();
		$numbers = array();
		$pattern = '/^(' . implode( '|', self::networks() ) . ')_.+_.+$/';
		foreach ( $ids as $id ) {
			if ( ! preg_match( $pattern, $id, $match ) ) {
				continue;
			}
			$numbers[ $match[1] ] = isset( $numbers[ $match[1] ] ) ? $numbers[ $match[1] ] + 1 : 1;
			$aliases[ $id ]       = $match[1] . '_' . $numbers[ $match[1] ];
		}

		return $aliases;
	}

	/**
	 * The same settings, with every account id used as a key replaced by
	 * the account's name.
	 *
	 * @param mixed                 $settings Settings of the product section.
	 * @param array<string, string> $aliases  Account id => name.
	 *
	 * @return mixed
	 */
	static function name_accounts( $settings, $aliases ) {
		if ( ! is_array( $settings ) ) {
			return $settings;
		}
		$named = array();
		foreach ( $settings as $key => $value ) {
			$key           = isset( $aliases[ (string) $key ] ) ? $aliases[ (string) $key ] : $key;
			$named[ $key ] = self::name_accounts( $value, $aliases );
		}

		return $named;
	}

	/**
	 * Whether sharing is switched on, what runs it and when it runs next.
	 *
	 * @return array{start_flag: string, runs_on: string, job: array<string, mixed>|null, one_time_jobs: list<array<string, mixed>>, environment_type: string, staging_constants: list<string>, remote_cron: array{enabled: bool, registered: bool, terms_agreed: bool}, linkedin_reconnect_notice: bool}
	 */
	static function sharing() {
		$remote = filter_var( get_option( 'rop_use_remote_cron', false ), FILTER_VALIDATE_BOOLEAN );

		$one_time = array();
		foreach ( array( 'rop_cron_job_once', 'rop_cron_job_publish_now' ) as $hook ) {
			// scheduled on the site, with the remote cron too
			$job = self::job( $hook, self::local_scheduler( 'as_schedule_single_action' ) );
			if ( null !== $job && null !== $job['next_run'] ) {
				$one_time[] = $job;
			}
		}

		$constants = array();
		foreach ( array( 'IS_WPE_SNAPSHOT', 'KINSTA_DEV_ENV', 'WPSTAGECOACH_STAGING' ) as $constant ) {
			if ( defined( $constant ) ) {
				$constants[] = $constant;
			}
		}

		$flag    = get_option( 'rop_is_sharing_cron_active', '' );
		$runs_on = $remote ? 'remote_cron' : self::local_scheduler( 'as_schedule_recurring_action' );

		return array(
			// the plugin's own record of Start/Stop: "yes", "no", or empty when never set
			'start_flag'                => is_string( $flag ) && in_array( $flag, array( 'yes', 'no' ), true ) ? $flag : '',
			'runs_on'                   => $runs_on,
			// the recurring job that shares; null with the remote cron,
			// which keeps it off the site; a null next_run means it is not scheduled
			'job'                       => $remote ? null : self::job( 'rop_cron_job', $runs_on ),
			'one_time_jobs'             => $one_time,
			// other than "production", the plugin treats the site as
			// staging and holds back the shares of its own posts
			'environment_type'          => function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : '',
			// each of these also makes the plugin treat the site as staging
			'staging_constants'         => $constants,
			'remote_cron'               => array(
				'enabled'      => $remote,
				'registered'   => '' !== (string) get_option( 'rop_access_token', '' ),
				'terms_agreed' => filter_var( get_option( 'rop_remote_cron_terms_agree', false ), FILTER_VALIDATE_BOOLEAN ),
			),
			'linkedin_reconnect_notice' => ! in_array( get_option( 'rop_linkedin_refresh_token_notice', false ), array( false, '', array() ), true ),
		);
	}

	/**
	 * The scheduler the plugin gives a job to on this site: Action
	 * Scheduler when a plugin provides the function it schedules with.
	 *
	 * @param string $function The Action Scheduler function the plugin calls for this kind of job.
	 *
	 * @return string action_scheduler or wp_cron.
	 */
	static function local_scheduler( $function ) {
		return function_exists( $function ) ? 'action_scheduler' : 'wp_cron';
	}

	/**
	 * One job of the plugin, read from the scheduler that holds it.
	 *
	 * @param string $hook      Hook name.
	 * @param string $scheduler action_scheduler or wp_cron.
	 *
	 * @return array<string, mixed>|null Null when the site has no Action Scheduler table to read.
	 */
	static function job( $hook, $scheduler ) {
		if ( 'action_scheduler' === $scheduler ) {
			return TI_Parrot_Scheduler::action_event( $hook );
		}
		$event = TI_Parrot_Scheduler::cron_event( $hook );

		return null !== $event ? $event : array(
			'hook'            => $hook,
			'next_run'        => null,
			'overdue_minutes' => 0,
			'schedule'        => '',
		);
	}

	/**
	 * @param array<string, string> $aliases Account id => name.
	 *
	 * @return list<array{account: string, network: string, active: bool, account_type: string, is_company: bool, connected: string, own_app?: bool}>
	 */
	static function accounts( $aliases ) {
		$accounts = array();
		foreach ( array_slice( self::stored_accounts(), 0, self::MAX_ACCOUNTS ) as $stored ) {
			$account = $stored['account'];
			$known   = isset( $aliases[ $stored['id'] ] );
			$type    = isset( $account['account_type'] ) && is_string( $account['account_type'] ) ? $account['account_type'] : '';
			$created = isset( $account['created'] ) && is_string( $account['created'] ) ? $account['created'] : '';
			$entry   = array(
				'account'      => $known ? $aliases[ $stored['id'] ] : 'other',
				'network'      => $known ? $stored['network'] : 'other',
				'active'       => isset( $account['active'] ) && filter_var( $account['active'], FILTER_VALIDATE_BOOLEAN ),
				'account_type' => preg_match( '/^[a-z_]{1,40}$/', $type ) ? $type : '',
				'is_company'   => ! empty( $account['is_company'] ),
				// when the account was connected, as the plugin stores it
				'connected'    => preg_match( '#^\d{2}/\d{2}/\d{4} \d{2}:\d{2}$#', $created ) ? $created : '',
			);
			if ( 'twitter' === $stored['network'] && is_array( $stored['credentials'] ) ) {
				// X shares go through the Revive Social app unless the
				// site owner connected an X app of their own
				$entry['own_app'] = empty( $stored['credentials']['rop_auth_token'] ) && ! empty( $stored['credentials']['consumer_key'] );
			}
			$accounts[] = $entry;
		}

		return $accounts;
	}

	/**
	 * What waits to be shared, per account. The plugin queues one batch
	 * of posts for each planned slot.
	 *
	 * @param array<string, string> $aliases Account id => name.
	 *
	 * @return list<array{account: string, queued_batches: int, queued_posts: int, planned_slots: int, late_slots: int, next_slots: list<string>}>
	 */
	static function queue( $aliases ) {
		$queue    = self::stored( 'rop_queue', 'queue' );
		$timeline = self::stored( 'rop_schedules_data', 'rop_events_timeline' );
		// the plugin compares a slot with the site's wall clock, so lateness is judged the same way
		$late     = (int) current_time( 'timestamp' ) - self::LATE_SLOT_SECONDS;
		$rows     = array();
		foreach ( $aliases as $id => $alias ) {
			if ( count( $rows ) >= self::MAX_ACCOUNTS || ( ! isset( $queue[ $id ] ) && ! isset( $timeline[ $id ] ) ) ) {
				continue;
			}
			$planned = isset( $timeline[ $id ] ) && is_array( $timeline[ $id ] ) ? $timeline[ $id ] : array();
			$slots   = array_map( 'intval', array_filter( $planned, 'is_numeric' ) );
			sort( $slots );
			$late_slots = 0;
			$next       = array();
			foreach ( $slots as $slot ) {
				if ( $slot < $late ) {
					$late_slots++;
				}
				if ( count( $next ) < self::MAX_SLOTS ) {
					$next[] = gmdate( 'c', self::utc( $slot ) );
				}
			}
			$batches = isset( $queue[ $id ] ) && is_array( $queue[ $id ] ) ? $queue[ $id ] : array();
			$posts   = 0;
			foreach ( $batches as $batch ) {
				$posts += is_array( $batch ) ? count( $batch ) : 1;
			}
			$rows[] = array(
				'account'        => $alias,
				'queued_batches' => count( $batches ),
				'queued_posts'   => $posts,
				'planned_slots'  => count( $slots ),
				'late_slots'     => $late_slots,
				'next_slots'     => $next,
			);
		}

		return $rows;
	}

	/**
	 * The plugin stores a time as the site's wall clock read as if it
	 * were UTC. The site's timezone gives the real moment, with the
	 * offset that applied on that date.
	 *
	 * @param int|string $local A time as the plugin stores it.
	 *
	 * @return int Unix time.
	 */
	static function utc( $local ) {
		$zone = (string) get_option( 'timezone_string', '' );
		if ( '' === $zone ) {
			return (int) $local - (int) round( (float) get_option( 'gmt_offset', 0 ) * HOUR_IN_SECONDS );
		}
		$moment = date_create( gmdate( 'Y-m-d H:i:s', (int) $local ), timezone_open( $zone ) );

		return $moment ? (int) $moment->format( 'U' ) : (int) $local;
	}

	/**
	 * The sharing log, newest first. A message is never returned: it is
	 * read only to name the network and to match a known problem.
	 *
	 * @return array{stored_entries: int, successes: int, errors: int, last_success: string|null, last_error: string|null, entries: list<array{time: string|null, type: string, network: string, known_issue?: string, x_error?: string}>}
	 */
	static function log() {
		$stored = get_option( 'rop_logs', array() );
		$stored = is_array( $stored ) ? $stored : array();
		$counts = array(
			'success' => 0,
			'error'   => 0,
		);
		$last   = array(
			'success' => null,
			'error'   => null,
		);
		$entries = array();
		foreach ( array_reverse( $stored ) as $record ) {
			$type = is_array( $record ) && isset( $record['type'] ) ? $record['type'] : '';
			if ( ! isset( $counts[ $type ] ) ) {
				// "info" lines are progress notes of the plugin
				continue;
			}
			$time    = isset( $record['time'] ) && is_numeric( $record['time'] ) ? gmdate( 'c', self::utc( $record['time'] ) ) : null;
			$message = isset( $record['message'] ) && is_string( $record['message'] ) ? $record['message'] : '';
			$counts[ $type ]++;
			if ( null === $last[ $type ] ) {
				$last[ $type ] = $time;
			}
			if ( count( $entries ) >= self::MAX_LOG_ENTRIES ) {
				continue;
			}
			$entry = array(
				'time'    => $time,
				'type'    => $type,
				'network' => self::network_of( $message, $type ),
			);
			if ( 'error' === $type ) {
				$entry += self::error_facts( $message );
			}
			$entries[] = $entry;
		}

		return array(
			'stored_entries' => count( $stored ),
			'successes'      => $counts['success'],
			'errors'         => $counts['error'],
			'last_success'   => $last['success'],
			'last_error'     => $last['error'],
			'entries'        => $entries,
		);
	}

	/**
	 * @param string $message Log message.
	 * @param string $type    success or error.
	 *
	 * @return string A name from networks(), empty when the message names none.
	 */
	static function network_of( $message, $type ) {
		$names              = array_combine( self::networks(), self::networks() );
		$names['vkontakte'] = 'vk';
		// "Successfully shared {title} to {account} on {network} "
		if ( 'success' === $type ) {
			$named = preg_match( '/ on ([a-z]+)\s*$/i', $message, $match ) ? strtolower( $match[1] ) : '';
			$named = 'x' === $named ? 'twitter' : $named;

			return isset( $names[ $named ] ) ? $names[ $named ] : '';
		}
		if ( false !== strpos( $message, 'Error posting on X' ) ) {
			return 'twitter';
		}
		// error lines open with the network: "Bluesky create session API Error: …"
		$opening = strtolower( substr( $message, 0, 80 ) );
		foreach ( $names as $name => $network ) {
			if ( preg_match( '/\b' . $name . '\b/', $opening ) ) {
				return $network;
			}
		}

		return '';
	}

	/**
	 * API error texts the plugin explains to the site owner, each with
	 * the plugin's own explanation.
	 *
	 * @return array<string, string> Text found in the error => explanation.
	 */
	static function known_issues() {
		return array(
			'Only owners of the URL have the ability'                    => 'You need to verify your website with Facebook before sharing posts as article posts.',
			'manage_pages and publish_pages as an admin'                 => 'You need to put your Facebook app through review.',
			'The session has been invalidated because the user changed their password' => 'You need to reconnect your Facebook account.',
			'The \'manage_pages\' permission must be granted before impersonating' => 'You might need to reconnect your Facebook account.',
			'If posting to a group, requires app being installed in the group' => 'If posting to a page, then you might have to reconnect your Facebook account. If posting to a group then you need to install the Revive Social App on the group.',
			'Desktop applications only support the oauth_callback value' => 'Your Callback URL for your Twitter app might not be correct.',
			'Callback URL not approved for this client application'      => 'Your Callback URL for your Twitter app might not be correct.',
			'User is over daily status update limit'                     => 'You might be over your daily limit for sending tweets or our app has hit a limit.',
			'Invalid media_id: Some'                                     => 'Our plugin might be having an issue posting tweets with an image to your account.',
			'&#39;submitted-url&#39; can not be empty'                   => 'There might be an issue with link creations on your website.',
			'[ unauthorized_scope_error ] Scope "r_organization_social"' => 'You might need to reconnect your LinkedIn account.',
			'The token used in the request has expired'                  => 'You need to reconnect your LinkedIn account.',
			'You are using an old method of sharing to LinkedIn'         => 'You need to reconnect your LinkedIn account.',
			'Pinterest error (code: 429) with message: You have exceeded your rate limit' => 'You\'ve hit the Pinterest rate limit.',
			'Invalid parameter'                                          => 'There might be an issue with link creations on your website.',
		);
	}

	/**
	 * Error texts of X that say why a share failed. Only these words are
	 * ever returned for an X error.
	 *
	 * @return list<string>
	 */
	static function x_errors() {
		return array(
			'duplicate content', 'not permitted to perform this action', 'too many requests', 'rate limit',
			'daily limit', 'limit reached', 'unauthorized', 'forbidden', 'suspended', 'could not authenticate',
			'invalid or expired', 'invalid response from x server',
		);
	}

	/**
	 * What an error message may show: the plugin's explanation when the
	 * error is one it knows, and for X which known error X returned.
	 *
	 * @param string $message Log message.
	 *
	 * @return array{known_issue?: string, x_error?: string}
	 */
	static function error_facts( $message ) {
		$facts = array();
		foreach ( self::known_issues() as $text => $explanation ) {
			if ( false !== strpos( $message, $text ) ) {
				$facts['known_issue'] = $explanation;
				break;
			}
		}
		// "Error posting on X: {text from X} | Additional info: {response}"
		if ( preg_match( '/Error posting on X: (.*?) \| Additional info:/s', $message, $match ) ) {
			foreach ( self::x_errors() as $error ) {
				if ( false !== stripos( $match[1], $error ) ) {
					$facts['x_error'] = $error;
					break;
				}
			}
		}

		return $facts;
	}
}
