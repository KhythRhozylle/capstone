import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['input', 'suggestions', 'toggle'];

    connect() {
        this.nativeList = this.inputTarget.getAttribute('list');
        this.labels = [...this.suggestionsTarget.options].map((option) => option.value);
        this.inputTarget.removeAttribute('list');
        this.inputTarget.setAttribute('role', 'combobox');
        this.inputTarget.setAttribute('aria-autocomplete', 'list');
        this.inputTarget.setAttribute('aria-haspopup', 'listbox');
        this.inputTarget.setAttribute('aria-controls', this.inputTarget.id + '_menu');
        this.inputTarget.setAttribute('aria-expanded', 'false');
        this.toggleTarget.hidden = this.inputTarget.disabled || this.inputTarget.readOnly;
        this.onOutside = (event) => {
            if (!this.element.contains(event.target) && !this.menu?.contains(event.target)) this.close();
        };
        this.onMove = () => this.close();
        this.onScroll = (event) => {
            if (event.target instanceof Node && this.menu?.contains(event.target)) return;
            this.close();
        };
        document.addEventListener('pointerdown', this.onOutside, true);
        document.addEventListener('turbo:before-cache', this.onMove);
        window.addEventListener('resize', this.onMove);
        window.addEventListener('scroll', this.onScroll, true);
    }

    disconnect() {
        this.close();
        if (this.nativeList) this.inputTarget.setAttribute('list', this.nativeList);
        for (const name of ['role', 'aria-autocomplete', 'aria-haspopup', 'aria-controls', 'aria-expanded', 'aria-activedescendant']) {
            this.inputTarget.removeAttribute(name);
        }
        this.toggleTarget.hidden = true;
        document.removeEventListener('pointerdown', this.onOutside, true);
        document.removeEventListener('turbo:before-cache', this.onMove);
        window.removeEventListener('resize', this.onMove);
        window.removeEventListener('scroll', this.onScroll, true);
    }

    suggest() {
        this.open();
    }

    filter() {
        this.open();
    }

    preserveFocus(event) {
        event.preventDefault();
    }

    toggle(event) {
        event.preventDefault();
        const wasOpen = Boolean(this.menu);
        this.inputTarget.focus();
        if (wasOpen) this.close();
        else this.open(true);
    }

    blur(event) {
        if (!this.element.contains(event.relatedTarget) && !this.menu?.contains(event.relatedTarget)) this.close();
    }

    keydown(event) {
        if (event.isComposing) return;
        if (event.key === 'Escape') {
            if (this.menu) event.preventDefault();
            this.close();
        } else if (event.key === 'Tab') {
            this.close();
        } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            if (!this.menu) this.open(true);
            if (!this.menu) return;
            const step = event.key === 'ArrowDown' ? 1 : -1;
            const previous = this.activeIndex;
            this.activeIndex = previous < 0 ? (step > 0 ? 0 : this.items.length - 1) : (previous + step + this.items.length) % this.items.length;
            this.items.forEach((item, index) => item.setAttribute('aria-selected', String(index === this.activeIndex)));
            const active = this.items[this.activeIndex];
            this.inputTarget.setAttribute('aria-activedescendant', active.id);
            if (active.offsetTop < this.menu.scrollTop) this.menu.scrollTop = active.offsetTop;
            else if (active.offsetTop + active.offsetHeight > this.menu.scrollTop + this.menu.clientHeight) {
                this.menu.scrollTop = active.offsetTop + active.offsetHeight - this.menu.clientHeight;
            }
        } else if (event.key === 'Enter' && this.menu && this.activeIndex >= 0) {
            event.preventDefault();
            this.choose(this.activeIndex);
        }
    }

    open(all = false) {
        this.close();
        if (this.inputTarget.disabled || this.inputTarget.readOnly) return;
        const query = this.inputTarget.value.trim().toLocaleLowerCase();
        const labels = this.labels.filter((label) => all || label.toLocaleLowerCase().includes(query));
        if (!labels.length) return;
        this.menu = document.createElement('div');
        this.menu.id = this.inputTarget.id + '_menu';
        this.menu.className = 'select-menu document-type-suggestion-menu';
        this.menu.setAttribute('role', 'listbox');
        this.menu.setAttribute('aria-label', 'Document type suggestions');
        this.activeIndex = -1;
        this.items = labels.map((label, index) => {
            const item = document.createElement('button');
            item.type = 'button';
            item.tabIndex = -1;
            item.id = this.inputTarget.id + '_suggestion_' + index;
            item.className = 'select-menu-item';
            item.dataset.index = String(index);
            item.setAttribute('role', 'option');
            item.setAttribute('aria-selected', 'false');
            item.textContent = label;
            this.menu.append(item);
            return item;
        });
        this.menu.addEventListener('pointerdown', (event) => event.preventDefault());
        this.menu.addEventListener('click', (event) => {
            const item = event.target.closest('.select-menu-item');
            if (item && this.menu?.contains(item)) this.choose(Number(item.dataset.index));
        });
        document.body.append(this.menu);
        this.place();
        this.inputTarget.setAttribute('aria-expanded', 'true');
        this.toggleTarget.setAttribute('aria-expanded', 'true');
    }

    choose(index) {
        const item = this.items[index];
        if (!item) return;
        const value = item.textContent;
        this.inputTarget.focus();
        this.inputTarget.value = value;
        this.inputTarget.dispatchEvent(new Event('input', { bubbles: true }));
        this.inputTarget.dispatchEvent(new Event('change', { bubbles: true }));
        this.close();
    }

    place() {
        const rect = this.inputTarget.getBoundingClientRect();
        const width = Math.min(rect.width, window.innerWidth - 16);
        this.menu.style.width = width + 'px';
        this.menu.style.left = Math.max(8, Math.min(rect.left, window.innerWidth - width - 8)) + 'px';
        const below = window.innerHeight - rect.bottom - 12;
        const above = rect.top - 12;
        const up = below < Math.min(this.menu.scrollHeight, 220) && above > below;
        this.menu.style.maxHeight = Math.max(0, Math.min(320, up ? above : below)) + 'px';
        this.menu.style.top = (up ? rect.top - this.menu.offsetHeight - 6 : rect.bottom + 6) + 'px';
    }

    close() {
        this.menu?.remove();
        this.menu = null;
        this.items = [];
        this.activeIndex = -1;
        this.inputTarget.setAttribute('aria-expanded', 'false');
        this.inputTarget.removeAttribute('aria-activedescendant');
        this.toggleTarget.setAttribute('aria-expanded', 'false');
    }
}
