<?php

return [
    /*
    | H3 resolution for driver/order proximity.
    | 7 ? 1.2km edge, 8 ? 460m, 9 ? 174m
    */
    'resolution' => (int) env('H3_RESOLUTION', 8),

    /*
    | Ring size (k) around the order pickup cell.
    | k=2 at res 8 ? ~1�2 km neighborhood.
    */
    'ring_k' => (int) env('H3_RING_K', 2),

    /*
    | Drivers get orders whose pickup is at most this far (straight line).
    | The hex rings grow to cover it, whatever ring_k says.
    */
    'radius_meters' => (int) env('H3_RADIUS_METERS', 5000),
];
