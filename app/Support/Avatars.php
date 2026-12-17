<?php

namespace App\Support;

use Illuminate\Support\Facades\File;

/**
 * Фото профиля: storage/app/private/avatars/{случайное имя}.jpg, отдаётся по GET auth/get_avatar/{имя}.
 *
 * Присланную картинку всегда рисуем заново (GD): в сохранённом файле нет ни геометок
 * и прочих EXIF-данных, ни постороннего содержимого.
 */
class Avatars
{
    const SIZE = 640;
    const MAX_SIDE = 4000; // больше — слишком много памяти на распаковку
    const NAME = '[a-f0-9]{32}\.jpg';

    /** Имя сохранённого файла или null, если это не картинка */
    public static function put(string $bytes): ?string
    {
        $info = @getimagesizefromstring($bytes);

        if (!$info || max($info[0], $info[1]) > self::MAX_SIDE) {
            return null;
        }

        $source = @imagecreatefromstring($bytes);

        if (!$source) {
            return null;
        }

        // Квадрат из середины; маленькую картинку не растягиваем
        [$width, $height] = $info;
        $side = min($width, $height);
        $size = min($side, self::SIZE);
        $image = imagecreatetruecolor($size, $size);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imagecopyresampled(
            $image, $source, 0, 0,
            intdiv($width - $side, 2), intdiv($height - $side, 2),
            $size, $size, $side, $side
        );

        $name = bin2hex(random_bytes(16)) . '.jpg';
        $path = self::path($name);
        File::ensureDirectoryExists(dirname($path), 0750);

        if (!imagejpeg($image, $path, 88)) {
            throw new \RuntimeException('Не удалось сохранить фото');
        }

        @chmod($path, 0640);

        return $name;
    }

    /** Путь к файлу или null */
    public static function find(string $name): ?string
    {
        $path = self::path($name);

        return $path && File::exists($path) ? $path : null;
    }

    public static function delete(?string $name): void
    {
        if ($name && $path = self::path($name)) {
            File::delete($path);
        }
    }

    private static function path(string $name): ?string
    {
        return preg_match('/^' . self::NAME . '$/D', $name) ? storage_path('app/private/avatars/' . $name) : null;
    }
}
