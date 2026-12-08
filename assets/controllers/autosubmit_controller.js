import { Controller } from '@hotwired/stimulus';

/* stimulusFetch: 'lazy' */
export default class extends Controller {
    initialize() {
        this._initGeneration = (this._initGeneration ?? 0) + 1;
        void this.setupDebounce(this._initGeneration);
    }

    async setupDebounce(generation) {
        const { default: debounce } = await import('debounce');

        if (generation !== this._initGeneration) {
            return;
        }

        this.debouncedSubmit = debounce(this.debouncedSubmit.bind(this), 300);
    }

    disconnect() {
        // Turbo moves a kept (`data-turbo-permanent`) form into new frame content: it takes the form out while it
        // renders and puts it back right after, and Stimulus disconnects and reconnects this controller. Drop a
        // pending submit only when the form is still gone a moment later (#954).
        clearTimeout(this._disconnectTimer);
        this._disconnectTimer = setTimeout(() => {
            if (this.element.isConnected) {
                return;
            }

            this._initGeneration = (this._initGeneration ?? 0) + 1;
            this.debouncedSubmit?.clear?.();
            this.debouncedSubmit = null;
        }, 0);
    }

    submit() {
        this.element.requestSubmit();
    }

    debouncedSubmit() {
        this.submit();
    }
}
