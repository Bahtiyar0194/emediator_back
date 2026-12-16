<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Http;

/**
 * SIGEX в памяти: вход, QR eGov Mobile и подписи документов. Наружу ничего не уходит:
 * запрос на незнакомый адрес роняет тест.
 *
 * Вместо настоящей подписи — строка «sign:ИИН:ФАМИЛИЯ ИМЯ:ОТЧЕСТВО» (см. signature()).
 */
class FakeSigex
{
    const API = 'https://sigex.kz/api';

    /** id документа SIGEX => ['signers' => ИИН, 'data' => байты PDF, 'signatures' => [...]] */
    public $documents = [];

    /** Что отправили в приложение eGov: адрес QR => данные документа */
    public $qr = [];

    /** Подпись, которую «поставит» человек в приложении */
    public $phoneSignature;

    public static function fake(): self
    {
        $sigex = new self();

        Http::fake(function ($request) use ($sigex) {
            [$status, $body] = $sigex->respond($request->method(), $request->url(), $request);

            return Http::response($body, $status);
        });

        return $sigex;
    }

    public static function signature(array $person): string
    {
        return implode(':', ['sign', $person['iin'], "{$person['last_name']} {$person['first_name']}", $person['given_name'] ?? '']);
    }

    private function respond(string $method, string $url, $request): array
    {
        if (strpos($url, self::API) !== 0) {
            throw new \RuntimeException("Тест обратился наружу: $url");
        }

        $path = trim(substr($url, strlen(self::API)), '/');

        if ($path === 'auth') {
            return isset($request['signature']) ? $this->login($request['signature']) : [200, ['nonce' => base64_encode(random_bytes(16))]];
        }

        if ($path === 'egovQr') {
            return [200, ['expireAt' => 1, 'signURL' => self::API . '/egovQr/q' . (count($this->qr) + 1), 'dataURL' => self::API . '/egovQr/d']];
        }

        if (strpos($path, 'egovQr/') === 0) {
            if ($method === 'POST') {
                $this->qr[$url] = $request['documentsToSign'][0]['document']['file']['data'];
                return [200, ['signURL' => $url]];
            }

            return [200, ['documentsToSign' => [['document' => ['file' => ['data' => $this->phoneSignature]]]]]];
        }

        if ($path === '') {
            $id = 'doc' . (count($this->documents) + 1);
            $this->documents[$id] = [
                'signers' => array_map(function ($row) {
                    return substr($row['iin'], 3);
                }, $request['settings']['signersRequirements']),
                'data' => null,
                'signatures' => [],
            ];

            return $this->addSignature($id, $request['signature']);
        }

        [$id, $action] = array_pad(explode('/', $path), 2, null);

        if (!isset($this->documents[$id])) {
            return [404, ['message' => 'Document not found']];
        }

        if ($action === 'data') {
            $this->documents[$id]['data'] = $request->body();
            return [200, ['documentId' => $id]];
        }

        if ($action === 'buildEzSigner') {
            return [200, ['signature' => base64_encode('CMS:' . $request->body())]];
        }

        return $method === 'GET'
            ? [200, ['documentId' => $id, 'signatures' => $this->documents[$id]['signatures']]]
            : $this->addSignature($id, $request['signature']);
    }

    private function login(string $signature): array
    {
        $signer = $this->signer($signature);

        return $signer ? [200, $signer] : [400, ['message' => 'Bad signature']];
    }

    private function addSignature(string $id, string $signature): array
    {
        $signer = $this->signer($signature);

        if (!$signer || !in_array(substr($signer['userId'], 3), $this->documents[$id]['signers'], true)) {
            return [400, ['message' => 'Signer is not allowed']];
        }

        if (in_array($signer['userId'], array_column($this->documents[$id]['signatures'], 'userId'), true)) {
            return [400, ['message' => 'Already signed']];
        }

        $this->documents[$id]['signatures'][] = $signer + [
            'signId' => count($this->documents[$id]['signatures']) + 1,
            'storedAt' => now()->getTimestamp() * 1000,
            'serialNumber' => '1A2B3C',
        ];

        return [200, ['documentId' => $id, 'signId' => count($this->documents[$id]['signatures'])]];
    }

    private function signer(string $signature): ?array
    {
        $parts = explode(':', $signature);

        return $parts[0] === 'sign' && count($parts) === 4
            ? ['userId' => 'IIN' . $parts[1], 'subject' => "CN={$parts[2]},SURNAME=" . explode(' ', $parts[2])[0] . ",SERIALNUMBER=IIN{$parts[1]},C=KZ,GIVENNAME={$parts[3]}"]
            : null;
    }
}
