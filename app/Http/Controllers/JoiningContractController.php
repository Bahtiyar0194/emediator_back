<?php

namespace App\Http\Controllers;

use App\Exceptions\SigexException;
use App\Models\JoiningContract;
use App\Services\ErrorAlerts;
use App\Services\JoiningContracts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Договор присоединения: подготовка, просмотр и подпись медиатором; главный администратор его только смотрит.
 * Подпись через приложение eGov (QR) — AuthController, она тоже приходит в saveSignature().
 */
class JoiningContractController extends Controller
{
    private $contracts;

    public function __construct(JoiningContracts $contracts)
    {
        $this->contracts = $contracts;
    }

    // Договор на подпись для вошедшего
    public function prepare(Request $request)
    {
        $this->setLang($request);
        $contract = $this->contracts->prepare(auth()->user());

        return is_string($contract)
            ? response()->json(['message' => __($contract)], 422)
            : response()->json(['uuid' => $contract->uuid], 200);
    }

    public function file($uuid)
    {
        $contract = $this->readable($uuid);

        return $this->download($contract ? $this->contracts->file($contract) : null, 'application/pdf');
    }

    public function cms($uuid)
    {
        $contract = $this->readable($uuid);

        try {
            return $this->download($contract ? $this->contracts->cms($contract) : null, 'application/pkcs7-mime');
        } catch (SigexException $e) {
            return response()->json(['message' => $e->getMessage()], 400);
        }
    }

    // Подпись через NCALayer
    public function sign(Request $request, $uuid)
    {
        $this->setLang($request);
        $request->validate(['signature' => 'required|string']);

        $contract = $this->contracts->find($uuid);

        if (!$contract || (int) $contract->user_id !== (int) auth()->id()) {
            return response()->json(['message' => __('mediator.contract_changed')], 404);
        }

        return $this->saveSignature($uuid, $request->signature);
    }

    /** Без проверки пользователя: кто подписал, проверяет SIGEX по ИИН медиатора */
    public function saveSignature(string $uuid, string $signature)
    {
        try {
            $error = $this->contracts->sign($uuid, $signature);

            return $error
                ? response()->json(['message' => __($error)], 422)
                : response()->json(['status' => 'success'], 200);
        } catch (SigexException $e) {
            return response()->json(['sigex_error' => true, 'message' => $e->getMessage()], 400);
        } catch (\Throwable $e) {
            Log::error('Joining contract sign failed', ['uuid' => $uuid, 'error' => $e->getMessage()]);
            app(ErrorAlerts::class)->exception($e, 'Сбой при подписании договора присоединения');

            return response()->json(['message' => __('agreement.sign_failed')], 500);
        }
    }

    // Свой договор — медиатору, любой — главному администратору
    private function readable($uuid): ?JoiningContract
    {
        $contract = $this->contracts->find($uuid);
        $user = auth()->user();

        return $contract && ((int) $contract->user_id === (int) $user->user_id || $user->hasRole('super_admin'))
            ? $contract
            : null;
    }

    private function download(?string $bytes, string $type)
    {
        return $bytes === null
            ? response()->json(['message' => 'File not found'], 404)
            : response($bytes, 200, [
                'Content-Type' => $type,
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store',
            ]);
    }

    private function setLang(Request $request): void
    {
        app()->setLocale(in_array($request->lang, ['ru', 'kk'], true) ? $request->lang : 'ru');
    }
}
