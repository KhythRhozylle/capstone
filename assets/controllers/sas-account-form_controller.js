import { Controller } from '@hotwired/stimulus';

/**
 * Linked dropdowns on the SAS account form: the directorate narrows the office list, and the office narrows the
 * positions to the ones that exist there. The server validates the same rules; this only keeps the form tidy.
 */
export default class extends Controller {
    static targets = ['directorate', 'office', 'position'];

    connect() {
        this.filterOffices();
    }

    filterOffices() {
        const directorate = this.directorateTarget.value;
        Array.from(this.officeTarget.querySelectorAll('optgroup')).forEach((group) => {
            let visible = 0;
            Array.from(group.querySelectorAll('option')).forEach((option) => {
                const show = !directorate || option.dataset.directorate === directorate;
                option.hidden = !show;
                option.disabled = !show;
                visible += show ? 1 : 0;
            });
            group.hidden = visible === 0;
        });
        const selected = this.officeTarget.selectedOptions[0];
        if (selected?.disabled) this.officeTarget.value = '';
        this.filterPositions();
    }

    filterPositions() {
        const office = this.officeTarget.selectedOptions[0];
        const allowed = office?.value ? (office.dataset.positions || '').split(',') : null;
        Array.from(this.positionTarget.options).forEach((option) => {
            if (!option.value) return;
            const show = !allowed || allowed.includes(option.value);
            option.hidden = !show;
            option.disabled = !show;
        });
        if (this.positionTarget.selectedOptions[0]?.disabled) this.positionTarget.value = '';
        // An office with a single position picks it straight away.
        if (allowed?.length === 1 && !this.positionTarget.value) this.positionTarget.value = allowed[0];
        if (office?.value && office.dataset.directorate && this.directorateTarget.value !== office.dataset.directorate) {
            this.directorateTarget.value = office.dataset.directorate;
        }
    }
}
