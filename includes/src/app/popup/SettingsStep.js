/**
 * Step 1 of the popup: the choice of the provider.
 */
import { __ } from '@wordpress/i18n';
import { browserKind } from '../translator';

/**
 * One provider card.
 *
 * @param {Object}   props          The props.
 * @param {Object}   props.provider An item of providerList().
 * @param {Object}   props.state    `checking`, or the answer of checkProvider().
 * @param {boolean}  props.selected Whether this card is the chosen one.
 * @param {string}   props.imageUrl The folder of the logos.
 * @param {string}   props.proUrl   The page of AutoPoly Pro that the cards of the Pro providers open (the id of the card is added).
 * @param {string}   props.docsUtm  The utm_source part of the links to the documentation.
 * @param {Function} props.onSelect Called with the id when a usable card is chosen.
 * @param {Function} props.onError  Called with the id when the error of a card is opened.
 * @return {JSX.Element}
 */
const Card = ({ provider, state, selected, imageUrl, proUrl, docsUtm, onSelect, onError }) => {
    const checking = Boolean(state.checking);
    const disabled = checking || false === state.ok || Boolean(provider.pro);
    const classes = ['atfp-provider-card'];

    if (disabled) {
        classes.push('atfp-provider-card-disabled');
    }

    if (selected) {
        classes.push('atfp-provider-card-selected');
    }

    if (['chrome-built-in-ai', 'edge-built-in-ai'].includes(provider.id) && 'Other' === browserKind()) {
        classes.push('atfp-provider-browser-other');
    }

    const click = () => {
        if (checking || provider.pro) {
            return;
        }

        if (false === state.ok && 'error' === state.action) {
            onError(provider.id);
        } else if (state.ok) {
            onSelect(provider.id);
        }
    };

    return (
        <div
            className={classes.join(' ')}
            data-service={provider.id}
            onClick={click}
            onKeyDown={(event) => {
                if ('Enter' === event.key || ' ' === event.key) {
                    event.preventDefault();
                    click();
                }
            }}
            role="button"
            tabIndex={0}
            aria-pressed={selected}
            id={`atfp-provider-card-${provider.id}`}
        >
            <div className="atfp-provider-card-body">
                <span className="atfp-provider-card-icon" aria-hidden="true">
                    <img src={`${imageUrl}${provider.logo}`} alt="" />
                </span>
                <span className="atfpp-provider-card-text">
                    <span className="atfp-provider-card-name">{provider.short || provider.title}</span>
                    <span className="atfpp-provider-card-status">
                        {checking && (
                            <span className="atfpp-provider-card-checking">
                                <span className="atfp-provider-loading-spinner" />
                                {__('Loading...', 'automatic-translations-for-polylang')}
                            </span>
                        )}
                        {!checking && state.ok && __('Ready to use', 'automatic-translations-for-polylang')}
                        {!checking && false === state.ok && 'error' === state.action && <span className="atfp-provider-error">{__('View Error', 'automatic-translations-for-polylang')}</span>}
                        {provider.pro && (
                            <a className="atfp-provider-btn-pro" href={`${proUrl}${provider.id}`} target="_blank" rel="noopener noreferrer" onClick={(event) => event.stopPropagation()}>
                                {__('Buy Pro', 'automatic-translations-for-polylang')}
                            </a>
                        )}
                    </span>
                    {provider.docs && (
                        <span className="atfp-provider-card-actions">
                            <a
                                className="atfp-provider-card-docs"
                                href={`https://docs.coolplugins.net/doc/${provider.docs}/?${docsUtm}&utm_medium=inside&utm_campaign=docs&utm_content=${provider.docsContent}`}
                                target="_blank"
                                rel="noopener noreferrer"
                                onClick={(event) => event.stopPropagation()}
                            >
                                {__('Docs', 'automatic-translations-for-polylang')}
                            </a>
                        </span>
                    )}
                </span>
                <span className="atfp-provider-card-check" aria-hidden="true" />
            </div>
        </div>
    );
};

/**
 * The whole of step 1.
 *
 * @param {Object}   props           The props.
 * @param {Object}   props.config    The popup config.
 * @param {Object[]} props.providers The cards (providerList()).
 * @param {Object[]} props.proCards  The cards that point to AutoPoly Pro (proList()).
 * @param {Object}   props.states    The state of each card by id.
 * @param {string}   props.selected  The chosen provider id.
 * @param {Function} props.onSelect  Called with a provider id.
 * @param {Function} props.onError   Called with a provider id whose error is to be shown.
 * @param {Function} props.onStart   Called when Start Translation is pressed.
 * @param {Function} props.onClose   Called by the close button.
 * @return {JSX.Element}
 */
const SettingsStep = ({ config, providers, proCards, states, selected, onSelect, onError, onStart, onClose }) => (
    <div className="atfp-settings modal-content">
        <div className="modal-header">
            <div className="modal-header-inner">
                <span className="step-label">{__('STEP 1 OF 2', 'automatic-translations-for-polylang')}</span>
                <h2>{__('Select Translation Engine', 'automatic-translations-for-polylang')}</h2>
                <p className="modal-desc">{__('Select an AI provider to automatically translate your content.', 'automatic-translations-for-polylang')}</p>
            </div>
            <button type="button" aria-label={__('Close', 'automatic-translations-for-polylang')} className="modal-close" onClick={onClose}>
                &times;
            </button>
        </div>
        <div className="atfp-setting-modal-body">
            <div className="atfp-provider-cards atfpp-provider-grid">
                {providers.concat(proCards).map((provider) => (
                    <Card
                        key={provider.id}
                        provider={provider}
                        state={states[provider.id] || (provider.pro ? {} : { checking: true })}
                        selected={selected === provider.id}
                        imageUrl={config.imageUrl}
                        proUrl={config.proUrl}
                        docsUtm={config.docsUtm}
                        onSelect={onSelect}
                        onError={onError}
                    />
                ))}
            </div>
        </div>
        <div className="setting-modal-footer">
            <button type="button" className="setting-start-translation button button-primary" disabled={!selected} onClick={onStart}>
                {__('Start Translation', 'automatic-translations-for-polylang')} <span className="next-arrow">&#8594;</span>
            </button>
        </div>
    </div>
);

export default SettingsStep;
