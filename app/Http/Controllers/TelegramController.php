<?php

namespace App\Http\Controllers;

use App\Services\TelegramBot;
use App\Services\TelegramNotifier;
use Illuminate\Http\Request;

/**
 * Бот уведомлений: вебхук Telegram и подключение в профиле.
 */
class TelegramController extends Controller
{
    private $telegram;

    public function __construct(TelegramNotifier $telegram)
    {
        $this->telegram = $telegram;
    }

    /**
     * Вебхук: Telegram подтверждает запрос секретом в заголовке (команда telegram:webhook).
     * Ответ в чат — в теле ответа, без отдельного запроса к Telegram.
     */
    public function webhook(Request $request, TelegramBot $bot)
    {
        $secret = (string) config('telegram.webhook_secret');

        if (!$bot->enabled() || $secret === '' || !hash_equals($secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token'))) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $reply = $this->telegram->handleUpdate($request->json()->all());

        return response()->json($reply ?? ['ok' => true]);
    }

    // Состояние для профиля: ожидая подключения, сайт спрашивает его каждые несколько секунд
    public function show(Request $request)
    {
        return $this->state($request);
    }

    // Одноразовая ссылка на бота
    public function link(Request $request)
    {
        if (!app(TelegramBot::class)->enabled()) {
            return response()->json(['message' => 'Not available'], 404);
        }

        return response()->json(['url' => $this->telegram->linkUrl((int) auth()->id(), $this->lang($request))]);
    }

    // Какие группы уведомлений выключены
    public function settings(Request $request)
    {
        $muted = $request->input('muted', []);
        $this->telegram->setMuted((int) auth()->id(), is_array($muted) ? array_filter($muted, 'is_string') : []);

        return $this->state($request);
    }

    public function unlink(Request $request)
    {
        $this->telegram->unlink((int) auth()->id());

        return $this->state($request);
    }

    private function state(Request $request)
    {
        return response()->json(['telegram' => $this->telegram->forProfile(auth()->user(), $this->lang($request))]);
    }

    private function lang(Request $request): string
    {
        return $request->input('lang') === 'kk' ? 'kk' : 'ru';
    }
}
