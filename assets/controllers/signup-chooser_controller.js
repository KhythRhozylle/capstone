import { Controller } from '@hotwired/stimulus';

// Asks whether the visitor is signing up as a student or as staff.
// Without JavaScript the "Sign up" link goes straight to the student form,
// which links to the staff form.
export default class extends Controller {
    static targets = ['dialog'];

    open(event) {
        event.preventDefault();
        this.dialogTarget.showModal();
    }

    close() {
        this.dialogTarget.close();
    }

    closeOnBackdrop(event) {
        if (event.target === this.dialogTarget) {
            this.close();
        }
    }

    disconnect() {
        this.dialogTarget.close();
    }
}
