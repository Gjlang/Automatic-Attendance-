# DPO assessment checklist

> **DRAFT - LEGAL REVIEW REQUIRED.** The 2024 amendment introduces the requirement to appoint a data protection officer
> for certain controllers and processors. Confirm whether the company falls under it (for example processing of
> sensitive data, number of data subjects) under the Commissioner's guidelines.

## Do we need a DPO?
- [ ] Do we process sensitive personal data (biometrics: yes) regularly or at scale?
- [ ] How many employees / data subjects? _
- [ ] Is systematic monitoring involved (daily location + face checks: yes)?
- [ ] Decision and reasoning recorded: _
- [ ] DPO appointed and registered with the Commissioner if required: _name, date_

## Before the pilot
- [ ] DPIA completed and signed (dpia-template.md)
- [ ] Legal basis for biometric data decided; alternative method offered (consent-wording.md)
- [ ] Privacy notice approved, Malay version ready, version number set (`FACE_CONSENT_VERSION`)
- [ ] Retention periods approved and set in Settings (retention-table.md)
- [x] HR access to attendance photos: HR Admin has the same access as Super Admin
- [ ] Face provider: data stays in Malaysia, or the cross-border transfer is assessed
- [ ] Face model licence allows commercial use
- [ ] Encrypted backups set up and a restore tested (backup-and-restore.md)
- [ ] Incident response contacts filled in (incident-response.md)
- [ ] Employees briefed; union / staff representatives consulted if applicable
- [ ] `php artisan attendance:security-check` passes on production

## During operation
- [ ] Privacy requests answered within 21 days (the Privacy officer page shows overdue ones in red)
- [ ] Monthly: review the access log for photo views and exports
- [ ] Quarterly: review roles on the Who can see what page; remove leavers' admin rights
- [ ] Yearly: review the DPIA and the retention periods
