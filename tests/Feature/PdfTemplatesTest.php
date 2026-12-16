<?php

namespace Tests\Feature;

use App\Support\DocumentFiles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\DatabaseTestCase;

/**
 * Все шаблоны PDF на обоих языках. Чтобы сравнить вид документов до и после обновления
 * библиотек, задайте PDF_DUMP_DIR — готовые файлы сохранятся туда.
 *
 * Около трёх минут; без них: phpunit --exclude-group pdf
 *
 */
#[Group('pdf')]
class PdfTemplatesTest extends DatabaseTestCase
{
    public static function templates(): array
    {
        $cases = [];

        foreach (['debt_receipt', 'debt_contract', 'rent_car', 'alimony', 'custom_text'] as $name) {
            foreach (['ru', 'kk'] as $lang) {
                $cases["$name $lang"] = [$name, $lang];
            }
        }

        return $cases;
    }

    #[DataProvider('templates')]
    public function test_template(string $name, string $lang)
    {
        $mediator = $this->createMediator();

        $uuid = $this->loginAs(self::USER)->postJson('/api/v1/agreement/save', $this->form($mediator->user_id, $this->documentData($name) + [
            'agreement_lang' => $lang,
            'contract_lang' => $lang,
            'agreement_parties' => [
                $this->withAttorney($this->party(self::USER, '+7 (701) 111-22-33')),
                $this->companyParty(self::SECOND, '+7 (702) 444-55-66'),
            ],
            // Договор — полный типовой текст
            'contract_points' => $this->typicalContract($lang === 'kk' ? 1 : 2),
        ]))->assertOk()->json('uuid');

        foreach ([self::ATTORNEY, self::SECOND, self::MEDIATOR] as $person) {
            $this->sign($uuid, 'agreement', $person)->assertOk();
            $this->sign($uuid, 'contract', $person)->assertOk();
        }

        $contract = DB::table('mediation_contracts')->value('uuid');

        foreach (['agreement' => $uuid, 'contract' => $contract] as $type => $id) {
            foreach (['original', 'signed'] as $version) {
                $pdf = DocumentFiles::get($type, $version, $id);
                $this->assertStringStartsWith('%PDF', $pdf);
                $this->assertStringContainsString('%%EOF', substr($pdf, -32));
                $this->assertGreaterThan(0, preg_match_all('~/Type /Page\b~', $pdf));
                // QR-коды: две стороны, медиатор и ссылка на документ. Если библиотека не смогла
                // прочитать картинку, вместо неё рисуется рамка, и картинок в файле нет
                $this->assertSame($version === 'signed' ? 4 : 0, substr_count($pdf, '/Subtype /Image'), "QR-коды: $name $lang $type $version");
                $this->dump("$name-$lang-$type-$version.pdf", $pdf);
            }
        }
    }

    private function documentData(string $name): array
    {
        $child = ['first_name' => 'Айша', 'last_name' => 'Тестова', 'given_name' => null, 'birth_date' => '2019-05-20'];

        switch ($name) {
            case 'debt_receipt':
                return [];
            case 'debt_contract':
                return ['agreement_data' => ['basis_for_issuing_loan' => 'contract', 'contract_num' => 12, 'contract_date' => '2025-02-03'] + $this->debtData()];
            case 'rent_car':
                return ['agreement_type_id' => 26, 'agreement_data' => [
                    'car_brand' => 'Toyota', 'car_model' => 'Camry', 'state_registration_number' => '000AAA02',
                    'vin_code' => 'JT000000000000000', 'year_of_release' => '2020', 'body_color_id' => 1,
                    'car_amount' => '9 500 000', 'payment_format' => 'monthly', 'rent_amount' => '250 000',
                    'rent_start_date' => '2026-07-01', 'rent_period' => '6',
                ]];
            case 'alimony':
                return ['agreement_type_id' => 21, 'agreement_data' => [
                    'monthly_amount' => '80 000', 'start_payment_date' => '2026-07-05',
                    'children' => [$child, ['first_name' => 'Арман', 'given_name' => 'Айдарович'] + $child],
                ]];
            default:
                return ['agreement_type_id' => 27, 'points' => [
                    ['content' => '<p>Первый пункт с <strong>выделением</strong> и ұзақ қазақша мәтін.</p>', 'children' => [
                        ['content' => '<p>Вложенный пункт.</p>', 'children' => []],
                    ]],
                    ['content' => '<table><tbody><tr><td>Срок</td><td>Сумма</td></tr><tr><td>10 июля</td><td>50 000</td></tr></tbody></table>', 'children' => []],
                ]];
        }
    }

    private function typicalContract(int $langId): array
    {
        return DB::table('mediation_contract_typical_points')->where('lang_id', $langId)->get()
            ->map(function ($row) {
                return ['content' => $row->content, 'children' => []];
            })->all();
    }

    private function dump(string $file, string $pdf): void
    {
        if ($dir = getenv('PDF_DUMP_DIR')) {
            File::ensureDirectoryExists($dir);
            File::put("$dir/$file", $pdf);
        }
    }
}
