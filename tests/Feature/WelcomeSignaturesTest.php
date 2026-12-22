<?php

namespace Tests\Feature;

use App\Services\SignatureBalance;
use Illuminate\Support\Facades\DB;
use Tests\DatabaseTestCase;

class WelcomeSignaturesTest extends DatabaseTestCase
{
    private function runTopUp(): void
    {
        $migration = require database_path('migrations/2026_12_22_100000_top_up_welcome_signatures.php');
        $migration->up();
    }

    private function withWelcome($user, int $amount)
    {
        DB::table('signature_transactions')->insert([
            'user_id' => $user->user_id, 'type' => 'welcome', 'amount' => $amount,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $user;
    }

    // Получившим 3 стартовые подписи доначисляется разница до 5, один раз
    public function test_existing_mediators_get_the_difference_once()
    {
        $this->assertSame(5, SignatureBalance::WELCOME);

        $old = $this->createMediator(3);
        $spent = $this->withWelcome($this->createUser(self::USER, [3, 4]), 3);
        DB::table('signature_transactions')->insert([
            'user_id' => $spent->user_id, 'type' => 'spend', 'amount' => -2,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $none = $this->createUser(self::SECOND, [3, 4]);

        $this->runTopUp();
        $this->runTopUp();

        $balance = app(SignatureBalance::class);
        $this->assertSame(5, $balance->balance($old->user_id));
        $this->assertSame(3, $balance->balance($spent->user_id));
        $this->assertSame(0, $balance->balance($none->user_id));
        $this->assertSame(2, DB::table('signature_transactions')->where('type', 'welcome')->where('amount', 2)->count());

        // Режим «стартовых» подписей сохраняется: это не покупка и не подарок
        $this->assertFalse($balance->hasTopUps($old->user_id));
    }
}
