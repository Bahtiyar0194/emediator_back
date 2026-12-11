<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\SignatureBalance;
use App\Services\SignatureOrders;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Validator;

/**
 * Пакеты подписей: баланс медиатора (кабинет) и начисления (админка).
 */
class BillingController extends Controller
{
    private $balance;
    private $orders;

    public function __construct(SignatureBalance $balance, SignatureOrders $orders)
    {
        $this->balance = $balance;
        $this->orders = $orders;
    }

    // Свой баланс — для кабинета. Кто не платит (администратор, обычный пользователь), видит payer=false
    public function me()
    {
        $user = auth()->user();

        return response()->json(array_merge(
            [
                'payer' => $this->balance->isPayer($user),
                // Пока не было ни покупок, ни подарков — все подписи стартовые (бесплатные)
                'starter_only' => !$this->balance->hasTopUps($user->user_id),
                'welcome' => SignatureBalance::WELCOME,
                'packages' => $this->orders->packages(),
                'orders' => $this->orders->pendingFor($user->user_id),
            ],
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

    /* ---------- Заказы пакетов ---------- */

    // Медиатор заказывает пакет: получает номер заказа для оплаты по Kaspi QR
    public function order(Request $request)
    {
        $this->setLang($request);
        $user = auth()->user();

        if (!$this->balance->isPayer($user)) {
            return response()->json(['message' => __('billing.order_not_payer')], 422);
        }

        $result = $this->orders->create($user->user_id, (int) $request->package_id);

        if (is_string($result)) {
            return response()->json(['message' => __($result)], 422);
        }

        return response()->json($result, 200);
    }

    // Медиатор отменяет свой неоплаченный заказ
    public function cancelOwn(Request $request, $order_id)
    {
        $this->setLang($request);
        $error = $this->orders->cancel((int) $order_id, auth()->id(), auth()->id());

        if ($error) {
            return response()->json(['message' => __($error)], 422);
        }

        return response()->json(['ok' => true], 200);
    }

    // Заказы для администратора: ?status=pending — только неоплаченные; ?user_id= — одного медиатора
    public function orders(Request $request)
    {
        $status = in_array($request->status, [SignatureOrders::PENDING, SignatureOrders::APPROVED, SignatureOrders::CANCELLED], true)
            ? $request->status
            : null;

        $list = $this->orders->listForAdmin(
            $status,
            $request->user_id ? (int) $request->user_id : null,
            mb_substr((string) $request->search, 0, 100)
        );

        return response()->json($list + ['pending' => $this->orders->pendingCount()], 200);
    }

    // Число неоплаченных заказов — значок у пункта меню
    public function pendingCount()
    {
        return response()->json(['pending' => $this->orders->pendingCount()], 200);
    }

    // Деньги поступили — одобряем заказ и начисляем подписи
    public function approve(Request $request, $order_id)
    {
        $this->setLang($request);
        $error = $this->orders->approve((int) $order_id, auth()->id());

        if ($error) {
            return response()->json(['message' => __($error)], 422);
        }

        return response()->json(['ok' => true], 200);
    }

    // Оплата не поступила — отменяем заказ
    public function cancel(Request $request, $order_id)
    {
        $this->setLang($request);
        $comment = mb_substr(trim((string) $request->comment), 0, 255) ?: null;
        $error = $this->orders->cancel((int) $order_id, auth()->id(), null, $comment);

        if ($error) {
            return response()->json(['message' => __($error)], 422);
        }

        return response()->json(['ok' => true], 200);
    }

    /* ---------- Пакеты (администратор) ---------- */

    public function packages()
    {
        return response()->json(['packages' => $this->orders->allPackages()], 200);
    }

    // Новый пакет (без id) или изменение существующего
    public function savePackage(Request $request, $package_id = null)
    {
        $this->setLang($request);
        $id = $package_id ? (int) $package_id : null;

        if ($id && !DB::table('signature_packages')->where('id', $id)->exists()) {
            return response()->json(['message' => __('billing.package_not_found')], 422);
        }

        $validator = Validator::make($request->all(), [
            'signatures' => [
                'required', 'integer', 'between:1,1000',
                Rule::unique('signature_packages', 'signatures')->ignore($id),
            ],
            'price' => 'required|integer|between:0,10000000',
            'is_active' => 'boolean',
            'is_recommended' => 'boolean',
        ], [
            'signatures.unique' => __('billing.package_duplicate'),
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $this->orders->savePackage(
            $id,
            (int) $request->signatures,
            (int) $request->price,
            (bool) ($request->is_active ?? true),
            (bool) ($request->is_recommended ?? false)
        );

        return $this->packages();
    }

    public function deletePackage($package_id)
    {
        $this->orders->deletePackage((int) $package_id);

        return $this->packages();
    }

    private function setLang(Request $request): void
    {
        app()->setLocale(in_array($request->lang, ['ru', 'kk'], true) ? $request->lang : 'ru');
    }
}
