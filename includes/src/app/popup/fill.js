/**
 * The custom fields of Update Content: their values are put into the fields of the editor itself, so the user
 * sees them and the editor saves them with the page. Nothing is saved on the server here. This module is loaded only when the result has
 * custom field values.
 */
// The data store of the editor is read at run time (window.wp.data), not imported: this module runs only in the editor, and an import would
// make every screen that loads the app script load the store too. The classic editor screen has no editor store, so every use is guarded.
const data = () => (window.wp && window.wp.data ? window.wp.data : null);

// The SEO plugins keep their text in a store of their own. For each key of the field, the function of the store that sets it.
const YOAST = {
    _yoast_wpseo_focuskw: (store, value) => store.setFocusKeyword(value),
    _yoast_wpseo_title: (store, value) => store.updateData({ title: value }),
    _yoast_wpseo_metadesc: (store, value) => store.updateData({ description: value }),
    _yoast_wpseo_bctitle: (store, value) => store.setBreadcrumbsTitle(value),
    '_yoast_wpseo_opengraph-title': (store, value) => store.setFacebookPreviewTitle(value),
    '_yoast_wpseo_opengraph-description': (store, value) => store.setFacebookPreviewDescription(value),
    '_yoast_wpseo_twitter-title': (store, value) => store.setTwitterPreviewTitle(value),
    '_yoast_wpseo_twitter-description': (store, value) => store.setTwitterPreviewDescription(value),
};

const RANK_MATH = {
    rank_math_focus_keyword: (store, value) => store.updateKeywords(value),
    rank_math_title: (store, value) => store.updateTitle(value),
    rank_math_description: (store, value) => store.updateDescription(value),
    rank_math_breadcrumb_title: (store, value) => store.updateBreadcrumbTitle(value),
    rank_math_facebook_title: (store, value) => store.updateFacebookTitle(value),
    rank_math_facebook_description: (store, value) => store.updateFacebookDescription(value),
    rank_math_twitter_title: (store, value) => store.updateTwitterTitle(value),
    rank_math_twitter_description: (store, value) => store.updateTwitterDescription(value),
};

/**
 * Set a field through the store of an SEO plugin.
 *
 * @param {Object} table The functions of the plugin by key.
 * @param {string} name  The name of the store.
 * @param {string} key   The meta key.
 * @param {string} value The text.
 * @return {boolean} Whether the field was set.
 */
const viaStore = (table, name, key, value) => {
    const store = table[key] && data() ? data().dispatch(name) : null;

    if (!store) {
        return false;
    }

    try {
        table[key](store, value);

        return true;
    } catch (error) {
        return false;
    }
};

/**
 * The meta key of an ACF field. ACF gives the name of a sub field only (`title`); the meta key holds the rows and the groups that the
 * field sits in (`rows_0_title`, `group_title`), so the key of the result is found by walking up from the field.
 *
 * @param {Object} field The ACF field.
 * @return {string} The meta key.
 */
const acfMetaKey = (field) => {
    let name = String(field.get('name') || '');
    let element = field.$el && field.$el[0] ? field.$el[0].parentElement : null;

    while (element) {
        const isRow = element.classList.contains('acf-row') || element.classList.contains('layout');
        const holder = isRow ? element.closest('.acf-field-repeater, .acf-field-flexible-content') : null;
        const id = isRow ? element.getAttribute('data-id') || '' : '';

        if (holder && /^row-\d+$/.test(id)) {
            // A row of a repeater or a layout of a flexible content: the name of its field and the number of the row.
            name = `${holder.getAttribute('data-name')}_${id.replace('row-', '')}_${name}`;
            element = holder;
        } else if (element.classList.contains('acf-field-group') && element.getAttribute('data-name')) {
            name = `${element.getAttribute('data-name')}_${name}`;
        }

        element = element.parentElement;
    }

    return name;
};

/**
 * Put a text into an ACF field. A WYSIWYG field takes paragraphs: the blank lines of the text become `<p>` the way the editor does it,
 * and the visual editor is told, so the Visual tab shows the paragraphs and the field is saved with them.
 *
 * @param {Object} field The ACF field.
 * @param {string} value The text.
 * @return {boolean} Whether the field took the text.
 */
const fillAcfField = (field, value) => {
    if ('function' !== typeof field.val) {
        return false;
    }

    if ('wysiwyg' !== field.get('type')) {
        field.val(value);

        return true;
    }

    const html = window.switchEditors && 'function' === typeof window.switchEditors.wpautop ? window.switchEditors.wpautop(value) : value;
    const input = 'function' === typeof field.$input ? field.$input()[0] : null;
    const editor = input && input.id && window.tinymce ? window.tinymce.get(input.id) : null;

    field.val(html);

    if (editor && !editor.isHidden()) {
        editor.setContent(html);
        editor.fire('change');
    }

    return true;
};

/**
 * Put the translated title of an ACF link field into the editor. The address and the target stay as they are.
 * The link is saved from its hidden title input, so that input has to hold the translated title.
 *
 * @param {Object} field The ACF field.
 * @param {Object} value The link, with `title`, `url` and `target`.
 * @return {boolean} Whether the title was set.
 */
const fillAcfLinkTitle = (field, value) => {
    if ('link' !== field.get('type') || !value || 'object' !== typeof value || Array.isArray(value) || 'string' !== typeof value.title) {
        return false;
    }

    const root = field.$el && field.$el[0] ? field.$el[0] : null;
    const input = root ? root.querySelector('input.input-title') : null;

    if (!input) {
        return false;
    }

    input.value = value.title;

    const label = root.querySelector('.link-title');

    if (label) {
        label.textContent = value.title;
    }

    const node = root.querySelector('a.link-node');

    if (node) {
        node.textContent = value.title;
    }

    input.dispatchEvent(new Event('change', { bubbles: true }));

    return true;
};

/**
 * Put the custom field values into the editor.
 *
 * @param {Object} meta Value by meta key (a text, or a list or tree of texts that only a field of the editor can take).
 * @return {{filled: string[], notFilled: string[]}} The keys that were set and the keys that the editor has no field for.
 */
const fillFields = (meta) => {
    const filled = [];
    const notFilled = [];
    const editor = data() ? data().select('core/editor') : null;
    const registered = editor && 'function' === typeof editor.getEditedPostAttribute ? editor.getEditedPostAttribute('meta') || {} : {};
    const edits = {};

    Object.keys(meta).forEach((key) => {
        const value = meta[key];
        const text = 'string' === typeof value;
        let done = false;

        if (text) {
            done = viaStore(YOAST, 'yoast-seo/editor', key, value) || viaStore(RANK_MATH, 'rank-math', key, value);
        }

        // A field that the REST API knows is part of the edits of the page: the editor sends it with the save.
        if (!done && Object.prototype.hasOwnProperty.call(registered, key)) {
            edits[key] = value;
            done = true;
        }

        // An ACF field, by its meta key (a field in a repeater, a flexible content or a group has the rows and groups in its key).
        if (!done && text && window.acf && 'function' === typeof window.acf.getFields) {
            const field = window.acf.getFields().find((item) => acfMetaKey(item) === key);

            if (field) {
                done = fillAcfField(field, value);
            }
        }

        // An ACF link field: its value is a list of title, address and target, so it is not a string.
        // Only the title is translated. It is put into the field, otherwise the editor saves the old title.
        if (!done && !text && window.acf && 'function' === typeof window.acf.getFields) {
            const field = window.acf.getFields().find((item) => acfMetaKey(item) === key);

            if (field) {
                done = fillAcfLinkTitle(field, value);
            }
        }

        // A row of the Custom Fields box of the classic form.
        if (!done && text) {
            const row = Array.from(document.querySelectorAll('#the-list input[name$="[key]"]')).find((input) => input.value === key);
            const box = row ? row.closest('tr').querySelector('textarea[name$="[value]"]') : null;

            if (box) {
                box.value = value;
                done = true;
            }
        }

        (done ? filled : notFilled).push(key);
    });

    if (Object.keys(edits).length > 0 && data()) {
        data().dispatch('core/editor').editPost({ meta: { ...registered, ...edits } });
    }

    return { filled, notFilled };
};

export default fillFields;