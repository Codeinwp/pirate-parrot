<?php
/**
 * Stored records of Hyve (hyve-lite, with or without the paid add-on):
 * which service answers the chat and whether it is set up, how much is in
 * the knowledge base and in what state, and how much the chat is used.
 *
 * Read from wp_options, wp_postmeta and Hyve's own table with core
 * functions only. The one Hyve function called is its own read-only check
 * that the values it stored encrypted can still be read.
 *
 * Hyve stores service credentials beside its settings, and its threads,
 * leads and unanswered questions hold what visitors wrote. So nothing is
 * copied through: each output field is a count, a time, a switch or a
 * value from a fixed list.
 *
 * Parse-compatible with legacy PHP: array() syntax, no closures.
 */

// @codingStandardsIgnoreStart
class TI_Parrot_Hyve {
	// @codingStandardsIgnoreEnd

	const SLUG = 'hyve-lite';

	const LABEL = 'Hyve';

	const MAX_TEXT_LENGTH = 60;

	const MAX_CHUNK_GROUPS = 20;

	/**
	 * Whether Hyve has ever stored its data on this site.
	 *
	 * @return bool
	 */
	static function is_installed() {
		global $wpdb;

		return false !== get_option( 'hyve_settings', false ) || false !== get_option( $wpdb->prefix . 'hyve_db_version', false );
	}

	/**
	 * Everything /products/hyve-lite adds to its response.
	 *
	 * @return array{service: array<string, mixed>, knowledge_base: array<string, mixed>, chat: array<string, int>}
	 */
	static function collect() {
		return array(
			'service'        => self::service(),
			'knowledge_base' => self::knowledge_base(),
			'chat'           => self::chat(),
		);
	}

	/**
	 * Which service answers the chat, and whether the site is set up for it.
	 *
	 * @return array<string, mixed>
	 */
	static function service() {
		$settings = get_option( 'hyve_settings', array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		// a site that never chose runs on its own OpenAI account
		$mode = isset( $settings['ai_mode'] ) && 'hyve_connect' === $settings['ai_mode'] ? 'hyve_connect' : 'self_hosted';

		// Hyve searches Qdrant only while this flag is `active`; it turns
		// the flag off after a connection error and keeps the saved account
		$store = 'active' === get_option( 'hyve_qdrant_status', 'inactive' ) ? 'qdrant' : 'site_database';

		$service = array(
			'mode'                 => $mode,
			'openai_account'       => empty( $settings['api_key'] ) ? 'not_set' : 'set',
			'qdrant_account'       => empty( $settings['qdrant_api_key'] ) || empty( $settings['qdrant_endpoint'] ) ? 'not_set' : 'set',
			'knowledge_base_store' => 'hyve_connect' === $mode ? 'hyve_connect' : $store,
			// true: the site's salts changed, so every saved service
			// account reads as empty although it is stored
			'saved_accounts_unreadable' => null,
			'connect_site_registered'   => '' !== (string) get_option( 'hyve_connect_site_token', '' ),
			'connect_deletes_waiting'   => count( (array) get_option( 'hyve_connect_pending_deletes', array() ) ),
			// what Hyve last heard from its hosted service; kept for minutes only
			'connect_last_answer'       => self::connect_last_answer(),
		);

		$check = array( '\ThemeIsle\HyveLite\Encryption', 'has_key_changed' );
		if ( is_callable( $check ) ) {
			$service['saved_accounts_unreadable'] = (bool) call_user_func( $check );
		}

		return $service;
	}

	/**
	 * @return array<string, mixed>|null Null when Hyve holds no recent answer.
	 */
	static function connect_last_answer() {
		$stats = get_transient( 'hyve_connect_stats' );
		if ( ! is_array( $stats ) ) {
			return null;
		}

		$answer = array( 'reachable' => ! ( isset( $stats['service'] ) && 'error' === $stats['service'] ) );
		$kb     = isset( $stats['kb'] ) && is_array( $stats['kb'] ) ? $stats['kb'] : array();

		if ( isset( $kb['chunks'] ) ) {
			$answer['chunks'] = (int) $kb['chunks'];
		}
		if ( isset( $kb['state'] ) && is_scalar( $kb['state'] ) ) {
			$answer['state'] = self::text( $kb['state'] );
		}
		if ( isset( $kb['storage'] ) && is_array( $kb['storage'] ) ) {
			$answer['storage_limit'] = isset( $kb['storage']['limit'] ) ? (int) $kb['storage']['limit'] : null;
			$answer['storage_used']  = isset( $kb['storage']['used'] ) ? (int) $kb['storage']['used'] : null;
		}

		return $answer;
	}

	/**
	 * How many sources are in the knowledge base and in what state, and
	 * the chunks Hyve keeps in its own table.
	 *
	 * @return array{sources: array<string, int>, chunks: list<array{status: string, store: string, count: int}>|null}
	 */
	static function knowledge_base() {
		global $wpdb;

		// output name => the post meta Hyve sets on a source
		$states = array(
			'added'             => '_hyve_added',
			'changed_since'     => '_hyve_needs_update',
			'moderation_failed' => '_hyve_moderation_failed',
			'processing_error'  => '_hyve_processing_error',
			'being_processed'   => '_hyve_post_processing',
			// on Hyve Connect a source is in the knowledge base once it is synced
			'synced_to_connect' => '_hyve_connect_synced_hash',
		);

		$sources = array_fill_keys( array_keys( $states ), 0 );
		$names   = array_flip( $states );
		$rows    = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one %s per fixed meta key.
			$wpdb->prepare( "SELECT meta_key, COUNT(DISTINCT post_id) AS total FROM {$wpdb->postmeta} WHERE meta_key IN (" . implode( ',', array_fill( 0, count( $states ), '%s' ) ) . ') GROUP BY meta_key', array_values( $states ) )
		);
		foreach ( (array) $rows as $row ) {
			$sources[ $names[ $row->meta_key ] ] = (int) $row->total;
		}

		return array(
			'sources' => $sources,
			'chunks'  => self::chunks(),
		);
	}

	/**
	 * Hyve's own table holds one row per chunk of a source. On Hyve
	 * Connect a row is removed once it is synced, so an empty table is
	 * normal there.
	 *
	 * @return list<array{status: string, store: string, count: int}>|null Null when the table does not exist.
	 */
	static function chunks() {
		global $wpdb;

		$table = $wpdb->prefix . 'hyve';

		// a site without the table answers with an error, which is not one here
		$errors = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is the site prefix plus a fixed word.
		$columns = (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`" );
		$wpdb->suppress_errors( $errors );
		if ( empty( $columns ) ) {
			return null;
		}

		// the store column came with a later version of the table
		$store = in_array( 'storage', $columns, true ) ? 'storage' : "'WordPress'";
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above; $store is one of two fixed strings.
		$rows = $wpdb->get_results( "SELECT post_status AS status, {$store} AS store, COUNT(*) AS total FROM `{$table}` GROUP BY status, store LIMIT " . self::MAX_CHUNK_GROUPS );

		$chunks = array();
		foreach ( (array) $rows as $row ) {
			$chunks[] = array(
				// scheduled: not embedded yet; processed: searchable; failed: given up
				'status' => self::text( $row->status ),
				'store'  => self::text( $row->store ),
				'count'  => (int) $row->total,
			);
		}

		return $chunks;
	}

	/**
	 * How much the chat is used.
	 *
	 * @return array{threads: int, messages: int, unanswered_questions: int}
	 */
	static function chat() {
		global $wpdb;

		$unanswered = get_option( 'hyve_unanswered_questions', array() );

		return array(
			'threads'              => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'hyve_threads' AND post_status = 'publish'" ),
			'messages'             => (int) $wpdb->get_var( "SELECT SUM(CAST(meta_value AS UNSIGNED)) FROM {$wpdb->postmeta} WHERE meta_key = '_hyve_thread_count'" ),
			// questions the knowledge base had no answer for; Hyve keeps the last 40
			'unanswered_questions' => is_array( $unanswered ) ? count( $unanswered ) : 0,
		);
	}

	/**
	 * @param mixed $value Scalar.
	 *
	 * @return string
	 */
	static function text( $value ) {
		return substr( sanitize_key( (string) $value ), 0, self::MAX_TEXT_LENGTH );
	}
}
