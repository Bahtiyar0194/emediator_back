<?php

namespace App\Http\Controllers;

use App\Models\Agreement;
use App\Services\MediatorRatings;
use Illuminate\Http\Request;
use Validator;

/**
 * Оценки медиаторов (договор присоединения, пункты 8.6–8.7):
 * поставить оценку по соглашению, а владельцу и главному администратору — проверить и исключить.
 */
class RatingController extends Controller
{
    private $ratings;

    public function __construct(MediatorRatings $ratings)
    {
        $this->ratings = $ratings;
    }

    public function rate(Request $request, string $uuid)
    {
        $this->language($request);

        $validator = Validator::make($request->all(), ['stars' => 'required|integer|between:1,5']);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $agreementId = (int) Agreement::where('uuid', $uuid)->value('agreement_id');
        $userId = (int) auth()->user()->user_id;
        $current = $agreementId ? $this->ratings->forAgreement($agreementId, $userId) : null;

        if (!$current) {
            return response()->json(['message' => __('rating.not_allowed')], 403);
        }

        if ($current['stars'] !== null || !$this->ratings->rate($agreementId, $userId, (int) $request->stars)) {
            return response()->json(['message' => __('rating.already')], 422);
        }

        return response()->json(['rating' => $this->ratings->forAgreement($agreementId, $userId)], 200);
    }

    // Все оценки медиатора с оценившими — для проверки жалобы (пункт 8.7)
    public function forUser(int $userId)
    {
        return response()->json($this->ratings->forAdmin($userId), 200);
    }

    public function exclude(Request $request, int $id)
    {
        $this->language($request);

        $validator = Validator::make($request->all(), ['excluded' => 'required|boolean']);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $mediatorId = $this->ratings->setExcluded($id, (bool) $request->boolean('excluded'), (int) auth()->user()->user_id);

        if ($mediatorId === null) {
            return response()->json(['message' => __('rating.not_found')], 404);
        }

        return response()->json($this->ratings->forAdmin($mediatorId), 200);
    }

    private function language(Request $request): void
    {
        app()->setLocale(in_array($request->lang, ['ru', 'kk'], true) ? $request->lang : 'ru');
    }
}
