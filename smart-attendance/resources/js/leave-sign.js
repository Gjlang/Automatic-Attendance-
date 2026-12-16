// R15 "Review and sign" page (form[data-leave-sign]): draw-to-sign box + checks before sending. Does nothing on other
// pages. Pointer events (Safari iOS 13+, Chrome Android); the canvas has touch-action: none so drawing does not scroll.
function setup(form) {
    const canvas = form.querySelector('[data-sign-canvas]');
    const input = form.querySelector('input[name="sign"]');
    const help = form.querySelector('[data-sign-help]');
    const comment = form.querySelector('textarea[name="comment"]');
    const ctx = canvas.getContext('2d');
    let drawing = false;
    let drawn = false;
    let decision = null;

    const size = () => {
        const ratio = window.devicePixelRatio || 1;
        canvas.width = canvas.offsetWidth * ratio;
        canvas.height = canvas.offsetHeight * ratio;
        ctx.setTransform(ratio, 0, 0, ratio, 0, 0);
        Object.assign(ctx, { lineWidth: 2.4, lineCap: 'round', lineJoin: 'round', strokeStyle: '#111827' });
        drawn = false; // resizing clears the canvas
        input.value = '';
    };
    const point = (e) => {
        const r = canvas.getBoundingClientRect();
        return [e.clientX - r.left, e.clientY - r.top];
    };
    const say = (text, bad) => {
        help.textContent = text;
        help.classList.toggle('text-red-600', bad);
        help.classList.toggle('font-medium', bad);
    };

    canvas.addEventListener('pointerdown', (e) => {
        e.preventDefault();
        drawing = true;
        canvas.setPointerCapture?.(e.pointerId);
        ctx.beginPath();
        ctx.moveTo(...point(e));
    });
    canvas.addEventListener('pointermove', (e) => {
        if (!drawing) return;
        e.preventDefault();
        ctx.lineTo(...point(e));
        ctx.stroke();
        drawn = true;
    });
    const end = () => {
        if (!drawing) return;
        drawing = false;
        if (drawn) {
            input.value = canvas.toDataURL('image/png');
            say('Signed. Press Approve, or Clear to sign again.', false);
        }
    };
    ['pointerup', 'pointercancel', 'pointerleave'].forEach((t) => canvas.addEventListener(t, end));
    form.querySelector('[data-sign-clear]').addEventListener('click', () => {
        ctx.clearRect(0, 0, canvas.width, canvas.height);
        drawn = false;
        input.value = '';
        say('Sign with your finger or mouse inside the box. Needed to approve.', false);
    });

    // Which button was pressed (e.submitter is missing on older Safari).
    form.querySelectorAll('button[name="decision"]').forEach((b) => b.addEventListener('click', () => { decision = b.value; }));
    form.addEventListener('submit', (e) => {
        if (decision === 'approve' && !drawn) {
            e.preventDefault();
            say('Please sign in the box before you approve.', true);
            canvas.scrollIntoView({ block: 'center' });
        } else if (decision === 'reject' && comment.value.trim() === '') {
            e.preventDefault();
            comment.focus();
            say('Please write the reason for rejecting in the comment box.', true);
        } else {
            // No double send. Disabled buttons are not sent, so the choice goes in a hidden field.
            const hidden = document.createElement('input');
            hidden.type = 'hidden';
            hidden.name = 'decision';
            hidden.value = decision;
            form.appendChild(hidden);
            setTimeout(() => form.querySelectorAll('button').forEach((b) => { b.disabled = true; }), 0);
        }
    });

    size();
    let width = canvas.offsetWidth;
    window.addEventListener('resize', () => { if (canvas.offsetWidth !== width && !drawn) { width = canvas.offsetWidth; size(); } });
}

document.querySelectorAll('form[data-leave-sign]').forEach(setup);
