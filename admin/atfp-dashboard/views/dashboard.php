<?php
/**
 * Dashboard tab of the AutoPoly admin screen.
 *
 * @package automatic-translations-for-polylang
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Variable of the method that includes this template (AutoPoly::atfp_render_dashboard_page()).
 *
 * @var string $file_prefix Folder of the views, relative to the plugin folder.
 */

$atfp_active_providers = ATFP_Helper::get_active_providers();
$atfp_default_provider = ATFP_Helper::get_default_provider();
$atfp_default_nonce    = wp_create_nonce( 'atfp_update_enabled_providers' );

// The Chrome AI or Edge AI setup is shown inside the row of the provider that the browser of the user can run.
$atfp_polylang_languages = ATFP_Helper::get_polylang_supported_languages();
$atfp_user_agent         = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
$atfp_browser_type       = ( false !== strpos( $atfp_user_agent, 'Edg' ) ) ? 'edge' : 'chrome';
$atfp_browser_title      = ( 'edge' === $atfp_browser_type ) ? 'Edge' : 'Chrome';

/**
 * Translation engines shipped with the free version.
 *
 * The Pro engines (OpenAI, Gemini, DeepL) are promoted on the Free vs Pro tab,
 * so this list only carries what the user can actually switch on today.
 *
 * `configure` marks the browser based engines (`chrome` or `edge`): the setup
 * of the browser is mounted in the row of the one that matches the browser.
 */
$atfp_providers = array(
	'google-translate'   => array(
		'name'        => __( 'Google Translate', 'automatic-translations-for-polylang' ),
		'description' => __( 'Fast neural machine translation with broad language coverage.', 'automatic-translations-for-polylang' ),
		'logo'        => 'google.png',
		'docs'        => 'https://docs.coolplugins.net/doc/google-translate-for-polylang/?utm_source=atfp_plugin&utm_medium=inside&utm_campaign=docs&utm_content=dashboard_google',
		'configure'   => '',
	),
	'chrome-built-in-ai' => array(
		'name'        => __( 'Chrome Built-in AI', 'automatic-translations-for-polylang' ),
		'description' => __( 'On-device browser translation with zero external API calls.', 'automatic-translations-for-polylang' ),
		'logo'        => 'chrome.png',
		'docs'        => 'https://docs.coolplugins.net/doc/chrome-ai-translation-polylang/?utm_source=atfp_plugin&utm_medium=inside&utm_campaign=docs&utm_content=dashboard_chrome',
		'configure'   => 'chrome',
	),
	'edge-built-in-ai'   => array(
		'name'        => __( 'Edge Built-in AI', 'automatic-translations-for-polylang' ),
		'description' => __( 'On-device browser translation with zero external API calls.', 'automatic-translations-for-polylang' ),
		'logo'        => 'edge.png',
		'docs'        => 'https://docs.coolplugins.net/doc/microsoft-edge-ai-polylang-translation/?utm_source=atfp_plugin&utm_medium=inside&utm_campaign=docs&utm_content=dashboard_edge_pro',
		'configure'   => 'edge',
	),
	'yandex-translate'   => array(
		'name'        => __( 'Yandex Translate', 'automatic-translations-for-polylang' ),
		'description' => __( 'Free neural machine translation for single-page translations.', 'automatic-translations-for-polylang' ),
		'logo'        => 'yandex.png',
		'docs'        => 'https://docs.coolplugins.net/doc/yandex-translate-for-polylang/?utm_source=atfp_plugin&utm_medium=inside&utm_campaign=docs&utm_content=dashboard_yandex',
		'configure'   => '',
	),
);

$atfp_steps = array(
	__( 'Choose the page or post you want to translate.', 'automatic-translations-for-polylang' ),
	__( 'Click the AI Translate button.', 'automatic-translations-for-polylang' ),
	__( 'Choose your target languages and AI translation provider.', 'automatic-translations-for-polylang' ),
	__( 'Start the translation and update the page to save it.', 'automatic-translations-for-polylang' ),
);

$atfp_video_id    = 'ubDSMP2qjpY';
$atfp_video_title = __( 'Automate the Translation Process with AutoPoly - AI Translation For Polylang', 'automatic-translations-for-polylang' );

/*
 * Poster comes from YouTube itself, so it always matches the video being played.
 * maxresdefault only exists for videos uploaded in HD, so hqdefault sits behind
 * it as a second background layer: if the first image 404s, the one underneath
 * shows through and the frame is never left blank.
 */
$atfp_video_poster     = 'https://i.ytimg.com/vi/' . $atfp_video_id . '/maxresdefault.jpg';
$atfp_video_poster_alt = 'https://i.ytimg.com/vi/' . $atfp_video_id . '/hqdefault.jpg';
?>
<div class="atfp-dashboard-left-section">


	<div class="atfp-dashboard-card atfp-dashboard-start">
		<div class="atfp-dashboard-welcome">
			<h1><?php echo esc_html__( 'Welcome to AutoPoly', 'automatic-translations-for-polylang' ); ?></h1>
			<p><?php echo esc_html__( 'Translate your WordPress content with AI and make your website multilingual in minutes.', 'automatic-translations-for-polylang' ); ?></p>
		</div>

		<div class="atfp-dashboard-start-grid">
			<div class="atfp-dashboard-video" data-video-id="<?php echo esc_attr( $atfp_video_id ); ?>" data-video-title="<?php echo esc_attr( $atfp_video_title ); ?>">
				<div class="atfp-dashboard-video-frame" style="background-image:url('<?php echo esc_url( $atfp_video_poster ); ?>'), url('<?php echo esc_url( $atfp_video_poster_alt ); ?>');">
					<button type="button" class="atfp-dashboard-video-play" aria-label="<?php esc_attr_e( 'Play the AutoPoly walkthrough video', 'automatic-translations-for-polylang' ); ?>">
						<svg width="20" height="20" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false">
							<path d="M6.5 5.5v13l11-6.5-11-6.5z" fill="currentColor" />
						</svg>
					</button>
				</div>
			</div>

			<div class="atfp-dashboard-steps">
				<h2><?php echo esc_html__( 'Translate your first page in 4 simple steps', 'automatic-translations-for-polylang' ); ?></h2>
				<ol class="atfp-dashboard-step-list">
					<?php foreach ( $atfp_steps as $atfp_step_index => $atfp_step ) : ?>
						<li>
							<span class="atfp-dashboard-step-num"><?php echo esc_html( $atfp_step_index + 1 ); ?></span>
							<span class="atfp-dashboard-step-text"><?php echo esc_html( $atfp_step ); ?></span>
						</li>
					<?php endforeach; ?>
				</ol>
				<div class="atfp-dashboard-btns-row">
					<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=page&atfp_translation' ) ); ?>" class="atfp-dashboard-btn primary"><?php echo esc_html__( 'Translate Pages', 'automatic-translations-for-polylang' ); ?></a>
					<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=post&atfp_translation' ) ); ?>" class="atfp-dashboard-btn primary"><?php echo esc_html__( 'Translate Posts', 'automatic-translations-for-polylang' ); ?></a>
				</div>
				<p>Choose the post status from <a href="<?php echo esc_url( admin_url( 'admin.php?page=polylang-atfp-dashboard&tab=settings' ) ); ?>">Settings</a> to set the default status for translated content.</p>
			</div>
		</div>
	</div>

	<div class="atfp-dashboard-card atfp-dashboard-engines">
		<div class="atfp-engines-header">
			<div>
				<h3><?php echo esc_html__( 'Translation Providers', 'automatic-translations-for-polylang' ); ?></h3>
				<p class="atfp-engine-intro"><?php echo esc_html__( 'Enable AI providers, set up Chrome AI inline, and choose your default provider.', 'automatic-translations-for-polylang' ); ?></p>
			</div>
		</div>

		<ul class="atfp-engine-list" data-nonce="<?php echo esc_attr( $atfp_default_nonce ); ?>">
			<?php foreach ( $atfp_providers as $atfp_provider_key => $atfp_provider ) : ?>
				<?php
				$atfp_is_default  = ( $atfp_default_provider === $atfp_provider_key );
				$atfp_is_active   = in_array( $atfp_provider_key, $atfp_active_providers, true );
				$atfp_mount_cais  = '' !== $atfp_provider['configure'] && $atfp_provider['configure'] === $atfp_browser_type;
				$atfp_row_classes = 'atfp-engine-row atfp-card-' . $atfp_provider_key . ( $atfp_is_default ? ' is-default' : '' ) . ( $atfp_mount_cais && $atfp_is_active ? ' is-expanded' : '' );
				?>
				<li class="<?php echo esc_attr( $atfp_row_classes ); ?>" data-provider-key="<?php echo esc_attr( $atfp_provider_key ); ?>">
					<div class="atfp-engine-header">
						<div class="atfp-engine-meta">
							<img class="atfp-engine-logo" src="<?php echo esc_url( ATFP_URL . 'assets/images/' . $atfp_provider['logo'] ); ?>" alt="" />
							<div class="atfp-engine-title-group">
								<div class="atfp-engine-title-row">
									<span class="atfp-engine-name"><?php echo esc_html( $atfp_provider['name'] ); ?></span>
									<span class="atfp-engine-status">
										<span class="atfp-engine-status-ready"><?php echo esc_html__( 'Ready', 'automatic-translations-for-polylang' ); ?></span>
										<span class="atfp-engine-status-setup"><?php echo esc_html__( 'Not Configured', 'automatic-translations-for-polylang' ); ?></span>
										<span class="atfp-engine-status-unsupported"><?php echo esc_html__( 'Not supported', 'automatic-translations-for-polylang' ); ?></span>
									</span>
								</div>
								<p class="atfp-engine-desc"><?php echo esc_html( $atfp_provider['description'] ); ?></p>
							</div>
						</div>

						<div class="atfp-engine-controls">
							<label class="atfp-engine-default">
								<input
									type="radio"
									name="atfp_default_provider"
									class="atfp-engine-default-input"
									value="<?php echo esc_attr( $atfp_provider_key ); ?>"
									<?php checked( $atfp_is_default, true ); ?>
								/>
								<span class="atfp-engine-default-mark" aria-hidden="true"></span>
								<span class="atfp-engine-default-text"><?php echo esc_html__( 'Set as default', 'automatic-translations-for-polylang' ); ?></span>
								<span class="atfp-engine-default-active"><?php echo esc_html__( 'Default provider', 'automatic-translations-for-polylang' ); ?></span>
								<span class="atfp-default-tooltip"><?php echo esc_html__( 'Configure this provider before setting it as default.', 'automatic-translations-for-polylang' ); ?></span>
							</label>
							<a class="atfp-engine-docs" href="<?php echo esc_url( $atfp_provider['docs'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Docs', 'automatic-translations-for-polylang' ); ?></a>
							<div class="atfp-provider-switch-container" data-provider="<?php echo esc_attr( $atfp_provider_key ); ?>">
								<label class="atfp-provider-switch">
									<input
										type="checkbox"
										class="atfp-provider-toggle"
										data-provider="<?php echo esc_attr( $atfp_provider_key ); ?>"
										<?php checked( in_array( $atfp_provider_key, $atfp_active_providers, true ), true ); ?>
										<?php disabled( $atfp_is_default, true ); ?>
										title="<?php echo $atfp_is_default ? esc_attr__( 'The default provider stays enabled. Pick another default to turn this off.', 'automatic-translations-for-polylang' ) : ''; ?>"
									/>
									<span class="atfp-switch-slider"></span>
									<span class="screen-reader-text">
										<?php
										printf(
											/* translators: %s: translation engine name */
											esc_html__( 'Enable %s', 'automatic-translations-for-polylang' ),
											esc_html( $atfp_provider['name'] )
										);
										?>
									</span>
								</label>
							</div>
						</div>
					</div>

					<?php if ( '' !== $atfp_provider['configure'] ) : ?>
						<p class="atfp-engine-unsupported-msg">
							<?php
							printf(
								/* translators: 1: translation provider name, 2: required browser name */
								esc_html__( '%1$s Translation provider is not supported in your current browser. Please use %2$s browser to use this translation provider.', 'automatic-translations-for-polylang' ),
								esc_html( $atfp_provider['name'] ),
								esc_html( ucfirst( $atfp_provider['configure'] ) )
							);
							?>
						</p>
					<?php endif; ?>

					<?php if ( $atfp_mount_cais ) : ?>
						<div class="atfp-engine-body atfp-chrome-ai-inline-body"<?php echo $atfp_is_active ? '' : ' style="display: none;"'; ?>>
							<?php if ( empty( $atfp_polylang_languages ) ) : ?>
								<div class="atfp-chrome-no-languages-box">
									<span class="atfp-chrome-no-languages-content">
										<?php
										printf(
											wp_kses_post(
												/* translators: 1: link to the Polylang languages page, 2: browser name. */
												__( 'Add at least %1$s to use the %2$s AI translation test.', 'automatic-translations-for-polylang' )
											),
											'<a href="' . esc_url( admin_url( 'admin.php?page=mlang' ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'one language in Polylang', 'automatic-translations-for-polylang' ) . '</a>',
											esc_html( $atfp_browser_title )
										);
										?>
									</span>
								</div>
							<?php else : ?>
								<div id="cais-chrome-setup-container"></div>
							<?php endif; ?>
						</div>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>

	</div>

	<?php if ( ! empty( $atfp_polylang_languages ) ) : ?>
		<div id="atfp-test-modal" class="atfp-test-modal atfp-hidden" role="dialog" aria-modal="true" aria-labelledby="atfp-test-modal-title" aria-hidden="true">
			<div class="atfp-test-modal-content">
				<div class="atfp-test-modal-header">
					<h2 id="atfp-test-modal-title"><?php esc_html_e( 'Test Connection', 'automatic-translations-for-polylang' ); ?></h2>
					<button type="button" class="atfp-test-modal-close" aria-label="<?php esc_attr_e( 'Close', 'automatic-translations-for-polylang' ); ?>">&times;</button>
				</div>

				<div class="atfp-test-modal-body">
					<div class="cais-preview-section" style="display:block;">
						<div class="cais-preview-header">
							<strong id="atfp-test-provider-name"></strong>
							<span class="cais-muted"><?php esc_html_e( 'Translates a sample string so you can see the real result before translating a page.', 'automatic-translations-for-polylang' ); ?></span>
						</div>

						<div class="cais-lang-row">
							<span class="cais-lang-fixed" id="atfp-test-model-name"></span>
							<span class="cais-lang-arrow">&#8594;</span>
							<select id="atfp-test-target" class="cais-lang-select" aria-label="<?php esc_attr_e( 'Translate into', 'automatic-translations-for-polylang' ); ?>"></select>
						</div>

						<div class="cais-preview-grid">
							<div class="cais-preview-col">
								<label for="atfp-test-sample"><?php esc_html_e( 'Sample text', 'automatic-translations-for-polylang' ); ?></label>
								<textarea id="atfp-test-sample" rows="3" maxlength="200"><?php echo esc_textarea( 'Hello world' ); ?></textarea>
								<span class="cais-count cais-muted" id="atfp-test-char-count"></span>
							</div>
							<div class="cais-preview-col">
								<label for="atfp-test-output"><?php esc_html_e( 'Translation', 'automatic-translations-for-polylang' ); ?></label>
								<div class="cais-preview-out" id="atfp-test-output">
									<span class="cais-placeholder cais-muted"><?php esc_html_e( 'The translation will appear here.', 'automatic-translations-for-polylang' ); ?></span>
								</div>
							</div>
						</div>

						<div class="cais-preview-actions">
							<button type="button" class="cais-btn cais-btn-primary atfp-dashboard-btn primary" id="atfp-test-run">
								<?php esc_html_e( 'Run test', 'automatic-translations-for-polylang' ); ?>
							</button>
							<span class="cais-preview-note cais-muted" id="atfp-test-note"></span>
						</div>
					</div>
				</div>
			</div>
		</div>
	<?php endif; ?>

	<?php require_once ATFP_DIR_PATH . $file_prefix . 'footer.php'; ?>
</div>
