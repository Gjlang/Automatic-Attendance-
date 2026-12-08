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

Alpine.start();
