/**
 * Optional "Why are you deactivating?" survey on the Plugins screen.
 * Never blocks deactivation: Skip deactivates at once, Send deactivates once the request
 * finishes or after a short timeout, whichever comes first. Bulk actions aren't intercepted.
 */
(function () {
    'use strict';

    const config = window.EVENTADMIN_DEACTIVATION_FEEDBACK;
    const dialog = document.getElementById('eventadmin-deactivation-feedback');
    if (!config || !dialog || typeof dialog.showModal !== 'function') return;

    const form = dialog.querySelector('form');
    const sendButton = dialog.querySelector('.eventadmin-df-send');
    const skipButton = dialog.querySelector('.eventadmin-df-skip');
    const cancelButton = dialog.querySelector('.eventadmin-df-cancel');
    const contactBox = form.elements.eventadmin_df_contact;
    const emailWrap = dialog.querySelector('.eventadmin-df-email');
    let deactivateUrl = null;
    let leaving = false;

    const selectedReason = () => {
        const checked = form.querySelector('input[name="eventadmin_df_reason"]:checked');
        return checked ? checked.value : '';
    };

    function refresh() {
        const reason = selectedReason();
        dialog.querySelectorAll('.eventadmin-df-reason-extra').forEach(extra => {
            extra.hidden = extra.dataset.reason !== reason;
        });
        emailWrap.hidden = !contactBox.checked;
        const hasAnswer = reason !== '' || form.elements.eventadmin_df_message.value.trim() !== '';
        sendButton.disabled = !hasAnswer || leaving;
    }

    function deactivate() {
        if (!deactivateUrl) return;
        leaving = true;
        skipButton.disabled = true;
        sendButton.disabled = true;
        window.location.href = deactivateUrl;
    }

    // Delegated: the Plugins list re-renders its rows on live search.
    document.addEventListener('click', event => {
        const link = event.target.closest('tr[data-plugin="' + config.plugin + '"] .deactivate a');
        if (!link || event.ctrlKey || event.metaKey || event.shiftKey) return;
        event.preventDefault();
        deactivateUrl = link.href;
        leaving = false;
        form.reset();
        refresh();
        dialog.showModal();
    });

    form.addEventListener('submit', event => event.preventDefault()); // Enter must not close it
    form.addEventListener('change', refresh);
    form.addEventListener('input', refresh);
    form.addEventListener('change', event => {
        if (event.target.name === 'eventadmin_df_reason') {
            const field = dialog.querySelector('.eventadmin-df-reason-extra[data-reason="' + event.target.value + '"] input');
            if (field) field.focus();
        } else if (event.target === contactBox && contactBox.checked) {
            form.elements.eventadmin_df_email.focus();
        }
    });

    cancelButton.addEventListener('click', () => dialog.close());
    skipButton.addEventListener('click', deactivate);

    sendButton.addEventListener('click', () => {
        const reason = selectedReason();
        const detailField = form.elements['eventadmin_df_detail_' + reason];
        const body = new URLSearchParams({
            action: 'eventadmin_deactivation_feedback',
            nonce: config.nonce,
            reason: reason,
            detail: detailField ? detailField.value.trim() : '',
            message: form.elements.eventadmin_df_message.value.trim(),
            contact: contactBox.checked ? '1' : '0',
            email: contactBox.checked ? form.elements.eventadmin_df_email.value.trim() : '',
        });

        leaving = true;
        sendButton.disabled = true;
        skipButton.disabled = true;
        sendButton.classList.add('is-busy');

        // Deactivate whatever happens: answer sent, error, or no answer within 4 seconds.
        const timer = window.setTimeout(deactivate, 4000);
        fetch(config.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
            .catch(() => null)
            .finally(() => {
                window.clearTimeout(timer);
                deactivate();
            });
    });
})();
