import { Controller } from '@hotwired/stimulus';

/*
 * Candidate choice of a review decision page (#1402): choosing an entry in the right column shows its panel on
 * the left and enables the decision buttons that need a chosen entry. An entry with `data-can-choose="0"` (a
 * candidate that is gone) keeps them disabled. The server checks every decision again.
 */
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static targets = ['choice', 'panel', 'needsChoice'];

    connect() {
        this.select();
    }

    select() {
        const chosen = this.choiceTargets.find((choice) => choice.checked);
        const key = chosen ? chosen.dataset.key : null;

        this.panelTargets.forEach((panel) => {
            panel.classList.toggle('d-none', panel.dataset.key !== key);
        });
        this.needsChoiceTargets.forEach((button) => {
            button.disabled = !chosen || chosen.dataset.canChoose !== '1';
        });
    }
}
