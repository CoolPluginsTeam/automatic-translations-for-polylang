<?php
/**
 * ATFP Ajax Handler
 *
 * @package ATFP
 */

/**
 * Do not access the page directly
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handle ATFP ajax requests
 */
if ( ! class_exists( 'ATFP_Ajax_Handler' ) ) {
	class ATFP_Ajax_Handler {
		/**
		 * Member Variable
		 *
		 * @var instance
		 */
		private static $instance;
		/**
		 * Stores custom block data for processing and retrieval.
		 *
		 * This static array holds the data related to custom blocks that are
		 * used within the plugin. It can be utilized to manage and manipulate
		 * the custom block information as needed during AJAX requests.
		 *
		 * @var array
		 */
		private $custom_block_data_array = array();

		/**
		 * Gets an instance of our plugin.
		 *
		 * @param object $settings_obj timeline settings.
		 */
		public static function get_instance() {
			if ( null === self::$instance ) {
				self::$instance = new self();
			}
			return self::$instance;
		}

		/**
		 * Constructor.
		 *
		 * @param object $settings_obj Plugin settings.
		 */
		public function __construct() {
			if ( is_admin() ) {
				add_action( 'wp_ajax_atfp_get_custom_blocks_content', array( $this, 'get_custom_blocks_content' ) );
				add_action( 'wp_ajax_atfp_update_custom_blocks_content', array( $this, 'update_custom_blocks_content' ) );
				add_action( 'wp_ajax_atfp_update_enabled_providers', array( $this, 'update_enabled_providers' ) );
				add_action( 'wp_ajax_atfp_update_default_provider', array( $this, 'update_default_provider' ) );
				add_action( 'wp_ajax_atfp_install_plugin', array( $this, 'atfp_install_plugin' ) );

			}
		}

		public function get_custom_blocks_content() {
			if ( ! check_ajax_referer( 'atfp_block_update_nonce', 'atfp_nonce', false ) ) {
				return wp_send_json_error( __( 'Invalid security token sent.', 'automatic-translations-for-polylang' ) );
				
			}

			if(!current_user_can('manage_options')){
				return wp_send_json_error( __( 'Unauthorized', 'automatic-translations-for-polylang' ), 403 );
			}

			$custom_content = get_option( 'atfp_custom_block_data', false ) ? get_option( 'atfp_custom_block_data', false ) : false;

			if ( $custom_content && is_string( $custom_content ) && ! empty( trim( $custom_content ) ) ) {
				wp_send_json_success( array( 'block_data' => $custom_content ) );
			} else {
				wp_send_json_success( array( 'message' => __( 'No custom blocks found.', 'automatic-translations-for-polylang' ) ) );
			}
		}

		public function update_custom_blocks_content() {
			if ( ! check_ajax_referer( 'atfp_block_update_nonce', 'atfp_nonce', false ) ) {
				return wp_send_json_error( __( 'Invalid security token sent.', 'automatic-translations-for-polylang' ) );
			}

			if(!current_user_can('manage_options')){
				return wp_send_json_error( __( 'Unauthorized', 'automatic-translations-for-polylang' ), 403 );
			}

			// no need to sanitize here because we are using sanitize according to data type where have using this data.
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$json = isset($_POST['save_block_data']) ? wp_unslash($_POST['save_block_data']) : false;
			$updated_blocks_data = json_decode($json, true);
			if(json_last_error() !== JSON_ERROR_NONE){ 
				return wp_send_json_error( __( 'Invalid JSON', 'automatic-translations-for-polylang' ) );
			}

			if ( $updated_blocks_data ) {
				$block_parse_rules = ATFP_Helper::get_instance()->get_block_parse_rules();

				if ( isset( $block_parse_rules['AtfpBlockParseRules'] ) ) {
					$previous_translate_data = get_option( 'atfp_custom_block_translation', false );
					if ( $previous_translate_data && ! empty( $previous_translate_data ) ) {
						$this->custom_block_data_array = $previous_translate_data;
					}

					foreach ( $updated_blocks_data as $key => $block_data ) {
						$block_rules = isset($block_parse_rules['AtfpBlockParseRules'][ $key ]) ? $block_parse_rules['AtfpBlockParseRules'][ $key ] : null;
						$this->verify_block_data( array( $key ), $block_data, $block_rules );
					}

					if ( count( $this->custom_block_data_array ) > 0 ) {
						update_option( 'atfp_custom_block_translation', $this->custom_block_data_array );
					}

					delete_option( 'atfp_custom_block_data' );

				}
			}

			wp_send_json_success( array( 'message' => __( 'Automatic Translation for Polylang: Custom Blocks data updated successfully', 'automatic-translations-for-polylang' ) ) );
		}

		private function verify_block_data( $id_keys, $value, $block_rules ) {
			$block_rules = is_object( $block_rules ) ? json_decode( json_encode( $block_rules ) ) : $block_rules;

			if ( ! isset( $block_rules ) ) {
				return $this->create_nested_attribute( $value,$id_keys );
			}
			if ( is_object( $value ) && isset( $block_rules ) ) {
				foreach ( $value as $key => $item ) {
					if ( isset( $block_rules[ $key ] ) && is_object( $item ) ) {
						$this->verify_block_data( array_merge( $id_keys, array( $key ) ), $item, $block_rules[ $key ], false );
						continue;
					} elseif ( ! isset( $block_rules[ $key ] ) && true === $item ) {
						$this->create_nested_attribute(  true,array_merge( $id_keys, array( $key ) ) );
						continue;
					} elseif ( ! isset( $block_rules[ $key ] ) && is_object( $item ) ) {
						$this->create_nested_attribute(  $item,array_merge( $id_keys, array( $key ) ) );
						continue;
					}
				}
			}
		}

		private function create_nested_attribute( $value,$id_keys = array() ) {
			$value = is_object( $value ) ? json_decode( json_encode( $value ), true ) : $value;

			$current_array = &$this->custom_block_data_array;

			foreach ( $id_keys as $index => $id ) {
				$index_id=gettype($id) === 'integer' ? intval($id) : sanitize_text_field($id);

				if ( ! isset( $current_array[ $id ] ) ) {
					$current_array[ $index_id ] = array();
				}

				$current_array = &$current_array[ $index_id ];
			}

			$current_array = $this->sanitize_block_data($value);
		}

		private function sanitize_block_data($data){
			$sanitized_data='';
			 // Handle arrays.
			 if ( is_array( $data ) ) {
				$sanitized_data = array();
				foreach ( $data as $key => $value ) {
					$sanitized_data[ sanitize_textarea_field($key) ] = $this->sanitize_block_data( $value );
				}
				return $sanitized_data;
			}
		
			// Handle objects.
			if ( is_object( $data ) ) {
				$sanitized_data = new stdClass();
				foreach ( $data as $key => $value ) {
					$key = sanitize_textarea_field($key);
					$sanitized_data->$key = $this->sanitize_block_data( $value );
				}
				return $sanitized_data;
			}
		
			// Handle scalar values.
			if ( is_string( $data ) ) {
				return sanitize_text_field( wp_unslash( $data ) );
			}
		
			if ( is_int( $data ) ) {
				return absint( $data );
			}
		
			if ( is_float( $data ) ) {
				return floatval( $data );
			}
		
			if ( is_bool( $data ) ) {
				return (bool) $data;
			}
		
			// Null or unknown type.
			return sanitize_text_field( $data );
		}

        public function update_enabled_providers() {
			if ( ! check_ajax_referer( 'atfp_update_enabled_providers', 'update_providers_key', false ) ) {
				return wp_send_json_error( __( 'Invalid security token sent.', 'automatic-translations-for-polylang' ) );
			}

			if ( ! current_user_can('manage_options') ) {
				return wp_send_json_error( __( 'Unauthorized', 'automatic-translations-for-polylang' ), 403 );
			}

			// Get the JSON string directly, unslashing but not sanitizing as text.
			// Sanitizing here would mangle the JSON before it can be decoded; every
			// key is checked against the hardcoded provider list below instead.
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Decoded as JSON and validated against an allow-list below.
			$enabled_providers = isset($_POST['enabled_providers']) ? wp_unslash($_POST['enabled_providers']) : '';
			$enabled_providers = json_decode($enabled_providers, true);

			if ( json_last_error() !== JSON_ERROR_NONE ) {
				return wp_send_json_error( __( 'Invalid JSON.', 'automatic-translations-for-polylang' ) );
			}

			if ( ! is_array($enabled_providers) ) {
				return wp_send_json_error( __( 'Invalid enabled providers.', 'automatic-translations-for-polylang' ) );
			}
			
			$default_providers = array('chrome-built-in-ai'=>false, 'edge-built-in-ai'=>false, 'yandex-translate'=>false, 'google-translate'=>false);

			$updated_providers=array();
			
			foreach($enabled_providers as $provider_key => $status){
				if(isset($default_providers[$provider_key]) && $status === true){
					$updated_providers[sanitize_text_field($provider_key)] = true;
				}
			}

			$enabled_providers=array_merge($default_providers, $updated_providers);

			/*
			 * The UI locks the default engine's toggle, but a disabled input is
			 * only a client side guard. Keep the stored default enabled here so a
			 * crafted request cannot leave a default the modal cannot pre-select.
			 */
			$atfp_default_provider = sanitize_key(get_option('atfp_default_provider', 'google-translate'));

			if ('' !== $atfp_default_provider && isset($enabled_providers[$atfp_default_provider])) {
				$enabled_providers[$atfp_default_provider] = true;
			}

			update_option('atfp_enabled_providers', $enabled_providers);

			$enabled_providers=array_filter($enabled_providers, function($status){
				return $status === true;
			});

			wp_send_json_success( array( 'providers' => array_keys($enabled_providers), 'message' => __( 'Enabled providers updated successfully.', 'automatic-translations-for-polylang' ) ) );
        }

		/**
		 * Store the engine pre-selected when the translation modal opens.
		 *
		 * @since 1.5.0
		 *
		 * @return void
		 */
		public function update_default_provider() {
			if ( ! check_ajax_referer( 'atfp_update_enabled_providers', 'update_providers_key', false ) ) {
				return wp_send_json_error( __( 'Invalid security token sent.', 'automatic-translations-for-polylang' ) );
			}

			if ( ! current_user_can( 'manage_options' ) ) {
				return wp_send_json_error( __( 'Unauthorized', 'automatic-translations-for-polylang' ), 403 );
			}

			$default_provider = isset( $_POST['default_provider'] ) ? sanitize_key( wp_unslash( $_POST['default_provider'] ) ) : '';

			// An empty value clears the default, so it is valid alongside the list.
			if ( '' !== $default_provider && ! in_array( $default_provider, ATFP_Helper::get_supported_providers(), true ) ) {
				return wp_send_json_error( __( 'Invalid translation provider.', 'automatic-translations-for-polylang' ) );
			}

			// Making an engine the default also turns it on. The modal can only
			// pre-select an enabled provider, so refusing here forced a second
			// click on the toggle first.
			if ( '' !== $default_provider && ! in_array( $default_provider, ATFP_Helper::get_active_providers(), true ) ) {
				$enabled_providers = array_fill_keys( ATFP_Helper::get_supported_providers(), false );

				foreach ( ATFP_Helper::get_active_providers() as $active_provider ) {
					$enabled_providers[ $active_provider ] = true;
				}

				$enabled_providers[ $default_provider ] = true;
				update_option( 'atfp_enabled_providers', $enabled_providers );
			}

			update_option( 'atfp_default_provider', $default_provider );

			return wp_send_json_success(
				array(
					'default_provider' => $default_provider,
					'message'          => __( 'Default translation provider updated successfully.', 'automatic-translations-for-polylang' ),
				)
			);
		}

		public function atfp_install_plugin()
        {

            if (! current_user_can('install_plugins')) {
                return wp_send_json_error([
                    // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch
                    'errorMessage' => __('Sorry, you are not allowed to install plugins on this site.', 'automatic-translations-for-polylang'),
                ]);
            }

            if ( ! check_ajax_referer( 'atfp_install_nonce', '_wpnonce', false ) ) {
                return wp_send_json_error([
                    'errorMessage' => __('Security check failed.', 'automatic-translations-for-polylang'),
                ]);
            }

            if (empty($_POST['slug'])) {
                return wp_send_json_error([
                    'slug'         => '',
                    'errorCode'    => 'no_plugin_specified',
                    // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch
                    'errorMessage' => __('No plugin specified.', 'automatic-translations-for-polylang'),
                ]);
            }

            $slug = sanitize_key(wp_unslash($_POST['slug']));

            // Configuration for allowed plugins
            // 'files': array of main plugin files to check/activate (prioritized)
            // 'dependency': optional plugin that must be active
            // 'dependency_msg': error message if dependency is missing
            $plugins_config = [
                'automatic-translator-addon-for-loco-translate' => [
                    'files' => [
                        'loco-automatic-translate-addon-pro/loco-automatic-translate-addon-pro.php',
                        'automatic-translator-addon-for-loco-translate/automatic-translator-addon-for-loco-translate.php'
                    ],
                    'dependency'     => 'loco-translate/loco.php',
                    'dependency_msg' => esc_html__( 'Please activate Loco Translate plugin first.', 'automatic-translations-for-polylang' ),
                ],
                'language-switcher-for-divi-polylang' => [
                    'files' => [
                        'language-switcher-for-divi-polylang/language-switcher-for-divi-polylang.php',
                    ],
                ],
                'duplicate-content-addon-for-polylang' => [
                    'files' => [
                        'duplicate-content-addon-for-polylang/duplicate-content-addon-for-polylang.php',
                    ],
                ],
            ];

            if (!isset($plugins_config[$slug])) {
                return wp_send_json_error([
                    'errorMessage' => esc_html__('Invalid plugin slug.', 'automatic-translations-for-polylang'),
                ]);
            }

            $config = $plugins_config[$slug];

            if (! current_user_can('activate_plugins')) {
                return wp_send_json_error([ 'message' => esc_html__( 'Permission denied.', 'automatic-translations-for-polylang' ) ]);
            }

            // Get the action (install or activate)
            $plugin_action = isset($_POST['plugin_action']) ? sanitize_text_field(wp_unslash($_POST['plugin_action'])) : 'install';
            if (! in_array($plugin_action, ['install', 'activate'], true)) {
                $plugin_action = 'install';
            }

            // 1. Check if any version is already installed
            foreach ($config['files'] as $file) {
                if (file_exists(WP_PLUGIN_DIR . '/' . $file)) {
                    // Check dependency requirements before activation (always enforce).
                    if (! empty($config['dependency']) && ! is_plugin_active($config['dependency'])) {
                        if ($plugin_action === 'activate') {
                            return wp_send_json_error([ 'message' => $config['dependency_msg'] ]);
                        }

                        return wp_send_json_success([ 'message' => $config['dependency_msg'], 'activated' => false ]);
                    }

                    // Activate
                    $network_wide = is_multisite();
                    $result = activate_plugin($file, '', $network_wide, true);
                    if (is_wp_error($result)) {
                        return wp_send_json_error(['message' => $result->get_error_message()]);
                    }
                    return wp_send_json_success([ 'message' => esc_html__( 'Plugin activated successfully.', 'automatic-translations-for-polylang' ), 'activated' => true ]);
                }
            }

            // 2. Not installed, proceed to install from repository
            $this->install_plugin_from_repo($slug, $config);
        }

        /**
         * Helper to install plugin from WP Repository
         *
         * @param string $slug Plugin slug
         * @param array $config Plugin configuration
         */
        private function install_plugin_from_repo($slug, $config)
        {
            require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
            require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
            require_once ABSPATH . 'wp-admin/includes/plugin.php';

            $api = plugins_api('plugin_information', [
                'slug'   => $slug,
                'fields' => ['sections' => false],
            ]);

            if (is_wp_error($api)) {
                return wp_send_json_error(['message' => $api->get_error_message()]);
            }

            $skin     = new WP_Ajax_Upgrader_Skin();
            $upgrader = new Plugin_Upgrader($skin);
            $result   = $upgrader->install($api->download_link);

            // Handle specific installation errors
            if (is_wp_error($result)) {
                return wp_send_json_error(['message' => $result->get_error_message()]);
            } elseif (is_wp_error($skin->result)) {
                // Special handling for "Destination folder already exists"
                if ($skin->result->get_error_message() === 'Destination folder already exists.') {
                    $install_status = install_plugin_install_status($api);
                    if (current_user_can('activate_plugin', $install_status['file'])) {
                        // Check dependency
                        if (!empty($config['dependency']) && !is_plugin_active($config['dependency'])) {
                            return wp_send_json_success(['message' => $config['dependency_msg'], 'activated' => false]);
                        }

                        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce already verified in atfp_install_plugin()
                        $pagenow = isset($_POST['pagenow']) ? sanitize_key(wp_unslash($_POST['pagenow'])) : '';
                        $network_wide = (is_multisite() && 'import' !== $pagenow);
                        $activation_result = activate_plugin($install_status['file'], '', $network_wide, true);

                        if (is_wp_error($activation_result)) {
                            return wp_send_json_error(['message' => $activation_result->get_error_message()]);
                        } else {
                            return wp_send_json_success([ 'activated' => true, 'message' => esc_html__( 'Plugin activated successfully.', 'automatic-translations-for-polylang' ) ]);
                        }
                    } else {
                        return wp_send_json_error(['message' => $skin->result->get_error_message()]);
                    }
                } else {
                    return wp_send_json_error(['message' => $skin->result->get_error_message()]);
                }
            } elseif ($skin->get_errors()->has_errors()) {
                return wp_send_json_error(['message' => $skin->get_error_messages()]);
            } elseif (is_null($result)) {
                global $wp_filesystem;
                // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch
                $error_msg = __('Unable to connect to the filesystem. Please confirm your credentials.', 'automatic-translations-for-polylang');
                if ($wp_filesystem instanceof WP_Filesystem_Base && is_wp_error($wp_filesystem->errors) && $wp_filesystem->errors->has_errors()) {
                    $error_msg = esc_html($wp_filesystem->errors->get_error_message());
                }
                return wp_send_json_error(['message' => $error_msg]);
            }

            // Auto-activate after successful install
            $install_status = install_plugin_install_status($api);
            if (current_user_can('activate_plugin', $install_status['file'])) {
                // Dependency check before auto-activate
                if (!empty($config['dependency']) && !is_plugin_active($config['dependency'])) {
                    // Installed but can't activate due to dependency
                    return wp_send_json_success(['message' => $config['dependency_msg'], 'activated' => false]);
                }

                // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce already verified in atfp_install_plugin()
                $pagenow = isset($_POST['pagenow']) ? sanitize_key(wp_unslash($_POST['pagenow'])) : '';
                $network_wide = (is_multisite() && 'import' !== $pagenow);
                $activation_result = activate_plugin($install_status['file'], '', $network_wide, true);
                if (is_wp_error($activation_result)) {
                    return wp_send_json_error(['message' => $activation_result->get_error_message()]);
                }
                wp_send_json_success([ 'message' => esc_html__( 'Plugin installed and activated successfully.', 'automatic-translations-for-polylang' ), 'activated' => true ]);
            } else {
                wp_send_json_success([ 'message' => esc_html__( 'Plugin installed successfully.', 'automatic-translations-for-polylang' ), 'activated' => false ]);
            }
        }
	}
}
