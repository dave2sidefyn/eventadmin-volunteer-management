jQuery(function ($) {
    const cfg = EVENTADMIN_VOL;

    // Create volunteer / Grant role modals
    $(document).on('click', '.eventadmin-modal-open', function () {
        $($(this).data('target')).css('display', 'block');
    });
    $(document).on('click', '.eventadmin-modal-close', function () {
        $(this).closest('.eventadmin-modal-overlay').hide();
    });
    $(document).on('click', '.eventadmin-modal-overlay', function (e) {
        if (e.target === this) $(this).hide();
    });

    // Copy-to-clipboard icon buttons (E-Mail / Phone columns) — the visible text is
    // truncated, so this is how an admin gets the full value without selecting it by hand.
    $(document).on('click', '.eventadmin-copy-value', function (e) {
        e.preventDefault();
        const $btn   = $(this);
        const value  = $btn.data('copy');
        const $icon  = $btn.find('.dashicons');

        function showCopied() {
            $icon.removeClass('dashicons-clipboard').addClass('dashicons-yes');
            setTimeout(function () {
                $icon.removeClass('dashicons-yes').addClass('dashicons-clipboard');
            }, 1200);
        }

        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(value).then(showCopied);
        } else {
            // Fallback for browsers/contexts without the async Clipboard API.
            const $tmp = $('<textarea>').val(value).css({position: 'fixed', left: '-9999px'}).appendTo('body');
            $tmp[0].select();
            document.execCommand('copy');
            $tmp.remove();
            showCopied();
        }
    });

    $('#eventadmin-vol-columns').on('click', function () {
        const expanded = $('#eventadmin-vol-table').toggleClass('eventadmin-compact-columns').hasClass('eventadmin-compact-columns') === false;
        $(this).attr('aria-pressed', String(expanded));
    });
    $(document).on('keydown', '#eventadmin-vol-table th[data-sort]', function (event) {
        if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); $(this).trigger('click'); }
    });

    // Volunteer table: search
    function updateCount() {
        const visible = $('#eventadmin-vol-table tbody tr:visible').length;
        $('#eventadmin-vol-count').text(visible + ' ' + (cfg.i18n.volunteers || 'volunteers'));
    }

    $('#eventadmin-vol-search').on('input', function () {
        const q = $(this).val().toLowerCase();
        $('#eventadmin-vol-table tbody tr').each(function () {
            $(this).toggle($(this).text().toLowerCase().indexOf(q) > -1);
        });
        updateCount();
    });

    // Volunteer table: sort
    let volSortCol = null, volSortAsc = true;
    $(document).on('click', '#eventadmin-vol-table thead th[data-sort]', function () {
        const col = $(this).data('sort');
        volSortAsc = volSortCol === col ? !volSortAsc : true;
        volSortCol = col;
        $('#eventadmin-vol-table thead th .eventadmin-sort-icon').text('↕').css('opacity', '.4');
        $('#eventadmin-vol-table th[data-sort]').attr('aria-sort', 'none');
        $(this).attr('aria-sort', volSortAsc ? 'ascending' : 'descending');
        $(this).find('.eventadmin-sort-icon').text(volSortAsc ? '↑' : '↓').css('opacity', '1');
        const $tbody = $('#eventadmin-vol-table tbody');
        const rows   = $tbody.find('tr').toArray();
        rows.sort(function (a, b) {
            const aVal = $(a).data(col) + '';
            const bVal = $(b).data(col) + '';
            const num  = !isNaN(parseFloat(aVal)) && !isNaN(parseFloat(bVal));
            const cmp  = num ? parseFloat(aVal) - parseFloat(bVal) : aVal.localeCompare(bVal);
            return volSortAsc ? cmp : -cmp;
        });
        $tbody.append(rows);
    });

    updateCount();

    // Create new volunteer
    // Set once a volunteer was created but the login email failed: the window stays open so the
    // warning and its details can be read and copied, and closing it then reloads the list.
    let reloadOnCreateClose = false;
    $(document).on('click', '#eventadmin-create-volunteer-modal', function (e) {
        if (reloadOnCreateClose && (e.target === this || $(e.target).closest('.eventadmin-modal-close').length)) {
            location.reload();
        }
    });

    function showCreationDetails(xhr, diagnostic, failure) {
        const details = diagnostic || {};
        const reference = details.reference || xhr.getResponseHeader('X-EventAdmin-Reference') || '';
        // Never copy responseText, statusText or exception text: a proxy/SMTP plugin may
        // include HTML, personal data or secrets. Only our structured fields are used.
        const lines = [
            'EventAdmin: ' + cfg.version,
            'Action: create_volunteer',
            'Time (UTC): ' + new Date().toISOString(),
            'HTTP status: ' + (Number(xhr.status) || 0),
            'Request result: ' + failure,
        ];
        if (/^[a-f0-9-]{36}$/i.test(reference)) lines.push('Reference: ' + reference);
        if (['validation', 'account_creation', 'account_metadata', 'login_email'].includes(details.stage)) lines.push('Last stage: ' + details.stage);
        if (['completed', 'warning', 'failed'].includes(details.status)) lines.push('Server result: ' + details.status);
        const codes = ['security_check_failed', 'insufficient_permissions', 'first_name_required', 'existing_user_email', 'existing_user_login', 'invalid_username', 'invalid_email', 'empty_user_login', 'user_login_too_long', 'db_insert_error', 'account_creation_failed', 'login_email_failed', 'unexpected_exception'];
        if (codes.includes(details.code)) lines.push('Error code: ' + details.code);
        if (Number.isSafeInteger(details.user_id) && details.user_id > 0) lines.push('Created user ID: ' + details.user_id);
        $('#eventadmin-create-volunteer-diagnostic').val(lines.join('\n'));
        $('#eventadmin-create-volunteer-details').prop('hidden', false);
    }

    $('#eventadmin-copy-creation-error').on('click', async function () {
        const field = $('#eventadmin-create-volunteer-diagnostic')[0];
        const $status = $('#eventadmin-copy-creation-status');
        function fallbackCopy() {
            field.focus();
            field.select();
            if (!document.execCommand('copy')) throw new Error('copy_failed');
        }
        try {
            if (navigator.clipboard && navigator.clipboard.writeText) {
                try { await navigator.clipboard.writeText(field.value); } catch (_) { fallbackCopy(); }
            } else {
                fallbackCopy();
            }
            $status.text(cfg.i18n_diagnostic.copied);
        } catch (_) {
            field.focus();
            field.select();
            $status.text(cfg.i18n_diagnostic.copy_failed);
        }
    });

    // No email address = offline volunteer, who can't receive a login link.
    $('#eventadmin-create-volunteer-form [name="user_identifier"]').on('input', function () {
        $('#eventadmin-create-volunteer-form [name="send_login_link"]').prop('disabled', $.trim($(this).val()) === '');
    }).trigger('input');

    $('#eventadmin-create-volunteer-form').on('submit', function (e) {
        e.preventDefault();
        const $form   = $(this);
        const $btn    = $form.find('button[type="submit"]');
        const $result = $('#eventadmin-create-volunteer-result');

        $btn.prop('disabled', true);
        $result.text('').css('color', '');
        $('#eventadmin-create-volunteer-details').prop('hidden', true).prop('open', false);
        $('#eventadmin-create-volunteer-diagnostic').val('');
        $('#eventadmin-copy-creation-status').text('');

        $.ajax({url: cfg.ajax_url, method: 'POST', dataType: 'json', data: {
            action:                            'eventadmin_create_volunteer',
            eventadmin_create_volunteer_nonce: $form.find('[name="eventadmin_create_volunteer_nonce"]').val(),
            first_name:                        $form.find('[name="first_name"]').val(),
            last_name:                         $form.find('[name="last_name"]').val(),
            user_identifier:                   $form.find('[name="user_identifier"]').val(),
            phone:                             $form.find('[name="phone"]').val(),
            send_login_link:                   $form.find('[name="send_login_link"]').is(':checked:enabled') ? '1' : '',
        }})
        .done(function (res, textStatus, xhr) {
            if (!res || typeof res.success !== 'boolean') {
                $result.css('color', '#d63638').text(cfg.i18n_diagnostic.request_failed);
                showCreationDetails(xhr, null, 'unexpected_response');
                $btn.prop('disabled', false);
                return;
            }
            if (res.success) {
                // Keep email warnings and their support details available until dismissed.
                const failed = !!(res.data && res.data.mail_failed);
                $result.css('color', failed ? '#d63638' : '').text((res.data && res.data.message) || cfg.i18n.volunteer_created);
                if (failed) {
                    reloadOnCreateClose = true;
                    showCreationDetails(xhr, res.data && res.data.diagnostic, 'email_failed');
                } else {
                    setTimeout(function () { location.reload(); }, 800);
                }
            } else {
                $result.css('color', '#d63638').text(res.data && res.data.message ? res.data.message : cfg.i18n.error);
                showCreationDetails(xhr, res.data && res.data.diagnostic, 'server_error');
                $btn.prop('disabled', false);
            }
        })
        .fail(function (xhr, textStatus) {
            $result.css('color', '#d63638').text(cfg.i18n_diagnostic.request_failed);
            showCreationDetails(xhr, xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.diagnostic,
                textStatus === 'parsererror' ? 'invalid_json' : (xhr.status ? 'http_error' : 'network_error'));
            $btn.prop('disabled', false);
        });
    });

    // Grant volunteer role
    $('#eventadmin-grant-role-form').on('submit', function (e) {
        e.preventDefault();
        const $form   = $(this);
        const $btn    = $form.find('button[type="submit"]');
        const $result = $('#eventadmin-grant-role-result');
        const userId  = $form.find('[name="user_id"]').val();

        if (!userId) return;

        $btn.prop('disabled', true);
        $result.text('');

        $.post(cfg.ajax_url, {
            action:                    'eventadmin_grant_volunteer_role',
            eventadmin_grant_role_nonce: $form.find('[name="eventadmin_grant_role_nonce"]').val(),
            user_id:                   userId,
        })
        .done(function (res) {
            if (res.success) {
                $result.text(cfg.i18n.role_granted);
                setTimeout(function () { location.reload(); }, 800);
            } else {
                $result.css('color', '#d63638').text(res.data && res.data.message ? res.data.message : cfg.i18n.error);
                $btn.prop('disabled', false);
            }
        })
        .fail(function () {
            $result.css('color', '#d63638').text(cfg.i18n.error);
            $btn.prop('disabled', false);
        });
    });

    // Remove volunteer role
    $(document).on('click', '.eventadmin-approve-volunteer', function () {
        const $btn = $(this);
        $btn.prop('disabled', true);
        $.post(cfg.ajax_url, {
            action:      'eventadmin_approve_volunteer',
            _ajax_nonce: cfg.nonce_approve,
            user_id:     $btn.data('user-id'),
        })
        .done(function (res) {
            if (res.success) {
                $btn.text(cfg.i18n.approved);
                window.location.reload();
            } else {
                $btn.prop('disabled', false);
                window.alert((res.data && res.data.message) || cfg.i18n.error);
            }
        })
        .fail(function () {
            $btn.prop('disabled', false);
            window.alert(cfg.i18n.error);
        });
    });

    $(document).on('click', '.eventadmin-remove-role', function () {
        const $btn       = $(this);
        const userId     = $btn.data('user-id');
        const name       = $btn.data('name');
        const shiftCount = parseInt($btn.data('shift-count'), 10) || 0;

        let msg;
        if (shiftCount > 0) {
            msg = cfg.i18n.remove_confirm
                .replace('{name}', name)
                .replace('{shifts}', shiftCount);
        } else {
            msg = cfg.i18n.remove_confirm_no_shifts.replace('{name}', name);
        }

        if (!window.confirm(msg)) return;

        $btn.prop('disabled', true);

        $.post(cfg.ajax_url, {
            action:      'eventadmin_remove_volunteer_role',
            _ajax_nonce: cfg.nonce_remove,
            user_id:     userId,
        })
        .done(function (res) {
            if (res.success) {
                $btn.closest('tr').fadeOut(300, function () { $(this).remove(); });
            } else {
                alert(res.data && res.data.message ? res.data.message : cfg.i18n.error);
                $btn.prop('disabled', false);
            }
        })
        .fail(function () {
            alert(cfg.i18n.error);
            $btn.prop('disabled', false);
        });
    });

    // Clear auto-deleted unverified accounts log
    $(document).on('click', '#eventadmin-clear-cleanup-log', function () {
        const $btn = $(this);

        if (!window.confirm(cfg.i18n.clear_cleanup_log_confirm)) return;

        $btn.prop('disabled', true);

        $.post(cfg.ajax_url, {
            action:      'eventadmin_clear_cleanup_log',
            _ajax_nonce: cfg.nonce_clear_cleanup_log,
        })
        .done(function (res) {
            if (res.success) {
                $('#eventadmin-cleanup-log-section').remove();
            } else {
                alert(res.data && res.data.message ? res.data.message : cfg.i18n.error);
                $btn.prop('disabled', false);
            }
        })
        .fail(function () {
            alert(cfg.i18n.error);
            $btn.prop('disabled', false);
        });
    });

    // Resend login links to volunteers who never used theirs ("Unverified"): the whole list
    // from the notice's window, or one volunteer from the row button. Small sequential
    // batches, so a long list neither times out nor floods the mail server.
    function format(str) {
        const args = Array.prototype.slice.call(arguments, 1);
        let i = 0;
        return String(str).replace(/%(\d)\$d|%d/g, function (m, pos) {
            return String(pos ? args[Number(pos) - 1] : args[i++]);
        });
    }

    function resendLoginLinks(ids, onProgress) {
        const batchSize = 5;
        const totals = {sent: [], skipped: [], failed: []};
        let index = 0;
        return new Promise(function (resolve) {
            function next() {
                if (index >= ids.length) { resolve(totals); return; }
                const batch = ids.slice(index, index + batchSize);
                $.post(cfg.ajax_url, {
                    action:      'eventadmin_resend_login_links',
                    _ajax_nonce: cfg.nonce_resend_links,
                    user_ids:    batch,
                }, null, 'json')
                .done(function (res) {
                    if (res && res.success && res.data) {
                        ['sent', 'skipped', 'failed'].forEach(function (key) {
                            totals[key] = totals[key].concat((res.data[key] || []).map(Number));
                        });
                    } else {
                        totals.failed = totals.failed.concat(batch.map(Number));
                    }
                })
                .fail(function () {
                    totals.failed = totals.failed.concat(batch.map(Number));
                })
                .always(function () {
                    index += batch.length;
                    if (onProgress) onProgress(Math.min(index, ids.length), ids.length);
                    next();
                });
            }
            next();
        });
    }

    function updateResendButton() {
        const n = $('#eventadmin-resend-links-list input:checked').length;
        $('#eventadmin-resend-links-submit').prop('disabled', n === 0);
        const total = $('#eventadmin-resend-links-list input').length;
        $('#eventadmin-resend-links-all').prop('checked', n === total).prop('indeterminate', n > 0 && n < total);
    }
    $('#eventadmin-resend-links-all').on('change', function () {
        $('#eventadmin-resend-links-list input').prop('checked', this.checked);
        updateResendButton();
    });
    $(document).on('change', '#eventadmin-resend-links-list input', updateResendButton);

    let reloadOnResendClose = false;
    $(document).on('click', '#eventadmin-resend-links-modal', function (e) {
        if (reloadOnResendClose && (e.target === this || $(e.target).closest('.eventadmin-modal-close, .eventadmin-resend-links-done').length)) {
            location.reload();
        }
    });

    $('#eventadmin-resend-links-form').on('submit', function (e) {
        e.preventDefault();
        const ids = $('#eventadmin-resend-links-list input:checked').map(function () { return Number(this.value); }).get();
        const $progress = $('#eventadmin-resend-links-progress');
        if (!ids.length) { $progress.text(cfg.i18n_resend.none); return; }

        const $form = $(this);
        $form.find('input, button[type="submit"]').prop('disabled', true);
        reloadOnResendClose = true;
        $progress.text(format(cfg.i18n_resend.progress, 0, ids.length));

        resendLoginLinks(ids, function (done, total) {
            $progress.text(format(cfg.i18n_resend.progress, done, total));
        }).then(function (totals) {
            $progress.text('');
            const $result = $('#eventadmin-resend-links-result').empty().prop('hidden', false);
            const $list = $('<ul>').css({margin: '0 0 8px', listStyle: 'disc', paddingLeft: '20px'}).appendTo($result);
            $('<li>').text(format(cfg.i18n_resend.sent, totals.sent.length)).appendTo($list);
            if (totals.skipped.length) $('<li>').text(format(cfg.i18n_resend.skipped, totals.skipped.length)).appendTo($list);
            if (totals.failed.length) $('<li>').css('color', '#d63638').text(format(cfg.i18n_resend.failed, totals.failed.length)).appendTo($list);
            $('<p>').css('color', '#646970').text(cfg.i18n_resend.delivery).appendTo($result);
            $('<p>').append($('<button type="button" class="button button-primary eventadmin-resend-links-done">').text(cfg.i18n_resend.close)).appendTo($result);
            $('#eventadmin-resend-links-submit').closest('p').hide();
        });
    });

    $(document).on('click', '.eventadmin-resend-login-link', function () {
        const $btn = $(this);
        const id = Number($btn.data('user-id'));
        const $icon = $btn.find('.dashicons');
        $btn.prop('disabled', true);
        resendLoginLinks([id]).then(function (totals) {
            let key = 'row_failed';
            let icon = 'dashicons-warning';
            if (totals.sent.indexOf(id) > -1) { key = 'row_sent'; icon = 'dashicons-yes'; }
            else if (totals.skipped.indexOf(id) > -1) { key = 'row_skipped'; icon = 'dashicons-minus'; }
            $icon.removeClass('dashicons-admin-links').addClass(icon);
            $btn.attr({title: cfg.i18n_resend[key], 'aria-label': cfg.i18n_resend[key]});
            if (key === 'row_sent') {
                // Visible confirmation, not just a changed icon.
                $icon.css('color', '#00a32a');
                $btn.append(document.createTextNode(' ' + cfg.i18n_resend.row_sent_short));
            }
            if (key === 'row_failed') {
                $btn.prop('disabled', false);
                $icon.css('color', '#d63638');
                alert(cfg.i18n_resend.row_failed);
            }
        });
    });

});
