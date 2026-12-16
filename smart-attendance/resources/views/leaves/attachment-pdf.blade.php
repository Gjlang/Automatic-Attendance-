{{-- One attachment page of the leave form PDF (App\Support\LeaveFormPdf). dompdf only, never served to a browser. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 15mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10pt; color: #111; }
        .label { font-weight: bold; margin-bottom: 4mm; }
        .box { border: 1px solid #999; padding: 10mm; margin-top: 20mm; text-align: center; }
    </style>
</head>
<body>
    <div class="label">{{ $label }}</div>
    @if ($kind === 'image')
        <img src="{{ $image }}" style="width: {{ $width }}mm; height: {{ $height }}mm;" alt="">
    @elseif ($kind === 'unreadable')
        <div class="box">This PDF could not be added to the print (its format cannot be read here).<br>
            Open it from the leave form in the app and print it separately.</div>
    @else
        <div class="box">This file is missing. Please ask HR.</div>
    @endif
</body>
</html>
