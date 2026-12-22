<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Данные владельца платформы (ИП) — единственная строка operator_details.
 * После их изменения неподписанные договоры присоединения собираются заново, подписанные не меняются.
 */
class OperatorDetails extends Model
{
    protected $table = 'operator_details';
    protected $casts = ['vat_percent' => 'float'];

    // Поля формы «Данные ИП»
    const FIELDS = [
        'owner_name', 'owner_short', 'iin', 'legal_name_ru', 'legal_name_kk', 'legal_name_full_ru', 'legal_name_full_kk',
        'email', 'phone', 'postal_code', 'city_ru', 'city_kk', 'street_ru', 'street_kk',
        'legal_address_ru', 'legal_address_kk', 'fact_address_ru', 'fact_address_kk', 'map_link',
        'bank_name_ru', 'bank_name_kk', 'bank_bik', 'bank_iik', 'vat_percent',
    ];

    public static function current(): ?self
    {
        return self::orderBy('id')->first();
    }

    /** Для сайта: в этом виде данные ждёт $contacts. Банковские реквизиты открыто не отдаём */
    public function forSite(): array
    {
        $langs = fn (string $field) => ['ru' => $this->{$field . '_ru'}, 'kk' => $this->{$field . '_kk'}];

        return [
            'email' => $this->email,
            'phone' => $this->phone,
            'phone_format' => $this->phoneFormat(),
            'bin' => $this->iin,
            'postal_code' => $this->postal_code,
            'founder' => $this->owner_name,
            'founder_short' => $this->owner_short,
            'legal_name' => $langs('legal_name'),
            'legal_name_full' => $langs('legal_name_full'),
            'city' => $langs('city'),
            'street' => $langs('street'),
            'legal_address' => $langs('legal_address') + ['map_link' => $this->map_link],
            'fact_address' => $langs('fact_address'),
        ];
    }

    /** Для договора присоединения; null — данных не хватает, заключать договор не с кем */
    public function forContract(): ?array
    {
        $data = [
            'name' => $this->owner_name,
            'iin' => $this->iin,
            'city' => $this->city_ru,
            'address' => $this->legal_address_ru,
            'city_kk' => $this->city_kk,
            'address_kk' => $this->legal_address_kk,
            'contacts' => $this->phone && $this->email ? $this->phoneFormat() . ', ' . $this->email : null,
        ];

        return count(array_filter($data)) === count($data) ? $data : null;
    }

    // +77013814026 → +7 (701) 381 4026
    private function phoneFormat(): string
    {
        return preg_replace('/^\+?7(\d{3})(\d{3})(\d{4})$/', '+7 ($1) $2 $3', (string) $this->phone);
    }
}
