<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Поля «Предоплата» и «Вознаграждение» убраны: суммы медиатор пишет прямо в тексте договора.
 * В сохранённых шаблонах договоров метки {prepayment} и {award} заменяем пропусками
 * «_______ тенге» / «_______ теңге» — иначе в новом договоре по такому шаблону
 * на месте суммы осталась бы сама метка.
 *
 * Уже созданные договоры не трогаем: у них суммы сохранены, метки подставляются при генерации PDF.
 */
class ReplaceAmountTokensInContractTemplates extends Migration
{
    private const LANG_KK = 1;

    public function up()
    {
        DB::table('custom_mediation_contract_templates')
            ->whereNotNull('data')
            ->orderBy('template_id')
            ->get(['template_id', 'data', 'lang_id'])
            ->each(function ($template) {
                try {
                    $json = Crypt::decryptString($template->data);
                } catch (\Throwable $e) {
                    return; // не расшифровывается — не трогаем
                }

                if (strpos($json, '{prepayment}') === false && strpos($json, '{award}') === false) {
                    return;
                }

                $blank = (int) $template->lang_id === self::LANG_KK ? '_______ теңге' : '_______ тенге';
                $points = json_decode($json, true);

                if (!is_array($points)) {
                    return;
                }

                DB::table('custom_mediation_contract_templates')
                    ->where('template_id', $template->template_id)
                    ->update([
                        'data' => Crypt::encryptString(json_encode($this->replaceTokens($points, $blank))),
                    ]);
            });
    }

    public function down()
    {
        // Пропуски нельзя отличить от вписанных вручную — обратно не меняем
    }

    private function replaceTokens(array $points, $blank)
    {
        foreach ($points as $i => $point) {
            if (isset($point['content']) && is_string($point['content'])) {
                $points[$i]['content'] = str_replace(['{prepayment}', '{award}'], $blank, $point['content']);
            }

            if (!empty($point['children']) && is_array($point['children'])) {
                $points[$i]['children'] = $this->replaceTokens($point['children'], $blank);
            }
        }

        return $points;
    }
}
