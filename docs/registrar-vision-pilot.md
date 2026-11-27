# Registrar camera pilot

The account management form requires a checked portrait for every new account created in Users. Existing accounts can add or replace their portrait in Edit User. A successful automated check covers image shape, resolution, one centered face, frontal pose, exposure and focus. It cannot confirm who submitted the image, when it was taken, or the physical print size.

For a student, use the Photo category in Digital File Storage. A Registrar Admin or Super Admin reviews the photo against the student's identity and selects **Approve ID photo**. The kiosk uses that exact file. Approval no longer applies if the file changes or is deleted.

Apply `migrations/vision_identity.sql` once to an existing database. New imports of `registrar_ai.sql` already contain these tables.

## Worker on Windows

Install `mediapipe==0.10.35` and `opencv-contrib-python==4.11.0.86` into a Python 3.12 environment. For face-only checks you can use `opencv-python-headless==4.11.0.86` instead of those two packages. Place the OpenCV Zoo YuNet and SFace models in a private model directory as `yunet.onnx` and `sface.onnx`. Add Google's MediaPipe EfficientDet-Lite0 int8 model as `efficientdet_lite0.tflite` for the Screen Guard. Leave that model out for photo checks and face verification only.

Supply the same 32-character-or-longer random secret to PHP and Python as `REGISTRAR_VISION_TOKEN`. On XAMPP, the launcher and PHP also accept the same key in `storage/registrar-vision-secret.json (a JSON object with a token field)`. Keep it outside version control and ensure Apache denies HTTP access. Start the worker with `scripts/start-registrar-vision.ps1 -Python <python.exe> -Models <private model directory>`. The worker only listens on the same machine at 127.0.0.1:8769. A hosted install needs the worker beside PHP or a separately designed private connection.

Set flags in the PHP environment after school review and local calibration.

| Flag | Effect |
| --- | --- |
| REGISTRAR_KIOSK_FACE_PILOT=1 | Requires the server to grant a successful face check for student and other non-parent taps. Use a supervised test kiosk first. |
| REGISTRAR_SCREEN_GUARD=1 | Shows Start Screen Guard on registrar pages that display records. Each tab must start its own camera. |
| REGISTRAR_SCREEN_SNAPSHOTS=1 | Stores one JPEG per logged phone alert under restricted access. Schedule a daily deletion of snapshots older than seven days, including applicable backups. The application hides expired images and also clears them when it records a new incident. |
| REGISTRAR_SCREEN_STAFF_SEARCH=1 | Searches eligible active staff with enrolled portraits when an incident snapshot is recorded. Results are displayed as unconfirmed possible matches for administrators. |

The parent path uses the existing card and priority lane. A parent can receive a ticket without opening the camera. Staff should verify the person's ID and authority before releasing records. The ticket alone does not establish either.

The head-turn check demonstrates a motion challenge but has no independent presentation-attack certification or protection against a controlled browser feed. Measure wrong matches, rejected valid students and spoof attempts before unattended use. The phone detector estimates whether a phone is in a raised area using two observations. It cannot confirm where the lens is aiming or whether a picture was taken. Test different lighting, phone positions, and ordinary phone use before using it on a workstation with real records.

Keep the camera and incident options off until the school has approved the purpose, notice, access and retention. For a controlled test use consenting adult volunteers, dedicated test records, and dummy student data.


## Deployment on a managed host

For an existing database, keep its records and apply `migrations/masterlist_sections.sql`,
`migrations/audit_nullable_actor.sql`, and `migrations/vision_identity.sql` in that order.
These migrations can be reapplied. Apply `migrations/deployment_upgrade_20261113.sql` first
only if the database predates that release. Use `registrar_ai.sql` for empty databases.

Set `REGISTRAR_VISION_TOKEN` as a secret for both PHP and the worker. Set
`REGISTRAR_VISION_MODELS` for the worker to its private absolute model directory.
Keep `REGISTRAR_KIOSK_FACE_PILOT` and the Screen Guard options at `0` until they are
ready for a supervised test. Camera Preview is available under System for Super Admins
and can test the detector with those flags off. It requires all three model files and
MediaPipe in the worker environment. The default PHP Docker image starts Apache only.
It needs a persistent worker reachable from PHP at `127.0.0.1:8769`. A separate
container cannot use that loopback address with the current code.
