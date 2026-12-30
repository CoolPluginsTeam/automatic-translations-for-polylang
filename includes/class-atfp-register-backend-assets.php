<?php
if(!defined('ABSPATH')){
    exit;
}

class ATFP_Register_Backend_Assets
{

    /**
     * Singleton instance of ATFP_Register_Backend_Assets.
     *
     * @var ATFP_Register_Backend_Assets
     */
    private static $instance;

    /**
     * Get the singleton instance of ATFP_Register_Backend_Assets.
     *
     * @return ATFP_Register_Backend_Assets
     */
    public static function get_instance()
    {
        if (! isset(self::$instance)) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Constructor for ATFP_Register_Backend_Assets.
     */
    public function __construct()
    {
        add_action('admin_enqueue_scripts', array($this, 'enqueue_gutenberg_translate_assets'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_supported_block_scripts'));
        add_action('enqueue_block_assets', array($this, 'block_inline_translation_assets'));
        add_action('elementor/editor/before_enqueue_scripts', array($this, 'enqueue_elementor_translate_assets'));
        add_action('admin_enqueue_scripts', array($this, 'atfp_enqueue_admin_assets'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_classic_translate_assets'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_bulk_translation_assets'));
    }

    /**
     * Translation providers bundled with the free plugin.
     *
     * Shared by the automatic (single post) and bulk translation flows so both
     * always offer exactly the same set of services.
     *
     * @since 1.5.0
     * @return string[] List of valid provider slugs.
     */
    private static function get_valid_providers(){
        return ATFP_Helper::get_supported_providers();
    }

    public function enqueue_bulk_translation_assets(){
        global $polylang;
        
        if(!$polylang || !property_exists($polylang, 'model')){
            return;
        }

        $current_screen = function_exists('get_current_screen') ? get_current_screen() : false;

        if(!$current_screen){
            return;
        }
        
        if(!class_exists('ATFP_Helper') || !ATFP_Helper::bulk_translation_render($current_screen)){
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce verification is not required here
        $post_status=isset($_GET['post_status']) ? sanitize_text_field(wp_unslash($_GET['post_status'])) : '';

        if('trash' === $post_status){
            return;
        }

        $post_label = __( 'Pages', 'automatic-translations-for-polylang' );
        $post_label_singular = __( 'Page', 'automatic-translations-for-polylang' );

        if ( isset( $current_screen->post_type ) ) {
            $post_type_object = get_post_type_object( $current_screen->post_type );

            if ( $post_type_object ) {
                if ( ! empty( $post_type_object->label ) ) {
                    $post_label = $post_type_object->label;
                }

                if ( ! empty( $post_type_object->labels->singular_name ) ) {
                    $post_label_singular = $post_type_object->labels->singular_name;
                }
            }
        }
        
        $editor_script_asset = include ATFP_DIR_PATH . 'assets/bulk-translate/index.asset.php';

        $rtl=function_exists('is_rtl') ? is_rtl() : false;
        $css_file=$rtl ? 'index-rtl.css' : 'index.css';

        // Same provider allow-list as the automatic translation flow, so both offer identical services.
        $active_providers = array_values(array_filter(ATFP_Helper::get_active_providers(), function($provider_name){
            return in_array($provider_name, self::get_valid_providers(), true);
        }));

        $script_dependencies = $editor_script_asset['dependencies'];

        // Only pull in the third party Google widget when Google Translate is actually enabled.
        if (in_array('google-translate', $active_providers, true)) {
            wp_enqueue_script('atfp-google-api', 'https://translate.google.com/translate_a/element.js', array(), ATFP_V, true);
            $script_dependencies[] = 'atfp-google-api';
        }

		// The app script holds the browser worker that translates the jobs of the queue in this tab; the bulk script waits for it.
		if ( is_readable( ATFP_DIR_PATH . 'assets/app/index.asset.php' ) ) {
			$app_asset = include ATFP_DIR_PATH . 'assets/app/index.asset.php';

			wp_enqueue_script( 'atfp-app', ATFP_URL . 'assets/app/index.js', $app_asset['dependencies'], $app_asset['version'], true );
			wp_set_script_translations( 'atfp-app', 'automatic-translations-for-polylang', ATFP_DIR_PATH . 'languages' );
			$script_dependencies[] = 'atfp-app';
		}

        wp_enqueue_script('atfp-bulk-translate', ATFP_URL . 'assets/bulk-translate/index.js', $script_dependencies, $editor_script_asset['version'], true);
        wp_set_script_translations('atfp-bulk-translate', 'automatic-translations-for-polylang', ATFP_DIR_PATH . 'languages');

        // The bundle hash only moves when the JavaScript is rebuilt, which leaves
        // browsers on a stale stylesheet after a CSS only change, so the plugin
        // version rides along to break the cache on every release.
        wp_enqueue_style('atfp-bulk-translate', ATFP_URL . 'assets/bulk-translate/'.$css_file, array(), $editor_script_asset['version'] . '-' . ATFP_V);

        $languages = PLL()->model->get_languages_list();

        $lang_object = array();

        $default_language=PLL()->model->get_default_language();
		$default_language_slug=false;

		if(isset($default_language->slug) && !empty($default_language->slug)){
			$default_language_slug=$default_language->slug;
		}

        foreach ($languages as $lang) {
            $lang_object[$lang->slug] = array('name' => $lang->name, 'flag' => $lang->flag_url, 'locale' => $lang->locale);
        }

        $extra_data = array();

        if (!isset(PLL()->options['sync']) || (isset(PLL()->options['sync']) && !in_array('post_meta', PLL()->options['sync']))) {
            $extra_data['postMetaSync'] = 'false';
        } else {
            $extra_data['postMetaSync'] = 'true';
        }

		$extra_data['queueRouteUrl'] = get_rest_url( null, 'atfp-translate/v1/queue' );

        wp_localize_script(
            'atfp-bulk-translate',
            'atfp_bulk_translate_object',
            array_merge(array(
                'ajax_url' => admin_url('admin-ajax.php'),
                'languageObject' => $lang_object,
                'nonce' => wp_create_nonce('wp_rest'),
                'bulkTranslateRouteUrl' => get_rest_url(null, 'atfp-translate'),
                'bulkTranslatePrivateKey' => wp_create_nonce('atfp_bulk_translate_entries_nonce'),
                'atfp_url'           => esc_url(ATFP_URL),
                'admin_url' => admin_url(),
                'post_label' => $post_label,
                'post_label_singular' => $post_label_singular,
                'update_translate_data' => 'atfp_update_translate_data',
                'pendingPostsIdsKey' => wp_create_nonce('atfp_pending_posts_ids_nonce'),
                'default_language_slug' => $default_language_slug,
                'active_providers' => $active_providers,
                // Engine pre-selected in the bulk translation modal.
                'default_provider' => ATFP_Helper::get_default_provider(),
                'pro_version_url' => esc_url('https://coolplugins.net/product/autopoly-ai-translation-for-polylang/'),
                'refrence_text' => class_exists('ATFP_Helper') ? ATFP_Helper::utm_source_text() : 'utm_source=atfp_plugin',
            ), $extra_data)
        );
    }

    public function atfp_enqueue_admin_assets(){
        if(!is_admin()){
            return;
        }

        global $polylang;
        
		if(!$polylang || !property_exists($polylang, 'model') || !function_exists('get_current_screen')){
            return;
		}
        
		$current_screen = get_current_screen();
        
        if(class_exists('ATFP_Helper') && ATFP_Helper::is_translated_post_type($current_screen)){
            wp_enqueue_script('atfp-views-link-admin', ATFP_URL . 'assets/js/atfp-admin-views-link.min.js', array('jquery'), ATFP_V, true);
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reading which admin page is open to decide what to enqueue, no data is processed.
        if(isset($_GET['page']) && sanitize_text_field(wp_unslash($_GET['page'])) === 'mlang_strings'){
            wp_enqueue_script('atfp-mlang-strings', ATFP_URL . 'assets/js/atfp-mlang-strings.min.js', array('jquery'), ATFP_V, true);
            
            $atfp_utm_parameters = 'utm_source=atfp_plugin';
            if (class_exists('ATFP_Helper')) {
                $atfp_utm_parameters = ATFP_Helper::utm_source_text();
            }
            $atfp_buy_pro_url = esc_url('https://coolplugins.net/product/autopoly-ai-translation-for-polylang/?' . sanitize_text_field($atfp_utm_parameters) . '&utm_medium=inside&utm_campaign=get_pro&utm_content=string_translation_page');
            
            wp_localize_script('atfp-mlang-strings', 'atfp_mlang_strings_obj', array(
                'pro_url' => $atfp_buy_pro_url
            ));
        }
    }

    public function enqueue_supported_block_scripts(){
        if(function_exists('get_current_screen') && property_exists(get_current_screen(), 'post_type') && 'atfp_add_blocks' === get_current_screen()->post_type){
            wp_enqueue_style('atfp-update-custom-blocks', ATFP_URL . 'assets/css/atfp-update-custom-blocks.min.css', array(), ATFP_V);
            wp_enqueue_script('atfp-update-custom-blocks', ATFP_URL . 'assets/js/atfp-update-custom-blocks.min.js', array('jquery'), ATFP_V, true);
        
            wp_localize_script(
                'atfp-update-custom-blocks',
                'atfp_block_update_object',
                array(
                    'ajax_url'       => admin_url('admin-ajax.php'),
                    'ajax_nonce'     => wp_create_nonce('atfp_block_update_nonce'),
                    'atfp_url'       => esc_url(ATFP_URL),
                    'action_get_content' => 'atfp_get_custom_blocks_content',
                    'action_update_content' => 'atfp_update_custom_blocks_content',
                )
            );
        }
    }

    /**
     * Register block translator assets.
     */
    public function block_inline_translation_assets()
    {

        if (defined('POLYLANG_VERSION')) {
            $this->enqueue_inline_translation_assets('block');
        }
    }

    /**
     * Register backend assets.
     */
    public function enqueue_gutenberg_translate_assets()
    {
        $current_screen = get_current_screen();
        if (
            isset($_GET['from_post'], $_GET['new_lang'], $_GET['_wpnonce']) &&
            wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'new-post-translation')
        ) {
            if (method_exists($current_screen, 'is_block_editor') && $current_screen->is_block_editor()) {
                $from_post_id = isset($_GET['from_post']) ? absint($_GET['from_post']) : 0;
                
                global $post;
                
                if (null === $post || 0 === $from_post_id) {
                    return;
                }
                
                $lang           = isset($_GET['new_lang']) ? sanitize_key($_GET['new_lang']) : '';

                $editor = '';
                if ('builder' === get_post_meta($from_post_id, '_elementor_edit_mode', true) && defined('ELEMENTOR_VERSION')) {
                    $source_lang_name = pll_get_post_language($from_post_id, 'slug');
                    $this->enqueue_elementor_confirm_box_assets($from_post_id, $lang, $source_lang_name, 'gutenberg');
                    $editor = 'Elementor';
                }
                if ('on' === get_post_meta($from_post_id, '_et_pb_use_builder', true) && defined('ET_CORE')) {
                    $editor = 'Divi';
                }

                if (in_array($editor, array('Elementor', 'Divi'), true)) {
                    return;
                }

                $languages = PLL()->model->get_languages_list();

                $lang_object = array();
                foreach ($languages as $lang_obj) {
                    $lang_object[$lang_obj->slug] = $lang_obj->name;
                }

                $post_translate = PLL()->model->is_translated_post_type($post->post_type);
                
                $post_type      = isset($_GET['post_type']) ? sanitize_key($_GET['post_type']) : '';

                if ($post_translate && $lang && $post_type) {
                    $data = array(
                        'action_fetch'       => 'atfp_fetch_post_content',
                        'action_block_rules' => 'atfp_block_parsing_rules',
                        'parent_post_id'     => $from_post_id,
                    );

                    $this->enqueue_automatic_translate_assets(pll_get_post_language($from_post_id, 'slug'), $lang, 'gutenberg', $data);
                }
            }
        }else{
            global $post;
                
            if (null === $post || !isset($post->ID)) {
                return;
            }

            $old_untranslated_post=ATFPP_Re_Translation::is_old_untranslated_post($post->ID);
            if($old_untranslated_post){
                $data = array(
                    'action_fetch'       => 'atfp_fetch_post_content',
                    'action_block_rules' => 'atfp_block_parsing_rules',
                    'parent_post_id'     => $old_untranslated_post,
                    'old_post' => true,
                );
                $this->enqueue_automatic_translate_assets(pll_get_post_language($old_untranslated_post, 'slug'), pll_get_post_language($post->ID, 'slug'), 'gutenberg', $data);
            }else{
                $this->enqueue_re_translation_assets('gutenberg', $post->ID);
            }
        }
    }

    /**
     * Makes a JSON payload survive wp_localize_script().
     *
     * wp_localize_script() runs html_entity_decode() over every scalar value it
     * is handed. A page holding an entity therefore arrives corrupted: content
     * pasted from Google carries `font-family: &quot;Google Sans&quot;` inside an
     * attribute, WordPress turns those into bare quotes, and JSON.parse() gives
     * up part way through the document.
     *
     * Escaping every ampersand as \u0026 leaves html_entity_decode() with
     * nothing to find, and JSON.parse() turns the escape back into `&`, so the
     * data the browser ends up with is byte for byte what it always was. An
     * ampersand can only ever appear inside a JSON string, never in its
     * structure, which is what makes a blind replacement safe here.
     *
     * @since 1.6.1
     *
     * @param string $json Encoded payload bound for wp_localize_script().
     *
     * @return string Payload with ampersands escaped.
     */
    private static function atfp_shield_json_from_entity_decode($json)
    {
        if (!is_string($json)) {
            return $json;
        }

        return str_replace('&', '\u0026', $json);
    }

    public function enqueue_elementor_translate_assets()
    {

        $this->elementor_inline_translation_assets();

        $page_translated = get_post_meta(get_the_ID(), '_atfp_elementor_translated', true);
        $parent_post_language_slug = get_post_meta(get_the_ID(), '_atfp_parent_post_language_slug', true);

        if ((!empty($page_translated) && $page_translated === 'true') || empty($parent_post_language_slug)) {
            if(function_exists('get_the_ID')){
                $old_untranslated_post=ATFPP_Re_Translation::is_old_untranslated_post(get_the_ID());
                if($old_untranslated_post){
                    $current_post_id=get_the_ID();
                    $elementor_data = \Elementor\Plugin::$instance->documents->get( $old_untranslated_post )->get_elements_data();
                    $post_language_slug = pll_get_post_language($old_untranslated_post, 'slug');

                    $elementor_data=self::atfp_shield_json_from_entity_decode(ATFP_Helper::replace_links_with_translations(json_encode($elementor_data), $post_language_slug, $parent_post_language_slug));

                    $meta_fields=get_post_meta($old_untranslated_post);

                    $data = array(
                        'update_elementor_data' => 'atfp_update_elementor_data',
                        'elementorData' => $elementor_data,
                        'metaFields' => $meta_fields,
                        'parent_post_id' => $old_untranslated_post,
                        'old_post' => true,
                    );
                    
                    wp_enqueue_style('atfp-elementor-translate', ATFP_URL . 'assets/css/atfp-elementor-translate.min.css', array(), ATFP_V);
                    $this->enqueue_automatic_translate_assets($post_language_slug, pll_get_post_language(get_the_ID(), 'slug'), 'elementor', $data);
                }else{
                    $this->enqueue_re_translation_assets('elementor', get_the_ID());
                }
            }
            return;
        }

        $post_language_slug = pll_get_post_language(get_the_ID(), 'slug');
        $current_post_id = get_the_ID(); // Get the current post ID

        if(!class_exists('\Elementor\Plugin') || !property_exists('\Elementor\Plugin', 'instance') ){
            return;
        }

        $elementor_data = \Elementor\Plugin::$instance->documents->get( $current_post_id )->get_elements_data();

        if ($parent_post_language_slug === $post_language_slug) {
            return;
        }
            
        $elementor_data=self::atfp_shield_json_from_entity_decode(ATFP_Helper::replace_links_with_translations(json_encode($elementor_data), $post_language_slug, $parent_post_language_slug));
        
        $parent_post_id = get_post_meta(get_the_ID(), '_atfp_parent_post_id', true);

        if(!$parent_post_id){
            $parent_post_id=PLL()->model->post->get_translation($current_post_id, $parent_post_language_slug);
        }

        $meta_fields=get_post_meta($current_post_id);

        $data = array(
            'update_elementor_data' => 'atfp_update_elementor_data',
            'elementorData' => $elementor_data,
            'metaFields' => $meta_fields,
            'parent_post_id' => $parent_post_id,
            'parent_post_title' => get_the_title($parent_post_id),
        );

        wp_enqueue_style('atfp-elementor-translate', ATFP_URL . 'assets/css/atfp-elementor-translate.min.css', array(), ATFP_V);
        $this->enqueue_automatic_translate_assets($parent_post_language_slug, $post_language_slug, 'elementor', $data);
    }

    public function enqueue_classic_translate_assets()
    {
        global $post;
        $current_screen = get_current_screen();

        if(isset($current_screen) && isset($current_screen->id) && $current_screen->id === 'edit-page'){
            return;
        }

        if (method_exists($current_screen, 'is_block_editor') && !$current_screen->is_block_editor() && isset($post) && isset($post->ID)) {
            if (
                isset($_GET['from_post'], $_GET['new_lang'], $_GET['_wpnonce']) &&
                wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'new-post-translation')
            ) {
                $from_post_id = isset($_GET['from_post']) ? absint($_GET['from_post']) : 0;
                if ('builder' === get_post_meta($from_post_id, '_elementor_edit_mode', true) && defined('ELEMENTOR_VERSION')) {
                    $lang = isset($_GET['new_lang']) ? sanitize_key($_GET['new_lang']) : '';
                    $source_lang_name = pll_get_post_language($from_post_id, 'slug');
                    $this->enqueue_elementor_confirm_box_assets($from_post_id, $lang, $source_lang_name, 'classic');
                    return;
                }

                $atfp_utm_parameters='utm_source=atfp_plugin';
                if(class_exists('ATFP_Helper')){
                    $atfp_utm_parameters=ATFP_Helper::utm_source_text();
                }
                $buy_pro_url=esc_url('https://coolplugins.net/product/autopoly-ai-translation-for-polylang/');
                $buy_pro_url=$buy_pro_url . '?' . sanitize_text_field($atfp_utm_parameters) . '&utm_medium=inside&utm_campaign=get_pro&utm_content=popup_classic_editor_translation';

                wp_enqueue_script('atfp-classic-translate', ATFP_URL . 'assets/js/atfp-classic-translate.min.js', array('jquery'), ATFP_V, true);
                wp_enqueue_style('atfp-classic-translate', ATFP_URL . 'assets/css/atfp-classic-translate.min.css', array(), ATFP_V);

                wp_localize_script('atfp-classic-translate', 'atfpClassicTranslateData', array(
                    'atfp_url' => esc_url(ATFP_URL),
                    'pro_version_url' => esc_url($buy_pro_url),
                ));
            }else{                
                if (!isset($post) || !isset($post->ID)) {
                    return;
                }
    
                $this->enqueue_re_translation_assets('classic', $post->ID);
            }
        }
    }

    public function enqueue_automatic_translate_assets($source_lang, $target_lang, $editor_type, $extra_data = array())
    {
        if(!ATFP_Helper::get_translation_data()){
            return;
        }

        $translation_data = ATFP_Helper::get_translation_data();

        wp_register_style('atfp-automatic-translate-custom', ATFP_URL . 'assets/css/atfp-custom.min.css', array(), ATFP_V);

        $editor_script_asset = include ATFP_DIR_PATH . 'assets/automatic-translate/index.asset.php';

        $post_type = get_post_type();

        $languages = PLL()->model->get_languages_list();

        $active_providers = array_values(array_filter(ATFP_Helper::get_active_providers(), function($provider_name){
            return in_array($provider_name, self::get_valid_providers(), true);
        }));

        $script_dependencies = $editor_script_asset['dependencies'];

        wp_register_script('atfp-automatic-translate', ATFP_URL . 'assets/automatic-translate/index.js', $script_dependencies, $editor_script_asset['version'], true);

        /*
         * Only pull in the third party Google widget when Google Translate is
         * actually enabled, and inject it from JavaScript rather than enqueue it.
         *
         * WordPress 7.1 wraps the block editor screens in an output buffer that
         * stamps crossorigin="anonymous" onto every cross origin <script> it
         * renders (wp_add_crossorigin_attributes(), hooked from load-post.php and
         * load-post-new.php). That puts this widget into CORS mode, and Google
         * serves it with no Access-Control-Allow-Origin header, so the browser
         * refuses it and the engine is dead on arrival. A tag created at runtime
         * never passes through that buffer, so it loads the way it always did.
         */
        if (in_array('google-translate', $active_providers, true)) {
            wp_add_inline_script(
                'atfp-automatic-translate',
                sprintf(
                    '(function(){var s=document.createElement("script");s.src=%s;s.async=true;document.head.appendChild(s);})();',
                    wp_json_encode('https://translate.google.com/translate_a/element.js')
                ),
                'before'
            );
        }

        $lang_object = array();
        foreach ($languages as $lang) {
            $lang_object[$lang->slug] = array('name' => $lang->name, 'flag' => $lang->flag_url, 'locale' => $lang->locale);
        }
        
        wp_enqueue_style('atfp-automatic-translate-custom');
        
        wp_enqueue_script('atfp-automatic-translate');
        wp_set_script_translations('atfp-automatic-translate', 'automatic-translations-for-polylang', ATFP_DIR_PATH . 'languages');


        $post_id = get_the_ID();

        if (!isset(PLL()->options['sync']) || (isset(PLL()->options['sync']) && !in_array('post_meta', PLL()->options['sync']))) {
            $extra_data['postMetaSync'] = 'false';

            if(in_array($editor_type, array('classic', 'gutenberg'))){
                $extra_data['update_post_meta_fields'] = 'atfp_update_post_meta_fields';
                $extra_data['post_meta_fields_key'] = wp_create_nonce('atfp_update_post_meta_fields');
            }
            
        } else {
            $extra_data['postMetaSync'] = 'true';
        }

        $atfp_utm_parameters='utm_source=atfp_plugin';

        if(class_exists('ATFP_Helper')){
            $atfp_utm_parameters=ATFP_Helper::utm_source_text();
        }

        $data = array_merge(array(
            'ajax_url'           => admin_url('admin-ajax.php'),
            'ajax_nonce'         => wp_create_nonce('atfp_translate_nonce'),
            'atfp_url'           => esc_url(ATFP_URL),
            'admin_url'          => admin_url(),
            'update_translate_data' => 'atfp_update_translate_data',
            'source_lang'        => $source_lang,
            'target_lang'        => $target_lang,
            'languageObject'     => $lang_object,
            'post_type'          => $post_type,
            'editor_type'        => $editor_type,
            'current_post_id'    => $post_id,
            'translation_data'   => is_array($translation_data) ? (function() use (&$translation_data) { unset($translation_data['data']); return $translation_data; })() : array(),
            'pro_version_url'=>esc_url('https://coolplugins.net/product/autopoly-ai-translation-for-polylang/'),
            'refrence_text'=>sanitize_text_field($atfp_utm_parameters),
            'active_providers' => $active_providers,
        ), $extra_data);

        if(!isset(PLL()->options['sync']) || (isset(PLL()->options['sync']) && !in_array('post_meta', PLL()->options['sync']))){
            $data['postMetaSync'] = 'false';
        }else{
            $data['postMetaSync'] = 'true';
        }

        wp_localize_script(
            'atfp-automatic-translate',
            'atfp_global_object',
            $data
        );
    }

    /**
     * Enqueue the elementor widget translator script.
     */
    public function elementor_inline_translation_assets()
    {
        if (defined('POLYLANG_VERSION')) {
            $this->enqueue_inline_translation_assets(
                'elementor', 
                array(
                    'backbone-marionette',
                    'elementor-common',
                    'elementor-web-cli',
                    'elementor-editor-modules',
                )
            );
        }
    }

    public function enqueue_elementor_confirm_box_assets($parent_post_id, $target_lang_name, $source_lang_name, $editor_type='gutenberg')
    {
        if(!class_exists('ATFP_Helper') || !ATFP_Helper::get_translation_data()){
            return;
        }

        $post_id = get_the_ID();

        $source_lang_name=PLL()->model->get_language($source_lang_name);
        $target_lang_name=PLL()->model->get_language($target_lang_name);
        $maginc_wand_url=ATFP_URL . 'assets/images/magic-wand.svg';
        $buy_pro_url=esc_url('https://coolplugins.net/product/autopoly-ai-translation-for-polylang/');
        $translation_data=ATFP_Helper::get_translation_data();
        $atfp_utm_parameters='utm_source=atfp_plugin';
        if(class_exists('ATFP_Helper')){
            $atfp_utm_parameters=ATFP_Helper::utm_source_text();
        }
        $translation_data=is_array($translation_data) ? (function() use (&$translation_data) { unset($translation_data['data']); return $translation_data; })() : array();

        wp_enqueue_script('atfp-elementor-confirm-box', ATFP_URL . 'assets/js/atfp-elementor-translate-confirm-box.min.js', array('jquery', 'wp-i18n'), ATFP_V, true);

        wp_localize_script('atfp-elementor-confirm-box', 'atfpElementorConfirmBoxData',
            array('postId' => $post_id,
            'targetLangSlug' => $target_lang_name->slug,
            'editorType' => $editor_type,
            'maginc_wand_url' => $maginc_wand_url,
            'buy_pro_url' =>esc_url($buy_pro_url . '?' . $atfp_utm_parameters . '&utm_medium=inside&utm_campaign=get_pro&utm_content=popup_elementor_translation'),
            'translated_character'   => isset($translation_data['total_character_count']) ? $translation_data['total_character_count'] : 0,
            )
        );

        wp_enqueue_style('atfp-elementor-confirm-box', ATFP_URL . 'assets/css/atfp-elementor-translate-confirm-box.min.css', array(), ATFP_V);
    }

    private function enqueue_inline_translation_assets( $type = 'block', $extra_dependencies = array() ) {

		global $post;

		if(!isset($post) || !isset($post->ID)){
			return;
		}

		if (defined('POLYLANG_VERSION')) {
            if (function_exists('pll_current_language')) {
                $current_language = pll_current_language();
                $current_language_name = pll_current_language('name');
            } else {
                $current_language = '';
                $current_language_name = '';
            }

            $editor_script_asset = require_once ATFP_DIR_PATH . 'assets/'.sanitize_file_name( $type ).'-inline-translation/index.asset.php';
            $core_modal_script_asset = include ATFP_DIR_PATH . 'assets/inline-translate-modal/index.asset.php';

            if(!is_array($editor_script_asset)) {
                $editor_script_asset = array(
                    'dependencies' => array(),
                    'version' => ATFP_V,
                );
            }

            if(!is_array($core_modal_script_asset)) {
                $core_modal_script_asset = array(
                    'dependencies' => array(),
                    'version' => ATFP_V,
                );
            }

            wp_register_script( 'atfp-inline-translate-modal', ATFP_URL . 'assets/inline-translate-modal/index.js' , array_merge( $core_modal_script_asset['dependencies'] ), $core_modal_script_asset['version'], true );
    
            $extra_dependencies[] = 'atfp-inline-translate-modal';

            wp_register_script(
                'atfp-'.sanitize_file_name( $type ).'-inline-translation',
                ATFP_URL . 'assets/'.sanitize_file_name( $type ).'-inline-translation/index.js',
                array_merge(
                    $editor_script_asset['dependencies'], $extra_dependencies
                ),
                $editor_script_asset['version'],
                true
            );

            wp_enqueue_script( 'atfp-inline-translate-modal' );

            wp_enqueue_script('atfp-' . sanitize_file_name( $type ) . '-inline-translation');

            if ($current_language && $current_language !== '') {
                wp_localize_script(
                    'atfp-inline-translate-modal',
                    'atfpInlineTranslation',
                    array(
                        'pageLanguage' => $current_language,
                        'pageLanguageName' => $current_language_name,
                    )
                );
            }
        }
	}

    private function enqueue_re_translation_assets($editor_type, $post_id){
        if(!class_exists('ATFPP_Re_Translation') || !ATFPP_Re_Translation::retranslation_status($post_id)){
            return;
        }

        $atfp_utm_parameters='utm_source=atfp_plugin';
        if(class_exists('ATFP_Helper')){
            $atfp_utm_parameters=ATFP_Helper::utm_source_text();
        }

        $pro_version_url=esc_url('https://coolplugins.net/product/autopoly-ai-translation-for-polylang/');

        $pro_version_url=$pro_version_url.'?'.$atfp_utm_parameters.'&utm_medium=inside&utm_campaign=get_pro&utm_content=';

        if($editor_type === 'elementor') {
            $pro_version_url.='popup_elementor_retranslation';
        } else if($editor_type === 'classic') {
            $pro_version_url.='popup_classic_editor_retranslation';
        }else{
            $pro_version_url.='popup_retranslation';
        }


        wp_enqueue_script('atfp-re-translation', ATFP_URL . 'assets/js/atfp-re-translation.min.js', array('jquery'), ATFP_V, true);
        wp_enqueue_style('atfp-re-translation', ATFP_URL . 'assets/css/atfp-re-translation.min.css', array(), ATFP_V);
        wp_localize_script('atfp-re-translation', 'atfpReTranslationData', 
        array(
            'editor_type' => $editor_type,
            'atfp_url' => esc_url(ATFP_URL),
            'pro_version_url' => esc_url($pro_version_url),
        ));
    }
}
