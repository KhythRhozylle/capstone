import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['badge', 'link'];
    static values = { url: String };

    connect() {
        // The initial count is already rendered on the server. Refresh cached previews only.
        this.lastRefresh = Date.now();
        if (document.documentElement.hasAttribute('data-turbo-preview')) this.lastRefresh = 0;
        this.timer = setInterval(() => this.refresh(), 15000);
    }

    disconnect() {
        clearInterval(this.timer);
        this.request?.abort();
    }

    /** The bell was clicked: its list marks everything as seen, so hide the number at once. */
    seen() {
        this.update(0);
    }

    /** A live change arrived: fetch the count now instead of waiting for the next check. */
    refreshNow() {
        this.lastRefresh = 0;
        return this.refresh({ live: true });
    }

    async refresh({ live = false } = {}) {
        // With a live connection, the periodic check is only a safety net.
        const interval = globalThis.sasRealtime?.connected ? 60000 : 15000;
        if ((document.hidden && !live) || this.loading || Date.now() - (this.lastRefresh ?? 0) < interval) return;
        this.lastRefresh = Date.now();
        this.loading = true;
        this.request = new AbortController();
        const timeout = setTimeout(() => this.request.abort(), 10000);
        try {
            const response = await fetch(this.urlValue, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin', cache: 'no-store', signal: this.request.signal,
            });
            if (!response.ok || !response.headers.get('content-type')?.includes('application/json')) return;
            const data = await response.json();
            if (Number.isSafeInteger(data.unreadCount) && data.unreadCount >= 0) this.update(data.unreadCount);
        } catch {
            // Keep the last database count when the connection is unavailable.
        } finally {
            clearTimeout(timeout);
            this.loading = false;
        }
    }

    update(count) {
        this.badgeTargets.forEach((badge) => {
            badge.textContent = count > 0 ? String(count) : '';
            badge.hidden = count === 0;
        });
        this.linkTargets.forEach((link) => {
            link.setAttribute('aria-label', count > 0 ? `Notifications, ${count} unread` : 'Notifications');
        });
    }
}
