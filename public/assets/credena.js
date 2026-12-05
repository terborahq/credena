'use strict';

const authorityReview = document.getElementById('authority-review');
const authorityReceived = document.getElementById('authority-received');
if (authorityReview && authorityReceived) {
    const showReceiptTime = () => {
        authorityReceived.hidden = !authorityReview.checked;
    };
    authorityReview.addEventListener('change', showReceiptTime);
    showReceiptTime();
}

const reviewClock = document.querySelector('[data-review-deadline]');
if (reviewClock) {
    const started = Date.now();
    const updateReviewClock = () => {
        const now = Number(reviewClock.dataset.serverNow) + Math.floor((Date.now() - started) / 1000);
        const remaining = Number(reviewClock.dataset.reviewDeadline) - now;
        const overdue = remaining <= 0;
        const seconds = Math.abs(remaining);
        const time = [Math.floor(seconds / 3600), Math.floor(seconds / 60) % 60, seconds % 60]
            .map((part) => String(part).padStart(2, '0')).join(':');
        reviewClock.classList.toggle('bg-red-lt', overdue);
        reviewClock.classList.toggle('bg-blue-lt', !overdue);
        reviewClock.textContent = (overdue ? 'Overdue by ' : 'Due in ') + time;
    };
    updateReviewClock();
    window.setInterval(updateReviewClock, 1000);
}

const actionForm = document.getElementById('record-action');
if (actionForm) {
    const action = actionForm.elements.action_type;
    const assessment = actionForm.elements.evidence_status;
    const detailLabels = JSON.parse(actionForm.dataset.detailLabels);
    const syncActionFields = () => {
        const type = action.value;
        actionForm.querySelectorAll('[data-for-actions], [data-except-actions]').forEach((field) => {
            const allowed = field.dataset.forActions;
            const hidden = allowed ? !allowed.split(' ').includes(type) : field.dataset.exceptActions.split(' ').includes(type);
            field.hidden = hidden;
            field.disabled = hidden;
        });
        actionForm.querySelector('#actionable-time').hidden = assessment.value !== 'actionable';
        actionForm.elements.actionable_at.disabled = assessment.value !== 'actionable';
        const referral = type === 'refer_registrar';
        const review = type === 'review_evidence';
        const followUp = type === 'referral_followup';
        actionForm.elements.domain_id.required = referral;
        actionForm.elements.registrar.required = referral;
        actionForm.elements.delivery_status.required = referral;
        actionForm.elements.follow_up_at.required = referral;
        actionForm.elements.evidence.required = review || referral;
        assessment.required = review;
        actionForm.elements.decision.required = review;
        actionForm.elements.collateral.required = review;
        actionForm.elements.related_event_id.required = followUp;
        actionForm.elements.verification.required = followUp;
        actionForm.querySelector('label[for="detail"]').textContent = detailLabels[type] || 'Details';
    };
    action.addEventListener('change', syncActionFields);
    assessment.addEventListener('change', syncActionFields);
    syncActionFields();
}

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
