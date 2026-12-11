<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

/**
 * Пакеты подписей медиаторов: журнал операций.
 *
 * Одна подпись — один заключённый документ (соглашение вместе с договором медиации).
 * Баланс — сумма amount по пользователю:
 *   welcome  +3  бесплатные подписи при старте (один раз)
 *   purchase +N  оплаченный пакет (начисляет администратор)
 *   grant    +N  подарок / бонус от администратора
 *   reserve  −1  резерв при создании соглашения (израсходована, когда все подписали)
 *   release  +1  возврат резерва за соглашение, которое так и не подписали
 *   adjust   ±N  исправление администратором
 */
class CreateSignatureTransactionsTable extends Migration
{
    // Бесплатных подписей при старте
    const WELCOME = 3;

    public function up()
    {
        Schema::create('signature_transactions', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('user_id')->unsigned();
            $table->foreign('user_id')->references('user_id')->on('users')->onDelete('cascade');
            $table->string('type', 20);
            $table->integer('amount');
            $table->integer('agreement_id')->unsigned()->nullable();
            $table->foreign('agreement_id')->references('agreement_id')->on('agreements')->onDelete('set null');
            // Резерв, по которому сделан возврат (release)
            $table->integer('released_id')->unsigned()->nullable();
            $table->string('comment', 255)->nullable();
            $table->integer('created_by')->unsigned()->nullable();
            $table->timestamps();

            $table->index(['user_id', 'type']);
            $table->index('agreement_id');
        });

        // Текущие медиаторы (кроме администраторов — у них бесплатно) получают стартовые подписи
        $mediators = DB::table('users_roles as r')
            ->join('types_of_user_roles as t', 't.role_type_id', '=', 'r.role_type_id')
            ->where('t.role_type_slug', 'mediator')
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('users_roles as ar')
                    ->join('types_of_user_roles as at', 'at.role_type_id', '=', 'ar.role_type_id')
                    ->whereColumn('ar.user_id', 'r.user_id')
                    ->whereIn('at.role_type_slug', ['super_admin', 'admin']);
            })
            ->distinct()
            ->pluck('r.user_id');

        $now = now();

        foreach ($mediators as $userId) {
            DB::table('signature_transactions')->insert([
                'user_id' => $userId,
                'type' => 'welcome',
                'amount' => self::WELCOME,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down()
    {
        Schema::dropIfExists('signature_transactions');
    }
}
