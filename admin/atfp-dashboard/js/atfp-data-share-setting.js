jQuery(function($) {
    const $termsLink = $('.atfp-see-terms');
    const $termsBox = $('#termsBox');

    $termsLink.on('click', function(e) {
        e.preventDefault();
        
        const isVisible = $termsBox.toggle().is(':visible');
        
        $(this).html(isVisible ? 'Hide Terms' : 'See terms');
        
        $(this).attr('aria-expanded', isVisible);
    });

    /* =========================
     * Plugin install button
     * ========================= */
    $(document).on('click', '.atfp-install-plugin', function (e) {

        e.preventDefault();
    
        let button   = $(this);
        let $wrapper = button.closest('.atfp-dashboard-addon-l');
        let slug     = button.data('slug');
        let nonce    = button.data('nonce');
        const originalText = button.text().trim();

        const allowedSlugs = [
            'automatic-translator-addon-for-loco-translate',
            'language-switcher-for-divi-polylang',
            'duplicate-content-addon-for-polylang'
        ];
        if (allowedSlugs.indexOf(slug) === -1) {
            return;
        }
        
        // Determine action based on button text
        let action = 'install';
        if (originalText.toLowerCase() === 'activate' || originalText.toLowerCase().includes('activate')) {
            action = 'activate';
        }
    
        $wrapper.find('.atfp-install-message').empty();
    
        if (!slug || !nonce || typeof ajaxurl === 'undefined') {
            $wrapper.find('.atfp-install-message')
                .text('Missing required data. Please reload the page.');
            return;
        }
    
        // Show appropriate loading text based on action
        button.text(action === 'activate' ? 'Activating...' : 'Installing...');
        $('.atfp-install-plugin').prop('disabled', true);
    
        $.post(ajaxurl, {
            action: 'atfp_install_plugin',
            slug: slug,
            plugin_action: action,
            _wpnonce: nonce
        }, function (response) {
            if (response && response.success) {
    
                const $container = button.closest('.atfp-dashboard-addon-l');
                if (response.data && response.data.activated === true) {
                    button.remove();
                    $container.find('.atfp-install-message').remove();
        
                    $container.append(`
                        <span class="installed">Activated</span>
                    `);
                } else {
                    // Not activated yet (e.g. Loco Translate missing)
                    let message = 'Installed successfully.';
                    if (response.data && response.data.message) {
                        message = response.data.message;
                    }
                    $container.find('.atfp-install-message').text(message);
                    button.text('Activate').prop('disabled', false);
                }
    
            }else {
                let errorMessage = 'Activation failed. Please try again.';
                    // Normal case: try to get message from response
                    if (response && response.data) {
                        if (typeof response.data === 'string') {
                            errorMessage = response.data;
                        } else if (response.data.message) {
                            errorMessage = response.data.message;
                        }
                    }
                // Show the notice and re-enable the button
                $wrapper.find('.atfp-install-message').text(errorMessage);
                button.text(originalText).prop('disabled', false);
            }
                        
    
            $('.atfp-install-plugin').not(button).prop('disabled', false);
        });
    });

    $('.atfp-provider-switch-container .atfp-provider-toggle[data-provider]').on('change', function() {
        // The inline setup of Chrome AI or Edge AI is open only while the provider is switched on.
        const $changedRow = $(this).closest('.atfp-engine-row');
        const $inlineBody = $changedRow.find('.atfp-chrome-ai-inline-body');

        if ($inlineBody.length) {
            $changedRow.toggleClass('is-expanded', $(this).prop('checked'));
            $inlineBody.stop(true, true)[$(this).prop('checked') ? 'slideDown' : 'slideUp'](180);
        }

        const checkedProviders = $('.atfp-provider-toggle[data-provider]:checked');
        const enabledProviders={};

        checkedProviders.each(function() {
            enabledProviders[$(this).data('provider')] = true;
        });

        $.ajax({
            url: atfpSettingsScriptData.ajax_url,
            type: 'POST',
            data: {
                action: 'atfp_update_enabled_providers',
                enabled_providers: JSON.stringify(enabledProviders),
                update_providers_key: atfpSettingsScriptData.nonce
            },
            success: function(response) {
                if(response.success === true && response.data.providers){
                    const updatedProviders = response.data.providers;
                    checkedProviders.each(function() {
                        if(updatedProviders.includes($(this).data('provider'))){
                            $(this).prop('checked', true);
                        }else{
                            $(this).prop('checked', false);
                        }
                    });
                }else{
                    console.log(response.data.message);
                }
            },
            error: function(error) {
                console.log(error);
            }
        });
    });

    /**
     * Persist the provider that should be pre-selected in the translation modal.
     */
    /**
     * Whether a provider row is still waiting on browser setup.
     *
     * The readiness script appends its own notice to the row when the browser
     * cannot run that engine, so the row's own markup is the source of truth --
     * the server has no way to know this.
     *
     * @param {Object} $row Provider row.
     *
     * @return {boolean} True when the provider is not configured yet.
     */
    const isProviderUnconfigured = ($row) => {
        if ($row.hasClass('atfp-engine-unsupported')) {
            return true;
        }

        const hasSetupNotice = $row
            .find('.atfp-chrome-configure-notice, .atfp-edge-configure-notice')
            .filter(function () {
                return 'none' !== this.style.display;
            })
            .length > 0;

        if (hasSetupNotice) {
            return true;
        }

        // The notice is CSS-hidden; the Configure button is the visible signal.
        return $row
            .find('.atfp-chrome-configure-button, .atfp-edge-configure-button')
            .filter(function () {
                return this.style.display && 'none' !== this.style.display;
            })
            .length > 0;
    };

    /**
     * Browser that provides each built-in AI engine.
     *
     * Mirrors resolveDefaultService() in the bulk translate modal: the default
     * is stored once per site, but these two engines only run in their own
     * browser.
     */
    const atfpBrowserAiOwner = {
        'chrome-built-in-ai': 'Chrome',
        'edge-built-in-ai': 'Edge'
    };

    /**
     * Detects the current browser.
     *
     * The readiness script keeps its own copy inside a closure, so this cannot
     * be shared without exposing a global.
     *
     * @return {string} Chrome, Edge or Other.
     */
    const atfpGetBrowserType = () => {
        let type = 'Other';

        if (navigator && navigator.userAgentData && navigator.userAgentData.brands) {
            navigator.userAgentData.brands.forEach(function (data) {
                if (data.brand === 'Google Chrome') {
                    type = 'Chrome';
                } else if (data.brand === 'Microsoft Edge') {
                    type = 'Edge';
                }
            });
        } else if (navigator.userAgent.indexOf('Edg') !== -1) {
            type = 'Edge';
        } else if (window.hasOwnProperty('chrome')) {
            type = 'Chrome';
        }

        return type;
    };

    /**
     * Shows the provider the modal would actually pre-select in this browser.
     *
     * The saved option is left untouched, so opening the dashboard back in the
     * browser that owns the engine restores it. Google Translate is switched
     * on if it was off, the same as clicking Set as default.
     *
     * @return {void}
     */
    const atfpShowEffectiveDefault = () => {
        const $saved = $('.atfp-engine-row.is-default');

        if (!$saved.length) {
            return;
        }

        const savedProvider = $saved.find('.atfp-engine-default-input').val();
        const requiredBrowser = atfpBrowserAiOwner[savedProvider];

        if (!requiredBrowser || requiredBrowser === atfpGetBrowserType()) {
            return;
        }

        const $fallback = $('.atfp-engine-row.atfp-card-google-translate');

        if (!$fallback.length) {
            return;
        }

        $('.atfp-engine-row').removeClass('is-default');
        $('.atfp-engine-row .atfp-provider-toggle').prop('disabled', false).attr('title', '');

        $fallback.addClass('is-default');
        // Same radio group, so this also clears the hidden provider's input.
        $fallback.find('.atfp-engine-default-input').prop('checked', true);

        const $googleToggle = $fallback.find('.atfp-provider-toggle');
        if (!$googleToggle.prop('checked')) {
            $googleToggle.prop('checked', true).trigger('change');
        }
        $googleToggle.prop('disabled', true);

        atfpSyncProviderAvailability();
    };

    /**
     * Locks default radio and enable toggle until the browser can run the engine.
     *
     * The readiness script decides that asynchronously, so this is re-run
     * whenever it touches a row rather than only on load.
     *
     * @return {void}
     */
    const atfpSyncProviderAvailability = () => {
        $('.atfp-engine-row').each(function () {
            const $row = $(this);
            const $label = $row.find('.atfp-engine-default');
            const $toggle = $row.find('.atfp-provider-toggle');
            const unconfigured = isProviderUnconfigured($row);
            const isDefault = $row.hasClass('is-default');

            $label.toggleClass('atfp-engine-default-disabled', unconfigured);
            $label.find('.atfp-engine-default-input').prop('disabled', unconfigured);
            $row.toggleClass('atfp-engine-unconfigured', unconfigured);

            const $body = $row.find('.atfp-chrome-ai-inline-body');

            if ($body.length) {
                $row.toggleClass('is-expanded', $toggle.prop('checked'));
                $body.toggle($toggle.prop('checked'));
            }

            if (isDefault) {
                $toggle.prop('disabled', true);
                return;
            }

            $toggle.prop('disabled', false).attr('title', '');
        });
    };

    atfpShowEffectiveDefault();
    atfpSyncProviderAvailability();

    const $engineList = $('.atfp-engine-list');

    if ($engineList.length && window.MutationObserver) {
        // The notice is appended, then shown or hidden by inline style, so both
        // kinds of change have to re-run the check.
        new MutationObserver(atfpSyncProviderAvailability).observe($engineList.get(0), {
            attributeFilter: ['style', 'class'],
            attributes: true,
            childList: true,
            subtree: true
        });
    }

    $(document).on('change', '.atfp-engine-default-input', function () {
        const $input = $(this);
        const provider = $input.val();
        const $list = $input.closest('.atfp-engine-list');
        const $row = $input.closest('.atfp-engine-row');
        const $toggle = $row.find('.atfp-provider-toggle');

        // Ready, supported providers can be made default in one click: turn
        // the engine on if it was off. Unconfigured / unsupported rows stay
        // locked by atfpSyncProviderAvailability.
        if (!$toggle.prop('checked') && !isProviderUnconfigured($row)) {
            $toggle.prop('checked', true);
        }

        $.ajax({
            url: atfpSettingsScriptData.ajax_url,
            type: 'POST',
            data: {
                action: 'atfp_update_default_provider',
                default_provider: provider,
                update_providers_key: $list.data('nonce')
            },
            success: function (response) {
                if (response.success === true) {
                    // Only one row can carry the default, so move the marker and
                    // the toggle lock that keeps the default provider enabled.
                    $('.atfp-engine-row').removeClass('is-default');
                    $('.atfp-engine-row .atfp-provider-toggle').prop('disabled', false).attr('title', '');

                    $row.addClass('is-default');
                    $toggle.prop('checked', true).prop('disabled', true);
                    atfpSyncProviderAvailability();
                    return;
                }

                // Restore whichever row the server still considers the default.
                $input.prop('checked', false);
                $('.atfp-engine-row.is-default').find('.atfp-engine-default-input').prop('checked', true);
                console.error(response.data && response.data.message ? response.data.message : response.data);
            },
            error: function () {
                $input.prop('checked', false);
                $('.atfp-engine-row.is-default').find('.atfp-engine-default-input').prop('checked', true);
                console.error('Could not save the default translation provider.');
            }
        });
    });

    /**
     * Load the walkthrough embed only once the viewer asks for it, so the
     * dashboard makes no third-party request on page load.
     */
    $(document).on('click', '.atfp-dashboard-video-frame', function () {
        const $frame = $(this);
        const $video = $frame.closest('.atfp-dashboard-video');
        const videoId = $video.data('video-id');

        // Already swapped for the embed, so let the player handle the click.
        if ($frame.find('iframe').length) {
            return;
        }

        if (!videoId || !$frame.length) {
            return;
        }

        const $iframe = $('<iframe></iframe>', {
            src: 'https://www.youtube.com/embed/' + encodeURIComponent(videoId) + '?autoplay=1',
            title: $video.data('video-title') || '',
            allow: 'accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share',
            allowfullscreen: 'allowfullscreen',
            referrerpolicy: 'strict-origin-when-cross-origin'
        });

        $frame.empty().append($iframe);
    });

    if (typeof ChromeAINoticeFramework !== 'undefined' && typeof caisNoticeData !== 'undefined') {
        new ChromeAINoticeFramework({
            container: '#cais-chrome-setup-container',
            dataVar: 'caisNoticeData',
            providerTypes: ['chrome', 'edge'],
            cardSelectorPattern: '.atfp-card-{type}-built-in-ai',
            toggleSelectorPattern: '.atfp-card-{type}-built-in-ai .atfp-provider-toggle',
            configureBtnSelectorPattern: '.atfp-{type}-configure-button',
            noticeClassPattern: 'atfp-{type}-configure-notice'
        });
    }
});


/**
 * "Test Connection" popup of the Chrome AI and Edge AI setup on the Dashboard tab.
 *
 * The button of the setup box raises `cais:test-connection` with what the popup needs: the name of the
 * browser AI, the languages whose packs are installed and a translate() function that runs in the browser.
 */
jQuery(function ($) {
    const config = window.atfpSettingsScriptData && window.atfpSettingsScriptData.test_translation;
    const $modal = $('#atfp-test-modal');

    if (!config || !$modal.length) {
        return;
    }

    const texts = config.texts || {};
    const $target = $('#atfp-test-target');
    const $sample = $('#atfp-test-sample');
    const $charCount = $('#atfp-test-char-count');
    const $output = $('#atfp-test-output');
    const $note = $('#atfp-test-note');
    const $runBtn = $('#atfp-test-run');
    const $providerName = $('#atfp-test-provider-name');
    const $modelName = $('#atfp-test-model-name');
    let tester = null;
    let cancelled = false;

    const fillTargets = (languages) => {
        $target.empty();

        languages.forEach((language) => {
            $target.append($('<option></option>').attr('value', language.code).text(language.name));
        });
    };

    const updateCharCount = () => {
        if (texts.charCount) {
            $charCount.text(texts.charCount.replace('%1$d', $sample.val().length).replace('%2$d', config.maxLength || 0));
        }
    };

    const updateRunButtonState = () => {
        $runBtn.prop('disabled', !$target.children().length || !$sample.val().trim());
    };

    const resetOutput = () => {
        $output.removeClass('cais-out-ok cais-out-error')
            .html($('<span class="cais-placeholder cais-muted"></span>').text(texts.outPlaceholder || ''));
        $note.text('');
        $modal.find('.atfp-test-modal-error').remove();
    };

    const showError = (message, detail) => {
        $output.removeClass('cais-out-ok').addClass('cais-out-error').text(texts.failed || 'The test failed.');

        const $box = $('<div class="atfp-test-modal-error"></div>').text(message || '');

        if (detail && detail !== message) {
            $box.append($('<span class="atfp-test-modal-error-detail"></span>').text(detail));
        }

        $modal.find('.atfp-test-modal-error').remove();
        $modal.find('.atfp-test-modal-body').append($box);
    };

    const finishRun = () => {
        $runBtn.prop('disabled', false).text(texts.run || 'Run test');
    };

    const closeModal = () => {
        cancelled = true;
        $modal.addClass('atfp-hidden').attr('aria-hidden', 'true');
        finishRun();
    };

    const openModal = (detail) => {
        tester = detail;
        cancelled = false;
        $providerName.text(detail.providerName);
        $modelName.text(detail.providerName + ' Translation');
        fillTargets(detail.languages || []);
        resetOutput();
        updateCharCount();
        $modal.removeClass('atfp-hidden').attr('aria-hidden', 'false');

        if (!$target.children().length) {
            showError(texts.noLanguages || '');
            $runBtn.prop('disabled', true);
            return;
        }

        updateRunButtonState();
        $target.trigger('focus');
    };

    const runTest = () => {
        const targetLanguage = $target.val();

        if (!tester || !targetLanguage || !$sample.val().trim()) {
            return;
        }

        resetOutput();
        cancelled = false;
        $runBtn.prop('disabled', true).text(texts.running || 'Translating...');
        $output.html($('<span class="cais-muted"></span>').text(texts.running || 'Translating...'));

        tester.translate($sample.val(), targetLanguage).then((result) => {
            if (cancelled) {
                return;
            }

            $output.removeClass('cais-out-error').addClass('cais-out-ok').text(result.translation);
            $note.text(result.note);
            finishRun();
        }).catch((error) => {
            if (cancelled) {
                return;
            }

            showError(tester.errorMessage, error && error.message);
            finishRun();
        });
    };

    // Raised by the Test Connection button of the Chrome AI or Edge AI card.
    document.addEventListener('cais:test-connection', (event) => openModal(event.detail));

    $modal.on('click', '.atfp-test-modal-close', closeModal);

    // Backdrop click, but not clicks inside the dialog.
    $modal.on('click', function (event) {
        if (event.target === this) {
            closeModal();
        }
    });

    $(document).on('keyup', (event) => {
        if ('Escape' === event.key && !$modal.hasClass('atfp-hidden')) {
            closeModal();
        }
    });

    $runBtn.on('click', runTest);
    $target.on('change', resetOutput);
    $sample.on('input', () => {
        updateCharCount();
        updateRunButtonState();
    });
});
