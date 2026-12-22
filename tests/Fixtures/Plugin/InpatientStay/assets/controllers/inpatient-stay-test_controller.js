import { Controller } from '@hotwired/stimulus';

// Stimulus controller of the test bundle (#2891): shows that a plugin's controllers are found.
export default class extends Controller {
    connect() {
        this.element.dataset.inpatientStayTestConnected = 'true';
    }
}
