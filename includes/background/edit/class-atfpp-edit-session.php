<?php
/**
 * The session of one open translation popup of the editor.
 *
 * @package ATFPP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ATFPP_Edit_Session' ) ) {
	/**
	 * Keeps what a popup needs between its calls in one transient for two hours: who started it, which page and languages, the
	 * provider and the mode, `modified` of the source page (a call is refused when the page changed) and the translations made so
	 * far, by ref. The rows of the page are NOT kept: every call reads the source page again, so a very large page never becomes a
	 * very large transient.
	 *
	 * The token is random (32 characters) and belongs to one user. A session is read only by its owner. Every change is made under a
	 * short lock, so two batches that finish together do not lose each other's translations. The number of calls that one user may
	 * run at the same time is limited by the same kind of lock. A lock is one row in the options table that exists only while the
	 * lock is held; the insert fails when the row is there, which makes it safe between requests.
	 */
	final class ATFPP_Edit_Session {

		/**
		 * Time to live of a session, in seconds (two hours).
		 */
		const TTL = 7200;

		/**
		 * Most calls of one user that run at the same time.
		 */
		const MAX_CALLS = 3;

		/**
		 * A lock that is older than this many seconds is the left over of a request that died, and is taken over.
		 */
		const LOCK_STALE = 150;

		/**
		 * The start of the names of the transients and of the locks.
		 */
		const PREFIX      = 'atfpp_edit_';
		const INDEX_START = 'atfpp_edit_idx_';
		const LOCK_START  = 'atfpp_elock_';
		const CALL_START  = 'atfpp_ecall_';

		/**
		 * Make a session and delete the older one of the same user and pair.
		 *
		 * @param array $data The session. It must have `user`, `source_id` and `target_lang`; `t` (the translations by ref) starts empty.
		 * @return string The token.
		 */
		public static function create( array $data ) {
			$data  = array_merge(
				array(
					't'       => array(),
					'created' => time(),
				),
				$data
			);
			$token = wp_generate_password( 32, false, false );
			$index = self::index_name( $data );
			$old   = get_transient( $index );

			if ( is_string( $old ) && self::valid_token( $old ) ) {
				delete_transient( self::PREFIX . $old );
			}

			set_transient( self::PREFIX . $token, $data, self::TTL );
			set_transient( $index, $token, self::TTL );

			return $token;
		}

		/**
		 * Read the session of a user.
		 *
		 * @param string $token   The token.
		 * @param int    $user_id The user who asks.
		 * @return array|null The session, or null when it is unknown, expired or belongs to another user.
		 */
		public static function get( $token, $user_id ) {
			return self::read( $token, $user_id, false );
		}

		/**
		 * Change a session under a lock. The callback gets the session read again inside the lock, and returns the new session, or a
		 * WP_Error to leave the session as it is.
		 *
		 * @param string   $token   The token.
		 * @param int      $user_id The user who asks.
		 * @param callable $change  Function( array $session ): array|WP_Error.
		 * @return array|WP_Error|null The new session, the error of the callback, or null when the session is gone or the lock was not got.
		 */
		public static function update( $token, $user_id, callable $change ) {
			if ( ! self::valid_token( $token ) ) {
				return null;
			}

			$lock = self::LOCK_START . $token;
			$got  = false;

			for ( $try = 0; $try < 40; $try++ ) {
				if ( self::take( $lock ) ) {
					$got = true;
					break;
				}

				usleep( 50000 );
			}

			if ( ! $got ) {
				return null;
			}

			// Inside the lock the session is read from the database, not from the copy that this request keeps in memory: another
			// request may have saved it while this one was waiting (for example during the call to the AI).
			$session = self::read( $token, $user_id, true );

			if ( null === $session ) {
				self::drop( $lock );

				return null;
			}

			$result = $change( $session );

			if ( is_array( $result ) ) {
				set_transient( self::PREFIX . $token, $result, self::TTL );
			}

			self::drop( $lock );

			return $result;
		}

		/**
		 * Delete the session of a user.
		 *
		 * @param string $token   The token.
		 * @param int    $user_id The user who asks.
		 * @return bool True when a session of this user was deleted.
		 */
		public static function delete( $token, $user_id ) {
			$session = self::get( $token, $user_id );

			if ( null === $session ) {
				return false;
			}

			delete_transient( self::PREFIX . $token );

			// The index of the pair points to this token: it goes too.
			$index = self::index_name( $session );

			if ( get_transient( $index ) === $token ) {
				delete_transient( $index );
			}

			return true;
		}

		/**
		 * Take one of the call places of a user (at most MAX_CALLS at the same time).
		 *
		 * @param int $user_id The user.
		 * @return string|false The name of the place, to give to release_call(), or false when all places are used.
		 */
		public static function acquire_call( $user_id ) {
			for ( $place = 1; $place <= self::MAX_CALLS; $place++ ) {
				$name = self::CALL_START . (int) $user_id . '_' . $place;

				if ( self::take( $name ) ) {
					return $name;
				}
			}

			return false;
		}

		/**
		 * Give a call place back.
		 *
		 * @param string|false $name The name from acquire_call().
		 * @return void
		 */
		public static function release_call( $name ) {
			if ( is_string( $name ) && 0 === strpos( $name, self::CALL_START ) ) {
				self::drop( $name );
			}
		}

		/**
		 * Whether a value looks like a token.
		 *
		 * @param mixed $token The value.
		 * @return bool
		 */
		public static function valid_token( $token ) {
			return is_string( $token ) && self::only_chars( $token, 'alnum', 32, 32 );
		}

		/**
		 * Read a session of a user.
		 *
		 * @param string $token   The token.
		 * @param int    $user_id The user who asks.
		 * @param bool   $fresh   True to forget the copy that this request keeps in memory and read the stored one. Without an external
		 *                        object cache the transient is an option, and the copy of an option is not shared between requests.
		 * @return array|null The session, or null.
		 */
		private static function read( $token, $user_id, $fresh ) {
			if ( ! self::valid_token( $token ) ) {
				return null;
			}

			if ( $fresh && ! wp_using_ext_object_cache() ) {
				wp_cache_delete( '_transient_' . self::PREFIX . $token, 'options' );
				wp_cache_delete( '_transient_timeout_' . self::PREFIX . $token, 'options' );
			}

			$data = get_transient( self::PREFIX . $token );

			if ( ! is_array( $data ) || ! isset( $data['user'] ) || (int) $data['user'] !== (int) $user_id ) {
				return null;
			}

			return $data;
		}

		/**
		 * The name of the transient that points to the session of a user and pair.
		 *
		 * @param array $session The session, or the data of one.
		 * @return string
		 */
		private static function index_name( array $session ) {
			return self::INDEX_START . md5( (int) $session['user'] . '|' . (int) $session['source_id'] . '|' . (string) $session['target_lang'] );
		}

		/**
		 * Take a lock. A row older than LOCK_STALE seconds is removed first.
		 *
		 * @param string $name The name of the lock.
		 * @return bool True when the lock is taken.
		 */
		private static function take( $name ) {
			global $wpdb;

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$stamp = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );

			if ( '' !== $stamp && (int) $stamp < time() - self::LOCK_STALE ) {
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $stamp ) );
			}

			$taken = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", $name, (string) time() ) );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			return 1 === (int) $taken;
		}

		/**
		 * Give a lock back.
		 *
		 * @param string $name The name of the lock.
		 * @return void
		 */
		private static function drop( $name ) {
			global $wpdb;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) );
		}

		/**
		 * Whether a string is only characters of a set, from $min to $max of them. A pattern that ends with
		 * an unescaped dollar sign also matches before one line feed at the very end, so such a line feed is allowed too.
		 *
		 * @param string $text String.
		 * @param string $set  One of: alnum (A-Z a-z 0-9), digit (0-9), lowerhex (a-f 0-9), field (A-Z a-z 0-9 _).
		 * @param int    $min  Least number of characters.
		 * @param int    $max  Most number of characters, 0 for no limit.
		 * @return bool
		 */
		private static function only_chars( $text, $set, $min, $max ) {
			$text = (string) $text;
			if ( '' !== $text && "\n" === substr( $text, -1 ) ) {
				$text = substr( $text, 0, -1 );
			}
			$length = strlen( $text );
			if ( $length < $min || ( $max > 0 && $length > $max ) ) {
				return false;
			}
			for ( $i = 0; $i < $length; $i++ ) {
				$c = $text[ $i ];
				if ( 'lowerhex' === $set ) {
					$ok = ( $c >= '0' && $c <= '9' ) || ( $c >= 'a' && $c <= 'f' );
				} else {
					$ok = ( $c >= '0' && $c <= '9' )
						|| ( 'digit' !== $set && ( ( $c >= 'a' && $c <= 'z' ) || ( $c >= 'A' && $c <= 'Z' ) ) )
						|| ( 'field' === $set && '_' === $c );
				}
				if ( ! $ok ) {
					return false;
				}
			}
			return true;
		}
	}
}
