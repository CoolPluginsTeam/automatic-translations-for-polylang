<?php
/**
 * Runs of the translation queue: one run is one "Translate" click with all its jobs.
 *
 * @package ATFPP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ATFPP_Queue_Runs' ) ) {
	/**
	 * The table `atfpp_runs` holds one row for each run and the counters the screens show (total, done, done with warnings,
	 * failed, skipped, cancelled) and whether the run is still open.
	 *
	 * The counters are never counted up or down one by one. refresh_counters() recomputes all of them from the jobs table
	 * in one query, so a request that dies in the middle can not leave a wrong number, and the next call repairs it.
	 *
	 * Nothing here hooks into WordPress.
	 */
	final class ATFPP_Queue_Runs {

		/**
		 * State of a run that still has a job that is not finished.
		 */
		const STATE_OPEN = 'open';

		/**
		 * State of a run whose jobs are all finished.
		 */
		const STATE_CLOSED = 'closed';

		/**
		 * Make a run.
		 *
		 * @param array $args `created_by`, `provider`, `mode`, `kind` and `total` (the number of jobs that will be added).
		 * @return int The run id, or 0 when the row could not be written.
		 */
		public static function create( array $args ) {
			global $wpdb;

			$now = current_time( 'mysql', true );
			$row = array(
				'created_by' => isset( $args['created_by'] ) ? absint( $args['created_by'] ) : 0,
				'provider'   => isset( $args['provider'] ) ? sanitize_key( $args['provider'] ) : '',
				'mode'       => isset( $args['mode'] ) ? sanitize_key( $args['mode'] ) : 'new',
				'kind'       => isset( $args['kind'] ) ? sanitize_key( $args['kind'] ) : 'post',
				'total'      => isset( $args['total'] ) ? absint( $args['total'] ) : 0,
				'state'      => self::STATE_OPEN,
				'created_at' => $now,
				'updated_at' => $now,
			);

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The queue is its own table.
			$written = $wpdb->insert( ATFPP_BG_Schema::table( 'runs' ), $row );

			return $written ? (int) $wpdb->insert_id : 0;
		}

		/**
		 * Read a run.
		 *
		 * @param int $run_id Run id.
		 * @return array|null The row, or null.
		 */
		public static function get( $run_id ) {
			global $wpdb;

			$table = ATFPP_BG_Schema::table( 'runs' );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is the prefix plus a fixed suffix; the %i placeholder needs WP 6.2 and the plugin supports WP 5.0.
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE run_id = %d", absint( $run_id ) ), ARRAY_A );

			return is_array( $row ) ? $row : null;
		}

		/**
		 * Count the jobs of a run again and write the counters. The run is closed when no job is open any more.
		 *
		 * @param int $run_id Run id.
		 * @return array|null `total`, `done`, `warned`, `failed`, `skipped`, `cancelled`, `open_jobs` and `state`, or null when the
		 *                    run does not exist.
		 */
		public static function refresh_counters( $run_id ) {
			global $wpdb;

			$run_id = absint( $run_id );
			$runs   = ATFPP_BG_Schema::table( 'runs' );
			$jobs   = ATFPP_BG_Schema::table( 'jobs' );
			$final  = ATFPP_Queue_Table::FINAL_STATES;

			if ( $run_id < 1 || null === self::get( $run_id ) ) {
				return null;
			}

			$in = implode( ', ', array_fill( 0, count( $final ), '%s' ) );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- See get(). The only interpolated parts are the table name and a list of %s placeholders for the final states; the sniff can not count the values of array_merge().
			$count = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT COUNT(*) AS total,
						SUM( CASE WHEN state = %s THEN 1 ELSE 0 END ) AS done,
						SUM( CASE WHEN state = %s THEN 1 ELSE 0 END ) AS warned,
						SUM( CASE WHEN state = %s THEN 1 ELSE 0 END ) AS failed,
						SUM( CASE WHEN state = %s THEN 1 ELSE 0 END ) AS skipped,
						SUM( CASE WHEN state = %s THEN 1 ELSE 0 END ) AS cancelled,
						SUM( CASE WHEN state IN ( {$in} ) THEN 0 ELSE 1 END ) AS open_jobs
					FROM {$jobs} WHERE run_id = %d",
					array_merge(
						array(
							ATFPP_Queue_Table::STATE_DONE,
							ATFPP_Queue_Table::STATE_DONE_WARN,
							ATFPP_Queue_Table::STATE_FAILED,
							ATFPP_Queue_Table::STATE_SKIPPED,
							ATFPP_Queue_Table::STATE_CANCELLED,
						),
						$final,
						array( $run_id )
					)
				),
				ARRAY_A
			);

			$counters = array(
				'total'     => (int) $count['total'],
				'done'      => (int) $count['done'],
				'warned'    => (int) $count['warned'],
				'failed'    => (int) $count['failed'],
				'skipped'   => (int) $count['skipped'],
				'cancelled' => (int) $count['cancelled'],
				'open_jobs' => (int) $count['open_jobs'],
			);
			$state    = $counters['open_jobs'] > 0 ? self::STATE_OPEN : self::STATE_CLOSED;

			$wpdb->update(
				$runs,
				array(
					'total'      => $counters['total'],
					'done'       => $counters['done'],
					'warned'     => $counters['warned'],
					'failed'     => $counters['failed'],
					'skipped'    => $counters['skipped'],
					'cancelled'  => $counters['cancelled'],
					'state'      => $state,
					'updated_at' => current_time( 'mysql', true ),
				),
				array( 'run_id' => $run_id )
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

			$counters['state'] = $state;

			return $counters;
		}

		/**
		 * Delete closed runs that have no job left and were not changed for a long time.
		 *
		 * @param int $days Age in days.
		 * @return int Number of runs deleted.
		 */
		public static function prune( $days = 180 ) {
			global $wpdb;

			$runs   = ATFPP_BG_Schema::table( 'runs' );
			$jobs   = ATFPP_BG_Schema::table( 'jobs' );
			$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( absint( $days ) * DAY_IN_SECONDS ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- See get().
			$deleted = $wpdb->query( $wpdb->prepare( "DELETE r FROM {$runs} AS r WHERE r.state = %s AND r.updated_at < %s AND NOT EXISTS ( SELECT 1 FROM {$jobs} AS j WHERE j.run_id = r.run_id )", self::STATE_CLOSED, $cutoff ) );

			return (int) $deleted;
		}
	}
}
