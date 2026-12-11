# Co-curricular integration

The registrar and the co-curricular app match students by their exact student number. The registrar supplies current student standing and resolves school badges. The co-curricular app supplies club membership records and records attendance against the event selected by its scanner operator.

| Workflow | Where to use it |
| --- | --- |
| View club memberships in the registrar | Open **Student Status Tracker**, select **Review student**, and look for **Club Memberships**. |
| View registrar standing in the co-curricular app | Open the membership application review in **Roster**. The current registrar status appears below the student number. Advisers can look up applicants in their assigned clubs. |
| Check in with a registrar school ID | Select an event in the co-curricular attendance terminal, then scan the school ID QR with the camera. For a keyboard-wedge RFID reader, enable **Use registrar RFID reader**, focus the code field, and tap the card. The reader can submit with Enter, or the operator can select **Check In**. |

Club membership decisions stay in the co-curricular approval workflow. The displayed registrar standing provides context for reviewers. A badge scan requires an active, unexpired registrar credential and a unique linked student account in the co-curricular app. Attendance uses the co-curricular event registration and attendance tables.

## Enable the connection

1. Deploy the registrar changes and apply [the companion patch](co-curricular-app.patch) in the `arisgwapo0131/co-curricular-sms2` checkout. The patch was prepared against commit `7880568`. Run `git apply --check <patch-file>` before `git apply <patch-file>`.
2. Generate two distinct 64-character lowercase hexadecimal secrets. Set both secrets in the PHP environment of each app. Each row describes which lookup its secret authorizes.

   | PHP environment variable | Purpose |
   | --- | --- |
   | `COCURRICULAR_STUDENT_KEY` | Co-curricular server looks up registrar student standing and badges. |
   | `COCURRICULAR_MEMBERSHIP_KEY` | Registrar server looks up co-curricular club memberships. |

3. Set `COCURRICULAR_BASE_URL` on the registrar to the co-curricular app root and `REGISTRAR_BASE_URL` on the co-curricular server to the registrar app root. Include the mount path if either app is served under a subdirectory. Use HTTPS for hosted apps. The PHP HTTP stream transport also accepts HTTP on loopback for local testing. Ensure `allow_url_fopen` is enabled.
4. Set the registrar's `APP_PUBLIC_URL` to the canonical registrar root used on its printed QR IDs. The attendance terminal validates QR URLs against that exact root. The connector also supports legacy JSON IDs that contain both the registrar student ID and matching school ID number.

No database migration is required. The lookups read each application's current records as the reviewer opens a student or application. The two apps must have matching student numbers and the co-curricular student record must link to its own user account.
