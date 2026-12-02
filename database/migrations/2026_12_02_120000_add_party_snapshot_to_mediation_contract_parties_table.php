<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use App\Services\AgreementService;

/**
 * Снимок данных стороны договора медиации на момент его создания
 * (ФИО, ИИН, данные стороны, для медиатора — сведения об ассоциации и сертификате).
 * Нужен, чтобы перегенерация PDF договора (например, после очередной подписи)
 * не подтягивала данные, изменённые позже в профиле пользователя.
 */
class AddPartySnapshotToMediationContractPartiesTable extends Migration
{
    public function up()
    {
        Schema::table('mediation_contract_parties', function (Blueprint $table) {
            $table->longText('party_snapshot')->nullable()->after('attorney_data');
        });

        // Существующие договоры: фиксируем данные сторон на текущий момент
        $service = app(AgreementService::class);

        DB::table('mediation_contract_parties')
            ->whereNull('party_snapshot')
            ->orderBy('id')
            ->chunkById(200, function ($parties) use ($service) {
                foreach ($parties as $party) {
                    DB::table('mediation_contract_parties')
                        ->where('id', $party->id)
                        ->update([
                            'party_snapshot' => $service->make_contract_party_snapshot($party->user_id, (int) $party->is_mediator === 1),
                        ]);
                }
            });
    }

    public function down()
    {
        Schema::table('mediation_contract_parties', function (Blueprint $table) {
            $table->dropColumn('party_snapshot');
        });
    }
}
