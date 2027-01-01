<?php

namespace App\Http\Controllers;

use App\Models\Language;
use App\Models\User;
use App\Services\EmailNotifier;
use App\Services\ErrorAlerts;
use App\Services\UserNotifier;
use App\Services\TelegramNotifier;
use App\Services\JoiningContractNotices;
use App\Services\JoiningContracts;
use App\Services\LocationService;
use App\Services\MediatorApplications;
use App\Services\MediatorCatalog;
use App\Services\MediatorLeaving;
use App\Support\Avatars;
use App\Support\CertificateFiles;
use App\Support\RussianNames;
use App\Models\Mediator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Validator;

/**
 * Личный кабинет: фото профиля и заявка медиатора.
 * Проверка заявок администратором — MediatorApplicationController.
 */
class CabinetController extends Controller
{
    const MAX_FILE_KB = 5120;

    private $applications;

    public function __construct(MediatorApplications $applications)
    {
        $this->applications = $applications;
    }

    public function profile(Request $request, LocationService $locations, JoiningContracts $contracts)
    {
        $user = auth()->user();
        $data = $user->data ? json_decode(Crypt::decryptString($user->data)) : null;

        return response()->json([
            'contacts' => [
                'phone' => $data->phone ?? null,
                'email' => $data->email ?? null,
                'location_id' => $data->location->id ?? null,
            ],
            'mediator' => $this->applications->mediator($user),
            // ФИО в родительном падеже для соглашений: null — не медиатор
            'name_genitive' => $this->genitiveBlock($user),
            'application' => $this->applications->latest($user->user_id),
            'contract' => $contracts->forProfile($user),
            // Срок подписания для действующего медиатора: ['due', 'overdue'] или null
            'contract_notice' => app(JoiningContractNotices::class)->forUser($user),
            'contract_enabled' => JoiningContracts::enabled(),
            // Каталог на главной: согласие, показывается ли профиль и чего не хватает
            'catalog' => app(MediatorCatalog::class)->forProfile($user),
            // Завершить деятельность (пункт 10.2): null — кнопки нет; иначе незавершённые документы
            'leave' => app(MediatorLeaving::class)->forProfile($user, $this->language($request)),
            // Уведомления на почту: null — письма на сервере выключены
            'email_notifications' => $this->emailNotificationsBlock($user, $data),
            // Уведомления в Telegram: null — бот на сервере не настроен
            'telegram' => app(TelegramNotifier::class)->forProfile($user, $request->lang === 'kk' ? 'kk' : 'ru'),
            'has_certificate' => (bool) $this->applications->currentCertificate($user->user_id),
            'languages' => MediatorApplications::LANGUAGES,
            'specializations' => MediatorApplications::SPECIALIZATIONS,
            'locations' => $locations->get_locations($this->language($request)),
        ], 200);
    }

    public function submit(Request $request)
    {
        $this->language($request);
        $userId = auth()->id();

        $validator = Validator::make($request->all(), [
            'phone' => ['required', 'string', 'max:30', function ($attribute, $value, $fail) {
                if (!preg_match('/^7\d{10}$/D', preg_replace('/\D/', '', (string) $value))) {
                    $fail(__('mediator.phone_invalid'));
                }
            }],
            'email' => 'required|string|email|max:100',
            'location_id' => ['required', 'integer', function ($attribute, $value, $fail) {
                // Город или район, а не страна и не область
                if (!DB::table('locations')->where('location_id', $value)->exists()
                    || DB::table('locations')->where('parent_id', $value)->exists()) {
                    $fail(__('mediator.location_invalid'));
                }
            }],
            'association_name_short' => 'required|string|between:2,200',
            'association_name_full' => 'required|string|between:2,200',
            'cert_num' => 'required|string|max:100',
            'cert_date' => 'required|date_format:Y-m-d|after:2000-01-01|before_or_equal:today',
            // Ссылку открывает администратор: только http(s), не javascript:
            'registry_url' => ['nullable', 'string', 'max:500', 'regex:~^https?://[^\s]+\.[^\s]+$~iuD'],
            'languages' => 'required|array|min:1',
            'languages.*' => Rule::in(MediatorApplications::LANGUAGES),
            'specializations' => 'required|array|min:1',
            'specializations.*' => Rule::in(MediatorApplications::SPECIALIZATIONS),
            'about' => 'nullable|string|max:1000',
            'consent' => 'accepted',
            'certificate' => [
                Rule::requiredIf(!$this->applications->currentCertificate($userId)),
                'nullable', 'file',
                'mimetypes:' . implode(',', CertificateFiles::TYPES),
                'max:' . self::MAX_FILE_KB,
            ],
        ], [
            'certificate.required' => __('mediator.certificate_required'),
            'certificate.uploaded' => __('mediator.certificate_size'),
            'certificate.max' => __('mediator.certificate_size'),
            'certificate.mimetypes' => __('mediator.certificate_type'),
            'cert_date.date_format' => __('mediator.cert_date_invalid'),
            'cert_date.after' => __('mediator.cert_date_invalid'),
            'cert_date.before_or_equal' => __('mediator.cert_date_invalid'),
            'registry_url.regex' => __('mediator.registry_url_invalid'),
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $text = function ($field) use ($request) {
            return trim((string) $request->input($field)) ?: null;
        };

        // Порядок — как в списках, без повторов
        $chosen = function ($field, $options) use ($request) {
            return array_values(array_intersect($options, (array) $request->input($field)));
        };

        $locationId = (int) $request->location_id;

        $result = $this->applications->submit($userId, [
            'phone' => $text('phone'),
            'email' => $text('email'),
            'location_id' => $locationId,
            'is_district' => DB::table('locations as l')
                ->join('types_of_locations as t', 't.location_type_id', '=', 'l.location_type_id')
                ->where('l.location_id', $locationId)
                ->value('t.location_type_slug') === 'district',
            'association_name_short' => $text('association_name_short'),
            'association_name_full' => $text('association_name_full'),
            'cert_num' => $text('cert_num'),
            'cert_date' => $request->cert_date,
            'registry_url' => $text('registry_url'),
            'languages' => $chosen('languages', MediatorApplications::LANGUAGES),
            'specializations' => $chosen('specializations', MediatorApplications::SPECIALIZATIONS),
            'about' => $text('about'),
        ], $request->hasFile('certificate') ? $request->file('certificate')->get() : null);

        if (is_string($result)) {
            return response()->json(['message' => __($result)], 422);
        }

        $this->notifyAdmin($result['id']);
        app(UserNotifier::class)->applicationNew((int) $userId);

        return response()->json($result, 200);
    }

    // Согласие на публикацию в каталоге: включить или отозвать (договор присоединения, 8.1 и 8.3)
    public function catalog(Request $request, MediatorCatalog $catalog)
    {
        $this->language($request);

        $validator = Validator::make($request->all(), ['visible' => 'required|boolean']);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $user = auth()->user();

        if (!$catalog->setVisible($user, $request->boolean('visible'))) {
            return response()->json(['message' => __('mediator.catalog_not_mediator')], 422);
        }

        return response()->json(['catalog' => $catalog->forProfile($user->fresh())], 200);
    }

    // Включить или выключить уведомления на почту
    public function emailNotifications(Request $request)
    {
        $this->language($request);

        $validator = Validator::make($request->all(), ['enabled' => 'required|boolean']);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $user = auth()->user();
        $data = $user->data ? json_decode(Crypt::decryptString($user->data)) : null;

        if (!$this->emailNotificationsBlock($user, $data)) {
            return response()->json(['message' => __('mediator.email_notifications_unavailable')], 422);
        }

        $user->email_notifications = $request->boolean('enabled');
        $user->save();

        return response()->json(['email_notifications' => $this->emailNotificationsBlock($user, $data)], 200);
    }

    /**
     * Медиатор исправляет ФИО в родительном падеже («с участием медиатора …» в соглашении).
     * Пусто или совпадает с предложенным по правилам — храним null, и дальше действует склонение по правилам.
     */
    public function nameGenitive(Request $request)
    {
        $this->language($request);

        $validator = Validator::make($request->all(), ['value' => 'nullable|string|max:255']);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $user = auth()->user();
        $mediator = $user->hasRole('mediator') ? Mediator::where('user_id', $user->user_id)->orderBy('id')->first() : null;

        if (!$mediator) {
            return response()->json(['message' => __('mediator.name_genitive_not_mediator')], 422);
        }

        $value = trim(preg_replace('/\s+/u', ' ', (string) $request->input('value')));
        $auto = $this->autoGenitive($user);

        DB::table('mediators')->where('id', $mediator->id)
            ->update(['name_genitive' => $value === '' || $value === $auto ? null : $value, 'updated_at' => now()]);

        return response()->json(['name_genitive' => $this->genitiveBlock($user)], 200);
    }

    // Медиатор завершает деятельность на платформе (договор присоединения, пункт 10.2)
    public function leave(Request $request, MediatorLeaving $leaving)
    {
        $this->language($request);

        $validator = Validator::make($request->all(), ['confirm' => 'accepted']);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        if ($error = $leaving->leave(auth()->user())) {
            return response()->json(['message' => __($error)], 422);
        }

        return response()->json(['status' => 'success'], 200);
    }

    public function withdraw(Request $request)
    {
        $this->language($request);

        if ($error = $this->applications->withdraw(auth()->id())) {
            return response()->json(['message' => __($error)], 422);
        }

        return response()->json(['ok' => true], 200);
    }

    // Свой скан: из последней заявки или действующий
    public function certificate()
    {
        return self::certificateResponse($this->applications->currentCertificate(auth()->id()));
    }

    public static function certificateResponse(?string $file)
    {
        $bytes = $file ? CertificateFiles::get($file) : null;

        if ($bytes === null) {
            return response()->json(['message' => 'File not found'], 404);
        }

        $type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);

        return response($bytes, 200, [
            'Content-Type' => in_array($type, CertificateFiles::TYPES, true) ? $type : 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /* ---------- Фото ---------- */

    public function uploadAvatar(Request $request)
    {
        $this->language($request);

        $validator = Validator::make($request->all(), [
            'photo' => 'required|file|mimetypes:image/jpeg,image/png|max:' . self::MAX_FILE_KB,
        ]);

        $name = $validator->fails() ? null : Avatars::put($request->file('photo')->get());

        if (!$name) {
            return response()->json(['message' => __('mediator.photo_invalid')], 422);
        }

        return $this->saveAvatar($name);
    }

    public function deleteAvatar()
    {
        return $this->saveAvatar(null);
    }

    // Фото по случайному имени: <img> не передаёт токен входа
    public function avatar(string $file)
    {
        $path = Avatars::find($file);

        if (!$path) {
            return response()->json(['message' => 'File not found'], 404);
        }

        // Новое фото получает новое имя — это можно хранить в кеше браузера
        return response()->file($path, [
            'Content-Type' => 'image/jpeg',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'public, max-age=31536000, immutable',
        ]);
    }

    private function saveAvatar(?string $name)
    {
        $user = User::findOrFail(auth()->id());
        $old = $user->avatar;
        $user->avatar = $name;
        $user->save();
        Avatars::delete($old);

        return response()->json(['avatar' => $name], 200);
    }

    /* ---------- Вспомогательное ---------- */

    // ['value' => что пойдёт в документ, 'auto' => по правилам, 'custom' => исправлено медиатором] или null
    /**
     * Блок «Уведомления на почту», когда письма включены на сервере. types — о чём пишем:
     * медиатору — очередь подписать и договор присоединения, всем — начисление подписей
     */
    private function emailNotificationsBlock(User $user, $data): ?array
    {
        if (!EmailNotifier::enabled()) {
            return null;
        }

        return [
            'enabled' => (bool) ($user->email_notifications ?? true),
            'email' => $data->email ?? null,
            'types' => $this->applications->mediator($user) ? ['turn', 'contract', 'signatures'] : ['signatures'],
        ];
    }

    private function genitiveBlock(User $user): ?array
    {
        if (!$user->hasRole('mediator')) {
            return null;
        }

        $mediator = Mediator::where('user_id', $user->user_id)->orderBy('id')->first();

        if (!$mediator) {
            return null;
        }

        $saved = $mediator->name_genitive;
        $auto = $this->autoGenitive($user);

        return ['value' => $saved ?? $auto, 'auto' => $auto, 'custom' => $saved !== null];
    }

    private function autoGenitive(User $user): string
    {
        return RussianNames::genitive($user->last_name, $user->first_name, $user->given_name, RussianNames::gender($user->iin));
    }

    private function language(Request $request)
    {
        $tag = in_array($request->lang, ['ru', 'kk'], true) ? $request->lang : 'ru';
        app()->setLocale($tag);

        return Language::where('lang_tag', $tag)->firstOrFail();
    }

    // В Telegram — только номер заявки, без данных человека
    private function notifyAdmin(int $id): void
    {
        if (app(ErrorAlerts::class)->enabled()) {
            dispatch(function () use ($id) {
                app(ErrorAlerts::class)->send("📝 Заявка медиатора №{$id} ждёт проверки\nКабинет → Заявки медиаторов");
            })->afterResponse();
        }
    }
}
