/**
 * Step 2 of the popup: the table of the lines, the progress while the lines are translated, the edit of a cell and Update Content. The
 * markup and the classes are the ones of the popup. A line is shown as the engine has it: a tag of the page is `<x1>...</x1>` in the
 * source column and in the translation, and the tags must stay in an edited text.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * The cell of a translation that is being edited: a plain text box (nothing is read as HTML) with the buttons that copy the source
 * text into it, keep the text, or leave it as it was.
 *
 * @param {Object}   props         The props.
 * @param {string}   props.value   The text when the edit started.
 * @param {string}   props.source  The text of the source line.
 * @param {Function} props.onSave  Called with the new text.
 * @param {Function} props.onLeave Called when the edit is left without a change.
 * @return {JSX.Element}
 */
const CellEditor = ({ value, source, onSave, onLeave }) => {
    const box = useRef(null);

    useEffect(() => {
        if (box.current) {
            box.current.textContent = value;
            box.current.focus();
        }
    }, []);

    return (
        <>
            <div ref={box} className="atfp-content-editable" contentEditable="true" suppressContentEditableWarning style={{ width: '100%', minHeight: 40 }} />
            <div className="atfp-cell-actions">
                <button type="button" className="button button-small" onClick={() => { box.current.textContent = source; box.current.focus(); }}>
                    {__('Copy source', 'automatic-translations-for-polylang')}
                </button>{' '}
                <button type="button" className="button button-primary button-small" onClick={() => onSave(box.current.textContent)}>
                    {__('Save', 'automatic-translations-for-polylang')}
                </button>{' '}
                <button type="button" className="button button-small" onClick={onLeave}>
                    {__('Cancel', 'automatic-translations-for-polylang')}
                </button>
            </div>
        </>
    );
};

/**
 * A number for the message after the translation: 1.2K, 3.4M.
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
 * The grey placeholder that is shown while the session starts.
 *
 * @return {JSX.Element}
 */
const Skeleton = () => (
    <div className="atfp-skeleton-loader-wrapper">
        <div className="atfp_string_container">
            <table>
                <thead>
                    <tr>
                        <th className="notranslate">{__('S.No', 'automatic-translations-for-polylang')}</th>
                        <th className="notranslate">{__('Source Text', 'automatic-translations-for-polylang')}</th>
                        <th className="notranslate">{__('Translation', 'automatic-translations-for-polylang')}</th>
                    </tr>
                </thead>
                <tbody>
                    {[...Array(10)].map((_, index) => (
                        <tr key={index}>
                            <td><div className="atfp-skeleton-loader-mini" /></td>
                            <td><div className="atfp-skeleton-loader-mini" /></td>
                            <td><div className="atfp-skeleton-loader-mini" /></td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    </div>
);

/**
 * The progress over the table while the lines are translated: the text, the bar with its percentage and, when the lines are done, the
 * message of the characters that were translated.
 *
 * @param {Object}  props          The props.
 * @param {string}  props.provider The provider id (for the class names).
 * @param {string}  props.label    The name of the provider.
 * @param {number}  props.percent  The share of the lines that are translated, 0 to 100.
 * @param {number}  props.chars    The characters that were translated (shown when done).
 * @param {boolean} props.done     Whether the lines are done.
 * @return {JSX.Element}
 */
const Progress = ({ provider, label, percent, chars, done }) => (
    <div className="atfp_translate_progress" style={{ display: 'block' }}>
        {__('Automatic translation is in progress....', 'automatic-translations-for-polylang')}
        <br />
        {__('It will take few minutes, enjoy ☕ coffee in this time!', 'automatic-translations-for-polylang')}
        <br />
        <br />
        {__('Please do not leave this window or browser tab while translation is in progress...', 'automatic-translations-for-polylang')}
        <div id={`atfp-${provider}-progress-bar`} className="atfp-translate-progress-bar">
            <div className={`${provider}-translator_progress_bar`} style={{ backgroundColor: '#f3f3f3', borderRadius: 10, overflow: 'hidden', margin: '1.5rem auto', width: '50%' }}>
                <div
                    className={`${provider}-translator_progress`}
                    style={{ overflow: 'hidden', transition: 'width .2s ease-in-out', borderRadius: 10, textAlign: 'center', width: `${percent}%`, height: 20, boxSizing: 'border-box', backgroundColor: 'var(--wp-admin-theme-color, #2271b1)', color: '#fff', fontWeight: 600 }}
                >
                    {`${percent}%`}
                </div>
            </div>
            {done && chars > 0 && (
                <div className={`${provider}-translator-strings-count`} style={{ color: 'white' }}>
                    {__('Wahooo! You have saved your valuable time via auto translating ', 'automatic-translations-for-polylang')}
                    <strong>{shortNumber(chars)}</strong>
                    {__(' characters using ', 'automatic-translations-for-polylang')}
                    <strong>{sprintf(/* translators: %s: the name of a translation provider. */ __('%s Translator', 'automatic-translations-for-polylang'), label)}</strong>
                </div>
            )}
        </div>
    </div>
);

/**
 * One row of the table.
 *
 * @param {Object}   props           The props.
 * @param {number}   props.index     The position in the table.
 * @param {Object}   props.row       The row of the run.
 * @param {string}   props.edited    The text that the user saved in the cell, or undefined.
 * @param {boolean}  props.editing   Whether the cell is being edited.
 * @param {string}   props.imageUrl  The folder of the images.
 * @param {boolean}  props.pending   Whether the translation is still running.
 * @param {Function} props.onEdit    Called to start the edit of the cell.
 * @param {Function} props.onSave    Called with the new text of the cell.
 * @param {Function} props.onLeave   Called to leave the edit.
 * @return {JSX.Element|null}
 */
const Row = ({ index, row, edited, editing, imageUrl, pending, onEdit, onSave, onLeave }) => {
    if ('' === row.text.trim()) {
        return null;
    }

    const shown = undefined !== edited ? edited : row.translation;
    const classes = [];

    if (!editing && '' === shown) {
        classes.push('atfp-empty-translation-cell');
    }

    if (editing) {
        classes.push('atfp-editing-cell');
    }

    return (
        <tr>
            <td>{index + 1}</td>
            <td data-source="source_text">{row.text}</td>
            <td
                data-key={row.ref}
                data-string-type={row.field}
                data-translate-status={pending && '' === shown ? 'pending' : 'translated'}
                translate="no"
                className={classes.join(' ')}
                style={{ cursor: 'pointer' }}
                onClick={() => {
                    if (!editing) {
                        onEdit(row.ref);
                    }
                }}
            >
                {editing ? (
                    <CellEditor value={shown} source={row.text} onSave={(text) => onSave(row.ref, text)} onLeave={onLeave} />
                ) : (
                    <>
                        {'' !== shown ? shown : <img src={`${imageUrl}plus.png`} alt={__('Add translation', 'automatic-translations-for-polylang')} className="atfp-add-translation-icon" />}
                    </>
                )}
            </td>
        </tr>
    );
};

/**
 * The whole of step 2.
 *
 * @param {Object}   props           The props.
 * @param {Object}   props.config    The popup config.
 * @param {Object}   props.run       The state of the run (`phase`, `rows`, `message`, `counts`).
 * @param {Object}   props.provider  The provider of the run (`id` and `label`).
 * @param {string}   props.updateError Why Update Content failed, or an empty string.
 * @param {Object}   props.edited    The texts that the user saved, by ref.
 * @param {Function} props.onEdited  Called with the new `edited` object.
 * @param {boolean}  props.updating  Whether Update Content is running.
 * @param {Function} props.onUpdate  Called when Update Content is pressed.
 * @param {Function} props.onClose   Called by the close button.
 * @return {JSX.Element}
 */
const StringsStep = ({ config, run, provider, updateError, edited, onEdited, updating, onUpdate, onRetry, onClose }) => {
    const [editingRef, setEditingRef] = useState('');
    // The message of the lines that were not translated (as it was before) stays until Continue is pressed.
    const [continued, setContinued] = useState(false);
    const [hideDone, setHideDone] = useState(false);
    // The table follows the translation while it runs. The user may scroll it by hand: the table is left alone for a few seconds then.
    const tableBox = useRef(null);
    const handScrollUntil = useRef(0);
    const pending = 'running' === run.phase && run.counts.open > 0;
    const loading = 'idle' === run.phase || 'starting' === run.phase;
    // The run goes on after the last line is filled (the last send, the translators are let go) until the phase is `done`: the bar stays
    // the whole time, so it never disappears between the last line and the message of the characters.
    const working = 'running' === run.phase;

    // The lines that the provider translates (the rows that came filled from the page or the memory are not counted), for the bar and
    // for the message after it.
    const needed = run.rows.filter((row) => '' === row.from && '' !== row.text.trim() && 'error' !== row.state);
    const translated = needed.filter((row) => 'filled' === row.state);
    const percent = needed.length > 0 ? Math.min(100, Math.round((translated.length / needed.length) * 1000) / 10).toFixed(1) : '0.0';
    const chars = translated.reduce((sum, row) => sum + row.text.replace(/<\/?x\d+>/g, '').length, 0);

    // When the lines are done the bar stays for a few seconds with the message of the characters. It is shown from the
    // same render in which the phase turns `done` (no state is set by an effect first), so there is no moment without the bar.
    const finished = 'done' === run.phase && translated.length > 0 && !hideDone;

    // Lines that the provider could not translate: the message with the share that is done and the two ways to go on.
    const attempted = run.rows.filter((row) => '' === row.from && '' !== row.text.trim() && ('error' === row.state || 'filled' === row.state));
    const pendingRows = 'done' === run.phase && !continued ? attempted.filter((row) => 'error' === row.state) : [];
    const completedPercent = attempted.length > 0 ? Math.min(100, Math.round(((attempted.length - pendingRows.length) / attempted.length) * 1000) / 10).toFixed(1) : '0.0';
    const notCompletedPercent = Math.min(100, Math.round((100 - completedPercent) * 10) / 10).toFixed(1);
    const pendingKey = pendingRows.map((row) => row.ref).join(',');

    // The first line that is not translated yet is where the work is: the table scrolls to it when it is out of view, so the user
    // sees the translation come in while the bar runs.
    const followRef = working ? (needed.find((row) => 'filled' !== row.state) || { ref: '' }).ref : '';

    useEffect(() => {
        if ('' === followRef) {
            return undefined;
        }

        const timer = setTimeout(() => {
            const box = tableBox.current;

            if (!box || Date.now() < handScrollUntil.current) {
                return;
            }

            const cell = Array.from(box.querySelectorAll('td[data-key]')).find((item) => item.dataset.key === followRef);
            const line = cell ? cell.closest('tr') : null;

            if (!line) {
                return;
            }

            const area = box.getBoundingClientRect();
            const place = line.getBoundingClientRect();

            if (place.bottom > area.bottom) {
                box.scrollTo({ top: box.scrollTop + (place.bottom - area.bottom) + 8, behavior: 'smooth' });
            } else if (place.top < area.top) {
                box.scrollTo({ top: Math.max(0, box.scrollTop - (area.top - place.top) - 8), behavior: 'smooth' });
            }
        }, 250);

        return () => clearTimeout(timer);
    }, [followRef]);

    // The details of the error are in the console, as the message says.
    useEffect(() => {
        if (pendingRows.length > 0) {
            console.error('An error occurred during the translation:', pendingRows[0].error);
        }
    }, [pendingKey]);

    useEffect(() => {
        if ('done' !== run.phase) {
            setHideDone(false);

            return undefined;
        }

        const timer = setTimeout(() => setHideDone(true), 4000);

        return () => clearTimeout(timer);
    }, [run.phase]);

    return (
        <div className="modal-container" style={{ display: 'flex' }}>
            <div className="modal-content">
                <div className="modal-header">
                    <div className="modal-header-inner">
                        <span className="step-label">{__('STEP 2 OF 2', 'automatic-translations-for-polylang')}</span>
                        <h2>{__('Start Automatic Translation Process', 'automatic-translations-for-polylang')}</h2>
                    </div>
                    <button type="button" aria-label={__('Close', 'automatic-translations-for-polylang')} className="modal-close" onClick={onClose}>
                        &times;
                    </button>
                </div>
                {pendingRows.length > 0 && (
                    <div className="atfp-pending-request-message-container">
                        <div className="atfp-pending-request-message">
                            <div>
                                <p className="atfp-pending-request-message-heading">{__('Oops! Something went wrong during translation', 'automatic-translations-for-polylang')}</p>
                            </div>
                            <p>{__('To see more details, open your browser’s developer console.', 'automatic-translations-for-polylang')}</p>
                            <p>✅ {sprintf(__('You’ve translated %s of the strings.', 'automatic-translations-for-polylang'), `${completedPercent}%`)}</p>
                            <p>❌ {sprintf(__('%s of the strings are still not translated.', 'automatic-translations-for-polylang'), `${notCompletedPercent}%`)}</p>
                            <p><strong>{__('Next Steps:', 'automatic-translations-for-polylang')}</strong></p>
                            <p>{__('Click "Translate" to re-translate the remaining strings.', 'automatic-translations-for-polylang')}</p>
                            <p><strong>{__('OR', 'automatic-translations-for-polylang')}</strong></p>
                            <p>{__('Click "Continue" to proceed without translating the rest of the strings.', 'automatic-translations-for-polylang')}</p>
                        </div>
                        <div className="atfp-pending-request-message-buttons">
                            <button type="button" onClick={() => { setContinued(false); onRetry(); }}>{__('Translate', 'automatic-translations-for-polylang')}</button>
                            <button type="button" onClick={() => setContinued(true)}>{__('Continue', 'automatic-translations-for-polylang')}</button>
                        </div>
                    </div>
                )}
                <div className="modal-body">
                    {'failed' === run.phase && <div className="atfp-error-message">{run.message}</div>}
                    {'' !== updateError && <div className="atfp-error-message">{updateError}</div>}
                    {(working || finished) && <Progress provider={provider.id} label={provider.label} percent={percent} chars={chars} done={finished && !working} />}
                    {loading ? (
                        <Skeleton />
                    ) : (
                    <div
                        className="atfp_string_container"
                        ref={tableBox}
                        onWheel={() => { handScrollUntil.current = Date.now() + 4000; }}
                        onTouchMove={() => { handScrollUntil.current = Date.now() + 4000; }}
                    >
                        <table className="scrolldown" id="stringTemplate">
                            <thead>
                                <tr>
                                    <th className="notranslate">{__('S.No', 'automatic-translations-for-polylang')}</th>
                                    <th className="notranslate">{__('Source Text', 'automatic-translations-for-polylang')}</th>
                                    <th className="notranslate">{__('Translation', 'automatic-translations-for-polylang')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {run.rows.map((row, index) => (
                                    <Row
                                        key={row.ref}
                                        index={index}
                                        row={row}
                                        edited={edited[row.ref]}
                                        editing={editingRef === row.ref}
                                        imageUrl={config.imageUrl}
                                        pending={pending}
                                        onEdit={setEditingRef}
                                        onSave={(ref, text) => {
                                            onEdited({ ...edited, [ref]: text });
                                            setEditingRef('');
                                        }}
                                        onLeave={() => setEditingRef('')}
                                    />
                                ))}
                            </tbody>
                        </table>
                    </div>
                    )}
                </div>
                <div className="modal-footer">
                    <div className="atfp-string-footer-container">
                        <div className="save_btn_cont">
                            <button type="button" className="notranslate save_it button button-primary" disabled={pending || updating || 'done' !== run.phase} onClick={onUpdate}>
                                {updating ? __('Updating', 'automatic-translations-for-polylang') : __('Update Content', 'automatic-translations-for-polylang')}
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    );
};

export default StringsStep;
