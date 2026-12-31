/**
 * The popup of the editor: the choice of the provider, the table of the lines and Update Content. This module is loaded as a
 * chunk of its own when the modal is opened, so a screen that never opens it does not download it.
 */
import { createRoot } from '@wordpress/element';
import Popup from './Popup';

let opened = null;

/**
 * Open the popup. A second call while it is open gives the open one back.
 *
 * @param {Object}   config                 What the popup needs:
 *                                          `restUrl` (the url of the routes with a trailing slash) and `nonce`, `adminUrl` and `imageUrl` (the
 *                                          admin and the logos), `targetId` (the page that is open in the editor) and, for a first translation,
 *                                          `sourceId`, `sourceLang` and `targetLang` (slugs), `languages` (`name` and `locale` by slug),
 *                                          `activeProviders` (the provider ids that the settings allow), `defaultProvider`, `proUrl` (the
 *                                          page of AutoPoly Pro, the id of a card is added) and `editor` (`gutenberg` or `elementor`: the
 *                                          loader that Update Content uses to put the translation into the editor).
 * @return {{close: Function}} The handle of the open popup.
 */
export const open = (config) => {
    if (opened) {
        return opened;
    }

    // The stylesheet of the popup (assets/css/atfp-custom.css) is written for these ids, so the modal looks as it always did: the first
    // step is in one and the table in the other.
    const settings = document.createElement('div');
    const strings = document.createElement('div');

    settings.id = 'atfp-setting-modal';
    strings.id = 'atfp_strings_model';
    document.body.append(settings, strings);

    const root = createRoot(settings);
    const close = () => {
        root.unmount();
        settings.remove();
        strings.remove();
        opened = null;
    };

    root.render(<Popup config={config} stringsContainer={strings} onClose={close} />);

    opened = { close };

    return opened;
};