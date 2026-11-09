import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    connect() {
        this.disconnect();
        this.timer = setTimeout(() => this.dismiss(), 5000);
    }

    disconnect() {
        if (this.timer !== undefined) clearTimeout(this.timer);
        this.timer = undefined;
    }

    dismiss() {
        this.disconnect();
        this.element.remove();
    }
}
