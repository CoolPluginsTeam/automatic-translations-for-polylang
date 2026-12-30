import { sprintf, __ } from "@wordpress/i18n";
import ChromeAiTranslator from "./local-ai/local-ai-translate";

/**
 * Maps a service key to the provider key stored by the dashboard toggles.
 */
const freeProviders = Object.freeze({
    google: 'google-translate',
    localAiTranslator: 'chrome-built-in-ai',
    edgeAiTranslator: 'edge-built-in-ai',
    yandex: 'yandex-translate',
});

/**
 * Browser that provides each built-in AI engine.
 *
 * The default is stored once per site but the setup screen runs in whatever
 * browser the user happens to open, so these two engines are only usable in
 * their own browser.
 */
const BROWSER_AI_OWNER = Object.freeze({
    'chrome-built-in-ai': 'Chrome',
    'edge-built-in-ai': 'Edge',
});

/**
 * Engine used when the saved default cannot run in the current browser.
 */
const FALLBACK_PROVIDER = 'google-translate';

/**
 * Resolves the engine chosen as default in the plugin settings to the service
 * key used by this module.
 *
 * A browser AI default only applies in the browser that provides it: Chrome's
 * built-in AI is unavailable in Edge, Edge's is unavailable in Chrome, and
 * neither runs anywhere else. In those cases this falls back to Google
 * Translate rather than pre-selecting an engine the browser cannot run.
 *
 * Returns null when no default is set, or when the engine it settles on is not
 * enabled, so the modal simply opens with nothing pre-selected.
 *
 * @since 1.5.0
 *
 * @return {?string} Service key, or null when there is nothing to pre-select.
 */
export const resolveDefaultService = () => {
    const settings = window.atfp_bulk_translate_object || {};
    const defaultProvider = settings.default_provider || '';

    if (!defaultProvider) {
        return null;
    }

    const browserType = ChromeAiTranslator.getBrowserType();
    const requiredBrowser = BROWSER_AI_OWNER[defaultProvider];
    const provider = requiredBrowser && requiredBrowser !== browserType
        ? FALLBACK_PROVIDER
        : defaultProvider;

    // Past the check above, a browser AI provider can only be the one this
    // browser serves through localAiTranslator.
    const serviceKey = {
        'chrome-built-in-ai': 'localAiTranslator',
        'edge-built-in-ai': 'localAiTranslator',
        'google-translate': 'google',
        'yandex-translate': 'yandex',
    }[provider];

    if (!serviceKey) {
        return null;
    }

    const activeProviders = settings.active_providers || [];

    return activeProviders.includes(freeProviders[serviceKey]) ? serviceKey : null;
};

/**
 * Provides the same translation services as automatic translation.
 */
export default (props) => {
    props=props || {};
    const { Service = false, openErrorModalHandler=()=>{}, prefix='' } = props;
    const activeProviders = window.atfp_bulk_translate_object.active_providers || [];
    const browserType = ChromeAiTranslator.getBrowserType();
    const refrenceText = window.atfp_bulk_translate_object.refrence_text;
    const proVersionUrl = window.atfp_bulk_translate_object.pro_version_url;

    const Services = {
        google: {
            title: "Google Translate",
            serviceLabel: "Google Translate",
            Docs: "https://docs.coolplugins.net/doc/google-translate-for-polylang/?"+refrenceText+"&utm_medium=inside&utm_campaign=docs&utm_content=bulk_google",
            ButtonDisabled: props.googleButtonDisabled,
            ErrorMessage: props.googleButtonDisabled ? <div className={`${prefix}-provider-error`} onClick={() => openErrorModalHandler(props.googleButtonDisabled)}>{__('View Error', 'automatic-translations-for-polylang')}</div> : <></>,
            Logo: 'google.png',
        },
        localAiTranslator: {
            title: browserType === 'Edge' ? "Edge Built-in AI" : "Chrome Built-in AI",
            serviceLabel: browserType === 'Edge' ? "Edge AI Translator" : "Chrome AI Translator",
            Docs: browserType === 'Edge' ? "https://docs.coolplugins.net/doc/microsoft-edge-ai-polylang-translation/?"+refrenceText+"&utm_medium=inside&utm_campaign=docs&utm_content=bulk_translate_edge" : "https://docs.coolplugins.net/doc/chrome-ai-translation-polylang/?"+refrenceText+"&utm_medium=inside&utm_campaign=docs&utm_content=bulk_translate_chrome",
            ButtonDisabled: props.localAiTranslatorButtonDisabled,
            ErrorMessage: props.localAiTranslatorButtonDisabled ? <div className={`${prefix}-provider-error`} onClick={() => openErrorModalHandler(props.localAiTranslatorButtonDisabled)}>{__('View Error', 'automatic-translations-for-polylang')}</div> : <></>,
            Logo: browserType === 'Edge' ? 'edge.png' : 'chrome.png',
        },
        edgeAiTranslator: {
            title: "Edge Built-in AI",
            serviceLabel: "Edge AI Translator",
            Docs: "https://docs.coolplugins.net/doc/microsoft-edge-ai-polylang-translation/?"+refrenceText+"&utm_medium=inside&utm_campaign=docs&utm_content=bulk_translate_edge",
            ButtonDisabled: props.edgeAiTranslatorButtonDisabled,
            ErrorMessage: props.edgeAiTranslatorButtonDisabled ? <div className={`${prefix}-provider-error`} onClick={() => openErrorModalHandler(props.edgeAiTranslatorButtonDisabled)}>{__('View Error', 'automatic-translations-for-polylang')}</div> : <></>,
            Logo: "edge.png",
        },
        yandex: {
            title: "Yandex Translate",
            serviceLabel: "Yandex Translate",
            Docs: "https://docs.coolplugins.net/doc/yandex-translate-for-polylang/?"+refrenceText+"&utm_medium=inside&utm_campaign=docs&utm_content=bulk_yandex",
            ButtonDisabled: props.yandexButtonDisabled,
            ErrorMessage: props.yandexButtonDisabled ? <div className={`${prefix}-provider-error`} onClick={() => openErrorModalHandler(props.yandexButtonDisabled)}>{__('View Error', 'automatic-translations-for-polylang')}</div> : <></>,
            Logo: 'yandex.png',
        },
        openai_ai: {
            title: "OpenAI Model",
            serviceLabel: "OpenAI",
            Docs: "https://docs.coolplugins.net/doc/translate-via-open-ai-polylang/?"+refrenceText+"&utm_medium=inside&utm_campaign=docs&utm_content=bulk_openai",
            ButtonDisabled: true,
            ErrorMessage: <a className={`${prefix}-provider-btn-pro`} href={`${proVersionUrl}?${refrenceText}&utm_medium=inside&utm_campaign=get_pro&utm_content=bulk_openai`} target="_blank">{__('Buy Pro', 'automatic-translations-for-polylang')}</a>,
            Logo: 'openai.png'
        },
        google_ai: {
            title: "Gemini Model",
            serviceLabel: "Gemini",
            Docs: "https://docs.coolplugins.net/doc/translate-via-gemini-ai-polylang/?"+refrenceText+"&utm_medium=inside&utm_campaign=docs&utm_content=bulk_gemini",
            ButtonDisabled: true,
            ErrorMessage: <a className={`${prefix}-provider-btn-pro`} href={`${proVersionUrl}?${refrenceText}&utm_medium=inside&utm_campaign=get_pro&utm_content=bulk_gemini`} target="_blank">{__('Buy Pro', 'automatic-translations-for-polylang')}</a>,
            Logo: 'gemini.png'
        },
        deepl_ai: {
            title: "DeepL Model",
            serviceLabel: "DeepL",
            Docs: "https://docs.coolplugins.net/doc/translate-via-deepl-polylang/?"+refrenceText+"&utm_medium=inside&utm_campaign=docs&utm_content=bulk_deepl",
            ButtonDisabled: true,
            ErrorMessage: <a className={`${prefix}-provider-btn-pro`} href={`${proVersionUrl}?${refrenceText}&utm_medium=inside&utm_campaign=get_pro&utm_content=bulk_deepl`} target="_blank">{__('Buy Pro', 'automatic-translations-for-polylang')}</a>,
            Logo: 'deepl.png'
        },
    };

    if(browserType !== 'Other') {
        delete Services.edgeAiTranslator;
    }

    Object.keys(freeProviders).forEach(provider => {
        if (!activeProviders.includes(freeProviders[provider])) {
          delete Services[provider];
        }
    });

    if (!Service) {
        return Services;
    }
    return Services[Service];
};
