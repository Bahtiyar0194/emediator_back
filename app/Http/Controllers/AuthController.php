<?php

namespace App\Http\Controllers;
use Illuminate\Support\Facades\Http;
use GuzzleHttp\Client;
use Illuminate\Http\Request;
use Config;
use Validator;
use Illuminate\Support\Facades\Auth;
use SimpleSoftwareIO\QrCode\Facades\QrCode;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Cache;

use App\Models\User;
use App\Models\UserRole;
use App\Models\Language;
use App\Models\TempSignToken;
use App\Models\Agreement;
use App\Models\MediationContract;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    // Сколько минут действует ссылка возврата из приложения eGov (/auth?t=...)
    const TEMP_TOKEN_TTL = 15;

    protected $locationService;

    public function get_token(Request $request){
        $api_url = Config::get('constants.sigex_api').'/auth';

        $client = new Client([
            'headers' => ['Content-Type' => 'application/json']
        ]);

        $response = $client->post($api_url,
            ['body' => '{}']
        )->getBody()->getContents();

        $response = json_decode($response);

        return response()->json($response, 200);
    }

    public function get_qr(Request $request){
        // 1. Валидация входных данных
        $validated = $request->validate([
            'data' => 'required|string',
            'mode' => 'required|string' // auth or sign
        ]);

        $api_url = Config::get('constants.sigex_api').'/egovQr';

        $client = new Client([
            'headers' => ['Content-Type' => 'application/json']
        ]);

        $isAuth = $validated['mode'] === 'auth';

        // Вход: ключ — HMAC от nonce. Подпись документа: случайный ключ на каждую попытку —
        // по нему возврат из приложения eGov (/dashboard?d=) узнаёт свой документ и результат
        $cryptedData = $isAuth
            ? hash_hmac('sha256', $validated['data'], config('app.key'))
            : Str::random(48);

        $response = $client->post($api_url, [
            'body' => json_encode([
                'description' => 'Authentication Emediator.kz',
                'whenDone' => [
                    'backUrl' => $isAuth ? env('FRONTEND_URL') . '/auth?t='.$cryptedData : env('FRONTEND_URL') . '/dashboard?d='.$cryptedData
                ]
            ]),
            'headers' => [
                'Content-Type' => 'application/json'
            ]
        ])->getBody()->getContents();

        $response = json_decode($response);

        if(isset($response->signURL)){
            $newTempSignToken = new TempSignToken();
            $newTempSignToken->data = $cryptedData;

            if (!$isAuth) {
                $newTempSignToken->document_uuid = $validated['data'];
            }

            $newTempSignToken->save();
        }

        $qrId = str_replace('https://sigex.kz/api/egovQr/', '', $response->signURL);

        //Generates a QrCode with an image centered in the middle.  The inserted image takes up 30% of the QrCode.
        //$qrCode = base64_encode(QrCode::format('png')->size(400)->merge('https://i.pinimg.com/originals/5b/2d/bb/5b2dbbc4c2f3b7db7cad60cd89997e30.png', .2, true)->generate('mobileSign:'.Config::get('constants.sigex_api').'/egovQr/egov/'.$qrId));
        $qrCode = base64_encode(QrCode::format('png')->size(400)->generate('mobileSign:'.Config::get('constants.sigex_api').'/egovQr/egov/'.$qrId));

        $response->qrCode = $qrCode;

        // Подпись документа: ключ попытки — фронтенд передаёт его в sign_qr
        if (!$isAuth) {
            $response->return_key = $cryptedData;
        }

        return response()->json($response, 200);
    }

    public function send_qr(Request $request){
        // 1. Валидация входных данных
        $validated = $request->validate([
            'url'  => 'required|url',
            'data' => 'required|string',
            'title' => 'required|array'
        ]);

        try {
            // 2. Отправка POST запроса через HTTP Client Laravel
            $response = Http::acceptJson()->post($validated['url'], [
                'signMethod'      => 'CMS_SIGN_ONLY',
                'documentsToSign' => [
                    [
                        'id'     => 1,
                        'nameEn' => $validated['title']['nameEn'],
                        'nameRu' => $validated['title']['nameRu'],
                        'nameKz' => $validated['title']['nameKz'],
                        'document' => [
                            'file' => [
                                'data' => $validated['data'],
                                'mime' => '@file/pdf',
                            ],
                        ],
                    ],
                ],
            ]);

            // info('POST', [
            //     'nonce' => $validated['data'],
            //     'url' => $validated['url']
            // ]);

            // 3. Проверка успешности ответа и наличия signURL
            if ($response->successful()) {
                $responseData = $response->json();

                if (isset($responseData['signURL'])) {
                    return response()->json([
                        'status' => 'success',
                        'url' => $responseData['signURL']
                    ], 200);
                }

                return response()->json([
                    'code' => 4558,
                    'message' => json_encode($responseData),
                ], 400);
            }

            // Ошибка на стороне внешнего сервиса (4xx / 5xx)
            return response()->json([
                'code' => 4562,
                'message' => $response->json('message') ?? $response->body(),
            ], $response->status());

        } catch (\Exception $e) {
            // Ошибка соединения / таймаут
            return response()->json([
                'code' => 4560,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    public function sign_qr(Request $request){
        // 1. Валидация входных данных
        $validated = $request->validate([
            'url'  => 'required|url',
            'data' => 'required|string', // nonce если auth
            'lang' => 'required|string',
            'mode' => 'required|string' // auth or sign
        ]);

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
            // Выполняем GET-запрос к signURL
            $response = Http::acceptJson()->get($validated['url']);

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

            return response()->json([
                'message' => $response->json('message') ?? $response->body(),
            ], $response->status());

        } catch (\Exception $e) {
            return response()->json([
                'code' => 4561,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Сохранить подпись документа, полученную из приложения eGov.
     * $uuid — uuid соглашения или договора; результат записывается в попытку (return_key),
     * чтобы возврат из приложения (/dashboard?d=) показал его.
     */
    private function completeDocumentSign($uuid, $signature, $lang, $returnKey)
    {
        $agreement = Agreement::where('uuid', $uuid)->first();
        $mode = 'agreement';

        if (!$agreement) {
            $contract = MediationContract::where('uuid', $uuid)->first();
            $agreement = $contract ? Agreement::find($contract->agreement_id) : null;
            $mode = 'contract';
        }

        if (!$agreement) {
            return response()->json(['code' => 4564, 'message' => 'Document not found'], 404);
        }

        $signRequest = new Request([
            'mode' => $mode,
            'lang' => $lang,
            'signature' => $signature,
        ]);
        $signRequest->merge(['uuid' => $agreement->uuid]);

        $response = app(AgreementController::class)->sign($signRequest);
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
            'uuid' => $agreement->uuid,
            'mode' => $mode,
        ], 200);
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

        $agreement = Agreement::where('uuid', $attempt->document_uuid)->first();
        $mode = 'agreement';

        if (!$agreement) {
            $contract = MediationContract::where('uuid', $attempt->document_uuid)->first();
            $agreement = $contract ? Agreement::find($contract->agreement_id) : null;
            $mode = 'contract';
        }

        if (!$agreement) {
            return response()->json(['code' => 4564, 'message' => 'Document not found'], 404);
        }

        $result = $attempt->token ? json_decode(Crypt::decryptString($attempt->token), true) : null;

        return response()->json([
            'uuid' => $agreement->uuid,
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

        $language = Language::where('lang_id', '=', $user->lang_id)->first();

        $roles = UserRole::leftJoin('types_of_user_roles', 'users_roles.role_type_id', '=', 'types_of_user_roles.role_type_id')
            ->leftJoin('types_of_user_roles_lang', 'types_of_user_roles.role_type_id', '=', 'types_of_user_roles_lang.role_type_id')
            ->where('users_roles.user_id', '=', $user->user_id)
            ->where('types_of_user_roles_lang.lang_id', '=', $language->lang_id)
            ->select(
                'users_roles.role_type_id',
                'types_of_user_roles.role_type_slug',
                'types_of_user_roles_lang.user_role_type_name'
            )
            ->get();

        foreach ($roles as $role) {
            if ($role->role_type_id == $user->current_role_id) {
                $user->current_role_name = $role->user_role_type_name;
                break;
            }
        }

        $user->roles = $roles;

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
        $language = Language::where('lang_tag', '=', $lang)->first();
        $apiUrl = Config::get('constants.sigex_api') . '/auth';

        $response = Http::withHeaders([
            'Content-Type' => 'application/json',
        ])->post($apiUrl, $sigexData);
        

        if (!$response->successful()) {
            return response()->json([
                'code' => 4556,
                'message' => $response->json()
            ], 400);
        }

        $responseData = $response->object();

        if (!isset($responseData->userId)) {
            return response()->json([
                'code' => 4557,
                'message' => $response->json(),
            ], 400);
        }

        $cleanIin = str_replace("IIN", "", $responseData->userId);
        $user = User::where('iin', '=', $cleanIin)->first();

        if (isset($responseData->subject)) {
            $subject = explode(",", $responseData->subject);

            if (! $user) {
                $user = new User();
                $this->parseSubjectToUser($subject, $user);

                $user->iin = $cleanIin;
                if (isset($responseData->businessId)) {
                    $user->bin = str_replace("BIN", "", $responseData->businessId);
                }
                $user->lang_id = $language->lang_id ?? 1;
                $user->save();

                $newUserRole = new UserRole();
                $newUserRole->user_id = $user->user_id;
                $newUserRole->role_type_id = 4;
                $newUserRole->save();

                $token = $user->createToken('API Token')->plainTextToken;

                if($temp_token === true){

                    $cryptedData = hash_hmac('sha256', $sigexData['nonce'], config('app.key'));

                    $findTempSignToken = TempSignToken::where('data', '=', $cryptedData)
                    ->first();

                    if(isset($findTempSignToken)){
                        $findTempSignToken->token = Crypt::encryptString($token);
                        $findTempSignToken->save();
                    }
                }

                return response()->json([
                    'token' => $token
                ], 200);
            } else {
                $this->parseSubjectToUser($subject, $user);

                if (isset($responseData->businessId)) {
                    $user->bin = str_replace("BIN", "", $responseData->businessId);
                }
                $user->save();

                // Заблокированный аккаунт: не входим и говорим об этом прямо
                if ((int) $user->status_type_id === 2) {
                    return response()->json([
                        'code' => 4570,
                        'message' => trans('auth.banned', [], $lang),
                    ], 403);
                }

                Auth::login($user);

                $token = auth()->user()->createToken('API Token')->plainTextToken;

                if($temp_token === true){

                    $cryptedData = hash_hmac('sha256', $sigexData['nonce'], config('app.key'));

                    $findTempSignToken = TempSignToken::where('data', '=', $cryptedData)
                    ->first();

                    if(isset($findTempSignToken)){
                        $findTempSignToken->token = Crypt::encryptString($token);
                        $findTempSignToken->save();
                    }
                }

                return response()->json([
                    'token' => $token
                ], 200);
            }
        }

        return response()->json([
            'code' => 4559,
            'message' => 'Subject not found'
        ], 400);
    }

    // Вспомогательный метод парсинга CN и GIVENNAME
    private function parseSubjectToUser(array $subject, User $user): void
    {
        foreach ($subject as $item) {
            if (strpos($item, 'CN=') !== false) {
                $cn = explode(' ', str_replace('CN=', '', $item));
                $user->first_name = mb_ucwords($cn[1] ?? '');
                $user->last_name = mb_ucwords($cn[0] ?? '');
            }

            if (strpos($item, 'GIVENNAME=') !== false) {
                $user->given_name = mb_ucwords(str_replace('GIVENNAME=', '', $item));
            }
        }
    }
}