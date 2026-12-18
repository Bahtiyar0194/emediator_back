<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\DatabaseTestCase;

/**
 * Замена ссылки на утративший силу закон об ЭЦП на Цифровой кодекс РК (п. 2 ст. 49).
 */
class DigitalCodeMigrationTest extends DatabaseTestCase
{
    private const RU_OLD = "Согласно п.1 ст.10 Закона об электронном документе и электронной цифровой подписи РК,\n\"Электронная цифровая подпись\" равнозначна собственноручной подписи подписывающего лица и\nвлечет одинаковые юридические последствия\".";

    private const KK_OLD = '«Электрондық құжат және электрондық цифрлық қолтаңба туралы» ҚР Заңының 10-бабының 1-тармағына сәйкес «Электрондық цифрлық қолтаңба» қол қоюшы тұлғаның өз қолымен қойған қолтаңбасына тең және бірдей заңдық салдарға әкеп соғады.';

    private function migrate(): void
    {
        if (!class_exists(\ReplaceEdsLawWithDigitalCode::class, false)) {
            require_once database_path('migrations/2026_12_18_120000_replace_eds_law_with_digital_code.php');
        }

        (new \ReplaceEdsLawWithDigitalCode())->up();
    }

    private function point(string $table, string $content, int $lang): int
    {
        return DB::table($table)->insertGetId([
            'content' => $content, 'content_type' => 'point', 'lang_id' => $lang, 'show_status_id' => 1, 'sort_num' => 99,
        ]);
    }

    public function test_typical_points_and_user_templates_get_the_digital_code()
    {
        $user = $this->createUser(self::USER)->user_id;

        $points = [
            ['agreement_typical_points', $this->point('agreement_typical_points', self::RU_OLD, 2), 'Цифрового кодекса'],
            ['agreement_typical_points', $this->point('agreement_typical_points', self::KK_OLD, 1), 'Цифрлық кодексінің'],
            ['mediation_contract_typical_points', $this->point('mediation_contract_typical_points', self::RU_OLD, 2), 'Цифрового кодекса'],
            ['mediation_contract_typical_points', $this->point('mediation_contract_typical_points', self::KK_OLD, 1), 'Цифрлық кодексінің'],
        ];
        $other = $this->point('agreement_typical_points', 'Другой пункт', 2);

        // Шаблон пользователя: пункт с изменённым текстом — меняется только ссылка
        $data = [[
            'point_id' => 1,
            'content' => '<p>Мой текст</p>',
            'children' => [['point_id' => 2, 'content' => '<p>Согласно п.1 ст.10 Закона об электронном документе и электронной цифровой подписи РК, ЭЦП — как подпись от руки.</p>']],
        ]];
        $template = DB::table('custom_agreement_templates')->insertGetId([
            'template_name' => 'Мой', 'user_id' => $user, 'lang_id' => 2, 'status_type_id' => 1,
            'data' => Crypt::encryptString(json_encode($data)),
        ]);

        $this->migrate();

        foreach ($points as [$table, $id, $expected]) {
            $content = DB::table($table)->where('point_id', $id)->value('content');
            $this->assertStringContainsString($expected, $content);
            $this->assertStringContainsString('49', $content);
            $this->assertStringNotContainsString('ст.10', $content);
            $this->assertStringNotContainsString('10-бабының', $content);
        }

        $this->assertSame('Другой пункт', DB::table('agreement_typical_points')->where('point_id', $other)->value('content'));

        $saved = json_decode(Crypt::decryptString(DB::table('custom_agreement_templates')->where('template_id', $template)->value('data')), true);
        $this->assertSame('<p>Мой текст</p>', $saved[0]['content']);
        $this->assertSame('<p>Согласно п.2 ст.49 Цифрового кодекса Республики Казахстан, ЭЦП — как подпись от руки.</p>', $saved[0]['children'][0]['content']);
    }
}
