<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;

/** Read-only audit log viewer. There are deliberately no update or delete actions. */
class AuditLogController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user()->can('export-logs'), 403);

        $filters = $request->validate([
            'actor_id' => ['nullable', 'integer'],
            'action' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $logs = AuditLog::with('actor')
            ->when($filters['actor_id'] ?? null, fn ($q, $id) => $q->where('actor_id', $id))
            ->when($filters['action'] ?? null, fn ($q, $a) => $q->where('action', 'like', "%{$a}%"))
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '>=', $d))
            ->when($filters['to'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '<=', $d))
            ->latest('id')
            ->paginate(50)
            ->withQueryString();

        ActivityLogger::access('audit_log', null, 'viewed');

        return view('admin.audit-logs', [
            'logs' => $logs,
            'actors' => User::whereIn('id', AuditLog::whereNotNull('actor_id')->select('actor_id'))->orderBy('name')->get(['id', 'name']),
        ]);
    }
}
