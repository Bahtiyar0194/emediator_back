<?php

use App\Services\AgreementService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Снимок данных медиатора в уже созданных соглашениях (новые сохраняются сразу с ним).
 *
 * Если договор медиации создан тем же сохранением, что и соглашение, берём снимок из него:
 * он ближе к тому, что видели подписавшие. Подписанный договор правку соглашения переживает
 * и бывает старше — тогда в соглашении были данные на момент правки, берём текущие.
 * Записи медиатора уже нет (раньше её удаляли вместе с ролью) — остаётся только договор.
 */
class AddMediatorSnapshotToAgreementParties extends Migration
{
    public function up()
    {
        $service = app(AgreementService::class);

        DB::table('agreement_parties')
            ->whereNull('party_snapshot')
            ->where('is_mediator', 1)
            ->orderBy('id')
            ->chunkById(200, function ($parties) use ($service) {
                foreach ($parties as $party) {
                    $contractParty = DB::table('mediation_contract_parties as cp')
                        ->join('mediation_contracts as c', 'c.mediation_contract_id', '=', 'cp.mediation_contract_id')
                        ->where('c.agreement_id', $party->agreement_id)
                        ->where('cp.is_mediator', 1)
                        ->where('cp.user_id', $party->user_id)
                        ->whereNotNull('cp.party_snapshot')
                        ->orderByDesc('cp.id')
                        ->select('cp.party_snapshot', 'cp.created_at')
                        ->first();

                    $fromContract = $contractParty && (
                        $contractParty->created_at >= $party->created_at
                        || !DB::table('mediators')->where('user_id', $party->user_id)->exists()
                    );

                    DB::table('agreement_parties')
                        ->where('id', $party->id)
                        ->update([
                            'party_snapshot' => $fromContract
                                ? $contractParty->party_snapshot
                                : $service->make_contract_party_snapshot($party->user_id, true),
                        ]);
                }
            });
    }

    public function down()
    {
        DB::table('agreement_parties')->where('is_mediator', 1)->update(['party_snapshot' => null]);
    }
}
