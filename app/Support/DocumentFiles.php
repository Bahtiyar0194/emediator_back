<?php

namespace App\Support;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;

/**
 * PDF договоров и соглашений на диске — только в зашифрованном виде (AES-256, ключ APP_KEY).
 *
 * Хранятся вне storage/app/public: веб-сервер их не отдаёт ни при каком storage:link,
 * получить файл можно только через API с проверкой доступа.
 *
 *   storage/app/private/documents/{agreement|contract|joining}/{original|signed}/{uuid}.pdf.enc
 *
 * original — ровно те байты, которые подписаны в SIGEX: их нельзя пересобирать.
 * signed   — копия со штампами подписей и QR, пересобирается после каждой подписи.
 *
 * Старые открытые файлы (storage/app/public/agreements/...) читаются, пока их не перенесёт
 * команда documents:encrypt-files; при записи новой версии старый файл удаляется.
 */
class DocumentFiles
{
    const DOCUMENTS = ['agreement', 'contract'];
    // Договор присоединения медиатора: старых открытых файлов у него не было
    const JOINING = 'joining';
    const VERSIONS = ['original', 'signed'];

    public static function path(string $document, string $version, string $uuid): string
    {
        self::validate($document, $version, $uuid);

        return storage_path("app/private/documents/{$document}/{$version}/{$uuid}.pdf.enc");
    }

    /** Прежнее место: открытый PDF в публичной папке */
    public static function legacyPath(string $document, string $version, string $uuid): ?string
    {
        self::validate($document, $version, $uuid);

        if ($document === self::JOINING) {
            return null;
        }

        $base = $document === 'agreement' ? 'app/public/agreements' : 'app/public/agreements/contracts';

        return storage_path("{$base}/{$version}/{$uuid}.pdf");
    }

    public static function put(string $document, string $version, string $uuid, string $bytes): void
    {
        $path = self::path($document, $version, $uuid);
        $dir = dirname($path);

        if (!File::isDirectory($dir)) {
            File::makeDirectory($dir, 0750, true);
        }

        // Сначала во временный файл, потом переименование: читатель не увидит недописанный файл
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        File::put($tmp, Crypt::encryptString($bytes));
        @chmod($tmp, 0640);

        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException("Не удалось сохранить файл документа {$uuid}");
        }

        $legacy = self::legacyPath($document, $version, $uuid);

        if ($legacy && File::exists($legacy)) {
            File::delete($legacy);
        }
    }

    /** Содержимое PDF или null, если файла нет */
    public static function get(string $document, string $version, string $uuid): ?string
    {
        $path = self::path($document, $version, $uuid);

        if (File::exists($path)) {
            return Crypt::decryptString(File::get($path));
        }

        $legacy = self::legacyPath($document, $version, $uuid);

        return $legacy && File::exists($legacy) ? File::get($legacy) : null;
    }

    public static function exists(string $document, string $version, string $uuid): bool
    {
        $legacy = self::legacyPath($document, $version, $uuid);

        return File::exists(self::path($document, $version, $uuid)) || ($legacy && File::exists($legacy));
    }

    /** Удаляет обе версии (оригинал и подписанную), в том числе старые открытые файлы */
    public static function deleteAll(string $document, string $uuid): void
    {
        foreach (self::VERSIONS as $version) {
            foreach ([self::path($document, $version, $uuid), self::legacyPath($document, $version, $uuid)] as $file) {
                if ($file && File::exists($file)) {
                    File::delete($file);
                }
            }
        }
    }

    private static function validate(string $document, string $version, string $uuid): void
    {
        if (!in_array($document, array_merge(self::DOCUMENTS, [self::JOINING]), true) || !in_array($version, self::VERSIONS, true)) {
            throw new InvalidArgumentException('Unknown document file type');
        }

        // uuid попадает в путь — только буквы, цифры и дефис (защита от ../)
        if (!preg_match('/^[A-Za-z0-9-]{8,64}$/', $uuid)) {
            throw new InvalidArgumentException('Invalid document uuid');
        }
    }
}
