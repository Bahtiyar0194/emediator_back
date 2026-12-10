<?php

namespace App\Http\Controllers;

use App\Models\Agreement;
use App\Models\AgreementParty;

use App\Models\MediationContract;
use App\Models\MediationContractParty;

use File;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Response;

/**
 * Просмотр документа по ссылке (страница /document?q=uuid).
 * Доступ: участник документа (вход по ЭЦП) или гость, знающий последние 4 цифры
 * телефона одной из сторон. После MAX_PHONE_ATTEMPTS неверных попыток проверка
 * по телефону для документа блокируется — остаётся только вход по ЭЦП.
 */
class DocumentController extends Controller
{
    const MAX_PHONE_ATTEMPTS = 10;

    // Коды ответов для страницы документа
    const CODE_PHONE_REQUIRED = 4900;
    const CODE_NOT_PARTY = 4901;
    const CODE_WRONG_PHONE = 4902;
    const CODE_PHONE_LOCKED = 4903;

    /**
     * Сведения о документе и его сторонах — только после проверки доступа
     * и только то, что нужно странице (без телефонов, адресов и прочих данных сторон).
     */
    public function get_document(Request $request)
    {
        [$type, $document] = $this->findDocument($request->uuid);

        if (!$document) {
            return response()->json(['status' => 'error', 'message' => 'Document not found'], 404);
        }

        if ($denied = $this->authorizeAccess($request, $type, $document)) {
            return $denied;
        }

        $parties = $type === 'agreement'
            ? $this->agreementParties($document)
            : $this->contractParties($document);

        return response()->json([
            'type' => $type,
            'title' => $type === 'agreement' ? $this->agreementTitle($document) : null,
            'created_at' => $document->created_at,
            'signed_file' => File::exists($this->filePath($type, 'signed', $document->uuid)),
            'parties' => $parties,
        ], 200);
    }

    public function get_file(Request $request)
    {
        // 1. Валидация входных параметров (защита от Path Traversal и Undefined variable)
        $allowedDocuments = ['agreement', 'contract'];
        $allowedTypes = ['original', 'signed'];

        if (
            !in_array($request->document, $allowedDocuments, true) ||
            !in_array($request->type, $allowedTypes, true)
        ) {
            return response()->json(['message' => 'Invalid request parameters'], 400);
        }

        // 2. Ищем строго тот документ, который запрошен
        $document = $request->document === 'agreement'
            ? Agreement::where('uuid', $request->uuid)->first()
            : MediationContract::where('uuid', $request->uuid)->first();

        if (!$document) {
            return response()->json(['message' => 'Document not found'], 404);
        }

        // 3. Доступ — так же, как к сведениям о документе
        if ($denied = $this->authorizeAccess($request, $request->document, $document)) {
            return $denied;
        }

        // 4. Отдача файла
        $path = $this->filePath($request->document, $request->type, $request->uuid);

        if (!File::exists($path)) {
            return response()->json(['status' => 'error', 'message' => 'File not found'], 404);
        }

        $file = File::get($path);
        $mime = File::mimeType($path);

        if ($request->type === 'original') {
            return response()->json([
                'data' => base64_encode($file),
                'mime' => $mime
            ], 200);
        }

        return Response::make($file, 200, [
            'Content-Type' => $mime,
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ]);
    }

    /* ---------- Поиск и пути ---------- */

    // [тип, модель] по uuid: соглашение или договор медиации
    private function findDocument($uuid)
    {
        $agreement = Agreement::where('uuid', $uuid)->first();

        if ($agreement) {
            return ['agreement', $agreement];
        }

        $contract = MediationContract::where('uuid', $uuid)->first();

        return $contract ? ['contract', $contract] : [null, null];
    }

    private function filePath($type, $version, $uuid)
    {
        $baseFolder = $type === 'agreement'
            ? 'app/public/agreements'
            : 'app/public/agreements/contracts';

        return storage_path($baseFolder . '/' . $version . '/' . $uuid . '.pdf');
    }

    /* ---------- Доступ ---------- */

    /**
     * null — доступ есть, иначе — готовый ответ с причиной отказа.
     */
    private function authorizeAccess(Request $request, $type, $document)
    {
        $authUser = null;

        if ($token = $request->bearerToken()) {
            $accessToken = PersonalAccessToken::findToken($token);

            if ($accessToken) {
                $authUser = $accessToken->tokenable;
            }
        }

        // Вариант 1: вошедший пользователь — администратор или участник документа
        if ($authUser) {
            if ($this->userHasAccess($authUser, $type, $document)) {
                return null;
            }

            // Не участник: проверка по телефону его не пустит — пусть войдёт другим аккаунтом
            if (!$request->filled('phone')) {
                return response()->json([
                    'code' => self::CODE_NOT_PARTY,
                    'message' => 'Access denied',
                ], 403);
            }
        }

        // Вариант 2: последние 4 цифры телефона одной из сторон
        if (!$request->filled('phone')) {
            return response()->json([
                'code' => self::CODE_PHONE_REQUIRED,
                'message' => 'Unauthorized',
                'phone' => 'required',
            ], 401);
        }

        if ((int) $document->phone_failed_attempts >= self::MAX_PHONE_ATTEMPTS) {
            return $this->phoneLockedResponse();
        }

        if (!preg_match('/^\d{4}$/', $request->phone)) {
            return response()->json([
                'code' => self::CODE_WRONG_PHONE,
                'message' => 'Invalid phone digits',
                'attempts_left' => self::MAX_PHONE_ATTEMPTS - (int) $document->phone_failed_attempts,
            ], 422);
        }

        if ($this->phoneMatches($type, $document, $request->phone)) {
            if ((int) $document->phone_failed_attempts > 0) {
                $this->setFailedAttempts($document, 0);
            }

            return null;
        }

        // Неверно — считаем попытку; на последней блокируем проверку по телефону
        $attempts = (int) $document->phone_failed_attempts + 1;
        $this->setFailedAttempts($document, $attempts);

        if ($attempts >= self::MAX_PHONE_ATTEMPTS) {
            return $this->phoneLockedResponse();
        }

        return response()->json([
            'code' => self::CODE_WRONG_PHONE,
            'message' => 'Access denied',
            'attempts_left' => self::MAX_PHONE_ATTEMPTS - $attempts,
        ], 403);
    }

    private function phoneLockedResponse()
    {
        return response()->json([
            'code' => self::CODE_PHONE_LOCKED,
            'message' => 'Phone check is locked for this document',
        ], 423);
    }

    // Счётчик пишем напрямую: без изменения updated_at документа
    private function setFailedAttempts($document, $value)
    {
        DB::table($document->getTable())
            ->where($document->getKeyName(), $document->getKey())
            ->update(['phone_failed_attempts' => $value]);

        $document->phone_failed_attempts = $value;
    }

    private function userHasAccess($authUser, $type, $document)
    {
        if ($authUser->hasRole(['super_admin', 'admin'])) {
            return true;
        }

        if ($type === 'agreement') {
            $isParty = AgreementParty::where('agreement_id', $document->agreement_id)
                ->where(function ($query) use ($authUser) {
                    $query->where('user_id', $authUser->user_id)
                        ->orWhere('representative_id', $authUser->user_id);
                })
                ->exists();

            return $isParty || $document->initiator_id === $authUser->user_id;
        }

        // Договор: его стороны и медиатор, а также инициатор соглашения — он заполнял договор в мастере
        $isInitiator = (int) Agreement::where('agreement_id', $document->agreement_id)
            ->value('initiator_id') === (int) $authUser->user_id;

        return $isInitiator || MediationContractParty::where('mediation_contract_id', $document->mediation_contract_id)
            ->where(function ($query) use ($authUser) {
                $query->where('user_id', $authUser->user_id)
                    ->orWhere('representative_id', $authUser->user_id);
            })
            ->exists();
    }

    // Совпадают ли 4 цифры с концом телефона стороны (или её представителя)
    private function phoneMatches($type, $document, $digits)
    {
        $parties = $type === 'agreement'
            ? AgreementParty::leftJoin('users', 'agreement_parties.user_id', '=', 'users.user_id')
                ->select('users.data', 'agreement_parties.attorney_data', 'agreement_parties.party_snapshot')
                ->where('agreement_parties.agreement_id', $document->agreement_id)
                ->get()
            : MediationContractParty::leftJoin('users', 'mediation_contract_parties.user_id', '=', 'users.user_id')
                ->select('users.data', 'mediation_contract_parties.attorney_data', 'mediation_contract_parties.party_snapshot')
                ->where('mediation_contract_parties.mediation_contract_id', $document->mediation_contract_id)
                ->get();

        $agreementService = app(\App\Services\AgreementService::class);

        foreach ($parties as $party) {
            // Телефон — сохранённый вместе с документом, а не из текущего профиля:
            // профиль мог измениться после подписания
            $agreementService->apply_contract_party_snapshot($party);

            $targetPhone = null;

            if (!empty($party->attorney_data)) {
                $attorney = json_decode(Crypt::decryptString($party->attorney_data));
                if (isset($attorney->includes) && $attorney->includes === true) {
                    $targetPhone = $attorney->person->data->phone ?? null;
                }
            }

            if (!$targetPhone && !empty($party->data)) {
                $userData = json_decode(Crypt::decryptString($party->data));
                $targetPhone = $userData->phone ?? null;
            }

            if (!empty($targetPhone)) {
                $cleanPhone = preg_replace('/\D/', '', $targetPhone);
                if (strlen($cleanPhone) >= 4 && substr($cleanPhone, -4) === $digits) {
                    return true;
                }
            }
        }

        return false;
    }

    /* ---------- Что отдаём странице ---------- */

    // Название соглашения: своё название шаблона или тип — на языке документа
    private function agreementTitle($agreement)
    {
        if ($agreement->custom_template_id) {
            $name = DB::table('custom_agreement_templates')
                ->where('template_id', $agreement->custom_template_id)
                ->value('template_name');

            if ($name) {
                return $name;
            }
        }

        $langId = app(\App\Services\AgreementService::class)->document_lang_id($agreement->lang);

        return DB::table('types_of_agreements_lang')
            ->where('agreement_type_id', $agreement->agreement_type_id)
            ->where('lang_id', $langId)
            ->value('agreement_type_name');
    }

    private function agreementParties($agreement)
    {
        return AgreementParty::leftJoin('users', 'agreement_parties.user_id', '=', 'users.user_id')
            ->select(
                'users.first_name',
                'users.last_name',
                'users.given_name',
                'users.iin',
                'users.data',
                'agreement_parties.is_mediator',
                'agreement_parties.sigex_sign_id',
                'agreement_parties.signed_at',
                'agreement_parties.attorney_data',
                'agreement_parties.party_snapshot'
            )
            ->where('agreement_parties.agreement_id', $agreement->agreement_id)
            ->orderBy('id', 'asc')
            ->get()
            ->map(function ($party) {
                // Данные стороны — сохранённые вместе с соглашением
                app(\App\Services\AgreementService::class)->apply_contract_party_snapshot($party);

                return $this->presentParty($party);
            })
            ->values();
    }

    private function contractParties($contract)
    {
        $agreementService = app(\App\Services\AgreementService::class);

        return MediationContractParty::leftJoin('users', 'mediation_contract_parties.user_id', '=', 'users.user_id')
            ->select(
                'users.first_name',
                'users.last_name',
                'users.given_name',
                'users.iin',
                'users.data',
                'mediation_contract_parties.is_mediator',
                'mediation_contract_parties.sigex_sign_id',
                'mediation_contract_parties.signed_at',
                'mediation_contract_parties.attorney_data',
                'mediation_contract_parties.party_snapshot'
            )
            ->where('mediation_contract_parties.mediation_contract_id', $contract->mediation_contract_id)
            ->orderBy('mediation_contract_parties.id', 'asc')
            ->get()
            ->map(function ($party) use ($agreementService) {
                // ФИО и ИИН — на момент создания договора
                $agreementService->apply_contract_party_snapshot($party);

                return $this->presentParty($party);
            })
            ->values();
    }

    // ИИН на странице по ссылке — частично: 9801••••1234
    private function maskIin($iin)
    {
        $iin = (string) $iin;

        if (strlen($iin) < 8) {
            return $iin === '' ? null : $iin;
        }

        return substr($iin, 0, 4) . '••••' . substr($iin, -4);
    }

    /**
     * Сторона для страницы: ФИО, ИИН (частично), роль, подпись, организация (для юрлица)
     * и представитель. Форма как у списка сторон в кабинете (data.*), чтобы карточка была общей.
     */
    private function presentParty($party)
    {
        $attorney = null;

        if (!empty($party->attorney_data)) {
            $data = json_decode(Crypt::decryptString($party->attorney_data));

            if (isset($data->includes) && $data->includes === true && isset($data->person)) {
                $attorney = [
                    'includes' => true,
                    'person' => [
                        'last_name' => $data->person->last_name ?? null,
                        'first_name' => $data->person->first_name ?? null,
                        'given_name' => $data->person->given_name ?? null,
                        'iin' => $this->maskIin($data->person->iin ?? null),
                    ],
                ];
            }
        }

        // Юрлицо: название и БИН организации (руководитель — ФИО и ИИН стороны)
        $company = ['is_legal' => false, 'company_name' => null, 'bin' => null];

        if (!empty($party->data) && is_string($party->data)) {
            try {
                $userData = json_decode(Crypt::decryptString($party->data));
            } catch (\Throwable $e) {
                $userData = null;
            }

            if ($userData && !empty($userData->is_legal)) {
                $company = [
                    'is_legal' => true,
                    'company_name' => $userData->company_name ?? null,
                    'bin' => $userData->bin ?? null,
                ];
            }
        }

        return [
            'last_name' => $party->last_name,
            'first_name' => $party->first_name,
            'given_name' => $party->given_name,
            'iin' => $this->maskIin($party->iin),
            'iin_masked' => true,
            'is_mediator' => (int) $party->is_mediator,
            'is_signed' => !empty($party->sigex_sign_id),
            'signed_at' => $party->signed_at,
            'data' => array_merge($company, ['attorney' => $attorney]),
        ];
    }
}
