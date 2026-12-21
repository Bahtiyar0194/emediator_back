<?php

namespace App\Http\Controllers;

use App\Models\OperatorDetails;
use Illuminate\Http\Request;
use Validator;

// Форма «Данные ИП» — только владелец (маршруты в группе owner)
class OperatorDetailsController extends Controller
{
    public function show()
    {
        return response()->json($this->format(OperatorDetails::current() ?? new OperatorDetails()));
    }

    public function update(Request $request)
    {
        app()->setLocale(in_array($request->lang, ['ru', 'kk'], true) ? $request->lang : 'ru');

        $input = array_map(fn ($value) => is_string($value) ? trim($value) : $value, $request->only(OperatorDetails::FIELDS));
        $input['vat_percent'] = str_replace(',', '.', (string) ($input['vat_percent'] ?? '')) ?: null;

        $validator = Validator::make($input, [
            'owner_name' => 'required|string|max:255',
            'owner_short' => 'required|string|max:255',
            'iin' => ['required', function ($attribute, $value, $fail) {
                if (!$this->isValidIin($value)) {
                    $fail(__('operator.iin_invalid'));
                }
            }],
            'legal_name_ru' => 'required|string|max:255',
            'legal_name_kk' => 'required|string|max:255',
            'legal_name_full_ru' => 'required|string|max:255',
            'legal_name_full_kk' => 'required|string|max:255',
            'email' => 'required|string|email|max:100',
            'phone' => ['required', 'regex:/^\+7\s*\(?\d{3}\)?[\s-]*\d{3}[\s-]*\d{2}[\s-]*\d{2}$/D'],
            'postal_code' => 'required|regex:/^\d{6}$/D',
            'city_ru' => 'required|string|max:100',
            'city_kk' => 'required|string|max:100',
            'street_ru' => 'required|string|max:255',
            'street_kk' => 'required|string|max:255',
            'legal_address_ru' => 'required|string|max:500',
            'legal_address_kk' => 'required|string|max:500',
            'fact_address_ru' => 'required|string|max:500',
            'fact_address_kk' => 'required|string|max:500',
            // Только http(s), не javascript:
            'map_link' => ['nullable', 'string', 'max:255', 'regex:~^https?://[^\s]+\.[^\s]+$~iuD'],
            'bank_name_ru' => 'nullable|string|max:255',
            'bank_name_kk' => 'nullable|string|max:255',
            'bank_bik' => 'nullable|regex:/^[A-Z0-9]{8}$/D',
            'bank_iik' => 'nullable|regex:/^KZ[A-Z0-9]{18}$/D',
            'vat_percent' => 'nullable|numeric|between:0,100',
        ], [
            'string' => __('operator.text_invalid'),
            'max' => __('operator.too_long'),
            'email.email' => __('operator.email_invalid'),
            'phone.regex' => __('operator.phone_invalid'),
            'postal_code.regex' => __('operator.postal_code_invalid'),
            'map_link.regex' => __('operator.map_link_invalid'),
            'bank_bik.regex' => __('operator.bank_bik_invalid'),
            'bank_iik.regex' => __('operator.bank_iik_invalid'),
            'vat_percent.*' => __('operator.vat_invalid'),
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $details = OperatorDetails::current() ?? new OperatorDetails();

        foreach (OperatorDetails::FIELDS as $field) {
            $details->$field = ($input[$field] ?? null) === '' ? null : ($input[$field] ?? null);
        }

        $details->phone = '+' . preg_replace('/\D/', '', $input['phone']);
        $details->save();

        return response()->json($this->format($details->refresh()) + ['contacts' => $details->forSite()]);
    }

    private function format(OperatorDetails $details): array
    {
        return ['details' => $details->only(OperatorDetails::FIELDS), 'updated_at' => $details->updated_at];
    }

    // Контрольная цифра ИИН/БИН: опечатка попала бы в договоры
    private function isValidIin($iin): bool
    {
        if (!is_string($iin) || !preg_match('/^\d{12}$/D', $iin)) {
            return false;
        }

        foreach ([[1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11], [3, 4, 5, 6, 7, 8, 9, 10, 11, 1, 2]] as $weights) {
            $sum = 0;

            foreach ($weights as $i => $weight) {
                $sum += $weight * (int) $iin[$i];
            }

            if ($sum % 11 < 10) {
                return $sum % 11 === (int) $iin[11];
            }
        }

        return false;
    }
}
