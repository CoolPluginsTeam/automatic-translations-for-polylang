/**
 * How the editor reaches the popup: the "Translate Now" question that is shown when a translation is opened, the Translate Page button
 * of the meta box and the Translate button of the Elementor editor. They all open the popup (`window.ATFPP_Popup.open()`, so the popup
 * stays one chunk). This module is a chunk of its own that is loaded only on an editor screen that has `window.atfppApp` (see
 * ATFPP_App_Assets).
 */
import { __, sprintf } from '@wordpress/i18n';

// The button of the meta box of the block editor.
const BUTTON = 'a#atfp-translate-button';
const PROMPT_ID = 'atfp-modal-open-warning-wrapper';

/**
 * A small element, made without any HTML string, so no text is read as markup.
 *
 * @param {string}   tag        The tag name.
 * @param {Object}   attributes Attributes by name (`text` sets the text).
 * @param {Node[]}   children   The children.
 * @return {HTMLElement}
 */
const element = (tag, attributes = {}, children = []) => {
    const node = document.createElement(tag);

    Object.keys(attributes).forEach((name) => {
        if ('text' === name) {
            node.textContent = attributes[name];
        } else {
            node.setAttribute(name, attributes[name]);
        }
    });

    children.forEach((child) => node.append(child));

    return node;
};

/**
 * A number of characters for the card: 1.2K, 3.4M.
 *
 * @param {number} number The number.
 * @return {string|number}
 */
const shortNumber = (number) => {
    if (number >= 1000000) {
        return `${(number / 1000000).toFixed(1)}M`;
    }

    return number >= 1000 ? `${(number / 1000).toFixed(1)}K` : number;
};

/**
 * The card of the question that points to the bulk translation of AutoPoly Pro.
 *
 * @param {Object} app  The config of the popup (`imageUrl`, `proUrl`, `characters`).
 * @param {string} wand The url of the wand image.
 * @return {HTMLElement}
 */
const marketingCard = (app, wand) => {
    const children = [element('h4', { text: __('Translate Multiple Pages & Posts', 'automatic-translations-for-polylang') })];

    // The card tells a user who has translated a lot by hand about the bulk translation of Pro.
    if (app.characters > 100000) {
        children.push(
            element('p', { style: 'margin: 0 0 20px' }, [
                document.createTextNode(`${__('You’ve already translated', 'automatic-translations-for-polylang')} `),
                element('strong', { text: `${shortNumber(app.characters)}+` }),
                document.createTextNode(` ${__('characters manually.', 'automatic-translations-for-polylang')}`),
                element('br'),
                document.createTextNode(`${__('Save time by translating multiple posts and pages in multiple languages on one click with', 'automatic-translations-for-polylang')} `),
                element('strong', { text: __('Bulk Translation', 'automatic-translations-for-polylang') }),
                document.createTextNode('.'),
            ])
        );
    }

    children.push(
        element('div', { class: 'atfp-marketing-buttons' }, [
            element('a', { href: `${app.proUrl}popup_bulk_translate`, target: '_blank', rel: 'noopener noreferrer', class: 'atfp-marketing-btn atfp-primary-btn' }, [
                element('img', { src: wand, alt: 'AI', style: 'width: 20px; height: 20px; margin-right: 5px; filter: brightness(0) invert(1);' }),
                element('span', { class: 'atfp-btn-text', text: __('Get Pro for Bulk Translation', 'automatic-translations-for-polylang') }),
            ]),
        ])
    );

    return element('div', { class: 'atfp-marketing-card' }, children);
};

/**
 * The question of the first load: translate this page now, or close it and go on by hand.
 *
 * @param {Object}   app    The config of the popup (`imageUrl`, `postType`, `targetLang`, `languages`).
 * @param {Function} onYes  Called when Translate Now is pressed.
 * @return {HTMLElement}
 */
const prompt = (app, onYes) => {
    const wand = `${app.imageUrl}magic-wand.svg`;
    const language = app.languages[app.targetLang] ? app.languages[app.targetLang].name : app.targetLang;
    const close = element('button', { type: 'button', class: 'atfp-modal-close modal-close', 'aria-label': __('Close', 'automatic-translations-for-polylang'), text: '×' });
    const go = element('button', { type: 'button', class: 'atfp-translate-button button', id: 'atfp-translate-button' }, [
        element('img', { src: wand, alt: 'AI', style: 'width: 20px; height: 20px; margin-right: 5px; filter: brightness(0) invert(1);' }),
        document.createTextNode(__('Translate Now', 'automatic-translations-for-polylang')),
    ]);
    const root = element('div', { id: PROMPT_ID }, [
        element('div', { class: 'modal-container', style: 'display: flex' }, [
            element('div', { class: 'modal-content' }, [
                element('div', { class: 'modal-header' }, [
                    element('div', { class: 'atfp-modal-header-left' }, [
                        element('img', { src: wand, alt: 'AI', style: 'width: 20px; height: 20px; margin-right: 5px; filter: brightness(0) invert(0);' }),
                        element('h3', { text: __('AI Translation', 'automatic-translations-for-polylang') }),
                    ]),
                    close,
                ]),
                element('div', { class: 'atfp-modal-body' }, [
                    element('div', { class: 'atfp-main-section' }, [
                        element('p', {
                            // translators: 1: the post type, 2: the name of the target language.
                            text: sprintf(__('Would you like to duplicate your original %1$s content and have it automatically translated into %2$s?', 'automatic-translations-for-polylang'), app.postType, language),
                        }),
                        go,
                    ]),
                    marketingCard(app, wand),
                ]),
                element('div', { class: 'modal-footer-notice' }, [
                    element('span', { class: 'dashicons dashicons-warning' }),
                    element('p', {}, [element('em', { text: __('Note: close this popup if you do not want AI translation.', 'automatic-translations-for-polylang') })]),
                ]),
            ]),
        ]),
    ]);

    close.addEventListener('click', (event) => {
        event.preventDefault();
        root.remove();
    });
    go.addEventListener('click', () => {
        root.remove();
        onYes();
    });

    return root;
};

/**
 * Once the translation is in the editor, the button of the page is a Re-Translate button that points to AutoPoly Pro (this plugin does
 * not translate a page again). The meta box button of the block editor and the Elementor button are both found by the same selector.
 *
 * @param {Function} select Finds the buttons.
 * @return {void}
 */
const lockAfterUpdate = (select) => {
    document.addEventListener('atfpp:content-updated', () => {
        select().forEach((button) => {
            button.textContent = __('Re-Translate', 'automatic-translations-for-polylang');

            if ('INPUT' === button.nodeName) {
                button.value = __('Re-Translate', 'automatic-translations-for-polylang');
            }

            button.setAttribute('data-atfp-locked', 'true');
        });
    });
};

// The key that the confirm box of the screen before the builder leaves in the local storage when the user said Translate Now.
const CONFIRM_KEY = 'atfpElementorConfirmBox';

/**
 * Whether the user said Translate Now on the screen before the builder. The answer is used once.
 *
 * @param {Object} app The config of the popup (`targetId`, `targetLang`).
 * @return {boolean}
 */
const takeConfirm = (app) => {
    let answers = null;

    try {
        answers = JSON.parse(window.localStorage.getItem(CONFIRM_KEY));
    } catch (error) {
        return false;
    }

    const key = `${app.targetId}_${app.targetLang}`;

    if (!answers || 'object' !== typeof answers || !answers[key]) {
        return false;
    }

    delete answers[key];

    if (0 === Object.keys(answers).length) {
        window.localStorage.removeItem(CONFIRM_KEY);
    } else {
        window.localStorage.setItem(CONFIRM_KEY, JSON.stringify(answers));
    }

    return true;
};

const ELEMENTOR_BUTTON = 'atfp-translate-button';

/**
 * What a click on a Translate button does: open the popup, or, after Update Content, open the page of Pro that explains Re-Translate.
 *
 * @param {Object}   app       The config of the popup (`reTranslateUrl`).
 * @param {Function} openPopup Opens the popup.
 * @param {Element}  button    The button.
 * @return {void}
 */
const press = (app, openPopup, button) => {
    if ('true' === button.getAttribute('data-atfp-locked')) {
        window.open(app.reTranslateUrl, '_blank', 'noopener,noreferrer');

        return;
    }

    openPopup();
};

/**
 * Put the Translate button in the top bar of the Elementor editor, in front of the Publish or Update button, as the editor has always had
 * it. Elementor draws its top bar with React, after this script and again when the editor changes, so the button is put back whenever it
 * is gone.
 *
 * @param {Object}   app       The config that PHP put in `window.atfppApp`.
 * @param {Function} openPopup Opens the popup.
 * @return {void}
 */
const putElementorButton = (app, openPopup) => {
    const place = () => {
        const group = document.querySelector('.MuiButtonGroup-root.MuiButtonGroup-contained');
        const holder = group ? group.parentElement : null;

        if (!holder || holder.querySelector(`.${ELEMENTOR_BUTTON}`)) {
            return;
        }

        const locked = document.body.hasAttribute('data-atfp-updated');
        const button = element('button', { type: 'button', class: `elementor-button ${ELEMENTOR_BUTTON}`, name: 'atfp_meta_box_translate', text: locked ? __('Re-Translate', 'automatic-translations-for-polylang') : __('Translate', 'automatic-translations-for-polylang') });

        if (locked) {
            button.setAttribute('data-atfp-locked', 'true');
        }

        button.addEventListener('click', (event) => {
            event.preventDefault();
            press(app, openPopup, button);
        });

        holder.prepend(button);
    };

    place();

    let waiting = false;

    new window.MutationObserver(() => {
        if (waiting) {
            return;
        }

        waiting = true;

        window.requestAnimationFrame(() => {
            waiting = false;
            place();
        });
    }).observe(document.body, { childList: true, subtree: true });
};

/**
 * Wire the Elementor editor: the Translate button next to Publish or Update, and the popup opened by itself when the user said
 * Translate Now on the screen before.
 *
 * @param {Object} app The config that PHP put in `window.atfppApp`.
 * @return {void}
 */
const bootElementor = (app) => {
    const openPopup = () => window.ATFPP_Popup.open(app);

    document.addEventListener('atfpp:content-updated', () => document.body.setAttribute('data-atfp-updated', 'true'));
    lockAfterUpdate(() => Array.from(document.querySelectorAll(`.${ELEMENTOR_BUTTON}`)));
    putElementorButton(app, openPopup);

    if (!takeConfirm(app)) {
        return;
    }

    // The script can run before Elementor has made its editor and before the page is in it.
    const openWhenLoaded = () => {
        const editor = window.elementor;

        if (editor.documents && editor.documents.getCurrent && editor.documents.getCurrent()) {
            openPopup();
        } else {
            editor.on('document:loaded', openPopup);
        }
    };

    if (window.elementor) {
        openWhenLoaded();
    } else if (window.jQuery) {
        window.jQuery(window).one('elementor:init', openWhenLoaded);
    }
};

/**
 * Wire the editor screen.
 *
 * @param {Object} app The config that PHP put in `window.atfppApp`.
 * @return {void}
 */
export const boot = (app) => {
    // The page that this one was translated from is gone (it was deleted): there is nothing to translate from.
    if (!app.sourceId || !app.sourceLang) {
        const button = document.querySelector(BUTTON) || document.querySelector(`.${ELEMENTOR_BUTTON}`);

        if (button) {
            button.title = sprintf(
                // translators: %s: the post type.
                __('Parent %s may be deleted.', 'automatic-translations-for-polylang'),
                app.postType
            );
            button.setAttribute('disabled', 'disabled');
        }

        return;
    }

    if ('elementor' === app.editor) {
        bootElementor(app);

        return;
    }

    const openPopup = () => window.ATFPP_Popup.open(app);

    lockAfterUpdate(() => Array.from(document.querySelectorAll(BUTTON)));

    // The meta box is drawn after the editor, so the click is caught on the document.
    document.addEventListener('click', (event) => {
        const button = event.target && event.target.closest ? event.target.closest(BUTTON) : null;

        if (button) {
            event.preventDefault();
            press(app, openPopup, button);
        }
    });

    if (app.ask && !document.getElementById(PROMPT_ID)) {
        document.body.append(prompt(app, openPopup));
    }
};
