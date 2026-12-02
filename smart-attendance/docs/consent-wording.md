# Consent / acknowledgement wording

> **DRAFT - LEGAL REVIEW REQUIRED.**

## Important warning for management

In an employment relationship, **consent may not be a sufficient or valid legal basis**, because employees may feel
they cannot refuse without consequences. Before relying on consent for face data:

1. Get legal advice under the PDPA 2010 and the 2024 amendment.
2. Offer a **real alternative** for employees who do not agree (for example an NFC badge plus supervisor confirmation),
   with no disadvantage for choosing it.
3. Allow withdrawal: withdrawing must lead to deletion of the face template (Super Admin: Privacy officer >
   Delete face data now) and use of the alternative.
4. Record the decision in the DPIA.

## Wording shown before face registration (current app text)

> "I have read the notice and understand how my face and location are used."

## Suggested stronger wording (if consent is chosen as the basis)

> "I agree that [Company] may create and store an encrypted template of my face, and take a selfie at each check-in and
> check-out, only to confirm my identity for attendance. I understand that:
> - I can choose the alternative attendance method instead, without any disadvantage;
> - I can withdraw this agreement at any time by contacting HR, and my face data will then be deleted;
> - my data is kept and protected as described in the privacy notice (version {version})."
>
> [ ] I agree    [ ] I prefer the alternative method

The version shown and the time of agreement are stored on the employee record (`consent_version`, `consent_accepted_at`).
