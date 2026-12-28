import { Controller } from '@hotwired/stimulus';
import { withCaption } from '../lib/media-snippet-caption.js';

/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static targets = ['caption', 'snippet'];

    connect() {
        this.update();
    }

    // defaultValue is the snippet as the server rendered it, without a caption.
    update() {
        this.snippetTarget.value = withCaption(
            this.snippetTarget.defaultValue,
            this.captionTarget.value,
        );
    }
}
