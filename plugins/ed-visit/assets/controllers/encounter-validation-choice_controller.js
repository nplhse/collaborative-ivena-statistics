import { Controller } from '@hotwired/stimulus';

/*
 * Validation item (#1057, #1402): choosing an entry in the candidate column shows its comparison and turns the
 * decision bar to it. The sampled pair (empty value) offers "correct"; another candidate offers "link", labelled
 * and enabled by what linking it would do. The server checks every decision again.
 */
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static targets = ['choice', 'panel', 'correct', 'link', 'linkLabel'];

    connect() {
        this.select();
    }

    select() {
        const chosen = this.choiceTargets.find((choice) => choice.checked);
        const key = chosen ? chosen.dataset.key : null;
        const candidate = chosen !== undefined && chosen.value !== '';

        this.panelTargets.forEach((panel) => {
            panel.classList.toggle('d-none', panel.dataset.key !== key);
        });

        if (this.hasCorrectTarget) {
            this.correctTarget.classList.toggle('d-none', candidate);
        }
        if (this.hasLinkTarget) {
            this.linkTarget.classList.toggle('d-none', this.hasCorrectTarget && !candidate);
            this.linkTarget.disabled = !candidate || chosen.dataset.canLink !== '1';
        }
        if (this.hasLinkLabelTarget && candidate) {
            this.linkLabelTarget.textContent = chosen.dataset.linkLabel;
        }
    }
}
