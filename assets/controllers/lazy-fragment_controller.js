import { Controller } from '@hotwired/stimulus';

/**
 * Replaces the element's content with an HTML fragment loaded after the page (#2666), for a check that can take
 * seconds. The admin area has no Turbo, so no lazy Turbo Frame. On an error the `error` template is shown.
 */
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static targets = ['error'];

    static values = { url: String };

    async connect() {
        try {
            const response = await fetch(this.urlValue, {
                headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            });
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            this.element.innerHTML = await response.text();
        } catch {
            const notice = this.hasErrorTarget ? this.errorTarget.content.cloneNode(true) : null;
            this.element.replaceChildren(...(notice ? [notice] : []));
        }
    }
}
