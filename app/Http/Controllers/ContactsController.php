<?php

namespace App\Http\Controllers;

use App\Models\OperatorDetails;

// Контакты и реквизиты владельца платформы: они опубликованы на сайте, вход не нужен
class ContactsController extends Controller
{
    public function show()
    {
        $details = OperatorDetails::current();

        return $details
            ? response()->json($details->forSite())
            : response()->json(['message' => 'Not found'], 404);
    }
}
