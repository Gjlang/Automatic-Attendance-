<?php

namespace App\Http\Controllers;

use App\Services\HealthService;
use Illuminate\Http\Request;

/** GET /health: 200 when everything is fine, 503 when a dependency fails. Which check failed: signed-in admins only. */
class HealthController extends Controller
{
    public function __invoke(Request $request, HealthService $health)
    {
        $result = $health->check();
        $body = $request->user()?->can('manage-settings') ? $result : ['status' => $result['status']];

        return response()->json($body, $result['status'] === 'ok' ? 200 : 503);
    }
}
