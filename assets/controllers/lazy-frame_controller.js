import { Controller } from '@hotwired/stimulus';

/**
 * Error state of a lazy Turbo Frame (#1012, Twig component LazyFrame). When the frame request fails or its response has
 * no matching frame (an error page), the frame shows a notice instead of Turbo's "Content missing", and the rest of
 * the page stays as it is.
 */
export default class extends Controller {
    static targets = ['error'];

    loaded() {
        this.element.removeAttribute('aria-busy');
    }

    failed(event) {
        // turbo:frame-missing: keep Turbo from replacing the page with the error response.
        event.preventDefault();
        const notice = this.hasErrorTarget ? this.errorTarget.content.cloneNode(true) : null;
        this.element.replaceChildren(...(notice ? [notice] : []));
        this.element.removeAttribute('aria-busy');
    }
}
