<?php

namespace App\Support;

use App\Models\Leave;
use App\Models\LeaveType;
use App\Services\LeaveService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;
use setasign\Fpdi\Fpdi;
use setasign\Fpdi\PdfParser\StreamReader;

/**
 * The leave form as one PDF: page 1 the letter (leaves/form-pdf), then each attachment from page 2 on, in upload
 * order: a photo on its own page, a PDF with its own pages. The merge uses FPDI, shipped in resources/lib (not
 * vendor/). The free FPDI parser cannot read every PDF (compressed cross-references, encryption): such a file gets a
 * page with its name instead. Anything going wrong falls back to the letter alone, so an email is never lost.
 */
class LeaveFormPdf
{
    /** Pages taken from one attached PDF at most (a stray 200-page file must not swamp the print). */
    public const MAX_PAGES_PER_FILE = 20;

    public static function make(Leave $leave): string
    {
        $leave->loadMissing('user.department', 'approver', 'keyHolder');
        $letter = Pdf::loadView('leaves.form-pdf', [
            'leave' => $leave,
            'typeLabels' => LeaveType::labels(),
            'balance' => app(LeaveService::class)->balance($leave->user, (int) $leave->start_date->year),
        ])->setPaper('a4')->setOption('isFontSubsettingEnabled', true)->output();

        $files = array_values($leave->attachments ?? []);
        if (! $files) {
            return $letter;
        }
        try {
            return self::merge($letter, $files);
        } catch (\Throwable $e) {
            report($e);

            return $letter;
        }
    }

    private static function merge(string $letter, array $files): string
    {
        self::load();
        $pdf = new Fpdi;
        $pdf->SetAutoPageBreak(false);
        self::append($pdf, $letter);
        $total = count($files);
        $disk = Storage::disk(LeaveService::PROOF_DISK);
        foreach ($files as $i => $file) {
            $label = 'Attachment '.($i + 1).' of '.$total.': '.($file['name'] ?? 'file');
            $bytes = ($file['path'] ?? null) && $disk->exists($file['path']) ? $disk->get($file['path']) : null;
            if ($bytes !== null && ($file['mime'] ?? '') === 'application/pdf') {
                try {
                    $probe = new Fpdi; // read it on its own first: a file FPDI cannot parse leaves no half page behind
                    $probe->setSourceFile(StreamReader::createByString($bytes));
                    self::append($pdf, $bytes, $label);

                    continue;
                } catch (\Throwable $e) {
                    $bytes = null; // compressed / encrypted / broken: the name page below
                }
            }
            $isImage = $bytes !== null && in_array($file['mime'] ?? '', ['image/jpeg', 'image/png'], true);
            $info = $isImage ? @getimagesizefromstring($bytes) : false;
            // Fit inside 180 x 250 mm (A4 less margins and the caption), keeping the shape.
            $scale = $info ? min(180 / $info[0], 250 / $info[1]) : 0;
            self::append($pdf, Pdf::loadView('leaves.attachment-pdf', [
                'label' => $label,
                'image' => $info ? 'data:'.$file['mime'].';base64,'.base64_encode($bytes) : null,
                'width' => $info ? round($info[0] * $scale, 1) : 0,
                'height' => $info ? round($info[1] * $scale, 1) : 0,
                'kind' => $info ? 'image' : (($file['mime'] ?? '') === 'application/pdf' && $bytes === null && ($file['path'] ?? null) && $disk->exists($file['path']) ? 'unreadable' : 'missing'),
            ])->setPaper('a4')->setOption('isFontSubsettingEnabled', true)->output()); // only the letters used: small emails
        }

        return $pdf->Output('S');
    }

    /** Adds every page of $bytes; with $label, a small caption on its first page (an attached PDF has no header of ours). */
    private static function append(Fpdi $pdf, string $bytes, ?string $label = null): void
    {
        $count = min($pdf->setSourceFile(StreamReader::createByString($bytes)), self::MAX_PAGES_PER_FILE);
        for ($n = 1; $n <= $count; $n++) {
            $tpl = $pdf->importPage($n);
            $size = $pdf->getTemplateSize($tpl);
            $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
            $pdf->useTemplate($tpl);
            if ($label !== null && $n === 1) {
                $pdf->SetFont('Helvetica', 'B', 8);
                $pdf->SetFillColor(255, 255, 255);
                $pdf->SetXY(4, 3);
                $text = (string) @iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $label);
                $pdf->Cell($pdf->GetStringWidth($text) + 4, 5, $text, 0, 0, 'L', true);
            }
        }
    }

    /** FPDF has no namespace and FPDI is PSR-4: loaded from resources/lib only when a merge is needed. */
    private static function load(): void
    {
        if (! class_exists(\FPDF::class, false)) {
            require_once resource_path('lib/fpdf/fpdf.php');
        }
        static $registered = false;
        if (! $registered) {
            $registered = true;
            spl_autoload_register(function (string $class) {
                if (str_starts_with($class, 'setasign\\Fpdi\\')) {
                    $file = resource_path('lib/fpdi/src/'.str_replace('\\', '/', substr($class, strlen('setasign\\Fpdi\\'))).'.php');
                    if (is_file($file)) {
                        require $file;
                    }
                }
            });
        }
    }
}
