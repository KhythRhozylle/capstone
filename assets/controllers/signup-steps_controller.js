import { Controller } from '@hotwired/stimulus';

// Multi-step sign-up: shows one group of fields at a time and validates each before moving on.
export default class extends Controller {
    static targets = ['step', 'dot', 'label', 'back', 'next', 'submit'];

    connect() {
        const withErrors = this.stepTargets.findIndex((step) => step.querySelector('ul:not(.signup-list) li'));
        this.index = withErrors === -1 ? 0 : withErrors;
        this.show();
    }

    next(event) {
        event?.preventDefault();
        if (!this.currentValid()) {
            return;
        }
        this.index = Math.min(this.index + 1, this.stepTargets.length - 1);
        this.show();
    }

    back(event) {
        event?.preventDefault();
        this.index = Math.max(this.index - 1, 0);
        this.show();
    }

    enter(event) {
        if (event.key !== 'Enter' || event.target.tagName === 'TEXTAREA' || this.isLast) {
            return;
        }
        this.next(event);
    }

    submit(event) {
        if (!this.isLast || !this.currentValid()) {
            event.preventDefault();
        }
    }

    get isLast() {
        return this.index === this.stepTargets.length - 1;
    }

    currentValid() {
        for (const field of this.stepTargets[this.index].querySelectorAll('input, select, textarea')) {
            if (!field.checkValidity()) {
                field.reportValidity();

                return false;
            }
        }

        return true;
    }

    show() {
        this.stepTargets.forEach((step, i) => {
            step.hidden = i !== this.index;
        });
        this.dotTargets.forEach((dot, i) => {
            dot.classList.toggle('is-active', i === this.index);
            dot.classList.toggle('is-done', i < this.index);
        });
        this.labelTarget.textContent = `Step ${this.index + 1} of ${this.stepTargets.length}`;
        this.backTarget.hidden = this.index === 0;
        this.nextTarget.hidden = this.isLast;
        this.submitTarget.hidden = !this.isLast;
        this.stepTargets[this.index].querySelector('input, select, textarea')?.focus({ preventScroll: true });
    }
}
