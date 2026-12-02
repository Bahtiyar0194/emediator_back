<?php

namespace App\Http\Controllers;

use App\Models\Language;

use App\Models\Agreement;
use App\Models\AgreementParty;

use App\Models\Mediator;
use App\Models\MediationContract;
use App\Models\MediationContractParty;

use File;
use Str;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Response;


class DocumentController extends Controller
{
    public function get_document(Request $request){

        $agreement = Agreement::where('uuid', $request->uuid)
        ->first();

        if(isset($agreement)){
            $agreement_parties = AgreementParty::leftJoin('users', 'agreement_parties.user_id', '=', 'users.user_id')
            ->select(
                'users.first_name',
                'users.last_name',
                'users.given_name',
                'users.iin',
                'users.data',
                'agreement_parties.is_mediator',
                'agreement_parties.sigex_sign_id',
                'agreement_parties.signed_at',
                'agreement_parties.attorney_data'
            )
            ->where('agreement_parties.agreement_id', $agreement->agreement_id)
            ->orderBy('id', 'asc')
            ->get();

            foreach ($agreement_parties as $key => $party) {
                if(isset($party->data)){
                    $party->data = json_decode(Crypt::decryptString($party->data));

                    if(isset($party->data->attorney)){
                        unset($party->data->attorney);
                    }

                    if(isset($party->attorney_data)){
                        $party->data->attorney = json_decode(Crypt::decryptString($party->attorney_data));
                        unset($party->attorney_data);
                    }
                }

                if($party->is_mediator === 1){
                    $agreement->mediator_id = $party->user_id;
                }
            }

            return response()->json([
                'parties' => $agreement_parties,
                'type' => 'agreement'
            ], 200); 
        }

        $contract = MediationContract::where('uuid', '=', $request->uuid)
        ->first();

        if(isset($contract)){
            $contract_parties = MediationContractParty::leftJoin('users', 'mediation_contract_parties.user_id', '=', 'users.user_id')
            ->select(
                'users.first_name',
                'users.last_name',
                'users.given_name',
                'users.iin',
                'users.data',
                'mediation_contract_parties.user_id',
                'mediation_contract_parties.is_mediator',
                'mediation_contract_parties.sigex_sign_id',
                'mediation_contract_parties.signed_at',
                'mediation_contract_parties.attorney_data',
                'mediation_contract_parties.party_snapshot'
            )
            ->where('mediation_contract_parties.mediation_contract_id', $contract->mediation_contract_id)
            ->orderBy('mediation_contract_parties.id', 'asc')
            ->get();

            $agreementService = app(\App\Services\AgreementService::class);

            foreach ($contract_parties as $key => $party) {
                // Данные стороны — на момент создания договора
                $agreementService->apply_contract_party_snapshot($party);

                if(isset($party->data)){
                    $party->data = json_decode(Crypt::decryptString($party->data));

                    if(isset($party->data->attorney)){
                        unset($party->data->attorney);
                    }

                    if(isset($party->attorney_data)){
                        $party->data->attorney = json_decode(Crypt::decryptString($party->attorney_data));
                        unset($party->attorney_data);
                    }
                }

                if($party->is_mediator === 1){
                    $party->mediator = $agreementService->contract_party_mediator($party);
                }

                // user_id нужен только для поиска медиатора — наружу не отдаём, как и раньше
                unset($party->user_id);
            }

            return response()->json([
                'parties' => $contract_parties,
                'type' => 'contract'
            ], 200);
        }

        return response()->json(['status' => 'error', 'message' => 'Document not found'], 404);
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
        $documentModel = $request->document === 'agreement'
            ? Agreement::where('uuid', $request->uuid)->first()
            : MediationContract::where('uuid', $request->uuid)->first();

        if (!$documentModel) {
            return response()->json(['message' => 'Document not found'], 404);
        }

        // 3. Получаем пользователя по токену (если передан)
        $authUser = null;
        if ($token = $request->bearerToken()) {
            $accessToken = PersonalAccessToken::findToken($token);
            if ($accessToken) {
                $authUser = $accessToken->tokenable;
            }
        }

        $isAuthorized = false;

        // Вариант 1: Авторизация по токену
        if ($authUser) {
            if ($authUser->hasRole(['super_admin', 'admin'])) {
                $isAuthorized = true;
            } elseif ($request->document === 'agreement') {
                $isParty = AgreementParty::where('agreement_id', $documentModel->agreement_id)
                    ->where(function ($query) use ($authUser) {
                        $query->where('user_id', $authUser->user_id)
                            ->orWhere('representative_id', $authUser->user_id);
                    })
                    ->exists();

                $isAuthorized = $isParty || ($documentModel->initiator_id === $authUser->user_id);
            } elseif ($request->document === 'contract') {
                $isAuthorized = MediationContractParty::where('mediation_contract_id', $documentModel->mediation_contract_id)
                    ->where(function ($query) use ($authUser) {
                        $query->where('user_id', $authUser->user_id)
                            ->orWhere('representative_id', $authUser->user_id);
                    })
                    ->exists();
            }

            if (!$isAuthorized) {
                return response()->json(['message' => 'Access denied'], 403);
            }
        }

        // Вариант 2: Авторизация по последним 4 цифрам телефона
        if (!$isAuthorized && $request->filled('phone')) {
            if (!preg_match('/^\d{4}$/', $request->phone)) {
                return response()->json(['message' => 'Access denied'], 403);
            }

            $partiesCollection = $request->document === 'agreement'
                ? AgreementParty::leftJoin('users', 'agreement_parties.user_id', '=', 'users.user_id')
                    ->select('users.data', 'agreement_parties.attorney_data')
                    ->where('agreement_parties.agreement_id', $documentModel->agreement_id)
                    ->get()
                : MediationContractParty::leftJoin('users', 'mediation_contract_parties.user_id', '=', 'users.user_id')
                    ->select('users.data', 'mediation_contract_parties.attorney_data')
                    ->where('mediation_contract_parties.mediation_contract_id', $documentModel->mediation_contract_id)
                    ->get();

            foreach ($partiesCollection as $party) {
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
                    if (strlen($cleanPhone) >= 4 && substr($cleanPhone, -4) === $request->phone) {
                        $isAuthorized = true;
                        break;
                    }
                }
            }

            if (!$isAuthorized) {
                return response()->json(['message' => 'Access denied'], 403);
            }
        }

        // Если не подошел ни токен, ни телефон
        if (!$isAuthorized) {
            return response()->json([
                'message' => 'Unauthorized',
                'phone' => 'required'
            ], 401);
        }

        // 4. Отдача файла
        $baseFolder = $request->document === 'agreement'
            ? 'app/public/agreements'
            : 'app/public/agreements/contracts';

        $path = storage_path($baseFolder . '/' . $request->type . '/' . $request->uuid . '.pdf');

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
}