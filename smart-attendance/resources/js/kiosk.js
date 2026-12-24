// R27 kiosk check-in page (resources/views/kiosk/show.blade.php). Camera always on; when exactly one face is
// steady, its face code goes to the server, which says who it is (or not). The person taps "Yes", a fresh burst is
// sent, the server saves the scan for that employee and the result shows for 4 seconds; then everything is cleared.
// The server decides everything; this file only shows its answers. No queue: offline or slow = refused.
import { startCamera, grab, describeFace, preloadFaceModels, countFaces } from './face-camera';

const root = document.querySelector('[data-kiosk]');
if (root) kiosk(root);

function kiosk(root) {
    const $ = (s) => root.querySelector(s);
    const video = $('[data-k-video]');
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
    const READY_HINT = 'Look at the camera to check in or out';
    const NOT_LOADING_MS = 20000; // face check still not ready after this = say so, instead of "Starting..." forever
    const startedAt = Date.now();
    const SHOW_MS = 4000;
    const IDLE_RELOAD_MS = 30 * 60 * 1000; // fresh session and form token before the server's session ends
    let state = 'starting';
    let stable = 0;
    let claim = null;
    let timer = null;
    let lastActivity = Date.now();

    const show = (name) => root.querySelectorAll('[data-k-screen]')
        .forEach((el) => el.classList.toggle('hidden', el.dataset.kScreen !== name));
    // kind: '' = normal, 'ok' = green, 'warn' = amber, 'error' = red (colours in app.css).
    const hint = (text, kind = '') => { const el = $('[data-k-hint]'); el.textContent = text; el.dataset.kind = kind; };
    const later = (fn, ms) => { clearTimeout(timer); timer = setTimeout(fn, ms); };

    const tick = () => { $('[data-k-clock]').textContent = new Date().toLocaleTimeString('en-MY', { hour: '2-digit', minute: '2-digit' }); };
    tick();
    setInterval(tick, 10000);

    function reset() {
        clearTimeout(timer);
        claim = null;
        stable = 0;
        $('[data-k-label]').textContent = '';
        $('[data-k-warnings]').replaceChildren();
        $('[data-k-note]').textContent = '';
        $('[data-k-result]').textContent = '';
        hint(READY_HINT);
        show('ready');
        state = 'ready';
    }

    function result(kind, message, ms = SHOW_MS) {
        state = 'result';
        const el = $('[data-k-result]');
        el.dataset.kind = kind;
        el.textContent = message;
        show('result');
        later(reset, ms);
    }

    const offline = () => result('error', 'No connection, or the network is too slow. Please try again, or use your phone.');

    async function post(url, body, timeout) {
        if (!navigator.onLine) throw Object.assign(new Error('offline'), { code: 'offline' });
        const ctl = new AbortController();
        const t = setTimeout(() => ctl.abort(), timeout);
        try {
            const r = await fetch(url, {
                method: 'POST', body, signal: ctl.signal, credentials: 'same-origin',
                headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (r.status === 419) { window.location.reload(); throw Object.assign(new Error('reload'), { code: 'reload' }); }
            if (r.status === 403) { window.location.reload(); throw Object.assign(new Error('not set up'), { code: 'reload' }); }
            const data = await r.json().catch(() => null);
            if (!data) throw Object.assign(new Error('bad answer'), { code: 'offline' });
            return data;
        } catch (e) {
            throw e.code ? e : Object.assign(e, { code: 'offline' }); // AbortError (too slow) or network failure
        } finally {
            clearTimeout(t);
        }
    }

    function faceFields(fd, face) {
        fd.append('face_descriptor', face.descriptor ? JSON.stringify(face.descriptor.map((v) => Math.round(v * 1e6) / 1e6)) : '');
        fd.append('face_count', String(face.count));
        fd.append('face_score', String(Math.round(face.score * 1000) / 1000));
    }

    async function identify() {
        state = 'busy';
        lastActivity = Date.now();
        $('[data-k-busy]').textContent = 'Checking...';
        show('busy');
        const face = await describeFace(await grab(video, 'face.jpg', [video.videoWidth, video.videoHeight]), { nearOnly: true });
        if (face.count !== 1) {
            result('error', face.count > 1 ? 'One person at a time, please.' : 'Look straight at the camera, please.', 2500);
            return;
        }
        const fd = new FormData();
        faceFields(fd, face);
        let data;
        try {
            data = await post(root.dataset.identifyUrl, fd, 12000);
        } catch (e) {
            if (e.code !== 'reload') offline();
            return;
        }
        if (data.result !== 'match') {
            result('error', data.message || "We couldn't recognise you. Use your phone or ask HR.");
            return;
        }
        ask(data);
    }

    function ask(data) {
        claim = data;
        state = 'confirm';
        $('[data-k-label]').textContent = data.label;
        $('[data-k-warnings]').replaceChildren(...(data.warnings || []).map((w) => Object.assign(document.createElement('li'), { textContent: w })));
        $('[data-k-note]').textContent = data.message || '';
        const yes = $('[data-k-yes]');
        const canSave = data.next === 'checkin' || data.next === 'checkout';
        yes.classList.toggle('hidden', !canSave);
        yes.textContent = data.next === 'checkout' ? 'Yes, check out' : 'Yes, check in';
        $('[data-k-no]').textContent = canSave ? 'No, not me' : 'Close';
        show('confirm');
        later(reset, canSave ? 30000 : 8000); // the server's claim lasts 60 s
    }

    async function confirm() {
        if (state !== 'confirm' || !claim) return;
        state = 'busy';
        clearTimeout(timer);
        lastActivity = Date.now();
        $('[data-k-busy]').textContent = { blink: 'Blink now', turn_head: 'Turn your head slightly to one side' }[claim.challenge] || 'Hold still...';
        show('busy');
        // A fresh picture after the tap (the server checks it is the same person), plus the liveness burst.
        const size = [video.videoWidth, video.videoHeight];
        const frames = [await grab(video, 'selfie.jpg', size)];
        if (claim.burst) {
            for (let i = 1; i < 4; i++) {
                await new Promise((r) => setTimeout(r, 450));
                frames.push(await grab(video, 'frame' + i + '.jpg', size));
            }
        }
        $('[data-k-busy]').textContent = 'Saving...';
        const face = await describeFace(frames[0], { nearOnly: true });
        const fd = new FormData();
        fd.append('nonce', claim.nonce);
        fd.append('device_time', new Date().toISOString());
        fd.append('selfie', frames[0]);
        frames.slice(1).forEach((f) => fd.append('frames[]', f));
        faceFields(fd, face);
        let data;
        try {
            data = await post(root.dataset.confirmUrl, fd, 25000);
        } catch (e) {
            if (e.code !== 'reload') offline();
            return;
        }
        result(data.kind || (data.ok ? 'success' : 'error'), data.message || 'Please scan again.');
    }

    $('[data-k-yes]').addEventListener('click', confirm);
    $('[data-k-no]').addEventListener('click', reset);

    async function loop() {
        if (state === 'ready' && video.readyState >= 2) {
            const n = await countFaces(video);
            if (state === 'ready') {
                if (n > 1) {
                    stable = 0;
                    hint(n + ' faces seen. One person at a time, please', 'warn');
                } else if (n === 1) {
                    hint('Face found. Hold still...', 'ok');
                    if (++stable >= 2) await identify();
                } else if (n < 0) {
                    stable = 0;
                    hint(Date.now() - startedAt > NOT_LOADING_MS
                        ? 'Face check is not loading. Check the internet, then reload, or call HR'
                        : 'Starting the face check...', Date.now() - startedAt > NOT_LOADING_MS ? 'error' : '');
                } else {
                    stable = 0;
                    hint('No face seen. Come closer and look at the camera', 'warn');
                }
            }
        }
        if (state === 'ready' && Date.now() - lastActivity > IDLE_RELOAD_MS) {
            window.location.reload();
            return;
        }
        setTimeout(loop, 350);
    }

    (async () => {
        preloadFaceModels();
        try {
            await startCamera(video);
        } catch (e) {
            state = 'camera';
            show('camera');
            root.addEventListener('click', () => window.location.reload());
            return;
        }
        reset();
        loop();
    })();
}
