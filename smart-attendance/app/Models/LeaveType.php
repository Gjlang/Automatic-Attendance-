<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * HR-managed leave types. While the table is empty the built-in Leave::TYPES are used,
 * so nothing changes until HR adds the first type (which also copies the built-ins in).
 */
class LeaveType extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    /** key => label of the types that can be chosen for new leave. */
    public static function choices(): array
    {
        $types = static::where('active', true)->orderBy('name')->pluck('name', 'key')->all();

        return $types ?: static::builtIn();
    }

    /** key => label of every type, for showing existing leave records. */
    public static function labels(): array
    {
        return static::pluck('name', 'key')->all() + static::builtIn();
    }

    public static function builtIn(): array
    {
        // Names as printed on the paper leave form.
        $names = ['annual' => 'Annual Leave', 'emergency' => 'Emergency Leave (AL)', 'sick' => 'Medical Leave', 'unpaid' => 'Unpaid Leave',
            'medical_unpaid' => 'Medical Leave (Unpaid)', 'emergency_unpaid' => 'Emergency Leave (Unpaid)', 'other' => 'Other'];

        return collect(Leave::TYPES)->mapWithKeys(fn ($t) => [$t => $names[$t] ?? ucfirst($t)])->all();
    }
}
