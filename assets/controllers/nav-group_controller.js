import { Controller } from '@hotwired/stimulus';

// Collapsible sidebar group (e.g. Documents). The server renders the correct initial state, so a group
// containing the current page is open on direct navigation and on refresh. The panel's real height is
// animated and the panel is fully hidden once closed, so nothing is left peeking out underneath.
export default class extends Controller {
    static targets = ['button', 'panel'];
    static values = { open: Boolean };

    connect() {
        this.sync(false);
    }

    disconnect() {
        this.finish();
    }

    toggle() {
        this.openValue = !this.openValue;
        this.sync(true);
    }

    sync(animate) {
        const open = this.openValue;
        this.element.classList.toggle('is-open', open);
        if (this.hasButtonTarget) {
            this.buttonTarget.setAttribute('aria-expanded', String(open));
        }
        if (!this.hasPanelTarget) {
            return;
        }
        const panel = this.panelTarget;
        this.finish();
        const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        if (!animate || reduced) {
            panel.hidden = !open;
            panel.style.height = '';
            return;
        }

        panel.hidden = false;
        const from = open ? 0 : panel.scrollHeight;
        const to = open ? panel.scrollHeight : 0;
        panel.style.height = `${from}px`;
        panel.getBoundingClientRect(); // commit the start height before transitioning
        panel.classList.add('is-animating');
        panel.style.height = `${to}px`;

        this.onEnd = (event) => {
            if (event && event.target !== panel) return;
            this.finish();
            panel.hidden = !this.openValue;
        };
        panel.addEventListener('transitionend', this.onEnd);
        this.fallback = window.setTimeout(this.onEnd, 400);
    }

    finish() {
        if (!this.hasPanelTarget) return;
        const panel = this.panelTarget;
        if (this.onEnd) panel.removeEventListener('transitionend', this.onEnd);
        window.clearTimeout(this.fallback);
        this.onEnd = null;
        panel.classList.remove('is-animating');
        panel.style.height = '';
    }
}
