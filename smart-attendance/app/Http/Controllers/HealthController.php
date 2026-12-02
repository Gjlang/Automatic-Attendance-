<?php

namespace App\Http\Controllers;

use App\Services\HealthService;

/** GET /health: 200 when everything is fine, 503 when a dependency fails. No secrets or versions. */
class HealthController extends Controller
{
    public function __invoke(HealthService $health)
    {
        $result = $health->check();

        return response()->json($result, $result['status'] === 'ok' ? 200 : 503);
    }
}
