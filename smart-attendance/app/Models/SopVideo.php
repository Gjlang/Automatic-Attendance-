<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/**
 * An SOP video on the private disk (storage/app/private/sop/<random>.mp4), managed in Admin > Leave > SOP videos and
 * shown in order on the SOP videos page to signed-in staff only.
 */
class SopVideo extends Model
{
    public const DISK = 'local';

    /** R13 shipped two fixed files; they become ordinary rows the first time an SOP page opens. */
    public const LEGACY = ['sop/sop-1.mp4' => 'SOP video 1', 'sop/sop-2.mp4' => 'SOP video 2'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'plays_on_iphone' => 'boolean', 'size' => 'integer', 'sort_order' => 'integer'];
    }

    public function fileExists(): bool
    {
        return Storage::disk(self::DISK)->exists($this->path);
    }

    /** Active videos in order whose file is really there (a missing file is left out, never a broken player). */
    public static function playable()
    {
        self::adoptLegacy();

        return self::where('active', true)->orderBy('sort_order')->orderBy('id')->get()->filter->fileExists()->values();
    }

    /** Registers the R13 files once (by path), so nothing uploaded before R14 is lost. */
    public static function adoptLegacy(): void
    {
        foreach (self::LEGACY as $path => $title) {
            if (Storage::disk(self::DISK)->exists($path) && ! self::where('path', $path)->exists()) {
                self::create(['title' => $title, 'path' => $path, 'original_name' => basename($path),
                    'size' => Storage::disk(self::DISK)->size($path), 'sort_order' => (int) self::max('sort_order') + 1, 'active' => true]);
            }
        }
    }
}
