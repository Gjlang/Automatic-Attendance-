<?php

namespace App\Services\Liveness;

use RuntimeException;

/** Liveness service down, too slow or misconfigured: the scan becomes pending, never rejected. */
class LivenessServiceUnavailable extends RuntimeException {}
