<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class HealthController extends Controller
{
    // GET /api/health
    //
    // For an uptime monitor (e.g. UptimeRobot) to ping every few minutes. Unlike
    // Laravel's built-in /up, this also runs one trivial query, so it:
    //   - keeps a free managed database from being powered off as "unused"
    //   - turns the monitor red when the database is unreachable
    // It reveals nothing beyond ok / not ok.
    public function __invoke()
    {
        try {
            DB::select('select 1');

            return response()->json(['status' => 'ok']);
        } catch (\Throwable $e) {
            Log::error('Health check: database unreachable', ['error' => $e->getMessage()]);

            return response()->json(['status' => 'database_unavailable'], 503);
        }
    }
}
