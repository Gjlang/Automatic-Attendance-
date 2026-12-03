<?php

return [
    // Most assets one user may hold (pending + approved) on any single day.
    'max_items_per_user' => (int) env('MAX_ITEMS_PER_USER', 3),
];
