<?php
/**
 * State of the site's task schedulers: WP-Cron and Action Scheduler.
 *
 * Read with core functions and read-only queries on the Action
 * Scheduler table. No scheduler code is called, so a stuck or broken
 * scheduler can be read.
 *
 * Parse-compatible with legacy PHP: array() syntax, no closures.
 */

// @codingStandardsIgnoreStart
class TI_Parrot_Scheduler {
	// @codingStandardsIgnoreEnd

	// a due event waits for the next visit, so a short delay is normal
	const OVERDUE_AFTER = 600;

	const MAX_EVENTS = 40;

	const FAILED_WINDOW_DAYS = 7;

	/**
	 * Hook prefixes of the company's products.
	 *
	 * @return list<string>
	 */
	static function product_prefixes() {
		return array( 'rop_', 'feedzy_', 'optml_', 'visualizer_', 'swcfpc_', 'otter_', 'themeisle_', 'neve_', 'hestia_', 'hyve_', 'mpg_', 'ppom_', 'wpmm_', 'easy_mcp_ai_' );
	}

	/**
	 * @return array{wp_cron_disabled: bool, alternate_wp_cron: bool, events: int, overdue_events: int, longest_overdue_minutes: int, product_events: list<array{hook: string, next_run: string, overdue_minutes: int, schedule: string}>, action_scheduler: array{pending: int, overdue: int, longest_overdue_minutes: int, failed_recently: int}|null}
	 */
	static function facts() {
		$events  = self::cron_events();
		$overdue = 0;
		$longest = 0;
		$listed  = array();
		foreach ( $events as $event ) {
			if ( $event['overdue_minutes'] > 0 ) {
				$overdue++;
				$longest = max( $longest, $event['overdue_minutes'] );
			}
			if ( count( $listed ) < self::MAX_EVENTS && self::is_product_hook( $event['hook'] ) ) {
				$listed[] = $event;
			}
		}

		return array(
			'wp_cron_disabled'        => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			'alternate_wp_cron'       => defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON,
			'events'                  => count( $events ),
			'overdue_events'          => $overdue,
			'longest_overdue_minutes' => $longest,
			'product_events'          => $listed,
			'action_scheduler'        => self::action_scheduler_totals(),
		);
	}

	/**
	 * Every WP-Cron event, soonest first.
	 *
	 * @return list<array{hook: string, next_run: string, overdue_minutes: int, schedule: string}>
	 */
	static function cron_events() {
		$cron   = _get_cron_array();
		$events = array();
		if ( ! is_array( $cron ) ) {
			return $events;
		}
		ksort( $cron );
		foreach ( $cron as $timestamp => $hooks ) {
			if ( ! is_array( $hooks ) ) {
				continue;
			}
			foreach ( $hooks as $hook => $instances ) {
				foreach ( (array) $instances as $instance ) {
					$events[] = array(
						'hook'            => (string) $hook,
						'next_run'        => gmdate( 'c', (int) $timestamp ),
						'overdue_minutes' => self::overdue_minutes( (int) $timestamp ),
						'schedule'        => isset( $instance['schedule'] ) && is_string( $instance['schedule'] ) ? $instance['schedule'] : '',
					);
				}
			}
		}

		return $events;
	}

	/**
	 * @param int $timestamp When the event is due, UTC.
	 *
	 * @return int Whole minutes past due, 0 while the delay is still normal.
	 */
	static function overdue_minutes( $timestamp ) {
		$late = time() - $timestamp;

		return $late > self::OVERDUE_AFTER ? (int) floor( $late / 60 ) : 0;
	}

	/**
	 * @param string $hook Hook name.
	 *
	 * @return bool
	 */
	static function is_product_hook( $hook ) {
		foreach ( self::product_prefixes() as $prefix ) {
			if ( 0 === strpos( $hook, $prefix ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The next WP-Cron event of one hook.
	 *
	 * @param string $hook Hook name.
	 *
	 * @return array{hook: string, next_run: string, overdue_minutes: int, schedule: string}|null
	 */
	static function cron_event( $hook ) {
		foreach ( self::cron_events() as $event ) {
			if ( $hook === $event['hook'] ) {
				return $event;
			}
		}

		return null;
	}

	/**
	 * The Action Scheduler table, when it exists with the columns read here.
	 *
	 * @return string|null Table name.
	 */
	static function action_table() {
		global $wpdb;

		$table    = $wpdb->prefix . 'actionscheduler_actions';
		$previous = $wpdb->suppress_errors( true );
		$columns  = $wpdb->get_col( 'SHOW COLUMNS FROM `' . esc_sql( $table ) . '`' );
		$wpdb->suppress_errors( $previous );
		$needed = array( 'hook', 'status', 'scheduled_date_gmt', 'last_attempt_gmt' );

		return count( array_intersect( $needed, (array) $columns ) ) === count( $needed ) ? $table : null;
	}

	/**
	 * @return array{pending: int, overdue: int, longest_overdue_minutes: int, failed_recently: int}|null Null when the site has no Action Scheduler table.
	 */
	static function action_scheduler_totals() {
		return self::action_counts( '' );
	}

	/**
	 * Pending actions and the actions that failed in the last days, of
	 * one hook or of every hook.
	 *
	 * @param string $hook Hook name, empty for every hook.
	 *
	 * @return array{pending: int, overdue: int, longest_overdue_minutes: int, failed_recently: int}|null Null when the site has no Action Scheduler table.
	 */
	static function action_counts( $hook ) {
		global $wpdb;

		$table = self::action_table();
		if ( null === $table ) {
			return null;
		}
		$table  = '`' . esc_sql( $table ) . '`';
		$filter = '' === $hook ? '' : $wpdb->prepare( ' AND hook = %s', $hook );
		$due    = gmdate( 'Y-m-d H:i:s', time() - self::OVERDUE_AFTER );
		$since  = gmdate( 'Y-m-d H:i:s', time() - self::FAILED_WINDOW_DAYS * DAY_IN_SECONDS );
		$oldest = $wpdb->get_var( $wpdb->prepare( "SELECT MIN(scheduled_date_gmt) FROM {$table} WHERE status = 'pending' AND scheduled_date_gmt < %s", $due ) . $filter );

		return array(
			'pending'                 => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status = 'pending'" . $filter ),
			'overdue'                 => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = 'pending' AND scheduled_date_gmt < %s", $due ) . $filter ),
			'longest_overdue_minutes' => null === $oldest ? 0 : self::overdue_minutes( (int) strtotime( $oldest . ' UTC' ) ),
			'failed_recently'         => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = 'failed' AND last_attempt_gmt > %s", $since ) . $filter ),
		);
	}

	/**
	 * The next pending and the last completed action of one hook.
	 *
	 * @param string $hook Hook name.
	 *
	 * @return array{hook: string, next_run: string|null, overdue_minutes: int, last_completed: string|null, pending: int, failed_recently: int}|null Null when the site has no Action Scheduler table.
	 */
	static function action_event( $hook ) {
		global $wpdb;

		$counts = self::action_counts( $hook );
		if ( null === $counts ) {
			return null;
		}
		$table = '`' . esc_sql( self::action_table() ) . '`';
		$next  = $wpdb->get_var( $wpdb->prepare( "SELECT MIN(scheduled_date_gmt) FROM {$table} WHERE status = 'pending' AND hook = %s", $hook ) );
		$last  = $wpdb->get_var( $wpdb->prepare( "SELECT MAX(last_attempt_gmt) FROM {$table} WHERE status = 'complete' AND hook = %s", $hook ) );

		return array(
			'hook'            => $hook,
			'next_run'        => self::iso( $next ),
			'overdue_minutes' => null === self::iso( $next ) ? 0 : self::overdue_minutes( (int) strtotime( $next . ' UTC' ) ),
			'last_completed'  => self::iso( $last ),
			'pending'         => $counts['pending'],
			'failed_recently' => $counts['failed_recently'],
		);
	}

	/**
	 * @param string|null $mysql_gmt A `Y-m-d H:i:s` time in UTC.
	 *
	 * @return string|null ISO 8601, null for an empty or zero date.
	 */
	static function iso( $mysql_gmt ) {
		$timestamp = is_string( $mysql_gmt ) && 0 !== strpos( $mysql_gmt, '0000' ) ? strtotime( $mysql_gmt . ' UTC' ) : false;

		return false === $timestamp ? null : gmdate( 'c', $timestamp );
	}
}
