<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use App\Services\AgreementService;

/**
 * Снимок данных стороны соглашения (ФИО, ИИН, телефон, адрес) на момент его сохранения —
 * как у сторон договора медиации (party_snapshot в mediation_contract_parties).
 *
 * Раньше соглашение читало данные стороны из текущего профиля пользователя, а профиль
 * перезаписывал любой, кто вводил этот ИИН в своё соглашение. Так можно было подменить
 * телефон стороны и открыть её документ по своим 4 цифрам. Теперь документ проверяется
 * и показывается по данным, сохранённым вместе с ним.
 *
 * У медиатора снимка нет: его данные — из профиля и записи медиатора, как и раньше.
 */
class AddPartySnapshotToAgreementPartiesTable extends Migration
{
    public function up()
    {
        Schema::table('agreement_parties', function (Blueprint $table) {
            $table->longText('party_snapshot')->nullable()->after('attorney_data');
        });

        // Существующие соглашения: фиксируем данные сторон на текущий момент
        $service = app(AgreementService::class);

        DB::table('agreement_parties')
            ->whereNull('party_snapshot')
            ->where('is_mediator', 0)
            ->orderBy('id')
            ->chunkById(200, function ($parties) use ($service) {
                foreach ($parties as $party) {
                    DB::table('agreement_parties')
                        ->where('id', $party->id)
                        ->update([
                            'party_snapshot' => $service->make_contract_party_snapshot($party->user_id, false),
                        ]);
                }
            });
    }

    public function down()
    {
        Schema::table('agreement_parties', function (Blueprint $table) {
            $table->dropColumn('party_snapshot');
        });
    }
}
