import './bootstrap';

import Alpine from 'alpinejs';
import * as FaceCamera from './face-camera';

window.Alpine = Alpine;
window.FaceCamera = FaceCamera; // used by the face registration and attendance pages

Alpine.start();
