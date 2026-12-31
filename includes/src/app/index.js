/**
 * The browser worker of AutoPoly: it translates the jobs of the queue that need an open tab (Chrome AI, Edge AI, and the Google and
 * Yandex page widgets). The bulk modal uses it through `window.ATFPP_BrowserWorker`. The translation popup of the editor is
 * `window.ATFPP_Popup`.
 */
import { canRun, providersForThisTab, supportsLanguage } from './engines';
import { start } from './worker';
import { browserKind, getTranslator, translateLine } from './translator';

window.ATFPP_BrowserWorker = {
    /**
     * Start a worker (see worker.js).
     */
    start,

    /**
     * Whether this tab can translate with a provider of the queue. Without an id: whether this browser has the Translator API (the
     * built-in AI providers).
     *
     * @param {string} provider Provider id of the queue (optional).
     * @return {boolean}
     */
    canTranslate: (provider = 'chrome-built-in-ai') => canRun(provider),

    /**
     * The providers of the queue that this tab can translate with.
     *
     * @return {string[]}
     */
    providers: providersForThisTab,

    /**
     * Whether a provider offers a language (only Yandex can tell before the widget runs; the others answer true).
     *
     * @param {string} provider Provider id of the queue.
     * @param {string} slug     Polylang language slug.
     * @return {boolean}
     */
    supportsLanguage,

    /**
     * `Chrome`, `Edge` or `Other`.
     *
     * @return {string}
     */
    browserKind,

    /**
     * Get the translators of language pairs ready. Called from a click, so the browser may download a language pack; the worker
     * uses the same translators later.
     *
     * @param {string} from Source language slug.
     * @param {string[]} to Target language slugs.
     * @return {Promise<void>}
     */
    warmUp: async (from, to) => {
        await Promise.all((to || []).map((target) => getTranslator(from, target).catch(() => {})));
    },

    /**
     * Translate one line (used by the tests of the translate routine).
     *
     * @param {string} from     Source language slug.
     * @param {string} to       Target language slug.
     * @param {string} line     The `text` of a segment.
     * @return {Promise<string>} The translated line.
     */
    translateLine: async (from, to, line) => translateLine(await getTranslator(from, to), line, []),
};

/**
 * The popup of the editor. `open( config )` loads the popup chunk, opens the modal and answers with its handle (see popup/index.js for the
 * config).
 */
window.ATFPP_Popup = {
    open: (config) => import(/* webpackChunkName: "popup" */ './popup').then((module) => module.open(config)),
};

// An editor screen that has the popup (ATFPP_App_Assets) sets `window.atfppApp`: the question and the meta box button are wired in a
// chunk of its own, so the screens without it (the list screen) never load it.
if (window.atfppApp) {
    import(/* webpackChunkName: "entry" */ './popup/entry').then((module) => module.boot(window.atfppApp));
}
