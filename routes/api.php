<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

use App\Http\Controllers\AuthController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\RatingController;
use App\Http\Controllers\LocationController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\AgreementController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\CabinetController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\ContactsController;
use App\Http\Controllers\JoiningContractController;
use App\Http\Controllers\MediatorApplicationController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OperatorDetailsController;
use App\Http\Controllers\TelegramController;
/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

Route::group([
    'middleware' => 'api',
    'prefix' => 'v1'
], function ($router) {

    Route::get('/health', [HealthController::class, 'show']);

    // Запрашивает сервер сайта за всех посетителей с одного IP, поэтому без общего лимита
    Route::get('/contacts', [ContactsController::class, 'show'])->withoutMiddleware('throttle:api');

    // Каталог медиаторов на главной: без входа; телефон — по кнопке, с отдельным лимитом
    Route::get('/catalog/mediators', [CatalogController::class, 'index']);
    Route::get('/catalog/mediators/{id}/phone', [CatalogController::class, 'phone'])->whereNumber('id')->middleware('throttle:20,1');

    // Вебхук бота уведомлений: Telegram шлёт с нескольких адресов за всех людей — свой лимит
    Route::post('/telegram/webhook', [TelegramController::class, 'webhook'])
        ->withoutMiddleware('throttle:api')->middleware('throttle:600,1')->name('telegram.webhook');

    Route::group([
        'prefix' => 'auth'
    ], function ($router) {
        // Вход и подпись через SIGEX: ограничение частоты с одного IP (каждый вызов — запрос к SIGEX
        // и строка в temp_sign_tokens). by_token опрашивается раз в 1,5 с — ему лимит выше
        Route::middleware('throttle:30,1')->group(function () {
            Route::post('/get_token', [AuthController::class, 'get_token']);
            Route::post('/get_qr', [AuthController::class, 'get_qr']);
            Route::post('/send_qr', [AuthController::class, 'send_qr']);
            Route::post('/sign_qr', [AuthController::class, 'sign_qr']);
            Route::post('/login', [AuthController::class, 'login']);
        });
        Route::post('/by_token', [AuthController::class, 'by_token'])->middleware('throttle:60,1');

        // Фото профилей: в списке их десятки, поэтому без общего лимита запросов
        Route::get('/get_avatar/{file}', [CabinetController::class, 'avatar'])
            ->where('file', \App\Support\Avatars::NAME)
            ->withoutMiddleware('throttle:api');

        Route::group(['middleware' => ['auth:sanctum']], function () {
            Route::post('/sign_return', [AuthController::class, 'sign_return']);
            Route::get('/me', [AuthController::class, 'me']);
            Route::post('/change_mode/{role_type_id}', [AuthController::class, 'change_mode']);
            Route::post('/change_language/{lang_tag}', [AuthController::class, 'change_language']);
            //Route::post('/change_mode/{role_type_id}', [AuthController::class, 'change_mode']);
            //Route::post('/change_language/{lang_tag}', [AuthController::class, 'change_language']);
            //Route::post('/change_theme/{theme_slug}', [AuthController::class, 'change_theme']);
            //Route::post('/change_location/{location_id}', [AuthController::class, 'change_location']);
            // Route::post('/update', [AuthController::class, 'update']);
            // Route::post('/change_password', [AuthController::class, 'change_password']);
            Route::post('/logout', [AuthController::class, 'logout']);
        });
    });

    Route::group([
        'prefix' => 'users'
    ], function ($router) {
        Route::group(['middleware' => ['auth:sanctum']], function () {
            // Подстановка стороны по ИИН в форме соглашения — любому вошедшему,
            // но с ограничением частоты: иначе ИИН можно перебирать
            Route::get('/get/{iin}', [UserController::class, 'get_by_iin'])->middleware('throttle:30,1');

            // Просмотр пользователей — администраторы, правка карточек и ролей — только
            // главный администратор и владелец (проверка на сервере)
            Route::group(['middleware' => ['admin']], function () {
                Route::post('/get', [UserController::class, 'get']);
                Route::post('/get/{user_id}', [UserController::class, 'get_user']);
                Route::post('/get_user_attributes', [UserController::class, 'get_user_attributes']);
                Route::post('/update', [UserController::class, 'update_user'])->middleware('super_admin');
            });
        });
    });

    // Уведомления в кабинете («колокольчик») — свои у каждого вошедшего
    Route::group([
        'prefix' => 'notifications',
        'middleware' => ['auth:sanctum'],
    ], function ($router) {
        Route::get('/', [NotificationController::class, 'index']);
        Route::post('/read_all', [NotificationController::class, 'readAll']);
        Route::post('/{id}/read', [NotificationController::class, 'read'])->whereNumber('id');
        // Подключение к своему каналу Reverb
        Route::post('/socket_auth', [NotificationController::class, 'socketAuth'])->middleware('throttle:30,1');
    });

    Route::group([
        'prefix' => 'agreement'
    ], function ($router) {
        Route::group(['middleware' => ['auth:sanctum']], function () {
            Route::get('/get_attributes', [AgreementController::class, 'get_attributes']);
            Route::get('/get_my_templates', [AgreementController::class, 'get_my_templates']);
            Route::post('/agreement_templates/{template_id}/rename', [AgreementController::class, 'rename_agreement_template']);
            Route::post('/agreement_templates/{template_id}/delete', [AgreementController::class, 'delete_agreement_template']);
            Route::get('/get_my_contract_templates', [AgreementController::class, 'get_my_contract_templates']);
            Route::post('/contract_templates/{template_id}/rename', [AgreementController::class, 'rename_contract_template']);
            Route::post('/contract_templates/{template_id}/delete', [AgreementController::class, 'delete_contract_template']);
            Route::post('/get', [AgreementController::class, 'get_agreements']);
            Route::post('/save', [AgreementController::class, 'save']);
            Route::post('/sign/{uuid}', [AgreementController::class, 'sign']);
            Route::post('/get/{uuid}', [AgreementController::class, 'get_agreement']);
            Route::post('/rate/{uuid}', [RatingController::class, 'rate'])->middleware('throttle:20,1');
            Route::get('/cms/{type}/{uuid}', [AgreementController::class, 'get_cms_file']);
        });
    });

    // Оценки медиаторов: проверка и исключение (пункт 8.7) — владелец и главный администратор
    Route::group([
        'prefix' => 'ratings',
        'middleware' => ['auth:sanctum', 'super_admin'],
    ], function ($router) {
        Route::get('/user/{user_id}', [RatingController::class, 'forUser'])->whereNumber('user_id');
        Route::post('/{id}/exclude', [RatingController::class, 'exclude'])->whereNumber('id');
    });

    // Пакеты подписей: свой баланс — любому вошедшему, пакеты пользователей и начисления — только главный администратор
    Route::group([
        'prefix' => 'billing',
        'middleware' => ['auth:sanctum'],
    ], function ($router) {
        Route::get('/me', [BillingController::class, 'me']);
        Route::post('/order', [BillingController::class, 'order']);
        Route::post('/order/{order_id}/cancel', [BillingController::class, 'cancelOwn']);

        // Пакеты пользователей, начисления и страница «Заказы подписей» с тарифами — только главный администратор
        Route::group(['middleware' => ['super_admin']], function () {
            Route::get('/user/{user_id}', [BillingController::class, 'user']);
            Route::post('/add', [BillingController::class, 'add']);
            Route::get('/orders', [BillingController::class, 'orders']);
            Route::get('/orders/pending-count', [BillingController::class, 'pendingCount']);
            Route::post('/orders/{order_id}/approve', [BillingController::class, 'approve']);
            Route::post('/orders/{order_id}/cancel', [BillingController::class, 'cancel']);
            Route::get('/packages', [BillingController::class, 'packages']);
            Route::post('/packages', [BillingController::class, 'savePackage']);
            Route::post('/packages/{package_id}', [BillingController::class, 'savePackage']);
            Route::post('/packages/{package_id}/delete', [BillingController::class, 'deletePackage']);
        });
    });

    // Личный кабинет: фото и заявка медиатора
    Route::group([
        'prefix' => 'cabinet',
        'middleware' => ['auth:sanctum'],
    ], function ($router) {
        Route::get('/profile', [CabinetController::class, 'profile']);
        Route::post('/application', [CabinetController::class, 'submit'])->middleware('throttle:10,1');
        Route::post('/application/withdraw', [CabinetController::class, 'withdraw']);
        Route::get('/certificate', [CabinetController::class, 'certificate']);
        Route::post('/catalog', [CabinetController::class, 'catalog'])->middleware('throttle:20,1');
        Route::post('/email_notifications', [CabinetController::class, 'emailNotifications'])->middleware('throttle:20,1');
        Route::post('/name_genitive', [CabinetController::class, 'nameGenitive'])->middleware('throttle:20,1');
        Route::post('/leave', [CabinetController::class, 'leave'])->middleware('throttle:5,1');
        Route::post('/avatar', [CabinetController::class, 'uploadAvatar'])->middleware('throttle:10,1');
        Route::post('/avatar/delete', [CabinetController::class, 'deleteAvatar']);

        // Уведомления в Telegram
        Route::get('/telegram', [TelegramController::class, 'show']);
        Route::post('/telegram/link', [TelegramController::class, 'link'])->middleware('throttle:10,1');
        Route::post('/telegram/settings', [TelegramController::class, 'settings'])->middleware('throttle:30,1');
        Route::post('/telegram/unlink', [TelegramController::class, 'unlink'])->middleware('throttle:10,1');
    });

    // Договор присоединения медиатора: подписывает он сам, смотрит ещё и главный администратор
    Route::group([
        'prefix' => 'joining_contract',
        'middleware' => ['auth:sanctum'],
    ], function ($router) {
        Route::post('/', [JoiningContractController::class, 'prepare'])->middleware('throttle:10,1');
        Route::get('/{uuid}/file', [JoiningContractController::class, 'file']);
        Route::get('/{uuid}/cms', [JoiningContractController::class, 'cms'])->middleware('throttle:10,1');
        Route::post('/{uuid}/sign', [JoiningContractController::class, 'sign'])->middleware('throttle:10,1');
    });

    // Проверка заявок медиаторов — только главный администратор
    Route::group([
        'prefix' => 'mediator_applications',
        'middleware' => ['auth:sanctum', 'super_admin'],
    ], function ($router) {
        Route::get('/', [MediatorApplicationController::class, 'index']);
        Route::get('/pending-count', [MediatorApplicationController::class, 'pendingCount']);
        Route::get('/{id}/certificate', [MediatorApplicationController::class, 'certificate']);
        Route::post('/{id}/approve', [MediatorApplicationController::class, 'approve']);
        Route::post('/{id}/decline', [MediatorApplicationController::class, 'decline']);
    });

    // Данные ИП для сайта и договора присоединения — только владелец
    Route::group([
        'prefix' => 'operator',
        'middleware' => ['auth:sanctum', 'owner'],
    ], function ($router) {
        Route::get('/', [OperatorDetailsController::class, 'show']);
        Route::post('/', [OperatorDetailsController::class, 'update']);
    });

    // Отчёты — только главный администратор
    Route::group([
        'prefix' => 'reports',
        'middleware' => ['auth:sanctum', 'super_admin'],
    ], function ($router) {
        Route::get('/mediators', [ReportController::class, 'mediators']);
    });

    Route::group([
        'prefix' => 'document'
    ], function ($router) {
        Route::get('/get/{uuid}', [DocumentController::class, 'get_document'])->middleware('throttle:10,1'); // проверка по телефону — 10 попыток в минуту
        Route::get('/get_file/{document}/{type}/{uuid}', [DocumentController::class, 'get_file'])->middleware('throttle:10,1'); // 10 попыток на одну минуту
    });
});