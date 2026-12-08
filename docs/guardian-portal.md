# Guardian Portal and calls

## Registrar web app

1. On an existing Guardian Portal database, apply `migrations/guardian_account_onboarding.sql`. If Guardian Portal tables are missing, apply `migrations/guardian_contact_attempts.sql`, `migrations/guardian_portal.sql`, and `migrations/guardian_dashboard.sql` first. Fresh installs get the current schema from `registrar_ai.sql`.
2. In **Guardians & Contacts**, save the guardian's verified email in **Manage contacts**. A registrar administrator opens **Guardian account**, selects the guardian, and confirms verified parental or legal authority for a minor. For an adult student, the administrator confirms they recorded the student's authorization. Minor-based access expires when the student turns 18.
3. Choose **Create & email account**. The guardian uses their email and temporary password on the shared sign-in page and sets a new password. The temporary password expires after 24 hours. Use **Resend account email** for a pending account. Linking another student to an active account keeps the existing password.
4. New authorized links include enrollment, released grades, and document request progress. Existing links keep their previous access, including balance access where already authorized. Use **Remove student link** in **Guardian account** to remove access for one student.
5. Guardians use **Forgot password** on the shared sign-in page to receive a recovery email. The code expires after one hour. Completing the reset ends earlier sessions for the account.
6. Open the call dialog, select an active guardian and a call type, then choose **Start voice call** or **Start video call**. The contact journal records the outcome. The portal stores no call recordings and removes signaling messages when a call ends.

The portal displays recent successful taps of RFID cards at registered Entrance and Exit readers processed after the migration. The signed-in RFID scanner must select its reader. Queue taps, QR fallback scans, test scans without a selected reader, and previous scans are excluded. The page shows at most 50 events from the last 30 days. This display window does not change retention for the original RFID log.

## Calling on the public deployment

- Both sides use the same HTTPS Registrar deployment with microphone permission and, for video, camera permission. Localhost works for browser-to-browser testing on one machine.
- Run a TURN relay that supports time-limited shared-secret credentials. Set `GUARDIAN_TURN_URLS` and `GUARDIAN_TURN_SECRET` in the Registrar hosting environment to match that relay. For example, configure URLs like `turn:relay.example.edu:3478` or `turns:relay.example.edu:5349` with your actual relay host and ports. Optionally set `GUARDIAN_STUN_URLS`. The browser gets temporary credentials. Keep the shared secret on the server.
- Test a voice and video call between campus Wi-Fi and a phone on mobile data. Keep the registrar's ordinary phone and backup contacts available when an in-app call cannot connect.

Guardian account setup and recovery use the existing database connection and mail transport. Set the existing `APP_PUBLIC_URL` to `https://registrar.bcpsms2.com` for this deployment.

## Android companion

The Android project is in `android-guardian`. It opens the school portal in an origin-restricted WebView and displays incoming-call notifications with Answer and Decline. Android controls ringtone and vibration through the **Registrar incoming calls** notification channel.

1. Register Android application ID `ph.edu.bcp.guardian` in your Firebase project and put the downloaded `google-services.json` in `android-guardian/app/`.
2. Enable Firebase Cloud Messaging HTTP v1 and paste the full authorized service-account JSON into the hosting value for `GUARDIAN_FIREBASE_SERVICE_ACCOUNT` with **Secret** enabled. The server reads the JSON contents directly. Put the matching `google-services.json` in the Android project for the APK build.
3. With JDK 17, Gradle 8.13, and Android SDK 36, run from `android-guardian`:

   ```text
   gradle assembleDebug -PguardianPortalUrl=https://registrar.bcpsms2.com/guardian-portal.php
   ```

   The debug APK lands in `app/build/outputs/apk/debug/`. Use your school's own signing key for release builds. If your app is deployed in a subdirectory, include that subdirectory in the portal URL.
4. Install the APK on an Android test device, sign in, and allow notifications. Test foreground, background, lock screen, decline, and timeout. The handset's notification and Do Not Disturb settings can change alert behavior. Answer opens the portal and connects the call through WebRTC.

## Pilot sign-off

- Confirm the public portal redirects a signed-out visitor to the unified Guardian login over HTTPS. Set up two test guardian accounts linked to different students. Confirm removing a student link removes that student and associated records on refresh.
- Confirm each student profile uses the photo in Digital File Storage. Check accepted grades, recorded balance, entrance and exit taps, school events, notices, and document stages with sharing enabled and disabled where applicable.
- Run a voice and video call on separate physical devices and networks. Check notification delivery with the app open, in the background, and on the lock screen. Verify answered, declined, missed, and unreachable outcomes in the Registrar contact history.
- Enable department-sourced information after Enrollment, Payment Management, and Academic Systems agree on student identifiers, ownership, and the records approved for guardian access. The current portal reads available Registrar records.

[Firebase Android setup](https://firebase.google.com/docs/android/setup) · [Android call notifications](https://developer.android.com/develop/ui/compose/notifications/call-style) · [WebRTC TURN](https://webrtc.org/getting-started/turn-server)
