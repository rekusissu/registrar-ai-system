"""Local image analysis worker. The PHP application owns access and persistence."""
import base64
import binascii
import hmac
import json
import os
from functools import lru_cache
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path

import cv2
import numpy as np

MODELS = Path(os.environ["REGISTRAR_VISION_MODELS"])
TOKEN = os.environ["REGISTRAR_VISION_TOKEN"]
if len(TOKEN) < 32:
    raise SystemExit("REGISTRAR_VISION_TOKEN must be at least 32 characters.")

DETECTOR = cv2.FaceDetectorYN.create(str(MODELS / "yunet.onnx"), "", (320, 320), 0.85)
MATCHER = cv2.FaceRecognizerSF.create(str(MODELS / "sface.onnx"), "")
PHONE_MODEL = MODELS / "efficientdet_lite0.tflite"
PHONE = None
if PHONE_MODEL.is_file():
    import mediapipe as mp

    PHONE = mp.tasks.vision.ObjectDetector.create_from_options(
        mp.tasks.vision.ObjectDetectorOptions(
            base_options=mp.tasks.BaseOptions(model_asset_path=str(PHONE_MODEL)),
            score_threshold=.50,
            category_allowlist=["cell phone"],
        )
    )


def decode(data):
    raw = base64.b64decode(data, validate=True)
    if len(raw) > 1_500_000:
        raise ValueError("Image too large.")
    photo = cv2.imdecode(np.frombuffer(raw, dtype=np.uint8), cv2.IMREAD_COLOR)
    if photo is None:
        raise ValueError("The image cannot be read.")
    return photo


def find_faces(image):
    height, width = image.shape[:2]
    DETECTOR.setInputSize((width, height))
    _, faces = DETECTOR.detect(image)
    return [] if faces is None else faces


def feature(image, face):
    values = MATCHER.feature(MATCHER.alignCrop(image, face)).flatten()
    return values / np.linalg.norm(values)


def position(face):
    eyes = sorted((float(face[4]), float(face[6])))
    return (float(face[8]) - sum(eyes) / 2) / max(1, eyes[1] - eyes[0])


def quality(image):
    height, width = image.shape[:2]
    if min(height, width) < 300 or abs(width - height) > max(width, height) * .06:
        return {"ok": False, "message": "Upload a square ID portrait of at least 300 × 300 pixels."}
    faces = find_faces(image)
    if len(faces) != 1:
        return {"ok": False, "message": "The photo must show exactly one face."}
    face = faces[0]
    x, y, fw, fh = map(int, face[:4])
    if (fw < width * .25 or fh < height * .30 or fw > width * .80
            or min(x, y) < 0 or x + fw > width or y + fh > height
            or abs(x + fw / 2 - width / 2) > width * .18 or abs(position(face)) > .18):
        return {"ok": False, "message": "Center your full face, look straight ahead, and leave space around your head."}
    crop = cv2.resize(image[y:y + fh, x:x + fw], (128, 128))
    gray = cv2.cvtColor(crop, cv2.COLOR_BGR2GRAY)
    if not 55 <= gray.mean() <= 220 or cv2.Laplacian(gray, cv2.CV_64F).var() < 28:
        return {"ok": False, "message": "Use an evenly lit, sharply focused photo."}
    _, normalized = cv2.imencode(".jpg", image, [cv2.IMWRITE_JPEG_QUALITY, 85])
    return {"ok": True, "message": "Photo passed the automated checks.", "feature": feature(image, face).tolist(),
            "normalized": base64.b64encode(normalized).decode("ascii")}


def verify(data):
    reference = quality(decode(data["reference"]))
    if not reference["ok"]:
        return {"ok": False, "message": "The ID photo needs updating. Please see the registrar."}
    images = [decode(data[key]) for key in ("front", "turn")]
    faces = [find_faces(image) for image in images]
    if any(len(items) != 1 or items[0][2] < 85 for items in faces):
        return {"ok": False, "message": "Keep one face clearly visible and try again."}
    front, turn = [items[0] for items in faces]
    direction = -1 if data["direction"] == "left" else 1
    if abs(position(front)) > .18 or direction * (position(turn) - position(front)) < .13:
        return {"ok": False, "message": "The requested head turn was not detected. Please try again."}
    scores = [float(np.dot(reference["feature"], feature(image, face)))
              for image, face in zip(images, (front, turn))]
    ok = min(scores) >= .48
    return {"ok": ok, "message": "Face verified." if ok else "We could not verify your face. Please see the registrar."}


def phone_detected(image):
    if PHONE is None:
        return {"ok": False, "message": "Phone model is unavailable."}
    height, width = image.shape[:2]
    rgb = cv2.cvtColor(image, cv2.COLOR_BGR2RGB)
    detections = PHONE.detect(mp.Image(image_format=mp.ImageFormat.SRGB, data=rgb)).detections
    for item in detections:
        box = item.bounding_box
        x = box.origin_x + box.width / 2
        y = box.origin_y + box.height / 2
        # Screen-height zone only. Object detection does not establish intent.
        if .10 * width < x < .90 * width and .12 * height < y < .70 * height:
            if max(box.width, box.height) >= width * .055:
                return {"ok": True, "raised": True}
    return {"ok": True, "raised": False}


@lru_cache(maxsize=1)
def preview_detector():
    return mp.tasks.vision.ObjectDetector.create_from_options(
        mp.tasks.vision.ObjectDetectorOptions(
            base_options=mp.tasks.BaseOptions(model_asset_path=str(PHONE_MODEL)),
            score_threshold=.50,
            max_results=12,
        )
    )


def preview_objects(image):
    if PHONE is None:
        return {"ok": False, "message": "Install efficientdet_lite0.tflite to preview object detections."}
    height, width = image.shape[:2]
    rgb = cv2.cvtColor(image, cv2.COLOR_BGR2RGB)
    detections = preview_detector().detect(mp.Image(image_format=mp.ImageFormat.SRGB, data=rgb)).detections
    objects = []
    for item in detections:
        category = item.categories[0]
        bounds = item.bounding_box
        left = max(0, bounds.origin_x)
        top = max(0, bounds.origin_y)
        right = min(width, bounds.origin_x + bounds.width)
        bottom = min(height, bounds.origin_y + bounds.height)
        if right > left and bottom > top:
            objects.append({
                "label": category.category_name,
                "score": category.score,
                "box": [left / width, top / height, (right - left) / width, (bottom - top) / height],
            })
    return {"ok": True, "detections": objects}


def incident_face(image):
    faces = find_faces(image)
    if len(faces) != 1 or faces[0][2] < 90:
        return {"ok": False}
    return {"ok": True, "feature": feature(image, faces[0]).tolist()}


class Handler(BaseHTTPRequestHandler):
    def do_POST(self):
        if not hmac.compare_digest(self.headers.get("Authorization", ""), "Bearer " + TOKEN):
            self.send_error(403)
            return
        try:
            size = int(self.headers.get("Content-Length", 0))
            if not 0 < size <= 6_000_000:
                self.send_error(413)
                return
            data = json.loads(self.rfile.read(size))
            if self.path == "/verify":
                result = verify(data)
            elif self.path == "/quality":
                result = quality(decode(data["image"]))
            elif self.path == "/phone":
                result = phone_detected(decode(data["image"]))
            elif self.path == "/preview-objects":
                result = preview_objects(decode(data["image"]))
            elif self.path == "/incident-face":
                result = incident_face(decode(data["image"]))
            else:
                self.send_error(404)
                return
            body = json.dumps(result, allow_nan=False).encode()
        except (KeyError, ValueError, TypeError, binascii.Error, cv2.error):
            body = b'{"ok":false,"message":"The image could not be checked. Use a clear JPEG or PNG."}'
        self.send_response(200)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def log_message(self, *_):
        pass


if __name__ == "__main__":
    cv2.setNumThreads(2)
    HTTPServer(("127.0.0.1", 8769), Handler).serve_forever()
