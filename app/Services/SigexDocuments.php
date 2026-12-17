<?php

namespace App\Services;

use App\Exceptions\SigexException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Документы в SIGEX: регистрация с подписью, загрузка PDF, список подписей, файл .cms.
 * Ошибки SIGEX — SigexException с его текстом (его можно показать пользователю).
 */
class SigexDocuments
{
    private $alerts;

    public function __construct(ErrorAlerts $alerts)
    {
        $this->alerts = $alerts;
    }

    /**
     * Создать документ с первой подписью и передать PDF на проверку.
     *
     * @param string[] $iins кто может подписать
     * @return string id документа в SIGEX
     */
    public function create(string $title, string $signature, array $iins, string $pdf): string
    {
        $signers = array_map(function ($iin) {
            return ['iin' => 'IIN' . $iin];
        }, $iins);

        $response = $this->request('POST', '', [
            'title' => $title,
            'signType' => 'cms',
            'signature' => $signature,
            'settings' => $this->settings($signers),
        ]);

        $this->upload($response['documentId'], $pdf);

        return $response['documentId'];
    }

    public function addSignature(string $documentId, string $signature): void
    {
        $this->request('POST', "/$documentId", ['signType' => 'cms', 'signature' => $signature]);
    }

    public function signatures(string $documentId): array
    {
        return $this->request('GET', "/$documentId")['signatures'];
    }

    // Файл .cms: документ вместе со всеми подписями
    public function cms(string $documentId, string $pdf): string
    {
        $response = $this->sendFile("/$documentId/buildEzSigner", $pdf);
        $json = $response->json();

        if (!$response->successful() || isset($json['message'])) {
            throw new SigexException($json['message'] ?? 'Unknown error');
        }

        return base64_decode($json['signature']);
    }

    private function settings(array $signers): array
    {
        return [
            'private' => false,
            'signaturesLimit' => count($signers),
            'switchToPrivateAfterLimitReached' => false,
            'unique' => ['iin'],
            'signersRequirements' => $signers,
            'strictSignersRequirements' => true,
            'publicDuringPreregistration' => false,
            'publicWhileLessThanSignatures' => 0,
            'documentAccess' => [],
            'forceArchive' => false,
            'tempStorageAfterRegistration' => 0,
        ];
    }

    private function request(string $method, string $path, array $data = [])
    {
        $url = config('constants.sigex_api') . $path;
        $response = Http::withHeaders(['Content-Type' => 'application/json'])->$method($url, $data);
        $json = $response->json();

        if (!$response->successful() || isset($json['message'])) {
            // В лог — без самих подписей и данных документа: только что именно отправляли
            Log::error('Sigex Request Failed', [
                'url' => $url,
                'method' => $method,
                'status' => $response->status(),
                'fields' => array_keys($data),
                'response' => $json,
            ]);

            // 4xx — ошибка подписанта (не тот ключ, истёк сертификат), об этом не сообщаем
            if ($response->serverError()) {
                $this->alerts->failure('SIGEX не работает', ['Подписание, код ' . $response->status()]);
            }

            throw new SigexException($json['message'] ?? 'Sigex error');
        }

        return $json;
    }

    private function upload(string $documentId, string $pdf): void
    {
        $response = $this->sendFile("/$documentId/data", $pdf);
        $json = $response->json();

        if ($response->serverError()) {
            $this->alerts->failure('SIGEX не работает', ['Отправка документа, код ' . $response->status()]);
        }

        if (!$response->successful() || isset($json['message'])) {
            throw new SigexException($json['message'] ?? 'Upload error');
        }
    }

    private function sendFile(string $path, string $bytes)
    {
        return Http::withHeaders([
            'Content-Type' => 'application/octet-stream',
            'Content-Length' => strlen($bytes),
        ])->withBody($bytes, 'application/octet-stream')->post(config('constants.sigex_api') . $path);
    }
}
