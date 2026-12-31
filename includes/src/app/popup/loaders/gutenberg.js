/**
 * Update Content in the block editor: the title, the excerpt, the slug and the blocks are put into the editor in one step, and the custom
 * fields are filled in it. The user saves the page. Nothing is written on the server here.
 */
import { __ } from '@wordpress/i18n';

// The stores and the block parser of the editor are read at run time (window.wp), not imported: this module runs only in the block editor, and
// an import would make every screen that loads the app script load them too.

/**
 * Whether every block of a list, and every block inside them, is valid.
 *
 * @param {Object[]} blocks The parsed blocks.
 * @return {boolean}
 */
const allValid = (blocks) => blocks.every((block) => false !== block.isValid && allValid(block.innerBlocks || []));

/**
 * @param {Object} data The answer of `popup/result`: `title`, `excerpt`, `slug`, `content` (each empty when it was not translated) and `meta`.
 * @return {Promise<{notFilled: string[]}>} The custom fields that the editor has no field for.
 * @throws {Error} When the translated content can not be read as blocks; nothing is changed then.
 */
const apply = async (data) => {
    const { dispatch, select } = window.wp.data;
    const { parse } = window.wp.blocks;

    if (!select('core/editor') || !select('core/block-editor')) {
        throw new Error(__('The block editor is not ready.', 'automatic-translations-for-polylang'));
    }

    // The parts are checked before anything is set, so a part that does not fit leaves the editor as it is.
    const blocks = data.content ? parse(data.content) : null;

    if (null !== blocks && (0 === blocks.length || !allValid(blocks))) {
        throw new Error(__('The translated content could not be read as blocks. Nothing was changed.', 'automatic-translations-for-polylang'));
    }

    const edits = {};

    ['title', 'excerpt', 'slug'].forEach((key) => {
        if (data[key]) {
            edits[key] = data[key];
        }
    });

    if (Object.keys(edits).length > 0) {
        dispatch('core/editor').editPost(edits);
    }

    if (null !== blocks) {
        dispatch('core/block-editor').resetBlocks(blocks);
    }

    let notFilled = [];

    if (data.meta && Object.keys(data.meta).length > 0) {
        notFilled = (await import(/* webpackChunkName: "fill" */ '../fill')).default(data.meta).notFilled;
    }

    const editor = select('core/editor');
    const notices = dispatch('core/notices');

    // When only non-UI custom fields were staged, Gutenberg has no dirty attribute and keeps Update disabled; offer a one-click save.
    if (
        notFilled.length > 0
        && editor
        && 'function' === typeof editor.isEditedPostDirty
        && !editor.isEditedPostDirty()
        && 'function' === typeof editor.isEditedPostSaveable
        && editor.isEditedPostSaveable()
        && notices
        && 'function' === typeof notices.createNotice
    ) {
        notices.createNotice(
            'info',
            __('Custom fields were translated and are ready to save.', 'automatic-translations-for-polylang'),
            {
                id: 'atfpp-staged-meta-notice',
                isDismissible: true,
                actions: [
                    {
                        label: __('Save Custom Fields', 'automatic-translations-for-polylang'),
                        onClick: async () => {
                            await dispatch('core/editor').savePost();

                            if (editor.didPostSaveRequestSucceed && editor.didPostSaveRequestSucceed()) {
                                notices.removeNotice('atfpp-staged-meta-notice');
                            }
                        },
                    },
                ],
            }
        );
    }

    return { notFilled };
};

export default apply;