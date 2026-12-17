<?php

namespace App\Presentation\Http\Controllers\Api\App;

use App\Business\Support\AppVersionSettings;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

class AppVersionController extends Controller
{
    /** Public: version rules and store links for one app (customer | driver). */
    public function show(string $app): JsonResponse
    {
        abort_unless(in_array($app, AppVersionSettings::APPS, true), 404);

        return response()->json(['app_version' => AppVersionSettings::get($app)]);
    }
}
