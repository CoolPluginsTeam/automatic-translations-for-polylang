import { useEffect } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import DOMPurify from 'dompurify';
import CopyClipboard from './copy-clipboard';

/**
 * The box that tells why a provider can not be used (the error box of the popup as it was before). The message is HTML (or a jQuery
 * element) that is cleaned before it is shown. A link to copy (`chrome-ai-translator-flags`) copies its address and the reload
 * button reloads the page.
 *
 * @param {Object}   props         The props.
 * @param {string}   props.title   The title.
 * @param {string}   props.message The message: HTML or a jQuery element.
 * @param {Function} props.onClose Called by the close button and the Back button.
 * @return {JSX.Element}
 */
const ErrorBox = ({ title, message, onClose }) => {
    // The message can be a jQuery element: the box holds its HTML.
    const holder = window.jQuery('<div>').append(message);
    const html = holder.html();

    holder.remove();

    useEffect(() => {
        const copyLinks = Array.from(document.querySelectorAll('.chrome-ai-translator-flags'));
        const reload = () => window.location.reload();
        const reloadButton = document.querySelector('.atfp-error-reload-btn');
        const copy = (event) => {
            const link = event.currentTarget;

            event.preventDefault();

            if (link.querySelector('.atfp-tooltip')) {
                return;
            }

            const tip = document.createElement('span');

            tip.textContent = 'Text to be copied.';
            tip.className = 'atfp-tooltip';
            link.appendChild(tip);

            CopyClipboard({
                text: link.getAttribute('data-clipboard-text'),
                startCopyStatus: () => tip.classList.add('atfp-tooltip-active'),
                endCopyStatus: () => setTimeout(() => tip.remove(), 800),
            });
        };
        copyLinks.forEach((link) => {
            link.classList.add('atfp-tooltip-element');
            link.addEventListener('click', copy);
        });

        if (reloadButton) {
            reloadButton.addEventListener('click', reload);
        }

        return () => {
            copyLinks.forEach((link) => link.removeEventListener('click', copy));

            if (reloadButton) {
                reloadButton.removeEventListener('click', reload);
            }
        };
    }, []);

    return (
        <div className="atfp-error-modal-box-container">
            <div className="atfp-error-modal-box">
                <div className="atfp-error-modal-box-header">
                    {title && <h3>{title}</h3>}
                    <button type="button" aria-label={__('Close', 'automatic-translations-for-polylang')} className="atfp-error-modal-box-close" onClick={onClose}>
                        &times;
                    </button>
                </div>
                <div className="atfp-error-modal-box-body">
                    <p dangerouslySetInnerHTML={{ __html: DOMPurify.sanitize(html) }} />
                </div>
                <div className="atfp-error-modal-box-footer">
                    <button type="button" className="atfp-error-modal-box-close button button-primary" onClick={onClose}>
                        {__('Back', 'automatic-translations-for-polylang')}
                    </button>
                </div>
            </div>
        </div>
    );
};

export default ErrorBox;
