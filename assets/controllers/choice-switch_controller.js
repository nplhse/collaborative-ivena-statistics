import { Controller } from '@hotwired/stimulus';

/*
 * Writes the chosen name on the menu button of the ChoiceSwitch component (#3164). The controller of the chart
 * marks the active choice itself.
 */
export default class extends Controller {
    static targets = ['current'];

    select({ params: { label } }) {
        if (this.hasCurrentTarget) {
            this.currentTarget.textContent = label;
        }
    }
}
