<?php

namespace App\Http\Controllers;

use App\Models\Language;
use App\Services\MediatorCatalog;
use Illuminate\Http\Request;

// Каталог медиаторов на главной: открыт всем, без входа
class CatalogController extends Controller
{
    private $catalog;

    public function __construct(MediatorCatalog $catalog)
    {
        $this->catalog = $catalog;
    }

    public function index(Request $request)
    {
        $tag = in_array($request->lang, ['ru', 'kk'], true) ? $request->lang : 'ru';

        return response()->json([
            'mediators' => $this->catalog->list(Language::where('lang_tag', $tag)->firstOrFail()),
        ], 200);
    }

    // Телефон — по кнопке, а не в общем списке: так его труднее собрать роботом
    public function phone(int $id)
    {
        $phone = $this->catalog->phone($id);

        if (!$phone) {
            return response()->json(['message' => 'Not found'], 404);
        }

        return response()->json([
            'phone' => $phone,
            'digits' => preg_replace('/\D/', '', $phone),
        ], 200);
    }
}
