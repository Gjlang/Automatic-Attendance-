<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Public or company holiday. department_id null = whole company. */
class Holiday extends Model
{
    use HasFactory;

    protected $guarded = [];

    /** Leave on a holiday's date (old and new date when it moves) is counted again: holidays are not leave days. */
    protected static function booted(): void
    {
        $recount = fn (Holiday $h) => app(\App\Services\LeaveService::class)->recountDays(array_filter([$h->date, $h->getOriginal('date')]));
        static::saved($recount);
        static::deleted($recount);
    }

    protected function casts(): array
    {
        return ['date' => 'date'];
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
