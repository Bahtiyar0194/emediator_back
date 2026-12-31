<?php

namespace App\Http\Controllers;
use Illuminate\Support\Facades\Crypt;

use App\Models\User;
use App\Models\Mediator;
use App\Models\UserRole;
use App\Models\RoleType;
use App\Models\Language;

use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use DB;
use Validator;

use App\Services\JoiningContractNotices;
use App\Services\JoiningContracts;
use App\Services\LocationService;
use App\Services\MediatorApplications;

class UserController extends Controller
{
    // Статус записи медиатора: действующий / снятый (не предлагается для новых соглашений)
    const STATUS_DISABLED = 2;

    private $locationService;

    public function __construct(LocationService $locationService){
        $this->locationService = $locationService;
    }

    public function get_user_attributes(Request $request)
    {
        $language = Language::where('lang_tag', '=', $request->lang)->first();

        // Получаем статусы пользователя
        $statuses = DB::table('users')
            ->leftJoin('types_of_status', 'users.status_type_id', '=', 'types_of_status.status_type_id')
            ->leftJoin('types_of_status_lang', 'types_of_status.status_type_id', '=', 'types_of_status_lang.status_type_id')
            ->where('types_of_status_lang.lang_id', '=', $language->lang_id)
            ->select(
                'users.status_type_id',
                'types_of_status_lang.status_type_name'
            )
            ->groupBy('users.status_type_id', 'types_of_status_lang.status_type_name')
            ->get();

        // Формируем запрос для получения ролей
        $roles = DB::table('types_of_user_roles')
            ->leftJoin('types_of_user_roles_lang', 'types_of_user_roles.role_type_id', '=', 'types_of_user_roles_lang.role_type_id')
            ->where('types_of_user_roles_lang.lang_id', '=', $language->lang_id)
            ->select(
                'types_of_user_roles.role_type_id',
                'types_of_user_roles_lang.user_role_type_name'
            )
            ->orderByRaw(RoleType::ORDER);

        // Получаем список ролей
        $rolesList = $roles->get();

        $locations = $this->locationService->get_locations($language);

        // Создаем объект для возвращаемых данных
        $attributes = new \stdClass();
        $attributes->user_statuses = $statuses;
        $attributes->user_roles = $rolesList;
        $attributes->locations = $locations;
        // Показывать ли фильтр по договору присоединения
        $attributes->joining_contract = $this->canSeeJoiningContracts();

        // Возвращаем данные в JSON-формате
        return response()->json($attributes, 200);
    }

    /**
     * Подстановка стороны по ИИН в форме соглашения.
     *
     * Данные (ФИО, телефон, адрес) отдаём, только если человек уже был в одном
     * соглашении с тем, кто ищет: прежние клиенты медиатора подставляются, а
     * перебором ИИН нельзя собрать контакты чужих людей. Для «чужого» ИИН ответ
     * тот же, что для несуществующего, — не раскрываем даже, есть ли человек в системе.
     */
    public function get_by_iin(Request $request){
        $iin = trim((string) $request->iin);
        $authUser = auth()->user();

        $user = User::select(
            'user_id',
            'iin',
            'last_name',
            'first_name',
            'given_name',
            'data'
        )
        ->where('iin', '=', $iin)
        ->first();

        if (!$user || !$this->canSeeContacts($authUser, $user->user_id)) {
            return response()->json(['user' => null], 200);
        }

        $data = $user->data ? json_decode(Crypt::decryptString($user->data), true) : null;

        // Доверенность (данные третьего человека — представителя) и выбор «участвует
        // в договоре» относятся к прошлому соглашению, а не к человеку — не отдаём
        if (is_array($data)) {
            unset($data['attorney'], $data['contract']);
        }

        return response()->json([
            'user' => [
                'iin' => $user->iin,
                'last_name' => $user->last_name,
                'first_name' => $user->first_name,
                'given_name' => $user->given_name,
                'data' => $data,
            ],
        ], 200);
    }

    // Видит ли пользователь контакты человека: сам он, администратор или
    // участник (сторона, представитель, медиатор, инициатор) общего соглашения
    private function canSeeContacts($authUser, $personId): bool
    {
        if ((int) $authUser->user_id === (int) $personId || $authUser->hasRole(['super_admin', 'admin'])) {
            return true;
        }

        $me = (int) $authUser->user_id;
        $person = (int) $personId;

        $sharedAsParty = DB::table('agreement_parties as mine')
            ->join('agreement_parties as theirs', 'theirs.agreement_id', '=', 'mine.agreement_id')
            ->where(function ($query) use ($me) {
                $query->where('mine.user_id', $me)->orWhere('mine.representative_id', $me);
            })
            ->where(function ($query) use ($person) {
                $query->where('theirs.user_id', $person)->orWhere('theirs.representative_id', $person);
            })
            ->exists();

        if ($sharedAsParty) {
            return true;
        }

        return DB::table('agreements as a')
            ->join('agreement_parties as theirs', 'theirs.agreement_id', '=', 'a.agreement_id')
            ->where('a.initiator_id', $me)
            ->where(function ($query) use ($person) {
                $query->where('theirs.user_id', $person)->orWhere('theirs.representative_id', $person);
            })
            ->exists();
    }

    public function get(Request $request){
        
        $language = Language::where('lang_tag', '=', $request->lang)->first();
        // Получаем параметры лимита на страницу
        $per_page = $request->per_page ? $request->per_page : 10;

        // Получаем параметры сортировки
        // Сортировка — только по известным колонкам таблицы пользователей (имя колонки идёт в SQL)
        $sortable = [
            'users.last_name', 'users.iin', 'users.email', 'users.phone', 'users.created_at',
            'types_of_status_lang.status_type_name',
        ];
        $sortKey = in_array($request->input('sort_key'), $sortable, true) ? $request->input('sort_key') : 'users.created_at';
        $sortDirection = $request->input('sort_direction') === 'desc' ? 'desc' : 'asc';

        $users = User::leftJoin('types_of_status', 'users.status_type_id', '=', 'types_of_status.status_type_id')
            ->leftJoin('types_of_status_lang', 'types_of_status.status_type_id', '=', 'types_of_status_lang.status_type_id')
            ->where('types_of_status_lang.lang_id', '=', $language->lang_id)
            ->select(
                'users.user_id',
                'users.first_name',
                'users.last_name',
                'users.iin',
                'users.avatar',
                'users.data',
                'users.created_at',
                'types_of_status_lang.status_type_name',
                'types_of_status.color as status_color',
            );

        // Почта и телефон лежат в зашифрованных данных: ищем и сортируем по ним отдельно (paginateByContacts)
        $contactSort = ['users.email' => 'email', 'users.phone' => 'phone'][$sortKey] ?? null;

        if (!$contactSort) {
            $users->orderBy($sortKey, $sortDirection);
        }

        // Применяем фильтрацию по параметрам из запроса
        $user_fio = $request->user;
        $iin = $request->iin;
        $email = $request->email;
        $phone = $request->phone;
        $statuses_id = $request->statuses;
        $roles_id = $request->roles;
        $created_at_from = $request->created_at_from;
        $created_at_to = $request->created_at_to;

        // Фильтрация по ФИО пользователя
        if (!empty($user_fio)) {
            $users->whereRaw("CONCAT(users.last_name, ' ', users.first_name) LIKE ?", ['%' . $user_fio . '%']);
        }

        // Фильтрация по ИИН
        if (!empty($iin)) {
            $users->where('users.iin', 'LIKE', '%' . $iin . '%');
        }

        // Фильтрация по статусу
        if (!empty($statuses_id)) {
            $users->whereIn('users.status_type_id', $statuses_id);
        }

        // Фильтрация по роли
        if (!empty($roles_id)) {
            // Подзапрос, а не join: человек с несколькими выбранными ролями — одна строка
            $users->whereIn('users.user_id', UserRole::whereIn('role_type_id', (array) $roles_id)->select('user_id'));
        }

        // Договор присоединения: не подписан (unsigned) или просрочен (overdue) — только главному администратору и владельцу
        if ($this->canSeeJoiningContracts() && $request->joining_contract === 'unsigned') {
            $users->whereIn('users.user_id', app(JoiningContracts::class)->unsignedMediators()->select('user_id'));
        } elseif ($this->canSeeJoiningContracts() && $request->joining_contract === 'overdue') {
            $users->whereIn('users.user_id', app(JoiningContractNotices::class)->overdueIds());
        }

        // Фильтрация по дате создания
        if ($created_at_from && $created_at_to) {
            $users->whereBetween('users.created_at', [$created_at_from . ' 00:00:00', $created_at_to . ' 23:59:59']);
        } elseif ($created_at_from) {
            $users->where('users.created_at', '>=', $created_at_from . ' 00:00:00');
        } elseif ($created_at_to) {
            $users->where('users.created_at', '<=', $created_at_to . ' 23:59:59');
        }
        
        $paginatedUsers = $contactSort || !empty($email) || !empty($phone)
            ? $this->paginateByContacts($users, (string) $email, (string) $phone, $contactSort, $sortDirection, (int) $per_page)
            : $users->paginate($per_page);
        $paginatedUsers->onEachSide(1);

        // Теперь модифицируем коллекцию
        $paginatedUsers->getCollection()->transform(function ($user) {

            if(isset($user->data)){
                $user_data = json_decode(Crypt::decryptString($user->data));

                $user->email = $user_data->email ?? '';
                $user->phone = $user_data->phone ?? '';

                $user->data = null;
            }
            
            return $user;
        });
        
        return response()->json($paginatedUsers, 200);
    }

    /**
     * Страница списка с поиском или сортировкой по почте и телефону. Контакты расшифровываем
     * в памяти у всех, кто прошёл остальные фильтры: открытых копий в базе не держим.
     */
    private function paginateByContacts($users, string $email, string $phone, ?string $sort, string $direction, int $perPage)
    {
        $email = mb_strtolower(trim($email));
        // Номер может быть ещё не дописан; одна семёрка — это только маска поля
        $phone = preg_replace(['/\D/', '/^8/', '/^7$/'], ['', '7', ''], $phone);

        $rows = (clone $users)->toBase()->get()->map(function ($row) {
            $data = $row->data ? json_decode(Crypt::decryptString($row->data)) : null;

            return [
                'id' => $row->user_id,
                'email' => mb_strtolower($data->email ?? ''),
                'phone' => $this->phoneDigits($data->phone ?? ''),
            ];
        })->filter(function ($row) use ($email, $phone) {
            // Номер вводят с начала (маска +7), почту — любую часть
            return ($email === '' || str_contains($row['email'], $email))
                && ($phone === '' || str_starts_with($row['phone'], $phone));
        });

        if ($sort) {
            $rows = $rows->sort(function ($a, $b) use ($sort, $direction) {
                // Без почты или телефона — всегда в конце
                if (($a[$sort] === '') !== ($b[$sort] === '')) {
                    return $a[$sort] === '' ? 1 : -1;
                }

                $order = strcmp($a[$sort], $b[$sort]);

                return ($direction === 'desc' ? -$order : $order) ?: $a['id'] <=> $b['id'];
            });
        }

        $page = LengthAwarePaginator::resolveCurrentPage();
        $ids = $rows->pluck('id')->forPage($page, $perPage)->values();
        $found = $users->whereIn('users.user_id', $ids)->get()->keyBy('user_id');

        return new LengthAwarePaginator(
            $ids->map(fn ($id) => $found->get($id))->filter()->values(),
            $rows->count(),
            $perPage,
            $page,
            ['path' => LengthAwarePaginator::resolveCurrentPath()]
        );
    }

    // Только цифры; 8 701… и 701… приводим к 7701…
    private function phoneDigits(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone);

        if (strlen($digits) === 11 && $digits[0] === '8') {
            return '7' . substr($digits, 1);
        }

        return strlen($digits) === 10 ? '7' . $digits : $digits;
    }

    public function get_user(Request $request)
    {
        $user = User::findOrFail($request->user_id);

        $language = Language::where('lang_tag', '=', $request->lang)->first();

        // Формируем запрос на получение ролей
        $rolesQuery = DB::table('types_of_user_roles')
            ->leftJoin('types_of_user_roles_lang', 'types_of_user_roles.role_type_id', '=', 'types_of_user_roles_lang.role_type_id')
            ->where('types_of_user_roles_lang.lang_id', '=', $language->lang_id)
            ->select(
                'types_of_user_roles.role_type_id',
                'types_of_user_roles.role_type_slug',
                'types_of_user_roles_lang.user_role_type_name'
            )
            // Порядок важен: первая из выбранных ролей станет текущей (update_user)
            ->orderByRaw(RoleType::ORDER);

        // Выполняем запрос на получение списка ролей
        $rolesList = $rolesQuery->get();

        $available_roles = [];

        // Присваиваем флаг "selected" в зависимости от наличия роли у пользователя
        foreach ($rolesList as $role) {
            $find_user_role = UserRole::where('role_type_id', '=', $role->role_type_id)
                ->where('user_id', '=', $user->user_id)
                ->first();

            if (isset($find_user_role)) {
                $role->selected = true;
                array_push($available_roles, $role);
            } else {
                $role->selected = false;
            }
        }

        // Присваиваем имя текущей роли пользователя
        foreach ($rolesList as $role) {
            if ($role->role_type_id == $user->current_role_id) {
                $user->current_role_name = $role->user_role_type_name;
                break;
            }
        }

        $is_mediator = Mediator::where('user_id', $user->user_id)
        ->first();

        if(isset($is_mediator)){
            $user->mediator = $is_mediator;
        }

        // Добавляем список ролей в ответ
        $user->roles = $rolesList;
        $user->available_roles = $available_roles;

        if(isset($user->data)){
            $user->data = json_decode(Crypt::decryptString($user->data));
        }

        // Договор присоединения медиатора: подписан или до какого числа его ждём
        if ($this->canSeeJoiningContracts() && $user->hasRole('mediator')) {
            $contracts = app(JoiningContracts::class);
            $user->joining_contract = [
                'required' => $contracts->isRequired($user),
                'signed' => $contracts->format($contracts->latestSigned([$user->user_id])->first()),
                'notice' => app(JoiningContractNotices::class)->forUser($user),
            ];
        }

        return response()->json($user, 200);
    }

    private function canSeeJoiningContracts(): bool
    {
        return JoiningContracts::enabled() && auth()->user()->hasRole('super_admin');
    }

    public function update_user(Request $request)
    {
        $language = Language::where('lang_tag', '=', $request->lang)->firstOrFail();

        app()->setLocale($language->lang_tag);

        $rules = [
            'first_name' => 'required|string|between:2,100',
            'last_name' => 'required|string|between:2,100',
            'data.email' => 'required|string|email|max:100',
            'data.phone' => 'required|regex:/^((?!_).)*$/s',
            'new_roles' => 'required|array',
            'data.location.id' => 'required|numeric',
            'data.location.village' => 'nullable|required_if:data.location.is_district,true|string',
            'mediator.association_name_short' => 'nullable|required_if:mediator_is_selected,true|between:2,200',
            'mediator.association_name_full' => 'nullable|required_if:mediator_is_selected,true|between:2,200',
            'mediator.cert_num' => 'nullable|required_if:mediator_is_selected,true|between:2,200',
            'mediator.cert_date' => 'nullable|required_if:mediator_is_selected,true|between:2,200',
        ];

        $new_roles = [];

        foreach ($request->new_roles as $key => $role) {
            if($role['selected'] === true){
                array_push($new_roles, $role);
            }
        }

        // Медиатор ли человек — по выбранным ролям, а не по отдельному флажку формы
        $mediatorIsSelected = in_array(MediatorApplications::ROLE_MEDIATOR, array_map('intval', array_column($new_roles, 'role_type_id')), true);
        $request->merge(['mediator_is_selected' => $mediatorIsSelected]);

        if(count($new_roles) === 0){
            $rules["roles_count"] = 'required';
        }

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $user = User::findOrFail($request->user_id);
        $actor = auth()->user(); // главный администратор или владелец (middleware super_admin)
        $actorIsOwner = $actor->hasRole('owner');

        // Роли — только существующие
        $newRoleIds = collect($new_roles)->pluck('role_type_id')->map(function ($id) {
            return (int) $id;
        })->unique()->values();

        $roleSlugs = RoleType::whereIn('role_type_id', $newRoleIds)->pluck('role_type_slug', 'role_type_id');

        if ($roleSlugs->count() !== $newRoleIds->count()) {
            return response()->json(['roles_count' => [__('auth.forbidden')]], 422);
        }

        // Владельца назначает, снимает и правит только владелец
        $privileged = ['owner', 'super_admin', 'admin'];
        $currentPrivileged = $user->roles()->whereIn('role_type_slug', $privileged)->pluck('role_type_slug')->sort()->values();
        $newPrivileged = $roleSlugs->values()->intersect($privileged)->sort()->values();

        if (!$actorIsOwner && ($currentPrivileged->contains('owner') || $newPrivileged->contains('owner'))) {
            return response()->json(['roles_count' => [__('auth.owner_role_owner_only')]], 422);
        }

        // Роль медиатора даёт только одобренная заявка (MediatorApplications), здесь её можно лишь снять
        if ($mediatorIsSelected && !$user->hasRole('mediator')) {
            return response()->json(['roles_count' => [__('mediator.role_by_application')]], 422);
        }

        // Владелец и главный администратор не снимают эту роль сами с себя — иначе
        // управлять остальными станет некому
        if ((int) $user->user_id === (int) $actor->user_id) {
            $ownRole = $actorIsOwner ? 'owner' : 'super_admin';

            if (!$newPrivileged->contains($ownRole)) {
                return response()->json(['roles_count' => [__("auth.cannot_drop_own_$ownRole")]], 422);
            }
        }

        $user->first_name = $request->first_name;
        $user->last_name = $request->last_name;
        $user->current_role_id = $new_roles[0]['role_type_id'];
        $user->data = Crypt::encryptString(json_encode($request['data']));
        $user->save();

        UserRole::where('user_id', $user->user_id)
        ->delete();

        foreach ($newRoleIds as $roleId) {
            $user_role = new UserRole();
            $user_role->user_id = $user->user_id;
            $user_role->role_type_id = $roleId;
            $user_role->save();
        }

        // Медиатор, с которого сняли роль администратора, получает стартовые подписи (один раз)
        $balance = app(\App\Services\SignatureBalance::class);

        if ($balance->isPayer($user->fresh())) {
            $balance->giveWelcome($user->user_id);
        }

        // Запись медиатора обновляем, а не пересоздаём: иначе при каждом сохранении
        // карточки сбрасывались статус в реестре и дата появления медиатора.
        // У снятого медиатора запись отключаем, а не удаляем: она нужна его незавершённым
        // документам и отчётам, а в списке выбора отключённых нет
        $mediators = Mediator::where('user_id', $user->user_id)->orderBy('id')->get();

        if ($mediatorIsSelected) {
            $mediator = $mediators->shift() ?? new Mediator();
            $mediator->user_id = $user->user_id;
            $mediator->association_name_short = $request['mediator']['association_name_short'];
            $mediator->association_name_full = $request['mediator']['association_name_full'];
            $mediator->cert_num = $request['mediator']['cert_num'];
            $mediator->cert_date = $request['mediator']['cert_date'];
            $mediator->save(); // статус в реестре не трогаем
        } elseif ($mediator = $mediators->shift()) {
            $mediator->status_type_id = self::STATUS_DISABLED;
            $mediator->save();
        }

        // Лишние копии (остались от пересоздания)
        if ($mediators->isNotEmpty()) {
            Mediator::whereIn('id', $mediators->pluck('id'))->delete();
        }

        return response()->json($user, 200);
    }
}
