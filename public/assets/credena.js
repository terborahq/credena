'use strict';

document.querySelectorAll('[data-copy]').forEach((button) => {
    button.addEventListener('click', async () => {
        const input = document.getElementById(button.dataset.copy);
        input.select();
        try {
            await navigator.clipboard.writeText(input.value);
            button.querySelector('span').textContent = 'Copied';
        } catch {
            button.querySelector('span').textContent = 'Selected';
        }
    });
});

function decodePasskeyData(value) {
    const prefix = '=?BINARY?B?';
    if (typeof value === 'string' && value.startsWith(prefix) && value.endsWith('?=')) {
        return Uint8Array.from(atob(value.slice(prefix.length, -2)), (character) => character.charCodeAt(0));
    }
    if (value && typeof value === 'object') {
        for (const key of Object.keys(value)) {
            value[key] = decodePasskeyData(value[key]);
        }
    }
    return value;
}

function encodePasskeyData(value) {
    return value ? btoa(String.fromCharCode(...new Uint8Array(value))) : null;
}

async function passkeyRequest(url, data) {
    const options = data === undefined ? {} : {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify(data),
    };
    const response = await fetch(url, {...options, cache: 'no-store', credentials: 'same-origin'});
    const result = await response.json();
    if (!response.ok || result.success === false) {
        throw new Error(result.msg || 'Passkey request failed.');
    }
    return result;
}

function connectPasskeyButton(selector, action) {
    const button = document.querySelector(selector);
    if (!button) {
        return;
    }
    const status = document.querySelector('[data-passkey-status]');
    button.addEventListener('click', async () => {
        button.disabled = true;
        status.textContent = '';
        try {
            if (!window.PublicKeyCredential) {
                throw new Error('Passkeys require a supported browser and a secure connection.');
            }
            await action();
        } catch (error) {
            status.textContent = error.name === 'NotAllowedError' ? 'The passkey request was cancelled or timed out.' : error.message;
        } finally {
            button.disabled = false;
        }
    });
}

connectPasskeyButton('[data-passkey-login]', async () => {
    const email = document.getElementById('email').value.trim();
    if (!email) {
        throw new Error('Enter your email address first.');
    }
    const options = await passkeyRequest('/webauthn/login/challenge', {email});
    const credential = await navigator.credentials.get(decodePasskeyData(options));
    const result = await passkeyRequest('/webauthn/login/verify', {
        id: encodePasskeyData(credential.rawId),
        clientDataJSON: encodePasskeyData(credential.response.clientDataJSON),
        authenticatorData: encodePasskeyData(credential.response.authenticatorData),
        signature: encodePasskeyData(credential.response.signature),
        userHandle: encodePasskeyData(credential.response.userHandle),
    });
    window.location.assign(result.redirect);
});

connectPasskeyButton('[data-passkey-register]', async () => {
    const passwordInput = document.getElementById('passkey-password');
    if (!passwordInput.value) {
        throw new Error('Enter your current password.');
    }
    const options = await passkeyRequest('/webauthn/register/challenge');
    const credential = await navigator.credentials.create(decodePasskeyData(options));
    await passkeyRequest('/webauthn/register/verify', {
        password: passwordInput.value,
        clientDataJSON: encodePasskeyData(credential.response.clientDataJSON),
        attestationObject: encodePasskeyData(credential.response.attestationObject),
    });
    passwordInput.value = '';
    window.location.assign('/login');
});
