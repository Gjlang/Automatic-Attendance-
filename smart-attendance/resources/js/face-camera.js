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
