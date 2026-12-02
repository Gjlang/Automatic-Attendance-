"""
Reference face service for the attendance system (Laravel "http" face driver).

- POST /embed    multipart: image            -> face_count, quality, embedding, model_version
- POST /compare  multipart: image, embedding -> face_count, quality, score, model_version
- POST /liveness multipart: frames[] (3-5), challenge (none|blink|turn_head) -> score, reason, signals, model_version
- GET  /health                               -> status, model_version

Rules:
- Every request needs the X-Shared-Secret header (FACE_SERVICE_SECRET). The service refuses to start without it.
- Images are decoded in memory and never written to disk or logged. No access log.
- Run it on the internal network only (see README). It has no user accounts and must not be public.
- The match decision is made by Laravel (setting face_match_threshold); this service only returns a score.
"""

import hmac
import json
import os

import cv2
import numpy as np
from fastapi import Depends, FastAPI, File, Form, Header, HTTPException, UploadFile
from insightface.app import FaceAnalysis

SECRET = os.environ.get("FACE_SERVICE_SECRET", "")
if len(SECRET) < 32:
    raise RuntimeError("Set FACE_SERVICE_SECRET to a random value of at least 32 characters.")

MODEL_NAME = os.environ.get("FACE_MODEL", "buffalo_l")
MODEL_VERSION = f"insightface-{MODEL_NAME}"
MAX_BYTES = int(os.environ.get("FACE_MAX_UPLOAD_BYTES", str(5 * 1024 * 1024)))

analyzer = FaceAnalysis(name=MODEL_NAME, providers=["CPUExecutionProvider"])
analyzer.prepare(ctx_id=-1, det_size=(640, 640))

app = FastAPI(title="Face service", docs_url=None, redoc_url=None, openapi_url=None)


def require_secret(x_shared_secret: str = Header(default="")) -> None:
    if not hmac.compare_digest(x_shared_secret.encode(), SECRET.encode()):
        raise HTTPException(status_code=401, detail="unauthorized")


async def read_image(image: UploadFile) -> np.ndarray:
    data = await image.read(MAX_BYTES + 1)
    if len(data) > MAX_BYTES:
        raise HTTPException(status_code=413, detail="image too large")
    img = cv2.imdecode(np.frombuffer(data, dtype=np.uint8), cv2.IMREAD_COLOR)
    del data
    if img is None:
        raise HTTPException(status_code=422, detail="not an image")
    return img


def quality_of(img: np.ndarray, face) -> float:
    """Heuristic 0..1 from detector confidence, sharpness of the face crop and face size.
    Tune face_min_quality in Laravel with the test tool; this is not a calibrated metric."""
    x1, y1, x2, y2 = [int(v) for v in face.bbox]
    h, w = img.shape[:2]
    crop = img[max(0, y1):min(h, y2), max(0, x1):min(w, x2)]
    if crop.size == 0:
        return 0.0
    sharpness = min(1.0, cv2.Laplacian(cv2.cvtColor(crop, cv2.COLOR_BGR2GRAY), cv2.CV_64F).var() / 150.0)
    size = min(1.0, (x2 - x1) / 112.0)
    return round(float(0.5 * face.det_score + 0.3 * sharpness + 0.2 * size), 4)


def analyse(img: np.ndarray):
    faces = analyzer.get(img)
    if len(faces) != 1:
        return len(faces), 0.0, None
    face = faces[0]
    return 1, quality_of(img, face), face.normed_embedding.astype(float)


# ---------------------------------------------------------------- liveness
#
# Passive liveness on a short burst (3-5 frames over ~1.5 s) plus an optional active challenge.
# Signals (each 0..1, higher = more "live"):
#   motion      natural micro-movement of the face between frames (a still photo held steady moves as one block)
#   texture     1 - moire/screen score: strong regular high-frequency peaks in the face crop's spectrum = screen
#   model       real-face probability from an optional anti-spoofing ONNX model (e.g. MiniFASNet) at
#               LIVENESS_MODEL_PATH. Without it the score relies on the heuristics above, which are WEAK.
#   challenge   blink: eye openness drops and recovers; turn_head: yaw changes by > 8 degrees across the burst
# This reference service is a starting point. For production use a proper anti-spoofing model or a managed
# liveness provider, and measure every option in the Laravel "Liveness test lab" before go-live.

LIVENESS_MODEL_VERSION = "heuristic-v1"
_spoof_model = None
_model_path = os.environ.get("LIVENESS_MODEL_PATH")
if _model_path:
    import onnxruntime as ort

    _spoof_model = ort.InferenceSession(_model_path, providers=["CPUExecutionProvider"])
    LIVENESS_MODEL_VERSION = "onnx-" + os.path.basename(_model_path)

LEFT_EYE = list(range(33, 43))   # 106-point layout of insightface's 2d106det
RIGHT_EYE = list(range(87, 97))


def _crop(img, face, size=None):
    x1, y1, x2, y2 = [int(v) for v in face.bbox]
    h, w = img.shape[:2]
    crop = img[max(0, y1):min(h, y2), max(0, x1):min(w, x2)]
    return cv2.resize(crop, size) if size is not None and crop.size else crop


def _eye_openness(face) -> float:
    pts = getattr(face, "landmark_2d_106", None)
    if pts is None:
        return 0.0
    values = []
    for idx in (LEFT_EYE, RIGHT_EYE):
        eye = pts[idx]
        width = eye[:, 0].max() - eye[:, 0].min()
        values.append((eye[:, 1].max() - eye[:, 1].min()) / width if width > 0 else 0.0)
    return float(np.mean(values))


def _yaw(face) -> float:
    """Rough yaw in degrees from the 5 keypoints: nose offset from the eye midpoint, relative to eye distance."""
    left, right, nose = face.kps[0], face.kps[1], face.kps[2]
    eye_dist = np.linalg.norm(right - left)
    if eye_dist == 0:
        return 0.0
    return float(np.degrees(np.arctan2(nose[0] - (left[0] + right[0]) / 2, eye_dist)))


def _texture_live(crop) -> float:
    gray = cv2.cvtColor(cv2.resize(crop, (128, 128)), cv2.COLOR_BGR2GRAY).astype(np.float32)
    spectrum = np.abs(np.fft.fftshift(np.fft.fft2(gray - gray.mean())))
    c = 64
    high = spectrum.copy()
    high[c - 16:c + 16, c - 16:c + 16] = 0  # drop low frequencies
    peakiness = float(high.max() / (high.mean() + 1e-6))
    # Screens/prints show isolated strong peaks (moire); live skin has a smooth spectrum.
    return float(np.clip(1.0 - (peakiness - 20.0) / 60.0, 0.0, 1.0))


def _model_live(crop) -> float:
    if _spoof_model is None:
        return -1.0
    inp = cv2.resize(crop, (80, 80)).astype(np.float32).transpose(2, 0, 1)[None]
    out = _spoof_model.run(None, {_spoof_model.get_inputs()[0].name: inp})[0][0]
    prob = np.exp(out - out.max()) / np.exp(out - out.max()).sum()
    return float(prob[1]) if len(prob) > 1 else float(prob[0])  # MiniFASNet: index 1 = real


@app.post("/liveness", dependencies=[Depends(require_secret)])
async def liveness(frames: list[UploadFile] = File(...), challenge: str = Form("none")):
    images = [await read_image(f) for f in frames[:5]]
    detected = []
    for img in images:
        faces = analyzer.get(img)
        if len(faces) == 1:
            detected.append((img, faces[0]))

    base = {"model_version": LIVENESS_MODEL_VERSION}
    if not detected:
        return base | {"score": 0.0, "reason": "no_face", "signals": {"frames": len(images)}}

    crops = [_crop(img, face, (112, 112)) for img, face in detected]
    if len(crops) >= 2:
        diffs = [float(np.mean(cv2.absdiff(crops[i], crops[i + 1]))) for i in range(len(crops) - 1)]
        motion = float(np.clip(np.mean(diffs) / 6.0, 0.0, 1.0)) if max(diffs) > 0.5 else 0.0
    else:
        motion = 0.5  # single frame: no motion evidence either way

    texture = float(np.mean([_texture_live(_crop(img, face)) for img, face in detected]))
    model = float(np.mean([_model_live(_crop(img, face)) for img, face in detected]))

    challenge_ok = True
    if challenge == "blink":
        openness = [_eye_openness(face) for _, face in detected]
        challenge_ok = len(openness) >= 3 and min(openness) < 0.75 * max(openness)
    elif challenge == "turn_head":
        yaws = [_yaw(face) for _, face in detected]
        challenge_ok = len(yaws) >= 2 and (max(yaws) - min(yaws)) > 8.0

    score = (0.6 * model + 0.2 * motion + 0.2 * texture) if model >= 0 else (0.5 * motion + 0.5 * texture)
    reason = None
    if not challenge_ok:
        score *= 0.3
        reason = "challenge_failed"
    elif motion == 0.0:
        reason = "no_motion"

    signals = {"frames": len(images), "faces_found": len(detected), "motion": round(motion, 3),
               "texture": round(texture, 3), "challenge": challenge, "challenge_ok": challenge_ok}
    if model >= 0:
        signals["model"] = round(model, 3)

    return base | {"score": round(float(np.clip(score, 0.0, 1.0)), 4), "reason": reason, "signals": signals}


@app.get("/health", dependencies=[Depends(require_secret)])
def health():
    return {"status": "ok", "model_version": MODEL_VERSION}


@app.post("/embed", dependencies=[Depends(require_secret)])
async def embed(image: UploadFile = File(...)):
    count, quality, vector = analyse(await read_image(image))
    return {
        "face_count": count,
        "quality": quality,
        "embedding": vector.tolist() if vector is not None else [],
        "model_version": MODEL_VERSION,
    }


@app.post("/compare", dependencies=[Depends(require_secret)])
async def compare(image: UploadFile = File(...), embedding: str = Form(...)):
    try:
        stored = np.asarray(json.loads(embedding), dtype=float)
    except (ValueError, TypeError):
        raise HTTPException(status_code=422, detail="bad embedding")

    count, quality, vector = analyse(await read_image(image))
    score = 0.0
    if vector is not None and stored.shape == vector.shape and np.linalg.norm(stored) > 0:
        # Cosine similarity of normalised embeddings, clipped to 0..1.
        score = float(np.clip(np.dot(stored / np.linalg.norm(stored), vector), 0.0, 1.0))

    return {"face_count": count, "quality": quality, "score": round(score, 4), "model_version": MODEL_VERSION}
