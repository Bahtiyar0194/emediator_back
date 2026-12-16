<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\DB;

// Для monitor:site — API отвечает и база доступна. Никаких сведений о системе не отдаём
class HealthController extends Controller
{
    public function show()
    {
        DB::select('select 1');

        return response()->json(['status' => 'ok']);
    }
}
