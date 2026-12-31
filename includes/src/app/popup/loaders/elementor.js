/**
 * Update Content in the Elementor editor: the translated element tree replaces the page in the editor with the commands of Elementor itself
 * (`document/elements/empty` and `document/elements/import`, the ones its template library uses), so the history of the editor holds the
 * change and Undo brings the old page back. The ids of the elements stay, because the ledger refs of a page name its elements by id. The
 * user saves the page with Update or Publish. Nothing is written on the server here.
 */
import { __ } from '@wordpress/i18n';

const COMMANDS = ['document/elements/empty', 'document/elements/import'];

/**
 * The editor of Elementor, or an error when it does not have what Update Content needs.
 *
 * @return {{editor: Object, commands: Object}}
 * @throws {Error} When the editor is not ready or is too old to have the commands.
 */
const editorOf = () => {
    const editor = window.elementor;
    const commands = window.$e;

    if (!editor || !editor.elements || 'function' !== typeof editor.getPreviewContainer || !commands || 'function' !== typeof commands.run || !commands.commands) {
        throw new Error(__('The Elementor editor is not ready.', 'automatic-translations-for-polylang'));
    }

    const known = 'function' === typeof commands.commands.getAll ? commands.commands.getAll() : [];

    if (!COMMANDS.every((name) => known.includes(name)) || !window.Backbone) {
        throw new Error(__('This version of Elementor can not take the translation. Please update Elementor.', 'automatic-translations-for-polylang'));
    }

    return { editor, commands };
};

/**
 * The element tree of the answer, checked before anything in the editor is changed.
 *
 * @param {string|Array} elements The answer of `popup/result`: the JSON of the tree, or the tree.
 * @return {Object[]} The tree.
 * @throws {Error} When it is not a list of elements that have an id and a type.
 */
const treeOf = (elements) => {
    let tree = elements;

    if ('string' === typeof tree) {
        try {
            tree = JSON.parse(tree);
        } catch (error) {
            tree = null;
        }
    }

    if (!Array.isArray(tree) || 0 === tree.length || !tree.every((node) => node && 'string' === typeof node.id && '' !== node.id && 'string' === typeof node.elType)) {
        throw new Error(__('The translated content could not be read as Elementor elements. Nothing was changed.', 'automatic-translations-for-polylang'));
    }

    return tree;
};

/**
 * Replace the page of the editor with a tree.
 *
 * @param {{editor: Object, commands: Object}} tools The editor and its commands.
 * @param {Object[]}                           tree  The tree.
 * @return {void}
 */
const replace = ({ commands }, tree) => {
    // The two commands are one item of the history of the editor (the way Elementor groups its own commands), so one Undo brings the old
    // page back. An editor that does not know the log still takes the two commands.
    let historyId = null;

    try {
        historyId = commands.internal('document/history/start-log', { type: 'add', title: __('Translation', 'automatic-translations-for-polylang') });
    } catch (error) {
        historyId = null;
    }

    try {
        commands.run('document/elements/empty', { force: true });
        commands.run('document/elements/import', { model: new window.Backbone.Model({ title: 'AutoPoly' }), data: { content: tree } });
    } finally {
        if (null !== historyId && undefined !== historyId) {
            commands.internal('document/history/end-log', { id: historyId });
        }
    }
};

/**
 * @param {Object} data The answer of `popup/result`: `title`, `excerpt`, `slug`, `elements` (the JSON of the tree, empty when the content was
 *                      not translated) and `meta`.
 * @return {Promise<{notFilled: string[]}>} The custom fields that the editor has no field for.
 * @throws {Error} When the translation can not be put into the editor; the page is as it was then.
 */
const apply = async (data) => {
    const tools = editorOf();
    const tree = data.elements ? treeOf(data.elements) : null;

    if (null !== tree) {
        const before = tools.editor.elements.toJSON({ remove: ['default', 'editSettings', 'defaultEditSettings'] });

        try {
            replace(tools, tree);
        } catch (error) {
            // Something went wrong in the middle: the page of before is put back, so the user never sees half a page.
            try {
                replace(tools, before);
            } catch (restoreError) {
                // The editor can not be put back by a command; the user still has Undo and the saved page.
            }

            throw new Error(__('The translated content could not be put into Elementor. Nothing was changed.', 'automatic-translations-for-polylang'));
        }

        // The media of the translated page are mapped to their translations when the page is saved (ATFPP_Elementor_Translate).
        if (window.elementorCommon && window.elementorCommon.ajax && 'function' === typeof window.elementorCommon.ajax.addRequestConstant) {
            window.elementorCommon.ajax.addRequestConstant('atfp_elementor_translation_publish', 'true');
        }
    }

    if (data.title && tools.editor.settings && tools.editor.settings.page && tools.editor.settings.page.model) {
        tools.editor.settings.page.model.setExternalChange('post_title', data.title);
    }

    // The SEO plugins keep their fields in a store of the editor and save them with a request of their own when the page is saved, which would
    // write the old text back over the translation, so those fields are filled here (fill.js sets what the editor has a field for).
    if (data.meta && Object.keys(data.meta).length > 0) {
        (await import(/* webpackChunkName: "fill" */ '../fill')).default(data.meta);
    }

    // The Elementor editor has no field for the slug or for the other custom fields (ACF and plain ones), so the server keeps them in the
    // record of Update Content and writes them when the page is saved (ATFPP_Edit_Tracking::write_staged()). Nothing is "not filled".
    return { notFilled: [] };
};

export default apply;
