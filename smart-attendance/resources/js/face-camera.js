// Front-camera helpers for face registration and the attendance selfie.
// Face detection in the browser only decides WHEN to take the picture (auto-capture, no shutter button).
// Uses the built-in FaceDetector where the browser has it (Chrome on Android); elsewhere it waits for a steady,
// bright enough picture. The server always does the real check (one face, quality, match).

export async function startCamera(video) {
    if (!navigator.mediaDevices?.getUserMedia) {
        throw Object.assign(new Error('not_supported'), { code: 'not_supported' });
    }
    try {
        const stream = await navigator.mediaDevices.getUserMedia({
            video: { facingMode: 'user', width: { ideal: 640 }, height: { ideal: 480 } },
            audio: false,
        });
        video.srcObject = stream;
        video.setAttribute('playsinline', '');
        video.muted = true;
        await video.play();
        return stream;
    } catch (e) {
        const denied = e && (e.name === 'NotAllowedError' || e.name === 'SecurityError');
        throw Object.assign(new Error(denied ? 'denied' : 'unavailable'), { code: denied ? 'denied' : 'unavailable' });
    }
}

export function stopCamera(stream) {
    stream?.getTracks().forEach((t) => t.stop());
}

/** 32x24 grayscale sample of the current frame (small, fast). */
function sample(video) {
    const c = document.createElement('canvas');
    c.width = 32; c.height = 24;
    const ctx = c.getContext('2d', { willReadFrequently: true });
    ctx.drawImage(video, 0, 0, c.width, c.height);
    const d = ctx.getImageData(0, 0, c.width, c.height).data;
    const gray = [];
    for (let i = 0; i < d.length; i += 4) gray.push(0.299 * d[i] + 0.587 * d[i + 1] + 0.114 * d[i + 2]);
    return gray;
}

/** Average brightness 0-255 of the current frame. */
export function brightness(video) {
    const g = sample(video);
    return g.reduce((a, b) => a + b, 0) / g.length;
}

/**
 * Resolves with a hint object when the picture looks ready: { ok, hint }.
 * hint: 'dark' | 'no_face' | 'several' | 'closer' | 'back' | null
 */
export async function checkFrame(video) {
    if (brightness(video) < 50) return { ok: false, hint: 'dark' };
    if (!('FaceDetector' in window)) return { ok: true, hint: null };
    try {
        const faces = await new window.FaceDetector({ fastMode: true, maxDetectedFaces: 3 }).detect(video);
        if (faces.length === 0) return { ok: false, hint: 'no_face' };
        if (faces.length > 1) return { ok: false, hint: 'several' };
        const ratio = faces[0].boundingBox.width / video.videoWidth;
        if (ratio < 0.2) return { ok: false, hint: 'closer' };
        if (ratio > 0.75) return { ok: false, hint: 'back' };
        return { ok: true, hint: null };
    } catch {
        return { ok: true, hint: null };
    }
}

/**
 * Waits (max timeoutMs) until checkFrame() is ok and the picture is steady for 3 checks in a row, reporting hints.
 * Steady = the frame barely changed since the last check, so the phone / face is not moving (no motion blur).
 */
export async function waitUntilReady(video, onHint, timeoutMs = 8000) {
    const end = Date.now() + timeoutMs;
    let good = 0;
    let last = null;
    await new Promise((r) => setTimeout(r, 700)); // let exposure settle
    while (Date.now() < end) {
        let { ok, hint } = await checkFrame(video);
        const now = sample(video);
        // shortcut: 8 grey levels average change is a guess for "held still"; raise it if phones never get past "Hold still".
        if (ok && last && now.reduce((s, v, i) => s + Math.abs(v - last[i]), 0) / now.length > 8) {
            ok = false; hint = 'still';
        }
        last = now;
        onHint(hint);
        good = ok ? good + 1 : 0;
        if (good >= 3) return true;
        await new Promise((r) => setTimeout(r, 300));
    }
    return false;
}

export function grab(video, name = 'selfie.jpg') {
    const c = document.createElement('canvas');
    c.width = video.videoWidth; c.height = video.videoHeight;
    c.getContext('2d').drawImage(video, 0, 0);
    return new Promise((resolve) => c.toBlob((b) => resolve(new File([b], name, { type: 'image/jpeg' })), 'image/jpeg', 0.88));
}

export function setFiles(input, files) {
    const dt = new DataTransfer();
    files.forEach((f) => dt.items.add(f));
    input.files = dt.files;
}

export const HINTS = {
    dark: 'Too dark. Move to brighter light.',
    no_face: 'Look at the camera.',
    several: 'Only you should be in the picture.',
    closer: 'Move a little closer.',
    back: 'Move the phone a little further away.',
    still: 'Hold the phone still...',
};

// ---------- Face code (runs on the phone; the server compares and decides) ----------
// Models (~7 MB) are served from /models/face and cached by the browser after the first download.
let faceApi = null;

function loadFaceApi() {
    faceApi ??= (async () => {
        const api = await import('@vladmandic/face-api');
        await Promise.all([
            api.nets.tinyFaceDetector.loadFromUri('/models/face'),
            api.nets.faceLandmark68Net.loadFromUri('/models/face'),
            api.nets.faceRecognitionNet.loadFromUri('/models/face'),
        ]);
        return api;
    })().catch((e) => { faceApi = null; throw e; });
    return faceApi;
}

/** Starts the model download early (while GPS and the camera warm up). */
export function preloadFaceModels() {
    loadFaceApi().catch(() => {});
}

/**
 * Face code of an image File: { count, score, descriptor } where descriptor is 128 numbers, or null unless
 * exactly one face was found. Models that fail to load give count 0: the server then treats the selfie as unclear.
 */
export async function describeFace(file) {
    try {
        const api = await loadFaceApi();
        const bitmap = await createImageBitmap(file);
        const c = document.createElement('canvas');
        c.width = bitmap.width; c.height = bitmap.height;
        c.getContext('2d').drawImage(bitmap, 0, 0);
        const faces = await api.detectAllFaces(c, new api.TinyFaceDetectorOptions({ inputSize: 416, scoreThreshold: 0.5 }))
            .withFaceLandmarks().withFaceDescriptors();
        if (faces.length !== 1) return { count: faces.length, score: 0, descriptor: null };
        return { count: 1, score: faces[0].detection.score, descriptor: Array.from(faces[0].descriptor) };
    } catch (e) {
        console.error('Face check could not run', e);
        return { count: 0, score: 0, descriptor: null };
    }
}

/** Puts a describeFace() result into the hidden form fields face_descriptor / face_count / face_score. */
export function setFaceFields(form, result) {
    for (const [name, value] of Object.entries({
        face_descriptor: result.descriptor ? JSON.stringify(result.descriptor.map((v) => Math.round(v * 1e6) / 1e6)) : '',
        face_count: String(result.count),
        face_score: String(Math.round(result.score * 1000) / 1000),
    })) {
        let input = form.querySelector(`input[name="${name}"]`);
        if (!input) {
            input = Object.assign(document.createElement('input'), { type: 'hidden', name });
            form.appendChild(input);
        }
        input.value = value;
    }
}
