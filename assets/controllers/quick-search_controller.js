import { Controller } from '@hotwired/stimulus';

// Search over the workspace navigation and the records the user can see. Press "/" to focus it.
export default class extends Controller {
    static targets = ['input', 'results'];
    static values = {url: String};

    connect() {
        this.active = -1;
        this.groups = [];
    }

    disconnect() {
        clearTimeout(this.timer);
        this.request?.abort();
    }

    pages() {
        return [...document.querySelectorAll('.sidebar .side-nav-link')].map((link) => ({
            label: link.textContent.trim().replace(/\s+/g, ' '),
            href: link.getAttribute('href'),
            group: link.closest('.side-nav-group')?.querySelector('.side-nav-heading')?.textContent.trim() ?? '',
        }));
    }

    filter() {
        const query = this.inputTarget.value.trim().toLowerCase();
        this.pageMatches = this.pages().filter((page) => !query || `${page.label} ${page.group}`.toLowerCase().includes(query));
        this.groups = [];
        this.pending = false;
        this.render(query);
        clearTimeout(this.timer);
        this.request?.abort();
        if (this.urlValue && query.length >= 2) {
            this.pending = true;
            this.timer = setTimeout(() => this.fetchRecords(query), 250);
        }
    }

    async fetchRecords(query) {
        this.request = new AbortController();
        try {
            const response = await fetch(`${this.urlValue}?q=${encodeURIComponent(query)}`, {credentials: 'same-origin', headers: {Accept: 'application/json'}, signal: this.request.signal});
            if (!response.ok) throw new Error('search failed');
            this.groups = (await response.json()).groups ?? [];
        } catch (error) {
            if (error.name === 'AbortError') return;
            this.groups = [];
        }
        this.pending = false;
        if (this.inputTarget.value.trim().toLowerCase() === query) this.render(query);
    }

    render(query) {
        this.resultsTarget.replaceChildren();
        const total = this.pageMatches.length + this.groups.reduce((sum, group) => sum + group.items.length, 0);
        this.active = total && query ? 0 : -1;
        let index = 0;
        const heading = (text) => {
            const item = document.createElement('li');
            item.className = 'quick-group';
            item.setAttribute('role', 'presentation');
            item.textContent = text;
            this.resultsTarget.append(item);
        };
        const entry = (title, subtitle, href) => {
            const item = document.createElement('li');
            item.setAttribute('role', 'option');
            const link = document.createElement('a');
            link.href = href;
            link.tabIndex = -1;
            const name = document.createElement('span');
            name.textContent = title;
            const group = document.createElement('small');
            group.textContent = subtitle;
            link.append(name, group);
            item.append(link);
            if (index === this.active) item.classList.add('is-active');
            index += 1;
            this.resultsTarget.append(item);
        };
        const showHeadings = query && (this.groups.length > 0 || this.pending);
        if (this.pageMatches.length && showHeadings) heading('Pages');
        this.pageMatches.forEach((page) => entry(page.label, page.group, page.href));
        this.groups.forEach((group) => {
            heading(group.group);
            group.items.forEach((item) => entry(item.title, item.subtitle, item.href));
        });
        if (this.pending) {
            const loading = document.createElement('li');
            loading.className = 'quick-empty';
            loading.textContent = 'Searching records…';
            this.resultsTarget.append(loading);
        } else if (!total) {
            const empty = document.createElement('li');
            empty.className = 'quick-empty';
            empty.textContent = 'No matching pages or records';
            this.resultsTarget.append(empty);
        }
        this.resultsTarget.hidden = false;
    }

    keydown(event) {
        const items = [...this.resultsTarget.querySelectorAll('li:not(.quick-empty):not(.quick-group)')];
        if (event.key === 'Escape') {
            this.close();
            this.inputTarget.blur();
        } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            if (!items.length) {
                return;
            }
            this.active = (this.active + (event.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length;
            items.forEach((item, index) => item.classList.toggle('is-active', index === this.active));
            items[this.active].scrollIntoView({ block: 'nearest' });
        } else if (event.key === 'Enter' && items[Math.max(this.active, 0)]) {
            event.preventDefault();
            items[Math.max(this.active, 0)].querySelector('a').click();
        }
    }

    shortcut(event) {
        const typing = /^(input|textarea|select)$/i.test(event.target.tagName) || event.target.isContentEditable;
        if (event.key === '/' && !typing && !event.metaKey && !event.ctrlKey) {
            event.preventDefault();
            this.inputTarget.focus();
        }
    }

    outside(event) {
        if (!this.element.contains(event.target)) {
            this.close();
        }
    }

    close() {
        this.resultsTarget.hidden = true;
    }
}
