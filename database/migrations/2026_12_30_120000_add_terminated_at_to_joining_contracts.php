<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Когда договор присоединения прекращён: медиатор завершил деятельность (пункт 10.2)
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('joining_contracts', function (Blueprint $table) {
            $table->timestamp('terminated_at')->nullable()->after('signed_at');
        });
    }

    public function down(): void
    {
        Schema::table('joining_contracts', function (Blueprint $table) {
            $table->dropColumn('terminated_at');
        });
    }
};
