<?php
/**
 * Shared translation statistics storage and migration for Cool Plugins translation plugins.
 *
 * Prefix-agnostic core designed to be dropped unchanged into all 10 Cool Plugins
 * translation plugins (AutoPoly Free/Pro, Loco Addon Free/Pro, Linguator Free/Pro,
 * TranslatePress Addon Free/Pro, AutoMLP Free/Pro).
 *
 * @package ATFPP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'CPT_Translation_Stats' ) ) {

	/**
	 * Manages the shared cpt_translation_stats option, concurrency locking,
	 * nested usage/monthly/error recording, and resumable migration from legacy options.
	 */
	class CPT_Translation_Stats {

		/**
		 * Shared option name (stored with autoload = false).
		 */
		const OPTION_NAME = 'cpt_translation_stats';

		/**
		 * Legacy shared option name.
		 */
		const LEGACY_OPTION = 'cpt_dashboard_data';

		/**
		 * Legacy AutoMLP option name.
		 */
		const AUTOMLP_LEGACY_OPTION = 'automlp_ai_dashboard_data';

		/**
		 * Temporary resumable migration state option (autoload = false).
		 */
		const MIGRATION_STATE_OPTION = 'cpt_translation_stats_migration_state';

		/**
		 * Maximum distinct non-empty models stored per provider in usage; overflow folds into 'other'.
		 */
		const MAX_MODELS = 100;

		/**
		 * Rows processed per chunk during migration.
		 */
		const MIGRATION_CHUNK_SIZE = 500;

		/**
		 * Advisory DB lock timeout in seconds.
		 */
		const LOCK_TIMEOUT = 5;

		/**
		 * Maximum number of distinct plugin versions kept per error entry.
		 */
		const MAX_ERROR_VERSIONS = 3;

		/**
		 * Maximum number of months kept in the monthly breakdown.
		 */
		const MAX_MONTHS = 12;

		/**
		 * Strict whitelist of canonical error codes (prevents untrusted/dynamic error keys).
		 *
		 * @var string[]
		 */
		const CANONICAL_ERROR_CODES = array(
			'provider_not_configured',
			'provider_invalid_key',
			'provider_quota',
			'provider_rate_limited',
			'provider_timeout',
			'provider_unavailable',
			'provider_invalid_model',
			'provider_empty_response',
			'provider_lang_unsupported',
			'provider_circuit_open',
			'provider_failed',
			'browser_lang_unsupported',
			'browser_api_unavailable',
			'browser_busy',
			'browser_prepare_failed',
			'browser_finish_failed',
			'browser_failed',
			'parser_builder_unsupported',
			'parser_source_changed',
			'parser_structure_changed',
			'parser_ref_collision',
			'parser_failed',
			'quality_segment_missing',
			'quality_format_lost',
			'quality_placeholder_mismatch',
			'quality_failed',
			'writer_nothing_translated',
			'writer_target_exists',
			'writer_target_missing',
			'writer_write_failed',
			'writer_forbidden',
			'writer_failed',
			'env_polylang_missing',
			'env_source_missing',
			'env_source_trashed',
			'env_target_trashed',
			'env_language_invalid',
			'env_user_missing',
			'env_kind_unsupported',
			'env_failed',
			'queue_max_retries',
			'queue_pair_busy',
			'queue_cancelled',
			'queue_failed',
			'mcp_validation',
			'mcp_write_failed',
			'mcp_builder_error',
			'mcp_failed',
		);

		/**
		 * Registry of all 10 Cool Plugins translation plugins mapped by stats prefix.
		 *
		 * @var array<string, array{option: string, slugs: string[]}>
		 */
		const PLUGIN_MAP = array(
			'atfp'       => array(
				'option' => self::LEGACY_OPTION,
				'slugs'  => array(
					'automatic-translations-for-polylang/automatic-translation-for-polylang.php',
					'autopoly-ai-translation-for-polylang-pro/autopoly-ai-translation-for-polylang-pro.php',
				),
			),
			'atlt'       => array(
				'option' => self::LEGACY_OPTION,
				'slugs'  => array(
					'automatic-translator-addon-for-loco-translate/automatic-translator-addon-for-loco-translate.php',
					'loco-automatic-translate-addon-pro/loco-automatic-translate-addon-pro.php',
				),
			),
			'lmat'       => array(
				'option' => self::LEGACY_OPTION,
				'slugs'  => array(
					'translate-words/translate-wp-words.php',
					'linguator-pro/linguator-pro.php',
				),
			),
			'tpa'        => array(
				'option' => self::LEGACY_OPTION,
				'slugs'  => array(
					'automatic-translate-addon-for-translatepress/automatic-translate-addon-for-translatepress.php',
					'automatic-translate-addon-pro-for-translatepress/automatic-translate-addon-for-translatepress-pro.php',
				),
			),
			'automlp_ai' => array(
				'option' => self::AUTOMLP_LEGACY_OPTION,
				'slugs'  => array(
					'wpml-translation-check/index.php',
					'automlp-pro/automlp-pro.php',
				),
			),
		);

		/**
		 * Per-request guard so maybe_migrate() only runs once per prefix per request.
		 *
		 * @var array<string, bool>
		 */
		private static $checked_this_request = array();

		/**
		 * Post/term meta key marking translated objects, per stats prefix. Each plugin registers its own key.
		 *
		 * @var array<string, string>
		 */
		private static $object_meta = array();

		/**
		 * Register the meta key a plugin uses to mark translated posts and terms (used for the unique count).
		 *
		 * @param string $prefix   Plugin stats prefix.
		 * @param string $meta_key Meta key.
		 * @return void
		 */
		public static function set_object_meta( $prefix, $meta_key ) {
			self::$object_meta[ sanitize_key( (string) $prefix ) ] = sanitize_key( (string) $meta_key );
		}

		/**
		 * Run migration if legacy options exist or this prefix has not yet recorded its migration marker.
		 *
		 * Fast no-op once migrated and no legacy options are present.
		 *
		 * @param string $current_prefix Current plugin stats prefix (e.g. 'atfp').
		 * @param string $plugin_version Current plugin version.
		 * @return bool True if migration ran, false if skipped.
		 */
		public static function maybe_migrate( $current_prefix, $plugin_version = '' ) {
			$current_prefix = sanitize_key( (string) $current_prefix );

			if ( '' === $current_prefix || ! empty( self::$checked_this_request[ $current_prefix ] ) ) {
				return false;
			}

			self::$checked_this_request[ $current_prefix ] = true;

			$has_legacy  = false !== get_option( self::LEGACY_OPTION, false );
			$has_automlp = false !== get_option( self::AUTOMLP_LEGACY_OPTION, false );
			$has_state   = false !== get_option( self::MIGRATION_STATE_OPTION, false );

			if ( ! $has_legacy && ! $has_automlp && ! $has_state ) {
				$stats = get_option( self::OPTION_NAME, false );
				if ( is_array( $stats ) && isset( $stats['plugins'][ $current_prefix ]['migration']['status'] ) && 'completed' === $stats['plugins'][ $current_prefix ]['migration']['status'] ) {
					return false;
				}
			}

			// Cap chunks on web requests so very large legacy options resume cleanly without timing out.
			$max_chunks = ( defined( 'WP_CLI' ) && WP_CLI ) ? 0 : 4;

			return self::migrate( $current_prefix, $plugin_version, $max_chunks );
		}

		/**
		 * Migrate legacy stats options into cpt_translation_stats.
		 *
		 * Idempotent and resumable: processes rows in chunks with a persisted cursor,
		 * leaves installed other plugins' prefixes untouched, converts uninstalled
		 * prefixes directly into the new schema, and deletes legacy options as soon
		 * as no unmigrated installed-plugin prefixes remain.
		 *
		 * @param string $current_prefix Current plugin stats prefix (e.g. 'atfp').
		 * @param string $plugin_version Current plugin version.
		 * @param int    $max_chunks     Optional max chunks per call (0 = unlimited).
		 * @return bool True on completion/progress.
		 */
		public static function migrate( $current_prefix, $plugin_version = '', $max_chunks = 0 ) {
			$current_prefix = sanitize_key( (string) $current_prefix );
			$plugin_version = sanitize_text_field( (string) $plugin_version );
			$max_chunks     = max( 0, (int) $max_chunks );

			if ( '' === $current_prefix ) {
				return false;
			}

			// Keep AutoPoly's pre-1.4.0 string-to-word migration in the chain before reading cpt_dashboard_data.
			if ( 'atfp' === $current_prefix ) {
				$previous_version = get_option( 'atfp-v', false );
				$migration_status = get_option( 'atfp_translation_string_migration', false );

				if ( $previous_version && version_compare( (string) $previous_version, '1.4.0', '<' ) && ! $migration_status && class_exists( 'ATFPP_Helper' ) && is_callable( array( 'ATFPP_Helper', 'translation_data_migration' ) ) ) {
					ATFPP_Helper::translation_data_migration();
				}
			}

			$installed_plugins = self::get_installed_plugin_files();

			return (bool) self::with_lock(
				static function () use ( $current_prefix, $plugin_version, $max_chunks, $installed_plugins ) {
					$stats          = self::read_fresh_stats();
					$state          = self::read_fresh_option( self::MIGRATION_STATE_OPTION, array() );
					$state          = is_array( $state ) ? $state : array();
					$chunks_done    = 0;
					$hit_chunk_cap  = false;
					$stats_modified = false;

					// Process cpt_dashboard_data.
					$legacy = self::read_fresh_option( self::LEGACY_OPTION, false );
					if ( is_array( $legacy ) ) {
						$legacy_modified = false;

						foreach ( array_keys( $legacy ) as $raw_prefix ) {
							$pfx = sanitize_key( (string) $raw_prefix );

							if ( '' === $pfx ) {
								unset( $legacy[ $raw_prefix ] );
								$legacy_modified = true;
								continue;
							}

							$is_own = ( $pfx === $current_prefix );

							// Do not touch another prefix whose plugin is installed; it will migrate itself.
							if ( ! $is_own && self::is_prefix_installed( $pfx, $installed_plugins ) ) {
								continue;
							}

							$rows = is_array( $legacy[ $raw_prefix ] ) ? array_values( $legacy[ $raw_prefix ] ) : array();

							$result = self::migrate_prefix_rows(
								$stats,
								$state,
								$pfx,
								$rows,
								$is_own,
								$plugin_version,
								$max_chunks,
								$chunks_done
							);

							$stats_modified = true;

							if ( $result['done'] ) {
								unset( $legacy[ $raw_prefix ] );
								$legacy_modified = true;
							}

							if ( $result['capped'] ) {
								$hit_chunk_cap = true;
								break;
							}
						}

						if ( $legacy_modified ) {
							if ( empty( $legacy ) ) {
								delete_option( self::LEGACY_OPTION );
							} else {
								update_option( self::LEGACY_OPTION, $legacy, false );
							}
						}
					} elseif ( false !== $legacy ) {
						// Corrupt/empty non-array option; clean it up.
						delete_option( self::LEGACY_OPTION );
					}

					// Process automlp_ai_dashboard_data if we have not hit chunk cap.
					if ( ! $hit_chunk_cap ) {
						$automlp = self::read_fresh_option( self::AUTOMLP_LEGACY_OPTION, false );
						if ( is_array( $automlp ) ) {
							$is_own_automlp = ( 'automlp_ai' === $current_prefix );

							if ( $is_own_automlp || ! self::is_prefix_installed( 'automlp_ai', $installed_plugins ) ) {
								$rows = array();

								if ( isset( $automlp['automlp_ai'] ) && is_array( $automlp['automlp_ai'] ) ) {
									$rows = array_values( $automlp['automlp_ai'] );
								} else {
									// Fallback if rows sit under another key inside automlp_ai_dashboard_data.
									foreach ( $automlp as $sub ) {
										if ( is_array( $sub ) ) {
											foreach ( $sub as $item ) {
												if ( is_array( $item ) ) {
													$rows[] = $item;
												}
											}
										}
									}
								}

								$result = self::migrate_prefix_rows(
									$stats,
									$state,
									'automlp_ai',
									$rows,
									$is_own_automlp,
									$plugin_version,
									$max_chunks,
									$chunks_done
								);

								$stats_modified = true;

								if ( $result['done'] ) {
									delete_option( self::AUTOMLP_LEGACY_OPTION );
								}

								if ( $result['capped'] ) {
									$hit_chunk_cap = true;
								}
							}
						} elseif ( false !== $automlp ) {
							delete_option( self::AUTOMLP_LEGACY_OPTION );
						}
					}

					// Ensure current prefix has a completed migration marker even on a fresh install with no legacy data.
					if ( ! $hit_chunk_cap && ! isset( $stats['plugins'][ $current_prefix ]['migration'] ) ) {
						if ( ! isset( $stats['plugins'][ $current_prefix ] ) ) {
							$stats['plugins'][ $current_prefix ] = self::empty_plugin_bucket();
						}

						$stats['plugins'][ $current_prefix ]['migration'] = array(
							'status'         => 'completed',
							'plugin_version' => '' !== $plugin_version ? $plugin_version : null,
							'completed_at'   => gmdate( 'Y-m-d\TH:i:s\Z' ),
						);

						$stats_modified = true;
					}

					if ( $stats_modified ) {
						self::save_stats( $stats );
					}

					if ( empty( $state ) ) {
						delete_option( self::MIGRATION_STATE_OPTION );
					} else {
						update_option( self::MIGRATION_STATE_OPTION, $state, false );
					}

					return true;
				}
			);
		}

		/**
		 * Process legacy rows for a single prefix in resumable chunks.
		 *
		 * @param array  $stats          Stats option array (by reference).
		 * @param array  $state          Migration cursor state (by reference).
		 * @param string $prefix         Stats prefix.
		 * @param array  $rows           Flat list of legacy rows.
		 * @param bool   $is_own         Whether this prefix belongs to the currently running plugin.
		 * @param string $plugin_version Current plugin version.
		 * @param int    $max_chunks     Chunk limit (0 = unlimited).
		 * @param int    $chunks_done    Chunks completed so far (by reference).
		 * @return array{done: bool, capped: bool}
		 */
		private static function migrate_prefix_rows( array &$stats, array &$state, $prefix, array $rows, $is_own, $plugin_version, $max_chunks, &$chunks_done ) {
			if ( ! isset( $stats['plugins'][ $prefix ] ) || ! is_array( $stats['plugins'][ $prefix ] ) ) {
				$stats['plugins'][ $prefix ] = self::empty_plugin_bucket();
			}

			$total = count( $rows );

			if ( ! isset( $state[ $prefix ] ) || ! is_array( $state[ $prefix ] ) ) {
				$state[ $prefix ] = array(
					'offset'       => 0,
					'seen_objects' => array(),
				);
			}

			$offset       = isset( $state[ $prefix ]['offset'] ) ? max( 0, (int) $state[ $prefix ]['offset'] ) : 0;
			$seen_objects = isset( $state[ $prefix ]['seen_objects'] ) && is_array( $state[ $prefix ]['seen_objects'] ) ? $state[ $prefix ]['seen_objects'] : array();
			$capped       = false;

			// Plugins and themes counted before must not be counted again when old rows appear a second time.
			if ( 'atlt' === $prefix && isset( $stats['objects'][ $prefix ] ) && is_array( $stats['objects'][ $prefix ] ) ) {
				$seen_objects += $stats['objects'][ $prefix ];
			}

			while ( $offset < $total ) {
				$chunk = array_slice( $rows, $offset, self::MIGRATION_CHUNK_SIZE );

				foreach ( $chunk as $row ) {
					if ( ! is_array( $row ) ) {
						continue;
					}

					self::apply_legacy_row( $stats['plugins'][ $prefix ], $prefix, $row, $seen_objects );
				}

				$offset += count( $chunk );
				++$chunks_done;

				$state[ $prefix ]['offset']       = $offset;
				$state[ $prefix ]['seen_objects'] = $seen_objects;

				if ( 'atlt' === $prefix ) {
					$stats['objects'][ $prefix ] = $seen_objects;
				}

				// Persist progress after each chunk so an interrupted run resumes without double counting.
				self::prune_monthly( $stats['plugins'][ $prefix ]['monthly'] );
				self::save_stats( $stats );
				update_option( self::MIGRATION_STATE_OPTION, $state, false );

				if ( $max_chunks > 0 && $chunks_done >= $max_chunks && $offset < $total ) {
					$capped = true;
					break;
				}
			}

			if ( $offset >= $total ) {
				self::prune_monthly( $stats['plugins'][ $prefix ]['monthly'] );

				$stats['plugins'][ $prefix ]['migration'] = array(
					'status'         => $is_own ? 'completed' : 'converted',
					'plugin_version' => $is_own && '' !== $plugin_version ? $plugin_version : null,
					'completed_at'   => gmdate( 'Y-m-d\TH:i:s\Z' ),
				);

				if ( 'atfp' === $prefix ) {
					wp_cache_delete( 'atfp_translation_data_post_ids', 'atfp_translation_info' );
					delete_transient( 'atfp_translation_data_post_ids' );
				}

				unset( $state[ $prefix ] );

				return array(
					'done'   => true,
					'capped' => false,
				);
			}

			return array(
				'done'   => false,
				'capped' => $capped,
			);
		}

		/**
		 * Convert and fold one legacy row into a plugin's new stats bucket.
		 *
		 * @param array  $plugin_bucket Target plugin bucket (by reference).
		 * @param string $prefix        Stats prefix ('atfp', 'atlt', 'lmat', 'tpa', 'automlp_ai', etc.).
		 * @param array  $row           Raw legacy row.
		 * @param array  $seen_objects  Map of seen unique object keys for this migration run (by reference).
		 * @return void
		 */
		private static function apply_legacy_row( array &$plugin_bucket, $prefix, array $row, array &$seen_objects ) {
			$raw_provider = isset( $row['service_provider'] ) ? (string) $row['service_provider'] : '';
			$provider     = self::normalize_provider( $raw_provider );
			$source_lang  = self::normalize_language( isset( $row['source_language'] ) ? (string) $row['source_language'] : '' );
			$target_lang  = self::normalize_language( isset( $row['target_language'] ) ? (string) $row['target_language'] : '' );
			$lang_pair    = $source_lang . '>' . $target_lang;

			$characters      = isset( $row['character_count'] ) ? max( 0, (int) $row['character_count'] ) : 0;
			$duration        = self::sanitize_duration( isset( $row['time_taken'] ) ? $row['time_taken'] : 0 );
			$strings         = 0;
			$words           = 0;
			$mode            = 'legacy-flow';
			$editor          = 'editor';
			$obj_type        = 'unknown';
			$obj_key         = '';
			$already_tracked = false;
			$date_tz         = 'utc';
			$post_id         = isset( $row['post_id'] ) ? (int) $row['post_id'] : 0;

			if ( 'atlt' === $prefix ) {
				$strings  = isset( $row['string_count'] ) ? max( 0, (int) $row['string_count'] ) : 0;
				$words    = isset( $row['word_count'] ) ? max( 0, (int) $row['word_count'] ) : 0;
				$editor   = 'loco';
				$obj_type = 'plugin_theme';
				$pt_name  = isset( $row['plugins_themes'] ) ? trim( (string) $row['plugins_themes'] ) : '';
				$obj_key  = self::object_name_key( $pt_name );
			} elseif ( 'tpa' === $prefix ) {
				// TranslatePress quirks: bulk stores strings in string_count and uses site time; editor/auto store words in string_count.
				$raw_p_lower = strtolower( trim( $raw_provider ) );
				$is_bulk     = isset( $row['review_url'] ) || in_array( $raw_p_lower, array( 'chrome_ai', 'edge_ai' ), true );
				$is_auto     = ! $is_bulk && isset( $row['post_title'] );
				$raw_count   = isset( $row['string_count'] ) ? max( 0, (int) $row['string_count'] ) : 0;

				if ( $is_bulk ) {
					$strings = $raw_count;
					$words   = 0;
					$date_tz = 'site';
				} else {
					$strings = 0;
					$words   = $raw_count;
					$date_tz = $is_auto ? 'site' : 'utc';
				}

				// The bulk and automatic modes offer no Google Translate; there 'google' is the id of Google Gemini.
				if ( 'google' === $raw_p_lower && ( $is_bulk || $is_auto ) ) {
					$provider = 'gemini';
				}

				if ( $post_id > 0 ) {
					$obj_key  = 'post:' . $post_id;
					$obj_type = self::resolve_legacy_object_type( $post_id, $prefix, $row );
				}
			} elseif ( 'automlp_ai' === $prefix ) {
				$strings = isset( $row['string_count'] ) ? max( 0, (int) $row['string_count'] ) : 0;
				$words   = isset( $row['total_word_count'] ) ? max( 0, (int) $row['total_word_count'] ) : ( isset( $row['word_count'] ) ? max( 0, (int) $row['word_count'] ) : 0 );
				$editor  = ! empty( $row['editor_type'] ) ? self::normalize_editor( (string) $row['editor_type'] ) : 'editor';
				$date_tz = 'site';

				if ( $post_id > 0 ) {
					$obj_key  = 'post:' . $post_id;
					$obj_type = self::resolve_legacy_object_type( $post_id, $prefix, $row );
				}
			} else {
				// AutoPoly ('atfp'), Linguator ('lmat'), or any generic cpt_dashboard_data prefix.
				$strings = isset( $row['string_count'] ) ? max( 0, (int) $row['string_count'] ) : 0;
				$words   = isset( $row['word_count'] ) ? max( 0, (int) $row['word_count'] ) : 0;
				$editor  = ! empty( $row['editor_type'] ) ? self::normalize_editor( (string) $row['editor_type'] ) : 'editor';

				if ( ! empty( $row['taxonomy'] ) ) {
					$taxonomy = sanitize_key( (string) $row['taxonomy'] );
					$obj_type = '' !== $taxonomy ? 'term:' . $taxonomy : 'taxonomy';
					$obj_key  = $post_id > 0 ? 'term:' . $post_id : '';
				} elseif ( 'taxonomy' === $editor ) {
					$obj_type = 'taxonomy';
					$obj_key  = $post_id > 0 ? 'term:' . $post_id : '';
				} elseif ( $post_id > 0 ) {
					$obj_key  = 'post:' . $post_id;
					$obj_type = self::resolve_legacy_object_type( $post_id, $prefix, $row );

					// Check marker before backfill so a Pro -> free -> Pro re-run does not double-count already-tracked posts.
					if ( 'atfp' === $prefix && isset( self::$object_meta[ $prefix ] ) && is_string( get_post_type( $post_id ) ) ) {
						if ( '' !== (string) get_post_meta( $post_id, self::$object_meta[ $prefix ], true ) ) {
							$already_tracked = true;
						} else {
							update_post_meta( $post_id, self::$object_meta[ $prefix ], '1' );
						}
					}
				}
			}

			// Mark the object so later translations of it are not counted as new ones.
			if ( 'atfp' !== $prefix && isset( self::$object_meta[ $prefix ] ) && '' !== $obj_key && ! isset( $seen_objects[ $obj_key ] ) ) {
				$marked_kind     = ( 0 === strpos( $obj_key, 'term:' ) ) ? 'term' : 'post';
				$marked_now      = self::mark_object( $prefix, $marked_kind, $post_id );
				$already_tracked = ( false === $marked_now );
			}

			// Parse row timestamp for first_activity, last_activity, and monthly bucket (site timezone).
			$timestamp = self::parse_legacy_date( isset( $row['date_time'] ) ? (string) $row['date_time'] : '', $date_tz );

			// Update summary totals.
			$summary = &$plugin_bucket['summary'];

			++$summary['translations'];
			$summary['legacy_translations'] = isset( $summary['legacy_translations'] ) ? (int) $summary['legacy_translations'] + 1 : 1;
			$summary['characters']         += $characters;
			$summary['words']              += $words;
			$summary['strings']            += $strings;
			$summary['duration_seconds']   += $duration;

			if ( '' !== $obj_key && ! isset( $seen_objects[ $obj_key ] ) ) {
				$seen_objects[ $obj_key ] = true;
				if ( ! $already_tracked ) {
					++$summary['unique_objects'];
				}
			}

			if ( null !== $timestamp ) {
				$activity_date = gmdate( 'Y-m-d', $timestamp );
				if ( '' === $summary['first_activity'] || $activity_date < $summary['first_activity'] ) {
					$summary['first_activity'] = $activity_date;
				}
				if ( '' === $summary['last_activity'] || $activity_date > $summary['last_activity'] ) {
					$summary['last_activity'] = $activity_date;
				}

				$month_key = gmdate( 'Y-m', $timestamp );
				self::increment_monthly( $plugin_bucket['monthly'], $month_key, $provider, 1, $characters, 0, 0 );
			}

			// Update flat keyed usage row: provider|model|mode|editor|object_type|source|target.
			// Result fields (succeeded/failed/cancelled/retried/skipped) remain 0/omitted for migrated rows (no guessing).
			$bucket             = &self::ensure_usage_bucket( $plugin_bucket['usage'], $provider, '', $mode, $editor, $obj_type, $source_lang, $target_lang );
			$bucket['requests'] = ( isset( $bucket['requests'] ) ? (int) $bucket['requests'] : 0 ) + 1;
			if ( ! isset( $bucket['by_type'] ) || ! is_array( $bucket['by_type'] ) ) {
				$bucket['by_type'] = array();
			}
			$bucket['by_type']['legacy'] = ( isset( $bucket['by_type']['legacy'] ) ? (int) $bucket['by_type']['legacy'] : 0 ) + 1;
			$bucket['characters']        = ( isset( $bucket['characters'] ) ? (int) $bucket['characters'] : 0 ) + $characters;
			$bucket['words']             = ( isset( $bucket['words'] ) ? (int) $bucket['words'] : 0 ) + $words;
			$bucket['strings']           = ( isset( $bucket['strings'] ) ? (int) $bucket['strings'] : 0 ) + $strings;
			$bucket['duration_seconds']  = ( isset( $bucket['duration_seconds'] ) ? (int) $bucket['duration_seconds'] : 0 ) + $duration;
		}

		/**
		 * Record a translation event (success, failure, cancellation, retry, or skip).
		 *
		 * @param string $prefix Plugin stats prefix (e.g. 'atfp').
		 * @param array  $event  Event data:
		 *   - provider (string)
		 *   - mode (string): popup|bulk|background|mcp|auto|editor|unknown
		 *   - editor (string)
		 *   - object_type (string)
		 *   - object_id (int)
		 *   - object_kind (string): post|term
		 *   - object_name (string) Plugin or theme name, for objects without an ID ('atlt').
		 *   - taxonomy (string)
		 *   - source_language (string)
		 *   - target_language (string)
		 *   - result (string): succeeded|failed|cancelled|retried|skipped
		 *   - characters (int)
		 *   - words (int)
		 *   - strings (int)
		 *   - duration_seconds (int)
		 *   - error_code (string)
		 *   - error_location (string)
		 *   - error_message (string)
		 *   - plugin_version (string)
		 *   - timestamp (int) Unix timestamp, defaults to time().
		 * @return bool True on success.
		 */
		public static function record( $prefix, array $event ) {
			$prefix = sanitize_key( (string) $prefix );

			if ( '' === $prefix ) {
				return false;
			}

			$provider    = self::normalize_provider( isset( $event['provider'] ) ? (string) $event['provider'] : '' );
			$mode        = self::normalize_mode( isset( $event['mode'] ) ? (string) $event['mode'] : 'unknown' );
			$editor      = self::normalize_editor( isset( $event['editor'] ) ? (string) $event['editor'] : 'unknown' );
			$object_id   = isset( $event['object_id'] ) ? absint( $event['object_id'] ) : 0;
			$object_kind = isset( $event['object_kind'] ) && 'term' === $event['object_kind'] ? 'term' : 'post';
			$taxonomy    = isset( $event['taxonomy'] ) ? sanitize_key( (string) $event['taxonomy'] ) : '';
			$object_type = self::normalize_object_type(
				isset( $event['object_type'] ) ? (string) $event['object_type'] : '',
				'post' === $object_kind ? $object_id : 0,
				$taxonomy
			);
			$source_lang = self::normalize_language( isset( $event['source_language'] ) ? (string) $event['source_language'] : '' );
			$target_lang = self::normalize_language( isset( $event['target_language'] ) ? (string) $event['target_language'] : '' );

			$result = isset( $event['result'] ) ? sanitize_key( (string) $event['result'] ) : 'succeeded';
			if ( ! in_array( $result, array( 'succeeded', 'failed', 'cancelled', 'retried', 'skipped' ), true ) ) {
				$result = 'succeeded';
			}

			$characters = isset( $event['characters'] ) ? max( 0, (int) $event['characters'] ) : 0;
			$words      = isset( $event['words'] ) ? max( 0, (int) $event['words'] ) : 0;
			$strings    = isset( $event['strings'] ) ? max( 0, (int) $event['strings'] ) : 0;
			$duration   = self::sanitize_duration( isset( $event['duration_seconds'] ) ? $event['duration_seconds'] : 0 );
			$retr_mode  = self::normalize_retranslation_mode( isset( $event['retranslation_mode'] ) ? (string) $event['retranslation_mode'] : '' );
			$model      = self::sanitize_model( isset( $event['model'] ) ? (string) $event['model'] : '' );
			$timestamp  = isset( $event['timestamp'] ) && is_numeric( $event['timestamp'] ) ? (int) $event['timestamp'] : time();
			$raw_code   = isset( $event['error_code'] ) ? sanitize_key( (string) $event['error_code'] ) : '';
			$message    = isset( $event['error_message'] ) ? self::sanitize_error_message( (string) $event['error_message'] ) : '';
			$error_code = '' !== $raw_code ? self::classify_error_code( $raw_code, $message, 'provider' ) : '';
			$location   = isset( $event['error_location'] ) ? self::sanitize_error_location( (string) $event['error_location'] ) : '';
			$version    = isset( $event['plugin_version'] ) ? sanitize_text_field( (string) $event['plugin_version'] ) : '';

			// Track unique object via meta marker before locking (meta ops are atomic enough and avoid DB work inside lock).
			$is_new_unique = false;
			if ( 'succeeded' === $result && $object_id > 0 && 'atfp' === $prefix && isset( self::$object_meta[ $prefix ] ) ) {
				if ( 'term' === $object_kind ) {
					if ( '' === (string) get_term_meta( $object_id, self::$object_meta[ $prefix ], true ) ) {
						update_term_meta( $object_id, self::$object_meta[ $prefix ], '1' );
						$is_new_unique = true;
					}
				} elseif ( '' === (string) get_post_meta( $object_id, self::$object_meta[ $prefix ], true ) ) {
					update_post_meta( $object_id, self::$object_meta[ $prefix ], '1' );
					wp_cache_delete( 'atfp_translation_data_post_ids', 'atfp_translation_info' );
					delete_transient( 'atfp_translation_data_post_ids' );
					$is_new_unique = true;
				}
			} elseif ( 'succeeded' === $result && $object_id > 0 && isset( self::$object_meta[ $prefix ] ) ) {
				$is_new_unique = true === self::mark_object( $prefix, $object_kind, $object_id );
			} elseif ( 'succeeded' === $result && ! empty( $event['is_new_unique'] ) ) {
				$is_new_unique = true;
			}

			// Plugins and themes have no ID, so their names are checked against the stored list inside the lock.
			$name_key = 'succeeded' === $result && 'atlt' === $prefix && isset( $event['object_name'] ) ? self::object_name_key( (string) $event['object_name'] ) : '';

			return (bool) self::with_lock(
				static function () use (
					$prefix,
					$provider,
					$mode,
					$editor,
					$object_type,
					$source_lang,
					$target_lang,
					$result,
					$characters,
					$words,
					$strings,
					$duration,
					$retr_mode,
					$model,
					$timestamp,
					$error_code,
					$location,
					$message,
					$version,
					$is_new_unique,
					$name_key
				) {
					$stats = self::read_fresh_stats();

					if ( '' !== $name_key && ! isset( $stats['objects'][ $prefix ][ $name_key ] ) ) {
						$stats['objects'][ $prefix ][ $name_key ] = true;
						$is_new_unique                            = true;
					}

					if ( ! isset( $stats['plugins'][ $prefix ] ) || ! is_array( $stats['plugins'][ $prefix ] ) ) {
						$stats['plugins'][ $prefix ] = self::empty_plugin_bucket();
					}

					$plugin = &$stats['plugins'][ $prefix ];

					// Enforce per-provider model cap before creating a new usage row.
					$capped_model = self::cap_provider_model( $plugin['usage'], $provider, $model );

					// Update flat keyed usage row.
					$bucket = &self::ensure_usage_bucket( $plugin['usage'], $provider, $capped_model, $mode, $editor, $object_type, $source_lang, $target_lang );

					$type_key = 'full' === $retr_mode ? 'retranslate_full' : ( 'edited' === $retr_mode ? 'retranslate_edited' : 'new' );

					// Retries increment 'retried' without double-counting the original request.
					if ( 'retried' !== $result ) {
						$bucket['requests'] = ( isset( $bucket['requests'] ) ? (int) $bucket['requests'] : 0 ) + 1;
						if ( ! isset( $bucket['by_type'] ) || ! is_array( $bucket['by_type'] ) ) {
							$bucket['by_type'] = array();
						}
						$bucket['by_type'][ $type_key ] = ( isset( $bucket['by_type'][ $type_key ] ) ? (int) $bucket['by_type'][ $type_key ] : 0 ) + 1;
					}
					$bucket[ $result ] = ( isset( $bucket[ $result ] ) ? (int) $bucket[ $result ] : 0 ) + 1;

					if ( 'succeeded' === $result ) {
						$bucket['characters']       = ( isset( $bucket['characters'] ) ? (int) $bucket['characters'] : 0 ) + $characters;
						$bucket['words']            = ( isset( $bucket['words'] ) ? (int) $bucket['words'] : 0 ) + $words;
						$bucket['strings']          = ( isset( $bucket['strings'] ) ? (int) $bucket['strings'] : 0 ) + $strings;
						$bucket['duration_seconds'] = ( isset( $bucket['duration_seconds'] ) ? (int) $bucket['duration_seconds'] : 0 ) + $duration;

						// Update summary for successful translations.
						++$plugin['summary']['translations'];
						if ( $is_new_unique ) {
							++$plugin['summary']['unique_objects'];
						}
						$plugin['summary']['characters']       += $characters;
						$plugin['summary']['words']            += $words;
						$plugin['summary']['strings']          += $strings;
						$plugin['summary']['duration_seconds'] += $duration;

						if ( ! isset( $plugin['summary']['new_translations'] ) ) {
							$plugin['summary']['new_translations'] = 0;
						}
						if ( ! isset( $plugin['summary']['retranslations'] ) || ! is_array( $plugin['summary']['retranslations'] ) ) {
							$plugin['summary']['retranslations'] = array(
								'total'  => 0,
								'full'   => 0,
								'edited' => 0,
							);
						}

						if ( '' !== $retr_mode ) {
							++$plugin['summary']['retranslations']['total'];
							++$plugin['summary']['retranslations'][ $retr_mode ];
						} else {
							++$plugin['summary']['new_translations'];
						}
					}

					$activity_date = gmdate( 'Y-m-d', $timestamp );
					if ( '' === $plugin['summary']['first_activity'] || $activity_date < $plugin['summary']['first_activity'] ) {
						$plugin['summary']['first_activity'] = $activity_date;
					}
					if ( '' === $plugin['summary']['last_activity'] || $activity_date > $plugin['summary']['last_activity'] ) {
						$plugin['summary']['last_activity'] = $activity_date;
					}

					// Update monthly stats (UTC) and prune to last 12 months.
					if ( 'retried' !== $result ) {
						$month_key     = gmdate( 'Y-m', $timestamp );
						$succeeded_inc = 'succeeded' === $result ? 1 : 0;
						$failed_inc    = 'failed' === $result ? 1 : 0;
						$cancelled_inc = 'cancelled' === $result ? 1 : 0;
						self::increment_monthly( $plugin['monthly'], $month_key, $provider, 1, 'succeeded' === $result ? $characters : 0, $succeeded_inc, $failed_inc, $cancelled_inc );
						self::prune_monthly( $plugin['monthly'], $timestamp );
					}

					// Record error code in both usage bucket and errors registry if present.
					if ( '' !== $error_code && 'queue_cancelled' !== $error_code ) {
						if ( ! isset( $bucket['error_codes'] ) || ! is_array( $bucket['error_codes'] ) ) {
							$bucket['error_codes'] = array();
						}
						if ( ! isset( $bucket['error_codes'][ $error_code ] ) ) {
							$bucket['error_codes'][ $error_code ] = 0;
						}
						++$bucket['error_codes'][ $error_code ];

						self::apply_error_entry(
							$plugin['errors'],
							$error_code,
							'' !== $location ? $location : 'unknown',
							$provider,
							$message,
							$version,
							$timestamp
						);
					}

					self::save_stats( $stats );

					return true;
				}
			);
		}

		/**
		 * Record a standalone error or quality warning without incrementing request count.
		 *
		 * Optionally attaches the error_code to the matching nested usage bucket if context is supplied.
		 *
		 * @param string $prefix Plugin stats prefix.
		 * @param array  $error  Error payload:
		 *   - error_code (string)
		 *   - error_location (string)
		 *   - provider (string)
		 *   - error_message (string)
		 *   - plugin_version (string)
		 *   - mode (string) optional
		 *   - editor (string) optional
		 *   - object_type (string) optional
		 *   - source_language (string) optional
		 *   - target_language (string) optional
		 *   - timestamp (int) Optional Unix timestamp.
		 * @return bool True on success.
		 */
		public static function record_error( $prefix, array $error ) {
			$prefix     = sanitize_key( (string) $prefix );
			$error_code = isset( $error['error_code'] ) ? sanitize_key( (string) $error['error_code'] ) : '';

			if ( '' === $prefix || '' === $error_code || 'queue_cancelled' === $error_code ) {
				return false;
			}

			$message    = isset( $error['error_message'] ) ? self::sanitize_error_message( (string) $error['error_message'] ) : '';
			$error_code = self::classify_error_code( $error_code, $message, 'provider' );
			$provider   = self::normalize_provider( isset( $error['provider'] ) ? (string) $error['provider'] : '' );
			$location   = isset( $error['error_location'] ) ? self::sanitize_error_location( (string) $error['error_location'] ) : 'unknown';
			$version    = isset( $error['plugin_version'] ) ? sanitize_text_field( (string) $error['plugin_version'] ) : '';
			$timestamp  = isset( $error['timestamp'] ) && is_numeric( $error['timestamp'] ) ? (int) $error['timestamp'] : time();

			if ( 'queue_cancelled' === $error_code ) {
				return false;
			}

			$attach_usage = ! empty( $error['mode'] );
			$mode         = self::normalize_mode( isset( $error['mode'] ) ? (string) $error['mode'] : 'unknown' );
			$editor       = self::normalize_editor( isset( $error['editor'] ) ? (string) $error['editor'] : 'unknown' );
			$object_type  = self::normalize_object_type(
				isset( $error['object_type'] ) ? (string) $error['object_type'] : '',
				isset( $error['object_id'] ) ? absint( $error['object_id'] ) : 0,
				isset( $error['taxonomy'] ) ? sanitize_key( (string) $error['taxonomy'] ) : ''
			);
			$source_lang  = self::normalize_language( isset( $error['source_language'] ) ? (string) $error['source_language'] : '' );
			$target_lang  = self::normalize_language( isset( $error['target_language'] ) ? (string) $error['target_language'] : '' );
			$model        = self::sanitize_model( isset( $error['model'] ) ? (string) $error['model'] : '' );

			return (bool) self::with_lock(
				static function () use (
					$prefix,
					$error_code,
					$location,
					$provider,
					$message,
					$version,
					$timestamp,
					$attach_usage,
					$mode,
					$editor,
					$object_type,
					$source_lang,
					$target_lang,
					$model
				) {
					$stats = self::read_fresh_stats();

					if ( ! isset( $stats['plugins'][ $prefix ] ) || ! is_array( $stats['plugins'][ $prefix ] ) ) {
						$stats['plugins'][ $prefix ] = self::empty_plugin_bucket();
					}

					$plugin = &$stats['plugins'][ $prefix ];

					self::apply_error_entry( $plugin['errors'], $error_code, $location, $provider, $message, $version, $timestamp );

					if ( $attach_usage ) {
						$capped_model = self::cap_provider_model( $plugin['usage'], $provider, $model );
						$bucket       = &self::ensure_usage_bucket( $plugin['usage'], $provider, $capped_model, $mode, $editor, $object_type, $source_lang, $target_lang );
						if ( ! isset( $bucket['error_codes'] ) || ! is_array( $bucket['error_codes'] ) ) {
							$bucket['error_codes'] = array();
						}
						if ( ! isset( $bucket['error_codes'][ $error_code ] ) ) {
							$bucket['error_codes'][ $error_code ] = 0;
						}
						++$bucket['error_codes'][ $error_code ];
					}

					self::save_stats( $stats );

					return true;
				}
			);
		}

		/**
		 * Get the summary block for a plugin prefix.
		 *
		 * @param string $prefix Plugin stats prefix.
		 * @return array
		 */
		public static function get_summary( $prefix ) {
			$plugin = self::get_plugin_stats( $prefix );

			return $plugin['summary'];
		}

		/**
		 * Get the full stats bucket for a plugin prefix.
		 *
		 * @param string $prefix Plugin stats prefix.
		 * @return array
		 */
		public static function get_plugin_stats( $prefix ) {
			$prefix = sanitize_key( (string) $prefix );
			$stats  = get_option( self::OPTION_NAME, array() );

			if ( is_array( $stats ) && isset( $stats['plugins'][ $prefix ] ) && is_array( $stats['plugins'][ $prefix ] ) ) {
				return array_replace_recursive( self::empty_plugin_bucket(), $stats['plugins'][ $prefix ] );
			}

			return self::empty_plugin_bucket();
		}

		/**
		 * Get the stats of a plugin prefix in the form sent with the opt-in usage report.
		 *
		 * Migrated legacy-flow usage rows stay in the database and are not included. When the data is
		 * larger than the limit, the errors are left out first, then the usage rows, then the months.
		 *
		 * @param string $prefix    Plugin stats prefix.
		 * @param int    $max_bytes Size limit of the JSON encoded stats.
		 * @return array Stats, or an empty array when nothing is stored.
		 */
		public static function get_shareable_stats( $prefix, $max_bytes = 40000 ) {
			$prefix = sanitize_key( (string) $prefix );
			$stats  = get_option( self::OPTION_NAME, array() );

			if ( ! is_array( $stats ) || ! isset( $stats['plugins'][ $prefix ] ) || ! is_array( $stats['plugins'][ $prefix ] ) ) {
				return array();
			}

			$plugin = $stats['plugins'][ $prefix ];

			if ( isset( $plugin['usage'] ) && is_array( $plugin['usage'] ) ) {
				foreach ( array_keys( $plugin['usage'] ) as $key ) {
					$dims = self::parse_usage_key( $key );
					if ( null !== $dims && 'legacy-flow' === $dims['mode'] ) {
						unset( $plugin['usage'][ $key ] );
					}
				}
				if ( empty( $plugin['usage'] ) ) {
					unset( $plugin['usage'] );
				}
			}

			foreach ( array( 'errors', 'usage', 'monthly' ) as $part ) {
				if ( strlen( (string) wp_json_encode( $plugin ) ) <= $max_bytes ) {
					break;
				}
				unset( $plugin[ $part ] );
			}

			return $plugin;
		}

		/**
		 * Get the providers a plugin has translated with, as normalized slugs.
		 *
		 * @param string $prefix Plugin stats prefix.
		 * @return string[]
		 */
		public static function get_used_providers( $prefix ) {
			$plugin    = self::get_plugin_stats( $prefix );
			$providers = array();

			foreach ( array_keys( $plugin['usage'] ) as $key ) {
				$dims = self::parse_usage_key( $key );
				if ( null !== $dims && 'unknown' !== $dims['provider'] ) {
					$providers[ $dims['provider'] ] = true;
				}
			}

			return array_keys( $providers );
		}

		/**
		 * Mark a post or term as translated.
		 *
		 * @param string $prefix    Plugin stats prefix with a registered meta key.
		 * @param string $kind      'post' or 'term'.
		 * @param int    $object_id Post or term ID.
		 * @return bool|null True when marked now, false when it was marked before, null when it no longer exists.
		 */
		private static function mark_object( $prefix, $kind, $object_id ) {
			$meta_key  = self::$object_meta[ $prefix ];
			$object_id = (int) $object_id;

			if ( 'term' === $kind ) {
				if ( ! get_term( $object_id ) instanceof WP_Term ) {
					return null;
				}
				if ( '' !== (string) get_term_meta( $object_id, $meta_key, true ) ) {
					return false;
				}
				update_term_meta( $object_id, $meta_key, '1' );

				return true;
			}

			if ( ! is_string( get_post_type( $object_id ) ) ) {
				return null;
			}
			if ( '' !== (string) get_post_meta( $object_id, $meta_key, true ) ) {
				return false;
			}
			update_post_meta( $object_id, $meta_key, '1' );

			return true;
		}

		/**
		 * Build the key under which a plugin or theme name is remembered as translated.
		 *
		 * @param string $name Plugin or theme name.
		 * @return string Key, or an empty string for an empty name.
		 */
		private static function object_name_key( $name ) {
			$name = strtolower( trim( (string) $name ) );

			return '' !== $name ? 'pt:' . substr( md5( $name ), 0, 12 ) : '';
		}

		/**
		 * Classify a WP_Error code or raw failure message into a canonical error code.
		 *
		 * @param string $raw_code Raw WP_Error code or explicit canonical code.
		 * @param string $message  Error message text.
		 * @param string $family   Fallback family ('provider', 'browser', 'parser', 'quality', 'writer', 'env', 'queue', 'mcp').
		 * @return string Canonical error code.
		 */
		public static function classify_error_code( $raw_code = '', $message = '', $family = 'provider' ) {
			$raw_code = sanitize_key( (string) $raw_code );
			$msg      = strtolower( (string) $message );
			$family   = sanitize_key( (string) $family );

			// Strict whitelist check against canonical error codes.
			if ( '' !== $raw_code && in_array( $raw_code, self::CANONICAL_ERROR_CODES, true ) ) {
				return $raw_code;
			}

			// Exact WP_Error code mapping.
			$map = array(
				'atfpp_ai_client_missing'      => 'provider_not_configured',
				'atfpp_ai_not_configured'      => 'provider_not_configured',
				'atfpp_ai_invalid_key'         => 'provider_invalid_key',
				'atfpp_ai_quota'               => 'provider_quota',
				'atfpp_ai_rate_limited'        => 'provider_rate_limited',
				'atfpp_ai_timeout'             => 'provider_timeout',
				'atfpp_ai_unavailable'         => 'provider_unavailable',
				'atfpp_ai_invalid_model'       => 'provider_invalid_model',
				'atfpp_ai_empty_response'      => 'provider_empty_response',
				'atfpp_ai_failed'              => 'provider_failed',
				'atfpp_lang_unsupported'       => 'browser' === $family ? 'browser_lang_unsupported' : 'provider_lang_unsupported',
				'atfpp_browser_busy'           => 'browser_busy',
				'atfpp_browser_prepare_failed' => 'browser_prepare_failed',
				'atfpp_browser_finish_failed'  => 'browser_finish_failed',
				'atfpp_builder_not_supported'  => 'parser_builder_unsupported',
				'atfpp_edit_source_changed'    => 'parser_source_changed',
				'atfpp_structure_changed'      => 'parser_structure_changed',
				'atfpp_ref_collision'          => 'parser_ref_collision',
				'atfpp_edit_cell_invalid'      => 'quality_placeholder_mismatch',
				'atfpp_nothing_translated'     => 'writer_nothing_translated',
				'atfpp_target_exists'          => 'writer_target_exists',
				'atfpp_target_missing'         => 'writer_target_missing',
				'atfpp_write_failed'           => 'writer_write_failed',
				'atfpp_writer_forbidden'       => 'writer_forbidden',
				'atfpp_forbidden'              => 'writer_forbidden',
				'rest_forbidden'               => 'writer_forbidden',
				'atfpp_polylang_missing'       => 'env_polylang_missing',
				'atfpp_post_missing'           => 'env_source_missing',
				'atfpp_source_missing'         => 'env_source_missing',
				'atfpp_term_missing'           => 'env_source_missing',
				'atfpp_not_a_translation'      => 'env_source_missing',
				'atfpp_writer_language'        => 'env_language_invalid',
				'atfpp_language_invalid'       => 'env_language_invalid',
				'atfpp_term_no_language'       => 'env_language_invalid',
				'atfpp_mode_not_supported'     => 'env_kind_unsupported',
				'atfpp_pair_busy'              => 'queue_pair_busy',
				'atfpp_job_cancelled'          => 'queue_cancelled',
			);

			if ( '' !== $raw_code && isset( $map[ $raw_code ] ) ) {
				return $map[ $raw_code ];
			}

			// Message-based classification for free-text errors (browser/widget/provider/warnings).
			if ( '' !== $msg ) {
				if ( false !== strpos( $msg, 'does not support the language' ) || false !== strpos( $msg, 'can not translate from' ) || false !== strpos( $msg, 'cannot translate from' ) || ( false !== strpos( $msg, 'language pair' ) && false !== strpos( $msg, 'not support' ) ) ) {
					return 'browser' === $family ? 'browser_lang_unsupported' : 'provider_lang_unsupported';
				}
				if ( false !== strpos( $msg, 'api key' ) && ( false !== strpos( $msg, 'not configured' ) || false !== strpos( $msg, 'missing' ) ) ) {
					return 'provider_not_configured';
				}
				if ( false !== strpos( $msg, 'api key' ) && ( false !== strpos( $msg, 'invalid' ) || false !== strpos( $msg, 'rejected' ) ) ) {
					return 'provider_invalid_key';
				}
				if ( false !== strpos( $msg, 'quota' ) || false !== strpos( $msg, 'billing' ) ) {
					return 'provider_quota';
				}
				if ( false !== strpos( $msg, 'rate limit' ) || false !== strpos( $msg, 'too many requests' ) ) {
					return 'provider_rate_limited';
				}
				if ( false !== strpos( $msg, 'timed out' ) || false !== strpos( $msg, 'timeout' ) || false !== strpos( $msg, 'did not respond in time' ) ) {
					return 'provider_timeout';
				}
				if ( false !== strpos( $msg, 'translator api' ) || false !== strpos( $msg, 'no translator' ) || ( false !== strpos( $msg, 'browser ai' ) && false !== strpos( $msg, 'unavailable' ) ) ) {
					return 'browser_api_unavailable';
				}
				if ( false !== strpos( $msg, 'already translated' ) ) {
					return 'writer_target_exists';
				}
				if ( false !== strpos( $msg, 'deleted or moved to the trash' ) ) {
					return 'env_source_trashed';
				}
				if ( false !== strpos( $msg, 'translation of this post is in the trash' ) ) {
					return 'env_target_trashed';
				}
				if ( false !== strpos( $msg, 'bold or italic' ) || ( false !== strpos( $msg, 'formatting' ) && false !== strpos( $msg, 'lost' ) ) ) {
					return 'quality_format_lost';
				}
				if ( false !== strpos( $msg, 'placeholder' ) || false !== strpos( $msg, 'tags or placeholders' ) ) {
					return 'quality_placeholder_mismatch';
				}
				if ( 'quality' === $family && ( false !== strpos( $msg, 'missing' ) || false !== strpos( $msg, 'not translated' ) || false !== strpos( $msg, 'part ' ) ) ) {
					return 'quality_segment_missing';
				}
				if ( false !== strpos( $msg, 'kept changing' ) ) {
					return 'parser_source_changed';
				}
				if ( false !== strpos( $msg, 'saved lines' ) && false !== strpos( $msg, 'lost' ) ) {
					return 'parser_structure_changed';
				}
				if ( false !== strpos( $msg, 'user who started' ) ) {
					return 'env_user_missing';
				}
				if ( false !== strpos( $msg, 'can not run in the background' ) ) {
					return 'env_kind_unsupported';
				}
			}

			$allowed_families = array( 'provider', 'browser', 'parser', 'quality', 'writer', 'env', 'queue', 'mcp' );
			if ( ! in_array( $family, $allowed_families, true ) ) {
				$family = 'provider';
			}

			return $family . '_failed';
		}

		/**
		 * Normalize a provider slug across all 10 plugins.
		 *
		 * Chrome and Edge stay strictly separate.
		 *
		 * @param string $provider Raw provider string.
		 * @return string
		 */
		public static function normalize_provider( $provider ) {
			$raw = strtolower( trim( (string) $provider ) );

			if ( '' === $raw ) {
				return 'unknown';
			}

			$aliases = array(
				'localaitranslator'     => 'chrome-built-in-ai',
				'local_ai_translator'   => 'chrome-built-in-ai',
				'chrome'                => 'chrome-built-in-ai',
				'chrome_local_ai'       => 'chrome-built-in-ai',
				'chrome_ai'             => 'chrome-built-in-ai',
				'chrome-ai'             => 'chrome-built-in-ai',
				'chrome-ai-translator'  => 'chrome-built-in-ai',
				'chrome_built_in_ai'    => 'chrome-built-in-ai',
				'chrome-built-in-ai'    => 'chrome-built-in-ai',
				'edgeaitranslator'      => 'edge-built-in-ai',
				'edgelocalaitranslator' => 'edge-built-in-ai',
				'edge'                  => 'edge-built-in-ai',
				'edge_local_ai'         => 'edge-built-in-ai',
				'edge_ai'               => 'edge-built-in-ai',
				'edge-ai'               => 'edge-built-in-ai',
				'edge_built_in_ai'      => 'edge-built-in-ai',
				'edge-built-in-ai'      => 'edge-built-in-ai',
				'google'                => 'google-translate',
				'google_translate'      => 'google-translate',
				'google-translate'      => 'google-translate',
				'yandex'                => 'yandex-translate',
				'yandex_translate'      => 'yandex-translate',
				'yandex-translate'      => 'yandex-translate',
				'deepl'                 => 'deepl',
				'deepl_translate'       => 'deepl',
				'deepl-translate'       => 'deepl',
				'openai'                => 'openai',
				'gemini'                => 'gemini',
				'google_gemini'         => 'gemini',
				'geminiai'              => 'gemini',
				'chatgpt'               => 'chatgpt',
				'chatgptai'             => 'chatgpt',
				'ollamaai'              => 'ollama',
				'claude'                => 'anthropic',
				'anthropic'             => 'anthropic',
				'openrouter'            => 'openrouter',
				'mcp'                   => 'mcp',
				'ai-assistant'          => 'mcp',
			);

			if ( isset( $aliases[ $raw ] ) ) {
				return $aliases[ $raw ];
			}

			$clean = trim( (string) preg_replace( '/[^a-z0-9_-]+/', '-', $raw ), '-_' );

			return '' !== $clean ? $clean : 'unknown';
		}

		/**
		 * Normalize a language code so pt-br and pt_BR map to the same key.
		 *
		 * @param string $lang Raw language code.
		 * @return string
		 */
		public static function normalize_language( $lang ) {
			$raw = strtolower( str_replace( '_', '-', trim( (string) $lang ) ) );
			$raw = (string) preg_replace( '/[^a-z0-9-]+/', '', $raw );
			$raw = trim( (string) preg_replace( '/-+/', '-', $raw ), '-' );

			return '' !== $raw ? $raw : 'unknown';
		}

		/**
		 * Normalize an editor / page builder slug.
		 *
		 * @param string $editor Raw editor slug.
		 * @return string
		 */
		public static function normalize_editor( $editor ) {
			$raw = strtolower( trim( (string) $editor ) );

			if ( '' === $raw ) {
				return 'unknown';
			}

			$aliases = array(
				'block'          => 'gutenberg',
				'block-editor'   => 'gutenberg',
				'gutenberg'      => 'gutenberg',
				'classic'        => 'classic',
				'classic-editor' => 'classic',
				'elementor'      => 'elementor',
				'divi'           => 'divi',
				'divi4'          => 'divi',
				'divi5'          => 'divi',
				'taxonomy'       => 'taxonomy',
				'term'           => 'taxonomy',
				'loco'           => 'loco',
			);

			if ( isset( $aliases[ $raw ] ) ) {
				return $aliases[ $raw ];
			}

			$clean = sanitize_key( $raw );

			return '' !== $clean ? $clean : 'unknown';
		}

		/**
		 * Normalize a translation mode.
		 *
		 * @param string $mode Raw mode string.
		 * @return string
		 */
		public static function normalize_mode( $mode ) {
			$raw     = strtolower( trim( (string) $mode ) );
			$aliases = array(
				'background' => 'bulk',
				'popup'      => 'single-page',
			);
			if ( isset( $aliases[ $raw ] ) ) {
				$raw = $aliases[ $raw ];
			}

			$allowed = array( 'single-page', 'bulk', 'mcp', 'auto', 'editor', 'legacy-flow', 'unknown' );

			return in_array( $raw, $allowed, true ) ? $raw : 'unknown';
		}

		/**
		 * Normalize a re-translation mode to 'full', 'edited', or '' (normal new translation).
		 *
		 * @param string $mode Raw re-translation mode (retr_full, retr_edited, full, edited, new, etc.).
		 * @return string
		 */
		public static function normalize_retranslation_mode( $mode ) {
			$raw = strtolower( trim( (string) $mode ) );

			if ( 'full' === $raw || 'retr_full' === $raw ) {
				return 'full';
			}
			if ( 'edited' === $raw || 'retr_edited' === $raw ) {
				return 'edited';
			}

			return '';
		}

		/**
		 * Normalize an object type (real post type slug, term:<taxonomy>, or unknown).
		 *
		 * @param string $object_type Explicit object type.
		 * @param int    $post_id     Optional post ID to resolve post type from.
		 * @param string $taxonomy    Optional taxonomy slug for term translations.
		 * @return string
		 */
		public static function normalize_object_type( $object_type = '', $post_id = 0, $taxonomy = '' ) {
			$taxonomy = sanitize_key( (string) $taxonomy );
			if ( '' !== $taxonomy ) {
				return 'term:' . $taxonomy;
			}

			$raw = strtolower( trim( (string) $object_type ) );
			if ( 0 === strpos( $raw, 'term:' ) ) {
				$tax = sanitize_key( substr( $raw, 5 ) );
				return '' !== $tax ? 'term:' . $tax : 'taxonomy';
			}

			if ( 0 === strpos( $raw, 'string:' ) ) {
				$group = sanitize_key( substr( $raw, 7 ) );
				return '' !== $group ? 'string:' . $group : 'string';
			}

			if ( '' !== $raw && 'unknown' !== $raw ) {
				$clean = sanitize_key( $raw );
				return '' !== $clean ? $clean : 'unknown';
			}

			if ( $post_id > 0 ) {
				return self::resolve_post_object_type( $post_id );
			}

			return 'unknown';
		}

		/**
		 * Sanitize duration in seconds, filtering out negative values and absurd durations (> 1 day).
		 *
		 * @param mixed $seconds Raw duration.
		 * @return int
		 */
		/**
		 * Sanitize and redact secret/API-key-like strings from an error message, capping length at 300 chars.
		 *
		 * @param string $message Raw error message.
		 * @return string
		 */
		public static function sanitize_error_message( $message ) {
			$clean = trim( sanitize_text_field( (string) $message ) );

			if ( '' === $clean ) {
				return '';
			}

			$patterns = array(
				'/\b(sk-(?:proj-|ant-)?[A-Za-z0-9_-]{16,})\b/',
				'/\b(AIza[0-9A-Za-z_-]{20,})\b/',
				'/\b(Bearer\s+)[A-Za-z0-9._-]{16,}/i',
				'/\b([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}:fx)\b/i',
				'/\b((?:api[_-]?key|access[_-]?token|auth[_-]?token|secret)\s*[:=]\s*)[^\s&\x27"]+/i',
			);

			$clean = (string) preg_replace(
				$patterns,
				array( '[REDACTED]', '[REDACTED]', '$1[REDACTED]', '[REDACTED]', '$1[REDACTED]' ),
				$clean
			);

			return trim( mb_substr( $clean, 0, 300, 'UTF-8' ) );
		}

		/**
		 * Sanitize an error location string (Class::method) so dynamic text or IDs cannot explode error keys.
		 *
		 * @param string $location Raw location.
		 * @return string
		 */
		private static function sanitize_error_location( $location ) {
			$clean = (string) preg_replace( '/[^A-Za-z0-9_:\\-]/', '', trim( (string) $location ) );
			$clean = substr( $clean, 0, 80 );

			return '' !== $clean ? $clean : 'unknown';
		}

		/**
		 * Sanitize duration in seconds, filtering out negative values and absurd durations (> 1 day).
		 *
		 * @param mixed $seconds Raw duration.
		 * @return int
		 */
		/**
		 * Sanitize an AI model identifier (lowercase, safe charset, max 64 chars). Returns '' when unknown.
		 *
		 * @param string $model Raw model identifier.
		 * @return string
		 */
		public static function sanitize_model( $model ) {
			$clean = strtolower( trim( (string) $model ) );
			$clean = (string) preg_replace( '/[^a-z0-9._:\/-]+/', '', $clean );
			$clean = trim( $clean, '._:/-' );

			if ( strlen( $clean ) > 64 ) {
				$clean = substr( $clean, 0, 64 );
			}

			if ( '' === $clean || 'unknown' === $clean ) {
				return '';
			}

			return $clean;
		}

		/**
		 * Sanitize duration in seconds, filtering out negative values and absurd durations (> 1 day).
		 *
		 * @param mixed $seconds Raw duration.
		 * @return int
		 */
		public static function sanitize_duration( $seconds ) {
			if ( ! is_numeric( $seconds ) ) {
				return 0;
			}

			$val = (int) round( (float) $seconds );

			if ( $val < 0 || $val > DAY_IN_SECONDS ) {
				return 0;
			}

			return $val;
		}

		/**
		 * Resolve a post ID to its post_type slug, or 'post_type' if deleted.
		 *
		 * @param int $post_id Post ID.
		 * @return string
		 */
		private static function resolve_post_object_type( $post_id ) {
			$type = get_post_type( (int) $post_id );

			return is_string( $type ) && '' !== $type ? sanitize_key( $type ) : 'post_type';
		}

		/**
		 * Resolve the object_type for a migrated legacy row without guessing.
		 *
		 * Checks live get_post_type() first, then for deleted AutoPoly target posts looks up
		 * the live source_id in wp_atfpp_jobs / wp_atfpp_ledger, then a real explicit post_type
		 * from the row. Falls back to 'unknown' when the type cannot be resolved.
		 *
		 * @param int    $post_id Target post ID.
		 * @param string $prefix  Stats prefix.
		 * @param array  $row     Raw legacy row.
		 * @return string
		 */
		private static function resolve_legacy_object_type( $post_id, $prefix, array $row ) {
			$live = get_post_type( (int) $post_id );
			if ( is_string( $live ) && '' !== $live ) {
				return sanitize_key( $live );
			}

			if ( 'atfp' === $prefix && $post_id > 0 ) {
				$from_tables = self::lookup_atfp_deleted_object_type( (int) $post_id );
				if ( '' !== $from_tables ) {
					return $from_tables;
				}
			}

			if ( ! empty( $row['post_type'] ) && is_string( $row['post_type'] ) ) {
				$explicit = sanitize_key( $row['post_type'] );
				if ( '' !== $explicit && ! in_array( $explicit, array( 'post_type', 'term', 'string', 'taxonomy' ), true ) ) {
					return $explicit;
				}
			}

			return 'unknown';
		}

		/**
		 * Recover real post_type or term:<taxonomy> for a deleted AutoPoly target_id
		 * from wp_atfpp_jobs or wp_atfpp_ledger when its source_id still exists.
		 *
		 * @param int $target_id Deleted target post/term ID.
		 * @return string Resolved object_type or empty string when unknowable.
		 */
		private static function lookup_atfp_deleted_object_type( $target_id ) {
			static $cache        = array();
			static $tables_ready = null;

			if ( isset( $cache[ $target_id ] ) ) {
				return $cache[ $target_id ];
			}

			global $wpdb;

			if ( null === $tables_ready ) {
				$jobs_table   = $wpdb->prefix . 'atfpp_jobs';
				$ledger_table = $wpdb->prefix . 'atfpp_ledger';
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time migration table check.
				$has_jobs = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $jobs_table ) ) === $jobs_table );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time migration table check.
				$has_ledger   = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $ledger_table ) ) === $ledger_table );
				$tables_ready = array(
					'jobs'   => $has_jobs ? $jobs_table : '',
					'ledger' => $has_ledger ? $ledger_table : '',
				);
			}

			$resolved = '';

			foreach ( array( 'jobs', 'ledger' ) as $key ) {
				$table = $tables_ready[ $key ];
				if ( '' === $table ) {
					continue;
				}

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name verified via SHOW TABLES LIKE.
				$row = $wpdb->get_row( $wpdb->prepare( "SELECT kind, source_id FROM {$table} WHERE target_id = %d LIMIT 1", $target_id ), ARRAY_A );
				if ( ! is_array( $row ) || empty( $row['source_id'] ) ) {
					continue;
				}

				$source_id = (int) $row['source_id'];
				if ( 'term' === (string) $row['kind'] ) {
					$term     = get_term( $source_id );
					$resolved = ( $term instanceof WP_Term && '' !== $term->taxonomy ) ? 'term:' . sanitize_key( $term->taxonomy ) : 'taxonomy';
					break;
				}

				$src_type = get_post_type( $source_id );
				if ( is_string( $src_type ) && '' !== $src_type ) {
					$resolved = sanitize_key( $src_type );
					break;
				}
			}

			$cache[ $target_id ] = $resolved;

			return $resolved;
		}

		/**
		 * Parse a legacy date_time string into a Unix timestamp.
		 *
		 * @param string $date_str Date string (Y-m-d H:i:s or ISO).
		 * @param string $tz_mode  'utc' or 'site'.
		 * @return int|null
		 */
		private static function parse_legacy_date( $date_str, $tz_mode = 'utc' ) {
			$date_str = trim( (string) $date_str );
			if ( '' === $date_str ) {
				return null;
			}

			try {
				$tz = ( 'site' === $tz_mode && function_exists( 'wp_timezone' ) ) ? wp_timezone() : new DateTimeZone( 'UTC' );
				$dt = new DateTimeImmutable( $date_str, $tz );
				return $dt->getTimestamp();
			} catch ( Exception $e ) {
				return null;
			}
		}

		/**
		 * Empty root schema structure.
		 *
		 * @return array
		 */
		private static function empty_root() {
			return array(
				'plugins' => array(),
			);
		}

		/**
		 * Empty per-plugin stats bucket.
		 *
		 * @return array
		 */
		private static function empty_plugin_bucket() {
			return array(
				'summary' => array(
					'unique_objects'   => 0,
					'translations'     => 0,
					'new_translations' => 0,
					'retranslations'   => array(
						'total'  => 0,
						'full'   => 0,
						'edited' => 0,
					),
					'characters'       => 0,
					'words'            => 0,
					'strings'          => 0,
					'duration_seconds' => 0,
					'first_activity'   => '',
					'last_activity'    => '',
				),
				'usage'   => array(),
				'monthly' => array(),
				'errors'  => array(),
			);
		}

		/**
		 * Parse a usage row key into its dimension fields.
		 *
		 * Fixed order, always 7 segments: provider|model|mode|editor|object_type|source|target.
		 * The model segment is empty when the provider has no model. New segments may only be appended at the end.
		 *
		 * @param string $key Usage row key.
		 * @return array|null Dimension fields, or null when the key does not have 7 segments.
		 */
		private static function parse_usage_key( $key ) {
			$parts = explode( '|', (string) $key );
			if ( count( $parts ) < 7 ) {
				return null;
			}

			return array(
				'provider'    => $parts[0],
				'model'       => $parts[1],
				'mode'        => $parts[2],
				'editor'      => $parts[3],
				'object_type' => $parts[4],
				'source'      => $parts[5],
				'target'      => $parts[6],
			);
		}

		/**
		 * Enforce the per-provider distinct model cap (MAX_MODELS), folding overflow into 'other'.
		 *
		 * @param array  $usage    Flat usage map.
		 * @param string $provider Normalized provider slug.
		 * @param string $model    Sanitized model slug (or empty).
		 * @return string
		 */
		private static function cap_provider_model( array $usage, $provider, $model ) {
			if ( '' === $model ) {
				return '';
			}

			$seen = array();
			foreach ( array_keys( $usage ) as $key ) {
				$dims = self::parse_usage_key( $key );
				if ( null === $dims || $dims['provider'] !== $provider || '' === $dims['model'] ) {
					continue;
				}
				if ( $dims['model'] === $model ) {
					return $model;
				}
				$seen[ $dims['model'] ] = true;
			}

			return count( $seen ) >= self::MAX_MODELS ? 'other' : $model;
		}

		/**
		 * Ensure a 1-level keyed usage row exists and return it by reference.
		 *
		 * Key format: provider|model|mode|editor|object_type|source|target (with '|' stripped from every segment).
		 * Dimension values live only in the key; the row stores counters only.
		 *
		 * @param array  $usage       Usage map (by reference).
		 * @param string $provider    Normalized provider.
		 * @param string $model       Sanitized model (or empty when not applicable).
		 * @param string $mode        Normalized mode.
		 * @param string $editor      Normalized editor.
		 * @param string $object_type Normalized object type.
		 * @param string $source_lang Normalized source language.
		 * @param string $target_lang Normalized target language.
		 * @return array
		 */
		private static function &ensure_usage_bucket( array &$usage, $provider, $model, $mode, $editor, $object_type, $source_lang, $target_lang ) {
			$provider    = str_replace( '|', '', (string) $provider );
			$model       = str_replace( '|', '', (string) $model );
			$mode        = str_replace( '|', '', (string) $mode );
			$editor      = str_replace( '|', '', (string) $editor );
			$object_type = str_replace( '|', '', (string) $object_type );
			$source_lang = str_replace( '|', '', (string) $source_lang );
			$target_lang = str_replace( '|', '', (string) $target_lang );

			// Keep every non-model segment non-empty so the key always has 7 positional parts.
			$provider    = '' !== $provider ? $provider : 'unknown';
			$mode        = '' !== $mode ? $mode : 'unknown';
			$editor      = '' !== $editor ? $editor : 'unknown';
			$object_type = '' !== $object_type ? $object_type : 'unknown';
			$source_lang = '' !== $source_lang ? $source_lang : 'unknown';
			$target_lang = '' !== $target_lang ? $target_lang : 'unknown';

			$key = $provider . '|' . $model . '|' . $mode . '|' . $editor . '|' . $object_type . '|' . $source_lang . '|' . $target_lang;

			if ( ! isset( $usage[ $key ] ) || ! is_array( $usage[ $key ] ) ) {
				$usage[ $key ] = array(
					'requests'         => 0,
					'succeeded'        => 0,
					'characters'       => 0,
					'words'            => 0,
					'strings'          => 0,
					'duration_seconds' => 0,
					'by_type'          => array(),
				);
			}

			return $usage[ $key ];
		}

		/**
		 * Increment a monthly provider bucket.
		 *
		 * @param array  $monthly    Monthly map (by reference).
		 * @param string $month_key  YYYY-MM in site timezone.
		 * @param string $provider   Normalized provider.
		 * @param int    $requests   Request increment.
		 * @param int    $characters Character increment.
		 * @return void
		 */
		/**
		 * Remove zero counters and empty strings from stored stats before save.
		 *
		 * Applied to usage rows, summary counters, monthly leaves, and error entries.
		 * Dates, keys, and other non-numeric fields are kept. Missing counters are read as 0.
		 *
		 * @param array $stats Stats root (by reference).
		 * @return void
		 */
		private static function compact_stats( array &$stats ) {
			if ( ! isset( $stats['plugins'] ) || ! is_array( $stats['plugins'] ) ) {
				return;
			}

			foreach ( $stats['plugins'] as &$plugin ) {
				if ( ! is_array( $plugin ) ) {
					continue;
				}

				if ( isset( $plugin['usage'] ) && is_array( $plugin['usage'] ) ) {
					foreach ( $plugin['usage'] as &$leaf ) {
						if ( is_array( $leaf ) ) {
							self::compact_usage_leaf( $leaf );
						}
					}
					unset( $leaf );
				}

				if ( isset( $plugin['summary'] ) && is_array( $plugin['summary'] ) ) {
					self::compact_zero_counters( $plugin['summary'], array( 'first_activity', 'last_activity' ) );
					if ( isset( $plugin['summary']['retranslations'] ) && is_array( $plugin['summary']['retranslations'] ) ) {
						self::compact_zero_counters( $plugin['summary']['retranslations'] );
						if ( empty( $plugin['summary']['retranslations'] ) ) {
							unset( $plugin['summary']['retranslations'] );
						}
					}
				}

				if ( isset( $plugin['monthly'] ) && is_array( $plugin['monthly'] ) ) {
					foreach ( $plugin['monthly'] as &$providers ) {
						if ( ! is_array( $providers ) ) {
							continue;
						}
						foreach ( $providers as &$entry ) {
							if ( is_array( $entry ) ) {
								self::compact_zero_counters( $entry );
							}
						}
						unset( $entry );
					}
					unset( $providers );
				}

				if ( isset( $plugin['errors'] ) && is_array( $plugin['errors'] ) ) {
					foreach ( array_keys( $plugin['errors'] ) as $error_key ) {
						if ( 0 === strpos( (string) $error_key, 'queue_cancelled|' ) ) {
							unset( $plugin['errors'][ $error_key ] );
						}
					}
					foreach ( $plugin['errors'] as &$entry ) {
						if ( ! is_array( $entry ) ) {
							continue;
						}
						if ( isset( $entry['last_message'] ) && '' === (string) $entry['last_message'] ) {
							unset( $entry['last_message'] );
						}
						if ( isset( $entry['occurrences'] ) && (int) $entry['occurrences'] <= 0 ) {
							unset( $entry['occurrences'] );
						}
						if ( isset( $entry['by_version'] ) && is_array( $entry['by_version'] ) ) {
							self::compact_zero_counters( $entry['by_version'] );
						}
					}
					unset( $entry );
				}
				if ( isset( $plugin['errors'] ) && is_array( $plugin['errors'] ) && empty( $plugin['errors'] ) ) {
					unset( $plugin['errors'] );
				}

				if ( isset( $plugin['usage'] ) && is_array( $plugin['usage'] ) && empty( $plugin['usage'] ) ) {
					unset( $plugin['usage'] );
				}

				if ( isset( $plugin['monthly'] ) && is_array( $plugin['monthly'] ) && empty( $plugin['monthly'] ) ) {
					unset( $plugin['monthly'] );
				}
			}
			unset( $plugin );
		}

		/**
		 * Drop numeric counters that are zero or negative.
		 *
		 * @param array    $row  Counter map (by reference).
		 * @param string[] $keep Keys that must stay even when empty.
		 * @return void
		 */
		private static function compact_zero_counters( array &$row, array $keep = array() ) {
			foreach ( $row as $key => $value ) {
				if ( in_array( (string) $key, $keep, true ) || is_array( $value ) ) {
					continue;
				}
				if ( is_numeric( $value ) && (int) $value <= 0 ) {
					unset( $row[ $key ] );
				}
			}
		}

		/**
		 * Remove zero counters, zero by_type entries, empty error_codes, and queue_cancelled from a usage leaf.
		 *
		 * @param array $leaf Usage leaf (by reference).
		 * @return void
		 */
		private static function compact_usage_leaf( array &$leaf ) {
			self::compact_zero_counters( $leaf );

			if ( isset( $leaf['by_type'] ) && is_array( $leaf['by_type'] ) ) {
				self::compact_zero_counters( $leaf['by_type'] );
				if ( empty( $leaf['by_type'] ) ) {
					unset( $leaf['by_type'] );
				}
			}

			if ( isset( $leaf['error_codes'] ) && is_array( $leaf['error_codes'] ) ) {
				unset( $leaf['error_codes']['queue_cancelled'] );
				self::compact_zero_counters( $leaf['error_codes'] );
			}

			if ( isset( $leaf['error_codes'] ) && ( ! is_array( $leaf['error_codes'] ) || empty( $leaf['error_codes'] ) ) ) {
				unset( $leaf['error_codes'] );
			}
		}

		/**
		 * Increment a monthly provider bucket (UTC).
		 *
		 * @param array  $monthly    Monthly map (by reference).
		 * @param string $month_key  YYYY-MM in UTC.
		 * @param string $provider   Normalized provider.
		 * @param int    $requests   Request increment.
		 * @param int    $characters Character increment.
		 * @param int    $succeeded  Succeeded increment.
		 * @param int    $failed     Failed increment.
		 * @param int    $cancelled  Cancelled increment.
		 * @return void
		 */
		private static function increment_monthly( array &$monthly, $month_key, $provider, $requests, $characters, $succeeded = 0, $failed = 0, $cancelled = 0 ) {
			if ( ! isset( $monthly[ $month_key ] ) || ! is_array( $monthly[ $month_key ] ) ) {
				$monthly[ $month_key ] = array();
			}
			if ( ! isset( $monthly[ $month_key ][ $provider ] ) || ! is_array( $monthly[ $month_key ][ $provider ] ) ) {
				$monthly[ $month_key ][ $provider ] = array(
					'requests'   => 0,
					'succeeded'  => 0,
					'failed'     => 0,
					'characters' => 0,
				);
			}

			$entry              = &$monthly[ $month_key ][ $provider ];
			$entry['requests']  = ( isset( $entry['requests'] ) ? (int) $entry['requests'] : 0 ) + (int) $requests;
			$entry['succeeded'] = ( isset( $entry['succeeded'] ) ? (int) $entry['succeeded'] : 0 ) + (int) $succeeded;
			$entry['failed']    = ( isset( $entry['failed'] ) ? (int) $entry['failed'] : 0 ) + (int) $failed;
			if ( $cancelled > 0 || isset( $entry['cancelled'] ) ) {
				$entry['cancelled'] = ( isset( $entry['cancelled'] ) ? (int) $entry['cancelled'] : 0 ) + (int) $cancelled;
			}
			$entry['characters'] = ( isset( $entry['characters'] ) ? (int) $entry['characters'] : 0 ) + (int) $characters;
		}

		/**
		 * Prune monthly buckets to keep only the last 12 months (site timezone).
		 *
		 * @param array    $monthly Monthly map (by reference).
		 * @param int|null $now_ts  Reference Unix timestamp (defaults to current time).
		 * @return void
		 */
		public static function prune_monthly( array &$monthly, $now_ts = null ) {
			if ( empty( $monthly ) ) {
				return;
			}

			$tz  = new DateTimeZone( 'UTC' );
			$ref = new DateTimeImmutable( '@' . ( null === $now_ts ? time() : (int) $now_ts ) );
			$ref = $ref->setTimezone( $tz );

			$cutoff = $ref->modify( 'first day of this month' )
				->modify( '-' . ( self::MAX_MONTHS - 1 ) . ' months' )
				->format( 'Y-m' );

			foreach ( array_keys( $monthly ) as $ym ) {
				if ( (string) $ym < $cutoff ) {
					unset( $monthly[ $ym ] );
				}
			}

			ksort( $monthly );

			if ( count( $monthly ) > self::MAX_MONTHS ) {
				$monthly = array_slice( $monthly, -self::MAX_MONTHS, null, true );
			}
		}

		/**
		 * Record an error occurrence in the errors registry with version-bucket pruning.
		 *
		 * Keeps the last 3 plugin versions separately; older versions collapse into 'older'.
		 *
		 * @param array  $errors    Errors map (by reference).
		 * @param string $code      Canonical error code.
		 * @param string $location  Class::method or location string.
		 * @param string $provider  Normalized provider.
		 * @param string $message   Last error message.
		 * @param string $version   Plugin version string.
		 * @param int    $timestamp Unix timestamp.
		 * @return void
		 */
		private static function apply_error_entry( array &$errors, $code, $location, $provider, $message, $version, $timestamp ) {
			$key      = $code . '|' . $location . '|' . $provider;
			$iso_time = gmdate( 'Y-m-d\TH:i:s\Z', (int) $timestamp );
			$ver_key  = '' !== $version ? $version : 'unknown';

			if ( ! isset( $errors[ $key ] ) || ! is_array( $errors[ $key ] ) ) {
				$errors[ $key ] = array(
					'occurrences'  => 0,
					'by_version'   => array( 'older' => 0 ),
					'first_seen'   => $iso_time,
					'last_seen'    => $iso_time,
					'last_message' => '',
				);
			}

			$entry = &$errors[ $key ];
			++$entry['occurrences'];

			if ( ! isset( $entry['by_version'] ) || ! is_array( $entry['by_version'] ) ) {
				$entry['by_version'] = array( 'older' => 0 );
			}
			if ( ! isset( $entry['by_version']['older'] ) ) {
				$entry['by_version']['older'] = 0;
			}
			if ( ! isset( $entry['by_version'][ $ver_key ] ) ) {
				$entry['by_version'][ $ver_key ] = 0;
			}
			++$entry['by_version'][ $ver_key ];

			if ( empty( $entry['first_seen'] ) || $iso_time < $entry['first_seen'] ) {
				$entry['first_seen'] = $iso_time;
			}
			if ( empty( $entry['last_seen'] ) || $iso_time >= $entry['last_seen'] ) {
				$entry['last_seen'] = $iso_time;
				if ( '' !== $message ) {
					$entry['last_message'] = $message;
				}
			}

			self::prune_error_versions( $errors );
		}

		/**
		 * Collapse versions older than the 3 most recent seen plugin versions into 'older'.
		 *
		 * Errors not seen in the last 3 versions drop detail (last_message, first_seen, last_seen)
		 * while preserving occurrences and by_version['older'].
		 *
		 * @param array $errors Errors map (by reference).
		 * @return void
		 */
		public static function prune_error_versions( array &$errors ) {
			$all_versions = array();

			foreach ( $errors as $entry ) {
				if ( ! is_array( $entry ) || empty( $entry['by_version'] ) || ! is_array( $entry['by_version'] ) ) {
					continue;
				}
				foreach ( array_keys( $entry['by_version'] ) as $ver ) {
					if ( 'older' !== $ver && 'unknown' !== $ver ) {
						$all_versions[ (string) $ver ] = true;
					}
				}
			}

			if ( count( $all_versions ) <= self::MAX_ERROR_VERSIONS ) {
				return;
			}

			$sorted = array_keys( $all_versions );
			usort(
				$sorted,
				static function ( $a, $b ) {
					return version_compare( (string) $b, (string) $a );
				}
			);

			$keep = array_flip( array_slice( $sorted, 0, self::MAX_ERROR_VERSIONS ) );

			foreach ( $errors as &$entry ) {
				if ( ! is_array( $entry ) || empty( $entry['by_version'] ) || ! is_array( $entry['by_version'] ) ) {
					continue;
				}

				$older = isset( $entry['by_version']['older'] ) ? (int) $entry['by_version']['older'] : 0;
				$kept  = array();

				foreach ( $entry['by_version'] as $ver => $count ) {
					if ( 'older' === $ver ) {
						continue;
					}
					if ( isset( $keep[ (string) $ver ] ) ) {
						$kept[ (string) $ver ] = (int) $count;
					} else {
						$older += (int) $count;
					}
				}

				$kept['older']       = $older;
				$entry['by_version'] = $kept;

				// Drop detail for stale errors not seen in the last 3 versions.
				$has_recent = false;
				foreach ( $kept as $ver => $count ) {
					if ( 'older' !== $ver && (int) $count > 0 ) {
						$has_recent = true;
						break;
					}
				}
				if ( ! $has_recent ) {
					unset( $entry['last_message'], $entry['first_seen'], $entry['last_seen'] );
				}
			}
			unset( $entry );
		}

		/**
		 * Check whether any plugin owning a given prefix is installed on this WordPress site.
		 *
		 * @param string   $prefix            Stats prefix.
		 * @param string[] $installed_plugins Installed plugin file basenames from get_plugins().
		 * @return bool
		 */
		private static function is_prefix_installed( $prefix, array $installed_plugins ) {
			if ( ! isset( self::PLUGIN_MAP[ $prefix ]['slugs'] ) ) {
				return false;
			}

			foreach ( self::PLUGIN_MAP[ $prefix ]['slugs'] as $slug ) {
				if ( isset( $installed_plugins[ $slug ] ) ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Return map of installed plugin files (plugin_dir/plugin_file.php => true).
		 *
		 * @return array<string, bool>
		 */
		private static function get_installed_plugin_files() {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}

			$plugins = function_exists( 'get_plugins' ) ? get_plugins() : array();

			return is_array( $plugins ) ? array_fill_keys( array_keys( $plugins ), true ) : array();
		}

		/**
		 * Execute a callback inside a per-site MySQL advisory lock.
		 *
		 * @param callable $callback Critical section.
		 * @return mixed
		 */
		private static function with_lock( callable $callback ) {
			global $wpdb;

			$lock_name = 'cpt_stats_' . md5( (string) $wpdb->prefix );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory lock is not cacheable data.
			$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $lock_name, self::LOCK_TIMEOUT ) );

			if ( '0' === (string) $got ) {
				return false;
			}

			try {
				return $callback();
			} finally {
				if ( '1' === (string) $got ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release advisory lock.
					$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock_name ) );
				}
			}
		}

		/**
		 * Read the stats option directly bypassing stale object cache.
		 *
		 * @return array
		 */
		private static function read_fresh_stats() {
			$raw = self::read_fresh_option( self::OPTION_NAME, array() );

			if ( ! is_array( $raw ) || empty( $raw ) ) {
				return self::empty_root();
			}

			if ( ! isset( $raw['plugins'] ) || ! is_array( $raw['plugins'] ) ) {
				$raw['plugins'] = array();
			} else {
				foreach ( $raw['plugins'] as $pfx => $bucket ) {
					if ( ! is_array( $bucket ) ) {
						$raw['plugins'][ $pfx ] = self::empty_plugin_bucket();
					} else {
						$empty                             = self::empty_plugin_bucket();
						$raw['plugins'][ $pfx ]['summary'] = isset( $bucket['summary'] ) && is_array( $bucket['summary'] ) ? array_merge( $empty['summary'], $bucket['summary'] ) : $empty['summary'];
						$raw['plugins'][ $pfx ]['usage']   = isset( $bucket['usage'] ) && is_array( $bucket['usage'] ) ? $bucket['usage'] : array();
						$raw['plugins'][ $pfx ]['monthly'] = isset( $bucket['monthly'] ) && is_array( $bucket['monthly'] ) ? $bucket['monthly'] : array();
						$raw['plugins'][ $pfx ]['errors']  = isset( $bucket['errors'] ) && is_array( $bucket['errors'] ) ? $bucket['errors'] : array();
					}
				}
			}

			return $raw;
		}

		/**
		 * Read an option bypassing stale object cache (must be called inside DB lock for read-modify-write).
		 *
		 * @param string $option  Option name.
		 * @param mixed  $default_value Default value.
		 * @return mixed
		 */
		private static function read_fresh_option( $option, $default_value = false ) {
			wp_cache_delete( $option, 'options' );
			wp_cache_delete( 'notoptions', 'options' );

			return get_option( $option, $default_value );
		}

		/**
		 * Save the stats option with autoload disabled.
		 *
		 * @param array $stats Stats root array.
		 * @return void
		 */
		private static function save_stats( array $stats ) {
			self::compact_stats( $stats );
			if ( false === get_option( self::OPTION_NAME, false ) ) {
				add_option( self::OPTION_NAME, $stats, '', false );
			} else {
				update_option( self::OPTION_NAME, $stats, false );
			}
		}
	}
}
