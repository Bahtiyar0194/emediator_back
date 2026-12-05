<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Ошибка, которую вернул SIGEX (например, «подпись не того ИИН»).
 * Её текст можно показать пользователю; остальные исключения — только в лог.
 */
class SigexException extends RuntimeException
{
}
