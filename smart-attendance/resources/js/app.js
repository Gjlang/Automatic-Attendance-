import './bootstrap';

import Alpine from 'alpinejs';
import * as FaceCamera from './face-camera';
import './sop-upload'; // Admin > Leave > SOP videos (does nothing on other pages)
import './leave-sign'; // no-login leave Review and sign page (does nothing on other pages)
import './kiosk'; // R27 kiosk check-in page (does nothing on other pages)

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

// No inline on...= handlers (the Content-Security-Policy blocks them): these data attributes do the same jobs.
//  data-autosubmit (+ data-sync-min="to"): a filter field sends its form when changed
//  data-print / data-go-back / data-submit-form (log out link): click actions
//  data-reason-prompt="Question": asks for a reason (3+ characters) into the form's "reason" field before sending
document.addEventListener('change', (e) => {
    const el = e.target;
    if (!el.matches?.('[data-autosubmit]') || !el.form) return;
    const other = el.dataset.syncMin && el.form.elements[el.dataset.syncMin];
    if (other && other.value < el.value) other.value = el.value;
    el.form.requestSubmit();
});
document.addEventListener('click', (e) => {
    const el = e.target.closest?.('[data-print], [data-go-back], [data-submit-form]');
    if (!el) return;
    e.preventDefault();
    if ('print' in el.dataset) window.print();
    else if ('goBack' in el.dataset) window.goBack(el.href);
    else el.closest('form')?.submit();
});
document.addEventListener('submit', (e) => {
    const form = e.target;
    // Not again when the confirm dialog re-sends the form (the reason is already filled in).
    if (!form.dataset.reasonPrompt || form.dataset.confirmed === '1') return;
    const reason = window.prompt(form.dataset.reasonPrompt);
    if (!reason || reason.trim().length < 3) { e.preventDefault(); e.stopImmediatePropagation(); return; }
    form.elements.reason.value = reason;
}, true);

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

// A link to page#id of a closed <details> (Admin > Leave > Leave types) opens it.
const opened = window.location.hash && document.getElementById(window.location.hash.slice(1));
if (opened instanceof HTMLDetailsElement) opened.open = true;

Alpine.start();

// Leave roster (R23): move a row up / down inside its company group, then Save changes keeps the order.
document.addEventListener('click', (e) => {
    const btn = e.target.closest?.('[data-move]');
    const row = btn?.closest('[data-roster-row]');
    if (!row) return;
    const other = btn.dataset.move === 'up' ? row.previousElementSibling : row.nextElementSibling;
    if (!other || !other.matches('[data-roster-row]')) return; // stays inside its company
    if (btn.dataset.move === 'up') other.before(row); else other.after(row);
    const body = row.closest('tbody');
    let no = 0;
    let pos = 0;
    body.querySelectorAll('tr').forEach((tr) => {
        if (tr.matches('[data-roster-group]')) { pos = 0; return; }
        if (!tr.matches('[data-roster-row]')) return;
        tr.querySelector('[data-roster-no]').textContent = String(++no);
        const order = tr.querySelector('[data-roster-order]');
        if (order) order.value = String(++pos);
    });
    btn.focus();
});
// Send only the month boxes that changed (after the confirm / reason steps, so on the real submit only).
document.addEventListener('submit', (e) => {
    const form = e.target;
    if (!form.matches('[data-roster]') || e.defaultPrevented) return;
    form.querySelectorAll('textarea[data-orig]').forEach((t) => { t.disabled = t.value.trim() === t.dataset.orig.trim(); });
});
window.addEventListener('pageshow', () => document.querySelectorAll('form[data-roster] textarea[data-orig]').forEach((t) => { t.disabled = false; }));
