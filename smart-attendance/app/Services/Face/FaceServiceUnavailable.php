<?php

namespace App\Services\Face;

use RuntimeException;

/** The face service is down, too slow or misconfigured. Callers turn this into "pending", never "rejected". */
class FaceServiceUnavailable extends RuntimeException {}
