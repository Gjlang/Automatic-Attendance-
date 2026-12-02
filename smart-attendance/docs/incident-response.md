# Personal data incident response

> **DRAFT - LEGAL REVIEW REQUIRED.** The PDPA 2024 amendment introduces mandatory data breach notification to the
> Commissioner (and to affected individuals where the breach causes or is likely to cause significant harm). Confirm the
> exact time limits and forms with legal before go-live.

## 1. Recognise (anyone)
Examples: lost admin laptop or phone, leaked export file, unknown login in the security log, selfies visible to someone
who should not see them, face service exposed to the internet, backup copied to the wrong place.
Report immediately to: _DPO / IT lead, phone, email_.

## 2. Contain (IT, first hour)
- Revoke access: deactivate the account, reset passwords, reset 2FA, revoke trusted devices.
- Rotate secrets: `FACE_SERVICE_SECRET`, database passwords, mail credentials. `APP_KEY` only with a re-encryption plan
  (encrypted face templates and 2FA secrets depend on it).
- Take the face service off the network if it was exposed.
- Delete leaked export files; check `export_logs` and `access_logs` for what was taken and by whom.
- Preserve evidence: copy the audit, access, security and export logs before anything else changes. Place affected
  employees on **legal hold** (Privacy officer page) so the purge does not remove evidence.

## 3. Assess (DPO, within 24 hours)
- What data, how many people, was biometric or location data involved, was it encrypted, who has it now.
- Likely harm (identity misuse, tracking, discrimination). Biometric leaks are high severity: a face cannot be changed
  like a password.

## 4. Notify (DPO + legal)
- Commissioner: _time limit and channel per the amended PDPA and its guidelines_.
- Affected employees: what happened, what data, what we did, what they can do, contact point.
- Management and, if relevant, the face provider.

## 5. Recover and learn
- Fix the cause, run `php artisan attendance:security-check`, review permissions on the Who can see what page.
- If face templates leaked: delete all templates and photos, and re-register employees after the fix.
- Write a short report: timeline, cause, impact, actions. Update the DPIA.
