{{--
    PRIVACY NOTICE FOR FACE VERIFICATION. The company can edit this text.
    When you change it, also change FACE_CONSENT_VERSION in .env so everyone is asked to read it again.
    This draft needs legal review before use with real employees (Malaysia PDPA 2010 and the 2024 amendment).
--}}
<div class="space-y-3 text-sm text-gray-700">
    <h3 class="font-semibold text-base">What we collect</h3>
    <ul class="list-disc ml-5 space-y-1">
        <li>A face picture taken once at registration, and a face template (a list of numbers made from it).</li>
        <li>A selfie each time you check in or check out.</li>
        <li>Your location (GPS) at each check-in and check-out, only while you use the attendance page on your phone.</li>
    </ul>

    <h3 class="font-semibold text-base">Why</h3>
    <p>To confirm that the person checking in is really you and that you are at the office, so attendance cannot be
        recorded for someone else or from somewhere else.</p>

    <h3 class="font-semibold text-base">At the office kiosk</h3>
    <p>The company may place a shared check-in device (a kiosk) at the office. When you look at its camera, your face
        template is compared with the templates of all registered employees to find out who you are (identification).
        The kiosk shows "Is this you?" with your employee ID and name, and nothing is saved until you tap "Yes". The
        check-in or check-out, its selfie and the time are saved on your own record, the same as a scan from your phone.
        The kiosk does not use GPS; it only works on the paired office device. You can always use your phone instead.</p>

    <h3 class="font-semibold text-base">How it is protected</h3>
    <ul class="list-disc ml-5 space-y-1">
        <li>The face template is encrypted. Nobody can see it, not even administrators.</li>
        <li>Pictures are stored privately and are never public. Only specially authorised staff can open a selfie,
            and every view is recorded.</li>
        <li>Face checks run on {{ config('app.name') }}'s own systems. Pictures are not kept by the face service.</li>
    </ul>

    <h3 class="font-semibold text-base">How long we keep it</h3>
    <p>Daily selfies and location records are kept only as long as the company's retention rules say, then deleted.
        Your face template and registration picture are deleted when you leave the company.</p>

    <h3 class="font-semibold text-base">If the check fails</h3>
    <p>A failed or unclear face check is never marked as absent. It goes to HR, who review it and can correct it.</p>

    <h3 class="font-semibold text-base">Questions or concerns</h3>
    <p>Contact HR. You can ask what data is held about you.</p>

    <div class="rounded-lg bg-amber-50 border border-amber-200 text-amber-900 p-3 text-xs">
        <strong>Note for the company (remove after legal review):</strong> face data is sensitive personal data.
        In an employment relationship, consent alone may not be a sufficient legal basis, because employees may not feel
        free to refuse. Review this notice under the Personal Data Protection Act 2010 and the 2024 amendment, decide
        whether a Data Protection Officer and a data protection impact assessment are needed, and offer an alternative
        for employees who object.
    </div>
</div>
