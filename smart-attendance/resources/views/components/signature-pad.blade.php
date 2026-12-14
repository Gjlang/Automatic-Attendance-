@props(['name' => 'signature', 'label' => 'Signature'])
{{--
    Draw-to-sign box (finger, mouse or pen). Sends a PNG data URL in a hidden field; the server checks it is a real,
    small PNG. The form will not send until something is drawn.
--}}
<div x-data="signaturePad()" class="space-y-1" data-testid="signature-pad">
    <div class="flex items-center justify-between">
        <span class="font-medium text-sm" id="{{ $name }}-label">{{ $label }}</span>
        <button type="button" @click="clear()" class="text-xs text-indigo-700 underline">Clear</button>
    </div>
    <canvas x-ref="canvas" class="w-full h-40 rounded-lg border-2 border-dashed bg-white touch-none cursor-crosshair"
        :class="error ? 'border-red-500' : 'border-gray-300'"
        role="img" aria-labelledby="{{ $name }}-label" aria-describedby="{{ $name }}-help"
        @pointerdown="start($event)" @pointermove="move($event)" @pointerup="end()" @pointerleave="end()" @pointercancel="end()"></canvas>
    {{-- After a validation error the drawn signature comes back (old input), so nobody has to sign twice. --}}
    <input type="hidden" name="{{ $name }}" x-ref="input" value="{{ str_starts_with((string) old($name), 'data:image/png;base64,') ? old($name) : '' }}">
    <p id="{{ $name }}-help" class="text-xs" :class="error ? 'text-red-600 font-medium' : 'text-gray-500'"
        x-text="error ? 'Please sign in the box before sending.' : 'Sign with your finger or mouse inside the box.'">Sign with your finger or mouse inside the box.</p>
</div>

@once
    <script nonce="{{ Vite::cspNonce() }}">
        function signaturePad() {
            return {
                drawing: false, drawn: false, error: false, ctx: null,
                init() {
                    const c = this.$refs.canvas, ratio = window.devicePixelRatio || 1;
                    c.width = c.offsetWidth * ratio; c.height = c.offsetHeight * ratio; // sharp lines on phones
                    this.ctx = c.getContext('2d');
                    this.ctx.scale(ratio, ratio);
                    Object.assign(this.ctx, { lineWidth: 2.2, lineCap: 'round', lineJoin: 'round', strokeStyle: '#111827' });
                    if (this.$refs.input.value) { // redraw the signature kept from before the error
                        const img = new Image();
                        img.onload = () => this.ctx.drawImage(img, 0, 0, c.offsetWidth, c.offsetHeight);
                        img.src = this.$refs.input.value;
                        this.drawn = true;
                    }
                    // Only the form's own submit: a missing signature stops it and says why.
                    this.$el.closest('form')?.addEventListener('submit', (e) => {
                        if (!this.drawn) { e.preventDefault(); e.stopImmediatePropagation(); this.error = true; c.scrollIntoView({ block: 'center' }); }
                    });
                },
                point(e) { const r = this.$refs.canvas.getBoundingClientRect(); return [e.clientX - r.left, e.clientY - r.top]; },
                start(e) { this.drawing = true; this.$refs.canvas.setPointerCapture(e.pointerId); this.ctx.beginPath(); this.ctx.moveTo(...this.point(e)); },
                move(e) { if (!this.drawing) return; this.ctx.lineTo(...this.point(e)); this.ctx.stroke(); this.drawn = true; this.error = false; },
                end() {
                    if (!this.drawing) return;
                    this.drawing = false;
                    if (this.drawn) this.$refs.input.value = this.$refs.canvas.toDataURL('image/png');
                },
                clear() {
                    const c = this.$refs.canvas;
                    this.ctx.clearRect(0, 0, c.width, c.height);
                    this.drawn = false; this.$refs.input.value = '';
                },
            };
        }
    </script>
@endonce
