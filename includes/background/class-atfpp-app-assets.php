<?php
/**
 * The scripts of the translation popup of the editor.
 *
 * @package ATFPP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ATFPP_App_Assets' ) ) {
	/**
	 * Puts the app bundle, the stylesheet of the popup and its config on an editor screen. The code that decides whether a page
	 * is offered a translation asks this class first; the methods return `true` when the popup was loaded.
	 */
	final class ATFPP_App_Assets {

		/**
		 * The builders of a source page that the popup translates, by the editor that is open. A page of another builder has no automatic translation.
		 */
		const EDITOR_BUILDERS = array(
			'gutenberg' => array( ATFPP_Editor_Detector::BLOCK, ATFPP_Editor_Detector::CLASSIC ),
			'elementor' => array( ATFPP_Editor_Detector::ELEMENTOR ),
		);

		/**
		 * The page of AutoPoly Pro and the page of its documentation that the popup points to.
		 */
		const PRO_URL  = 'https://coolplugins.net/product/autopoly-ai-translation-for-polylang/';
		const DOCS_URL = 'https://docs.coolplugins.net/doc/retranslate-wordpress-pages/';

		/**
		 * Load the popup into the block editor.
		 *
		 * @param int    $post_id     The page that is open (the translation).
		 * @param int    $source_id   The source page.
		 * @param string $target_lang The language slug of the open page.
		 * @param bool   $ask         Whether the question "Translate Now" is shown when the page opens.
		 * @return bool Whether the popup was loaded. False: the page is not offered an automatic translation.
		 */
		public static function enqueue_block_editor( $post_id, $source_id, $target_lang, $ask ) {
			return self::enqueue( 'gutenberg', $post_id, $source_id, $target_lang, $ask );
		}

		/**
		 * Load the popup into the Elementor editor.
		 *
		 * @param int    $post_id     The page that is open (the translation).
		 * @param int    $source_id   The source page.
		 * @param string $target_lang The language slug of the open page.
		 * @return bool Whether the popup was loaded. False: the page is not offered an automatic translation.
		 */
		public static function enqueue_elementor_editor( $post_id, $source_id, $target_lang ) {
			return self::enqueue( 'elementor', $post_id, $source_id, $target_lang, false );
		}

		/**
		 * Whether the popup takes this page in this editor. Nothing is loaded here.
		 *
		 * @param string $editor      `gutenberg` or `elementor`.
		 * @param int    $post_id     The page that is open (the translation).
		 * @param int    $source_id   The source page.
		 * @param string $target_lang The language slug of the open page.
		 * @return bool
		 */
		public static function takes( $editor, $post_id, $source_id, $target_lang ) {
			return (int) $post_id > 0
				&& (int) $source_id > 0
				&& '' !== (string) $target_lang
				&& function_exists( 'PLL' )
				&& isset( self::EDITOR_BUILDERS[ $editor ] )
				&& in_array( ATFPP_Editor_Detector::detect( (int) $source_id ), self::EDITOR_BUILDERS[ $editor ], true )
				&& is_readable( ATFP_DIR_PATH . 'assets/app/index.asset.php' );
		}

		/**
		 * Tell the user, on the screen of a new translation, that the source page has no automatic translation: it is built with a page
		 * builder that AutoPoly does not support. The page opens as it is and can be translated by hand.
		 *
		 * @param int $source_id The source page.
		 * @return void
		 */
		public static function unsupported_notice( $source_id ) {
			$builder = ATFPP_Editor_Detector::detect( (int) $source_id );

			if ( in_array( $builder, array( ATFPP_Editor_Detector::BLOCK, ATFPP_Editor_Detector::CLASSIC, ATFPP_Editor_Detector::ELEMENTOR ), true ) ) {
				return;
			}

			$name = ucwords( str_replace( '_', ' ', (string) $builder ) );

			$message = sprintf(
				/* translators: %s: name of a page builder, for example Bricks. */
				__( 'AutoPoly cannot translate this page automatically: the page it is copied from is built with %s, which AutoPoly does not support yet. You can translate this page by hand.', 'automatic-translations-for-polylang' ),
				$name
			);

			add_action(
				'admin_notices',
				static function () use ( $message ) {
					printf( '<div class="notice notice-warning"><p>%s</p></div>', esc_html( $message ) );
				}
			);
		}

		/**
		 * Load the popup into an editor screen.
		 *
		 * @param string $editor     `gutenberg` or `elementor`: the loader that Update Content uses.
		 * @param int    $post_id    The page that is open (the translation).
		 * @param int    $source_id  The source page.
		 * @param string $target_lang The language slug of the open page.
		 * @param bool   $ask        Whether the question "Translate Now" is shown when the page opens.
		 * @return bool Whether the popup was loaded.
		 */
		private static function enqueue( $editor, $post_id, $source_id, $target_lang, $ask ) {
			$post_id   = (int) $post_id;
			$source_id = (int) $source_id;

			if ( ! self::takes( $editor, $post_id, $source_id, (string) $target_lang ) ) {
				return false;
			}

			$asset = include ATFP_DIR_PATH . 'assets/app/index.asset.php';

			wp_enqueue_style( 'atfp-automatic-translate-custom', ATFP_URL . 'assets/css/atfp-custom.min.css', array(), ATFP_V );
			wp_enqueue_script( 'atfp-app', ATFP_URL . 'assets/app/index.js', $asset['dependencies'], $asset['version'], true );
			wp_set_script_translations( 'atfp-app', 'automatic-translations-for-polylang', ATFP_DIR_PATH . 'languages' );
			wp_add_inline_script( 'atfp-app', 'window.atfppApp = ' . wp_json_encode( self::config( $editor, $post_id, $source_id, (string) $target_lang, (bool) $ask ) ) . ';', 'before' );

			return true;
		}

		/**
		 * What the popup needs to open (see `open()` in src/app/popup/index.js).
		 *
		 * @param string $editor      `gutenberg` or `elementor`.
		 * @param int    $post_id     The open page.
		 * @param int    $source_id   The source page.
		 * @param string $target_lang The language slug of the open page.
		 * @param bool   $ask         Whether the question "Translate Now" is shown when the page opens.
		 * @return array
		 */
		private static function config( $editor, $post_id, $source_id, $target_lang, $ask ) {
			$languages = array();

			foreach ( PLL()->model->get_languages_list() as $language ) {
				$languages[ $language->slug ] = array(
					'name'   => $language->name,
					'locale' => $language->locale,
				);
			}

			$active = array_values(
				array_filter(
					(array) ATFP_Helper::get_active_providers(),
					static function ( $provider ) {
						return in_array( $provider, ATFP_Helper::get_supported_providers(), true );
					}
				)
			);

			$utm  = class_exists( 'ATFP_Helper' ) ? ATFP_Helper::utm_source_text() : 'utm_source=atfp_plugin';
			$data = ATFP_Helper::get_translation_data();
			$docs = self::DOCS_URL . '?' . sanitize_text_field( $utm ) . '&utm_medium=inside&utm_campaign=docs&utm_content=popup_' . ( 'elementor' === $editor ? 'elementor_' : '' ) . 'retranslation';

			return array(
				'restUrl'         => esc_url_raw( rest_url( ATFPP_Queue_REST::REST_NAMESPACE . '/' ) ),
				'nonce'           => wp_create_nonce( 'wp_rest' ),
				'adminUrl'        => admin_url(),
				'imageUrl'        => ATFP_URL . 'assets/images/',
				'targetId'        => $post_id,
				'sourceId'        => $source_id,
				'sourceLang'      => (string) pll_get_post_language( $source_id, 'slug' ),
				'targetLang'      => $target_lang,
				'languages'       => $languages,
				'activeProviders' => $active,
				'defaultProvider' => (string) ATFP_Helper::get_default_provider(),
				'docsUtm'         => sanitize_text_field( $utm ),
				'proUrl'          => esc_url_raw( self::PRO_URL . '?' . sanitize_text_field( $utm ) . '&utm_medium=inside&utm_campaign=get_pro&utm_content=popup_' ),
				'reTranslateUrl'  => esc_url_raw( $docs ),
				'characters'      => is_array( $data ) && isset( $data['total_character_count'] ) ? absint( $data['total_character_count'] ) : 0,
				'editor'          => 'elementor' === $editor ? 'elementor' : 'gutenberg',
				'postType'        => (string) get_post_type( $post_id ),
				// Elementor has the question on the screen before it (the confirm box), so its editor has none of its own.
				'ask'             => 'gutenberg' === $editor && $ask,
			);
		}
	}
}
