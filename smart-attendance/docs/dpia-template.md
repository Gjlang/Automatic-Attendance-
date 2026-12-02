# Data Protection Impact Assessment (starter)

> **DRAFT - LEGAL REVIEW REQUIRED.** Complete with the DPO / legal adviser. Pre-filled facts describe the system as built.

## 1. Project
- **System:** web-based attendance with QR scan, GPS geofence, face matching and liveness.
- **Controller:** _company name, registration number_
- **Owner / contact:** _name, role_
- **DPO (if appointed):** _name_
- **Date / version:** _

## 2. Why a DPIA
Processing of **biometric data** (face templates, face photos) and **location data** of employees, systematic
monitoring of a workforce, and automated checks that can affect pay. These are high-risk indicators.

## 3. Description of the processing
| Data | Source | Purpose | Who can access | Retention (see retention-table.md) |
|---|---|---|---|---|
| Name, employee ID, department, schedule | HR | Run attendance | HR, Management (summary) | employment + X years |
| Check-in / check-out times | Scan | Attendance, pay | Employee, HR, Management | 7 years (placeholder) |
| GPS readings (lat, lng, accuracy) | Phone browser | Prove presence at office | HR (with `view-verification-details`) | 180 days |
| Face template (encrypted vector) | Registration | Identify the employee | Nobody can read it; matching system only | until the employee leaves + 30 days |
| Registration photo, daily selfies | Phone camera | Face match, liveness, HR review | Authorised staff only, every view logged | selfies 90 days |
| Device token (hashed), IP, user agent | Phone browser | Trusted device, security | HR (logs), Super Admin | 365 days |
| Audit / access / security logs | System | Accountability | Super Admin | 7 years (placeholder) |

## 4. Necessity and proportionality
- Problem being solved: buddy punching / remote check-in. Evidence of the problem: _
- **Less intrusive alternatives considered:** badge / NFC only, GPS only, supervisor sign-off, CCTV.
  Why they are not enough: _
- **Alternative for employees who object to face data:** _(for example NFC badge + supervisor confirmation)_ -
  REQUIRED if consent is relied on.
- Data minimisation in the system: matching uses a template, not raw images; GPS only during the scan; management sees
  summaries; selfies deleted after 90 days; no public URLs; photos only via signed, logged links.

## 5. Legal basis (PDPA)
- General processing: _contract of employment / legal obligation - confirm_
- Sensitive personal data (biometrics): explicit consent is the usual PDPA route. **In employment, consent may not be
  freely given.** Record the assessment: _
- Notice and choice principle: privacy notice in the app, versioned (`FACE_CONSENT_VERSION`).
- Cross-border transfer: only if a managed face provider outside Malaysia is used - _assess_.
- Data breach notification (2024 amendment): see incident-response.md.

## 6. Risks
| Risk | Likelihood | Impact | Mitigation in the system | Residual |
|---|---|---|---|---|
| Biometric data breach | | High | Encrypted template, private disk, no public URLs, encrypted backups, access logs | |
| Wrong rejection affects pay | | Medium | Failures never mark absent; HR review queue; correction workflow | |
| Function creep (tracking outside attendance) | | High | GPS only during the scan; no background tracking; retention purge | |
| GPS spoofing / buddy punching | | Medium | Face + liveness, spoofing flags, trusted device | |
| Unauthorised internal access | | High | Role permissions, 2FA for admins, access logs, export log | |
| Model bias (face match accuracy by group) | | Medium | Threshold tuning, HR review, measure false rejections per group in the pilot | |

## 7. Consultation
Employees / union consulted: _date, outcome_

## 8. Sign-off
| Role | Name | Decision | Date |
|---|---|---|---|
| DPO / privacy lead | | | |
| HR director | | | |
| Management | | | |
