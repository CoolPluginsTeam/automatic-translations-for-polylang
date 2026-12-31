<?php
/**
 * The jobs of the translation queue: one row for each post or term in one target language.
 *
 * @package ATFPP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ATFPP_Queue_Table' ) ) {
	/**
	 * Everything that reads or writes the table `atfpp_jobs` goes through this class. It knows the states and the rules of
	 * a job and nothing else: it does not call an AI, does not write a post and does not hook into WordPress.
	 *
	 * Claiming. A tab takes a job with ONE `UPDATE` that sets a random token and a lease, and the conditions of the
	 * job (state, time, lease) are in the `WHERE` of that same statement, so two tabs that ask at the same moment can
	 * not both get it. The lease is how a closed tab is noticed: a job in `browser_run` whose lease ran out is given back
	 * to `browser_wait`.
	 *
	 * Token. Every write of a tab needs the token of its claim, so a tab whose lease ran out and whose job was taken by
	 * another tab can not change the job any more.
	 *
	 * Time. All times are UTC and the lease is compared with the clock of PHP, never with `NOW()`.
	 */
	final class ATFPP_Queue_Table {

		const STATE_QUEUED       = 'queued';
		const STATE_CLAIMED      = 'claimed';
		const STATE_TRANSLATING  = 'translating';
		const STATE_PARKED       = 'parked';
		const STATE_WRITING      = 'writing';
		const STATE_DONE         = 'done';
		const STATE_DONE_WARN    = 'done_warn';
		const STATE_FAILED       = 'failed';
		const STATE_CANCELLING   = 'cancelling';
		const STATE_CANCELLED    = 'cancelled';
		const STATE_SKIPPED      = 'skipped';
		const STATE_BROWSER_WAIT = 'browser_wait';
		const STATE_BROWSER_RUN  = 'browser_run';

		const RUNNER_BROWSER = 'browser';

		/**
		 * States in which a job is finished. Nothing changes a job in these states except the Retry button.
		 */
		const FINAL_STATES = array( self::STATE_DONE, self::STATE_DONE_WARN, self::STATE_FAILED, self::STATE_CANCELLED, self::STATE_SKIPPED );

		/**
		 * States in which a worker holds the job. They have a lease.
		 */
		const IN_FLIGHT_STATES = array( self::STATE_CLAIMED, self::STATE_TRANSLATING, self::STATE_WRITING );

		/**
		 * States in which nobody holds the job and the job can be cancelled at once.
		 */
		const IDLE_STATES = array( self::STATE_QUEUED, self::STATE_PARKED, self::STATE_BROWSER_WAIT );

		/**
		 * Columns a worker may write with edit_if_claimed(). The columns of the claim (state, token, lease,
		 * attempts, closed_at) are written only by the methods of this class that own them.
		 */
		const WORKER_COLUMNS = array( 'target_id', 'model', 'last_error', 'warnings', 'segment_count', 'segments_done', 'char_count', 'payload', 'partial', 'next_attempt_at' );

		/**
		 * States a worker may move its own job to with edit_if_claimed().
		 */
		const WORKER_STATES = array( self::STATE_TRANSLATING, self::STATE_WRITING );

		/**
		 * The sort keys of list_jobs() and the SQL each one stands for (only these strings reach the query).
		 */
		const SORT_COLUMNS = array(
			'job_id'   => 'job_id',
			'title'    => 'COALESCE( p.post_title, t.name )',
			'language' => 'target_lang',
			'provider' => 'provider',
			'state'    => 'state',
			'queued'   => 'queued_at',
		);

		/**
		 * Columns of a row that add() writes.
		 */
		const ADD_COLUMNS = array( 'run_id', 'kind', 'source_id', 'target_id', 'source_lang', 'target_lang', 'provider', 'model', 'runner', 'mode', 'state', 'last_error', 'warnings', 'segment_count', 'char_count', 'payload', 'created_by', 'next_attempt_at' );

		/**
		 * Columns that hold JSON. An array given for one of them is encoded.
		 */
		const JSON_COLUMNS = array( 'warnings', 'payload', 'partial' );

		/**
		 * Most characters of the message of a job (`last_error`).
		 */
		const MAX_MESSAGE = 2000;

		/**
		 * Columns that every read returns. `payload` and `partial` can be hundreds of kilobytes, so they are read on their
		 * own with read_payload() and read_partial().
		 */
		const LIGHT_COLUMNS = 'job_id, run_id, kind, source_id, target_id, source_lang, target_lang, provider, model, runner, mode, state, attempts, last_error, warnings, segment_count, segments_done, char_count, claim_token, lease_until, next_attempt_at, queued_at, touched_at, closed_at, created_by';

		/**
		 * Lease of a browser job, in seconds.
		 */
		const BROWSER_LEASE = 120;

		/**
		 * How long a job stays in `cancelling` before it is closed without its worker, in minutes.
		 */
		const CANCELLING_EXPIRY_MINUTES = 10;

		/**
		 * How long add_unique() waits for the lock of a pair, in seconds.
		 */
		const LOCK_WAIT = 2;

		/**
		 * How many ready jobs claim_first() looks at, so a tab that lost a race can try the next one.
		 */
		const CLAIM_CANDIDATES = 5;

		/**
		 * How many jobs run_jobs() reads in one query; a larger run is read in several queries.
		 */
		const RUN_PAGE = 500;

		/**
		 * Make a job that a tab of the browser translates.
		 *
		 * @param array $args The columns of ADD_COLUMNS. `source_id`, `source_lang`, `target_lang` and `provider` are needed;
		 *                    the state is `browser_wait` or the one given (for example `skipped` with a `last_error`).
		 *                    `payload`, `warnings` may be arrays.
		 * @return int The job id, or 0 when the arguments are not valid or the row could not be written.
		 */
		public static function add( array $args ) {
			global $wpdb;

			$now = current_time( 'mysql', true );
			$row = array_merge(
				array(
					'run_id'          => 0,
					'kind'            => 'post',
					'source_id'       => 0,
					'source_lang'     => '',
					'target_lang'     => '',
					'provider'        => '',
					'runner'          => self::RUNNER_BROWSER,
					'mode'            => 'new',
					'segment_count'   => 0,
					'char_count'      => 0,
					'created_by'      => 0,
					'next_attempt_at' => $now,
				),
				array_intersect_key( $args, array_flip( self::ADD_COLUMNS ) )
			);

			if ( 'post' !== $row['kind'] || self::RUNNER_BROWSER !== $row['runner'] || 'new' !== $row['mode'] ) {
				return 0;
			}

			if ( empty( $args['state'] ) ) {
				$row['state'] = self::STATE_BROWSER_WAIT;
			}

			if ( ! in_array( $row['state'], self::all_states(), true ) || absint( $row['source_id'] ) < 1 || '' === $row['source_lang'] || '' === $row['target_lang'] ) {
				return 0;
			}

			if ( ! isset( $args['next_attempt_at'] ) ) {
				$row['next_attempt_at'] = null;
			}

			$row['queued_at']  = $now;
			$row['touched_at'] = $now;

			if ( in_array( $row['state'], self::FINAL_STATES, true ) ) {
				$row['closed_at'] = $now;
			}

			$row = self::encode( $row );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The queue is its own table.
			$written = $wpdb->insert( ATFPP_BG_Schema::table( 'jobs' ), $row );

			return $written ? (int) $wpdb->insert_id : 0;
		}

		/**
		 * Make a job unless the pair (kind, source, target language) already has an open job.
		 *
		 * The check and the insert run inside a MySQL lock named after the pair, so two requests at the same moment get
		 * one job. When the host has no `GET_LOCK` (it answers NULL), the check runs without the lock.
		 *
		 * @param array $args As add().
		 * @return array `job_id` (the new job or the open one, 0 when add() refused the arguments) and `created`.
		 */
		public static function add_unique( array $args ) {
			global $wpdb;

			$kind   = isset( $args['kind'] ) ? (string) $args['kind'] : 'post';
			$source = isset( $args['source_id'] ) ? absint( $args['source_id'] ) : 0;
			$lang   = isset( $args['target_lang'] ) ? (string) $args['target_lang'] : '';
			$name   = 'atfpp_q_' . substr( hash( 'sha256', $kind . '|' . $source . '|' . $lang ), 0, 32 );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock is not data.
			$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $name, self::LOCK_WAIT ) );

			try {
				$open = self::find_open( $kind, $source, $lang );

				if ( null !== $open ) {
					return array(
						'job_id'  => (int) $open['job_id'],
						'created' => false,
					);
				}

				$job_id = self::add( $args );

				return array(
					'job_id'  => $job_id,
					'created' => $job_id > 0,
				);
			} finally {
				if ( '1' === (string) $got ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock is not data.
					$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $name ) );
				}
			}
		}

		/**
		 * Read a job, without `payload` and `partial`.
		 *
		 * @param int $job_id Job id.
		 * @return array|null The row, or null.
		 */
		public static function get( $job_id ) {
			global $wpdb;

			$table = ATFPP_BG_Schema::table( 'jobs' );
			$cols  = self::LIGHT_COLUMNS;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is the prefix plus a fixed suffix and the columns are a constant; the %i placeholder needs WP 6.2 and the plugin supports WP 5.0.
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT {$cols} FROM {$table} WHERE job_id = %d", absint( $job_id ) ), ARRAY_A );

			return is_array( $row ) ? $row : null;
		}

		/**
		 * The open job of a pair, if there is one.
		 *
		 * @param string $kind        `post` or `term`.
		 * @param int    $source_id   Source post or term.
		 * @param string $target_lang Target language slug.
		 * @return array|null The row (without `payload` and `partial`), or null.
		 */
		public static function find_open( $kind, $source_id, $target_lang ) {
			global $wpdb;

			$table = ATFPP_BG_Schema::table( 'jobs' );
			$cols  = self::LIGHT_COLUMNS;
			$final = self::FINAL_STATES;
			$in    = implode( ', ', array_fill( 0, count( $final ), '%s' ) );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- See get(). The only other interpolated part is a list of %s placeholders; the sniff can not count the values of array_merge().
			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT {$cols} FROM {$table} WHERE kind = %s AND source_id = %d AND target_lang = %s AND state NOT IN ( {$in} ) ORDER BY job_id ASC LIMIT 1",
					array_merge( array( (string) $kind, absint( $source_id ), (string) $target_lang ), $final )
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

			return is_array( $row ) ? $row : null;
		}

		/**
		 * The segments of a job.
		 *
		 * @param int $job_id Job id.
		 * @return array|null The decoded `payload`, or null when it is empty (not made yet, or cleared).
		 */
		public static function read_payload( $job_id ) {
			return self::read_json( $job_id, 'payload' );
		}

		/**
		 * The translations a job already has (ref => translation).
		 *
		 * @param int $job_id Job id.
		 * @return array The decoded `partial`, empty when there is none.
		 */
		public static function read_partial( $job_id ) {
			$partial = self::read_json( $job_id, 'partial' );

			return is_array( $partial ) ? $partial : array();
		}

		/**
		 * Take the next job of a user for the browser. The browser translates in an open tab, so only the jobs that the user
		 * started are handed to that user. A job whose browser lease ran out (tab closed) can be taken again; that is not a
		 * crash and counts no attempt.
		 *
		 * @param int      $user_id       The user.
		 * @param int      $lease_seconds Lease of the claim.
		 * @param int      $run_id        Only the jobs of this run (0 for every run of the user).
		 * @param string[] $providers     Only the jobs of these providers (a tab takes only what it can translate); empty for any.
		 * @param array[]  $skip_pairs    Provider, source and target language of the pairs whose language pack is missing.
		 * @return array|null The row with its `claim_token`, or null.
		 */
		public static function claim_for_browser( $user_id, $lease_seconds = self::BROWSER_LEASE, $run_id = 0, array $providers = array(), array $skip_pairs = array() ) {
			$ready  = 'runner = %s AND created_by = %d AND ( state = %s OR ( state = %s AND lease_until IS NOT NULL AND lease_until < %s ) )';
			$values = array( self::RUNNER_BROWSER, absint( $user_id ), self::STATE_BROWSER_WAIT, self::STATE_BROWSER_RUN, current_time( 'mysql', true ) );

			if ( absint( $run_id ) > 0 ) {
				$ready   .= ' AND run_id = %d';
				$values[] = absint( $run_id );
			}

			if ( ! empty( $providers ) ) {
				$ready .= ' AND provider IN ( ' . implode( ', ', array_fill( 0, count( $providers ), '%s' ) ) . ' )';
				$values = array_merge( $values, array_values( $providers ) );
			}

			foreach ( $skip_pairs as $pair ) {
				$ready .= ' AND NOT ( provider = %s AND source_lang = %s AND target_lang = %s )';
				$values = array_merge( $values, array_values( $pair ) );
			}

			return self::claim_first( $ready, $values, self::STATE_BROWSER_RUN, (int) $lease_seconds );
		}

		/**
		 * Count and inspect the browser jobs that tabs of the user hold right now (lease not expired).
		 *
		 * @param int $user_id The user.
		 * @return array{count: int, providers: string[]} Live job count and distinct provider ids.
		 */
		public static function live_browser_jobs( $user_id ) {
			global $wpdb;

			$table = ATFPP_BG_Schema::table( 'jobs' );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- See get(). The table name is the only interpolated part.
			$rows = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT provider FROM {$table} WHERE runner = %s AND created_by = %d AND state = %s AND lease_until IS NOT NULL AND lease_until > %s",
					self::RUNNER_BROWSER,
					absint( $user_id ),
					self::STATE_BROWSER_RUN,
					current_time( 'mysql', true )
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			$rows = is_array( $rows ) ? $rows : array();

			return array(
				'count'     => count( $rows ),
				'providers' => array_values( array_unique( array_map( 'strval', $rows ) ) ),
			);
		}

		/**
		 * Give a browser job back (tab closed, page left).
		 *
		 * @param int    $job_id Job id.
		 * @param string $token  The claim token.
		 * @return bool True when the job is `browser_wait` again.
		 */
		public static function release_browser( $job_id, $token ) {
			// A job in `writing` is given back too: the page changed while it was written and the job starts again from the new content.
			return self::update_where(
				array(
					'state'       => self::STATE_BROWSER_WAIT,
					'claim_token' => null,
					'lease_until' => null,
				),
				array(
					'job_id'      => absint( $job_id ),
					'claim_token' => (string) $token,
				),
				array(),
				array( self::STATE_BROWSER_RUN, self::STATE_WRITING )
			);
		}

		/**
		 * Put every browser job whose lease ran out back to `browser_wait`. Nobody holds such a job (its tab is gone), so it is not a
		 * crash and counts no attempt. `touched_at` is not changed: it says when a tab last worked, which the stalled notice needs.
		 *
		 * A job in `writing` whose lease ran out one more lease ago lost the request that wrote it (time or memory limit): it is given
		 * back too and starts again from the page as it is now, as release_browser() does. The extra lease leaves a slow write time to end.
		 *
		 * @return int Number of jobs given back.
		 */
		public static function release_expired_browser() {
			global $wpdb;

			$table = ATFPP_BG_Schema::table( 'jobs' );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- See get().
			return self::query_retry(
				$wpdb->prepare(
					"UPDATE {$table} SET state = %s, claim_token = NULL, lease_until = NULL WHERE runner = %s AND lease_until IS NOT NULL AND ( ( state = %s AND lease_until < %s ) OR ( state = %s AND lease_until < %s ) )",
					self::STATE_BROWSER_WAIT,
					self::RUNNER_BROWSER,
					self::STATE_BROWSER_RUN,
					current_time( 'mysql', true ),
					self::STATE_WRITING,
					gmdate( 'Y-m-d H:i:s', time() - self::BROWSER_LEASE )
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		}

		/**
		 * The browser jobs that are not finished (waiting for a tab, or held by one), oldest first, without `payload` and `partial`.
		 *
		 * @param int $limit Most rows.
		 * @return array[] Rows of the light columns.
		 */
		public static function open_browser_jobs( $limit = 500 ) {
			global $wpdb;

			$table = ATFPP_BG_Schema::table( 'jobs' );
			$cols  = self::LIGHT_COLUMNS;

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- See get().
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT {$cols} FROM {$table} WHERE runner = %s AND state IN ( %s, %s ) ORDER BY job_id ASC LIMIT %d",
					self::RUNNER_BROWSER,
					self::STATE_BROWSER_WAIT,
					self::STATE_BROWSER_RUN,
					max( 1, (int) $limit )
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

			return is_array( $rows ) ? $rows : array();
		}

		/**
		 * Close a job that waits for a tab, without a token (nobody holds it): `cancelled` for the notice, `skipped` when its page or term
		 * is gone. The segments and the saved lines are cleared. A job that a tab took in the meantime is not changed.
		 *
		 * @param int    $job_id  Job id.
		 * @param string $state   `cancelled` or `skipped`.
		 * @param string $message Why the job was skipped, in words for the user (empty for a cancel).
		 * @return bool True when the job was closed.
		 */
		public static function close_waiting_browser( $job_id, $state, $message = '' ) {
			if ( ! in_array( $state, array( self::STATE_CANCELLED, self::STATE_SKIPPED ), true ) ) {
				return false;
			}

			$closed = self::update_where(
				array(
					'state'       => $state,
					'last_error'  => '' === (string) $message ? null : (string) $message,
					'closed_at'   => current_time( 'mysql', true ),
					'payload'     => null,
					'partial'     => null,
					'claim_token' => null,
					'lease_until' => null,
				),
				array( 'job_id' => absint( $job_id ) ),
				array(),
				array( self::STATE_BROWSER_WAIT )
			);

			if ( $closed ) {
				$result = self::STATE_CANCELLED === $state ? 'cancelled' : 'skipped';
				self::record_stats( $job_id, $result, '', 'ATFPP_Queue_Table::close_waiting_browser', (string) $message );
			}

			return $closed;
		}

		/**
		 * Make the lease of a claim longer, so a long step does not lose its job.
		 *
		 * @param int    $job_id  Job id.
		 * @param string $token   The claim token.
		 * @param int    $seconds New lease, counted from now.
		 * @return bool True when the token still owns the job.
		 */
		public static function extend_lease( $job_id, $token, $seconds = self::BROWSER_LEASE ) {
			global $wpdb;

			$table  = ATFPP_BG_Schema::table( 'jobs' );
			$states = array_merge( self::IN_FLIGHT_STATES, array( self::STATE_BROWSER_RUN ) );
			$in     = implode( ', ', array_fill( 0, count( $states ), '%s' ) );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- See get().
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET lease_until = %s, touched_at = %s WHERE job_id = %d AND claim_token = %s AND state IN ( {$in} )",
					array_merge( array( gmdate( 'Y-m-d H:i:s', time() + max( 30, (int) $seconds ) ), current_time( 'mysql', true ), absint( $job_id ), (string) $token ), $states )
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

			if ( $wpdb->rows_affected > 0 ) {
				return true;
			}

			// The first extension in the second of the claim sets the value the row already has, and MySQL counts no row then.
			return self::row_matches( "job_id = %d AND claim_token = %s AND state IN ( {$in} )", array_merge( array( absint( $job_id ), (string) $token ), $states ) );
		}

		/**
		 * Change a job that the caller holds. Only the columns of WORKER_COLUMNS and, for `state`, `translating` or `writing`
		 * are written. A job in `cancelling` is not changed, so a worker can not undo a cancel; the answer is false and the
		 * worker closes the job with finish().
		 *
		 * @param int    $job_id Job id.
		 * @param string $token  The claim token.
		 * @param array  $args   Columns and values (arrays are encoded for the JSON columns).
		 * @return bool True when the row was changed.
		 */
		public static function edit_if_claimed( $job_id, $token, array $args ) {
			$data = self::worker_data( $args );

			if ( null === $data || '' === (string) $token ) {
				return false;
			}

			$where = array(
				'job_id'      => absint( $job_id ),
				'claim_token' => (string) $token,
			);

			return self::update_where( $data, $where, array( self::STATE_CANCELLING ) );
		}

		/**
		 * Close a job that the caller holds without an error: `done`, `done_warn`, `cancelled` or `skipped`. The segments and the
		 * translations are cleared (they are not needed any more); the warnings stay.
		 *
		 * @param int    $job_id Job id.
		 * @param string $token  The claim token.
		 * @param string $state  `done`, `done_warn`, `cancelled` or `skipped`.
		 * @param array  $extra  More columns of WORKER_COLUMNS, for example `target_id` and `warnings`.
		 * @return bool True when the job was closed.
		 */
		public static function finish( $job_id, $token, $state, array $extra = array() ) {
			if ( ! in_array( $state, array( self::STATE_DONE, self::STATE_DONE_WARN, self::STATE_CANCELLED, self::STATE_SKIPPED ), true ) ) {
				return false;
			}

			$data = self::worker_data( $extra );

			if ( null === $data || '' === (string) $token ) {
				return false;
			}

			$data = array_merge(
				$data,
				array(
					'state'       => $state,
					'last_error'  => null,
					'closed_at'   => current_time( 'mysql', true ),
					'payload'     => null,
					'partial'     => null,
					'claim_token' => null,
					'lease_until' => null,
				)
			);

			$closed = self::update_where(
				$data,
				array(
					'job_id'      => absint( $job_id ),
					'claim_token' => (string) $token,
				)
			);

			if ( $closed ) {
				if ( self::STATE_CANCELLED === $state ) {
					self::record_stats( $job_id, 'cancelled', 'queue_cancelled', 'ATFPP_Queue_Table::finish', '' );
				} elseif ( self::STATE_SKIPPED === $state ) {
					self::record_stats( $job_id, 'skipped', '', 'ATFPP_Queue_Table::finish', '' );
				} elseif ( self::STATE_DONE_WARN === $state && ! empty( $extra['warnings'] ) ) {
					self::record_quality_warnings( $job_id, $extra['warnings'] );
				}
			}

			return $closed;
		}

		/**
		 * Close a job that the caller holds with an error that does not go away. `payload` and `partial` stay, so the Retry
		 * button can go on from the translations that were made.
		 *
		 * @param int    $job_id     Job id.
		 * @param string $token      The claim token.
		 * @param string $message    What went wrong, in words for the user.
		 * @param string $error_code Optional canonical or WP_Error code for stats.
		 * @param string $location   Optional Class::method location for stats.
		 * @return bool True when the job is `failed`.
		 */
		public static function fail( $job_id, $token, $message, $error_code = '', $location = '' ) {
			$failed = self::update_where(
				array(
					'state'       => self::STATE_FAILED,
					'last_error'  => (string) $message,
					'closed_at'   => current_time( 'mysql', true ),
					'claim_token' => null,
					'lease_until' => null,
				),
				array(
					'job_id'      => absint( $job_id ),
					'claim_token' => (string) $token,
				)
			);

			if ( $failed ) {
				self::record_stats( $job_id, 'failed', $error_code, '' !== $location ? $location : 'ATFPP_Queue_Table::fail', (string) $message );
			}

			return $failed;
		}

		/**
		 * The Cancel button. A job nobody holds is `cancelled` at once. A job in flight becomes `cancelling`; its worker stops
		 * before the next AI call or the write, and closes it with finish(). Nothing is written after a cancel.
		 *
		 * @param int $job_id Job id.
		 * @return string The state after the call (`cancelled` or `cancelling`), or an empty string when the job is finished or
		 *                does not exist.
		 */
		public static function request_cancel( $job_id ) {
			$job_id = absint( $job_id );
			$idle   = self::update_where(
				array(
					'state'       => self::STATE_CANCELLED,
					'closed_at'   => current_time( 'mysql', true ),
					'payload'     => null,
					'partial'     => null,
					'claim_token' => null,
					'lease_until' => null,
				),
				array( 'job_id' => $job_id ),
				array(),
				self::IDLE_STATES
			);

			if ( $idle ) {
				self::record_stats( $job_id, 'cancelled', 'queue_cancelled', 'ATFPP_Queue_Table::request_cancel', '' );
				return self::STATE_CANCELLED;
			}

			$flight = self::update_where(
				array( 'state' => self::STATE_CANCELLING ),
				array( 'job_id' => $job_id ),
				array(),
				array_merge( self::IN_FLIGHT_STATES, array( self::STATE_BROWSER_RUN ) )
			);

			if ( $flight ) {
				return self::STATE_CANCELLING;
			}

			// The worker may have parked the job between the two calls.
			$parked_cancelled = self::update_where(
				array(
					'state'       => self::STATE_CANCELLED,
					'closed_at'   => current_time( 'mysql', true ),
					'payload'     => null,
					'partial'     => null,
					'claim_token' => null,
					'lease_until' => null,
				),
				array( 'job_id' => $job_id ),
				array(),
				self::IDLE_STATES
			);

			if ( $parked_cancelled ) {
				self::record_stats( $job_id, 'cancelled', 'queue_cancelled', 'ATFPP_Queue_Table::request_cancel', '' );
				return self::STATE_CANCELLED;
			}

			return '';
		}

		/**
		 * Whether any browser job is not finished (waiting for a tab, or held by one). The scheduler keeps its every-minute event
		 * only while this is true.
		 *
		 * @return bool
		 */
		public static function has_open_jobs() {
			global $wpdb;

			$table  = ATFPP_BG_Schema::table( 'jobs' );
			$finals = self::FINAL_STATES;
			$in     = implode( ', ', array_fill( 0, count( $finals ), '%s' ) );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- See get().
			$found = $wpdb->get_var( $wpdb->prepare( "SELECT job_id FROM {$table} WHERE runner = %s AND state NOT IN ( {$in} ) LIMIT 1", array_merge( array( self::RUNNER_BROWSER ), $finals ) ) );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

			return null !== $found;
		}

		/**
		 * Read several jobs, without `payload` and `partial`.
		 *
		 * @param int[] $job_ids Job ids.
		 * @return array[] The rows by job id.
		 */
		public static function get_many( array $job_ids ) {
			global $wpdb;

			$ids = array_values( array_unique( array_filter( array_map( 'absint', $job_ids ) ) ) );

			if ( empty( $ids ) ) {
				return array();
			}

			$table = ATFPP_BG_Schema::table( 'jobs' );
			$cols  = self::LIGHT_COLUMNS;
			$in    = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- See get(); the only other interpolated part is a list of %d placeholders.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT {$cols} FROM {$table} WHERE job_id IN ( {$in} ) ORDER BY job_id ASC", $ids ), ARRAY_A );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

			$by_id = array();

			foreach ( (array) $rows as $row ) {
				$by_id[ (int) $row['job_id'] ] = $row;
			}

			return $by_id;
		}

		/**
		 * Every job of a run, oldest first, for the status and the buttons of a whole run. The rows are read in pages by job id, so
		 * a run of any size is read in full without OFFSET or one very large query.
		 *
		 * @param int      $run_id The run.
		 * @param string[] $states Only the jobs in one of these states (empty for every state).
		 * @return array[] Rows without `payload` and `partial`.
		 */
		public static function run_jobs( $run_id, array $states = array() ) {
			global $wpdb;

			$run_id = absint( $run_id );
			$wanted = array_values( array_intersect( $states, self::all_states() ) );

			if ( $run_id < 1 || ( ! empty( $states ) && empty( $wanted ) ) ) {
				return array();
			}

			$table  = ATFPP_BG_Schema::table( 'jobs' );
			$cols   = self::LIGHT_COLUMNS;
			$filter = empty( $wanted ) ? '' : ' AND state IN ( ' . implode( ', ', array_fill( 0, count( $wanted ), '%s' ) ) . ' )';
			$all    = array();
			$after  = 0;

			do {
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- See get(); the only other interpolated part is a list of %s placeholders.
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT {$cols} FROM {$table} WHERE run_id = %d AND job_id > %d{$filter} ORDER BY job_id ASC LIMIT %d",
						array_merge( array( $run_id, $after ), $wanted, array( self::RUN_PAGE ) )
					),
					ARRAY_A
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

				$rows = is_array( $rows ) ? $rows : array();
				$read = count( $rows );

				foreach ( $rows as $row ) {
					$all[] = $row;
					$after = (int) $row['job_id'];
				}
			} while ( self::RUN_PAGE === $read );

			return $all;
		}

		/**
		 * Close a job that the caller holds as `skipped` and keep the reason (finish() clears it). The segments and the
		 * translations are cleared, nothing is left to go on with.
		 *
		 * @param int    $job_id     Job id.
		 * @param string $token      The claim token.
		 * @param string $message    Why the job was skipped, in words for the user.
		 * @param string $error_code Optional canonical or WP_Error code for stats.
		 * @param string $location   Optional Class::method location for stats.
		 * @return bool True when the job is `skipped`.
		 */
		public static function skip( $job_id, $token, $message, $error_code = '', $location = '' ) {
			$skipped = self::update_where(
				array(
					'state'       => self::STATE_SKIPPED,
					'last_error'  => (string) $message,
					'closed_at'   => current_time( 'mysql', true ),
					'payload'     => null,
					'partial'     => null,
					'claim_token' => null,
					'lease_until' => null,
				),
				array(
					'job_id'      => absint( $job_id ),
					'claim_token' => (string) $token,
				)
			);

			if ( $skipped ) {
				self::record_stats( $job_id, 'skipped', $error_code, '' !== $location ? $location : 'ATFPP_Queue_Table::skip', (string) $message );
			}

			return $skipped;
		}

		/**
		 * Housekeeping for a job whose tab is gone: a job that stayed in `cancelling` for ten minutes is closed as `cancelled`.
		 *
		 * @return int Number of jobs closed.
		 */
		public static function recover_stale() {
			global $wpdb;

			$table = ATFPP_BG_Schema::table( 'jobs' );
			$now   = current_time( 'mysql', true );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- See get().
			return self::query_retry(
				$wpdb->prepare(
					"UPDATE {$table} SET state = %s, closed_at = %s, touched_at = %s, payload = NULL, partial = NULL, claim_token = NULL, lease_until = NULL
					WHERE state = %s AND touched_at < %s",
					self::STATE_CANCELLED,
					$now,
					$now,
					self::STATE_CANCELLING,
					gmdate( 'Y-m-d H:i:s', time() - ( self::CANCELLING_EXPIRY_MINUTES * MINUTE_IN_SECONDS ) )
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		}
		/**
		 * Run an UPDATE that may touch many rows, and run it once more when the database answers "Deadlock found" (many workers
		 * look after the queue at the same moment). The error is not printed: a deadlock that stays is tried again by the next call.
		 *
		 * @param string $sql A prepared UPDATE.
		 * @return int Number of rows changed.
		 */
		private static function query_retry( $sql ) {
			global $wpdb;

			$suppress = $wpdb->suppress_errors( true );
			$changed  = 0;

			for ( $try = 0; $try < 2; $try++ ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- The caller prepared the statement.
				$wpdb->query( $sql );
				$changed = (int) $wpdb->rows_affected;

				if ( false === stripos( (string) $wpdb->last_error, 'deadlock' ) ) {
					break;
				}

				usleep( wp_rand( 5000, 30000 ) );
			}

			$wpdb->suppress_errors( $suppress );

			return $changed;
		}

		/**
		 * Daily cleanup of finished jobs: the segments and translations are cleared after 30 days, the row is deleted after 180.
		 *
		 * @param int $slim_after_days  Days after which `payload` and `partial` are cleared.
		 * @param int $purge_after_days Days after which the row is deleted.
		 * @return array `slimmed` and `deleted`, the number of rows.
		 */
		public static function prune( $slim_after_days = 30, $purge_after_days = 180 ) {
			global $wpdb;

			$table = ATFPP_BG_Schema::table( 'jobs' );
			$final = self::FINAL_STATES;
			$in    = implode( ', ', array_fill( 0, count( $final ), '%s' ) );
			$slim  = gmdate( 'Y-m-d H:i:s', time() - ( absint( $slim_after_days ) * DAY_IN_SECONDS ) );
			$purge = gmdate( 'Y-m-d H:i:s', time() - ( absint( $purge_after_days ) * DAY_IN_SECONDS ) );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- See get().
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET payload = NULL, partial = NULL WHERE state IN ( {$in} ) AND closed_at IS NOT NULL AND closed_at < %s AND ( payload IS NOT NULL OR partial IS NOT NULL )",
					array_merge( $final, array( $slim ) )
				)
			);
			$slimmed = (int) $wpdb->rows_affected;

			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$table} WHERE state IN ( {$in} ) AND closed_at IS NOT NULL AND closed_at < %s",
					array_merge( $final, array( $purge ) )
				)
			);
			$deleted = (int) $wpdb->rows_affected;
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

			return array(
				'slimmed' => $slimmed,
				'deleted' => $deleted,
			);
		}

		/**
		 * Claim the oldest job that matches a "ready" condition.
		 *
		 * Up to CLAIM_CANDIDATES ids are read first with a plain SELECT (no row is locked), then each id is claimed with an
		 * `UPDATE ... WHERE job_id = X AND <ready>`: the primary key takes one row lock only, so many tabs asking at the same
		 * moment do not lock each other out, the ready condition in the same statement means only one of them changes the
		 * row, and a tab that lost the race tries the next candidate. A deadlock that still happens is tried again once.
		 *
		 * @param string $ready         SQL condition with %s and %d placeholders.
		 * @param array  $ready_values  Values of the placeholders.
		 * @param string $new_state     The state of the claimed job.
		 * @param int    $lease_seconds Lease of the claim.
		 * @return array|null The row with its `claim_token`, or null.
		 */
		private static function claim_first( $ready, array $ready_values, $new_state, $lease_seconds ) {
			global $wpdb;

			$table = ATFPP_BG_Schema::table( 'jobs' );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- See get(). The interpolated parts are the table name and fixed SQL with %s placeholders; the sniff can not count the values of array_merge().
			$candidates = $wpdb->get_col( $wpdb->prepare( "SELECT job_id FROM {$table} WHERE {$ready} ORDER BY job_id ASC LIMIT " . (int) self::CLAIM_CANDIDATES, $ready_values ) );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

			$suppress = $wpdb->suppress_errors( true );

			foreach ( $candidates as $job_id ) {
				for ( $try = 0; $try < 2; $try++ ) {
					$token  = wp_generate_password( 32, false, false );
					$values = array_merge(
						array( $new_state, $token, gmdate( 'Y-m-d H:i:s', time() + max( 30, (int) $lease_seconds ) ), current_time( 'mysql', true ), absint( $job_id ) ),
						$ready_values
					);

					// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- See above.
					$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET state = %s, claim_token = %s, lease_until = %s, touched_at = %s WHERE job_id = %d AND {$ready}", $values ) );
					// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

					if ( $wpdb->rows_affected > 0 ) {
						$wpdb->suppress_errors( $suppress );

						return self::row_by_token( $token );
					}

					if ( false === stripos( (string) $wpdb->last_error, 'deadlock' ) ) {
						break;
					}

					usleep( wp_rand( 5000, 30000 ) );
				}
			}

			$wpdb->suppress_errors( $suppress );

			return null;
		}
		/**
		 * A page of jobs, newest first, for the queue screen and the routes.
		 *
		 * @param array $args `created_by` (0 for every user), `run_id` (0 for any), `state` (empty for any, `open` for a job that is
		 *                    not finished, `finished` for a finished job, or one state or several states joined with commas, for
		 *                    example `done,done_warn`), `page` and `per_page` (1 to 500), `orderby` (a key of SORT_COLUMNS; `job_id` by
		 *                    default), `order` (`asc` or `desc`; `desc` by default) and `latest_per_pair` (true to list only the newest
		 *                    job of each kind, source and target language).
		 * @return array `rows` (without `payload` and `partial`) and `total` (all rows that match).
		 */
		public static function list_jobs( array $args = array() ) {
			global $wpdb;

			$table      = ATFPP_BG_Schema::table( 'jobs' );
			$cols       = self::LIGHT_COLUMNS;
			$conditions = array( '1 = 1' );
			$values     = array();
			$created_by = isset( $args['created_by'] ) ? absint( $args['created_by'] ) : 0;
			$run_id     = isset( $args['run_id'] ) ? absint( $args['run_id'] ) : 0;
			$state      = isset( $args['state'] ) ? (string) $args['state'] : '';
			$per_page   = isset( $args['per_page'] ) ? max( 1, min( 500, absint( $args['per_page'] ) ) ) : 20;
			$page       = isset( $args['page'] ) ? max( 1, absint( $args['page'] ) ) : 1;
			$orderby    = isset( $args['orderby'] ) && is_string( $args['orderby'] ) && isset( self::SORT_COLUMNS[ $args['orderby'] ] ) ? $args['orderby'] : 'job_id';
			$direction  = isset( $args['order'] ) && 'asc' === strtolower( (string) $args['order'] ) ? 'ASC' : 'DESC';
			$latest     = ! empty( $args['latest_per_pair'] );
			$join       = '';

			// The title is not in the queue table: a page or a term is joined only when the list is sorted by it.
			if ( 'title' === $orderby ) {
				$join = " LEFT JOIN {$wpdb->posts} AS p ON ( kind = 'post' AND p.ID = source_id ) LEFT JOIN {$wpdb->terms} AS t ON ( kind = 'term' AND t.term_id = source_id )";
			}

			if ( $created_by > 0 ) {
				$conditions[] = 'created_by = %d';
				$values[]     = $created_by;
			}

			if ( $run_id > 0 ) {
				$conditions[] = 'run_id = %d';
				$values[]     = $run_id;
			}

			if ( 'open' === $state || 'finished' === $state ) {
				$conditions[] = 'state ' . ( 'open' === $state ? 'NOT IN' : 'IN' ) . ' ( ' . implode( ', ', array_fill( 0, count( self::FINAL_STATES ), '%s' ) ) . ' )';
				$values       = array_merge( $values, self::FINAL_STATES );
			} elseif ( '' !== $state ) {
				// An unknown state is dropped; when none is known the filter is not applied.
				$wanted = array_values( array_intersect( array_map( 'trim', explode( ',', $state ) ), self::all_states() ) );

				if ( ! empty( $wanted ) ) {
					$conditions[] = 'state IN ( ' . implode( ', ', array_fill( 0, count( $wanted ), '%s' ) ) . ' )';
					$values       = array_merge( $values, $wanted );
				}
			}

			// One row per post (or term) and target language: only the newest job of each pair is listed, whatever its state.
			if ( $latest ) {
				$join .= " INNER JOIN ( SELECT MAX( pair_job.job_id ) AS latest_id FROM {$table} AS pair_job" . ( $created_by > 0 ? ' WHERE pair_job.created_by = %d' : '' ) . " GROUP BY pair_job.kind, pair_job.source_id, pair_job.target_lang ) AS latest_pair ON latest_pair.latest_id = {$table}.job_id";

				if ( $created_by > 0 ) {
					array_unshift( $values, $created_by );
				}
			}

			$where = implode( ' AND ', $conditions );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- See get(); the conditions are fixed text with %s and %d placeholders.
			$total = (int) $wpdb->get_var( empty( $values ) ? "SELECT COUNT(*) FROM {$table}{$join} WHERE {$where}" : $wpdb->prepare( "SELECT COUNT(*) FROM {$table}{$join} WHERE {$where}", $values ) );
			$rows  = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT {$cols} FROM {$table}{$join} WHERE {$where} ORDER BY " . self::SORT_COLUMNS[ $orderby ] . " {$direction}, job_id DESC LIMIT %d OFFSET %d",
					array_merge( $values, array( $per_page, ( $page - 1 ) * $per_page ) )
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

			return array(
				'rows'  => is_array( $rows ) ? $rows : array(),
				'total' => $total,
			);
		}

		/**
		 * How many jobs there are in each state, for the tabs of the queue screen.
		 *
		 * @param int  $created_by Only the jobs this user started (0 for every user).
		 * @param bool $latest_per_pair Count only the newest job of each kind, source and target language.
		 * @return int[] Count by state; every state is a key.
		 */
		public static function state_counts( $created_by = 0, $latest_per_pair = false ) {
			global $wpdb;

			$table      = ATFPP_BG_Schema::table( 'jobs' );
			$counts     = array_fill_keys( self::all_states(), 0 );
			$created_by = absint( $created_by );
			$join       = '';
			$values     = array();

			if ( $latest_per_pair ) {
				$join = " INNER JOIN ( SELECT MAX( pair_job.job_id ) AS latest_id FROM {$table} AS pair_job" . ( $created_by > 0 ? ' WHERE pair_job.created_by = %d' : '' ) . " GROUP BY pair_job.kind, pair_job.source_id, pair_job.target_lang ) AS latest_pair ON latest_pair.latest_id = {$table}.job_id";

				if ( $created_by > 0 ) {
					$values[] = $created_by;
				}
			}

			$where = '';

			if ( $created_by > 0 ) {
				$where    = " WHERE {$table}.created_by = %d";
				$values[] = $created_by;
			}

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- See list_jobs().
			$sql  = "SELECT state, COUNT(*) AS total FROM {$table}{$join}{$where} GROUP BY state";
			$rows = empty( $values ) ? $wpdb->get_results( $sql, ARRAY_A ) : $wpdb->get_results( $wpdb->prepare( $sql, $values ), ARRAY_A );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				if ( isset( $counts[ $row['state'] ] ) ) {
					$counts[ $row['state'] ] = (int) $row['total'];
				}
			}

			return $counts;
		}

		/**
		 * Delete every finished job (done, done with warnings, failed, cancelled, skipped) of every user: the "Clear finished" button.
		 * A job that is not finished is never touched. Pages, memory and ledger stay as they are.
		 *
		 * @return int Number of jobs deleted.
		 */
		public static function delete_finished() {
			global $wpdb;

			$table  = ATFPP_BG_Schema::table( 'jobs' );
			$finals = self::FINAL_STATES;
			$in     = implode( ', ', array_fill( 0, count( $finals ), '%s' ) );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- See claim_next().
			$deleted = self::query_retry( $wpdb->prepare( "DELETE FROM {$table} WHERE state IN ( {$in} )", $finals ) );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

			self::restart_numbering_when_empty( $table );

			return $deleted;
		}

		/**
		 * After "Clear finished" has emptied the queue, let the next job start again at ID 1. MySQL and MariaDB keep the AUTO_INCREMENT
		 * counter after a DELETE, so without this the first new job would continue after the last cleared one. The counter is only
		 * touched when the table has no row at all, and the database never sets it below the highest ID that is still in use, so an
		 * ID can not be given twice. A failure is ignored: the queue then just keeps counting as before.
		 *
		 * @param string $table The jobs table (from ATFPP_BG_Schema::table()).
		 * @return void
		 */
		private static function restart_numbering_when_empty( $table ) {
			global $wpdb;

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name comes from ATFPP_BG_Schema::table(), no user input; this is a one-line schema counter reset.
			if ( null !== $wpdb->get_var( "SELECT job_id FROM {$table} LIMIT 1" ) ) {
				return;
			}

			$suppress = $wpdb->suppress_errors( true );
			$wpdb->query( "ALTER TABLE {$table} AUTO_INCREMENT = 1" );
			$wpdb->suppress_errors( $suppress );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		/**
		 * Every state of a job.
		 *
		 * @return string[]
		 */
		private static function all_states() {
			return array(
				self::STATE_QUEUED,
				self::STATE_CLAIMED,
				self::STATE_TRANSLATING,
				self::STATE_PARKED,
				self::STATE_WRITING,
				self::STATE_DONE,
				self::STATE_DONE_WARN,
				self::STATE_FAILED,
				self::STATE_CANCELLING,
				self::STATE_CANCELLED,
				self::STATE_SKIPPED,
				self::STATE_BROWSER_WAIT,
				self::STATE_BROWSER_RUN,
			);
		}

		/**
		 * Encode the arrays that go into a JSON column, and make the message of the job fit its column.
		 *
		 * @param array $row Column values.
		 * @return array
		 */
		private static function encode( array $row ) {
			foreach ( self::JSON_COLUMNS as $column ) {
				if ( isset( $row[ $column ] ) && is_array( $row[ $column ] ) ) {
					$row[ $column ] = wp_json_encode( $row[ $column ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
				}
			}

			if ( isset( $row['last_error'] ) && is_string( $row['last_error'] ) ) {
				$row['last_error'] = self::fit_message( $row['last_error'], self::MAX_MESSAGE + 300 );
			}

			return $row;
		}

		/**
		 * A message that a job can keep. The error of a provider can be a whole page of a host (kilobytes) and its text can end in the
		 * middle of a character. The column holds 65,535 bytes and a strict database refuses a longer text, so the write would fail and
		 * the job would never be closed. The text is made valid UTF-8 and cut to `$max` characters.
		 *
		 * @param string $message The message.
		 * @param int    $max     Most characters.
		 * @return string
		 */
		private static function fit_message( $message, $max = self::MAX_MESSAGE ) {
			$message = wp_check_invalid_utf8( $message, true );

			if ( mb_strlen( $message, 'UTF-8' ) > $max ) {
				$message = mb_substr( $message, 0, $max - 1, 'UTF-8' ) . '…';
			}

			return $message;
		}

		/**
		 * The columns a worker may write, taken out of a list of arguments.
		 *
		 * @param array $args Columns and values; `state` may be `translating` or `writing`.
		 * @return array|null The values ready for the table, or null when a column or a state is not allowed.
		 */
		private static function worker_data( array $args ) {
			$data = array();

			foreach ( $args as $column => $value ) {
				if ( 'state' === $column ) {
					if ( ! in_array( $value, self::WORKER_STATES, true ) ) {
						return null;
					}
				} elseif ( ! in_array( $column, self::WORKER_COLUMNS, true ) ) {
					return null;
				}

				$data[ $column ] = $value;
			}

			$data['touched_at'] = current_time( 'mysql', true );

			return self::encode( $data );
		}

		/**
		 * One UPDATE with a WHERE made of equal conditions, and optionally states the row must not have or must have.
		 *
		 * @param array $data       Column => value. A null value sets the column to NULL.
		 * @param array $where      Column => value, all must be equal.
		 * @param array $not_states The row must not be in one of these states.
		 * @param array $in_states  The row must be in one of these states (empty for no condition).
		 * @return bool True when a row was changed.
		 */
		private static function update_where( array $data, array $where, array $not_states = array(), array $in_states = array() ) {
			global $wpdb;

			$table  = ATFPP_BG_Schema::table( 'jobs' );
			$sets   = array();
			$values = array();

			if ( ! isset( $data['touched_at'] ) ) {
				$data['touched_at'] = current_time( 'mysql', true );
			}

			foreach ( self::encode( $data ) as $column => $value ) {
				if ( null === $value ) {
					$sets[] = "`{$column}` = NULL";
				} else {
					$sets[]   = "`{$column}` = " . ( is_int( $value ) ? '%d' : '%s' );
					$values[] = $value;
				}
			}

			$conditions   = array();
			$where_values = array();

			foreach ( $where as $column => $value ) {
				$conditions[]   = "`{$column}` = " . ( is_int( $value ) ? '%d' : '%s' );
				$where_values[] = $value;
			}

			if ( $not_states ) {
				$conditions[] = 'state NOT IN ( ' . implode( ', ', array_fill( 0, count( $not_states ), '%s' ) ) . ' )';
				$where_values = array_merge( $where_values, $not_states );
			}

			if ( $in_states ) {
				$conditions[] = 'state IN ( ' . implode( ', ', array_fill( 0, count( $in_states ), '%s' ) ) . ' )';
				$where_values = array_merge( $where_values, $in_states );
			}

			$set_sql   = implode( ', ', $sets );
			$where_sql = implode( ' AND ', $conditions );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- See get(). The column names come from the constants of this class, never from a request.
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET {$set_sql} WHERE {$where_sql}", array_merge( $values, $where_values ) ) );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

			if ( $wpdb->rows_affected > 0 ) {
				return true;
			}

			// MySQL does not count a row whose new values are the same as the old ones (a second write inside the same second, for
			// example a lease that is extended to the value it already has). The row is still the caller's when the conditions match.
			return self::row_matches( $where_sql, $where_values );
		}

		/**
		 * Whether a row matches the conditions of an update that changed nothing.
		 *
		 * @param string $where_sql Conditions with %s and %d placeholders.
		 * @param array  $values    Their values.
		 * @return bool
		 */
		private static function row_matches( $where_sql, array $values ) {
			global $wpdb;

			$table = ATFPP_BG_Schema::table( 'jobs' );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- See update_where().
			$found = $wpdb->get_var( $wpdb->prepare( "SELECT job_id FROM {$table} WHERE {$where_sql} LIMIT 1", $values ) );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

			return null !== $found;
		}

		/**
		 * Record a queue job transition into cpt_translation_stats.
		 *
		 * @param int    $job_id     Job id.
		 * @param string $result     Outcome: failed|cancelled|retried|skipped.
		 * @param string $error_code Optional canonical or WP_Error code.
		 * @param string $location   Class::method location.
		 * @param string $message    Error message.
		 * @return void
		 */
		private static function record_stats( $job_id, $result, $error_code, $location, $message ) {
			if ( ! is_callable( array( 'Atfp_Dashboard', 'record_job_event' ) ) ) {
				return;
			}

			$job = self::get( $job_id );

			if ( is_array( $job ) ) {
				Atfp_Dashboard::record_job_event( $job, $result, $error_code, $location, $message );
			}
		}

		/**
		 * Record quality warnings from a done_warn job without incrementing request count.
		 *
		 * @param int   $job_id   Job id.
		 * @param mixed $warnings Warnings JSON or array.
		 * @return void
		 */
		private static function record_quality_warnings( $job_id, $warnings ) {
			if ( ! is_callable( array( 'Atfp_Dashboard', 'record_error' ) ) || ! class_exists( 'CPT_Translation_Stats' ) ) {
				return;
			}

			$job = self::get( $job_id );
			if ( ! is_array( $job ) ) {
				return;
			}

			$list = is_string( $warnings ) ? json_decode( $warnings, true ) : $warnings;
			if ( ! is_array( $list ) || empty( $list ) ) {
				return;
			}

			$source_id   = isset( $job['source_id'] ) ? absint( $job['source_id'] ) : 0;
			$editor      = $source_id > 0 ? ATFPP_Editor_Detector::detect( $source_id ) : 'unknown';
			$object_type = $source_id > 0 ? (string) get_post_type( $source_id ) : 'unknown';

			foreach ( $list as $item ) {
				$msg = is_string( $item ) ? $item : ( is_array( $item ) && isset( $item['message'] ) ? (string) $item['message'] : '' );
				if ( '' === trim( $msg ) ) {
					continue;
				}
				$code = CPT_Translation_Stats::classify_error_code( '', $msg, 'quality' );
				Atfp_Dashboard::record_error(
					array(
						'error_code'      => $code,
						'error_location'  => 'ATFPP_Dispatcher::finish',
						'provider'        => isset( $job['provider'] ) ? (string) $job['provider'] : '',
						'error_message'   => $msg,
						'mode'            => 'background',
						'editor'          => $editor,
						'object_type'     => $object_type,
						'source_language' => isset( $job['source_lang'] ) ? (string) $job['source_lang'] : '',
						'target_language' => isset( $job['target_lang'] ) ? (string) $job['target_lang'] : '',
					)
				);
			}
		}

		/**
		 * Read one JSON column of a job.
		 *
		 * @param int    $job_id Job id.
		 * @param string $column `payload` or `partial`.
		 * @return array|null
		 */
		private static function read_json( $job_id, $column ) {
			global $wpdb;

			if ( ! in_array( $column, array( 'payload', 'partial' ), true ) ) {
				return null;
			}

			$table = ATFPP_BG_Schema::table( 'jobs' );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- See get(). The column is one of two fixed names.
			$raw = $wpdb->get_var( $wpdb->prepare( "SELECT {$column} FROM {$table} WHERE job_id = %d", absint( $job_id ) ) );

			if ( ! is_string( $raw ) || '' === $raw ) {
				return null;
			}

			$decoded = json_decode( $raw, true );

			return is_array( $decoded ) ? $decoded : null;
		}

		/**
		 * The row that a claim just made, found by its token.
		 *
		 * @param string $token The claim token.
		 * @return array|null
		 */
		private static function row_by_token( $token ) {
			global $wpdb;

			$table = ATFPP_BG_Schema::table( 'jobs' );
			$cols  = self::LIGHT_COLUMNS;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- See get().
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT {$cols} FROM {$table} WHERE claim_token = %s LIMIT 1", (string) $token ), ARRAY_A );

			return is_array( $row ) ? $row : null;
		}
	}
}
