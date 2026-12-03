<?php

namespace App\Presentation\Http\Controllers\Api\Admin;

use App\Business\Cache\CacheManager;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class CacheMetricsController extends Controller
{
    public function __construct(private readonly CacheManager $cache)
    {
    }

    public function show(Request $request)
    {
        return response()->json([
            'cache' => $this->cache->metrics(),
            'policy' => [
                'enabled' => config('rush_cache.enabled'),
                'l1' => config('rush_cache.l1.driver'),
                'l2' => config('rush_cache.l2_store'),
                'never_cache' => config('rush_cache.never_cache'),
                'ttl' => config('rush_cache.ttl'),
            ],
        ]);
    }
}
