import { Controller } from '@hotwired/stimulus';

/*
 * Keeps the dropdown button of a ChoiceSwitch at the current choice when the page changes without a request (#3164).
 * The controller of the page marks the active choice itself.
 */
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static targets = ['current'];

    update(event) {
        const label = event.target.closest('a, button')?.querySelector('[data-choice-label]');
        if (label) {
            this.currentTarget.textContent = label.textContent;
        }
    }
}
