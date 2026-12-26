import { Controller } from '@hotwired/stimulus';

const SPACE_BEFORE_SEGMENT = 16;

export default class extends Controller {
    static targets = ['scroller'];

    connect() {
        this.revealed = false;
        this.revealOnce();
    }

    revealOnce() {
        window.requestAnimationFrame(() => {
            // In a hidden tab the timeline has no width yet. The detail controller calls again when the tab is shown.
            if (this.revealed || !this.hasScrollerTarget || this.scrollerTarget.clientWidth === 0) {
                return;
            }
            this.revealed = true;
            this.reveal();
        });
    }

    reveal() {
        const scroller = this.scrollerTarget;
        const segment = scroller.querySelector('.closure-timeline-segment--current');
        if (!segment) {
            return;
        }

        const labelWidth = scroller
            .querySelector('.closure-timeline-label')
            .getBoundingClientRect().width;
        const segmentLeft =
            segment.getBoundingClientRect().left -
            scroller.getBoundingClientRect().left +
            scroller.scrollLeft;

        scroller.scrollLeft = segmentLeft - labelWidth - SPACE_BEFORE_SEGMENT;
    }
}
