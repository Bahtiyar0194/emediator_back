<?php

namespace App\Services;

use App\Models\Agreement;
use App\Models\MediationContract;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Уведомления в кабинете («колокольчик»), таблица user_notifications.
 *
 * Получатели — все участники соглашения: инициатор, стороны соглашения и договора
 * медиации, их представители и медиатор. Тот, кто совершил действие, уведомления не получает.
 * Сбой здесь не мешает сохранению и подписанию: ошибка пишется в лог.
 */
class UserNotifier
{
    const KEEP_DAYS = 90;

    // Документ создан или изменён инициатором
    public function documentSaved(Agreement $agreement, int $actorId, bool $created): void
    {
        $this->safely($agreement, function () use ($agreement, $actorId, $created) {
            $type = $created ? 'created' : 'updated';
            $rows = [];

            foreach ($this->participants($agreement, [$actorId]) as $userId) {
                $rows[] = $this->row($userId, $type, $agreement, null, $actorId);
            }

            $this->insert($rows);
        });
    }

    /**
     * Новые подписи документа ($mode — agreement или contract).
     * $signerIds — кто подписал сейчас (сторона или её представитель).
     *
     * Документ подписан всеми — «подписан всеми сторонами»; осталась только подпись
     * медиатора — ему «ваша очередь», остальным — «новая подпись».
     */
    public function documentSigned(Agreement $agreement, string $mode, array $signerIds): void
    {
        $signerIds = array_values(array_unique(array_filter(array_map('intval', $signerIds))));

        if (!$signerIds) {
            return;
        }

        $this->safely($agreement, function () use ($agreement, $mode, $signerIds) {
            $document = $mode === 'agreement'
                ? Agreement::find($agreement->agreement_id)
                : MediationContract::where('agreement_id', $agreement->agreement_id)->first();

            if (!$document) {
                return;
            }

            $completed = (int) $document->status_type_id === 13;
            $turn = $completed ? null : app(MediatorNotifier::class)->turnSigner($agreement, $mode);
            $actorId = $signerIds[0];
            $rows = [];

            foreach ($this->participants($agreement, $signerIds) as $userId) {
                $type = $completed ? 'completed' : ($turn === $userId ? 'your_turn' : 'signed');
                $rows[] = $this->row($userId, $type, $agreement, $mode, $actorId);
            }

            $this->insert($rows);
        });
    }

    // Договор присоединения: contract_notice — подпишите, contract_reminder — срок близко,
    // contract_overdue — срок прошёл. Когда — решает JoiningContractNotices
    public function joiningContract(int $userId, string $type): void
    {
        $this->insert([['user_id' => $userId, 'type' => $type, 'created_at' => now()]]);
    }

    // Всё для каталога готово, осталось дать согласие в профиле. Когда — решает MediatorCatalog::invite
    public function catalogInvite(int $userId): void
    {
        $this->insert([['user_id' => $userId, 'type' => 'catalog_invite', 'created_at' => now()]]);
    }

    // Медиатор завершил деятельность — владельцу и главным администраторам
    public function mediatorLeft(int $mediatorId, array $recipientIds): void
    {
        $this->insert(array_map(fn ($id) => [
            'user_id' => $id, 'type' => 'mediator_left', 'actor_id' => $mediatorId, 'created_at' => now(),
        ], $recipientIds));
    }

    // Договор подписан — уведомления о нём прочитаны
    public function markJoiningContractRead(int $userId): void
    {
        DB::table('user_notifications')->where('user_id', $userId)->whereNull('agreement_id')
            ->where('type', 'like', 'contract\\_%')
            ->whereNull('read_at')->update(['read_at' => now()]);
    }

    // Согласие на каталог дано — приглашение прочитано
    public function markCatalogInviteRead(int $userId): void
    {
        DB::table('user_notifications')->where('user_id', $userId)->where('type', 'catalog_invite')
            ->whereNull('read_at')->update(['read_at' => now()]);
    }

    // Человек открыл документ — его уведомления по нему прочитаны
    public function markAgreementRead(int $userId, int $agreementId): void
    {
        DB::table('user_notifications')
            ->where('user_id', $userId)
            ->where('agreement_id', $agreementId)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);
    }

    public function prune(): int
    {
        return DB::table('user_notifications')
            ->where('created_at', '<', now()->subDays(self::KEEP_DAYS))
            ->delete();
    }

    /**
     * user_id всех участников соглашения, кроме $except.
     */
    private function participants(Agreement $agreement, array $except): array
    {
        $ids = collect([(int) $agreement->initiator_id]);

        $parties = DB::table('agreement_parties')
            ->where('agreement_id', $agreement->agreement_id)
            ->get(['user_id', 'representative_id']);

        $contractParties = DB::table('mediation_contract_parties')
            ->join('mediation_contracts', 'mediation_contracts.mediation_contract_id', '=', 'mediation_contract_parties.mediation_contract_id')
            ->where('mediation_contracts.agreement_id', $agreement->agreement_id)
            ->get(['mediation_contract_parties.user_id', 'mediation_contract_parties.representative_id']);

        foreach ($parties->concat($contractParties) as $party) {
            $ids->push((int) $party->user_id, (int) $party->representative_id);
        }

        $except = array_map('intval', $except);

        return $ids
            ->filter(fn ($id) => $id > 0 && !in_array($id, $except, true))
            ->unique()
            ->values()
            ->all();
    }

    private function row(int $userId, string $type, Agreement $agreement, ?string $document, ?int $actorId): array
    {
        return [
            'user_id' => $userId,
            'type' => $type,
            'agreement_id' => $agreement->agreement_id,
            'document' => $document,
            'actor_id' => $actorId,
            'created_at' => now(),
        ];
    }

    private function insert(array $rows): void
    {
        if ($rows) {
            DB::table('user_notifications')->insert($rows);
        }
    }

    private function safely(Agreement $agreement, callable $callback): void
    {
        try {
            $callback();
        } catch (\Throwable $e) {
            Log::warning('User notification failed: ' . $e->getMessage(), ['agreement' => $agreement->agreement_id]);
        }
    }
}
