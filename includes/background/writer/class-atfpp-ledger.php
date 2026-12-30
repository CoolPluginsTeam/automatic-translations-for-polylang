<?php
/**
 * Ledger of what each translated post was translated from, and the status of each translation pair.
 *
 * @package ATFPP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ATFPP_Ledger' ) ) {
	/**
	 * Two tables, both written only through this class:
	 *
	 * - `atfpp_ledger`: one row for each line (segment ref) of a pair (kind, source id, target language): the hash of
	 *   the source line it was translated from, the field and where the translation came from. The row `~layout` holds a
	 *   hash of the page with every text blanked, so a change that is not text can be seen too.
	 * - `atfpp_pairs`: one row for each pair with its status (`tracked`), the dates and a warnings flag.
	 *
	 * This plugin only writes them. AutoPoly Pro reads the same tables to tell which translated pages are outdated, so a
	 * site that moves from the free plugin to Pro keeps the knowledge of what was translated from what.
	 *
	 * Nothing here hooks into WordPress, calls an AI or saves a post. `kind` is `post`; languages are Polylang language slugs.
	 */
	final class ATFPP_Ledger {

		/**
		 * The ref of the row that holds the layout hash.
		 */
		const LAYOUT_REF = '~layout';

		/**
		 * Longest ref the column holds. A longer ref is stored as `~` plus the first 40 characters of its sha256.
		 */
		const MAX_REF = 191;

		/**
		 * Rows written in one query.
		 */
		const CHUNK = 100;

		const STATUS_TRACKED = 'tracked';

		/**
		 * Where a translation came from.
		 */
		const ORIGINS = array( 'ai', 'browser', 'popup', 'legacy', 'baseline' );

		/**
		 * The values of the `field` column.
		 */
		const FIELDS = array( 'title', 'content', 'excerpt', 'meta', 'term', 'media', 'slug', 'layout' );

		/**
		 * Write the ledger of a pair after its translation was written, and set the pair to `tracked`.
		 *
		 * The whole snapshot is written: the rows of refs that are not in $rows are deleted, in one transaction.
		 *
		 * @param string  $kind         `post`.
		 * @param int     $source_id    Source post id.
		 * @param string  $target_lang  Target language slug.
		 * @param int     $target_id    Target post id.
		 * @param array[] $rows         Items with `ref`, `source_hash` (64 hex), `tm_key` (64 hex or empty), `field` and `origin` (all but ref and source_hash are optional).
		 * @param bool    $has_warnings Whether some lines could not be translated.
		 * @return int Number of ledger rows written.
		 */
		public static function record( $kind, $source_id, $target_lang, $target_id, array $rows, $has_warnings = false ) {
			global $wpdb;

			$source_id = absint( $source_id );
			$target_id = absint( $target_id );
			$target    = self::language( $target_lang );

			if ( ! self::valid_pair( $kind, $source_id, $target ) || $target_id < 1 ) {
				return 0;
			}

			$now     = current_time( 'mysql', true );
			$clean   = self::clean_rows( $rows );
			$ledger  = ATFPP_BG_Schema::table( 'ledger' );
			$written = 0;

			self::transaction( 'START TRANSACTION' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table, name is $wpdb->prefix plus a fixed suffix.
			$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$ledger} WHERE kind = %s AND source_id = %d AND target_lang = %s", $kind, $source_id, $target ) );

			if ( false === $deleted ) {
				self::transaction( 'ROLLBACK' );

				return 0;
			}

			foreach ( array_chunk( array_values( $clean ), self::CHUNK ) as $chunk ) {
				$marks  = array();
				$values = array();

				foreach ( $chunk as $row ) {
					$marks[] = '(%s,%d,%s,%s,%d,%s,%s,%s,%s,%s)';
					array_push( $values, $kind, $source_id, $target, $row['key'], $target_id, $row['source_hash'], $row['tm_key'], $row['field'], $row['origin'], $now );
				}

				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Own table, name is $wpdb->prefix plus a fixed suffix, ten placeholders for each row.
				$result = $wpdb->query(
					$wpdb->prepare(
						"INSERT INTO {$ledger} (kind, source_id, target_lang, segment_ref, target_id, source_hash, tm_key, field, origin, translated_at) VALUES " . implode( ',', $marks ) .
						' ON DUPLICATE KEY UPDATE target_id = VALUES(target_id), source_hash = VALUES(source_hash), tm_key = VALUES(tm_key), field = VALUES(field), origin = VALUES(origin), translated_at = VALUES(translated_at)',
						$values
					)
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

				if ( false === $result ) {
					self::transaction( 'ROLLBACK' );

					return 0;
				}

				$written += count( $chunk );
			}

			self::transaction( 'COMMIT' );

			self::write_pair( $kind, $source_id, $target, $target_id, $has_warnings, $now );

			return $written;
		}

		/**
		 * Delete the ledger rows and the pair row of a target (the target post was deleted).
		 *
		 * @param int $target_id Target post id.
		 * @return int Number of rows deleted.
		 */
		public static function forget_target( $target_id ) {
			global $wpdb;

			$target_id = absint( $target_id );

			if ( $target_id < 1 ) {
				return 0;
			}

			$ledger  = ATFPP_BG_Schema::table( 'ledger' );
			$pairs   = ATFPP_BG_Schema::table( 'pairs' );
			$deleted = 0;

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own tables, names are $wpdb->prefix plus a fixed suffix.
			$deleted += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$ledger} WHERE target_id = %d AND kind = %s", $target_id, 'post' ) );
			$deleted += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$pairs} WHERE target_id = %d AND kind = %s", $target_id, 'post' ) );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			return $deleted;
		}

		/**
		 * Delete the ledger rows and the pair rows of a source (the source post was deleted).
		 *
		 * @param int $source_id Source post id.
		 * @return int Number of rows deleted.
		 */
		public static function forget_source( $source_id ) {
			global $wpdb;

			$source_id = absint( $source_id );

			if ( $source_id < 1 ) {
				return 0;
			}

			$ledger  = ATFPP_BG_Schema::table( 'ledger' );
			$pairs   = ATFPP_BG_Schema::table( 'pairs' );
			$deleted = 0;

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own tables, names are $wpdb->prefix plus a fixed suffix.
			$deleted += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$ledger} WHERE kind = %s AND source_id = %d", 'post', $source_id ) );
			$deleted += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$pairs} WHERE kind = %s AND source_id = %d", 'post', $source_id ) );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			return $deleted;
		}

		/**
		 * `deleted_post`: a post was deleted for good, so the rows of the ledger and the pairs table that name it, as a translation or as a
		 * source, are removed. The other pages of a pair stay as they are.
		 *
		 * @param int $post_id The deleted post.
		 * @return void
		 */
		public static function on_deleted_post( $post_id ) {
			if ( wp_is_post_revision( $post_id ) ) {
				return;
			}

			self::forget_target( $post_id );
			self::forget_source( $post_id );
		}

		/**
		 * The field of a segment ref: the first part of the path (title, excerpt, meta), `layout` for the layout row, and
		 * `content` for the content of a block or Elementor page.
		 *
		 * @param string $ref Segment ref.
		 * @return string One of FIELDS.
		 */
		public static function field_for_ref( $ref ) {
			if ( self::LAYOUT_REF === $ref ) {
				return 'layout';
			}

			$first = strtolower( (string) strtok( (string) $ref, '/' ) );

			return in_array( $first, array( 'title', 'excerpt', 'slug', 'meta', 'term', 'media' ), true ) ? $first : 'content';
		}

		/**
		 * The ref as it is stored: a ref over MAX_REF characters becomes `~` plus the first 40 characters of its sha256.
		 *
		 * @param string $ref Segment ref.
		 * @return string
		 */
		public static function ref_key( $ref ) {
			$ref = (string) $ref;

			return strlen( $ref ) > self::MAX_REF ? '~' . substr( hash( 'sha256', $ref ), 0, 40 ) : $ref;
		}

		/**
		 * Valid rows of record(), by stored ref.
		 *
		 * @param array[] $rows Rows as given to record().
		 * @return array[] Rows with `key`, `source_hash`, `tm_key`, `field` and `origin`.
		 */
		private static function clean_rows( array $rows ) {
			$clean = array();

			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) || empty( $row['ref'] ) || ! is_string( $row['ref'] ) || empty( $row['source_hash'] ) || ! is_string( $row['source_hash'] ) || ! self::is_hash( $row['source_hash'], 64 ) ) {
					continue;
				}

				$tm_key = isset( $row['tm_key'] ) && is_string( $row['tm_key'] ) && self::is_hash( $row['tm_key'], 64 ) ? $row['tm_key'] : '';
				$field  = isset( $row['field'] ) && in_array( $row['field'], self::FIELDS, true ) ? $row['field'] : self::field_for_ref( $row['ref'] );
				$origin = isset( $row['origin'] ) && in_array( $row['origin'], self::ORIGINS, true ) ? $row['origin'] : 'ai';
				$key    = self::ref_key( $row['ref'] );

				$clean[ $key ] = array(
					'key'         => $key,
					'source_hash' => $row['source_hash'],
					'tm_key'      => $tm_key,
					'field'       => $field,
					'origin'      => $origin,
				);
			}

			return $clean;
		}

		/**
		 * Create the pair row or update it after a translation was recorded: the pair is `tracked`, nothing changed since.
		 *
		 * @param string $kind         `post`.
		 * @param int    $source_id    Source id.
		 * @param string $target       Target language slug.
		 * @param int    $target_id    Target id.
		 * @param bool   $has_warnings The warnings flag.
		 * @param string $now          Now, as a UTC datetime.
		 * @return void
		 */
		private static function write_pair( $kind, $source_id, $target, $target_id, $has_warnings, $now ) {
			global $wpdb;

			$pairs = ATFPP_BG_Schema::table( 'pairs' );
			$flag  = $has_warnings ? 1 : 0;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table, name is $wpdb->prefix plus a fixed suffix.
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$pairs} (kind, source_id, target_lang, target_id, status, changed_fields, changed_count, outdated_at, last_translated, has_warnings) VALUES (%s, %d, %s, %d, %s, '', 0, NULL, %s, %d) ON DUPLICATE KEY UPDATE target_id = VALUES(target_id), status = VALUES(status), changed_fields = '', changed_count = 0, outdated_at = NULL, last_translated = VALUES(last_translated), has_warnings = VALUES(has_warnings)", $kind, $source_id, $target, $target_id, self::STATUS_TRACKED, $now, $flag ) );
		}

		/**
		 * Run a transaction statement (START TRANSACTION, COMMIT or ROLLBACK).
		 *
		 * @param string $statement One of the three fixed statements.
		 * @return void
		 */
		private static function transaction( $statement ) {
			global $wpdb;

			if ( in_array( $statement, array( 'START TRANSACTION', 'COMMIT', 'ROLLBACK' ), true ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- A fixed statement, no input.
				$wpdb->query( $statement );
			}
		}

		/**
		 * A language slug as it is used in columns.
		 *
		 * @param string $language Slug.
		 * @return string
		 */
		private static function language( $language ) {
			return strtolower( trim( (string) $language ) );
		}

		/**
		 * Whether a pair can be stored: kind post, an id, and a language of 1 to 20 characters.
		 *
		 * @param string $kind      Kind.
		 * @param int    $source_id Source id.
		 * @param string $target    Target language slug, already normalized.
		 * @return bool
		 */
		private static function valid_pair( $kind, $source_id, $target ) {
			return 'post' === $kind && $source_id > 0 && '' !== $target && strlen( $target ) <= 20;
		}

		/**
		 * Whether a string is a hash: only the characters a-f and 0-9, exactly $length of them. A pattern that ends with an
		 * unescaped dollar sign also matches before one line feed at the very end, so such a line feed is allowed too.
		 *
		 * @param string $text   String.
		 * @param int    $length Number of characters.
		 * @return bool
		 */
		private static function is_hash( $text, $length ) {
			$text = (string) $text;
			if ( '' !== $text && "\n" === substr( $text, -1 ) ) {
				$text = substr( $text, 0, -1 );
			}
			if ( strlen( $text ) !== $length ) {
				return false;
			}
			for ( $i = 0; $i < $length; $i++ ) {
				$c = $text[ $i ];
				if ( ! ( ( $c >= '0' && $c <= '9' ) || ( $c >= 'a' && $c <= 'f' ) ) ) {
					return false;
				}
			}
			return true;
		}
	}
}
