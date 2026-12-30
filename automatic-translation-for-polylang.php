<?php
/*
Plugin Name: AutoPoly - AI Translation For Polylang
Plugin URI: https://coolplugins.net/
Version: 1.6.7
Author: Cool Plugins
Author URI: https://coolplugins.net/?utm_source=atfp_plugin&utm_medium=inside&utm_campaign=author_page&utm_content=plugins_list
Description: AutoPoly - AI Translation For Polylang simplifies your translation process by automatically translating all pages/posts content from one language to another.
License: GPLv2 or later
License URI: http://www.gnu.org/licenses/gpl-2.0.html
Domain Path: /languages
Text Domain: automatic-translations-for-polylang
*/

if (! defined('ABSPATH')) {
	exit;
}
if (! defined('ATFP_V')) {
	define( 'ATFP_V', '1.6.7' );
}
if (! defined('ATFP_DIR_PATH')) {
	define('ATFP_DIR_PATH', plugin_dir_path(__FILE__));
}
if (! defined('ATFP_URL')) {
	define('ATFP_URL', plugin_dir_url(__FILE__));
}

if (! defined('ATFP_FILE')) {
	define('ATFP_FILE', __FILE__);
}

if (! defined('ATFP_PLUGIN_NAME')) {
	define('ATFP_PLUGIN_NAME', 'AutoPoly - AI Translation For Polylang');
}

if (! defined('ATFP_FEEDBACK_API')) {
	define('ATFP_FEEDBACK_API', "https://feedback.coolplugins.net/");
}

if (! class_exists('AutoPoly')) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- AutoPoly is our plugin name.
	final class AutoPoly
	{

		/**
		 * Plugin instance.
		 *
		 * @var AutoPoly
		 * @access private
		 */
		private static $instance = null;

		/**
		 * Get plugin instance.
		 *
		 * @return AutoPoly
		 * @static
		 */
		public static function get_instance()
		{
			if (! isset(self::$instance)) {
				self::$instance = new self();
			}

			return self::$instance;
		}
		/**
		 * Constructor
		 */
		private function __construct()
		{
			$this->atfp_load_files();
			add_action( 'plugins_loaded', array( __CLASS__, 'atfp_load_background' ), 0 );
			register_activation_hook(ATFP_FILE, array($this, 'atfp_activate'));
			register_deactivation_hook(ATFP_FILE, array($this, 'atfp_deactivate'));
			add_action('admin_menu', array($this, 'atfp_add_submenu_page'), 11);
			add_action('admin_enqueue_scripts', array($this, 'atfp_set_dashboard_style'));
			add_action('admin_init', array($this, 'atfp_admin_init'));
			add_action('admin_init', array($this, 'atfp_language_switcher_admin_notice'));
			add_action('admin_notices', array($this, 'atfp_admin_notice'));
			add_action('init', array($this, 'atfp_translation_string_migration'));
			add_action('activated_plugin', array($this, 'atfp_plugin_redirection'));

			// Initialize the shared "Toolkit for Polylang" hub.
			$this->init_toolkit_hub();
			add_filter('plugin_action_links_' . plugin_basename(__FILE__), array($this, 'atfp_plugin_action_links'));
			add_filter('plugin_row_meta', array($this, 'atfp_plugin_row_links'), 10, 2);
			add_action('init', array($this, 'register_cpfm_notices'), 999);

			// Boot the CPFM usage cron (unconditional so wp-cron.php can run it).
			$this->init_cpfm_cron();

			// nonce verification is not required here because we are not using the nonce here.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$page = isset($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : '';

			// Add the action to hide unrelated notices
			if ('polylang-atfp-dashboard' === $page) {
				add_action('admin_print_scripts', array($this, 'atfp_hide_unrelated_notices'));
			}

			add_action('current_screen', array($this, 'atfp_append_view_languages_link'));
		}

		public function atfp_plugin_action_links($links)
		{
			$atfp_utm_parameters = 'utm_source=atfp_plugin';

			if (class_exists('ATFP_Helper')) {
				$atfp_utm_parameters = ATFP_Helper::utm_source_text();
			}

			// Check Polylang plugin is installed and active
			global $polylang;

			/*
			 * Pro takes over this menu, so only link to it while the free dashboard
			 * exists. The dashboard is registered as a submenu of Polylang's own
			 * menu, so without Polylang there is no page for this link to reach.
			 */
			if (! defined('ATFPP_V') && isset($polylang)) {
				array_unshift(
					$links,
					'<a href="' . esc_url(admin_url('admin.php?page=polylang-atfp-dashboard&tab=dashboard')) . '">' . __('Settings', 'automatic-translations-for-polylang') . '</a>'
				);
			}

			$links[] = '<a href="' . esc_url('https://coolplugins.net/product/autopoly-ai-translation-for-polylang/?' . sanitize_text_field($atfp_utm_parameters) . '&utm_medium=inside&utm_campaign=get_pro&utm_content=plugins_list') . '" target="_blank" style="font-weight:bold; color:#852636;">' . __('Get Pro', 'automatic-translations-for-polylang') . '</a>';
			return $links;
		}

		function atfp_plugin_row_links($plugin_meta, $plugin_file)
		{
			if ($plugin_file === plugin_basename(__FILE__)) {
				$atfp_utm_parameters = 'utm_source=atfp_plugin';

				if (class_exists('ATFP_Helper')) {
					$atfp_utm_parameters = ATFP_Helper::utm_source_text();
				}

				$plugin_meta[] = '<a href="' . esc_url('https://docs.coolplugins.net/doc/ai-translation-polylang-bulk-translation/?' . sanitize_text_field($atfp_utm_parameters) . '&utm_medium=inside&utm_campaign=docs&utm_content=plugins_list') . '" target="_blank" style="font-weight:bold;">' . __('Bulk Translation (Pro)', 'automatic-translations-for-polylang') . '</a>';
			}
			return $plugin_meta;
		}

		public function atfp_plugin_redirection($plugin)
		{
			// AJAX activation (Toolkit hub Install/Activate) must return JSON; the caller navigates.
			if (wp_doing_ajax()) {
				return false;
			}

			if (! is_plugin_active('polylang/polylang.php') && ! is_plugin_active('polylang-pro/polylang.php')) {
				return false;
			}

			if (defined('ATFPP_V')) {
				return false;
			}

			if ($plugin == plugin_basename(__FILE__)) {
				wp_safe_redirect(
					admin_url('admin.php?page=polylang-atfp-dashboard&tab=dashboard')
				);
				exit;
			}
		}

		public static function atfp_translation_string_migration()
		{
			$previous_version = get_option('atfp-v', false);
			$migration_status = get_option('atfp_translation_string_migration', false);

			if ($previous_version && version_compare($previous_version, '1.4.0', '<') && !$migration_status) {
				ATFP_Helper::translation_data_migration();
			}
		}

		/**
		 * Enqueue editor CSS for the supported blocks page.
		 */
		public function atfp_set_dashboard_style($hook)
		{
			// nonce verification is not required here
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$page = isset($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : '';
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$active_tab = isset($_GET['tab']) ? sanitize_text_field(wp_unslash($_GET['tab'])) : '';
			$utm_parameters = 'utm_source=atfp_plugin';
			if (class_exists('ATFP_Helper')) {
				$utm_parameters = ATFP_Helper::utm_source_text();
			}
			$buy_pro_url = esc_url('https://coolplugins.net/product/autopoly-ai-translation-for-polylang/?' . sanitize_text_field($utm_parameters));

			if ($page == 'polylang-atfp-dashboard') {
				wp_enqueue_style('atfp-dashboard-style', ATFP_URL . 'admin/atfp-dashboard/css/admin-styles.min.css', null, ATFP_V, 'all');
				wp_enqueue_script('atfp-dashboard-script', ATFP_URL . 'admin/atfp-dashboard/js/atfp-data-share-setting.min.js', array('jquery'), ATFP_V, true);

				if (empty($active_tab) || $active_tab === 'dashboard') {
					$dashboard_data = array(
						'ajax_url' => esc_url(admin_url('admin-ajax.php')),
						'nonce' => wp_create_nonce('atfp_update_enabled_providers'),
						'buy_pro_url' => $buy_pro_url,
						'dashboard_url' => esc_url(admin_url('admin.php?page=polylang-atfp-dashboard&tab=dashboard'))
					);

					wp_localize_script('atfp-dashboard-script', 'atfpSettingsScriptData', $dashboard_data);
				}
			}
			if($page == 'polylang-atfp-dashboard' && (empty($active_tab) || in_array($active_tab, array('settings', 'dashboard')))){
				wp_enqueue_style( 'cais-framework-style', ATFP_URL . 'admin/chrome-ai-setup/css/chrome-ai-setup-framework.min.css', array(), time() );
				wp_enqueue_script( 'cais-framework-script', ATFP_URL . 'admin/chrome-ai-setup/js/chrome-ai-setup-framework.min.js', array(), time(), true );
				wp_enqueue_script( 'cais-notice-script', ATFP_URL . 'admin/chrome-ai-setup/js/chrome-ai-setup-notice.min.js', array('jquery', 'cais-framework-script'), time(), true );
				
				$atfp_langugages=array(
					'source_language' => 'en',
					'source_language_label' => 'English',
					'target_language_label' => 'Hindi',
					'chrome_icon_url' => esc_url( ATFP_URL . 'assets/images/chrome.png' ),
					'edge_icon_url'   => esc_url( ATFP_URL . 'assets/images/edge.png' ),
					'all_languages' => array(),
					'alternative_url' => esc_url( admin_url( 'admin.php?page=polylang-atfp-dashboard' ) ),
					'chrome_ai_bypass_api_check' => false,
					'chrome_ai_bypass_language_check' => false,
					'chrome_ai_bypass_browser_check' => false,
					'enabled_providers' => ATFP_Helper::get_active_providers(),
					'primary_btn_class' => 'atfp-dashboard-btn primary',
					'secondary_btn_class' => 'atfp-dashboard-btn',
					'chrome_setup_doc_url' => esc_url('https://docs.coolplugins.net/doc/chrome-translation-api-language-setup/?utm_source=atfp_plugin&utm_medium=inside&utm_campaign=docs&utm_content=chrome_ai_setup_settings'),
					'edge_setup_doc_url' => esc_url('https://docs.coolplugins.net/doc/edge-ai-translation-language-setup/?utm_source=atfp_plugin&utm_medium=inside&utm_campaign=edge_ai_setup&utm_content=settings'),
					'texts' => array(
						'cardTitle' => esc_html__( 'Chrome AI Setup', 'automatic-translations-for-polylang' ),
						'cardDescription' => esc_html__( 'Free on-device translation. We detect what your browser needs â€” usually just one click.', 'automatic-translations-for-polylang' ),
						'statusChecking' => esc_html__( 'Checking your browserâ€¦', 'automatic-translations-for-polylang' ),
						'statusCheckingDesc' => esc_html__( 'Give us a second while we detect Chrome AI support.', 'automatic-translations-for-polylang' ),
						'statusReady' => esc_html__( 'Chrome AI is Ready', 'automatic-translations-for-polylang' ),
						'statusReadyDesc' => esc_html__( 'On-device translation is set up. No API key, no cost.', 'automatic-translations-for-polylang' ),
						'statusDownloadable' => esc_html__( 'Language pack required', 'automatic-translations-for-polylang' ),
						'statusDownloadableDesc' => esc_html__( 'Add the target translation language in your browser settings to download the translation model.', 'automatic-translations-for-polylang' ),
						'statusDownloading' => esc_html__( 'Downloading language modelâ€¦', 'automatic-translations-for-polylang' ),
						'statusDownloadingDesc' => esc_html__( 'Keep this tab open. This happens once.', 'automatic-translations-for-polylang' ),
						'statusError' => esc_html__( 'Chrome AI is currently unavailable', 'automatic-translations-for-polylang' ),
						'statusErrorDesc' => esc_html__( 'Something blocked the check. See advanced steps or use alternative options.', 'automatic-translations-for-polylang' ),
						'statusHttpError' => esc_html__( 'Chrome AI needs a secure (HTTPS) connection', 'automatic-translations-for-polylang' ),
						'statusHttpErrorDesc' => esc_html__( 'Serving wp-admin over HTTP prevents Chrome AI from launching. Serve pages over HTTPS or use an alternative engine.', 'automatic-translations-for-polylang' ),
						'btnEnable' => esc_html__( 'Enable Chrome AI', 'automatic-translations-for-polylang' ),
						'btnRetry' => esc_html__( 'Retry', 'automatic-translations-for-polylang' ),
						'btnAlternative' => esc_html__( 'Use Another Provider', 'automatic-translations-for-polylang' ),
						'previewTitle' => esc_html__( 'Try a real translation', 'automatic-translations-for-polylang' ),
						'previewDesc' => esc_html__( 'Type anything and see the exact on-device result â€” no page needed.', 'automatic-translations-for-polylang' ),
						'previewInputLabel' => esc_html__( 'Your text', 'automatic-translations-for-polylang' ),
						'previewOutputLabel' => esc_html__( 'Translation', 'automatic-translations-for-polylang' ),
						'previewPlaceholder' => esc_html__( 'Type or paste text to translateâ€¦', 'automatic-translations-for-polylang' ),
						'previewOutPlaceholder' => esc_html__( 'Translation will appear here.', 'automatic-translations-for-polylang' ),
						'btnTranslate' => esc_html__( 'Translate preview', 'automatic-translations-for-polylang' ),
						'translatingText' => esc_html__( 'Translatingâ€¦', 'automatic-translations-for-polylang' ),
						'translationDone' => esc_html__( 'Done in {ms} ms Â· on-device Â· no data left your browser', 'automatic-translations-for-polylang' ),
						'translationFailed' => esc_html__( 'âœ— Translation failed. This pair may need its own model, or see advanced steps below.', 'automatic-translations-for-polylang' ),
						'advancedTitle' => esc_html__( 'Still not working? Advanced steps', 'automatic-translations-for-polylang' ),
						'advancedBrowserRequirements' => esc_html__( 'Chrome AI translation needs Chrome or Edge on desktop (version 138+). It doesnâ€™t run on mobile phones or tablets.', 'automatic-translations-for-polylang' ),
						'openSetupGuide' => esc_html__( 'Open Official Setup Guide â†’', 'automatic-translations-for-polylang' )
					)
				);

				$atfp_supported_langugages = ATFP_Helper::get_polylang_supported_languages();
				$source_language = ATFP_Helper::get_polylang_default_language();

				if (!empty($source_language) && !empty($atfp_supported_langugages)) {
					$atfp_langugages['all_languages'] = $atfp_supported_langugages;

					$atfp_langugages['source_language'] = $source_language;
					if (isset($atfp_supported_langugages[$source_language])) {
						$atfp_langugages['source_language_label'] = $atfp_supported_langugages[$source_language]['name'];
					}
				}

				wp_localize_script('cais-notice-script', 'caisNoticeData', $atfp_langugages);
			}
		}

		/**
		 * Load the shared "Toolkit for Polylang" hub.
		 *
		 * This file ships identically in AutoPoly, Translation Inspector /
		 * Duplicate Content, and Language Switcher. The class_exists() guard
		 * means only the copy that loads first actually runs â€” whichever of
		 * the three plugins happens to boot first on a given site â€” so having
		 * more than one of these plugins active never registers the hub twice.
		 */
		public function init_toolkit_hub() {
			if ( ! is_admin() ) {
				return;
			}

			require_once ATFP_DIR_PATH . 'admin/toolkit-hub/load-tfp-toolkit-hub.php';
			tfp_toolkit_hub_register(
				'1.0.2',
				ATFP_DIR_PATH . 'admin/toolkit-hub/class-tfp-toolkit-hub.php',
				array(
					'text_domain' => 'automatic-translations-for-polylang',
					'support_url' => 'https://wordpress.org/support/plugin/automatic-translations-for-polylang/',
					'docs_url'    => 'https://docs.coolplugins.net/plugin/ai-translation-for-polylang/?utm_source=atfp_plugin&utm_medium=inside&utm_campaign=docs&utm_content=toolkit_hub_header',
				)
			);
		}

		/*
		|------------------------------------------------------------------------
		|  Hide unrelated notices
		|------------------------------------------------------------------------
		*/

		public function atfp_hide_unrelated_notices()
		{ // phpcs:ignore Generic.Metrics.CyclomaticComplexity.MaxExceeded, Generic.Metrics.NestingLevel.MaxExceeded
			$cfkef_pages = false;

			// nonce verification is not required here because we are not using the nonce here.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$page = isset($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : '';

			if ($page == 'polylang-atfp-dashboard') {
				$cfkef_pages = true;
			}

			if ($cfkef_pages) {
				global $wp_filter;
				// Define rules to remove callbacks.
				$rules = [
					'user_admin_notices' => [], // remove all callbacks.
					'admin_notices'      => [],
					'all_admin_notices'  => [],
					'admin_footer'       => [
						'render_delayed_admin_notices', // remove this particular callback.
					],
				];
				$notice_types = array_keys($rules);
				foreach ($notice_types as $notice_type) {
					if (empty($wp_filter[$notice_type]->callbacks) || ! is_array($wp_filter[$notice_type]->callbacks)) {
						continue;
					}
					$remove_all_filters = empty($rules[$notice_type]);
					foreach ($wp_filter[$notice_type]->callbacks as $priority => $hooks) {
						foreach ($hooks as $name => $arr) {
							if (is_object($arr['function']) && is_callable($arr['function'])) {
								if ($remove_all_filters) {
									unset($wp_filter[$notice_type]->callbacks[$priority][$name]);
								}
								continue;
							}
							$class = ! empty($arr['function'][0]) && is_object($arr['function'][0]) ? strtolower(get_class($arr['function'][0])) : '';
							// Remove all callbacks except WPForms notices.
							if ($remove_all_filters && strpos($class, 'wpforms') === false) {
								unset($wp_filter[$notice_type]->callbacks[$priority][$name]);
								continue;
							}
							$cb = is_array($arr['function']) ? $arr['function'][1] : $arr['function'];
							// Remove a specific callback.
							if (! $remove_all_filters) {
								if (in_array($cb, $rules[$notice_type], true)) {
									unset($wp_filter[$notice_type]->callbacks[$priority][$name]);
								}
								continue;
							}
						}
					}
				}
			}

			add_action('admin_notices', [$this, 'atfp_admin_notices'], PHP_INT_MAX);
		}

		function atfp_admin_notices()
		{
			do_action('atfp_display_admin_notices');
		}


		/*
		|------------------------------------------------------------------------
		|  Get user info
		|------------------------------------------------------------------------
		*/

		public static function atfp_get_user_info()
		{
			global $wpdb;
			$server_info = [
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				'server_software'        => sanitize_text_field(wp_unslash($_SERVER['SERVER_SOFTWARE'] ?? 'N/A')),
				// no cache needed for this query it will run only once in 30 days and it is a valid query for getting mysql version.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching 
				'mysql_version'          => sanitize_text_field($wpdb->get_var("SELECT VERSION()")),
				'php_version'            => sanitize_text_field(phpversion()),
				'wp_version'             => sanitize_text_field(get_bloginfo('version')),
				'wp_debug'               => sanitize_text_field(defined('WP_DEBUG') && WP_DEBUG ? 'Enabled' : 'Disabled'),
				'wp_memory_limit'        => sanitize_text_field(ini_get('memory_limit')),
				'wp_max_upload_size'     => sanitize_text_field(ini_get('upload_max_filesize')),
				'wp_permalink_structure' => sanitize_text_field(get_option('permalink_structure', 'Default')),
				'wp_multisite'           => sanitize_text_field(is_multisite() ? 'Enabled' : 'Disabled'),
				'wp_language'            => sanitize_text_field(get_option('WPLANG', get_locale()) ?: get_locale()),
				'wp_prefix'              => sanitize_key($wpdb->prefix), // Sanitizing database prefix
			];
			$theme_data = [
				'name'      => sanitize_text_field(wp_get_theme()->get('Name')),
				'version'   => sanitize_text_field(wp_get_theme()->get('Version')),
				'theme_uri' => esc_url(wp_get_theme()->get('ThemeURI')),
			];
			if (!function_exists('get_plugins')) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$plugin_data = array_map(function ($plugin) {
				$plugin_info = get_plugin_data(WP_PLUGIN_DIR . '/' . sanitize_text_field($plugin));
				$author_url = (isset($plugin_info['AuthorURI']) && !empty($plugin_info['AuthorURI'])) ? esc_url($plugin_info['AuthorURI']) : 'N/A';
				$plugin_url = (isset($plugin_info['PluginURI']) && !empty($plugin_info['PluginURI'])) ? esc_url($plugin_info['PluginURI']) : '';
				return [
					'name'       => sanitize_text_field($plugin_info['Name']),
					'version'    => sanitize_text_field($plugin_info['Version']),
					'plugin_uri' => !empty($plugin_url) ? $plugin_url : $author_url,
				];
			}, get_option('active_plugins', []));
			return [
				'server_info' => $server_info,
				'extra_details' => [
					'wp_theme' => $theme_data,
					'active_plugins' => $plugin_data,
				]
			];
		}

		/**
		 * Add submenu page under the Polylang menu.
		 */
		public function atfp_add_submenu_page()
		{
			if (defined('ATFPP_V')) {
				return;
			}

			add_submenu_page(
				'mlang', // Parent slug
				__('AutoPoly - AI Translation For Polylang', 'automatic-translations-for-polylang'), // Page title
				__('AutoPoly', 'automatic-translations-for-polylang'), // Menu title
				'manage_options', // Capability
				'polylang-atfp-dashboard', // Menu slug
				array($this, 'atfp_render_dashboard_page') // Callback function
			);
		}

		public function atfp_render_dashboard_page()
		{
			$file_prefix = 'admin/atfp-dashboard/views/';

			$valid_tabs = [
				'dashboard'       => __('Dashboard', 'automatic-translations-for-polylang'),
				'settings'        => __('Settings', 'automatic-translations-for-polylang'),
				'free-vs-pro'     => __('Free vs Pro', 'automatic-translations-for-polylang'),
				'support-blocks'  => __('Supported Blocks', 'automatic-translations-for-polylang')
			];

			// Get current tab with fallback

			// nonce verification is not required here because we are not using the nonce here.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$tab 			= isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'dashboard';
			$current_tab 	= array_key_exists($tab, $valid_tabs) ? $tab : 'dashboard';

			$atfp_utm_parameters = 'utm_source=atfp_plugin';

			if (class_exists('ATFP_Helper')) {
				$atfp_utm_parameters = ATFP_Helper::utm_source_text();
			}

			// Header-right action links â€” same "Get Support" + "Check Docs" pair
			// as Translation Inspector's own header, so both plugins' dashboards
			// match. Docs URL is AutoPoly's existing one; support is new.
			$atfp_support_url = 'https://wordpress.org/support/plugin/automatic-translations-for-polylang/';
			$atfp_docs_url    = 'https://docs.coolplugins.net/plugin/ai-translation-for-polylang/?' . sanitize_text_field( $atfp_utm_parameters ) . '&utm_medium=inside&utm_campaign=docs&utm_content=dashboard_header';

			// Start HTML output
?>
			<div class="atfp-dashboard-wrapper">
				<div class="atfp-dashboard-header">
					<?php
					$atfp_toolkit_hub_url = class_exists( 'TFP_Toolkit_Hub' )
						? admin_url( 'admin.php?page=' . TFP_Toolkit_Hub::PAGE )
						: admin_url( 'admin.php?page=toolkit-for-polylang' );
					?>
					<div class="atfp-dashboard-header-left">
						<a href="<?php echo esc_url( $atfp_toolkit_hub_url ); ?>" class="atfp-dashboard-logo-link">
							<img src="<?php echo esc_url(ATFP_URL . 'assets/images/toolkit-for-polylang-logo.svg'); ?>" alt="<?php esc_attr_e('Polylang Addon Logo', 'automatic-translations-for-polylang'); ?>">
							<h2 class="atfp-dashboard-logo-text"><?php esc_html_e( 'Toolkit for Polylang', 'automatic-translations-for-polylang' ); ?></h2>
						</a>
					</div>
					<?php if ( class_exists( 'TFP_Toolkit_Hub' ) ) : ?>
						<?php TFP_Toolkit_Hub::render_nav( 'autopoly' ); ?>
					<?php endif; ?>
					<div class="atfp-dashboard-header-right">
						<a href="<?php echo esc_url( $atfp_support_url ); ?>" class="tfp-header-btn tfp-header-btn-support" target="_blank" rel="noopener noreferrer">
							<?php esc_html_e( 'Get Support', 'automatic-translations-for-polylang' ); ?>
						</a>
						<a href="<?php echo esc_url( $atfp_docs_url ); ?>" class="tfp-header-btn tfp-header-btn-docs" target="_blank" rel="noopener noreferrer">
							<span class="dashicons dashicons-media-document tfp-header-btn-icon" aria-hidden="true"></span>
							<?php esc_html_e( 'Check Docs', 'automatic-translations-for-polylang' ); ?>
						</a>
					</div>
				</div>

				<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e('Dashboard navigation', 'automatic-translations-for-polylang'); ?>">
					<?php foreach ($valid_tabs as $tab_key => $tab_title): ?>
						<a href="?page=polylang-atfp-dashboard&tab=<?php echo esc_attr($tab_key); ?>"
							class="nav-tab <?php echo esc_attr($tab === $tab_key ? 'nav-tab-active' : ''); ?>">
							<?php echo esc_html($tab_title); ?>
						</a>
					<?php endforeach; ?>
				</nav>

				<div class="tab-content">
					<?php
					require_once ATFP_DIR_PATH . $file_prefix . $current_tab . '.php';
					if ($current_tab !== 'support-blocks') {
						require_once ATFP_DIR_PATH . $file_prefix . 'sidebar.php';
					}
					?>
				</div>
			</div>
		<?php
			//Append view languages link in page
		}

		public function atfp_append_view_languages_link($current_screen)
		{
			if (is_admin()) {

				global $polylang;

				if (!$polylang || !property_exists($polylang, 'model')) {
					return;
				}

				$translated_post_types = $polylang->model->get_translated_post_types();
				$translated_post_types = array_keys($translated_post_types);

				if (!in_array($current_screen->post_type, $translated_post_types)) {
					return;
				}

				add_filter("views_{$current_screen->id}", array($this, 'list_table_views_filter'));
			}
		}

		public function list_table_views_filter($views)
		{
			if (!function_exists('PLL') || !function_exists('pll_count_posts') || !function_exists('get_current_screen') || !property_exists(PLL(), 'model') || !function_exists('pll_current_language')) {
				return $views;
			}

			$pll_languages =  PLL()->model->get_languages_list();
			$current_screen = get_current_screen();
			$index = 0;
			$total_languages = count($pll_languages);
			$pll_active_languages = pll_current_language();

			$post_type = isset($current_screen->post_type) ? $current_screen->post_type : '';
			// nonce verification is not required here because we are not using the nonce here.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$post_status = (isset($_GET['post_status']) && 'trash' === sanitize_text_field(wp_unslash($_GET['post_status']))) ? 'trash' : 'publish';
			$all_translated_post_count = 0;
			$list_html = '';
			if (count($pll_languages) > 1) {
				echo "<div class='atfp_subsubsub' style='display:none; clear:both;'>
					<ul class='subsubsub atfp_subsubsub_list'>";
				foreach ($pll_languages as $lang) {

					$flag = isset($lang->flag) ? $lang->flag : '';
					$language_slug = isset($lang->slug) ? $lang->slug : '';
					$current_class = $pll_active_languages && $pll_active_languages == $language_slug ? 'current' : '';
					$translated_post_count = pll_count_posts($language_slug, array('post_type' => $post_type, 'post_status' => $post_status));

					if ('publish' === $post_status) {
						$draft_post_count = pll_count_posts($language_slug, array('post_type' => $post_type, 'post_status' => 'draft'));
						$translated_post_count += $draft_post_count;

						$pending_post_count = pll_count_posts($language_slug, array('post_type' => $post_type, 'post_status' => 'pending'));
						$translated_post_count += $pending_post_count;
					}

					$all_translated_post_count += $translated_post_count;
					$list_html .= "<li class='atfp_pll_lang_" . esc_attr($language_slug) . "'><a href='edit.php?post_type=" . esc_attr($post_type) . "&lang=" . esc_attr($language_slug) . "' class='" . esc_attr($current_class) . "'>" . esc_html(wp_kses($lang->name, array())) . " <span class='count'>(" . esc_html($translated_post_count) . ")</span></a>" . ($index < $total_languages - 1 ? ' |&nbsp;' : '') . "</li>";
					$index++;
				}

				echo "<li class='atfp_pll_lang_all'><a href='edit.php?post_type=" . esc_attr($post_type) . "&lang=all" . "' class=''>All Languages<span class='count'>(" . esc_html($all_translated_post_count) . ")</span></a> |&nbsp;</li>";

				$allowed = [
					'ul'   => ['class' => true],
					'ol'   => ['class' => true],
					'li'   => ['class' => true],
					'a'    => ['href' => true, 'title' => true, 'target' => true, 'rel' => true],
					'span' => ['class' => true, 'aria-hidden' => true],
					'strong' => [],
					'em'     => [],
				];

				echo wp_kses((string) $list_html, $allowed);
				echo "</ul>
				</div>";
			}

			return $views;
		}

		public function atfp_load_files()
		{
			if (!class_exists('Atfp_Dashboard')) {
				require_once ATFP_DIR_PATH . 'admin/cpt_dashboard/cpt_dashboard.php';
				new Atfp_Dashboard();
			}

			require_once ATFP_DIR_PATH . '/helper/class-atfp-helper.php';
			require_once ATFP_DIR_PATH . 'admin/atfp-menu-pages/class-atfp-custom-block-post.php';
			require_once ATFP_DIR_PATH . 'includes/re-translate/class-atfp-re-translation.php';
			require_once ATFP_DIR_PATH . 'includes/class-atfp-register-backend-assets.php';
			require_once ATFP_DIR_PATH . '/includes/bulk-translation/class-atfp-sync-post.php';
			require_once ATFP_DIR_PATH . '/includes/bulk-translation/class-atfp-posts-clone.php';
			require_once ATFP_DIR_PATH . '/includes/bulk-translation/class-atfp-bulk-translation.php';
			require_once ATFP_DIR_PATH . 'includes/elementor-translate/class-atfp-elementor-translate.php';
			require_once ATFP_DIR_PATH . 'includes/menu-sync/class-atfp-menu-sync-promo.php';
			if ( class_exists( 'ATFP_Menu_Sync_Promo' ) ) {
				ATFP_Menu_Sync_Promo::get_instance();
			}
			require_once ATFP_DIR_PATH . 'helper/class-atfp-register-route.php';
			require_once ATFP_DIR_PATH . 'helper/class-atfp-sanitized-content.php';



			new ATFP_Register_Route('atfp-translate');
		}

		/**
		 * Load the background translation layer (tables, engine, queue).
		 *
		 * It runs on `plugins_loaded` priority 0, after every plugin file was included and before Polylang reads the
		 * `pll_context` filter (priority 1). When AutoPoly Pro is loaded it has the same
		 * classes (a full version of them), so the free plugin leaves them to Pro: two sets of classes with one name would
		 * give Pro the smaller copy of the free plugin for as long as both are active, for example while Pro is being activated.
		 *
		 * @return void
		 */
		public static function atfp_load_background() {
			if ( defined( 'ATFPP_V' ) ) {
				return;
			}

			require_once ATFP_DIR_PATH . 'includes/background/class-atfpp-bg-loader.php';
			ATFPP_BG_Loader::boot();
		}

		public function atfp_admin_notice()
		{
			// Check Polylang plugin is installed and active
			global $polylang;
			$atfp_polylang = $polylang;
			if (!isset($atfp_polylang) && is_admin()) {
				$this->atfp_plugin_required_admin_notice();
			}
		}

		public function atfp_language_switcher_admin_notice(){
			if ( is_plugin_active('duplicate-content-addon-for-polylang/duplicate-content-addon-for-polylang.php')){
				return;
			}
			if ( get_option( 'dupcap-lsdp-notice' ) !== 'yes' || get_option( 'dupcap-lsdp-sidebar-notice' ) !== 'yes' ) {
				require_once ATFP_DIR_PATH . '/admin/notice/atfp-notice.php';
			}
		}

		public function atfp_admin_init(){
			// Check Polylang plugin is installed and active
			global $polylang;
			$atfp_polylang = $polylang;

			if (isset($atfp_polylang) && is_admin()) {
				require_once ATFP_DIR_PATH . '/helper/class-atfp-ajax-handler.php';
				if (class_exists('ATFP_Ajax_Handler')) {
					ATFP_Ajax_Handler::get_instance();
				}

				add_action('add_meta_boxes', array($this, 'atfp_shortcode_metabox'));
				add_action('media_buttons', array($this, 'atfp_classic_editor_button'));

				if (class_exists('ATFP_Bulk_Translation')) {
					ATFP_Bulk_Translation::get_instance();
				}

				$this->atfp_register_backend_assets();

				$this->atfp_initialize_elementor_translation();
			}
		}

		/**
		 * Whether Polylang free or Pro is available.
		 *
		 * @return bool
		 */
		public static function is_polylang_available() {
			if ( function_exists( 'PLL' ) || function_exists( 'pll_languages_list' ) || defined( 'POLYLANG_VERSION' ) ) {
				return true;
			}

			global $polylang;
			return isset( $polylang );
		}

		/**
		 * Register CPFM review ask and usage-feedback notice.
		 *
		 * @return void
		 */
		public function register_cpfm_notices() {
			if ( ! is_admin() || ! self::is_polylang_available() ) {
				return;
			}

			static $registered = false;
			if ( $registered ) {
				return;
			}
			$registered = true;

			$loader = ATFP_DIR_PATH . 'admin/cpfm-feedback/class-cpfm-loader.php';
			if ( ! file_exists( $loader ) ) {
				return;
			}

			require_once $loader;
			if ( class_exists( 'CPFM_Loader' ) ) {
				CPFM_Loader::load();
			}

			$name = defined( 'ATFP_PLUGIN_NAME' ) ? ATFP_PLUGIN_NAME : 'AutoPoly - AI Translation For Polylang';
			$page = 'polylang-atfp-dashboard';

			$dashboard_screens = array(
				'mlang_page_' . $page,
				'tools_page_' . $page,
				'languages_page_' . $page,
			);

			if ( class_exists( 'CPFM_Review' ) ) {
				CPFM_Review::cpfm_register(
					array(
						'id'          => 'atfp',
						'plugin_file' => ATFP_FILE,
						'plugin_name' => $name,
						'review_url'  => 'https://wordpress.org/support/plugin/automatic-translations-for-polylang/reviews/#new-post',
						'capability'  => 'activate_plugins',
						'quiet_days'  => 0,
						'own_screens' => $dashboard_screens,
						'trigger'     => array(
							'type'  => 'install_age',
							'hours' => 24,
						),
						'notice'      => array(
							'enabled'        => true,
							'template'       => 'two_step',
							'screens'        => array( 'plugins' ),
							'inline_screens' => array(),
							'defer_screens'  => array(),
						),
						'row'         => array( 'enabled' => true ),
						'legacy'      => array(
							'done_options'  => array(
								'atfp-ratingDiv' => array( 'yes', 'done', 'dismissed' ),
							),
							'install_dates' => array( 'atfp-installDate', 'atfp-install-date' ),
							'mirror_write'  => array( 'atfp-ratingDiv' => 'yes' ),
						),
						'i18n'        => array(
							'like_question' => sprintf(
								/* translators: %s: plugin name. */
								__( 'Do you like the %s plugin?', 'automatic-translations-for-polylang' ),
								$name
							),
							'yes_button'    => __( 'Yes, I like it', 'automatic-translations-for-polylang' ),
							'dismiss_link'  => __( 'Not good, dismiss', 'automatic-translations-for-polylang' ),
							'later_link'    => __( 'Ask me later', 'automatic-translations-for-polylang' ),
							'thanks_line'   => __( 'That is great to hear! A quick review on WordPress.org would really help us.', 'automatic-translations-for-polylang' ),
							'submit_button' => __( 'Submit review', 'automatic-translations-for-polylang' ),
							'no_link'       => __( 'I do not like it, dismiss', 'automatic-translations-for-polylang' ),
							'row_question'  => __( 'Do you like this plugin?', 'automatic-translations-for-polylang' ),
							'inline_title'  => sprintf(
								/* translators: %s: plugin name. */
								__( 'Enjoying %s?', 'automatic-translations-for-polylang' ),
								$name
							),
							'inline_text'   => __( 'A short review helps other site owners find it.', 'automatic-translations-for-polylang' ),
							'close_label'   => __( 'Close', 'automatic-translations-for-polylang' ),
						),
					)
				);
			}

			if ( class_exists( 'CPFM_Deactivation_Feedback' ) ) {
				CPFM_Deactivation_Feedback::cpfm_register(
					array(
						'id'                     => 'atfp',
						'slug'                   => 'automatic-translations-for-polylang',
						'plugin_name'            => $name,
						'version'                => defined( 'ATFP_V' ) ? ATFP_V : '',
						'api'                    => defined( 'ATFP_FEEDBACK_API' ) ? ATFP_FEEDBACK_API : 'https://feedback.coolplugins.net/',
						'site_key'               => 'atfp',
						'install_date_option'    => 'atfp-installDate',
						'initial_version_option' => 'atfp_initial_save_version',
						'onboarding_data'        => 'atfp_cpfm_onboarding_data',
						'reasons'                => array(
							'not_working'  => array(
								'title'       => __( "The plugin isn't working", 'automatic-translations-for-polylang' ),
								'placeholder' => __( 'Which problem did you run into? We read every reply.', 'automatic-translations-for-polylang' ),
							),
							'not_expected' => array(
								'title'       => __( "It didn't do what I expected", 'automatic-translations-for-polylang' ),
								'placeholder' => __( 'What were you hoping it would do?', 'automatic-translations-for-polylang' ),
							),
							'found_better' => array(
								'title'       => __( 'I found a better plugin', 'automatic-translations-for-polylang' ),
								'placeholder' => __( 'Mind sharing which one?', 'automatic-translations-for-polylang' ),
							),
							'temporary'    => array(
								'title'       => __( "It's a temporary deactivation", 'automatic-translations-for-polylang' ),
								'placeholder' => '',
							),
							'other'        => array(
								'title'       => __( 'Another reason', 'automatic-translations-for-polylang' ),
								'placeholder' => __( 'Please tell us more', 'automatic-translations-for-polylang' ),
							),
						),
						'i18n'                   => array(
							'title'        => __( 'Before you go…', 'automatic-translations-for-polylang' ),
							/* translators: %s: plugin name (bold). */
							'intro'        => __( 'What made you deactivate %s? Your answer helps us fix it.', 'automatic-translations-for-polylang' ),
							'submit'       => __( 'Submit & Deactivate', 'automatic-translations-for-polylang' ),
							'skip'         => __( 'Skip & Deactivate', 'automatic-translations-for-polylang' ),
							'deactivating' => __( 'Deactivating…', 'automatic-translations-for-polylang' ),
							'pick_reason'  => __( 'Please choose a reason.', 'automatic-translations-for-polylang' ),
							'close_label'  => __( 'Close', 'automatic-translations-for-polylang' ),
							/* translators: %s: company name. */
							'byline'       => __( 'A plugin by %s', 'automatic-translations-for-polylang' ),
							'consent'      => __( 'Submitting shares your reason plus your site URL, admin email and basic environment details (PHP, WordPress, active plugins). Skip & Deactivate sends nothing.', 'automatic-translations-for-polylang' ),
						),
					)
				);

			}

			// Register the "Help Improve Plugins" opt-in popup via CPFM_Feedback_Notice.
			if ( class_exists( 'CPFM_Feedback_Notice' ) ) {
				CPFM_Feedback_Notice::cpfm_register_notice(
					'cool_translations',
					array(
						'title'          => __( 'Translation Plugins by Cool Plugins', 'automatic-translations-for-polylang' ),
						'message'        => __( 'Help us make this plugin more compatible with your site by sharing non-sensitive site data.', 'automatic-translations-for-polylang' ),
						'plugin_name'    => 'atfp',
						'pages'          => array( $page ),
						'always_show_on' => array( $page ),
						'i18n'           => array(
							'panel_title' => __( 'Help Improve Plugins', 'automatic-translations-for-polylang' ),
							'yes_label'   => __( "Yes, it's OK", 'automatic-translations-for-polylang' ),
							'no_label'    => __( 'No, Thanks', 'automatic-translations-for-polylang' ),
							'more_info'   => __( 'More info', 'automatic-translations-for-polylang' ),
						),
					)
				);

				// Schedule cron when user opts in.
				add_action(
					'cpfm_after_opt_in_atfp',
					function () {
						update_option( 'atfp_feedback_opt_in', 'yes' );
						if ( class_exists( 'CPFM_Usage_Cron' ) ) {
							CPFM_Usage_Cron::cpfm_schedule_event( 'atfp_extra_data_update' );
						}
					}
				);

				// Clear cron when user opts out.
				add_action(
					'cpfm_after_opt_out_atfp',
					function () {
						update_option( 'atfp_feedback_opt_in', 'no' );
						wp_clear_scheduled_hook( 'atfp_extra_data_update' );
					}
				);
			}

			add_action(
				'admin_notices',
				static function () {
					$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
					if ( ! $screen || empty( $screen->id ) ) {
						return;
					}
					$slug = 'polylang-atfp-dashboard';
					if ( false === strpos( (string) $screen->id, $slug ) ) {
						return;
					}
					if ( class_exists( 'CPFM_Review_Notice' ) ) {
						remove_action( 'admin_notices', array( 'CPFM_Review_Notice', 'cpfm_maybe_render' ), 10 );
					}
				},
				0
			);
		}

		/**
		 * Boot and register the CPFM usage cron.
		 *
		 * @return void
		 */
		public function init_cpfm_cron() {
			$cron_file = ATFP_DIR_PATH . 'admin/cpfm-feedback/cron/class-cron.php';
			if ( file_exists( $cron_file ) ) {
				require_once $cron_file;
			}
			$env_file = ATFP_DIR_PATH . 'admin/cpfm-feedback/class-cpfm-environment.php';
			if ( file_exists( $env_file ) ) {
				require_once $env_file;
			}

			if ( class_exists( 'CPFM_Usage_Cron' ) ) {
				$name = defined( 'ATFP_PLUGIN_NAME' ) ? ATFP_PLUGIN_NAME : 'AutoPoly - AI Translation For Polylang';
				CPFM_Usage_Cron::cpfm_register(
					array(
						'id'                      => 'atfp',
						'plugin_name'             => $name,
						'version'                 => defined( 'ATFP_V' ) ? ATFP_V : '',
						'api'                     => defined( 'ATFP_FEEDBACK_API' ) ? ATFP_FEEDBACK_API : 'https://feedback.coolplugins.net/',
						'cron_hook'               => 'atfp_extra_data_update',
						'consent_override_option' => 'atfp_feedback_opt_in',
						'consent_master_option'   => 'cpfm_opt_in_choice_cool_translations',
						'install_date_option'     => 'atfp-installDate',
						'initial_version_option'  => 'atfp_initial_save_version',
						'site_key'                => 'atfp',
						'onboarding_data'         => 'atfp_cpfm_onboarding_data',
					)
				);

				// Family consent may already exist (sibling installed first); inherit + schedule.
				$atfp_opt_in = get_option( 'atfp_feedback_opt_in' );
				if ( ! in_array( $atfp_opt_in, array( 'yes', 'no' ), true )
					&& 'yes' === get_option( 'cpfm_opt_in_choice_cool_translations' ) ) {
					update_option( 'atfp_feedback_opt_in', 'yes' );
					$atfp_opt_in = 'yes';
				}
				// Cron is scheduled only on plugin activation or explicit
			// user opt-in (cpfm_after_opt_in_atfp hook).  Removed the
			// every-page-load re-schedule that caused the cron to
			// reappear immediately after manual deletion.
			}

			// Supply the statistics and settings through the CPFM onboarding_data option (usage cron and deactivation feedback).
			add_filter( 'pre_option_atfp_cpfm_onboarding_data', array( $this, 'supply_cpfm_onboarding_data' ) );
		}

		/**
		 * Supply the AutoPoly translation statistics and settings as CPFM onboarding data.
		 *
		 * CPFM reads the registered onboarding option only while it sends the usage payload of the cron, or the answer
		 * of the deactivation form. The value is built here, at send time, and nothing is stored in the database.
		 *
		 * @param mixed $pre Short-circuit value from earlier pre_option filters.
		 * @return mixed The payload while the usage cron or the deactivation form sends, otherwise $pre.
		 */
		public function supply_cpfm_onboarding_data( $pre ) {
			if ( ! doing_action( 'atfp_extra_data_update' ) && ! doing_action( 'wp_ajax_cpfm_deactivation_feedback' ) ) {
				return $pre;
			}

			$data = array();

			// The stats of the old flow stay in the database but are not sent.
			if ( class_exists( 'CPT_Translation_Stats' ) ) {
				$stats = CPT_Translation_Stats::get_shareable_stats( 'atfp' );

				if ( ! empty( $stats ) ) {
					$data['translation_stats'] = $stats;
				}
			}

			$bulk_post_status = get_option( 'atfp_bulk_post_status', 'draft' );

			if ( ! in_array( $bulk_post_status, array( 'publish', 'draft' ), true ) ) {
				$bulk_post_status = 'draft';
			}

			$data['plugin_settings'] = array(
				'bulk_post_status' => $bulk_post_status,
			);

			return $data;
		}

		/**
		 * Display admin notice for required plugin activation.
		 *
		 * @return void
		 */
		function atfp_plugin_required_admin_notice()
		{
			if (current_user_can('activate_plugins')) {
				$url         = 'plugin-install.php?tab=plugin-information&plugin=polylang&TB_iframe=true';
				$title       = 'Polylang';
				$plugin_info = get_plugin_data(__FILE__, true, true);
				echo '<div class="error"><p>' .
					sprintf(
						// translators: 1: Plugin Name, 2: Plugin URL
						esc_html__(
							'In order to use %1$s plugin, please install and activate the latest version  of %2$s',
							'automatic-translations-for-polylang'
						),
						wp_kses('<strong>' . esc_html($plugin_info['Name']) . '</strong>', 'strong'),
						wp_kses('<a href="' . esc_url($url) . '" class="thickbox" title="' . esc_attr($title) . '">' . esc_html($title) . '</a>', 'a')
					) . '.</p></div>';
			}
		}

		/**
		 * Register backend assets for Automatic Translation for Polylang plugin.
		 *
		 * @return void
		 */
		function atfp_register_backend_assets()
		{
			if (class_exists('ATFP_Register_Backend_Assets')) {
				ATFP_Register_Backend_Assets::get_instance();
			}
		}

		/**
		 * Initialize Elementor Translation.
		 *
		 * @return void
		 */
		function atfp_initialize_elementor_translation()
		{
			if (class_exists('ATFP_Elementor_Translate')) {
				ATFP_Elementor_Translate::get_instance();
			}
		}

		/**
		 * Register and display the automatic translation metabox.
		 */
		function atfp_shortcode_metabox()
		{
			if (
				isset($_GET['from_post'], $_GET['new_lang'], $_GET['_wpnonce']) &&
				wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'new-post-translation')
			) {
				$post_id = isset($_GET['from_post']) ? absint($_GET['from_post']) : 0;

				if (0 === $post_id) {
					return;
				}

				$editor = '';
				if ('builder' === get_post_meta($post_id, '_elementor_edit_mode', true)) {
					$editor = 'Elementor';
				}
				if ('on' === get_post_meta($post_id, '_et_pb_use_builder', true)) {
					$editor = 'Divi';
				}

				if (!function_exists('get_current_screen')) {
					return;
				}

				$current_screen = get_current_screen();
				if (method_exists($current_screen, 'is_block_editor') && $current_screen->is_block_editor() && ! in_array($editor, array('Elementor', 'Divi'), true)) {
					if ('post-new.php' === $GLOBALS['pagenow'] && isset($_GET['from_post'], $_GET['new_lang'])) {
						global $post;

						if (! ($post instanceof WP_Post)) {
							return;
						}

						if (! function_exists('PLL') || ! PLL()->model->is_translated_post_type($post->post_type)) {
							return;
						}
						add_meta_box('atfp-meta-box', __('Automatic Translate', 'automatic-translations-for-polylang'), array($this, 'atfp_translate_button_new_post'), null, 'side', 'high');
					}
				}
			} else {
				global $post;

				if (!$post instanceof WP_Post || !isset($post->ID)) {
					return;
				}

				if (!class_exists('ATFPP_Re_Translation')) {
					return;
				}

				$old_untranslated_post = ATFPP_Re_Translation::is_old_untranslated_post($post->ID);
				if ($old_untranslated_post) {
					$source_language = pll_get_post_language($post->ID, 'name');
					$target_language = pll_get_post_language($old_untranslated_post, 'name');
					// $this->render_translate_button($source_language, $target_language, true);

					add_meta_box('atfp-meta-box', __('Automatic Translate', 'automatic-translations-for-polylang'),  function () use ($source_language, $target_language) {
						$this->render_translate_button($source_language, $target_language, true);
					}, null, 'side', 'high');
					return;
				}

				if (!ATFPP_Re_Translation::retranslation_status($post->ID)) {
					return;
				}

				if (!function_exists('get_current_screen')) {
					return;
				}

				$editor = '';
				if ('builder' === get_post_meta($post->ID, '_elementor_edit_mode', true)) {
					$editor = 'Elementor';
				}
				if ('on' === get_post_meta($post->ID, '_et_pb_use_builder', true)) {
					$editor = 'Divi';
				}

				$current_screen = get_current_screen();
				if (method_exists($current_screen, 'is_block_editor') && $current_screen->is_block_editor() && ! in_array($editor, array('Elementor', 'Divi'), true)) {
					add_meta_box('atfp-meta-box', __('Automatic Translate', 'automatic-translations-for-polylang'), array($this, 'atfp_retranslation_text'), null, 'side', 'high');
				}
			}
		}

		public function atfp_classic_editor_button()
		{
			global $post;

			if (!isset($post) || !isset($post->ID)) {
				return;
			}

			$current_screen = get_current_screen();

			if (isset($current_screen) && isset($current_screen->id) && $current_screen->id === 'edit-page') {
				return;
			}

			if (method_exists($current_screen, 'is_block_editor') && !$current_screen->is_block_editor()) {
				if (
					isset($_GET['from_post'], $_GET['new_lang'], $_GET['_wpnonce']) &&
					wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'new-post-translation')
				) {
					$this->atfp_translate_button_new_post(false);
				} else {
					$re_translation_status = ATFPP_Re_Translation::retranslation_status($post->ID);

					if ($re_translation_status) {
						$this->atfp_retranslation_text(false);
					}
				}
			}
		}

		public function atfp_retranslation_text($desc = true)
		{
		?>
			<a href="#" class="button button-primary" id="atfp-retranslate-button" value="<?php echo esc_attr__('Re-Translate', 'automatic-translations-for-polylang'); ?>" readonly><?php echo esc_html__('Re-Translate', 'automatic-translations-for-polylang'); ?></a>
			<?php if ($desc) { ?>
				<br><br>
				<p style="margin-bottom: .5rem;"><?php echo esc_html__('Re-Translate the page content for updating changes.', 'automatic-translations-for-polylang'); ?></p>
			<?php
			}
		}

		/**
		 * Display the automatic translation metabox button.
		 */
		public function atfp_translate_button_new_post($desc = true)
		{
			if (
				isset($_GET['_wpnonce']) &&
				wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'new-post-translation')
			) {
				$target_language = '';
				$source_language = isset($_GET['from_post']) ? pll_get_post_language(absint($_GET['from_post']), 'name') : '';
				if (function_exists('PLL')) {
					$target_code = isset($_GET['new_lang']) ? sanitize_key($_GET['new_lang']) : '';
					$languages   = PLL()->model->get_languages_list();
					foreach ($languages as $lang) {
						if ($lang->slug === $target_code) {
							$target_language = $lang->name;
						}
					}
				}
				$this->render_translate_button($source_language, $target_language, $desc);
			}
		}

		private function render_translate_button($source_language, $target_language, $desc = true)
		{
			?>
			<a href="#" class="button button-primary" id="atfp-translate-button"><?php echo esc_html__('Translate Page', 'automatic-translations-for-polylang'); ?></a>
			<?php if ($desc) { ?>
				<br><br>
				<p style="margin-bottom: .5rem;"><?php
													// translators: 1: Source language, 2: Target language
													echo esc_html(sprintf(__('Translate or duplicate content from %1$s to %2$s', 'automatic-translations-for-polylang'), $source_language, $target_language)); ?></p>
<?php
			}
		}

		/*
		|----------------------------------------------------------------------------
		| Run when activate plugin.
		|----------------------------------------------------------------------------
		*/
		public static function atfp_activate()
		{
			self::atfp_translation_string_migration();
			// The activation runs after plugins_loaded, so the background layer is loaded here. With Pro loaded these are the classes of Pro.
			self::atfp_load_background();
			ATFPP_BG_Schema::install();
			ATFPP_Scheduler::maybe_schedule_prune();

			// Move the old statistics to the shared statistics now, so the first screen already shows them.
			if ( class_exists( 'Atfp_Dashboard' ) ) {
				Atfp_Dashboard::maybe_migrate();
			}

			update_option('atfp-v', ATFP_V);
			update_option('atfp-type', 'FREE');

			// Write once — this value is hashed into the feedback site_id; overwriting
			// on every activate creates duplicate Activated/Deactivated rows.
			if ( ! get_option( 'atfp-installDate' ) ) {
				add_option( 'atfp-installDate', gmdate( 'Y-m-d h:i:s' ), '', false );
			}

			if (!get_option('atfp-install-date')) {
				add_option('atfp-install-date', gmdate('Y-m-d h:i:s'));
			}

			if ( false === get_option( 'atfp-ratingDiv', false ) ) {
				add_option( 'atfp-ratingDiv', 'no', '', false );
			}

			if (!get_option('atfp_initial_save_version')) {
				add_option('atfp_initial_save_version', ATFP_V);
			}

			$get_opt_in = get_option('atfp_feedback_opt_in');

			if ($get_opt_in === 'yes') {
				$cron_file = ATFP_DIR_PATH . 'admin/cpfm-feedback/cron/class-cron.php';
				if ( file_exists( $cron_file ) ) {
					require_once $cron_file;
				}
				if ( class_exists( 'CPFM_Usage_Cron' ) ) {
					CPFM_Usage_Cron::cpfm_schedule_event( 'atfp_extra_data_update' );
				} elseif ( ! wp_next_scheduled( 'atfp_extra_data_update' ) ) {
					wp_schedule_event( time(), 'every_30_days', 'atfp_extra_data_update' );
				}
			}
		}

		/*
		|----------------------------------------------------------------------------
		| Run when de-activate plugin.
		|----------------------------------------------------------------------------
		*/
		public static function atfp_deactivate()
		{
			wp_clear_scheduled_hook('atfp_extra_data_update');

			// With Pro loaded the scheduler is the one of Pro, and its events are not ours to remove.
			if ( ! defined( 'ATFPP_V' ) && class_exists( 'ATFPP_Scheduler' ) ) {
				ATFPP_Scheduler::unschedule_all();
			}
		}
	}
}

// AutoPoly is our plugin name and it is used to call the plugin instance
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
function ATFP_AutoPoly()
{
	return AutoPoly::get_instance();
}

// AutoPoly is our plugin name and it is used to call the plugin instance
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
$ATFP_AutoPoly = ATFP_AutoPoly();

// Register Toolkit Hub as early as file load so a newer copy boots before
// older siblings that still require the class on plugins_loaded 10/20.
if ( is_admin() && defined( 'ATFP_DIR_PATH' ) ) {
	$tfp_hub_load = ATFP_DIR_PATH . 'admin/toolkit-hub/load-tfp-toolkit-hub.php';
	if ( file_exists( $tfp_hub_load ) ) {
		require_once $tfp_hub_load;
		tfp_toolkit_hub_register(
			'1.0.2',
			ATFP_DIR_PATH . 'admin/toolkit-hub/class-tfp-toolkit-hub.php',
			array(
				'text_domain' => 'automatic-translations-for-polylang',
				'support_url' => 'https://wordpress.org/support/plugin/automatic-translations-for-polylang/',
				'docs_url'    => 'https://docs.coolplugins.net/plugin/ai-translation-for-polylang/?utm_source=atfp_plugin&utm_medium=inside&utm_campaign=docs&utm_content=toolkit_hub_header',
			)
		);
	}
}
