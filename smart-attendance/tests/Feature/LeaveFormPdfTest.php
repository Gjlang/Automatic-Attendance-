<?php

namespace Tests\Feature;

use App\Models\Leave;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Notifications\LeaveUpdate;
use App\Support\LeaveFormPdf;
use Barryvdh\DomPDF\Facade\Pdf;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Print with attachments: page 1 the letter, then each attachment on its own page(s), in the app and in the email. */
class LeaveFormPdfTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        WorkSchedule::create(['name' => 'Office', 'start_time' => '09:00', 'end_time' => '18:00', 'grace_minutes' => 10,
            'working_days' => [1, 2, 3, 4, 5], 'is_default' => true]);
        Carbon::setTestNow('2026-12-09 15:00:00');
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private static function pages(string $pdf): int
    {
        return preg_match_all('#/Type\s*/Page(?![s\w])#', $pdf);
    }

    private function png(int $w, int $h): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 200, 30, 30));
        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }

    /** A valid one-page PDF whose cross-reference is a stream (PDF 1.5+), which the free FPDI parser cannot read. */
    private function xrefStreamPdf(): string
    {
        $objs = ['<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>', '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] >>'];
        $pdf = "%PDF-1.5\n";
        $offsets = [];
        foreach ($objs as $i => $o) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1)." 0 obj\n{$o}\nendobj\n";
        }
        $xrefAt = strlen($pdf);
        $rows = pack('CNn', 0, 0, 65535);
        foreach ([...$offsets, $xrefAt] as $off) {
            $rows .= pack('CNn', 1, $off, 0);
        }

        return $pdf."4 0 obj\n<< /Type /XRef /Size 5 /W [1 4 2] /Root 1 0 R /Length ".strlen($rows)." >>\nstream\n{$rows}\nendstream\nendobj\nstartxref\n{$xrefAt}\n%%EOF\n";
    }

    private function leave(User $u, array $files): Leave
    {
        $leave = Leave::create(['user_id' => $u->id, 'type' => 'sick', 'start_date' => '2026-12-14', 'end_date' => '2026-12-15', 'status' => 'pending', 'days' => 2]);
        $att = [];
        foreach ($files as $i => [$name, $mime, $bytes]) {
            $path = "leave-proofs/{$leave->id}/{$i}-{$name}";
            if ($bytes !== null) {
                Storage::disk('local')->put($path, $bytes);
            }
            $att[] = ['path' => $path, 'name' => $name, 'mime' => $mime, 'size' => strlen((string) $bytes)];
        }
        $leave->update(['attachments' => $att]);

        return $leave->fresh();
    }

    public function test_letter_then_one_page_per_attachment_in_the_app_and_the_email(): void
    {
        $hr = User::factory()->create()->assignRole('HR Admin');
        $bala = User::factory()->create(['name' => 'Bala'])->assignRole('Employee');
        $twoPages = Pdf::loadHTML('<p>MC page one</p><div style="page-break-before: always">MC page two</div>')->output();

        $plain = $this->leave($bala, []);
        $letterPages = self::pages(LeaveFormPdf::make($plain));
        $this->assertSame(1, $letterPages); // the letter is one page
        $this->actingAs($hr)->get(route('leaves.form', $plain))->assertSee('data-print', false)->assertDontSee('print-with-attachments');

        $leave = $this->leave($bala, [
            ['photo.png', 'image/png', $this->png(600, 2400)],          // tall phone photo: fitted on one page
            ['mc.pdf', 'application/pdf', $twoPages],                  // its own 2 pages
            ['scan.pdf', 'application/pdf', $this->xrefStreamPdf()],   // unreadable by free FPDI: a name page
            ['gone.jpg', 'image/jpeg', null],                          // file missing on disk: a name page
        ]);
        $this->actingAs($hr)->get(route('leaves.form', $leave))->assertSee('Print with attachments (4)')->assertSee(route('leaves.form.pdf', $leave), false);

        $res = $this->actingAs($hr)->get(route('leaves.form.pdf', $leave))->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));
        $pdf = $res->getContent();
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertSame(1 + 1 + 2 + 1 + 1, self::pages($pdf));

        // The email after approval carries the same merged PDF.
        $this->assertSame(6, self::pages((string) LeaveUpdate::formPdf($leave)));

        // Download: the same PDF saved as a file, from the form, the leave list and My leave.
        $this->actingAs($hr)->get(route('leaves.form', $leave))->assertSee('Download PDF (with attachments)');
        $dl = $this->actingAs($hr)->get(route('leaves.form.pdf', [$leave, 'download' => 1]))->assertOk();
        $this->assertStringStartsWith('attachment; filename="Leave form - Bala - 14 Dec 2026.pdf"', (string) $dl->headers->get('Content-Disposition'));
        $this->assertSame(6, self::pages($dl->getContent()));
        $this->assertStringStartsWith('inline;', (string) $res->headers->get('Content-Disposition'));
        $this->actingAs($hr)->get(route('admin.leaves.index'))->assertSee(route('leaves.form.pdf', [$leave, 'download' => 1]), false);
        \App\Models\Setting::put('leave_requests_enabled', true);
        $this->actingAs($bala)->get(route('leaves.mine'))->assertSee(route('leaves.form.pdf', [$leave, 'download' => 1]), false);

        // Same rule as the form: the employee may open their own, others may not.
        $this->actingAs($bala)->get(route('leaves.form.pdf', $leave))->assertOk();
        $other = User::factory()->create()->assignRole('Employee');
        $this->actingAs($other)->get(route('leaves.form.pdf', $leave))->assertForbidden();
    }

    public function test_printed_pages_show_employee_id_dash_name(): void
    {
        $hr = User::factory()->create()->assignRole('HR Admin');
        $emp = User::factory()->create(['name' => 'Aisha', 'employee_id' => 'BM/001'])->assignRole('Employee');
        $leave = $this->leave($emp, []);
        $leave->update(['status' => 'approved']);

        $this->actingAs($hr)->get(route('leaves.form', $leave))->assertOk()
            ->assertSee('<title>Leave form · BM/001 - Aisha', false)->assertSee('BM/001 - Aisha, '); // applicant line + timeline
        $this->actingAs($hr)->get(route('leaves.form.pdf', [$leave, 'download' => 1]))->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="Leave form - BM-001 - Aisha - 14 Dec 2026.pdf"');
        $this->actingAs($hr)->get(route('admin.leave-board.year', ['year' => 2026, 'print' => 1]))->assertOk()->assertSee('<b>BM/001 - Aisha</b>', false);
    }
}
