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
 *
 * On the login form (#portcullis_passwordless) nobody is named yet. The options
 * are asked from the server only here, by a browser that can use them: once for
 * the suggestion under the login field, where the browser offers one, and again
 * when the button is pressed.
 */
(function () {
    'use strict';

    var entry = document.getElementById('portcullis_passwordless');

    if (entry) {
        // The submit button of the login form is not parsed yet.
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', function () {
                signInAlone(entry);
            });
        } else {
            signInAlone(entry);
        }

        return;
    }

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

    function signInAlone(box) {
        var login = box.closest('form');

        if (!login || !window.PublicKeyCredential || !navigator.credentials || !window.fetch) {
            return;
        }

        var start = box.querySelector('button');
        var note = box.querySelector('[role="status"]');
        var response = box.querySelector('input[type="hidden"]');
        var suggestion = null;
        var expiry = null;
        // Requests for options run one after the other: each sets the cookie its answer needs.
        var queue = Promise.resolve();
        var asking = false;

        // Under the password form and its button.
        login.appendChild(box);
        box.hidden = false;
        start.addEventListener('click', press);
        suggest();

        function tell(key) {
            note.textContent = key === null ? '' : note.getAttribute('data-' + key) || '';
            note.hidden = note.textContent === '';
        }

        function options() {
            var next = queue.then(function () {
                return fetch(box.getAttribute('data-options'), { method: 'POST', credentials: 'same-origin', headers: { 'X-Portcullis': 'passkey' } });
            }).then(function (reply) {
                return reply.ok ? reply.json() : Promise.reject(new Error('unavailable'));
            });

            queue = next.catch(function () {});

            return next;
        }

        function get(given, more) {
            var publicKey = Object.assign({}, given, { challenge: bytes(given.challenge), allowCredentials: [] });

            return navigator.credentials.get(Object.assign({ publicKey: publicKey }, more));
        }

        function send(credential) {
            response.value = JSON.stringify(answer(credential));

            // A login or a password filled in by the browser stays behind.
            login.querySelectorAll('#user_login, #user_pass').forEach(function (typed) {
                typed.value = '';
            });
            login.submit();
        }

        function withdraw() {
            clearTimeout(expiry);

            if (suggestion) {
                suggestion.abort();
                suggestion = null;
            }
        }

        // The passkey offered among the suggestions of the login field.
        function suggest() {
            var field = login.querySelector('#user_login');

            if (!field || !window.AbortController || !PublicKeyCredential.isConditionalMediationAvailable) {
                return;
            }

            PublicKeyCredential.isConditionalMediationAvailable().then(function (available) {
                if (!available || asking) {
                    return;
                }

                return options().then(function (given) {
                    if (asking) {
                        return;
                    }

                    withdraw();
                    field.setAttribute('autocomplete', 'username webauthn');
                    suggestion = new AbortController();
                    // Past this, the server no longer holds the challenge.
                    expiry = setTimeout(withdraw, given.timeout);

                    return get(given, { mediation: 'conditional', signal: suggestion.signal }).then(send);
                });
            }).catch(function () {
                // Nothing was asked of the person: the button and the password remain.
            });
        }

        function press() {
            asking = true;
            start.disabled = true;
            withdraw();
            tell('waiting');

            function giveUp(key) {
                asking = false;
                start.disabled = false;
                tell(key);
            }

            options().then(function (given) {
                get(given).then(send, function () {
                    giveUp('cancelled');
                    suggest();
                });
            }, function () {
                giveUp('unavailable');
            });
        }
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
