<?php

namespace App\Support;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;

/**
 * Сканы сертификатов медиаторов — только в зашифрованном виде, как документы (DocumentFiles):
 *   storage/app/private/certificates/{имя}.enc
 * Получить файл можно только через API: владелец или администратор.
 */
class CertificateFiles
{
    // Тип определяется по содержимому, а не по имени файла
    const TYPES = ['application/pdf', 'image/jpeg', 'image/png'];

    // Сохраняет файл и возвращает его имя
    public static function put(string $bytes): string
    {
        $name = bin2hex(random_bytes(16));
        $path = self::path($name);

        File::ensureDirectoryExists(dirname($path), 0750);

        if (File::put($path, Crypt::encryptString($bytes)) === false) {
            throw new \RuntimeException('Не удалось сохранить скан сертификата');
        }

        @chmod($path, 0640);

        return $name;
    }

    public static function get(string $name): ?string
    {
        $path = self::path($name);

        return File::exists($path) ? Crypt::decryptString(File::get($path)) : null;
    }

    public static function delete(?string $name): void
    {
        if ($name) {
            File::delete(self::path($name));
        }
    }

    private static function path(string $name): string
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $name)) {
            throw new InvalidArgumentException('Invalid certificate file name');
        }

        return storage_path("app/private/certificates/{$name}.enc");
    }
}
