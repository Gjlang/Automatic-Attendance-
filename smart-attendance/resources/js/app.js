import './bootstrap';

import Alpine from 'alpinejs';
import * as FaceCamera from './face-camera';

window.Alpine = Alpine;
window.FaceCamera = FaceCamera; // used by the face registration and attendance pages

// Back button (layouts/app): stop any camera, then go to the previous page if it was on this site, else to the fallback.
window.goBack = (fallback) => {
    document.querySelectorAll('video').forEach((v) => {
        v.srcObject?.getTracks?.().forEach((t) => t.stop());
        v.srcObject = null;
    });
    let sameSite = false;
    try {
        sameSite = document.referrer !== '' && new URL(document.referrer).origin === window.location.origin;
    } catch (e) { /* bad referrer: use the fallback */ }
    if (sameSite && window.history.length > 1) {
        window.history.back();
    } else {
        window.location.href = fallback;
    }
};

// Confirm before a risky submit: data-confirm="Question?" on the form or on the button pressed.
// Uses the layout's <dialog id="confirm-dialog"> (falls back to the browser's confirm on pages without it).
const askConfirm = (message) => {
    const dialog = document.getElementById('confirm-dialog');
    if (!dialog?.showModal) return Promise.resolve(window.confirm(message));
    dialog.querySelector('[data-confirm-text]').textContent = message;
    return new Promise((resolve) => {
        dialog.addEventListener('close', () => resolve(dialog.returnValue === 'ok'), { once: true });
        dialog.returnValue = '';
        dialog.showModal();
    });
};
document.addEventListener('submit', (e) => {
    const form = e.target;
    const message = e.submitter?.dataset.confirm ?? form.dataset.confirm;
    if (!message || form.dataset.confirmed === '1') return;
    e.preventDefault();
    e.stopImmediatePropagation();
    const submitter = e.submitter;
    askConfirm(message).then((ok) => {
        if (!ok) return;
        form.dataset.confirmed = '1';
        form.requestSubmit(submitter && submitter.form === form ? submitter : undefined);
        delete form.dataset.confirmed;
    });
}, true);

// Stop double submits: once a POST form really goes, its buttons wait. Back to normal after 10 s (file downloads stay
// on the page) or when the page comes back from the browser's back/forward cache. Opt out with data-no-busy.
document.addEventListener('submit', (e) => {
    const form = e.target;
    if (e.defaultPrevented || form.method.toLowerCase() !== 'post' || 'noBusy' in form.dataset) return;
    // After this event, so the pressed button's name/value is still sent.
    setTimeout(() => {
        const buttons = [...form.querySelectorAll('button:not([type=button]), input[type=submit]')].filter((b) => !b.disabled);
        buttons.forEach((b) => { b.disabled = true; b.setAttribute('aria-busy', 'true'); });
        form.setAttribute('aria-busy', 'true');
        const reset = () => { buttons.forEach((b) => { b.disabled = false; b.removeAttribute('aria-busy'); }); form.removeAttribute('aria-busy'); };
        // Uploads on mobile data can take longer than 10 s: those forms stay busy until the next page loads.
        if (form.enctype !== 'multipart/form-data') setTimeout(reset, 10000);
        window.addEventListener('pageshow', reset, { once: true });
    }, 0);
});

Alpine.start();
