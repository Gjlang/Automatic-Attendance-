FROM python:3.11-slim

# Build tools compile insightface's small C extension; libgl/glib are needed by OpenCV.
RUN apt-get update \
    && apt-get install -y --no-install-recommends build-essential curl libgl1 libglib2.0-0 \
    && rm -rf /var/lib/apt/lists/*

RUN useradd --create-home --uid 10001 face
WORKDIR /srv

COPY requirements.txt .
RUN pip install --no-cache-dir -r requirements.txt

USER face
# Download the model at build time so the container starts without internet access.
RUN python -c "from insightface.app import FaceAnalysis; FaceAnalysis(name='buffalo_l', providers=['CPUExecutionProvider']).prepare(ctx_id=-1)"

COPY --chown=face app ./app

EXPOSE 8001
HEALTHCHECK --interval=30s --timeout=5s --start-period=60s \
    CMD curl -fs -H "X-Shared-Secret: ${FACE_SERVICE_SECRET}" http://127.0.0.1:8001/health || exit 1

# --no-access-log: request lines are not logged (no client data).
CMD ["uvicorn", "app.main:app", "--host", "0.0.0.0", "--port", "8001", "--workers", "2", "--no-access-log"]
