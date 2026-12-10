import { Controller } from '@hotwired/stimulus';

/** Copies a link to the clipboard and briefly shows a check mark. */
export default class extends Controller {
    static values = { url: String };

    async copy() {
        const url = this.urlValue;
        try {
            await navigator.clipboard.writeText(url);
        } catch {
            // Clipboard access needs HTTPS or localhost; on a plain LAN address show the link instead.
            this.fallback(url);
            return;
        }
        this.element.classList.add('is-copied');
        this.element.setAttribute('title', 'Link copied');
        window.setTimeout(() => {
            this.element.classList.remove('is-copied');
            this.element.setAttribute('title', `Copy link: ${url}`);
        }, 2000);
    }

    fallback(url) {
        window.prompt('Copy this link:', url);
    }
}
