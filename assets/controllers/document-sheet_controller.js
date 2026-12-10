/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

const MANAGE = '__manage__';
const KINDS = {campus: 'campuses', status: 'statuses'};

export default class extends Controller {
    stateFor(row) {
        this.rows ??= new Map();
        if (!this.rows.has(row)) this.rows.set(row, {revision: 0, dirty: false, saving: false});
        return this.rows.get(row);
    }

    connect() {
        this.setupUndoShortcut();
        this.setupColumnAdder();
        this.applyHidden();
        this.refreshUndo();
        this.setupColumnResize();
        this.refresh();
        this.observer = new MutationObserver(() => this.refresh());
        this.observer.observe(this.element, {childList: true, subtree: true});
    }

    refresh() {
        this.markEmptyDates(this.element);
        Object.entries(KINDS).forEach(([kind, plural]) => {
            if (!this.element.querySelector('[data-' + kind + '-dialog]')) return;
            this.selects(kind).forEach((select) => {
                if (!select.querySelector('option[value="' + MANAGE + '"]')) {
                    select.append(new Option('+ Add or edit ' + plural + '…', MANAGE));
                }
            });
        });
    }

    selects(kind) {
        return this.element.querySelectorAll('select[name$="[' + kind + ']"]');
    }

    paintStatus(select) {
        const cell = select.closest('td');
        const option = select.selectedOptions[0];
        if (!cell) return;
        if (option?.dataset.bg) {
            cell.style.setProperty('--status-bg', option.dataset.bg);
            cell.style.setProperty('--status-fg', option.dataset.fg);
        } else {
            cell.style.removeProperty('--status-bg');
            cell.style.removeProperty('--status-fg');
        }
    }

    remember(event) {
        const field = event.target;
        if (field.matches?.('select[name$="[campus]"], select[name$="[status]"]') && field.value !== MANAGE) field.dataset.previous = field.value;
    }

    // Hides the browser's "mm/dd/yyyy" hint on empty date cells until the cell is focused.
    markEmptyDates(root) {
        root.querySelectorAll('input[type="date"]').forEach((input) => {
            const empty = String(input.value === '');
            if (input.dataset.empty !== empty) input.dataset.empty = empty;
        });
    }

    disconnect() {
        this.teardownUndoShortcut();
        this.teardownColumnAdder();
        this.teardownColumnResize();
        this.observer?.disconnect();
        this.rows?.forEach((state) => clearTimeout(state.timer));
        clearTimeout(this.liveTimer);
        this.liveRequest?.abort();
        if (this.onLiveIdle) this.element.removeEventListener('focusout', this.onLiveIdle);
    }

    /*
     * Live changes from colleagues. A changed record replaces only its own row; a column or
     * sheet change rebuilds the table. Rows being edited, unsaved or still saving are never
     * replaced: their update waits until the person leaves the row.
     */
    liveChange({detail}) {
        if (!detail || String(detail.sheet) !== String(this.element.dataset.sheetId)) return;
        this.liveQueue ??= new Set();
        this.liveQueue.add(detail.record ? String(detail.record) : '*');
        if (detail.by && String(detail.byId) !== String(this.element.dataset.currentUser)) this.liveBy = detail.by;
        clearTimeout(this.liveTimer);
        this.liveTimer = setTimeout(() => this.applyLive(), 400);
    }

    rowIsBusy(row) {
        const state = this.rows?.get(row);
        return Boolean(row.contains(document.activeElement) || state?.dirty || state?.saving || state?.uncertain);
    }

    sheetIsBusy() {
        return Array.from(this.element.querySelectorAll('[data-document-sheet-row]')).some((row) => this.rowIsBusy(row))
            || Boolean(document.activeElement && this.element.contains(document.activeElement) && document.activeElement.matches('input, textarea, select'));
    }

    waitForIdle() {
        if (this.onLiveIdle) return;
        this.onLiveIdle = () => {
            this.element.removeEventListener('focusout', this.onLiveIdle);
            this.onLiveIdle = null;
            clearTimeout(this.liveTimer);
            this.liveTimer = setTimeout(() => this.applyLive(), 300);
        };
        this.element.addEventListener('focusout', this.onLiveIdle);
    }

    async applyLive() {
        const queue = this.liveQueue;
        if (!queue?.size) return;
        const everything = queue.has('*');
        if (everything && this.sheetIsBusy()) return this.waitForIdle();
        this.liveRequest?.abort();
        this.liveRequest = new AbortController();
        let page;
        try {
            const response = await fetch(window.location.href, {credentials: 'same-origin', headers: {Accept: 'text/html'}, cache: 'no-store', signal: this.liveRequest.signal});
            if (!response.ok || response.redirected) return;
            page = new DOMParser().parseFromString(await response.text(), 'text/html');
        } catch {
            return; // offline: the next change or a page load catches up
        }
        const fresh = page.querySelector('[data-controller~="document-sheet"][data-sheet-id="' + this.element.dataset.sheetId + '"]');
        const freshTable = fresh?.querySelector('table.office-document-table');
        const table = this.sheetTable();
        if (!freshTable || !table) return;

        const ids = Array.from(queue).filter((id) => id !== '*');
        const added = ids.some((id) => !table.querySelector('tr[data-record-id="' + id + '"]') && freshTable.querySelector('tr[data-record-id="' + id + '"]'));
        if (everything || added) {
            if (this.sheetIsBusy()) return this.waitForIdle();
            table.replaceChildren(...Array.from(freshTable.childNodes).map((node) => document.importNode(node, true)));
            this.rows = new Map();
            queue.clear();
            this.applyHidden();
            this.markEditableHeaders();
            this.restoreWidths();
        } else {
            let waiting = false;
            ids.forEach((id) => {
                const row = table.querySelector('tr[data-record-id="' + id + '"]');
                if (!row) return queue.delete(id);
                if (this.rowIsBusy(row)) {
                    waiting = true;
                    return;
                }
                const replacement = freshTable.querySelector('tr[data-record-id="' + id + '"]');
                if (replacement) row.replaceWith(document.importNode(replacement, true));
                else row.remove(); // deleted by a colleague
                this.rows?.delete(row);
                queue.delete(id);
            });
            this.applyHidden();
            if (waiting) this.waitForIdle();
        }
        if (this.liveBy) {
            this.toolbarMessage('Updated by ' + this.liveBy);
            this.liveBy = null;
        }
    }

    dirty(event) {
        const row = event.target.closest('[data-document-sheet-row]');
        if (!row || event.target.readOnly) return;
        if (event.target.value === MANAGE) {
            event.target.value = event.target.dataset.previous ?? event.target.querySelector('option[selected]')?.value ?? '';
            this.openManager(event.target.name.endsWith('[status]') ? 'status' : 'campus');
            return;
        }
        const state = this.stateFor(row);
        if (event.target.type === 'date') this.markEmptyDates(row);
        state.revision++;
        state.dirty = true;
        if (event.target.name?.endsWith('[status]')) this.paintStatus(event.target);
        row.classList.add('is-dirty');
        this.message(row, state.saving ? 'Saving latest changes...' : 'Waiting to save...');
        this.schedule(row, event.type === 'input' ? 800 : 100);
    }

    schedule(row, delay = 800) {
        const state = this.stateFor(row);
        clearTimeout(state.timer);
        state.timer = setTimeout(() => this.flush(row), delay);
    }

    flush(row) {
        const state = this.stateFor(row);
        if (!state.dirty || state.saving || state.uncertain) return;
        const form = row.querySelector('form');
        this.fillHiddenDefaults(row);
        if (!form.checkValidity()) {
            this.message(row, 'Complete the required fields to save automatically.');
            return;
        }
        return this.save({target: form, preventDefault() {}});
    }

    keyboard(event) {
        if (event.key !== 'Enter' || ['SELECT', 'BUTTON'].includes(event.target.tagName)) return;
        if (event.target.tagName === 'TEXTAREA' && !event.ctrlKey && !event.metaKey) return;
        const row = event.target.closest('[data-document-sheet-row]');
        if (!row) return;
        event.preventDefault();
        this.flush(row);
    }

    async save(event) {
        event.preventDefault();
        const form = event.target;
        const row = form.closest('[data-document-sheet-row]');
        const state = this.stateFor(row);
        if (state.saving || state.uncertain) return;
        clearTimeout(state.timer);
        const revision = state.revision;
        const wasNew = row.dataset.new === 'true';
        const body = new FormData(form);
        // Saves made by Undo itself must not be recorded, or Undo would just toggle forever.
        const quiet = state.quiet;
        state.quiet = false;
        const before = wasNew ? null : this.defaults(form);
        const submitted = this.values(form);
        state.saving = true;
        this.busy(row, true);
        const request = new AbortController();
        const timeout = setTimeout(() => request.abort(), 15000);
        try {
            const response = await fetch(form.action, {method: 'POST', credentials: 'same-origin', headers: {Accept: 'application/json'}, body, signal: request.signal});
            const data = await response.json();
            if (!response.ok && response.status !== 422) throw new Error('Unable to save. Your entries are still here.');
            const changed = state.revision !== revision;
            const values = changed ? this.values(form) : null;
            const focus = this.focusedField(row);
            const replacement = this.rowFrom(data.html);
            if (values) this.restoreValues(replacement.querySelector('form'), values);
            clearTimeout(state.timer);
            this.element?.querySelectorAll('thead [data-column-id]').forEach((header) => {
                if (replacement.querySelector('[data-column-id="' + header.dataset.columnId + '"]')) return;
                const current = row.querySelector('[data-column-id="' + header.dataset.columnId + '"]');
                if (current) {
                    const targetForm = replacement.querySelector('form');
                    current.querySelectorAll('input, textarea, select').forEach((field) => {
                        const key = this.fieldKey(field);
                        field.name = targetForm.name + '[' + key + ']';
                        field.id = targetForm.id + '_' + key;
                        field.setAttribute('form', targetForm.id);
                    });
                    replacement.insertBefore(current, replacement.lastElementChild);
                }
            });
            row.replaceWith(replacement);
            this.rows.delete(row);
            const next = this.stateFor(replacement);
            next.dirty = changed || response.status === 422;
            next.revision = state.revision;
            replacement.classList.toggle('is-dirty', next.dirty);
            this.restoreFocus(replacement, focus);
            if (response.ok && !quiet) this.recordChange(wasNew, before, submitted, replacement);
            if (response.ok && wasNew && data.newRow && !replacement.parentElement.querySelector?.('[data-new="true"]')) replacement.before(this.rowFrom(data.newRow));
            this.message(replacement, response.status === 422 ? 'Please correct the highlighted fields.' : (changed ? 'Saving latest changes...' : 'Saved automatically'));
            if (changed) this.schedule(replacement, 100);
        } catch (error) {
            state.dirty = true;
            state.uncertain = wasNew;
            this.message(row, wasNew ? 'Save could not be confirmed. Reload to check before entering this record again.' : 'Not saved. Your entries are still here; editing the row will retry.');
        } finally {
            clearTimeout(timeout);
            state.saving = false;
            this.busy(row, false);
        }
    }

    values(form) {
        return Object.fromEntries(Array.from(form.elements).filter((field) => field.name && !field.readOnly && field.type !== 'hidden').map((field) => [this.fieldKey(field), field.value]));
    }

    fieldKey(field) {
        return field.name?.match(/\[([^\]]+)\]$/)?.[1];
    }

    restoreValues(form, values) {
        Array.from(form.elements).forEach((field) => {
            const key = this.fieldKey(field);
            if (Object.hasOwn(values, key)) field.value = values[key];
        });
    }

    focusedField(row) {
        const field = document.activeElement;
        if (!row.contains(field)) return null;
        return {key: this.fieldKey(field), start: field.selectionStart, end: field.selectionEnd};
    }

    restoreFocus(row, focus) {
        if (!focus) return;
        const field = Array.from(row.querySelector('form').elements).find((item) => this.fieldKey(item) === focus.key);
        field?.focus({preventScroll: true});
        if (focus.start !== null && focus.start !== undefined && field?.setSelectionRange) field.setSelectionRange(focus.start, focus.end);
    }

    toolbarMessage(text) {
        this.element.querySelector('[data-sheet-message]').textContent = text;
    }

    async addRow(event) {
        const button = event.currentTarget;
        const count = 1;
        if (button.disabled) return;
        button.disabled = true;
        this.toolbarMessage('Adding rows...');
        try {
            const url = new URL(button.dataset.url, window.location.href);
            url.searchParams.set('count', String(count));
            const response = await fetch(url, {credentials: 'same-origin', headers: {Accept: 'application/json'}, signal: AbortSignal.timeout(15000)});
            if (!response.ok) throw new Error('Unable to add a row. Please try again.');
            const data = await response.json();
            const rows = (data.rows || [data.html]).map((html) => this.rowFrom(html));
            const body = this.element.querySelector('tbody');
            // The newest row goes on top.
            rows.slice().reverse().forEach((row) => body.prepend(row));
            rows[0]?.querySelector('textarea')?.focus();
            rows[0]?.scrollIntoView({behavior: 'smooth', block: 'nearest'});
            this.toolbarMessage(rows.length + ' row' + (rows.length === 1 ? '' : 's') + ' added. Enter details to save automatically.');
        } catch (error) {
            this.toolbarMessage(error.message);
        } finally {
            button.disabled = false;
        }
    }

    openManager(kind) {
        const dialog = this.element.querySelector('[data-' + kind + '-dialog]');
        dialog.querySelector('[data-manager-error]').textContent = '';
        dialog.showModal();
    }

    async saveItem(event) {
        const button = event.currentTarget;
        const dialog = button.closest('dialog');
        const kind = dialog.dataset.kind;
        const holder = button.parentElement;
        const input = holder.querySelector('input[type="text"]');
        const color = holder.querySelector('input[type="color"]');
        const isNew = holder.matches('.sheet-manager-add');
        const error = dialog.querySelector('[data-manager-error]');
        const name = input.value.trim();
        if (!name || button.disabled) {
            error.textContent = 'Enter a name.';
            return;
        }
        button.disabled = true;
        error.textContent = '';
        const body = new FormData();
        body.set('name', name);
        if (color) body.set('color', color.value);
        body.set('_token', dialog.dataset.token);
        try {
            const response = await fetch(button.dataset.url, {method: 'POST', credentials: 'same-origin', headers: {Accept: 'application/json'}, body, signal: AbortSignal.timeout(15000)});
            const data = await response.json();
            if (!response.ok) throw new Error(data.message || 'Unable to save. Please try again.');
            if (isNew) {
                this.addItem(dialog, kind, data);
                input.value = '';
            } else {
                this.selects(kind).forEach((select) => {
                    const option = Array.from(select.options).find((item) => item.value === String(data.id));
                    if (!option) return;
                    option.textContent = data.name;
                    if (kind === 'status') {
                        option.dataset.bg = data.color;
                        option.dataset.fg = data.textColor;
                        this.paintStatus(select);
                    }
                });
            }
            this.toolbarMessage(isNew ? 'Added.' : 'Saved.');
        } catch (failure) {
            error.textContent = failure.message;
        } finally {
            button.disabled = false;
        }
    }

    addItem(dialog, kind, item) {
        const row = document.createElement('li');
        const input = document.createElement('input');
        input.type = 'text';
        input.value = item.name;
        input.maxLength = 180;
        input.setAttribute('aria-label', 'Name');
        row.append(input);
        if (kind === 'status') {
            const color = document.createElement('input');
            color.type = 'color';
            color.value = item.color;
            color.setAttribute('aria-label', 'Colour');
            row.append(color);
        }
        const save = document.createElement('button');
        save.type = 'button';
        save.className = 'btn btn-sm btn-outline';
        save.textContent = 'Save';
        save.dataset.action = 'document-sheet#saveItem';
        save.dataset.url = dialog.dataset.editUrl.replace('__id__', item.id);
        row.append(save);
        dialog.querySelector('[data-manager-list]').append(row);
        this.selects(kind).forEach((select) => {
            const manage = select.querySelector('option[value="' + MANAGE + '"]');
            const option = new Option(item.name, String(item.id));
            if (kind === 'status') {
                option.dataset.bg = item.color;
                option.dataset.fg = item.textColor;
            }
            select.insertBefore(option, manage);
        });
    }

    closeDialog(event) {
        event.currentTarget.closest('dialog').close();
    }

    async openArchive(event) {
        const dialog = this.element.querySelector('[data-archive-dialog]');
        const body = dialog.querySelector('[data-archive-body]');
        body.textContent = 'Loading...';
        dialog.showModal();
        try {
            const response = await fetch(event.currentTarget.dataset.url, {credentials: 'same-origin', headers: {Accept: 'text/html'}, signal: AbortSignal.timeout(15000)});
            if (!response.ok) throw new Error();
            body.innerHTML = await response.text();
        } catch (error) {
            body.textContent = 'Unable to load the archive. Please try again.';
        }
    }

    async restore(event) {
        const button = event.currentTarget;
        if (button.disabled) return;
        button.disabled = true;
        const body = new FormData();
        body.set('_token', button.dataset.token);
        try {
            const response = await fetch(button.dataset.url, {method: 'POST', credentials: 'same-origin', headers: {Accept: 'application/json'}, body, signal: AbortSignal.timeout(15000)});
            if (!response.ok) throw new Error('Unable to restore this document. Please try again.');
            const data = await response.json();
            const sheet = this.element.querySelector('tbody');
            const restored = this.rowFrom(data.html);
            // Below the blank entry row at the top.
            sheet.insertBefore(restored, Array.from(sheet.children).find((entry) => entry.dataset.new !== 'true') || null);
            const table = button.closest('table');
            button.closest('tr').remove();
            if (!table.querySelector('tbody tr')) {
                table.replaceWith(Object.assign(document.createElement('p'), {className: 'sheet-dialog-empty', textContent: 'No archived documents. Documents you delete are kept here.'}));
            }
            this.toolbarMessage('Document restored to the register.');
        } catch (error) {
            button.disabled = false;
            this.toolbarMessage(error.message);
        }
    }

    showColumn(event) {
        const editor = this.element.querySelector('[data-column-editor]');
        editor.hidden = false;
        editor.querySelector('input:not([type="hidden"])').focus();
    }

    hideColumn() {
        this.element.querySelector('[data-column-editor]').hidden = true;
    }

    async addColumn(event) {
        event.preventDefault();
        const form = event.target;
        const button = form.querySelector('button[type="submit"]');
        if (button.disabled) return;
        const body = new FormData(form);
        button.disabled = true;
        this.toolbarMessage('Adding column...');
        try {
            const response = await fetch(form.action, {method: 'POST', credentials: 'same-origin', headers: {Accept: 'application/json'}, body, signal: AbortSignal.timeout(15000)});
            const data = await response.json();
            if (!response.ok) throw new Error(data.message || 'Unable to add the column. Please try again.');
            const columns = data.columns || [data];
            columns.forEach((column) => this.insertColumn(column));
            form.reset();
            this.hideColumn();
            this.toolbarMessage(columns.length + ' column' + (columns.length === 1 ? '' : 's') + ' added. Values save automatically.');
        } catch (error) {
            this.toolbarMessage(error.message);
        } finally {
            button.disabled = false;
        }
    }

    insertColumn(column) {
        const header = this.element.querySelector('thead tr');
        if (header.querySelector('[data-column-id="' + column.id + '"]')) return;
        const anchorKey = column.after || null;
        const heading = document.createElement('th');
        heading.scope = 'col';
        heading.dataset.columnId = column.id;
        heading.dataset.columnKey = column.key || 'column:' + column.id;
        heading.dataset.columnType = column.type || 'text';
        heading.dataset.columnOptions = JSON.stringify(column.options || []);
        heading.dataset.columnLabel = column.label;
        if (column.editUrl) heading.dataset.editUrl = column.editUrl;
        heading.textContent = column.label;
        const anchorHeading = anchorKey ? header.querySelector('th[data-column-key="' + anchorKey + '"]') : null;
        if (anchorHeading) anchorHeading.after(heading); else header.insertBefore(heading, header.lastElementChild);
        this.markEditableHeaders();
        this.element.querySelectorAll('[data-document-sheet-row]').forEach((row) => {
            if (row.querySelector('[data-column-id="' + column.id + '"]')) return;
            const cell = document.createElement('td');
            cell.dataset.columnId = column.id;
            cell.dataset.columnKey = heading.dataset.columnKey;
            if (String(column.unitId) === row.dataset.unitId) {
                cell.append(this.columnInput({...column, type: column.type || 'text'}, row.querySelector('form')));
            } else {
                cell.textContent = '—';
            }
            const anchorCell = anchorKey ? row.querySelector('td[data-column-key="' + anchorKey + '"]') : null;
            if (anchorCell) anchorCell.after(cell); else row.insertBefore(cell, row.lastElementChild);
        });
        this.syncTableWidth();
    }

    /* ---- Column resizing: drag a header's right border, like a spreadsheet. Widths are remembered in this browser. ---- */

    setupColumnResize() {
        this.widthsKey = 'document-sheet-widths';
        this.onResizeDown = (event) => this.startResize(event);
        this.onResizeMove = (event) => this.dragResize(event);
        this.onResizeUp = () => this.endResize();
        this.element.addEventListener('pointerdown', this.onResizeDown);
        this.restoreWidths();
    }

    teardownColumnResize() {
        this.element.removeEventListener('pointerdown', this.onResizeDown);
        document.removeEventListener('pointermove', this.onResizeMove);
        document.removeEventListener('pointerup', this.onResizeUp);
        document.body.classList.remove('is-col-resizing');
    }

    sheetTable() {
        return this.element.querySelector('table.office-document-table');
    }

    trackResizeEdge(event) {
        if (this.resizing) return;
        const thead = this.sheetTable()?.tHead;
        if (!thead) return;
        const hit = this.headers().find((th) => {
            const box = th.getBoundingClientRect();
            return Math.abs(event.clientX - box.right) <= 5 && event.clientY >= box.top && event.clientY <= box.bottom;
        });
        this.resizeEdge = hit || null;
        thead.style.cursor = hit ? 'col-resize' : '';
    }

    /** Pin every column to its current pixel width so one column can change without the others stretching. */
    freezeWidths() {
        const table = this.sheetTable();
        if (!table || table.dataset.frozen === 'true') return;
        const ths = Array.from(table.tHead.rows[0].cells);
        const widths = ths.map((th) => th.getBoundingClientRect().width);
        ths.forEach((th, index) => { if (widths[index] > 0) th.style.width = widths[index] + 'px'; });
        table.style.minWidth = '0';
        table.dataset.frozen = 'true';
        this.syncTableWidth();
    }

    syncTableWidth() {
        const table = this.sheetTable();
        if (!table || table.dataset.frozen !== 'true') return;
        const total = Array.from(table.tHead.rows[0].cells).filter((th) => window.getComputedStyle(th).display !== 'none').reduce((sum, th) => sum + (parseFloat(th.style.width) || th.getBoundingClientRect().width), 0);
        table.style.width = total + 'px';
    }

    startResize(event) {
        if (event.button !== 0 || !this.resizeEdge || event.target === this.plus) return;
        const th = this.resizeEdge;
        event.preventDefault();
        this.hidePlus();
        this.closeColumnPopover();
        this.freezeWidths();
        this.resizing = {th, startX: event.clientX, startWidth: th.getBoundingClientRect().width};
        document.body.classList.add('is-col-resizing');
        document.addEventListener('pointermove', this.onResizeMove);
        document.addEventListener('pointerup', this.onResizeUp);
    }

    dragResize(event) {
        if (!this.resizing) return;
        const {th, startX, startWidth} = this.resizing;
        th.style.width = Math.max(60, Math.min(900, startWidth + event.clientX - startX)) + 'px';
        this.syncTableWidth();
    }

    endResize() {
        if (!this.resizing) return;
        const {th} = this.resizing;
        this.resizing = null;
        document.body.classList.remove('is-col-resizing');
        document.removeEventListener('pointermove', this.onResizeMove);
        document.removeEventListener('pointerup', this.onResizeUp);
        const widths = this.storedWidths();
        widths[th.dataset.columnKey] = Math.round(parseFloat(th.style.width));
        try { window.localStorage.setItem(this.widthsKey, JSON.stringify(widths)); } catch { /* Storage may be disabled; the width still applies for this visit. */ }
    }

    storedWidths() {
        try {
            const parsed = JSON.parse(window.localStorage.getItem(this.widthsKey) || '{}');
            return parsed && typeof parsed === 'object' && !Array.isArray(parsed) ? parsed : {};
        } catch {
            return {};
        }
    }

    restoreWidths() {
        const stored = this.storedWidths();
        const table = this.sheetTable();
        if (!table || !Object.keys(stored).length || !table.offsetWidth) return;
        this.freezeWidths();
        this.headers().forEach((th) => {
            const width = Number(stored[th.dataset.columnKey]);
            if (width >= 60 && width <= 900) th.style.width = width + 'px';
        });
        this.syncTableWidth();
    }

    async remove(event) {
        const button = event.currentTarget;
        const row = button.closest('[data-document-sheet-row]');
        const state = this.stateFor(row);
        if (state.saving || !window.confirm('Delete this document? It will be moved to the archive, where you can restore it.')) return;
        clearTimeout(state.timer);
        state.saving = true;
        this.busy(row, true);
        this.message(row, 'Deleting...');
        const request = new AbortController();
        const timeout = setTimeout(() => request.abort(), 15000);
        try {
            const body = new FormData();
            body.set('_token', button.dataset.token);
            const response = await fetch(button.dataset.url, {method: 'POST', credentials: 'same-origin', headers: {Accept: 'application/json'}, body, signal: request.signal});
            if (!response.ok) throw new Error('Unable to delete this record. Please try again.');
            if (button.dataset.restoreUrl) this.pushUndo({kind: 'delete', id: row.dataset.recordId, url: button.dataset.restoreUrl, token: button.dataset.restoreToken, nextId: row.nextElementSibling?.dataset.recordId || null, label: 'row'});
            row.remove();
            this.rows.delete(row);
        } catch (error) {
            this.message(row, error.name === 'AbortError' ? 'Request timed out. Refresh to check whether it was deleted.' : error.message);
        } finally {
            clearTimeout(timeout);
            state.saving = false;
            this.busy(row, false);
        }
    }

    rowFrom(html) {
        const table = document.createElement('table');
        table.innerHTML = '<tbody>' + html + '</tbody>';
        return table.querySelector('tr');
    }

    message(row, text) {
        row.querySelector('[data-row-message]').textContent = text;
        this.toolbarMessage(text);
    }

    busy(row, active) {
        row.dataset.busy = String(active);
        row.setAttribute('aria-busy', String(active));
        row.querySelectorAll('button').forEach((button) => { button.disabled = active; });
        if (active) this.message(row, 'Saving...');
    }

    /* ---- Column adder: hover "+" on a header's right border, then a small configuration popover. ---- */

    setupColumnAdder() {
        const form = this.element.querySelector('[data-column-editor] form');
        this.columnUrl = form?.action;
        this.columnToken = form?.querySelector('input[name$="[_token]"]')?.value;
        if (!this.columnUrl || !this.columnToken) return;
        this.plus = document.createElement('button');
        this.plus.type = 'button';
        this.plus.className = 'sheet-col-plus';
        this.plus.hidden = true;
        this.plus.textContent = '+';
        this.plus.setAttribute('aria-label', 'Add a column to the right');
        this.plus.title = 'Add column';
        this.plus.addEventListener('mouseenter', () => clearTimeout(this.plusTimer));
        this.plus.addEventListener('mouseleave', () => this.hidePlusSoon());
        this.plus.addEventListener('click', () => this.openColumnPopover(this.plusTarget));
        document.body.append(this.plus);
        this.onHeaderMove = (event) => this.trackHeader(event);
        this.onHeaderLeave = (event) => {
            // Moving onto the + itself leaves the table but must not hide the button.
            if (event.relatedTarget === this.plus) return;
            if (!this.resizing) this.resizeEdge = null;
            clearTimeout(this.deleteTimer);
            this.hoverTh = null;
            this.scheduleDeleteClose();
            this.hidePlusSoon();
        };
        this.onDocumentDown = (event) => {
            if (event.target.closest?.('.select-menu')) return; // the styled list for the Column type menu lives outside the popover
            if (this.popover && !this.popover.hidden && !this.popover.contains(event.target) && event.target !== this.plus) this.closeColumnPopover();
        };
        this.onDocumentKey = (event) => {
            if (event.key === 'Escape') this.closeDeleteConfirm();
            if (event.key === 'Escape' && this.popover && !this.popover.hidden && !document.querySelector('.select-menu')) this.closeColumnPopover();
        };
        this.onHide = (event) => {
            if (event?.target instanceof Node && (this.popover?.contains(event.target) || event.target.closest?.('.select-menu'))) return;
            this.hidePlus();
            this.closeColumnPopover();
            this.closeDeleteConfirm();
        };
        this.element.addEventListener('mousemove', this.onHeaderMove);
        this.element.addEventListener('mouseleave', this.onHeaderLeave);
        this.element.addEventListener('dblclick', (event) => {
            if (this.resizeEdge) return;
            const th = event.target.closest('thead th[data-edit-url]');
            if (th) this.openColumnPopover(th, true);
        });
        this.element.addEventListener('keydown', (event) => {
            const th = event.target.closest?.('thead th[data-edit-url]');
            if (th && event.key === 'Enter') this.openColumnPopover(th, true);
        });
        document.addEventListener('pointerdown', this.onDocumentDown);
        document.addEventListener('keydown', this.onDocumentKey);
        window.addEventListener('resize', this.onHide);
        window.addEventListener('scroll', this.onHide, true);
        this.markEditableHeaders();
    }

    teardownColumnAdder() {
        if (!this.plus) return;
        this.element.removeEventListener('mousemove', this.onHeaderMove);
        this.element.removeEventListener('mouseleave', this.onHeaderLeave);
        document.removeEventListener('pointerdown', this.onDocumentDown);
        document.removeEventListener('keydown', this.onDocumentKey);
        window.removeEventListener('resize', this.onHide);
        window.removeEventListener('scroll', this.onHide, true);
        this.plus.remove();
        this.popover?.remove();
        this.confirm?.remove();
        clearTimeout(this.deleteTimer);
        clearTimeout(this.deleteCloseTimer);
    }

    markEditableHeaders() {
        this.element.querySelectorAll('thead th[data-edit-url]').forEach((th) => {
            th.tabIndex = 0;
            th.title = 'Double-click to rename or edit this column';
        });
    }

    headers() {
        return Array.from(this.element.querySelectorAll('thead th[data-column-key]')).filter((th) => th.offsetWidth > 0);
    }

    trackHeader(event) {
        this.trackResizeEdge(event);
        if (this.resizing) return;
        this.trackDeleteIntent(event);
        if (this.popover && !this.popover.hidden) return;
        const hit = this.headers().find((th) => {
            const box = th.getBoundingClientRect();
            return Math.abs(event.clientX - box.right) <= 10 && event.clientY >= box.top && event.clientY <= box.bottom;
        });
        if (!hit) return this.hidePlusSoon();
        clearTimeout(this.plusTimer);
        this.plusTarget = hit;
        const box = hit.getBoundingClientRect();
        this.plus.style.left = (box.right - 11) + 'px';
        this.plus.style.top = (box.top + box.height / 2 - 11) + 'px';
        this.plus.hidden = false;
    }

    hidePlusSoon() {
        clearTimeout(this.plusTimer);
        this.plusTimer = setTimeout(() => this.hidePlus(), 160);
    }

    hidePlus() {
        if (this.plus) this.plus.hidden = true;
    }

    buildPopover() {
        const box = document.createElement('div');
        box.className = 'sheet-col-popover';
        box.hidden = true;
        box.setAttribute('role', 'dialog');
        box.setAttribute('aria-modal', 'false');
        box.setAttribute('aria-labelledby', 'sheet-col-title');
        box.innerHTML = '<h3 id="sheet-col-title" data-col-title>Add column</h3>'
            + '<label>Column name<input type="text" maxlength="80" data-col-name autocomplete="off" placeholder="e.g. Remarks"></label>'
            + '<label>Column type<select data-col-type><option value="dropdown">Dropdown</option><option value="date">Date</option><option value="amount">Amount (PHP)</option><option value="text">Plain</option></select></label>'
            + '<div class="sheet-col-options" data-col-options-wrap><span class="sheet-col-options-label">Dropdown options</span><ul data-col-options></ul><button type="button" class="sheet-col-add-option" data-col-add-option>+ Add option</button></div>'
            + '<p class="sheet-col-error" role="alert" data-col-error></p>'
            + '<div class="sheet-col-actions"><button type="button" class="btn btn-sm btn-outline" data-col-cancel>Cancel</button><button type="button" class="btn btn-sm" data-col-save>Add column</button></div>';
        box.querySelector('[data-col-type]').addEventListener('change', () => this.syncPopoverType());
        box.querySelector('[data-col-add-option]').addEventListener('click', () => { this.addOptionRow('').querySelector('input').focus(); });
        box.querySelector('[data-col-cancel]').addEventListener('click', () => this.closeColumnPopover());
        box.querySelector('[data-col-save]').addEventListener('click', () => this.saveColumnPopover());
        box.addEventListener('keydown', (event) => {
            if (event.key !== 'Enter' || event.target.tagName === 'BUTTON') return;
            event.preventDefault();
            if (event.target.matches('[data-col-options] input')) {
                const next = event.target.closest('li').nextElementSibling?.querySelector('input');
                if (next) next.focus(); else this.addOptionRow('').querySelector('input').focus();
                return;
            }
            this.saveColumnPopover();
        });
        document.body.append(box);
        return box;
    }

    addOptionRow(value) {
        const item = document.createElement('li');
        const input = document.createElement('input');
        input.type = 'text';
        input.maxLength = 80;
        input.value = value;
        input.setAttribute('aria-label', 'Dropdown option');
        input.placeholder = 'Option';
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'sheet-col-remove-option';
        remove.setAttribute('aria-label', 'Remove option');
        remove.textContent = '×';
        remove.addEventListener('click', () => item.remove());
        item.append(input, remove);
        this.popover.querySelector('[data-col-options]').append(item);
        return item;
    }

    syncPopoverType() {
        const dropdown = this.popover.querySelector('[data-col-type]').value === 'dropdown';
        this.popover.querySelector('[data-col-options-wrap]').hidden = !dropdown;
        if (dropdown && !this.popover.querySelector('[data-col-options] li')) {
            this.addOptionRow('');
            this.addOptionRow('');
        }
    }

    openColumnPopover(th, editing = false) {
        if (!th) return;
        this.hidePlus();
        this.popover ??= this.buildPopover();
        const popover = this.popover;
        this.popoverState = {anchor: th, editing};
        popover.querySelector('[data-col-title]').textContent = editing ? 'Edit column' : 'Add column';
        popover.querySelector('[data-col-save]').textContent = editing ? 'Save' : 'Add column';
        popover.querySelector('[data-col-error]').textContent = '';
        const name = popover.querySelector('[data-col-name]');
        const type = popover.querySelector('[data-col-type]');
        popover.querySelector('[data-col-options]').replaceChildren();
        if (editing) {
            type.replaceChildren(new Option('Dropdown', 'dropdown'), new Option('Date', 'date'), new Option('Amount (PHP)', 'amount'), new Option('Plain text', 'text'));
            name.value = th.dataset.columnLabel || th.textContent.trim();
            type.value = th.dataset.columnType;
            type.disabled = true;
            if (th.dataset.columnType === 'text') {
                type.replaceChildren(new Option('Plain text', 'text'));
                type.value = 'text';
            }
            JSON.parse(th.dataset.columnOptions || '[]').forEach((option) => this.addOptionRow(option));
        } else {
            if (!type.querySelector('option[value="dropdown"]')) {
                type.replaceChildren(new Option('Dropdown', 'dropdown'), new Option('Date', 'date'), new Option('Amount (PHP)', 'amount'), new Option('Plain text', 'text'));
            }
            name.value = '';
            type.disabled = false;
            type.value = 'dropdown';
        }
        popover.hidden = false;
        this.syncPopoverType();
        const box = th.getBoundingClientRect();
        const width = popover.offsetWidth || 300;
        popover.style.left = Math.max(8, Math.min(editing ? box.left : box.right - 12, window.innerWidth - width - 8)) + 'px';
        popover.style.top = Math.min(box.bottom + 8, window.innerHeight - popover.offsetHeight - 8) + 'px';
        name.focus();
    }

    closeColumnPopover() {
        if (this.popover) this.popover.hidden = true;
    }

    async saveColumnPopover() {
        const popover = this.popover;
        const {anchor, editing} = this.popoverState;
        const error = popover.querySelector('[data-col-error]');
        const label = popover.querySelector('[data-col-name]').value.trim();
        const type = popover.querySelector('[data-col-type]').value;
        const options = Array.from(popover.querySelectorAll('[data-col-options] input')).map((input) => input.value.trim()).filter(Boolean);
        error.textContent = '';
        if (!label) { error.textContent = 'Enter a column name.'; return; }
        if (type === 'dropdown' && new Set(options).size === 0) { error.textContent = 'Add at least one dropdown option.'; return; }
        if (new Set(options).size !== options.length) { error.textContent = 'Dropdown options must be different from each other.'; return; }
        const body = new FormData();
        body.set('_token', this.columnToken);
        if (editing) {
            body.set('label', label);
            body.set('options', JSON.stringify(options));
        } else {
            body.set('office_document_column[label]', label);
            body.set('office_document_column[type]', type);
            body.set('office_document_column[options]', JSON.stringify(options));
            body.set('office_document_column[after]', anchor.dataset.columnKey);
            body.set('office_document_column[count]', '1');
            body.set('office_document_column[_token]', this.columnToken);
        }
        const save = popover.querySelector('[data-col-save]');
        save.disabled = true;
        try {
            const response = await fetch(editing ? anchor.dataset.editUrl : this.columnUrl, {method: 'POST', credentials: 'same-origin', headers: {Accept: 'application/json'}, body, signal: AbortSignal.timeout(15000)});
            const data = await response.json();
            if (!response.ok) throw new Error(data.message || 'Unable to save the column. Please try again.');
            if (editing) {
                this.pushUndo({kind: 'column-edit', id: data.id, editUrl: anchor.dataset.editUrl, label: anchor.dataset.columnLabel || label, options: JSON.parse(anchor.dataset.columnOptions || '[]')});
                this.updateColumn(data);
            } else {
                this.insertColumn(data);
                this.pushUndo({kind: 'column-add', id: data.id, editUrl: data.editUrl, label: data.label});
            }
            this.closeColumnPopover();
            this.toolbarMessage(editing ? 'Column updated.' : 'Column added. Values save automatically.');
        } catch (failure) {
            error.textContent = failure.message;
        } finally {
            save.disabled = false;
        }
    }

    /* ---- Delete confirmation: rests on a header for a moment, then asks before deleting (same look as the log-out prompt). ---- */

    trackDeleteIntent(event) {
        const th = event.target.closest?.('thead th[data-column-key]');
        const box = th?.getBoundingClientRect();
        // Near the right border the pointer is aiming at the resize handle or the + button, not at the header.
        const aimingAtBorder = box && Math.abs(event.clientX - box.right) <= 14;
        const busy = (this.popover && !this.popover.hidden) || this.resizing;
        if (!th || aimingAtBorder || busy) {
            clearTimeout(this.deleteTimer);
            this.hoverTh = null;
            if (!th || busy) this.scheduleDeleteClose();
            return;
        }
        if (this.confirm && !this.confirm.hidden && this.confirmTh === th) {
            clearTimeout(this.deleteCloseTimer);
            return;
        }
        if (this.hoverTh === th) return;
        clearTimeout(this.deleteTimer);
        this.hoverTh = th;
        this.deleteTimer = setTimeout(() => this.openDeleteConfirm(th), 650);
    }

    scheduleDeleteClose() {
        if (!this.confirm || this.confirm.hidden) return;
        clearTimeout(this.deleteCloseTimer);
        this.deleteCloseTimer = setTimeout(() => this.closeDeleteConfirm(), 450);
    }

    buildConfirm() {
        const box = document.createElement('div');
        box.className = 'logout-confirmation sheet-col-confirm';
        box.hidden = true;
        box.setAttribute('role', 'alertdialog');
        box.setAttribute('aria-labelledby', 'sheet-col-confirm-title');
        box.innerHTML = '<h2 id="sheet-col-confirm-title">Are you sure you want to delete column?</h2>'
            + '<div class="logout-confirmation-actions"><button class="btn btn-primary" type="button" data-confirm-yes>Yes</button><button class="btn btn-outline" type="button" data-confirm-no>No</button></div>';
        box.addEventListener('mouseenter', () => clearTimeout(this.deleteCloseTimer));
        box.addEventListener('mouseleave', () => this.scheduleDeleteClose());
        box.querySelector('[data-confirm-no]').addEventListener('click', () => this.closeDeleteConfirm());
        box.querySelector('[data-confirm-yes]').addEventListener('click', () => {
            const th = this.confirmTh;
            this.closeDeleteConfirm();
            if (th?.isConnected) this.deleteColumn(th);
        });
        document.body.append(box);
        return box;
    }

    openDeleteConfirm(th) {
        if (!th.isConnected || this.resizing) return;
        this.hidePlus();
        this.confirm ??= this.buildConfirm();
        this.confirmTh = th;
        clearTimeout(this.deleteCloseTimer);
        const box = th.getBoundingClientRect();
        this.confirm.hidden = false;
        const width = this.confirm.offsetWidth;
        this.confirm.style.left = Math.max(8, Math.min(box.left + box.width / 2 - width / 2, window.innerWidth - width - 8)) + 'px';
        this.confirm.style.top = Math.min(box.bottom + 2, window.innerHeight - this.confirm.offsetHeight - 8) + 'px';
        this.confirm.querySelector('[data-confirm-no]').focus({preventScroll: true});
    }

    closeDeleteConfirm() {
        clearTimeout(this.deleteTimer);
        clearTimeout(this.deleteCloseTimer);
        this.hoverTh = null;
        if (this.confirm) this.confirm.hidden = true;
    }

    async deleteColumn(th) {
        const label = th.dataset.columnLabel || th.firstChild?.textContent?.trim() || 'Column';
        if (th.dataset.editUrl) {
            const body = new FormData();
            body.set('_token', this.columnToken);
            try {
                const response = await fetch(th.dataset.editUrl.replace(/\/edit$/, '/delete'), {method: 'POST', credentials: 'same-origin', headers: {Accept: 'application/json'}, body, signal: AbortSignal.timeout(15000)});
                if (!response.ok) throw new Error((await response.json().catch(() => ({}))).message || 'Unable to delete the column. Please try again.');
                const id = th.dataset.columnId;
                this.element.querySelectorAll('td[data-column-id="' + id + '"]').forEach((cell) => cell.remove());
                th.remove();
                this.pushUndo({kind: 'custom', id, label});
            } catch (error) {
                this.toolbarMessage(error.message);
                return;
            }
        } else {
            // The fixed fields are part of every record, so they are hidden rather than erased; their data is kept.
            const key = th.dataset.columnKey;
            this.setHidden([...this.hiddenKeys().filter((item) => item !== key), key]);
            this.pushUndo({kind: 'builtin', key, label});
        }
        this.syncTableWidth();
        this.hidePlus();
        this.closeColumnPopover();
        this.toolbarMessage('"' + label + '" deleted. Use the Undo button to bring it back.');
    }

    /* ---- Hidden fixed columns and the undo list (kept in this browser). ---- */

    readList(key) {
        try {
            const parsed = JSON.parse(window.localStorage.getItem(key) || '[]');
            return Array.isArray(parsed) ? parsed : [];
        } catch {
            return [];
        }
    }

    writeList(key, list) {
        try { window.localStorage.setItem(key, JSON.stringify(list)); } catch { /* Storage may be disabled. */ }
    }

    hiddenKeys() {
        return this.readList('document-sheet-hidden').filter((key) => typeof key === 'string' && /^[A-Za-z]+$/.test(key));
    }

    setHidden(keys) {
        this.writeList('document-sheet-hidden', keys);
        this.applyHidden();
    }

    applyHidden() {
        let style = document.head.querySelector('style[data-sheet-hidden]');
        const keys = this.hiddenKeys();
        if (!style && !keys.length) return;
        if (!style) {
            style = document.createElement('style');
            style.dataset.sheetHidden = '';
            document.head.append(style);
        }
        style.textContent = keys.map((key) => '.office-document-table :is(th, td)[data-column-key="' + key + '"] { display: none; }').join('\n');
    }

    /** Hidden fixed fields still have to hold valid values when a new row is saved. */
    fillHiddenDefaults(row) {
        if (row.dataset.new !== 'true') return;
        const keys = this.hiddenKeys();
        if (!keys.length) return;
        const field = (name) => row.querySelector('[name$="[' + name + ']"]');
        if (keys.includes('campus') || keys.includes('status')) {
            ['campus', 'status'].filter((name) => keys.includes(name)).forEach((name) => {
                const select = field(name);
                if (select && !select.value) select.value = Array.from(select.options).find((option) => option.value && option.value !== MANAGE)?.value ?? '';
            });
        }
        const text = {particular: '-', amount: '0'};
        Object.entries(text).forEach(([name, value]) => {
            const input = field(name);
            if (keys.includes(name) && input && !input.value) input.value = value;
        });
        const received = field('receivedAt');
        if (keys.includes('receivedAt') && received && !received.value) {
            const now = new Date();
            received.value = now.getFullYear() + '-' + String(now.getMonth() + 1).padStart(2, '0') + '-' + String(now.getDate()).padStart(2, '0');
        }
    }

    /* ---- Change history: every edit to the table can be undone, newest first. ---- */

    historyList() {
        // Column deletions survive a refresh; the other kinds only make sense within this visit.
        this.history ??= this.readList('document-sheet-undo').filter((item) => item && (item.kind === 'builtin' || item.kind === 'custom'));
        return this.history;
    }

    pushUndo(item) {
        const list = this.historyList();
        list.push(item);
        if (list.length > 50) list.shift();
        this.persistHistory();
        this.refreshUndo();
    }

    persistHistory() {
        this.writeList('document-sheet-undo', this.historyList().filter((item) => item.kind === 'builtin' || item.kind === 'custom'));
    }

    describeUndo(item) {
        switch (item.kind) {
            case 'edit': return 'last cell change';
            case 'create': return 'new row';
            case 'delete': return 'deleted row';
            case 'column-add': return 'added column "' + item.label + '"';
            case 'column-edit': return 'column change';
            default: return 'deleted column "' + item.label + '"';
        }
    }

    refreshUndo() {
        const button = this.element.querySelector('.sheet-undo');
        if (!button) return;
        const last = this.historyList().at(-1);
        button.disabled = !last;
        const shortcut = /Mac|iPhone|iPad/.test(window.navigator?.platform || '') ? '⌘Z' : 'Ctrl+Z';
        button.title = last ? 'Undo ' + this.describeUndo(last) + ' (' + shortcut + ')' : 'Nothing to undo';
        button.setAttribute('aria-label', button.title);
    }

    defaultValue(field) {
        if (field.tagName === 'SELECT') return Array.from(field.options).find((option) => option.defaultSelected)?.value ?? field.options[0]?.value ?? '';
        return field.defaultValue ?? '';
    }

    /** The values a row had when it was last drawn from the server, i.e. before the edit being saved. */
    defaults(form) {
        return Object.fromEntries(Array.from(form.elements).filter((field) => field.name && !field.readOnly && field.type !== 'hidden').map((field) => [this.fieldKey(field), this.defaultValue(field)]));
    }

    recordChange(wasNew, before, submitted, row) {
        const id = row.dataset.recordId;
        if (!id) return;
        if (wasNew) {
            const remove = row.querySelector('[data-action="document-sheet#remove"]');
            if (remove) this.pushUndo({kind: 'create', id, url: remove.dataset.url, token: remove.dataset.token, label: 'row'});
            return;
        }
        const changed = Object.keys(submitted).filter((key) => before[key] !== submitted[key]);
        if (!changed.length) return;
        // Typing in the same cell across several autosaves is one step: keep the earliest value to return to.
        const last = this.historyList().at(-1);
        const now = Date.now();
        if (last?.kind === 'edit' && last.id === id && now - last.at < 5000 && changed.every((key) => key in last.before)) {
            last.at = now;
            return;
        }
        this.pushUndo({kind: 'edit', id, at: now, before: Object.fromEntries(changed.map((key) => [key, before[key]])), label: 'cell'});
    }

    findRow(id) {
        return this.element.querySelector('[data-document-sheet-row][data-record-id="' + id + '"]');
    }

    async post(url, fields = {}) {
        const body = new FormData();
        Object.entries(fields).forEach(([key, value]) => body.set(key, value));
        const response = await fetch(url, {method: 'POST', credentials: 'same-origin', headers: {Accept: 'application/json'}, body, signal: AbortSignal.timeout(15000)});
        const data = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(data.message || 'That change can no longer be undone.');
        return data;
    }

    removeColumnDom(id) {
        this.element.querySelectorAll('td[data-column-id="' + id + '"]').forEach((cell) => cell.remove());
        this.element.querySelector('thead th[data-column-id="' + id + '"]')?.remove();
        this.syncTableWidth();
    }

    /* ---- Ctrl+Z / Cmd+Z does exactly what the Undo button does. ---- */

    setupUndoShortcut() {
        this.onUndoKey = (event) => {
            if (!(event.ctrlKey || event.metaKey) || event.shiftKey || event.altKey || event.key.toLowerCase() !== 'z') return;
            const target = event.target;
            // Only inside the register (or with nothing focused). Search boxes, dialogs and the column panel keep their own undo.
            const inside = this.element.contains(target) || target === document.body;
            if (!inside || target.closest?.('.sheet-col-popover, .sheet-col-confirm, dialog')) return;
            event.preventDefault(); // stop the browser undoing text inside a single cell
            this.undoFromKeyboard();
        };
        document.addEventListener('keydown', this.onUndoKey);
    }

    teardownUndoShortcut() {
        if (this.onUndoKey) document.removeEventListener('keydown', this.onUndoKey);
    }

    async undoFromKeyboard() {
        // Edits still waiting for their autosave are saved first, so Ctrl+Z reverses what was just typed.
        await this.settle();
        await this.undo();
    }

    /** True while a row has typed changes that are not saved yet (used before switching register tabs). */
    hasPendingChanges() {
        return Array.from(this.rows ?? []).some(([row, state]) => row.isConnected && (state.dirty || state.saving));
    }

    /**
     * Saves every row still waiting for its autosave and waits for saves in flight.
     * Returns how many rows are still unsaved afterwards (e.g. a new row missing required fields).
     */
    async settle() {
        for (const [row, state] of this.rows ?? []) {
            if (row.isConnected && state.dirty && !state.saving && !state.uncertain) await this.flush(row);
        }
        for (let waited = 0; waited < 3000 && Array.from(this.rows?.values() ?? []).some((state) => state.saving); waited += 50) {
            await new Promise((resolve) => setTimeout(resolve, 50));
        }
        return Array.from(this.rows ?? []).filter(([row, state]) => row.isConnected && (state.dirty || state.saving)).length;
    }

    async undo() {
        if (this.undoBusy) return;
        const list = this.historyList();
        const item = list.at(-1);
        if (!item) return;
        // A restored custom column comes back with its saved values, so reload once any pending edits are saved.
        if (item.kind === 'custom' && Array.from(this.rows?.values() ?? []).some((state) => state.dirty || state.saving)) {
            this.toolbarMessage('Wait for your changes to finish saving, then click Undo again.');
            return;
        }
        this.undoBusy = true;
        list.pop();
        this.persistHistory();
        this.refreshUndo();
        try {
            await this.applyUndo(item);
        } catch (error) {
            this.toolbarMessage(error.message);
        } finally {
            this.undoBusy = false;
        }
    }

    async applyUndo(item) {
        switch (item.kind) {
            case 'builtin':
                this.setHidden(this.hiddenKeys().filter((key) => key !== item.key));
                this.syncTableWidth();
                this.toolbarMessage('"' + item.label + '" restored.');
                return;
            case 'custom': {
                const url = this.element.querySelector('.sheet-undo').dataset.restoreUrl.replace('__id__', encodeURIComponent(item.id));
                await this.post(url, {_token: this.columnToken});
                this.toolbarMessage('"' + item.label + '" restored.');
                window.location.reload();
                return;
            }
            case 'column-add':
                await this.post(item.editUrl.replace(/\/edit$/, '/delete'), {_token: this.columnToken});
                this.removeColumnDom(item.id);
                this.toolbarMessage('Column "' + item.label + '" removed.');
                return;
            case 'column-edit': {
                const data = await this.post(item.editUrl, {_token: this.columnToken, label: item.label, options: JSON.stringify(item.options)});
                this.updateColumn(data);
                this.toolbarMessage('Column change undone.');
                return;
            }
            case 'create': {
                await this.post(item.url, {_token: item.token});
                const row = this.findRow(item.id);
                if (row) { this.rows?.delete(row); row.remove(); }
                this.toolbarMessage('New row removed. It is kept in the archive.');
                return;
            }
            case 'delete': {
                const data = await this.post(item.url, {_token: item.token});
                const restored = this.rowFrom(data.html);
                const body = this.element.querySelector('tbody');
                const next = item.nextId ? this.findRow(item.nextId) : null;
                body.insertBefore(restored, next);
                this.toolbarMessage('Row restored.');
                return;
            }
            case 'edit': {
                const row = this.findRow(item.id);
                if (!row) throw new Error('That row is no longer in the table.');
                const form = row.querySelector('form');
                Object.entries(item.before).forEach(([key, value]) => {
                    const field = Array.from(form.elements).find((candidate) => this.fieldKey(candidate) === key);
                    if (!field) return;
                    field.value = value;
                    if (field.name.endsWith('[status]')) this.paintStatus(field);
                });
                this.markEmptyDates(row);
                const state = this.stateFor(row);
                state.quiet = true;
                state.dirty = true;
                state.revision++;
                row.classList.add('is-dirty');
                await this.flush(row);
                state.quiet = false;
                this.toolbarMessage('Change undone.');
                return;
            }
        }
    }

    updateColumn(column) {
        const th = this.element.querySelector('thead th[data-column-id="' + column.id + '"]');
        if (th) {
            th.textContent = column.label;
            th.dataset.columnLabel = column.label;
            this.markEditableHeaders();
            th.dataset.columnOptions = JSON.stringify(column.options);
        }
        this.element.querySelectorAll('[data-document-sheet-row] td[data-column-id="' + column.id + '"]').forEach((cell) => {
            const field = cell.querySelector('input, select');
            if (!field) return;
            field.setAttribute('aria-label', column.label);
            if (column.type === 'dropdown' && field.tagName === 'SELECT') this.fillOptions(field, column.options, field.value);
        });
    }

    fillOptions(select, options, current) {
        const values = current && !options.includes(current) ? [...options, current] : options;
        select.replaceChildren(new Option('', ''), ...values.map((value) => new Option(value, value)));
        select.value = current || '';
    }

    columnInput(column, form) {
        let input;
        if (column.type === 'dropdown') {
            input = document.createElement('select');
            this.fillOptions(input, column.options || [], '');
        } else {
            input = document.createElement('input');
            input.type = column.type === 'date' ? 'date' : 'text';
            if (column.type === 'amount') input.inputMode = 'decimal';
            if (column.type === 'text') input.maxLength = 2000;
        }
        input.name = form.name + '[column_' + column.id + ']';
        input.id = form.id + '_column_' + column.id;
        input.setAttribute('form', form.id);
        input.setAttribute('aria-label', column.label);
        if (column.type !== 'amount') return input;
        const wrapper = document.createElement('div');
        wrapper.className = 'sheet-money';
        wrapper.append('₱ ', input);
        return wrapper;
    }
}
