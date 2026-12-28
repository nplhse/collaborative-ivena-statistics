import { Controller } from '@hotwired/stimulus';

/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static targets = ['select', 'preview'];

    connect() {
        this.update();
    }

    update() {
        const option = this.selectTarget.selectedOptions[0];
        const preview = option?.dataset.preview ?? '';
        const glyph = this.previewTarget.querySelector('.content-icon-glyph');

        if (preview === '') {
            glyph.style.removeProperty('--content-icon');
        } else {
            glyph.style.setProperty('--content-icon', `url("${preview}")`);
        }

        this.previewTarget.classList.toggle('has-icon', preview !== '');
        this.previewTarget.classList.toggle(
            'is-unknown',
            preview === '' && (option?.value ?? '') !== '',
        );
    }
}
