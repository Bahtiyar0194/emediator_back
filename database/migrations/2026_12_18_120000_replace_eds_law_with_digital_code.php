<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Закон РК «Об электронном документе и электронной цифровой подписи» утратил силу:
 * с 12 июля 2026 года действует Цифровой кодекс РК (№ 255-VIII от 9 января 2026 года).
 * Равнозначность ЭЦП и собственноручной подписи теперь установлена п. 2 ст. 49 кодекса.
 *
 * Меняем пункт о равнозначности в типовых пунктах соглашения и договора медиации,
 * а в сохранённых шаблонах пользователей — только ссылку на закон (текст вокруг мог быть изменён).
 * Уже созданные и подписанные документы не трогаем.
 */
class ReplaceEdsLawWithDigitalCode extends Migration
{
    private const RU = 'Согласно п.2 ст.49 Цифрового кодекса Республики Казахстан, электронная цифровая подпись равнозначна собственноручной подписи подписывающего лица и имеет равную юридическую силу.';

    private const KK = 'Қазақстан Республикасы Цифрлық кодексінің 49-бабының 2-тармағына сәйкес электрондық цифрлық қолтаңба қол қоюшы тұлғаның өз қолымен қойған қолтаңбасына тең және бірдей заңдық күшке ие.';

    // Старые ссылки в пользовательских шаблонах → новые
    private const REPLACE = [
        '/п\.\s*1\s*ст\.\s*10\s+Закона\s+об\s+электронном\s+документе\s+и\s+электронной\s+цифровой\s+подписи\s+РК/u'
            => 'п.2 ст.49 Цифрового кодекса Республики Казахстан',
        '/«Электрондық\s+құжат\s+және\s+электрондық\s+цифрлық\s+қолтаңба\s+туралы»\s+ҚР\s+Заңының\s+10-бабының\s+1-тармағына/u'
            => 'Қазақстан Республикасы Цифрлық кодексінің 49-бабының 2-тармағына',
    ];

    public function up()
    {
        foreach (['agreement_typical_points', 'mediation_contract_typical_points'] as $table) {
            DB::table($table)
                ->where('content', 'like', '%Закона об электронном документе и электронной цифровой подписи%')
                ->update(['content' => self::RU, 'updated_at' => now()]);

            DB::table($table)
                ->where('content', 'like', '%Электрондық құжат және электрондық цифрлық қолтаңба туралы%')
                ->update(['content' => self::KK, 'updated_at' => now()]);
        }

        foreach (['custom_agreement_templates', 'custom_mediation_contract_templates'] as $table) {
            DB::table($table)
                ->whereNotNull('data')
                ->orderBy('template_id')
                ->get(['template_id', 'data'])
                ->each(function ($template) use ($table) {
                    try {
                        $points = json_decode(Crypt::decryptString($template->data), true);
                    } catch (\Throwable $e) {
                        return; // не расшифровывается — не трогаем
                    }

                    if (!is_array($points)) {
                        return;
                    }

                    $changed = false;
                    $points = $this->replaceLaw($points, $changed);

                    if ($changed) {
                        DB::table($table)
                            ->where('template_id', $template->template_id)
                            ->update(['data' => Crypt::encryptString(json_encode($points))]);
                    }
                });
        }
    }

    public function down()
    {
        // Ссылку на утративший силу закон обратно не возвращаем
    }

    private function replaceLaw(array $points, bool &$changed): array
    {
        foreach ($points as $i => $point) {
            if (isset($point['content']) && is_string($point['content'])) {
                $content = preg_replace(array_keys(self::REPLACE), array_values(self::REPLACE), $point['content']);

                if ($content !== null && $content !== $point['content']) {
                    $points[$i]['content'] = $content;
                    $changed = true;
                }
            }

            if (!empty($point['children']) && is_array($point['children'])) {
                $points[$i]['children'] = $this->replaceLaw($point['children'], $changed);
            }
        }

        return $points;
    }
}
