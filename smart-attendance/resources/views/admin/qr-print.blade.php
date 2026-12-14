<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ config('app.name') }} &middot; Attendance QR</title>
    <style>
        @page { size: A4 portrait; margin: 15mm; }
        * { box-sizing: border-box; }
        body { font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: #111; margin: 0; background: #fff; }
        .sheet { width: 180mm; min-height: 260mm; margin: 0 auto; padding: 10mm 0; text-align: center; display: flex; flex-direction: column; gap: 7mm; }
        h1 { font-size: 30pt; margin: 0; }
        .sub { font-size: 16pt; margin: 0; }
        .qr svg { width: 120mm; height: 120mm; }
        .cols { display: grid; grid-template-columns: 1fr 1fr; gap: 8mm; text-align: left; font-size: 12pt; }
        .cols h2 { font-size: 14pt; margin: 0 0 2mm; }
        ol { margin: 0; padding-left: 6mm; }
        li { margin-bottom: 1.5mm; }
        .note { font-size: 10pt; color: #444; border-top: 1px solid #ccc; padding-top: 4mm; }
        .url { font-size: 9pt; color: #666; word-break: break-all; }
        .noprint { margin: 6mm auto; text-align: center; }
        @media print { .noprint { display: none; } }
    </style>
</head>
<body>
    <div class="noprint">
        <button data-print style="padding:10px 24px;font-size:16px;">Print</button>
        <a href="{{ route('admin.qr') }}" style="margin-left:16px;">Back</a>
    </div>

    <div class="sheet">
        <h1>{{ config('app.name') }}</h1>
        <p class="sub">Scan to check in and check out &middot; Imbas untuk daftar masuk dan keluar</p>

        <div class="qr">{!! $svg !!}</div>

        <div class="cols">
            <div lang="en">
                <h2>How to use</h2>
                <ol>
                    <li>Open your phone camera and scan this code when you arrive.</li>
                    <li>Log in the first time only. Your phone stays signed in.</li>
                    <li>Press <strong>Check in</strong>.</li>
                    <li>Scan the same code again when you leave and press <strong>Check out</strong>.</li>
                </ol>
            </div>
            <div lang="ms">
                <h2>Cara guna</h2>
                <ol>
                    <li>Buka kamera telefon dan imbas kod ini apabila anda tiba.</li>
                    <li>Log masuk kali pertama sahaja. Telefon anda kekal log masuk.</li>
                    <li>Tekan <strong>Check in</strong>.</li>
                    <li>Imbas kod yang sama semasa pulang dan tekan <strong>Check out</strong>.</li>
                </ol>
            </div>
        </div>

        <div class="note">
            This QR code is permanent. Do not replace or copy it.
            &middot; Kod QR ini kekal. Jangan ganti atau salin.
            <div class="url">{{ $url }}</div>
        </div>
    </div>
<script nonce="{{ Vite::cspNonce() }}">document.querySelectorAll('[data-print]').forEach((b) => b.addEventListener('click', () => window.print()));</script>
</body>
</html>
