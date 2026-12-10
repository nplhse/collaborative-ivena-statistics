import { Controller } from '@hotwired/stimulus';

/*
 * Progress of a hospital data removal (#1539): reloads the step list (a Turbo Frame) until the run is finished or
 * failed, first every two seconds, then less often, like the import processing page.
 */
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static values = {
        url: String,
        interval: { type: Number, default: 2000 },
        maxInterval: { type: Number, default: 15000 },
    };

    connect() {
        this.delay = this.intervalValue;
        this.schedule();
    }

    disconnect() {
        clearTimeout(this.timer);
    }

    // turbo:frame-load: the reloaded list may be final; otherwise wait a little longer for the next one.
    loaded() {
        this.delay = Math.min(Math.round(this.delay * 1.5), this.maxIntervalValue);
        this.schedule();
    }

    schedule() {
        clearTimeout(this.timer);
        if (this.isFinal()) {
            return;
        }

        this.timer = setTimeout(() => this.reload(), this.delay);
    }

    reload() {
        const frame = this.element.querySelector('turbo-frame');
        if (!frame) {
            return;
        }

        if (frame.getAttribute('src') === this.urlValue) {
            frame.reload();
        } else {
            frame.setAttribute('src', this.urlValue);
        }
    }

    isFinal() {
        return this.element.querySelector('[data-removal-final="true"]') !== null;
    }
}
