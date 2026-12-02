# Face service (reference implementation)

Small FastAPI service used by the Laravel `http` face driver. It uses InsightFace (`buffalo_l`, CPU).
It never stores images, has no access log, and must only be reachable from the Laravel server.

| Endpoint | Input (multipart) | Output |
|---|---|---|
| `GET /health` | - | `status`, `model_version` |
| `POST /embed` | `image` | `face_count`, `quality` (0-1), `embedding` (512 floats, only when exactly 1 face), `model_version` |
| `POST /compare` | `image`, `embedding` (JSON array) | `face_count`, `quality`, `score` (cosine 0-1), `model_version` |
| `POST /liveness` | `frames` (3-5 files), `challenge` (none / blink / turn_head) | `score` (0-1), `reason`, `signals`, `model_version` |

Every request needs the header `X-Shared-Secret`. Laravel decides "match" with the `face_match_threshold` setting.

Liveness signals: micro-motion of the face between frames, screen/print moire in the face crop's spectrum, the
requested challenge (blink via 106-point eye landmarks, head turn via yaw), and an optional anti-spoofing ONNX model
(`LIVENESS_MODEL_PATH`, MiniFASNet-style 80x80 input, index 1 = real). Without the model the score is heuristic and
weak; measure everything in the Laravel liveness test lab. Laravel decides pass/fail with `liveness_min_score`.

## Run

```bash
# 1. a long random secret, the same value in both places
openssl rand -hex 32

# 2. build and run, bound to localhost only
docker build -t attendance-face-service .
docker run -d --name face-service --restart unless-stopped \
  -e FACE_SERVICE_SECRET=<secret> \
  -p 127.0.0.1:8001:8001 \
  attendance-face-service
```

Laravel `.env`:

```
FACE_DRIVER=http
FACE_SERVICE_URL=http://127.0.0.1:8001
FACE_SERVICE_SECRET=<secret>
```

Then open Admin > Settings: "Face verification" must say "Face service reachable". Use Admin > Face service test
(Super Admin) to check a picture.

### Internal network only

- Same server: publish on `127.0.0.1` only (as above), never `-p 8001:8001`.
- Separate server: put both on a private network / VPC, firewall port 8001 to the Laravel server's IP only,
  and use TLS (reverse proxy) if the traffic leaves the machine.
- docker compose: put both services on one network and do not publish the port at all; Laravel uses
  `FACE_SERVICE_URL=http://face-service:8001`.

## Thresholds (starting points, measure your own)

The score is cosine similarity of normalised `buffalo_l` embeddings. Typical values: same person 0.45-0.85,
different people below 0.25. Start with `face_match_threshold = 0.40` and `face_min_quality = 0.5`, then test with
your employees' phones and lighting. `quality` is a simple heuristic (detector confidence, sharpness, face size).

## Limits

- Face matching does **not** detect a printed photo or a phone screen; `/liveness` does, and only as well as the
  model you give it.
- CPU only: about 0.3-1 s per image on a modern CPU. For many employees at 09:00, run more workers/containers.
- InsightFace model licence: the `buffalo_l` pretrained models are for non-commercial research use. Check the licence
  (or train/buy a commercially licensed model) before production use.
