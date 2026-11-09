import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['dialog', 'deleteTrigger', 'fallback', 'mainImage', 'thumbnail', 'previews'];

    connect() {
        this.previewUrls = [];
        this.restore();
        if (this.hasDialogTarget && typeof this.dialogTarget.showModal === 'function') {
            this.deleteTriggerTarget.hidden = false;
            this.fallbackTarget.hidden = true;
        }
    }

    disconnect() {
        this.closeDelete();
        this.previewUrls.forEach((url) => URL.revokeObjectURL(url));
    }

    openDelete() {
        if (this.hasDialogTarget) this.dialogTarget.showModal();
    }

    closeDelete() {
        if (this.hasDialogTarget && this.dialogTarget.open) this.dialogTarget.close();
    }

    selectImage(event) {
        if (!this.hasMainImageTarget) return;
        event.preventDefault();
        const selected = event.currentTarget;
        this.mainImageTarget.src = selected.href;
        this.mainImageTarget.alt = selected.dataset.imageAlt;
        this.thumbnailTargets.forEach((thumbnail) => {
            const active = thumbnail === selected;
            thumbnail.classList.toggle('is-selected', active);
            if (active) thumbnail.setAttribute('aria-current', 'true');
            else thumbnail.removeAttribute('aria-current');
        });
    }

    previewFiles(event) {
        if (!this.hasPreviewsTarget) return;
        this.previewUrls.forEach((url) => URL.revokeObjectURL(url));
        this.previewUrls = [];
        this.previewsTarget.replaceChildren();
        Array.from(event.target.files || []).forEach((file) => {
            if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) return;
            const url = URL.createObjectURL(file);
            this.previewUrls.push(url);
            const figure = document.createElement('figure');
            const image = document.createElement('img');
            image.src = url;
            image.alt = `New product photo: ${file.name}`;
            image.width = 200;
            image.height = 150;
            const caption = document.createElement('figcaption');
            caption.textContent = file.name;
            figure.append(image, caption);
            this.previewsTarget.append(figure);
        });
    }

    loading(event) {
        if (event.defaultPrevented) return;
        event.currentTarget.setAttribute('aria-busy', 'true');
    }

    restore() {
        if (this.element.getAttribute('aria-busy') === 'true') this.element.removeAttribute('aria-busy');
        this.element.querySelectorAll('[aria-busy="true"]').forEach((form) => form.removeAttribute('aria-busy'));
    }
}
