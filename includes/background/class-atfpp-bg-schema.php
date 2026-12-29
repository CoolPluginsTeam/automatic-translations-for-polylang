<?php
/**
 * Database schema for the background translation engine.
 *
 * @package ATFPP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ATFPP_BG_Schema' ) ) {
	/**
	 * Creates and upgrades the background translation tables.
	 *
	 * Tables: jobs, runs, slots, tm (translation memory), ledger and pairs.
	 * All of them use the current site's table prefix, so every site of a
	 * multisite network gets its own set.
	 */
	final class ATFPP_BG_Schema {

		/**
		 * Schema version. Raise it whenever a table definition changes.
		 *
		 * @var string
		 */
		const DB_VERSION = '1.0.0';

		/**
		 * Option that stores the installed schema version.
		 *
		 * @var string
		 */
		const DB_VERSION_OPTION = 'atfpp_bg_db_version';

		/**
		 * Number of worker slots seeded into the slots table.
		 *
		 * @var int
		 */
		const SLOT_COUNT = 2;

		/**
		 * Full table name for a short table key.
		 *
		 * @param string $name Short name: jobs, runs, slots, tm, ledger or pairs.
		 * @return string
		 */
		public static function table( $name ) {
			global $wpdb;

			return $wpdb->prefix . 'atfpp_' . $name;
		}

		/**
		 * Create or update all tables, seed the slots and store the schema version.
		 *
		 * @return void
		 */
		public static function install() {
			global $wpdb;

			require_once ABSPATH . 'wp-admin/includes/upgrade.php';

			$collate = $wpdb->get_charset_collate();
			$jobs    = self::table( 'jobs' );
			$runs    = self::table( 'runs' );
			$slots   = self::table( 'slots' );
			$tm      = self::table( 'tm' );
			$ledger  = self::table( 'ledger' );
			$pairs   = self::table( 'pairs' );

			// dbDelta() must be called once per table. Index names avoid SQL keywords.
			dbDelta(
				"CREATE TABLE {$jobs} (
				job_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				run_id bigint(20) unsigned NOT NULL DEFAULT 0,
				kind varchar(8) NOT NULL DEFAULT 'post',
				source_id bigint(20) unsigned NOT NULL DEFAULT 0,
				target_id bigint(20) unsigned DEFAULT NULL,
				source_lang varchar(20) NOT NULL DEFAULT '',
				target_lang varchar(20) NOT NULL DEFAULT '',
				provider varchar(32) NOT NULL DEFAULT '',
				model varchar(191) DEFAULT NULL,
				runner varchar(8) NOT NULL DEFAULT 'server',
				mode varchar(16) NOT NULL DEFAULT 'new',
				state varchar(16) NOT NULL DEFAULT 'queued',
				attempts smallint(5) unsigned NOT NULL DEFAULT 0,
				last_error text DEFAULT NULL,
				warnings longtext DEFAULT NULL,
				segment_count int(11) NOT NULL DEFAULT 0,
				segments_done int(11) NOT NULL DEFAULT 0,
				char_count bigint(20) unsigned NOT NULL DEFAULT 0,
				payload longtext DEFAULT NULL,
				partial longtext DEFAULT NULL,
				claim_token varchar(64) DEFAULT NULL,
				lease_until datetime DEFAULT NULL,
				next_attempt_at datetime DEFAULT NULL,
				queued_at datetime NOT NULL,
				touched_at datetime NOT NULL,
				closed_at datetime DEFAULT NULL,
				created_by bigint(20) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (job_id),
				KEY state_lookup (state, job_id),
				KEY run_id (run_id),
				KEY pair_lookup (kind, source_id, target_lang),
				KEY lease_until (lease_until),
				KEY next_attempt_at (next_attempt_at),
				KEY created_by (created_by)
			) {$collate};"
			);

			dbDelta(
				"CREATE TABLE {$runs} (
				run_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				created_by bigint(20) unsigned NOT NULL DEFAULT 0,
				provider varchar(32) NOT NULL DEFAULT '',
				mode varchar(16) NOT NULL DEFAULT 'new',
				kind varchar(8) NOT NULL DEFAULT 'post',
				total int(11) NOT NULL DEFAULT 0,
				done int(11) NOT NULL DEFAULT 0,
				warned int(11) NOT NULL DEFAULT 0,
				failed int(11) NOT NULL DEFAULT 0,
				skipped int(11) NOT NULL DEFAULT 0,
				cancelled int(11) NOT NULL DEFAULT 0,
				state varchar(8) NOT NULL DEFAULT 'open',
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (run_id)
			) {$collate};"
			);

			dbDelta(
				"CREATE TABLE {$slots} (
				slot_id tinyint(3) unsigned NOT NULL,
				token varchar(64) DEFAULT NULL,
				lease_until datetime DEFAULT NULL,
				PRIMARY KEY  (slot_id)
			) {$collate};"
			);

			dbDelta(
				"CREATE TABLE {$tm} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				tm_key char(64) NOT NULL,
				source_text longtext NOT NULL,
				translated longtext NOT NULL,
				from_lang varchar(20) NOT NULL DEFAULT '',
				to_lang varchar(20) NOT NULL DEFAULT '',
				provider varchar(32) NOT NULL DEFAULT '',
				model varchar(191) NOT NULL DEFAULT '',
				origin varchar(12) NOT NULL DEFAULT 'ai',
				settings_hash varchar(16) NOT NULL DEFAULT '',
				created_at datetime NOT NULL,
				last_used_at datetime DEFAULT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY tm_key (tm_key),
				KEY reuse (from_lang, to_lang),
				KEY last_used_at (last_used_at)
			) {$collate};"
			);

			dbDelta(
				"CREATE TABLE {$ledger} (
				kind varchar(8) NOT NULL DEFAULT 'post',
				source_id bigint(20) unsigned NOT NULL DEFAULT 0,
				target_lang varchar(20) NOT NULL DEFAULT '',
				segment_ref varchar(191) NOT NULL DEFAULT '',
				target_id bigint(20) unsigned NOT NULL DEFAULT 0,
				source_hash char(64) NOT NULL DEFAULT '',
				tm_key char(64) NOT NULL DEFAULT '',
				field varchar(32) NOT NULL DEFAULT '',
				origin varchar(16) NOT NULL DEFAULT 'ai',
				translated_at datetime NOT NULL,
				PRIMARY KEY  (kind, source_id, target_lang, segment_ref),
				KEY target_id (target_id),
				KEY tm_key (tm_key)
			) {$collate};"
			);

			dbDelta(
				"CREATE TABLE {$pairs} (
				kind varchar(8) NOT NULL DEFAULT 'post',
				source_id bigint(20) unsigned NOT NULL DEFAULT 0,
				target_lang varchar(20) NOT NULL DEFAULT '',
				target_id bigint(20) unsigned NOT NULL DEFAULT 0,
				status varchar(12) NOT NULL DEFAULT 'untracked',
				changed_fields varchar(191) NOT NULL DEFAULT '',
				changed_count int(11) NOT NULL DEFAULT 0,
				outdated_at datetime DEFAULT NULL,
				last_translated datetime DEFAULT NULL,
				has_warnings tinyint(1) NOT NULL DEFAULT 0,
				PRIMARY KEY  (kind, source_id, target_lang),
				KEY status (status),
				KEY target_id (target_id)
			) {$collate};"
			);

			$existing = self::existing_tables();

			if ( in_array( strtolower( $slots ), $existing, true ) ) {
				self::seed_slots();
			}

			foreach ( array( $jobs, $runs, $slots, $tm, $ledger, $pairs ) as $required ) {
				if ( ! in_array( strtolower( $required ), $existing, true ) ) {
					return;
				}
			}

			// delete + add (not update_option): before WP 6.4 update_option() keeps the old autoload value when the value is unchanged.
			delete_option( self::DB_VERSION_OPTION );
			add_option( self::DB_VERSION_OPTION, self::DB_VERSION, '', 'yes' );
		}

		/**
		 * Run install() only when the stored schema version differs from DB_VERSION.
		 *
		 * @return void
		 */
		public static function maybe_upgrade() {
			if ( self::DB_VERSION !== (string) get_option( self::DB_VERSION_OPTION, '' ) ) {
				self::install();
			}
		}

		/**
		 * Lower-cased names of the existing tables that start with this plugin's table prefix.
		 *
		 * @return string[]
		 */
		private static function existing_tables() {
			global $wpdb;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A cached answer would defeat the purpose of checking that the tables exist.
			$found = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( self::table( '' ) ) . '%' ) );

			return array_map( 'strtolower', $found );
		}

		/**
		 * Insert the worker slot rows. Existing rows are left untouched.
		 *
		 * @return void
		 */
		private static function seed_slots() {
			global $wpdb;

			$table = self::table( 'slots' );

			for ( $slot_id = 1; $slot_id <= self::SLOT_COUNT; $slot_id++ ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Table is created by this class and rows are seeded once.
				$wpdb->query(
					$wpdb->prepare(
						// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is $wpdb->prefix plus a fixed suffix, never user input. The %i placeholder needs WP 6.2 and the plugin supports WP 5.0.
						"INSERT IGNORE INTO {$table} ( slot_id, token, lease_until ) VALUES ( %d, NULL, NULL )",
						$slot_id
					)
				);
			}
		}
	}
}
