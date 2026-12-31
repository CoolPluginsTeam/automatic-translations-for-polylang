import { createPortal, useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import ErrorBox from './ErrorBox';
import SettingsStep from './SettingsStep';
import StringsStep from './StringsStep';
import { checkProvider, providerList, proList } from './providers';
import { createRun } from './run';

// The editors that Update Content can put the translation into. Each loader is a chunk of its own.
const LOADERS = {
    gutenberg: () => import(/* webpackChunkName: "loader-gutenberg" */ './loaders/gutenberg'),
    elementor: () => import(/* webpackChunkName: "loader-elementor" */ './loaders/elementor'),
};

/**
 * The popup of the editor. Step 1 is the choice of the provider. When a card can not be used, the box
 * that says why replaces the step until the user goes back. Start Translation opens step 2 (the table), and the run asks the server for the
 * batches while the table shows the lines.
 *
 * @param {Object}      props                 The props.
 * @param {Object}      props.config          The config of the popup (see index.js).
 * @param {HTMLElement} props.stringsContainer The element of step 2 (the stylesheet is written for its id).
 * @param {Function}    props.onClose         Called when the popup is closed.
 * @return {JSX.Element}
 */
const Popup = ({ config, stringsContainer, onClose }) => {
    const [providers] = useState(() => providerList().filter((provider) => config.activeProviders.includes(provider.id)));
    const [states, setStates] = useState({});
    const [selected, setSelected] = useState('');
    const [proCards] = useState(() => proList());
    const [errorId, setErrorId] = useState('');
    const [step, setStep] = useState('settings');
    const [run, setRun] = useState({ phase: 'idle', rows: [], message: '', counts: { done: 0, open: 0, errors: 0 } });
    const [edited, setEdited] = useState({});
    const [updating, setUpdating] = useState(false);
    const [updateError, setUpdateError] = useState('');
    const runner = useRef(null);

    // Every card is checked once: a card whose provider can not be used here says why, the others can be chosen. The default provider
    // of the settings is chosen when it can be used.
    useEffect(() => {
        let alive = true;

        providers.forEach((provider) => {
            checkProvider(provider, config).then((state) => {
                if (!alive) {
                    return;
                }

                setStates((previous) => ({ ...previous, [provider.id]: state }));

                if (state.ok && provider.id === config.defaultProvider) {
                    setSelected((current) => current || provider.id);
                }
            });
        });

        return () => {
            alive = false;
        };
    }, []);

    const close = () => {
        if (runner.current) {
            runner.current.close();
        }

        onClose();
    };

    const startTranslation = () => {
        if (!selected) {
            return;
        }

        // Translate in the message of the lines that were not translated: the run before is closed and a new one takes the rest.
        if (runner.current) {
            runner.current.close();
        }

        runner.current = createRun(config, setRun);
        setStep('strings');
        runner.current.start(selected);
    };

    // Update Content: the server checks the cells that the user edited and gives the data of the page, and the loader of the editor puts
    // it into the editor. The popup closes when everything was applied (any custom fields that the editor has no field for are written by
    // the server when the page is saved).
    const updateContent = async () => {
        setUpdating(true);
        setUpdateError('');

        try {
            const response = await runner.current.result(edited);

            if (200 !== response.status) {
                setUpdateError((response.data && response.data.message) || __('The content could not be updated.', 'automatic-translations-for-polylang'));
            } else if (!LOADERS[config.editor]) {
                setUpdateError(__('This editor is not supported by the translation popup yet.', 'automatic-translations-for-polylang'));
            } else {
                await (await LOADERS[config.editor]()).default(response.data);

                // The editor holds the translation now; entry.js hides the Translate box when the page is saved.
                document.dispatchEvent(new CustomEvent('atfpp:content-updated'));
                close();

                return;
            }
        } catch (error) {
            setUpdateError(error && error.message ? error.message : __('The connection to the server failed.', 'automatic-translations-for-polylang'));
        }

        setUpdating(false);
    };

    if ('strings' === step) {
        return createPortal(
            <StringsStep
                config={config}
                run={run}
                provider={providers.find((item) => item.id === selected) || { id: selected, label: selected }}
                updateError={updateError}
                edited={edited}
                onEdited={setEdited}
                updating={updating}
                onUpdate={updateContent}
                onRetry={startTranslation}
                onClose={close}
            />,
            stringsContainer
        );
    }

    const failed = errorId ? providers.find((provider) => provider.id === errorId) : null;

    if (failed) {
        return <ErrorBox title={__('AI Translation Error', 'automatic-translations-for-polylang')} message={(states[errorId] && states[errorId].message) || ''} onClose={() => setErrorId('')} />;
    }

    return (
        <div className="modal-container" style={{ display: 'flex' }}>
            <SettingsStep
                config={config}
                providers={providers}
                proCards={proCards}
                states={states}
                selected={selected}
                onSelect={setSelected}
                onError={setErrorId}
                onStart={startTranslation}
                onClose={close}
            />
        </div>
    );
};

export default Popup;