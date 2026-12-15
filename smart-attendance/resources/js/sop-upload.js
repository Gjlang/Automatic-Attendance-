// Admin > Leave > SOP videos: sends a video in small pieces (data-chunk bytes) so PHP's upload limits never matter.
// If the connection drops, choosing the same file again resumes: the upload id is kept in localStorage per file and
// the server says how many bytes it already has. Same-origin fetch only (CSP connect-src 'self').
const box = () => document.getElementById('sop-upload');
const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';

async function call(url, options = {}) {
    const res = await fetch(url, {
        credentials: 'same-origin',
        ...options,
        headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf(), 'X-Requested-With': 'XMLHttpRequest', ...(options.headers ?? {}) },
    });
    const body = await res.json().catch(() => ({}));
    return { ok: res.ok, status: res.status, body };
}

async function upload(file, replace) {
    const el = box();
    const bar = el.querySelector('progress');
    const msg = el.querySelector('[data-sop-msg]');
    const size = Number(el.dataset.chunk);
    const key = `sop-upload:${file.name}:${file.size}:${file.lastModified}:${replace || ''}`;
    const say = (text) => { msg.textContent = text; };
    el.classList.remove('hidden');
    el.scrollIntoView({ block: 'nearest' });

    let token = localStorage.getItem(key);
    let offset = 0;
    if (token) {
        const s = await call(`${el.dataset.base}/${token}`);
        if (s.ok) offset = s.body.offset; else token = null;
    }
    if (!token) {
        const title = document.getElementById('sop-title')?.value ?? '';
        const r = await call(el.dataset.init, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ name: file.name, size: file.size, title, replace: replace || null }),
        });
        if (!r.ok) { say(r.body.message ?? 'Could not start the upload.'); return; }
        token = r.body.token;
        localStorage.setItem(key, token);
    }

    let tries = 0;
    while (offset < file.size) {
        bar.value = Math.floor((offset / file.size) * 100);
        say(`Uploading ${file.name}: ${Math.floor(offset / 1048576)} of ${Math.ceil(file.size / 1048576)} MB`);
        const piece = file.slice(offset, offset + size);
        let r;
        try {
            r = await call(`${el.dataset.base}/${token}/chunk`, {
                method: 'POST', headers: { 'Content-Type': 'application/octet-stream', 'X-Offset': String(offset) }, body: piece,
            });
        } catch (e) {
            r = { ok: false, status: 0, body: {} };
        }
        if (r.ok || r.status === 409) { offset = r.body.offset; tries = 0; continue; }
        if (++tries > 5) { say('The connection keeps failing. Choose the same file again later to carry on from here.'); return; }
        await new Promise((done) => { setTimeout(done, 2000 * tries); });
    }

    bar.value = 100;
    say('Checking the video...');
    const f = await call(`${el.dataset.base}/${token}/finish`, { method: 'POST' });
    localStorage.removeItem(key);
    say(f.body.message ?? (f.ok ? 'Saved.' : 'The video could not be saved.'));
    if (f.ok && f.body.reload) setTimeout(() => window.location.reload(), 1500);
}

document.addEventListener('change', (e) => {
    const input = e.target;
    if (!input.matches?.('[data-sop-file]') || !input.files?.length || !box()) return;
    upload(input.files[0], input.dataset.replace).finally(() => { input.value = ''; });
});
