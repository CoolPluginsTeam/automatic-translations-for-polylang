<?php
/**
 * Custom post type that stores the custom block translation rules.
 *
 * @package ATFP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ATFP_Custom_Block_Post' ) ) {
	/**
	 * Class ATFP_Custom_Block_Post
	 *
	 * This class handles the custom block post type for the AutoPoly - AI Translation For Polylang plugin.
	 * It manages the registration of the custom post type, adds submenu pages under the Polylang menu,
	 * and handles post save actions.
	 *
	 * @package ATFP
	 */
	class ATFP_Custom_Block_Post {
		/**
		 * Singleton instance.
		 *
		 * @var Atfp_Custom_Block_Post
		 */
		private static $instance = null;

		/**
		 * Constructor.
		 */
		private function __construct() {
			add_action( 'init', array( $this, 'register_custom_post_type' ) );
			add_action( 'save_post', array( $this, 'on_save_post' ), 10, 3 );
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
		}

		/**
		 * Enqueue scripts.
		 *
		 * @param string $hook The hook suffix of the current admin page.
		 *
		 * @return void
		 */
		public function enqueue_scripts( $hook ) {
			$current_screen = get_current_screen();
			if ( is_object( $current_screen ) && 'atfp_add_blocks' === $current_screen->post_type && 'post.php' === $hook && $current_screen->is_block_editor ) {
				wp_enqueue_script( 'atfp-add-new-block', ATFP_URL . 'assets/js/atfp-add-new-block.min.js', array( 'jquery', 'wp-data', 'wp-element' ), ATFP_V, true );
				wp_enqueue_style( 'atfp-supported-blocks', ATFP_URL . 'assets/css/atfp-supported-blocks.min.css', array(), ATFP_V, 'all' );

				$atfp_utm_parameters = 'utm_source=atfp_plugin';

				if ( class_exists( 'ATFP_Helper' ) ) {
					$atfp_utm_parameters = ATFP_Helper::utm_source_text();
				}

				wp_localize_script(
					'atfp-add-new-block',
					'atfpAddBlockVars',
					array(
						'atfp_demo_page_url' => esc_url( 'https://coolplugins.net/product/automatic-translations-for-polylang/?' . sanitize_text_field( $atfp_utm_parameters ) . '&utm_medium=page&utm_campaign=get_pro&utm_content=buy_pro' ),
					)
				);
			}
		}

		/**
		 * Function to run on post save or update.
		 *
		 * @param int          $post_id The ID of the post being saved.
		 * @param WP_Post|null $post The post object.
		 * @param bool         $update Whether this is an existing post being updated.
		 */
		public function on_save_post( $post_id, $post, $update ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Signature of the save_post callback.

			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}

			if ( isset( $post->post_type ) && 'atfp_add_blocks' === $post->post_type ) {

				if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
					return;
				}

				if ( strpos( $post->post_content, 'Make This Content Available for Translation' ) !== false ) {
					update_option( 'atfp_custom_block_data', $post->post_content );
					update_option( 'atfp_custom_block_status', 'true' );
				} else {
					delete_option( 'atfp_custom_block_data' );
					update_option( 'atfp_custom_block_status', 'false' );
				}
			}
		}

		/**
		 * Get the singleton instance.
		 *
		 * @return Atfp_Custom_Block_Post
		 */
		public static function get_instance() {
			if ( null === self::$instance ) {
				self::$instance = new self();
			}
			return self::$instance;
		}

		/**
		 * Register custom post type.
		 */
		public function register_custom_post_type() {
			$labels = array(
				'name'               => _x( 'Automatic Translations', 'post type general name', 'automatic-translations-for-polylang' ),
				'singular_name'      => _x( 'Automatic Translation', 'post type singular name', 'automatic-translations-for-polylang' ),
				'menu_name'          => _x( 'Automatic Translations', 'admin menu', 'automatic-translations-for-polylang' ),
				'name_admin_bar'     => _x( 'Automatic Translation', 'add new on admin bar', 'automatic-translations-for-polylang' ),
				'add_new'            => _x( 'Add New', 'Automatic Translation', 'automatic-translations-for-polylang' ),
				'add_new_item'       => __( 'Add New Automatic Translation', 'automatic-translations-for-polylang' ),
				'new_item'           => __( 'New Automatic Translation', 'automatic-translations-for-polylang' ),
				'edit_item'          => __( 'Edit Automatic Translation', 'automatic-translations-for-polylang' ),
				'view_item'          => __( 'View Automatic Translation', 'automatic-translations-for-polylang' ),
				'all_items'          => __( 'Automatic Translations', 'automatic-translations-for-polylang' ),
				'search_items'       => __( 'Search Automatic Translations', 'automatic-translations-for-polylang' ),
				'not_found'          => __( 'No Automatic Translations found.', 'automatic-translations-for-polylang' ),
				'not_found_in_trash' => __( 'No Automatic Translations found in Trash.', 'automatic-translations-for-polylang' ),
			);

			$args = array(
				'labels'              => $labels,
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'show_ui'             => true,
				'show_in_menu'        => false, // Ensure it does not show in the menu.
				'query_var'           => false,
				'rewrite'             => array( 'slug' => 'automatic-translation' ),
				'capability_type'     => 'page',
				'has_archive'         => false,
				'hierarchical'        => true,
				'menu_position'       => 0,
				'show_in_rest'        => true,
				'supports'            => array( 'editor' ), // Added support for excerpt and thumbnail.
				'capabilities'        => array(
					'create_post'  => false,
					'create_posts' => false,
					'delete_post'  => false,
					'edit_post'    => 'edit_pages',
					'delete_posts' => false,
					'edit_posts'   => 'edit_pages',
					'edit_pages'   => 'edit_pages',
					'edit_page'    => 'edit_pages',
				),
			);

			register_post_type( 'atfp_add_blocks', $args );

			ATFP_Helper::get_custom_block_post_id();
		}
	}

	// Initialize the class.
	Atfp_Custom_Block_Post::get_instance();
}
