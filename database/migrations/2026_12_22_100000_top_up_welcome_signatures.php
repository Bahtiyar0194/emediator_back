<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Стартовых подписей стало 5 вместо 3. Тем, кто уже получил стартовые подписи,
 * доначисляем разницу отдельной строкой welcome — так в истории видно доначисление,
 * а «стартовый» режим (нет покупок и подарков) не меняется.
 * Повторный запуск ничего не добавит: считаем, сколько welcome уже начислено.
 */
return new class extends Migration
{
    const WELCOME = 5;

    public function up()
    {
        $given = DB::table('signature_transactions')
            ->where('type', 'welcome')
            ->groupBy('user_id')
            ->select('user_id', DB::raw('SUM(amount) as total'))
            ->pluck('total', 'user_id');

        $now = now();

        foreach ($given as $userId => $total) {
            $missing = self::WELCOME - (int) $total;

            if ($missing > 0) {
                DB::table('signature_transactions')->insert([
                    'user_id' => $userId,
                    'type' => 'welcome',
                    'amount' => $missing,
                    'comment' => 'Доначисление: стартовых подписей теперь ' . self::WELCOME,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down()
    {
        // Подписи могли быть уже израсходованы — назад не списываем
    }
};
