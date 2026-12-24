// Front-camera helpers for face registration, the attendance selfie and the admin face check.
// The picture is taken when the user taps the button; the face code is made here and the server decides.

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

// size: [width, height] to keep every frame of a burst the same size (iPhones can switch resolution mid-burst).
export function grab(video, name = 'selfie.jpg', size = null) {
    const c = document.createElement('canvas');
    [c.width, c.height] = size ?? [video.videoWidth, video.videoHeight];
    c.getContext('2d').drawImage(video, 0, 0, c.width, c.height);
    return new Promise((resolve) => c.toBlob((b) => resolve(new File([b], name, { type: 'image/jpeg' })), 'image/jpeg', 0.88));
}

export function setFiles(input, files) {
    const dt = new DataTransfer();
    files.forEach((f) => dt.items.add(f));
    input.files = dt.files;
}

// ---------- Face code (runs on the phone; the server compares and decides) ----------
// Models (~7 MB) are cached long-term (public/.htaccess, public/sw.js). Changing a model file: put the new set in a
// NEW folder (v2), point this at it and bump MODELS in sw.js. Never overwrite files in place: browsers keep them a year.
const MODEL_URI = '/models/face/v1';
const DETECTOR = { inputSize: 416, scoreThreshold: 0.5 };
let faceApi = null;

function loadFaceApi() {
    faceApi ??= (async () => {
        const api = await import('@vladmandic/face-api');
        await Promise.all([
            api.nets.tinyFaceDetector.loadFromUri(MODEL_URI),
            api.nets.faceLandmark68Net.loadFromUri(MODEL_URI),
            api.nets.faceRecognitionNet.loadFromUri(MODEL_URI),
        ]);
        mark('models_ready');
        setTimeout(() => warmUp(api), 0); // not awaited: the real check never waits for it
        return api;
    })().catch((e) => { faceApi = null; throw e; });
    return faceApi;
}

// The first run of each network compiles its WebGL shaders (seconds on low-end phones). Running them once on a blank
// canvas moves that cost to while the employee lines up the photo. Results are thrown away; errors are ignored.
async function warmUp(api) {
    try {
        const c = document.createElement('canvas');
        c.width = 160; c.height = 160;
        await api.detectAllFaces(c, new api.TinyFaceDetectorOptions(DETECTOR)); // same input size as the real check
        await api.detectFaceLandmarks(c); // a blank canvas has no face, so the two other networks are run directly
        await api.computeFaceDescriptor(c);
    } catch (e) { /* warm-up only */ }
}

// ---------- Timing marks (numbers only: ms since the page opened) ----------
const marks = {};

export function mark(name) {
    marks[name] = Math.round(performance.now());
}

/** Fills the hidden field client_timing if the page has one (only when Admin > Settings turned timing on). */
export function fillTiming(form) {
    const input = form.querySelector('input[name="client_timing"]');
    if (!input) return;
    mark('submit');
    input.value = JSON.stringify(marks);
}

/** Starts the model download early (while GPS and the camera warm up). */
export function preloadFaceModels() {
    loadFaceApi().catch(() => {});
}

/**
 * Face code of an image File: { count, score, descriptor } where descriptor is 128 numbers, or null unless
 * exactly one face was found. Models that fail to load give count 0: the server then treats the selfie as unclear.
 */
export async function describeFace(file, { nearOnly = false } = {}) {
    try {
        const api = await loadFaceApi();
        const bitmap = await createImageBitmap(file);
        const c = document.createElement('canvas');
        c.width = bitmap.width; c.height = bitmap.height;
        c.getContext('2d').drawImage(bitmap, 0, 0);
        let faces = await api.detectAllFaces(c, new api.TinyFaceDetectorOptions(DETECTOR))
            .withFaceLandmarks().withFaceDescriptors();
        if (nearOnly) faces = nearFaces(faces, (f) => f.detection.box.width);
        if (faces.length !== 1) return { count: faces.length, score: 0, descriptor: null };
        return { count: 1, score: faces[0].detection.score, descriptor: Array.from(faces[0].descriptor) };
    } catch (e) {
        console.error('Face check could not run', e);
        return { count: 0, score: 0, descriptor: null };
    }
}

/** R27 kiosk: how many faces the detector sees in the live video right now (-1 = models not ready / error). */
export async function countFaces(source) {
    try {
        const api = await loadFaceApi();
        return nearFaces(await api.detectAllFaces(source, new api.TinyFaceDetectorOptions(DETECTOR)), (d) => d.box.width).length;
    } catch (e) {
        return -1;
    }
}

/**
 * R27 kiosk: only faces near the tablet count. People walking past in the background show up much smaller than the
 * person in front, so a face under 60% of the width of the biggest one is ignored. Two people side by side still count as 2.
 */
export function nearFaces(faces, width) {
    const biggest = Math.max(0, ...faces.map(width));
    return faces.filter((f) => width(f) >= biggest * 0.6);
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
