/*
 * Portcullis: asks the browser for a passkey, then posts its answer.
 *
 * Reads the options the server wrote in #portcullis_passkey_options, turns their
 * base64url values into bytes, and posts the answer as JSON in the field
 * portcullis_passkey. A cancelled or failed prompt only says so: the button asks
 * again with the same options, whose challenge is still waiting on the server.
 *
 * A form marked data-ceremony="confirm" has no button of its own: an action sent
 * with its code field empty asks for the passkey first, then posts that action.
 *
 * A form marked data-first offers the main way on: its button takes the focus,
 * or the code field does when the browser cannot use passkeys.
 */
(function () {
    'use strict';

    var form = document.getElementById('portcullis_passkey_form') || document.querySelector('form[data-ceremony="confirm"]');

    if (!form) {
        return;
    }

    var button = document.getElementById('portcullis_passkey_start');
    var status = document.getElementById('portcullis_passkey_status');
    var field = form.querySelector('input[name="portcullis_passkey"]');
    var creating = form.getAttribute('data-ceremony') === 'create';
    var confirming = form.getAttribute('data-ceremony') === 'confirm';
    var code = form.querySelector('input[name="portcullis_code"]');
    var first = form.hasAttribute('data-first');
    var action = null;

    function say(key) {
        status.textContent = status.getAttribute('data-' + key) || '';
        status.hidden = status.textContent === '';
    }

    if (!window.PublicKeyCredential || !navigator.credentials) {
        say('unsupported');

        if (confirming && code) {
            code.required = true;
        }

        var typed = document.getElementById('portcullis_code');

        if (first && typed) {
            typed.focus();
        }

        return;
    }

    var options = JSON.parse(document.getElementById('portcullis_passkey_options').textContent);

    function bytes(text) {
        var base64 = text.replace(/-/g, '+').replace(/_/g, '/');

        while (base64.length % 4) {
            base64 += '=';
        }

        var raw = atob(base64);
        var out = new Uint8Array(raw.length);

        for (var i = 0; i < raw.length; i++) {
            out[i] = raw.charCodeAt(i);
        }

        return out.buffer;
    }

    function text(buffer) {
        var view = new Uint8Array(buffer);
        var raw = '';

        for (var i = 0; i < view.length; i++) {
            raw += String.fromCharCode(view[i]);
        }

        return btoa(raw).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    }

    function withBytes(list) {
        return (list || []).map(function (credential) {
            return Object.assign({}, credential, { id: bytes(credential.id) });
        });
    }

    // What PublicKeyCredential.toJSON() gives, for browsers that lack it.
    function answer(credential) {
        if (typeof credential.toJSON === 'function') {
            return credential.toJSON();
        }

        var response = credential.response;
        var out = {
            id: credential.id,
            rawId: text(credential.rawId),
            type: credential.type,
            authenticatorAttachment: credential.authenticatorAttachment || null,
            clientExtensionResults: credential.getClientExtensionResults ? credential.getClientExtensionResults() : {},
            response: { clientDataJSON: text(response.clientDataJSON) }
        };

        if (response.attestationObject) {
            out.response.attestationObject = text(response.attestationObject);
            out.response.transports = response.getTransports ? response.getTransports() : [];
        } else {
            out.response.authenticatorData = text(response.authenticatorData);
            out.response.signature = text(response.signature);

            if (response.userHandle) {
                out.response.userHandle = text(response.userHandle);
            }
        }

        return out;
    }

    // The box to trust this browser sits in the code form: its answer rides along.
    function keepTrust() {
        var trust = document.querySelector('#loginform input[name="portcullis_trust"]');

        if (trust && trust.checked && !form.querySelector('input[name="portcullis_trust"]')) {
            var copy = document.createElement('input');

            copy.type = 'hidden';
            copy.name = 'portcullis_trust';
            copy.value = '1';
            form.appendChild(copy);
        }
    }

    function ask() {
        var publicKey = Object.assign({}, options, { challenge: bytes(options.challenge) });

        if (creating) {
            publicKey.user = Object.assign({}, options.user, { id: bytes(options.user.id) });
            publicKey.excludeCredentials = withBytes(options.excludeCredentials);
        } else {
            publicKey.allowCredentials = withBytes(options.allowCredentials);
        }

        if (button) {
            button.disabled = true;
        }

        say('waiting');

        var asked = creating ? navigator.credentials.create({ publicKey: publicKey }) : navigator.credentials.get({ publicKey: publicKey });

        asked.then(function (credential) {
            field.value = JSON.stringify(answer(credential));
            keepTrust();

            // submit() sends no button: the action rides in a field of its own.
            if (action !== null) {
                var chosen = document.createElement('input');

                chosen.type = 'hidden';
                chosen.name = 'portcullis_do';
                chosen.value = action;
                form.appendChild(chosen);
            }

            form.submit();
        }, function (error) {
            if (button) {
                button.disabled = false;
            }

            say(creating && error && error.name === 'InvalidStateError' ? 'known' : 'cancelled');
        });
    }

    if (confirming) {
        form.addEventListener('submit', function (event) {
            var submitter = event.submitter;

            // A typed code, or an action that needs no confirmation, goes as it is.
            if (!submitter || submitter.hasAttribute('formnovalidate') || (code && code.value.trim() !== '')) {
                return;
            }

            event.preventDefault();
            action = submitter.value;
            ask();
        });

        return;
    }

    button.hidden = false;
    button.addEventListener('click', ask);

    if (first) {
        button.focus();
    }
})();
