/**
 * EventAdmin Volunteer Management - Passkey buttons on the volunteer page
 * (login form, banner above the shifts, profile). Server side: includes/passkeys.php.
 * All blocks are rendered hidden and only shown here if the browser supports passkeys.
 */
(function () {
    var config = window.EVENTADMIN_PASSKEYS;
    if (!config || !window.isSecureContext || !window.PublicKeyCredential || !navigator.credentials) {
        return;
    }

    // Remembers which passkey was last used on this device: the page then opens on the login with
    // the passkey button first, and the profile knows that this device is already set up.
    var STORAGE_KEY = 'eventadmin_passkey';

    function remember(value) {
        try {
            if (value) {
                localStorage.setItem(STORAGE_KEY, value);
            } else {
                localStorage.removeItem(STORAGE_KEY);
            }
        } catch (e) { /* storage blocked: only the shortcut is lost */ }
    }

    function remembered() {
        try {
            return localStorage.getItem(STORAGE_KEY) || '';
        } catch (e) {
            return '';
        }
    }

    function toBuffer(value) {
        var binary = atob(value.replace(/-/g, '+').replace(/_/g, '/'));
        return Uint8Array.from(binary, function (c) { return c.charCodeAt(0); }).buffer;
    }

    function fromBuffer(buffer) {
        var binary = '';
        new Uint8Array(buffer || new ArrayBuffer(0)).forEach(function (b) { binary += String.fromCharCode(b); });
        return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    }

    // Resolves with the response data; rejects with an Error whose .shown text comes from the server.
    function post(action, fields) {
        var body = new URLSearchParams(fields || {});
        body.set('action', 'eventadmin_passkey_' + action);
        body.set('nonce', config.nonce);
        return fetch(config.ajax_url, { method: 'POST', credentials: 'same-origin', body: body })
            .then(function (response) { return response.json(); })
            .then(function (json) {
                if (!json || !json.success) {
                    var error = new Error('request refused');
                    error.shown = json && json.data && json.data.message;
                    throw error;
                }
                return json.data;
            });
    }

    function show(block, text, type) {
        var message = block.querySelector('.eventadmin-passkey-message');
        message.textContent = text;
        message.classList.toggle('eventadmin-error', type === 'error');
        message.classList.toggle('eventadmin-success', type === 'success');
        message.classList.toggle('eventadmin-info', type === 'info');
        message.hidden = !text;
    }

    // Closed the device's dialog, let it time out, or it had no passkey to offer. Browsers
    // deliberately don't say which.
    function cancelled(error) {
        return error.name === 'NotAllowedError' || error.name === 'AbortError';
    }

    function login(block) {
        return post('login_options').then(function (options) {
            options.challenge = toBuffer(options.challenge);
            return navigator.credentials.get({ publicKey: options });
        }).then(function (credential) {
            return post('login', {
                id: fromBuffer(credential.rawId),
                clientData: fromBuffer(credential.response.clientDataJSON),
                authenticator: fromBuffer(credential.response.authenticatorData),
                signature: fromBuffer(credential.response.signature),
                userHandle: fromBuffer(credential.response.userHandle)
            });
        }).then(function (data) {
            remember(data.passkey);
            window.location.assign(block.getAttribute('data-redirect'));
        }).catch(function (error) {
            if (cancelled(error)) {
                show(block, config.i18n.login_cancelled, 'info');
            } else {
                show(block, error.shown || config.i18n.login_failed, 'error');
            }
        });
    }

    function create(block) {
        return post('register_options').then(function (options) {
            options.challenge = toBuffer(options.challenge);
            options.user.id = toBuffer(options.user.id);
            options.excludeCredentials.forEach(function (c) { c.id = toBuffer(c.id); });
            return navigator.credentials.create({ publicKey: options });
        }).then(function (credential) {
            return post('register', {
                clientData: fromBuffer(credential.response.clientDataJSON),
                attestation: fromBuffer(credential.response.attestationObject)
            });
        }).then(function (data) {
            remember(data.passkey);
            updateLists(data.list);
            document.querySelectorAll('[data-eventadmin-passkey="prompt"] .eventadmin-form').forEach(function (el) { el.remove(); });
            show(block, config.i18n.created, 'success');
        }).catch(function (error) {
            if (error.name === 'InvalidStateError') {
                show(block, config.i18n.exists, 'info');
            } else if (cancelled(error)) {
                show(block, config.i18n.create_cancelled, 'info');
            } else {
                show(block, error.shown || config.i18n.create_failed, 'error');
            }
        });
    }

    function updateLists(html) {
        document.querySelectorAll('.eventadmin-passkey-list').forEach(function (list) { list.innerHTML = html; });
        markThisDevice();
    }

    // "Mac (this device)", and no "Set up on this device" where that is already done.
    function markThisDevice() {
        document.querySelectorAll('[data-eventadmin-passkey="profile"]').forEach(function (block) {
            var own = Array.prototype.find.call(block.querySelectorAll('[data-passkey]'), function (button) {
                return button.getAttribute('data-passkey') === remembered();
            });
            if (own) {
                own.closest('li').querySelector('strong').textContent += ' (' + config.i18n.this_device + ')';
            }
            block.querySelector('[data-eventadmin-passkey-action="create"]').hidden = !!own;
        });
    }

    var actions = {
        login: login,
        create: create,
        remove: function (block, button) {
            return post('remove', { passkey: button.getAttribute('data-passkey') }).then(function (data) {
                if (button.getAttribute('data-passkey') === remembered()) {
                    remember('');
                }
                updateLists(data.list);
                show(block, config.i18n.removed, 'success');
            }).catch(function (error) {
                show(block, error.shown || config.i18n.create_failed, 'error');
            });
        },
        dismiss: function (block) {
            block.remove();
            return post('dismiss').catch(function () { /* the banner simply comes back next time */ });
        }
    };

    document.addEventListener('click', function (e) {
        var button = e.target.closest ? e.target.closest('[data-eventadmin-passkey-action]') : null;
        var block = button && button.closest('[data-eventadmin-passkey]');
        if (!block || button.disabled) {
            return;
        }
        button.disabled = true;
        show(block, '');
        actions[button.getAttribute('data-eventadmin-passkey-action')](block, button).then(function () {
            button.disabled = false;
        });
    });

    document.querySelectorAll('[data-eventadmin-passkey="login"], [data-eventadmin-passkey="profile"]').forEach(function (block) {
        block.hidden = false;
    });

    markThisDevice();

    // Used a passkey on this device before: open the login instead of the sign-up form, with
    // the passkey as the first and main button.
    var loginBlock = document.querySelector('[data-eventadmin-passkey="login"]');
    if (loginBlock && remembered()) {
        var loginTab = document.querySelector('[data-eventadmin-view-tab="login"]');
        if (loginTab) {
            loginTab.click();
        }
        loginBlock.classList.add('is-main');
        loginBlock.querySelector('button').classList.remove('eventadmin-link-button');
        var form = loginBlock.parentNode.querySelector('form');
        form.querySelector('button[type="submit"]').classList.add('eventadmin-button-secondary');
        loginBlock.parentNode.insertBefore(loginBlock, form);
    }

    // The banner only where the device itself can do it (not e.g. a PC that needs a USB key).
    var prompt = document.querySelector('[data-eventadmin-passkey="prompt"]');
    if (prompt && PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable) {
        PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable().then(function (available) {
            if (!available) {
                return;
            }
            // One question at a time: this one replaces "log in with a password next time?".
            document.querySelectorAll('.eventadmin-password-prompt:not([data-eventadmin-passkey])').forEach(function (el) {
                el.hidden = true;
            });
            prompt.hidden = false;
        }).catch(function () { /* stays hidden */ });
    }
})();
