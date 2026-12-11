<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\SignatureBalance;
use Illuminate\Http\Request;
use Validator;

/**
 * Пакеты подписей: баланс медиатора (кабинет) и начисления (админка).
 */
class BillingController extends Controller
{
    private $balance;

    public function __construct(SignatureBalance $balance)
    {
        $this->balance = $balance;
    }

    // Свой баланс — для кабинета. Кто не платит (администратор, обычный пользователь), видит payer=false
    public function me()
    {
        $user = auth()->user();

        return response()->json(array_merge(
            ['payer' => $this->balance->isPayer($user)],
            $this->balance->summary($user->user_id, 20)
        ), 200);
    }

    // Баланс и история пользователя — для администратора
    public function user($user_id)
    {
        $user = User::findOrFail($user_id);

        return response()->json(array_merge(
            ['payer' => $this->balance->isPayer($user)],
            $this->balance->summary($user->user_id)
        ), 200);
    }

    // Начисление: оплаченный пакет, подарок или исправление (может быть отрицательным)
    public function add(Request $request)
    {
        app()->setLocale(in_array($request->lang, ['ru', 'kk'], true) ? $request->lang : 'ru');

        $validator = Validator::make($request->all(), [
            'user_id' => 'required|integer|exists:users,user_id',
            'type' => 'required|in:' . implode(',', SignatureBalance::ADMIN_TYPES),
            'amount' => 'required|integer|between:-1000,1000|not_in:0',
            // Исправление без пояснения потом не понять
            'comment' => 'nullable|required_if:type,adjust|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        // Пакет и подарок только добавляют подписи; уменьшить — через исправление
        if ($request->type !== 'adjust' && (int) $request->amount < 0) {
            return response()->json(['amount' => [__('billing.amount_positive')]], 422);
        }

        $userId = (int) $request->user_id;

        // Баланс не уходит в минус
        if ($this->balance->balance($userId) + (int) $request->amount < 0) {
            return response()->json(['amount' => [__('billing.balance_negative')]], 422);
        }

        $this->balance->add($userId, $request->type, (int) $request->amount, $request->comment, auth()->id());

        return response()->json($this->balance->summary($userId), 200);
    }

    // Возврат подписи за соглашение, которое так и не подписали
    public function release(Request $request, $transaction_id)
    {
        app()->setLocale(in_array($request->lang, ['ru', 'kk'], true) ? $request->lang : 'ru');

        $error = $this->balance->release((int) $transaction_id, auth()->id());

        if ($error) {
            return response()->json(['message' => __($error)], 422);
        }

        return response()->json(['ok' => true], 200);
    }
}
