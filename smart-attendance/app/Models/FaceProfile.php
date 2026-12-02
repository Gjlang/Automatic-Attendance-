<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A face template. The embedding is encrypted at rest and hidden from arrays/JSON:
 * it is only ever read by the FaceVerifier, never shown, logged or exported.
 */
class FaceProfile extends Model
{
    protected $guarded = [];

    protected $hidden = ['embedding_encrypted', 'registration_photo_path'];

    protected function casts(): array
    {
        return [
            'embedding_encrypted' => 'encrypted:array',
            'quality' => 'float',
            'replaced_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    /** The profile used for matching: not replaced, not deleted. */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('replaced_at')->whereNull('deleted_at');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
