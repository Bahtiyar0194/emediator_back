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
 * Подключившим бота — копия в Telegram (TelegramNotifier), открытому кабинету — сигнал (RealtimeNotifier).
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

            // Соглашение подписано всеми — подписавшим за стороны: «подписано, оцените медиатора».
            // Им же, если последним подписал кто-то из них: иначе просьба оценить потеряется
            $raters = $completed && $mode === 'agreement' ? app(MediatorRatings::class)->open((int) $agreement->agreement_id) : [];

            foreach ($this->participants($agreement, $signerIds) as $userId) {
                $type = $completed ? (in_array($userId, $raters, true) ? 'completed_rate' : 'completed') : ($turn === $userId ? 'your_turn' : 'signed');
                $rows[] = $this->row($userId, $type, $agreement, $mode, $actorId);
            }

            foreach (array_intersect($signerIds, $raters) as $userId) {
                $rows[] = $this->row($userId, 'completed_rate', $agreement, $mode, $actorId);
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

    // Новая заявка медиатора — владельцу и главным администраторам (они её проверяют)
    public function applicationNew(int $applicantId): void
    {
        $this->toTeam('application_new', $applicantId);
    }

    // Решение по заявке: application_approved, application_returned, application_rejected
    public function applicationDecision(int $userId, string $type): void
    {
        $this->insert([['user_id' => $userId, 'type' => $type, 'created_at' => now()]]);
    }

    // Новый заказ подписей — тем, кто подтверждает оплату
    public function orderNew(int $buyerId): void
    {
        $this->toTeam('order_new', $buyerId);
    }

    // Заказ одобрен или отменён администратором: order_paid, order_cancelled
    public function orderDecision(int $userId, string $type): void
    {
        $this->insert([['user_id' => $userId, 'type' => $type, 'created_at' => now()]]);
    }

    // Владелец и главные администраторы, кроме $except
    public function teamIds(int $except): array
    {
        return DB::table('users_roles as r')
            ->join('users as u', 'u.user_id', '=', 'r.user_id')
            ->whereIn('r.role_type_id', [1, 5])
            ->where('u.status_type_id', 1)
            ->where('u.user_id', '<>', $except)
            ->distinct()->pluck('u.user_id')->map(fn ($id) => (int) $id)->all();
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

    private function toTeam(string $type, int $actorId): void
    {
        try {
            $this->insert(array_map(fn ($id) => [
                'user_id' => $id, 'type' => $type, 'actor_id' => $actorId, 'created_at' => now(),
            ], $this->teamIds($actorId)));
        } catch (\Throwable $e) {
            Log::warning('User notification failed: ' . $e->getMessage(), ['type' => $type]);
        }
    }

    private function insert(array $rows): void
    {
        if ($rows) {
            DB::table('user_notifications')->insert($rows);
            app(TelegramNotifier::class)->queue($rows);
            app(EmailNotifier::class)->queue($rows);
            app(RealtimeNotifier::class)->notify(array_column($rows, 'user_id'));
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
