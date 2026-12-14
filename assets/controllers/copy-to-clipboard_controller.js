import { Controller } from '@hotwired/stimulus';
import { writeClipboard } from '../lib/clipboard-write.js';

/* stimulusFetch: 'lazy' */
export default class extends Controller {
    // htmlSource (optional): its HTML is copied as text/html next to the plain text of source.
    // notice (optional): shown after a copy started by an action with data-copy-to-clipboard-notice-param="true".
    static targets = ['source', 'htmlSource', 'button', 'defaultIcon', 'successIcon', 'notice'];

    static values = {
        successDuration: { type: Number, default: 1800 },
        successClass: { type: String, default: 'btn-outline-success' },
        idleClass: { type: String, default: 'btn-outline-secondary' },
    };

    async copy(event) {
        if (!this.hasSourceTarget) {
            return;
        }

        const source = this.sourceTarget;
        const text = this.sourceText(source);
        const html = this.hasHtmlSourceTarget ? this.htmlSourceTarget.innerHTML.trim() : null;

        if (typeof source.select === 'function' && !source.hidden) {
            source.focus();
            source.select();
        }

        if ('failed' === (await writeClipboard({ text, html }))) {
            this.copyBySelection(source);
        }

        this.showSuccess();
        if (true === event?.params?.notice && this.hasNoticeTarget) {
            this.noticeTarget.classList.remove('d-none');
        }
    }

    // Last resort for browsers without the Clipboard API; a hidden source is shown for the moment of the copy.
    copyBySelection(source) {
        const wasHidden = source.hidden;
        source.hidden = false;
        if (typeof source.select === 'function') {
            source.select();
        }
        document.execCommand('copy');
        source.hidden = wasHidden;
    }

    sourceText(source) {
        if ('value' in source && typeof source.value === 'string') {
            return source.value;
        }

        return source.innerText;
    }

    showSuccess() {
        if (this.hasDefaultIconTarget) {
            this.defaultIconTarget.classList.add('d-none');
        }
        if (this.hasSuccessIconTarget) {
            this.successIconTarget.classList.remove('d-none');
        }

        const button = this.hasButtonTarget ? this.buttonTarget : null;
        if (button && '' !== this.successClassValue) {
            if ('' !== this.idleClassValue) {
                button.classList.remove(this.idleClassValue);
            }
            button.classList.add(this.successClassValue);
        }

        window.setTimeout(() => {
            if (this.hasDefaultIconTarget) {
                this.defaultIconTarget.classList.remove('d-none');
            }
            if (this.hasSuccessIconTarget) {
                this.successIconTarget.classList.add('d-none');
            }
            if (button && '' !== this.successClassValue) {
                button.classList.remove(this.successClassValue);
                if ('' !== this.idleClassValue) {
                    button.classList.add(this.idleClassValue);
                }
            }
        }, this.successDurationValue);
    }
}
