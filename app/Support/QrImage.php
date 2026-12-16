<?php

namespace App\Support;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;

/**
 * QR-код в PNG. Точки рисуем сами через GD: один пиксель на точку и увеличение целое число раз —
 * края остаются чёткими, и это намного быстрее рисования через Imagick.
 */
class QrImage
{
    // В PDF один и тот же код стоит и на полях, и у подписи — повторно не рисуем
    private static $cache = [];

    /** $size — желаемая сторона в пикселях (округляется вверх до целого размера точки), $margin — в точках */
    public static function png(string $text, int $size, int $margin = 0): string
    {
        $key = md5("$size|$margin|$text");

        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }

        $matrix = Encoder::encode($text, ErrorCorrectionLevel::L(), 'UTF-8')->getMatrix();
        $modules = $matrix->getWidth();
        $side = $modules + 2 * $margin;

        $image = imagecreate($side, $side);
        imagecolorallocate($image, 255, 255, 255); // первый цвет — фон
        $black = imagecolorallocate($image, 0, 0, 0);

        for ($y = 0; $y < $modules; $y++) {
            for ($x = 0; $x < $modules; $x++) {
                if ($matrix->get($x, $y) === 1) {
                    imagesetpixel($image, $x + $margin, $y + $margin, $black);
                }
            }
        }

        $full = $side * max(1, (int) ceil($size / $side));
        $scaled = imagecreate($full, $full);
        imagecolorallocate($scaled, 255, 255, 255);
        imagecolorallocate($scaled, 0, 0, 0);
        imagecopyresized($scaled, $image, 0, 0, 0, 0, $full, $full, $side, $side);

        ob_start();
        imagepng($scaled);
        $png = ob_get_clean();

        // Долгоживущих процессов у нас нет, но память ограничим
        if (count(self::$cache) >= 50) {
            self::$cache = [];
        }

        return self::$cache[$key] = $png;
    }
}
