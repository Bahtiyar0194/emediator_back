<?php

namespace App\Http\Controllers;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Config;
use Validator;
use Illuminate\Support\Facades\Auth;
use App\Support\QrImage;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Cache;

use App\Models\User;
use App\Models\UserRole;
use App\Models\Language;
use App\Models\TempSignToken;
use App\Models\Agreement;
use App\Models\MediationContract;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\File;
use App\Support\DocumentFiles;
use Illuminate\Database\QueryException;
use App\Models\AgreementParty;
use App\Models\MediationContractParty;
use App\Services\AgreementService;
use App\Services\ErrorAlerts;
use App\Services\JoiningContracts;

class AuthController extends Controller
{
    // Сколько минут действует ссылка возврата из приложения eGov (/auth?t=...)
    const TEMP_TOKEN_TTL = 15;

    protected $locationService;

    public function get_token(Request $request){
        try {
            // Тело — пустой JSON-объект {} (post() в Laravel 8 принимает только массив, а [] ушёл бы как [])
            $response = Http::acceptJson()->timeout(20)
                ->withBody('{}', 'application/json')
                ->post(Config::get('constants.sigex_api').'/auth');
        } catch (\Throwable $e) {
            return $this->sigexUnavailable('get_token', $e);
        }

        if (!$response->successful() || !$response->json('nonce')) {
            return $this->sigexUnavailable('get_token', null, $response->status());
        }

        return response()->json(['nonce' => $response->json('nonce')], 200);
    }

    public function get_qr(Request $request){
        // 1. Валидация входных данных
        $validated = $request->validate([
            'data' => 'required|string|max:255',
            'mode' => 'required|in:auth,sign',
        ]);

        $isAuth = $validated['mode'] === 'auth';

        // Подпись документа — только вошедшая сторона этого документа (или её представитель)
        if (!$isAuth && !$this->isDocumentSignerByUuid(auth('sanctum')->user(), $validated['data'])) {
            return response()->json(['code' => 4571, 'message' => __('agreement.sign_forbidden')], 403);
        }

        // Медиатор подписывает последним: QR для подписи — только после всех сторон
        if (!$isAuth && $this->mediatorMustWait(auth('sanctum')->user(), $validated['data'])) {
            return response()->json(['code' => 4572, 'message' => __('agreement.mediator_signs_last')], 409);
        }

        // Подпись медиатора завершает соглашение и списывает подпись из пакета — без подписей нельзя
        if (!$isAuth && $this->mediatorHasNoSignatures(auth('sanctum')->user(), $validated['data'])) {
            return response()->json(['code' => 'no_signatures', 'message' => __('billing.no_signatures')], 409);
        }

        // Вход: ключ — HMAC от nonce. Подпись документа: случайный ключ на каждую попытку —
        // по нему возврат из приложения eGov (/dashboard?d=) узнаёт свой документ и результат
        $cryptedData = $isAuth
            ? hash_hmac('sha256', $validated['data'], config('app.key'))
            : Str::random(48);

        try {
            $sigex = Http::acceptJson()->timeout(20)->post(Config::get('constants.sigex_api').'/egovQr', [
                'description' => 'Authentication Emediator.kz',
                'whenDone' => [
                    'backUrl' => config('app.frontend_url') . ($isAuth ? '/auth?t=' : $this->signReturnPage($validated['data'])) . $cryptedData
                ]
            ]);
        } catch (\Throwable $e) {
            return $this->sigexUnavailable('get_qr', $e);
        }

        $response = $sigex->json();

        // Без signURL продолжать нечего (раньше — ошибка 500 на $response->signURL)
        if (!$sigex->successful() || empty($response['signURL']) || !$this->isSigexQrUrl($response['signURL'])) {
            return $this->sigexUnavailable('get_qr', null, $sigex->status());
        }

        $newTempSignToken = new TempSignToken();
        $newTempSignToken->data = $cryptedData;

        if (!$isAuth) {
            $newTempSignToken->document_uuid = $validated['data'];
        }

        $newTempSignToken->save();

        $qrId = substr($response['signURL'], strlen($this->sigexQrBase()));

        $response['qrCode'] = base64_encode(QrImage::png('mobileSign:'.Config::get('constants.sigex_api').'/egovQr/egov/'.$qrId, 400));

        // Подпись документа: ключ попытки — фронтенд передаёт его в send_qr и sign_qr
        if (!$isAuth) {
            $response['return_key'] = $cryptedData;
        }

        return response()->json($response, 200);
    }

    public function send_qr(Request $request){
        // 1. Валидация входных данных
        $validated = $request->validate([
            'url'  => 'required|url',
            'data' => 'nullable|string',
            'return_key' => 'nullable|string|max:64',
            'title' => 'required|array',
            'title.nameEn' => 'nullable|string|max:255',
            'title.nameRu' => 'nullable|string|max:255',
            'title.nameKz' => 'nullable|string|max:255',
        ]);

        // Только адреса SIGEX: иначе сервер ходил бы по любому адресу из запроса (SSRF)
        if (!$this->isSigexQrUrl($validated['url'])) {
            return response()->json(['code' => 4565, 'message' => 'Invalid sign URL'], 422);
        }

        // Что подписывать: при входе — nonce из запроса; при подписи документа —
        // PDF с сервера по попытке (return_key), а не файл, присланный браузером
        if ($request->filled('return_key')) {
            $document = $this->documentForAttempt($validated['return_key'], auth('sanctum')->user());

            if (!$document) {
                return response()->json(['code' => 4571, 'message' => __('agreement.sign_forbidden')], 403);
            }

            // QR получен раньше, но стороны ещё не все подписали — медиатор ждёт
            $attempt = TempSignToken::where('data', $validated['return_key'])->first();

            if ($attempt && $this->mediatorMustWait(auth('sanctum')->user(), $attempt->document_uuid)) {
                return response()->json(['code' => 4572, 'message' => __('agreement.mediator_signs_last')], 409);
            }

            if ($attempt && $this->mediatorHasNoSignatures(auth('sanctum')->user(), $attempt->document_uuid)) {
                return response()->json(['code' => 'no_signatures', 'message' => __('billing.no_signatures')], 409);
            }

            $fileData = $document;
        } elseif ($request->filled('data')) {
            $fileData = $validated['data'];
        } else {
            return response()->json(['code' => 4566, 'message' => 'Nothing to sign'], 422);
        }

        try {
            // 2. Отправка POST запроса через HTTP Client Laravel (запрос ждёт, пока телефон отсканирует код)
            $response = Http::acceptJson()->timeout(300)->post($validated['url'], [
                'signMethod'      => 'CMS_SIGN_ONLY',
                'documentsToSign' => [
                    [
                        'id'     => 1,
                        'nameEn' => $validated['title']['nameEn'] ?? '',
                        'nameRu' => $validated['title']['nameRu'] ?? '',
                        'nameKz' => $validated['title']['nameKz'] ?? '',
                        'document' => [
                            'file' => [
                                'data' => $fileData,
                                'mime' => '@file/pdf',
                            ],
                        ],
                    ],
                ],
            ]);
        } catch (\Throwable $e) {
            // Ошибка соединения / таймаут
            return $this->sigexUnavailable('send_qr', $e, null, 4560);
        }

        $signURL = $response->json('signURL');

        // 3. Проверка ответа: signURL тоже должен вести на SIGEX
        if ($response->successful() && $signURL && $this->isSigexQrUrl($signURL)) {
            return response()->json([
                'status' => 'success',
                'url' => $signURL
            ], 200);
        }

        // Сырой ответ стороннего сервиса клиенту не отдаём — только в лог
        return $this->sigexUnavailable('send_qr', null, $response->status(), 4562);
    }

    public function sign_qr(Request $request){
        // 1. Валидация входных данных
        $validated = $request->validate([
            'url'  => 'required|url',
            'data' => 'required|string|max:255', // nonce если auth, uuid документа если sign
            'lang' => 'required|string|max:5',
            'mode' => 'required|in:auth,sign'
        ]);

        // Только адреса SIGEX (см. send_qr)
        if (!$this->isSigexQrUrl($validated['url'])) {
            return response()->json(['code' => 4565, 'message' => 'Invalid sign URL'], 422);
        }

        $cryptedData = hash_hmac('sha256', $validated['data'], config('app.key'));

        $temp_token = TempSignToken::where('data', '=', $cryptedData)
        ->first();

        if(isset($temp_token) && isset($temp_token->token)){
            return response()->json([
                'status' => 'success',
                'token' => Crypt::decryptString($temp_token->token)
            ], 200);
        }

        try {
            // Выполняем GET-запрос к signURL (ждёт, пока человек подпишет в приложении)
            $response = Http::acceptJson()->timeout(300)->get($validated['url']);

            // info('GET', [
            //     'data' => $validated['data'],
            //     'url' => $validated['url']
            // ]);

            if ($response->successful()) {
                $data = $response->json();

                // Извлекаем signed data используя опциональное связывание (data_get)
                $signData = data_get($data, 'documentsToSign.0.document.file.data');

                if ($signData) {

                    if($validated['mode'] === 'auth'){
                        $sigex = [
                            'nonce'     => $validated['data'],
                            'signature' => $signData,
                            'external'  => true,
                        ];

                        return $this->processSigexLogin($sigex, $validated['lang'], true);
                    }
                    else{
                        // Подпись сохраняем сразу на сервере: вкладка браузера на телефоне
                        // могла закрыться, пока человек подписывал в приложении eGov
                        return $this->completeDocumentSign($validated['data'], $signData, $validated['lang'], $request->input('return_key'));
                    }
                }
                else{
                    return response()->json([
                        'code' => 4563,
                        'message' => 'Sign data is not defined',
                    ], 500);
                }
            }

            // Сырой ответ стороннего сервиса клиенту не отдаём — только в лог
            return $this->sigexUnavailable('sign_qr', null, $response->status(), 4561);

        } catch (\Throwable $e) {
            return $this->sigexUnavailable('sign_qr', $e, null, 4561);
        }
    }

    /**
     * Сохранить подпись документа, полученную из приложения eGov.
     * $uuid — uuid соглашения или договора; результат записывается в попытку (return_key),
     * чтобы возврат из приложения (/dashboard?d=) показал его.
     */
    private function completeDocumentSign($uuid, $signature, $lang, $returnKey)
    {
        [$documentUuid, $mode] = $this->signedDocument($uuid);

        if (!$documentUuid) {
            return response()->json(['code' => 4564, 'message' => 'Document not found'], 404);
        }

        // Пользователь здесь не вошёл (запрос от страницы ожидания QR) — подпись проверяет SIGEX по ИИН сторон
        $response = $mode === 'joining'
            ? app(JoiningContractController::class)->saveSignature($documentUuid, $signature)
            : app(AgreementController::class)->signDocument($documentUuid, $mode, $signature, $lang);
        $result = $response->getData(true);
        $signed = $response->getStatusCode() === 200;

        if ($returnKey) {
            $attempt = TempSignToken::where('data', $returnKey)->first();

            if ($attempt) {
                $attempt->token = Crypt::encryptString(json_encode([
                    'status' => $signed ? 'signed' : 'error',
                    'message' => $signed ? null : ($result['message'] ?? null),
                ]));
                $attempt->save();
            }
        }

        if (!$signed) {
            return response()->json($result, $response->getStatusCode());
        }

        return response()->json([
            'status' => 'success',
            'signed' => true,
            'uuid' => $documentUuid,
            'mode' => $mode,
        ], 200);
    }

    /**
     * Документ по uuid из QR-подписи.
     *
     * @return array [uuid соглашения или договора присоединения, agreement|contract|joining]; uuid null — не найден
     */
    private function signedDocument($uuid): array
    {
        if (Agreement::where('uuid', $uuid)->exists()) {
            return [$uuid, 'agreement'];
        }

        if ($contract = MediationContract::where('uuid', $uuid)->first()) {
            return [optional(Agreement::find($contract->agreement_id))->uuid, 'contract'];
        }

        return [optional(app(JoiningContracts::class)->find($uuid))->uuid, 'joining'];
    }

    // Куда приложение eGov вернёт после подписи: договор присоединения подписывают в профиле
    private function signReturnPage($uuid): string
    {
        return $this->signedDocument($uuid)[1] === 'joining' ? '/dashboard/profile?d=' : '/dashboard?d=';
    }

    /**
     * Возврат из приложения eGov после подписи документа (/dashboard?d=ключ):
     * какой документ и чем закончилась подпись (pending — ещё сохраняется).
     */
    public function sign_return(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'key' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $attempt = TempSignToken::where('data', $request->key)
        ->whereNotNull('document_uuid')
        ->where('created_at', '>=', now()->subMinutes(self::TEMP_TOKEN_TTL))
        ->first();

        if (!$attempt) {
            return response()->json(['code' => 4800, 'message' => 'Token has expired'], 400);
        }

        [$documentUuid, $mode] = $this->signedDocument($attempt->document_uuid);

        if (!$documentUuid) {
            return response()->json(['code' => 4564, 'message' => 'Document not found'], 404);
        }

        $result = $attempt->token ? json_decode(Crypt::decryptString($attempt->token), true) : null;

        return response()->json([
            'uuid' => $documentUuid,
            'mode' => $mode,
            'status' => $result['status'] ?? 'pending',
            'message' => $result['message'] ?? null,
        ], 200);
    }

    public function login(Request $request){
        $validator = Validator::make($request->all(), [
            'sigex' => 'required',
            'lang'  => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        return $this->processSigexLogin($request->sigex, $request->lang, false);
    }

    public function by_token(Request $request){
        $validator = Validator::make($request->all(), [
            'token' => 'required|string',
            'lang' => 'required'
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $temp_token = TempSignToken::where('data', '=', $request['token'])
        ->where('created_at', '>=', now()->subMinutes(self::TEMP_TOKEN_TTL))
        ->first();

        if(!isset($temp_token)){
            return response()->json([
                'code' => 4800,
                'message' => 'Token has expired',
            ], 400);
        }

        // Подпись из приложения ещё проверяется (sign_qr не закончил) — фронтенд повторит запрос
        if(empty($temp_token->token)){
            return response()->json([
                'code' => 4801,
                'status' => 'pending',
            ], 202);
        }

        $token = Crypt::decryptString($temp_token->token);

        // Ссылка одноразовая: повторно по ней (например, из истории браузера) не войти
        $temp_token->delete();

        return response()->json([
            'status' => 'success',
            'token' => $token
        ], 200);
    }

    public function me(Request $request){
        $user = auth()->user();

        if(isset($user)){
            if(isset($user->data)){
                $user->data = json_decode(Crypt::decryptString($user->data));
            }
        }

        $language = Language::where('lang_id', '=', $user->lang_id)->first()
            ?? Language::where('lang_tag', '=', 'ru')->first();

        $roles = UserRole::leftJoin('types_of_user_roles', 'users_roles.role_type_id', '=', 'types_of_user_roles.role_type_id')
            ->leftJoin('types_of_user_roles_lang', 'types_of_user_roles.role_type_id', '=', 'types_of_user_roles_lang.role_type_id')
            ->where('users_roles.user_id', '=', $user->user_id)
            ->where('types_of_user_roles_lang.lang_id', '=', $language->lang_id)
            ->select(
                'users_roles.role_type_id',
                'types_of_user_roles.role_type_slug',
                'types_of_user_roles_lang.user_role_type_name'
            )
            ->orderByRaw(\App\Models\RoleType::ORDER)
            ->get();

        foreach ($roles as $role) {
            if ($role->role_type_id == $user->current_role_id) {
                $user->current_role_name = $role->user_role_type_name;
                break;
            }
        }

        $user->roles = $roles;
        // Плашка в кабинете: договор присоединения не подписан, срок идёт
        $user->joining_contract = app(\App\Services\JoiningContractNotices::class)->forUser($user);

        return response()->json($user, 200);
    }

    public function change_mode(Request $request){
        $user = auth()->user();
        $role_found = false;

        $roles = UserRole::where('user_id', $user->user_id)
            ->select('role_type_id')->get();

        foreach ($roles as $value) {
            if ($value->role_type_id == $request->role_type_id) {
                $role_found = true;
                break;
            }
        }

        if ($role_found === true) {
            $change_user = User::find($user->user_id);
            $change_user->current_role_id = $request->role_type_id;
            $change_user->save();

            return response()->json('User mode change successful', 200);
        } else {
            return response()->json('Access denied', 403);
        }
    }

    public function change_language(Request $request){
        $user = auth()->user();

        $language = Language::where('lang_tag', '=', $request->lang_tag)->first();

        if (!$language) {
            return response()->json(['message' => 'Unknown language'], 422);
        }

        $findUser = User::find($user->user_id);
        $findUser->lang_id = $language->lang_id;
        $findUser->save();

        return response()->json('User language change successful', 200);
    }

    public function logout(){
        auth()->user()->tokens()->delete();
        return response()->json('Logout successful', 200);
    }

    // Общая чистая логика авторизации Sigex (принимает обычные массивы/строки)
    private function processSigexLogin(array $sigexData, string $lang, $temp_token){
        $language = Language::where('lang_tag', '=', $lang)->first()
            ?? Language::where('lang_tag', '=', 'ru')->first();

        try {
            $response = Http::acceptJson()->timeout(30)->post(Config::get('constants.sigex_api') . '/auth', $sigexData);
        } catch (\Throwable $e) {
            return $this->sigexUnavailable('login', $e);
        }

        // Подпись не принята: ответ SIGEX — в лог, клиенту — код (страница входа покажет понятный текст)
        if (!$response->successful()) {
            Log::warning('Sigex auth rejected', ['status' => $response->status(), 'response' => $response->json()]);

            if ($response->serverError()) {
                $this->alertSigexFailure('login', null, $response->status());
            }

            return response()->json([
                'code' => 4556,
                'message' => $response->json('message')
            ], 400);
        }

        $responseData = $response->object();

        if (!isset($responseData->userId) || !isset($responseData->subject)) {
            return response()->json([
                'code' => isset($responseData->userId) ? 4559 : 4557,
                'message' => 'Subject not found',
            ], 400);
        }

        $cleanIin = str_replace("IIN", "", $responseData->userId);
        $subject = explode(",", $responseData->subject);

        $user = User::where('iin', '=', $cleanIin)->first();

        if (!$user) {
            try {
                $user = new User();
                $this->parseSubjectToUser($subject, $user);
                $user->iin = $cleanIin;
                $user->bin = isset($responseData->businessId) ? str_replace("BIN", "", $responseData->businessId) : null;
                $user->lang_id = $language->lang_id;
                $user->save();

                $newUserRole = new UserRole();
                $newUserRole->user_id = $user->user_id;
                $newUserRole->role_type_id = 4;
                $newUserRole->save();
            } catch (QueryException $e) {
                // Первый вход одновременно с двух устройств: пользователя уже создал параллельный запрос
                $user = User::where('iin', '=', $cleanIin)->first();

                if (!$user) {
                    throw $e;
                }
            }
        } else {
            // ФИО и БИН — из сертификата этого входа (БИН есть только у входа через eGov Business)
            $this->parseSubjectToUser($subject, $user);
            $user->bin = isset($responseData->businessId) ? str_replace("BIN", "", $responseData->businessId) : null;
            $user->save();
        }

        // Заблокированный аккаунт: не входим и говорим об этом прямо
        if ((int) $user->status_type_id === 2) {
            return response()->json([
                'code' => 4570,
                'message' => trans('auth.banned', [], $lang),
            ], 403);
        }

        $token = $user->createToken('API Token')->plainTextToken;

        // Вход по QR: токен ждёт возврата из приложения eGov (/auth?t=…, by_token)
        if ($temp_token === true) {
            $findTempSignToken = TempSignToken::where('data', '=', hash_hmac('sha256', $sigexData['nonce'], config('app.key')))->first();

            if ($findTempSignToken) {
                $findTempSignToken->token = Crypt::encryptString($token);
                $findTempSignToken->save();
            }
        }

        return response()->json([
            'token' => $token
        ], 200);
    }

    /* ---------- SIGEX: адреса, ошибки, документ попытки ---------- */

    // Адрес QR-подписи SIGEX: https://sigex.kz/api/egovQr/
    private function sigexQrBase()
    {
        return rtrim(Config::get('constants.sigex_api'), '/') . '/egovQr/';
    }

    // Запросы send_qr / sign_qr — только на SIGEX (хост и путь), без логинов, портов и «..»
    private function isSigexQrUrl($url)
    {
        if (!is_string($url) || strpos($url, $this->sigexQrBase()) !== 0) {
            return false;
        }

        $parts = parse_url($url);
        $base = parse_url($this->sigexQrBase());

        return $parts !== false
            && ($parts['scheme'] ?? '') === 'https'
            && ($parts['host'] ?? '') === ($base['host'] ?? '')
            && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['port'])
            && strpos($parts['path'] ?? '', '..') === false;
    }

    private function alertSigexFailure($action, $exception, $status)
    {
        $alerts = app(ErrorAlerts::class);

        // Ошибка в нашем коде, а не соединение с SIGEX
        if ($exception && !$exception instanceof ConnectionException) {
            $alerts->exception($exception, 'Сбой входа или подписи через SIGEX');
            return;
        }

        // send_qr ждёт, пока человек отсканирует код, sign_qr — пока подпишет в приложении:
        // истёкшее ожидание и отказ — не сбой. Если SIGEX не работает, это видно по остальным запросам
        if (in_array($action, ['send_qr', 'sign_qr'], true)) {
            return;
        }

        $alerts->failure('SIGEX не работает', [
            $action . ', ' . ($exception ? 'нет соединения' : 'код ' . $status),
        ]);
    }

    // SIGEX недоступен или ответил неожиданно: подробности — в лог, клиенту — код и общий текст
    private function sigexUnavailable($action, $exception = null, $status = null, $code = 4560)
    {
        Log::error('Sigex request failed', [
            'action' => $action,
            'status' => $status,
            'error' => $exception ? $exception->getMessage() : null,
        ]);

        $this->alertSigexFailure($action, $exception, $status);

        return response()->json([
            'code' => $code,
            'message' => __('agreement.sigex_unavailable'),
        ], 502);
    }

    // Медиатор документа (по uuid соглашения или договора) ждёт подписей сторон
    private function mediatorMustWait($user, $uuid)
    {
        return $user && app(AgreementService::class)->mediatorMustWaitByUuid($user->user_id, $uuid);
    }

    // Медиатор подписывает соглашение, а подписей в пакете нет
    private function mediatorHasNoSignatures($user, $uuid)
    {
        return $user && app(\App\Services\SignatureBalance::class)->blocksMediatorSigningByUuid($user->user_id, $uuid);
    }

    // Сторона документа (соглашения или договора по его uuid) или её представитель
    private function isDocumentSignerByUuid($user, $uuid)
    {
        if (!$user) {
            return false;
        }

        $userId = $user->user_id;
        $ownParty = function ($query) use ($userId) {
            $query->where('user_id', $userId)->orWhere('representative_id', $userId);
        };

        $agreement = Agreement::where('uuid', $uuid)->first();

        if ($agreement) {
            return AgreementParty::where('agreement_id', $agreement->agreement_id)->where($ownParty)->exists();
        }

        $contracts = app(JoiningContracts::class);

        if ($joining = $contracts->find($uuid)) {
            return $contracts->isSigner($user, $joining);
        }

        $contract = MediationContract::where('uuid', $uuid)->first();

        return $contract
            && MediationContractParty::where('mediation_contract_id', $contract->mediation_contract_id)->where($ownParty)->exists();
    }

    // PDF документа попытки подписи (base64) — если попытка свежая, а пользователь — его сторона
    private function documentForAttempt($returnKey, $user)
    {
        $attempt = TempSignToken::where('data', $returnKey)
            ->whereNotNull('document_uuid')
            ->where('created_at', '>=', now()->subMinutes(self::TEMP_TOKEN_TTL))
            ->first();

        if (!$attempt || !$this->isDocumentSignerByUuid($user, $attempt->document_uuid)) {
            return null;
        }

        $uuid = $attempt->document_uuid;
        $type = $this->signedDocument($uuid)[1];
        $bytes = DocumentFiles::get($type, 'original', $uuid);

        return $bytes === null ? null : base64_encode($bytes);
    }

    // ФИО из сертификата: SURNAME — фамилия (может быть из нескольких слов),
    // CN — «ФАМИЛИЯ ИМЯ», GIVENNAME — отчество. Без SURNAME — фамилия = первое слово CN
    private function parseSubjectToUser(array $subject, User $user): void
    {
        $fields = [];

        foreach ($subject as $item) {
            $pair = explode('=', trim($item), 2);

            if (count($pair) === 2) {
                $fields[strtoupper(trim($pair[0]))] = trim($pair[1]);
            }
        }

        $cn = preg_replace('/\s+/u', ' ', $fields['CN'] ?? '');
        $surname = $fields['SURNAME'] ?? null;

        if ($surname && mb_stripos($cn, $surname) === 0) {
            $lastName = $surname;
            $firstName = trim(mb_substr($cn, mb_strlen($surname)));
        } else {
            $words = explode(' ', $cn);
            $lastName = $words[0] ?? '';
            $firstName = trim(implode(' ', array_slice($words, 1)));
        }

        if ($lastName !== '' || $firstName !== '') {
            $user->last_name = mb_ucwords($lastName);
            $user->first_name = mb_ucwords($firstName);
        }

        if (isset($fields['GIVENNAME'])) {
            $user->given_name = mb_ucwords($fields['GIVENNAME']);
        }
    }
}