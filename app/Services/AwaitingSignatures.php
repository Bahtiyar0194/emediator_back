<?php

namespace App\Services;

use App\Models\Agreement;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Что сейчас ждёт действия человека: для счётчиков меню кабинета и команды /sign бота.
 */
class AwaitingSignatures
{
    const STATUS_SIGNED = 13;

    /**
     * Документы, которые ждут подписи человека (сам или как представитель стороны),
     * от новых к старым: [['agreement_id', 'uuid', 'mode' => agreement|contract], ...].
     * Медиатор подписывает последним: пока стороны не подписали, документ в его список не попадает.
     */
    public function documents(int $userId): array
    {
        $contract = DB::table('mediation_contract_parties as p')
            ->join('mediation_contracts as c', 'c.mediation_contract_id', '=', 'p.mediation_contract_id')
            ->join('agreements as a', 'a.agreement_id', '=', 'c.agreement_id')
            ->whereRaw('COALESCE(p.representative_id, p.user_id) = ?', [$userId])
            ->whereNull('p.sigex_sign_id')
            ->where('c.status_type_id', '<>', self::STATUS_SIGNED)
            ->selectRaw("a.agreement_id, a.uuid, a.created_at, p.is_mediator, 'contract' as mode");

        $rows = DB::table('agreement_parties as p')
            ->join('agreements as a', 'a.agreement_id', '=', 'p.agreement_id')
            ->whereRaw('COALESCE(p.representative_id, p.user_id) = ?', [$userId])
            ->whereNull('p.sigex_sign_id')
            ->where('a.status_type_id', '<>', self::STATUS_SIGNED)
            ->selectRaw("a.agreement_id, a.uuid, a.created_at, p.is_mediator, 'agreement' as mode")
            ->unionAll($contract)
            ->get()
            ->unique(fn ($row) => $row->agreement_id . ':' . $row->mode)
            ->sortByDesc('created_at');

        $service = app(AgreementService::class);
        $documents = [];

        foreach ($rows as $row) {
            if ((int) $row->is_mediator === 1 && $service->mediatorMustWait($userId, Agreement::find($row->agreement_id), $row->mode)) {
                continue;
            }

            $documents[] = ['agreement_id' => (int) $row->agreement_id, 'uuid' => $row->uuid, 'mode' => $row->mode];
        }

        return $documents;
    }

    /**
     * В профиле есть дело: подписать договор присоединения, исправить возвращённую заявку
     * или дособрать каталог, на который человек уже дал согласие. Сам отказ от каталога — не дело.
     */
    public function profileNeedsAction(User $user): bool
    {
        if (JoiningContracts::enabled() && app(JoiningContracts::class)->isRequired($user)) {
            return true;
        }

        $application = DB::table('mediator_applications')->where('user_id', $user->user_id)->orderByDesc('id')->value('status');

        if ($application === MediatorApplications::RETURNED) {
            return true;
        }

        $catalog = app(MediatorCatalog::class)->forProfile($user);

        // «active» — блокировка администратором: сам медиатор её не исправит
        return $catalog && $catalog['visible'] && !$catalog['listed']
            && array_diff($catalog['missing'], ['consent', 'active']) !== [];
    }
}
