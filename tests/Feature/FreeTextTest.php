<?php

namespace Tests\Feature;

use App\Support\DocumentFiles;
use App\Support\PointHtml;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\DatabaseTestCase;

/**
 * Документ свободным текстом: одно окно вместо пунктов ([{free: true, content}]).
 */
class FreeTextTest extends DatabaseTestCase
{
    const HTML = '<h2 style="text-align: center">1. ПРЕДМЕТ ДОГОВОРА</h2>'
        . '<p style="text-align: justify">1.1. Сторона поручает, а <strong>Медиатор</strong> принимает обязательства. Ұзақ қазақша мәтін.</p><p></p>'
        . '<ol start="3"><li><p>Третий пункт списка</p><ol><li><p>Вложенный</p></li></ol></li><li><p style="text-align: center">Четвёртый</p></li></ol>'
        . '<ul><li><p>Маркер</p></li></ul>'
        . '<table style="min-width: 50px"><tbody><tr><td colspan="1"><p>Срок</p></td><td><p>Сумма</p></td></tr></tbody></table>';

    private function free(string $html = self::HTML, array $extra = []): array
    {
        return [['point_id' => 1, 'free' => true, 'content' => $html, 'children' => []] + $extra];
    }

    private function save(array $overrides, int $status = 200)
    {
        $mediator = $this->userId(self::MEDIATOR) ?: $this->createMediator()->user_id;

        return $this->loginAs(self::USER)
            ->postJson('/api/v1/agreement/save', $this->form($mediator, $overrides))
            ->assertStatus($status);
    }

    public function test_both_documents_are_saved_rendered_and_signed_as_free_text()
    {
        $uuid = $this->save([
            'agreement_type_id' => 27,
            'points' => $this->free(),
            // Лишние элементы и опасная разметка не сохраняются
            'contract_points' => array_merge($this->free(self::HTML . '<img src="http://evil.test/x.png"><script>alert(1)</script>'), [
                ['content' => '<p>Лишний пункт</p>', 'children' => []],
            ]),
        ])->json('uuid');

        $response = $this->postJson("/api/v1/agreement/get/$uuid", ['lang' => 'ru'])->assertOk();

        foreach (['agreement.points', 'contract.data.points'] as $path) {
            $points = $response->json($path);
            $this->assertCount(1, $points, $path);
            $this->assertTrue($points[0]['free']);
            $this->assertStringContainsString('start="3"', $points[0]['content']);
            $this->assertStringContainsString('text-align: center', $points[0]['content']);
            $this->assertStringNotContainsString('evil', $points[0]['content']);
            $this->assertStringNotContainsString('script', $points[0]['content']);
        }

        foreach ([self::USER, self::SECOND, self::MEDIATOR] as $person) {
            $this->sign($uuid, 'contract', $person)->assertOk();
            $this->sign($uuid, 'agreement', $person)->assertOk();
        }

        foreach (['agreement' => $uuid, 'contract' => DB::table('mediation_contracts')->value('uuid')] as $type => $id) {
            $pdf = DocumentFiles::get($type, 'signed', $id);
            $this->assertStringStartsWith('%PDF', $pdf);

            if ($dir = getenv('PDF_DUMP_DIR')) {
                File::ensureDirectoryExists($dir);
                File::put("$dir/free-$type.pdf", $pdf);
            }
        }
    }

    public function test_the_mode_can_be_changed_until_the_contract_is_signed()
    {
        $uuid = $this->save(['agreement_type_id' => 27, 'points' => $this->free()])->json('uuid');
        $points = [['content' => '<p>Снова по пунктам</p>', 'children' => []]];

        $this->save(['uuid' => $uuid, 'agreement_type_id' => 27, 'points' => $points, 'contract_points' => $this->free()]);
        $response = $this->postJson("/api/v1/agreement/get/$uuid", ['lang' => 'ru'])->assertOk();
        $this->assertArrayNotHasKey('free', $response->json('agreement.points.0'));
        $this->assertTrue($response->json('contract.data.points.0.free'));

        // Подписанный договор остаётся в своём режиме
        $this->sign($uuid, 'contract', self::USER)->assertOk();
        $this->save(['uuid' => $uuid, 'agreement_type_id' => 27, 'points' => $points, 'contract_points' => $points]);
        $this->assertTrue($this->postJson("/api/v1/agreement/get/$uuid", ['lang' => 'ru'])->json('contract.data.points.0.free'));
    }

    public function test_empty_text_is_rejected()
    {
        $empty = $this->free('<p>&nbsp;</p><p></p>');

        $this->assertSame([__('agreement.contract_text_empty')], $this->save(['contract_points' => $empty], 422)->json('contract_points'));
        $this->assertSame([__('agreement.agreement_text_empty')], $this->save(['agreement_type_id' => 27, 'points' => $empty], 422)->json('points'));
    }

    public function test_templates_keep_the_mode()
    {
        $this->save([
            'agreement_type_id' => 27,
            'points' => $this->free(),
            'custom_template' => ['save' => true, 'name' => 'свободный'],
            'contract_points' => $this->free(),
            'contract_template' => ['save' => true, 'name' => 'свободный договор'],
        ]);

        $this->assertTrue($this->getJson('/api/v1/agreement/get_my_templates')->assertOk()->json('0.data.0.free'));
        $this->assertTrue($this->getJson('/api/v1/agreement/get_my_contract_templates')->assertOk()->json('0.data.0.free'));
    }

    public function test_html_for_pdf()
    {
        $html = PointHtml::forFreeText(self::HTML);

        $this->assertStringContainsString('<li>Третий пункт списка<ol>', $html);
        $this->assertStringContainsString('<li style="text-align: center">Четвёртый</li>', $html);
        $this->assertStringContainsString('counter-reset: item 2', $html);
        $this->assertStringContainsString('<table class="bordered">', $html);
        $this->assertStringNotContainsString('<p></p>', $html);
        $this->assertSame('<p>Текст</p>', PointHtml::forFreeText('<p>Текст</p><p></p><p>&nbsp;</p>'));
        $this->assertFalse(PointHtml::isFree([['content' => 'x', 'children' => []]]));
        $this->assertFalse(PointHtml::isFree(null));
    }
}
