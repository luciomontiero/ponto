document.addEventListener('DOMContentLoaded', () => {
    const dialog = document.createElement('dialog');
    dialog.className = 'confirm-modal';
    dialog.setAttribute('aria-labelledby', 'confirm-modal-title');
    dialog.setAttribute('aria-modal', 'true');
    dialog.innerHTML = `
        <div class="confirm-modal__icon" aria-hidden="true">!</div>
        <h2 id="confirm-modal-title">Confirmar ação</h2>
        <p class="confirm-modal__message"></p>
        <div class="confirm-modal__actions">
            <button type="button" class="button secondary confirm-modal__cancel">Voltar</button>
            <button type="button" class="button primary confirm-modal__accept">Confirmar</button>
        </div>`;
    document.body.append(dialog);

    const message = dialog.querySelector('.confirm-modal__message');
    const cancelButton = dialog.querySelector('.confirm-modal__cancel');
    const acceptButton = dialog.querySelector('.confirm-modal__accept');
    let pendingForm = null;
    let pendingSubmitter = null;

    const resumeSubmission = () => {
        const form = pendingForm;
        const submitter = pendingSubmitter;
        pendingForm = null;
        pendingSubmitter = null;
        if (!form?.isConnected) return;
        form.dataset.confirmed = 'true';
        if (submitter?.form === form) form.requestSubmit(submitter);
        else form.requestSubmit();
    };

    cancelButton.addEventListener('click', () => {
        pendingForm = null;
        pendingSubmitter = null;
        dialog.close();
    });
    acceptButton.addEventListener('click', () => {
        dialog.close();
        resumeSubmission();
    });
    dialog.addEventListener('cancel', () => {
        pendingForm = null;
        pendingSubmitter = null;
    });

    document.querySelectorAll('form').forEach((form) => {
        const statusField = form.querySelector('[name="employment_status"]');
        if (statusField && form.dataset.statusConfirm) {
            const initialStatus = statusField.value;
            const updateStatusConfirmation = () => {
                if (statusField.value !== initialStatus && statusField.value !== 'Ativo') {
                    form.dataset.confirm = form.dataset.statusConfirm;
                } else {
                    delete form.dataset.confirm;
                }
            };
            statusField.addEventListener('change', updateStatusConfirmation);
            updateStatusConfirmation();
        }

        form.addEventListener('submit', (event) => {
            if (form.dataset.confirmed === 'true') {
                delete form.dataset.confirmed;
                return;
            }
            if (!form.dataset.confirm) return;
            event.preventDefault();
            if (!form.reportValidity()) return;

            if (typeof dialog.showModal !== 'function') {
                if (window.confirm(form.dataset.confirm)) {
                    form.dataset.confirmed = 'true';
                    form.requestSubmit(event.submitter || undefined);
                }
                return;
            }
            if (pendingForm) return;
            pendingForm = form;
            pendingSubmitter = event.submitter || null;
            message.textContent = form.dataset.confirm;
            dialog.showModal();
            cancelButton.focus();
        });
    });
});
