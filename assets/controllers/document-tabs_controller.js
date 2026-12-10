import { Controller } from '@hotwired/stimulus';

const FRAME = 'document-register';

/**
 * Register tabs of the Document Monitoring sheet: switch, add, rename and delete pages.
 * Switching loads only the register frame (no full page reload) after pending autosaves finish.
 */
export default class extends Controller {
    static targets = ['scroller', 'list', 'menu', 'nameDialog', 'nameTitle', 'nameNote', 'nameInput', 'nameError', 'nameSubmit', 'deleteDialog', 'deleteTitle', 'deleteMessage', 'deleteError', 'deleteSubmit'];
    static values = {createUrl: String, token: String};
    static outlets = ['document-sheet'];

    connect() {
        // Keep the open tab in view when there are more tabs than fit.
        this.element.querySelector('.sheet-tab.is-active')?.scrollIntoView({block: 'nearest', inline: 'nearest'});
    }

    /* ---- Switching tabs ---- */

    async go(event) {
        const link = event.currentTarget;
        if (event.ctrlKey || event.metaKey || event.shiftKey || event.button === 1) return;
        if (link.closest('.sheet-tab')?.classList.contains('is-active')) {
            event.preventDefault();
            return;
        }
        const sheet = this.hasDocumentSheetOutlet ? this.documentSheetOutlet : null;
        if (!sheet?.hasPendingChanges?.()) return; // Turbo loads the frame as usual.
        event.preventDefault();
        if (!(await this.leaveSafely(sheet))) return;
        this.visit(link.href);
    }

    /** Saves typed-but-unsaved cells first; asks before leaving a row that cannot be saved yet. */
    async leaveSafely(sheet) {
        const unsaved = await sheet.settle();
        return unsaved === 0 || window.confirm('A row on this page is incomplete and has not been saved. Leave this page and discard it?');
    }

    visit(url) {
        if (window.Turbo?.visit) {
            window.Turbo.visit(url, {frame: FRAME, action: 'advance'});
        } else {
            window.location.assign(url);
        }
    }

    /* ---- Tab menu ---- */

    toggleMenu(event) {
        event.stopPropagation();
        const button = event.currentTarget;
        const tab = button.closest('[data-sheet-tab]');
        if (!this.menuTarget.hidden && this.menuTab === tab) {
            this.closeMenu();
            return;
        }
        this.closeMenu();
        this.menuTab = tab;
        this.menuButton = button;
        button.setAttribute('aria-expanded', 'true');
        this.markColor(tab.dataset.color || '');
        this.menuTarget.hidden = false;
        const box = button.getBoundingClientRect();
        const host = this.element.getBoundingClientRect();
        const left = Math.min(box.left - host.left, host.width - this.menuTarget.offsetWidth - 8);
        this.menuTarget.style.left = Math.max(8, left) + 'px';
        this.menuTarget.style.top = (box.bottom - host.top + 6) + 'px';
        this.menuTarget.querySelector('button')?.focus();
    }

    closeMenu() {
        if (this.menuTarget.hidden) return;
        this.menuTarget.hidden = true;
        this.menuButton?.setAttribute('aria-expanded', 'false');
    }

    outside(event) {
        if (!this.menuTarget.hidden && !this.menuTarget.contains(event.target)) this.closeMenu();
    }

    /* ---- Tab colour ---- */

    markColor(color) {
        this.menuTarget.querySelectorAll('[data-color]').forEach((swatch) => {
            swatch.setAttribute('aria-checked', String(swatch.dataset.color === color));
        });
    }

    async pickColor(event) {
        const tab = this.menuTab;
        const color = event.currentTarget.dataset.color;
        if (!tab?.dataset.colorUrl) return;
        const previous = tab.dataset.color || '';
        this.applyColor(tab, color);
        this.closeMenu();
        try {
            const data = await this.post(tab.dataset.colorUrl, {color});
            this.applyColor(tab, data.color || '');
        } catch (error) {
            this.applyColor(tab, previous);
            window.alert(error.message);
        }
    }

    applyColor(tab, color) {
        tab.dataset.color = color;
        if (color) tab.style.setProperty('--tab-color', color);
        else tab.style.removeProperty('--tab-color');
    }

    /* ---- Add and rename ---- */

    openAdd() {
        this.closeMenu();
        this.naming = {mode: 'add'};
        this.nameTitleTarget.textContent = 'Add a page';
        this.nameNoteTarget.textContent = 'Each page is a separate register with its own records and columns.';
        this.nameSubmitTarget.textContent = 'Add page';
        this.nameInputTarget.value = '';
        this.showNameDialog();
    }

    openRename() {
        const tab = this.menuTab;
        this.closeMenu();
        if (tab) this.startRename(tab);
    }

    renameFromTab(event) {
        const tab = event.currentTarget.closest('[data-sheet-tab]');
        if (tab?.dataset.renameUrl) {
            event.preventDefault();
            this.startRename(tab);
        }
    }

    startRename(tab) {
        this.naming = {mode: 'rename', tab};
        this.nameTitleTarget.textContent = 'Rename page';
        this.nameNoteTarget.textContent = 'Only the name changes. The records and columns on this page stay as they are.';
        this.nameSubmitTarget.textContent = 'Rename';
        this.nameInputTarget.value = tab.dataset.name;
        this.showNameDialog();
    }

    showNameDialog() {
        this.nameErrorTarget.textContent = '';
        this.nameDialogTarget.showModal();
        this.nameInputTarget.focus();
        this.nameInputTarget.select();
    }

    async submitName(event) {
        event.preventDefault();
        const name = this.nameInputTarget.value.trim().replace(/\s+/g, ' ');
        if (!name) {
            this.nameErrorTarget.textContent = 'Enter a page name.';
            return;
        }
        const renaming = this.naming?.mode === 'rename';
        if (renaming && name === this.naming.tab.dataset.name) {
            this.close();
            return;
        }
        this.nameSubmitTarget.disabled = true;
        this.nameErrorTarget.textContent = '';
        try {
            // The new page opens straight away, so edits on this page are saved (or knowingly dropped) first.
            const sheet = this.hasDocumentSheetOutlet ? this.documentSheetOutlet : null;
            if (!renaming && sheet?.hasPendingChanges?.() && !(await this.leaveSafely(sheet))) return;
            const data = await this.post(renaming ? this.naming.tab.dataset.renameUrl : this.createUrlValue, {name});
            this.close();
            if (renaming) {
                this.applyRename(this.naming.tab, data.name);
            } else {
                this.visit(data.url);
            }
        } catch (error) {
            this.nameErrorTarget.textContent = error.message;
        } finally {
            this.nameSubmitTarget.disabled = false;
        }
    }

    applyRename(tab, name) {
        tab.dataset.name = name;
        tab.querySelector('[data-sheet-tab-name]').textContent = name;
        const link = tab.querySelector('a');
        link.title = name + ' (' + tab.dataset.activeCount + ' record' + (tab.dataset.activeCount === '1' ? '' : 's') + ')';
        tab.querySelector('.sheet-tab-menu-btn')?.setAttribute('aria-label', 'Options for the ' + name + ' page');
    }

    /* ---- Delete ---- */

    openDelete() {
        const tab = this.menuTab;
        this.closeMenu();
        if (!tab) return;
        this.deleting = tab;
        const name = tab.dataset.name;
        const active = Number(tab.dataset.activeCount || 0);
        const archived = Number(tab.dataset.archivedCount || 0);
        const others = this.listTarget.querySelectorAll('[data-sheet-tab][data-delete-url]').length - 1;
        this.deleteErrorTarget.textContent = '';
        this.deleteTitleTarget.textContent = 'Delete "' + name + '"?';
        let message;
        let allowed = true;
        if (others < 1) {
            message = 'This is your office\'s only page. Add another page before deleting this one.';
            allowed = false;
        } else if (active > 0) {
            message = '"' + name + '" still has ' + active + ' record' + (active === 1 ? '' : 's') + '. A page with records cannot be deleted. Delete or archive ' + (active === 1 ? 'it' : 'them') + ' first.';
            allowed = false;
        } else if (archived > 0) {
            const heir = this.firstOtherTab(tab)?.dataset.name ?? 'another page';
            message = 'This page has no records, but its archive holds ' + archived + ' deleted record' + (archived === 1 ? '' : 's') + '. They will not be deleted: they move to the archive of "' + heir + '". The page and its custom columns are removed. This cannot be undone.';
        } else {
            message = 'This page has no records. The page and its custom columns are removed. This cannot be undone.';
        }
        this.deleteMessageTarget.textContent = message;
        this.deleteSubmitTarget.hidden = !allowed;
        this.deleteDialogTarget.showModal();
    }

    firstOtherTab(tab) {
        return Array.from(this.listTarget.querySelectorAll('[data-sheet-tab][data-delete-url]')).find((other) => other !== tab);
    }

    async submitDelete() {
        const tab = this.deleting;
        if (!tab) return;
        this.deleteSubmitTarget.disabled = true;
        this.deleteErrorTarget.textContent = '';
        try {
            const data = await this.post(tab.dataset.deleteUrl, {confirm: 'DELETE'});
            this.close();
            const wasActive = tab.classList.contains('is-active');
            const heir = this.listTarget.querySelector('[data-sheet-tab][data-sheet-id="' + data.next.id + '"]');
            if (heir && data.movedArchived) heir.dataset.archivedCount = String(Number(heir.dataset.archivedCount || 0) + data.movedArchived);
            tab.remove();
            if (wasActive) {
                this.visit(data.next.url);
            }
        } catch (error) {
            this.deleteErrorTarget.textContent = error.message;
        } finally {
            this.deleteSubmitTarget.disabled = false;
        }
    }

    /* ---- Shared ---- */

    close() {
        [this.nameDialogTarget, this.deleteDialogTarget].forEach((dialog) => { if (dialog.open) dialog.close(); });
        this.menuButton?.focus();
    }

    async post(url, fields) {
        const body = new FormData();
        body.append('_token', this.tokenValue);
        Object.entries(fields).forEach(([key, value]) => body.append(key, value));
        let response;
        try {
            response = await fetch(url, {method: 'POST', credentials: 'same-origin', headers: {Accept: 'application/json'}, body, signal: AbortSignal.timeout(15000)});
        } catch {
            throw new Error('The server could not be reached. Please try again.');
        }
        const data = await response.json().catch(() => ({}));
        if (!response.ok) {
            throw new Error(data.message || data.violations?.[0]?.title || data.detail || 'The page could not be saved. Please try again.');
        }
        return data;
    }
}
