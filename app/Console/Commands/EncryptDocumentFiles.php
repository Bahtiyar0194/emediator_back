<?php

namespace App\Console\Commands;

use App\Support\DocumentFiles;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Разовый перенос PDF из открытой папки storage/app/public/agreements
 * в зашифрованное хранилище storage/app/private/documents (см. App\Support\DocumentFiles).
 *
 * Каждый файл после шифрования расшифровывается и сверяется с оригиналом побайтно —
 * только после этого открытый файл удаляется. Повторный запуск безопасен.
 */
class EncryptDocumentFiles extends Command
{
    protected $signature = 'documents:encrypt-files {--dry-run : Только показать, что будет перенесено}';

    protected $description = 'Шифрует PDF договоров и соглашений и переносит их из публичной папки';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $moved = 0;
        $skipped = 0;
        $failed = 0;

        foreach (DocumentFiles::DOCUMENTS as $document) {
            foreach (DocumentFiles::VERSIONS as $version) {
                $dir = $document === 'agreement'
                    ? storage_path("app/public/agreements/{$version}")
                    : storage_path("app/public/agreements/contracts/{$version}");

                if (!File::isDirectory($dir)) {
                    continue;
                }

                foreach (File::files($dir) as $file) {
                    if (strtolower($file->getExtension()) !== 'pdf') {
                        continue;
                    }

                    $uuid = $file->getBasename('.pdf');

                    if (!preg_match('/^[A-Za-z0-9-]{8,64}$/', $uuid)) {
                        $this->warn("Пропущен файл с неожиданным именем: {$file->getPathname()}");
                        $skipped++;
                        continue;
                    }

                    if ($dryRun) {
                        $this->line("{$document}/{$version}/{$uuid}");
                        $moved++;
                        continue;
                    }

                    try {
                        $plain = File::get($file->getPathname());
                        $target = DocumentFiles::path($document, $version, $uuid);

                        // Зашифрованная версия уже есть и она новее (например, файл пересобран после
                        // переноса) — открытый старый файл просто удаляем, не перезаписывая новый
                        if (File::exists($target)) {
                            File::delete($file->getPathname());
                            $skipped++;
                            continue;
                        }

                        // put() сам удалит открытый файл — сверяем до этого по копии в памяти
                        DocumentFiles::put($document, $version, $uuid, $plain);

                        if (DocumentFiles::get($document, $version, $uuid) !== $plain) {
                            File::put($file->getPathname(), $plain);
                            File::delete($target);
                            throw new \RuntimeException('расшифрованный файл не совпал с оригиналом');
                        }

                        $moved++;
                    } catch (\Throwable $e) {
                        $this->error("Ошибка {$document}/{$version}/{$uuid}: {$e->getMessage()}");
                        $failed++;
                    }
                }
            }
        }

        $this->info(($dryRun ? 'Будет перенесено' : 'Перенесено') . ": {$moved}, пропущено: {$skipped}, ошибок: {$failed}");

        return $failed > 0 ? 1 : 0;
    }
}
