<?php

namespace App\Http\Controllers;

use App\Models\Language;
use App\Services\AwaitingSignatures;
use App\Services\JoiningContractNotices;
use App\Services\MediatorApplications;
use App\Services\RealtimeNotifier;
use App\Services\SignatureOrders;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;

/**
 * Уведомления в кабинете («колокольчик»): сайт опрашивает список раз в 30 секунд,
 * а с Reverb — по сигналу о новом уведомлении (и реже, на всякий случай).
 * Каждый видит и отмечает только свои. Создаёт их App\Services\UserNotifier.
 */
class NotificationController extends Controller
{
    const LIMIT = 20;

    // Последние уведомления и число непрочитанных. Название документа — на языке сайта
    public function index(Request $request)
    {
        $userId = (int) auth()->user()->user_id;
        $langId = Language::where('lang_tag', $request->query('lang'))->value('lang_id')
            ?? Language::where('lang_tag', 'ru')->value('lang_id');

        $contract = app(JoiningContractNotices::class)->forUser(auth()->user());

        $items = DB::table('user_notifications as n')
            // Уведомления о договоре присоединения — без соглашения
            ->leftJoin('agreements as a', 'a.agreement_id', '=', 'n.agreement_id')
            ->leftJoin('custom_agreement_templates as t', 't.template_id', '=', 'a.custom_template_id')
            ->leftJoin('types_of_agreements_lang as tl', function ($join) use ($langId) {
                $join->on('tl.agreement_type_id', '=', 'a.agreement_type_id')->where('tl.lang_id', '=', $langId);
            })
            ->leftJoin('users as actor', 'actor.user_id', '=', 'n.actor_id')
            ->where('n.user_id', $userId)
            ->orderByDesc('n.id')
            ->limit(self::LIMIT)
            ->get([
                'n.id', 'n.type', 'n.document', 'n.read_at', 'n.created_at', 'a.uuid',
                't.template_name', 'tl.agreement_type_name', 'actor.last_name', 'actor.first_name',
            ])
            ->map(fn ($row) => [
                'id' => (int) $row->id,
                'type' => $row->type,
                'document' => $row->document,
                'uuid' => $row->uuid,
                // До какого числа подписать договор присоединения (null — уже подписан)
                'due' => str_starts_with($row->type, 'contract_') ? ($contract['due'] ?? null) : null,
                'title' => $row->template_name ?: $row->agreement_type_name,
                'actor' => trim(($row->last_name ?? '') . ' ' . ($row->first_name ?? '')) ?: null,
                'read' => $row->read_at !== null,
                'created_at' => $row->created_at ? \Carbon\Carbon::parse($row->created_at)->toIso8601String() : null,
            ]);

        $awaiting = app(AwaitingSignatures::class);
        // Заказы и заявки проверяют владелец и главный администратор (hasRole('super_admin') — оба)
        $team = auth()->user()->hasRole('super_admin');

        return response()->json([
            'unread' => DB::table('user_notifications')->where('user_id', $userId)->whereNull('read_at')->count(),
            'items' => $items,
            // Меню кабинета: число документов, ждущих подписи, и точка у «Моего профиля»
            'menu' => [
                // Соглашения, а не документы: договор и соглашение одного дела — одно число, как на дашборде
                'sign' => collect($awaiting->documents($userId))->pluck('agreement_id')->unique()->count(),
                'profile' => $awaiting->profileNeedsAction(auth()->user()),
                // null — пунктов «Заказы подписей» и «Заявки медиаторов» в меню нет
                'orders' => $team ? app(SignatureOrders::class)->pendingCount() : null,
                'applications' => $team ? app(MediatorApplications::class)->pendingCount() : null,
            ],
            // Куда подключиться за сигналами; null — Reverb не настроен, только опрос
            'realtime' => app(RealtimeNotifier::class)->client(),
        ]);
    }

    // Подпись подключения к каналу (Pusher-протокол): только к своему, проверка в routes/channels.php
    public function socketAuth(Request $request)
    {
        if (!app(RealtimeNotifier::class)->enabled()) {
            abort(404);
        }

        return Broadcast::connection('reverb')->auth($request);
    }

    public function read($id)
    {
        DB::table('user_notifications')
            ->where('id', (int) $id)
            ->where('user_id', (int) auth()->user()->user_id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json(['status' => 'success']);
    }

    public function readAll()
    {
        DB::table('user_notifications')
            ->where('user_id', (int) auth()->user()->user_id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json(['status' => 'success']);
    }
}
