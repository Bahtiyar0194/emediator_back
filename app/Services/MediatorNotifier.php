<?php

namespace App\Services;

use App\Mail\MediatorSignTurn;
use App\Models\Agreement;
use App\Models\MediationContract;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Письмо медиатору, когда все стороны документа подписали и осталась его подпись
 * (медиатор подписывает последним — AgreementService::mediatorMustWait).
 *
 * Письмо уходит один раз на документ; через сутки — одно напоминание
 * (команда notifications:mediator-reminders). Сбой почты не мешает подписанию:
 * ошибка пишется в лог.
 *
 * Письма включаются настройкой mail.notifications (MAIL_NOTIFICATIONS), медиатор выключает их в профиле;
 * выключены — ничего не отправляется и не копится, после включения старые письма не уйдут.
 */
class MediatorNotifier
{
    const REMIND_AFTER_HOURS = 24;

    /**
     * Проверить документ после новой подписи и при необходимости отправить письмо.
     * $type — agreement или contract.
     */
    public function notifyIfMediatorTurn(Agreement $agreement, string $type): void
    {
        if (!EmailNotifier::enabled()) {
            return;
        }

        try {
            $context = $this->context($agreement, $type);

            if (!$context) {
                return;
            }

            $now = now();

            // Уникальный индекс: два параллельных запроса не отправят два письма
            $inserted = DB::table('mediator_notifications')->insertOrIgnore([
                'document_type' => $type,
                'document_id' => $context['document_id'],
                'user_id' => $context['signer_id'],
                'sent_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($inserted) {
                $this->send($agreement, $type, $context, false);
            }
        } catch (\Throwable $e) {
            Log::warning('Mediator notification failed: ' . $e->getMessage(), ['agreement' => $agreement->agreement_id, 'type' => $type]);
        }
    }

    // Напоминания: письмо ушло больше суток назад, медиатор всё ещё не подписал
    public function sendReminders(): int
    {
        // Почта выключена — закрываем ожидающие напоминания, чтобы после включения они не ушли разом
        if (!EmailNotifier::enabled()) {
            DB::table('mediator_notifications')->whereNull('reminded_at')->update(['reminded_at' => now(), 'updated_at' => now()]);

            return 0;
        }

        $rows = DB::table('mediator_notifications')
            ->whereNull('reminded_at')
            ->where('sent_at', '<=', now()->subHours(self::REMIND_AFTER_HOURS))
            ->limit(200)
            ->get();

        $sent = 0;

        foreach ($rows as $row) {
            // Отмечаем сразу: напоминание одно, даже если документ уже подписан или письмо не ушло
            DB::table('mediator_notifications')->where('id', $row->id)->update(['reminded_at' => now(), 'updated_at' => now()]);

            try {
                $agreement = $row->document_type === 'agreement'
                    ? Agreement::find($row->document_id)
                    : Agreement::find(MediationContract::where('mediation_contract_id', $row->document_id)->value('agreement_id'));

                $context = $agreement ? $this->context($agreement, $row->document_type) : null;

                if ($context) {
                    $this->send($agreement, $row->document_type, $context, true);
                    $sent++;
                }
            } catch (\Throwable $e) {
                Log::warning('Mediator reminder failed: ' . $e->getMessage(), ['notification' => $row->id]);
            }
        }

        return $sent;
    }

    // Кто должен подписать документ последним, если ждут только его (медиатор или его представитель)
    public function turnSigner(Agreement $agreement, string $type): ?int
    {
        return $this->context($agreement, $type)['signer_id'] ?? null;
    }

    /**
     * Документ ждёт только медиатора: [document_id, signer_id] или null.
     * Подписант за медиатора — его представитель, если есть, иначе сам медиатор.
     */
    private function context(Agreement $agreement, string $type): ?array
    {
        if ($type === 'agreement') {
            $table = 'agreement_parties';
            $column = 'agreement_id';
            $documentId = (int) $agreement->agreement_id;
        } else {
            $contract = MediationContract::where('agreement_id', $agreement->agreement_id)->first();

            if (!$contract) {
                return null;
            }

            $table = 'mediation_contract_parties';
            $column = 'mediation_contract_id';
            $documentId = (int) $contract->mediation_contract_id;
        }

        $mediator = DB::table($table)
            ->where($column, $documentId)
            ->where('is_mediator', 1)
            ->whereNull('sigex_sign_id')
            ->selectRaw('COALESCE(representative_id, user_id) as signer_id')
            ->first();

        if (!$mediator || !$mediator->signer_id) {
            return null;
        }

        // Остались неподписанные стороны, за которые подписывает не сам медиатор — ещё рано
        $othersPending = DB::table($table)
            ->where($column, $documentId)
            ->where('is_mediator', 0)
            ->whereNull('sigex_sign_id')
            ->whereRaw('COALESCE(representative_id, user_id) <> ?', [$mediator->signer_id])
            ->exists();

        if ($othersPending) {
            return null;
        }

        return ['document_id' => $documentId, 'signer_id' => (int) $mediator->signer_id];
    }

    private function send(Agreement $agreement, string $type, array $context, bool $reminder): void
    {
        $recipient = EmailNotifier::recipient($context['signer_id']);

        if (!$recipient) {
            return;
        }

        $locale = $recipient['locale'];
        $langId = $locale === 'kk' ? 1 : 2;

        $title = $type === 'contract'
            ? __('notifications.mediator_turn.contract', [], $locale)
            : $this->agreementTitle($agreement, $langId, $locale);

        // В пакете нет подписей — подписать соглашение не получится, предупреждаем сразу
        $noSignatures = $type === 'agreement'
            && app(SignatureBalance::class)->blocksMediatorSigning($context['signer_id'], $agreement);

        Mail::to($recipient['email'])->send(new MediatorSignTurn([
            'locale' => $locale,
            'reminder' => $reminder,
            'name' => $recipient['name'],
            'title' => $title,
            'created_at' => $agreement->created_at ? $agreement->created_at->format('d.m.Y') : null,
            'url' => rtrim((string) config('app.frontend_url'), '/') . '/dashboard?open=' . $agreement->uuid,
            'no_signatures' => $noSignatures,
        ]));
    }

    private function agreementTitle(Agreement $agreement, int $langId, string $locale): string
    {
        $template = $agreement->custom_template_id
            ? DB::table('custom_agreement_templates')->where('template_id', $agreement->custom_template_id)->value('template_name')
            : null;

        $typeName = DB::table('types_of_agreements_lang')
            ->where('agreement_type_id', $agreement->agreement_type_id)
            ->where('lang_id', $langId)
            ->value('agreement_type_name');

        return $template ?: ($typeName ?: __('notifications.mediator_turn.agreement', [], $locale));
    }
}
