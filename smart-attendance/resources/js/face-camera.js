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

/** Average brightness 0-255 of the current frame (small sample, fast). */
export function brightness(video) {
    const c = document.createElement('canvas');
    c.width = 32; c.height = 24;
    const ctx = c.getContext('2d', { willReadFrequently: true });
    ctx.drawImage(video, 0, 0, c.width, c.height);
    const d = ctx.getImageData(0, 0, c.width, c.height).data;
    let sum = 0;
    for (let i = 0; i < d.length; i += 4) sum += 0.299 * d[i] + 0.587 * d[i + 1] + 0.114 * d[i + 2];
    return sum / (d.length / 4);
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

/** Waits (max timeoutMs) until checkFrame() is ok for 2 checks in a row, reporting hints on the way. */
export async function waitUntilReady(video, onHint, timeoutMs = 8000) {
    const end = Date.now() + timeoutMs;
    let good = 0;
    await new Promise((r) => setTimeout(r, 700)); // let exposure settle
    while (Date.now() < end) {
        const { ok, hint } = await checkFrame(video);
        onHint(hint);
        good = ok ? good + 1 : 0;
        if (good >= 2) return true;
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
};
