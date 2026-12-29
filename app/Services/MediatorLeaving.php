<?php

namespace App\Services;

use App\Models\Language;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Медиатор сам завершает деятельность на платформе — отказ от договора присоединения
 * через личный кабинет (пункт 10.2). Последствия — пункт 10.4:
 *   — роль медиатора снимается, запись медиатора отключается (его нельзя выбрать в новых документах);
 *   — профиль убирается из каталога;
 *   — у подписанного договора присоединения отмечается дата прекращения.
 * Начатые документы с подписанным договором медиации можно довести до конца (как при снятии роли
 * администратором), подписанные остаются доступны. Вернуться — новой заявкой и новым договором.
 */
class MediatorLeaving
{
    const STATUS_DISABLED = 2;
    const AGREEMENT_SIGNED = 13;

    /** Для кабинета: можно ли завершить и незавершённые документы, где человек — медиатор */
    public function forProfile(User $user, Language $language): ?array
    {
        if (!$this->canLeave($user)) {
            return null;
        }

        return ['unfinished' => $this->unfinished($user, $language)];
    }

    /** @return string|null ключ перевода ошибки */
    public function leave(User $user): ?string
    {
        if (!$this->canLeave($user)) {
            return 'mediator.leave_not_allowed';
        }

        DB::transaction(function () use ($user) {
            $userId = (int) $user->user_id;

            DB::table('users_roles')->where('user_id', $userId)
                ->where('role_type_id', MediatorApplications::ROLE_MEDIATOR)->delete();

            // Без роли человек не войдёт: остаётся обычным пользователем
            if (!DB::table('users_roles')->where('user_id', $userId)->exists()) {
                DB::table('users_roles')->insert([
                    'user_id' => $userId, 'role_type_id' => MediatorApplications::ROLE_USER,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            if ((int) $user->current_role_id === MediatorApplications::ROLE_MEDIATOR) {
                $user->current_role_id = DB::table('users_roles')->where('user_id', $userId)
                    ->orderByRaw('role_type_id = ? desc', [MediatorApplications::ROLE_USER])
                    ->orderBy('role_type_id')->value('role_type_id');
                $user->save();
            }

            DB::table('mediators')->where('user_id', $userId)->update([
                'status_type_id' => self::STATUS_DISABLED,
                'catalog_visible' => false,
                'catalog_consent_at' => null,
                'updated_at' => now(),
            ]);

            DB::table('joining_contracts')->where('user_id', $userId)
                ->whereNotNull('signed_at')->whereNull('terminated_at')
                ->update(['terminated_at' => now()]);

            // Напоминания о договоре и приглашение в каталог больше не нужны
            DB::table('user_notifications')->where('user_id', $userId)
                ->where(fn ($q) => $q->where('type', 'like', 'contract\\_%')->orWhere('type', 'catalog_invite'))
                ->whereNull('read_at')->update(['read_at' => now()]);

            app(UserNotifier::class)->mediatorLeft($userId, $this->teamIds($userId));
        });

        app(MediatorCatalog::class)->forget();

        return null;
    }

    // Действующий медиатор, но не сам оператор (ИП): договора с собой у него нет
    private function canLeave(User $user): bool
    {
        if (!$user->hasRole('mediator')) {
            return false;
        }

        $operatorIin = JoiningContracts::operatorIin();

        return !$operatorIin || (string) $user->iin !== $operatorIin;
    }

    /**
     * Документы, где человек — медиатор и что-то ещё не подписано всеми:
     * соглашение или договор медиации.
     */
    private function unfinished(User $user, Language $language): array
    {
        $userId = (int) $user->user_id;

        return DB::table('agreements as a')
            ->leftJoin('mediation_contracts as mc', 'mc.agreement_id', '=', 'a.agreement_id')
            ->leftJoin('custom_agreement_templates as t', 't.template_id', '=', 'a.custom_template_id')
            ->leftJoin('types_of_agreements_lang as tl', function ($join) use ($language) {
                $join->on('tl.agreement_type_id', '=', 'a.agreement_type_id')->where('tl.lang_id', '=', $language->lang_id);
            })
            ->where(function ($q) use ($userId) {
                $q->whereExists(function ($s) use ($userId) {
                    $s->select(DB::raw(1))->from('agreement_parties as p')
                        ->whereColumn('p.agreement_id', 'a.agreement_id')
                        ->where('p.user_id', $userId)->where('p.is_mediator', 1);
                })->orWhereExists(function ($s) use ($userId) {
                    $s->select(DB::raw(1))->from('mediation_contract_parties as cp')
                        ->whereColumn('cp.mediation_contract_id', 'mc.mediation_contract_id')
                        ->where('cp.user_id', $userId)->where('cp.is_mediator', 1);
                });
            })
            ->where(function ($q) {
                $q->where('a.status_type_id', '<>', self::AGREEMENT_SIGNED)
                    ->orWhere(function ($c) {
                        $c->whereNotNull('mc.mediation_contract_id')->where('mc.status_type_id', '<>', self::AGREEMENT_SIGNED);
                    });
            })
            ->orderByDesc('a.created_at')
            ->get(['a.uuid', 'a.created_at', 't.template_name', 'tl.agreement_type_name'])
            ->unique('uuid')
            ->map(fn ($row) => [
                'uuid' => $row->uuid,
                'title' => $row->template_name ?: $row->agreement_type_name,
                'created_at' => $row->created_at,
            ])
            ->values()
            ->all();
    }

    // Кому сообщить: владелец и главные администраторы
    private function teamIds(int $except): array
    {
        return DB::table('users_roles as r')
            ->join('users as u', 'u.user_id', '=', 'r.user_id')
            ->whereIn('r.role_type_id', [1, 5])
            ->where('u.status_type_id', 1)
            ->where('u.user_id', '<>', $except)
            ->distinct()->pluck('u.user_id')->map(fn ($id) => (int) $id)->all();
    }
}
