import NotificationBadge from './notification-badge_controller.js';

export default class extends NotificationBadge {
    static targets = ['status'];

    update(count) {
        this.badgeTargets.forEach((badge) => {
            badge.textContent = count > 0 ? String(count) : '';
            badge.hidden = count === 0;
        });
        const description = count > 0 ? `${count} unread ${count === 1 ? 'message' : 'messages'}` : 'No unread messages';
        this.linkTargets.forEach((link) => {
            link.setAttribute('title', count > 0 ? `Chat, ${description}` : 'Chat');
        });
        this.statusTargets.forEach((status) => {
            if (status.textContent !== description) status.textContent = description;
        });
    }
}
