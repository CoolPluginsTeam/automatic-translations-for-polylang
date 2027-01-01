/**
 * The providers of the popup: what each card shows and how a card finds out that its provider can not be used here.
 *
 * A provider is named by its id in the queue (`yandex-translate`, `google-translate`, `chrome-built-in-ai`, `edge-built-in-ai`). The
 * cards of OpenAI, Gemini and DeepL are not providers of this plugin: they only point to AutoPoly Pro. The Yandex list and the
 * translators of the browser are the ones of the browser worker.
 */
import { __, sprintf } from '@wordpress/i18n';
import { supportsLanguage } from '../engines';
import { browserKind, BUILT_IN_LABELS } from '../translator';
import ChromeAiTranslator from './local-ai-translator';
import googleLanguages from '../google-languages';

/**
 * The providers that have a card, in the order of the cards. The Edge card is shown only in a browser that is not Edge or Chrome (it
 * promotes the Edge built-in AI there, after the other cards); the card of Chrome is the card of Edge in Edge.
 *
 * @return {Object[]} `id`, `title`, `short` (the name on the card), `label` (the name in the progress of step 2), `logo`, `docs` (the
 *                    page of the documentation) and `docsContent` (its utm content) and, for the cards of AutoPoly Pro, `pro`.
 */
export const providerList = () => {
    const kind = browserKind();
    const edge = 'Edge' === kind;
    const list = [
        { id: 'google-translate', title: 'Google Translate', short: 'Google', label: 'Google Translate', logo: 'google.png', docs: 'google-translate-for-polylang', docsContent: 'popup_google' },
        { id: 'yandex-translate', title: 'Yandex Translate', short: 'Yandex', label: 'Yandex Translate', logo: 'yandex.png', docs: 'yandex-translate-for-polylang', docsContent: 'popup_yandex' },
        {
            id: 'chrome-built-in-ai',
            title: edge ? BUILT_IN_LABELS['edge-built-in-ai'] : BUILT_IN_LABELS['chrome-built-in-ai'],
            short: edge ? 'Edge AI' : 'Chrome AI',
            label: edge ? 'Edge AI Translator' : 'Chrome AI Translator',
            logo: edge ? 'edge.png' : 'chrome.png',
            docs: edge ? 'microsoft-edge-ai-polylang-translation' : 'chrome-ai-translation-polylang',
            docsContent: edge ? 'popup_edge' : 'popup_chrome',
        },
    ];

    if ('Other' === kind) {
        list.push({ id: 'edge-built-in-ai', title: BUILT_IN_LABELS['edge-built-in-ai'], short: 'Edge AI', label: 'Edge AI Translator', logo: 'edge.png', docs: 'microsoft-edge-ai-polylang-translation', docsContent: 'popup_edge' });
    }

    return list;
};

/**
 * The cards that only point to AutoPoly Pro. They can not be chosen: their state is never ok and their link opens the page of the Pro
 * plugin.
 *
 * @return {Object[]} `id`, `title`, `short`, `label`, `logo` and `pro`.
 */
export const proList = () => [
    { id: 'openai', title: 'OpenAI Model', short: 'OpenAI', label: 'OpenAI', logo: 'openai.png', pro: true, docs: 'translate-via-open-ai-polylang', docsContent: 'popup_openai' },
    { id: 'gemini', title: 'Gemini Model', short: 'Gemini', label: 'Gemini', logo: 'gemini.png', pro: true, docs: 'translate-via-gemini-ai-polylang', docsContent: 'popup_gemini' },
    { id: 'deepl', title: 'DeepL Model', short: 'DeepL', label: 'DeepL', logo: 'deepl.png', pro: true, docs: 'translate-via-deepl-polylang', docsContent: 'popup_deepl' },
];

/**
 * The name of a language for a message.
 *
 * @param {Object} config The popup config.
 * @param {string} slug   Language slug.
 * @return {string}
 */
const nameOf = (config, slug) => (config.languages[slug] && config.languages[slug].name) || slug;

/**
 * Whether a provider can be used for the languages of this popup.
 *
 * @param {Object} provider An item of providerList().
 * @param {Object} config   The popup config: `sourceLang`, `targetLang` and `languages` (name and locale by slug).
 * @return {Promise<Object>} `ok`, and when not: `action` (`error` for a reason that the card can show), `message`
 *                           (HTML, the text of the error box as it was before) and `title`.
 */
export const checkProvider = async (provider, config) => {
    const { sourceLang, targetLang, languages } = config;
    const target = nameOf(config, targetLang);
    const fail = (message, title) => ({ ok: false, action: 'error', message, title });
    // The text of the error boxes as it was before: a red line with the name of the language in bold.
    const line = (text, name) => `<p style={{ fontSize: '1rem', color: '#ff4646' }}>${sprintf(text, `<strong>${name}</strong>`)}</p>`;

    switch (provider.id) {
        case 'yandex-translate':
            return supportsLanguage('yandex-translate', targetLang)
                ? { ok: true }
                : fail(line(__('Yandex Translate does not support the target language: %s.', 'automatic-translations-for-polylang'), target), __('Yandex Translate', 'automatic-translations-for-polylang'));

        case 'google-translate': {
            const code = 'zh' === targetLang && languages.zh && languages.zh.locale ? languages.zh.locale.replace('_', '-') : targetLang;

            return googleLanguages().includes(code)
                ? { ok: true }
                : fail(line(__('Google Translate does not support the target language: %s.', 'automatic-translations-for-polylang'), target), __('Google Translate', 'automatic-translations-for-polylang'));
        }

        case 'chrome-built-in-ai':
        case 'edge-built-in-ai': {
            // The check and the texts are the ones of the error box as it was before: the browser, the language and the language pack.
            const status = await ChromeAiTranslator.languageSupportedStatus(sourceLang, targetLang, target, nameOf(config, sourceLang), () => {});

            if (true === status) {
                return { ok: true };
            }

            const edgeCard = 'edge-built-in-ai' === provider.id;

            return fail(edgeCard ? status.edge || status : status.chrome || status, edgeCard || 'Edge' === browserKind() ? __('Edge AI Translator', 'automatic-translations-for-polylang') : __('Chrome AI Translator', 'automatic-translations-for-polylang'));
        }

        default:
            return { ok: false, action: 'error', message: '' };
    }
};
