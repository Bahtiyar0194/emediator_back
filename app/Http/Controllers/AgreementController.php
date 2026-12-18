<?php

namespace App\Http\Controllers;
use App\Models\LegalFormType;
use App\Models\AttorneyType;
use App\Models\OrganizationPostType;
use App\Models\AgreementType;
use App\Models\Agreement;
use App\Models\Location;
use App\Models\Language;
use App\Models\Bank;
use App\Models\Color;
use App\Models\User;
use App\Models\UserRole;
use App\Models\AgreementParty;
use App\Models\AgreementTypicalPoint;
use App\Models\Mediator;
use App\Models\CustomAgreementTemplate;
use App\Models\CustomMediationContractTemplate;

use App\Models\MediationContract;
use App\Models\MediationContractParty;
use App\Services\SignatureBalance;

use Illuminate\Support\Facades\Http;
use GuzzleHttp\Client;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Crypt;

use Storage;
use File;
use Config;
use Validator;
use Log;
use Str;
use Auth;
use DB;
use Carbon\Carbon;

use App\Services\LocationService;
use App\Services\AgreementService;
use App\Services\ErrorAlerts;
use App\Services\UserNotifier;
use App\Support\PointHtml;
use App\Support\DocumentFiles;
use App\Exceptions\SigexException;

use Illuminate\Http\Request;
use Barryvdh\DomPDF\Facade\Pdf;

class AgreementController extends Controller
{
    // Предел числа сторон соглашения (фронтенд показывает тот же)
    const MAX_PARTIES = 10;

    public function __construct(Request $request, LocationService $locationService, AgreementService $agreementService){
        $this->locationService = $locationService;
        $this->agreementService = $agreementService;
    }

    public function get_attributes(Request $request){
        $language = Language::where('lang_tag', '=', $request->lang)->firstOrFail();

        $legal_forms = LegalFormType::leftJoin('types_of_legal_forms_lang', 'types_of_legal_forms.legal_form_id', '=', 'types_of_legal_forms_lang.legal_form_id')
        ->select(
            'types_of_legal_forms.legal_form_id',
            'types_of_legal_forms_lang.legal_form_name'
        )
        ->where('types_of_legal_forms_lang.lang_id', '=', $language->lang_id)
        ->get();

        $posts = OrganizationPostType::leftJoin('types_of_organization_posts_lang', 'types_of_organization_posts.post_type_id', '=', 'types_of_organization_posts_lang.post_type_id')
        ->select(
            'types_of_organization_posts.post_type_id',
            'types_of_organization_posts_lang.post_type_name'
        )
        ->where('types_of_organization_posts_lang.lang_id', '=', $language->lang_id)
        ->get();

        $attorney_types = AttorneyType::leftJoin('types_of_attorney_lang', 'types_of_attorney.attorney_type_id', '=', 'types_of_attorney_lang.attorney_type_id')
        ->select(
            'types_of_attorney.attorney_type_id',
            'types_of_attorney_lang.attorney_type_name'
        )
        ->where('types_of_attorney_lang.lang_id', '=', $language->lang_id)
        ->get();


        $colors = Color::leftJoin('colors_lang', 'colors.color_id', '=', 'colors_lang.color_id')
        ->select(
            'colors.color_id',
            'colors.color_class',
            'colors_lang.color_name'
        )
        ->where('colors_lang.lang_id', '=', $language->lang_id)
        ->orderBy('colors_lang.color_name', 'asc')
        ->get();

        $banks = Bank::leftJoin('banks_lang', 'banks.bank_id', '=', 'banks_lang.bank_id')
        ->select(
            'banks.bank_id',
            'banks_lang.bank_name'
        )
        ->where('banks_lang.lang_id', '=', $language->lang_id)
        ->orderBy('banks_lang.bank_name', 'asc')
        ->get();

        // Активные медиаторы для выбора в форме: карточка показывает объединение и сертификат
        $mediators = $this->activeMediators()
        ->select(
            'users.first_name',
            'users.last_name',
            'users.given_name',
            'users.user_id',
            'users.avatar',
            'mediators.association_name_short',
            'mediators.association_name_full',
            'mediators.cert_num',
            'mediators.cert_date'
        )
        ->orderBy('users.last_name')
        ->orderBy('users.first_name')
        ->get();

        // Типовые пункты соглашения на всех языках: язык соглашения выбирается в форме
        $typical_points = $this->agreementService->get_agreement_typical_points_by_lang();

        // Статусы документов (соглашений и договоров) для фильтра на дашборде
        $document_statuses = DB::table('types_of_status')
        ->leftJoin('types_of_status_lang', 'types_of_status.status_type_id', '=', 'types_of_status_lang.status_type_id')
        ->select(
            'types_of_status.status_type_id',
            'types_of_status_lang.status_type_name'
        )
        ->whereIn('types_of_status.status_type_id', [11, 12, 13])
        ->where('types_of_status_lang.lang_id', '=', $language->lang_id)
        ->orderBy('types_of_status.status_type_id', 'asc')
        ->get();

        $locations = $this->locationService->get_locations($language);
        $agreement_types = $this->agreementService->get_agreement_types($language);

        $attributes = new \stdClass();
        $attributes->document_statuses = $document_statuses;
        // Типовые пункты договора на всех языках: язык договора выбирается в форме
        $attributes->contract_typical_points = $this->agreementService->get_contract_typical_points_by_lang();

        $attributes->locations = $locations;
        $attributes->agreement_types = $agreement_types;
        $attributes->legal_forms = $legal_forms;
        $attributes->posts = $posts;
        $attributes->attorney_types = $attorney_types;
        $attributes->colors = $colors;
        $attributes->banks = $banks;
        $attributes->mediators = $mediators;
        $attributes->typical_points = $typical_points;

        return response()->json($attributes, 200);
    }

    public function get_my_templates(Request $request){
        $auth_user = auth()->user();

        $templates = CustomAgreementTemplate::where('user_id', $auth_user->user_id)
        ->where('status_type_id', 1)
        ->orderBy('template_name', 'asc')
        ->get();

        foreach ($templates as $key => $template) {
            if(isset($template->data)){
                $template->data = json_decode(Crypt::decryptString($template->data));
            }

            // Код языка шаблона (ru/kk) — для пометки в списке и переключения языка документа
            $template->lang = $this->agreementService->document_lang_by_id($template->lang_id);
        }

        return response()->json($templates, 200);
    }

    public function get_my_contract_templates(Request $request){
        $auth_user = auth()->user();

        $templates = CustomMediationContractTemplate::where('user_id', $auth_user->user_id)
        ->where('status_type_id', 1)
        ->orderBy('template_name', 'asc')
        ->get();

        foreach ($templates as $template) {
            if(isset($template->data)){
                $template->data = json_decode(Crypt::decryptString($template->data));
            }

            // Код языка шаблона (ru/kk) — для пометки в списке и переключения языка документа
            $template->lang = $this->agreementService->document_lang_by_id($template->lang_id);
        }

        return response()->json($templates, 200);
    }

    public function get_agreements(Request $request) {
        $language = $this->languageOrDefault($request->header('Accept-Language'));
        $auth_user = auth()->user();

        // Размер страницы — в разумных пределах (иначе per_page=100000 выгрузит всю базу)
        $per_page = max(1, min(100, (int) $request->input('per_page', 10)));
        $sortKey = $request->input('sort_key', 'agreements.created_at');
        $sortDirection = strtolower($request->input('sort_direction', 'desc')) === 'asc' ? 'asc' : 'desc';

        // Разрешаем сортировку только по известным колонкам
        $allowedSortKeys = [
            'types_of_agreements_lang.agreement_type_name',
            'initiator.last_name',
            'contract_status_lang.status_type_name',
            'agreement_status_lang.status_type_name',
            'agreements.created_at',
        ];

        if (!in_array($sortKey, $allowedSortKeys, true)) {
            $sortKey = 'agreements.created_at';
        }

        // Начинаем запрос без leftJoin('agreement_parties')
        $agreements = Agreement::query()
        ->leftJoin('types_of_agreements', 'agreements.agreement_type_id', '=', 'types_of_agreements.agreement_type_id')
        ->leftJoin('types_of_agreements_lang', 'types_of_agreements.agreement_type_id', '=', 'types_of_agreements_lang.agreement_type_id')
        ->leftJoin('users as initiator', 'agreements.initiator_id', '=', 'initiator.user_id')

        ->leftJoin('types_of_status as agreement_status', 'agreements.status_type_id', '=', 'agreement_status.status_type_id')
        ->leftJoin('types_of_status_lang as agreement_status_lang', function ($join) use ($language) {
            $join->on('agreement_status.status_type_id', '=', 'agreement_status_lang.status_type_id')
            ->where('agreement_status_lang.lang_id', $language->lang_id);
        })

        ->leftJoin('mediation_contracts', 'agreements.agreement_id', '=', 'mediation_contracts.agreement_id')

        ->leftJoin('types_of_status as contract_status', 'mediation_contracts.status_type_id', '=', 'contract_status.status_type_id')
        ->leftJoin('types_of_status_lang as contract_status_lang', function ($join) use ($language) {
            $join->on('contract_status.status_type_id', '=', 'contract_status_lang.status_type_id')
            ->where('contract_status_lang.lang_id', $language->lang_id);
        })

        ->leftJoin('custom_agreement_templates', 'agreements.custom_template_id', '=', 'custom_agreement_templates.template_id')

        ->select(
            'agreements.uuid',
            'agreements.custom_template_id',
            'initiator.first_name as initiator_first_name',
            'initiator.last_name as initiator_last_name',
            'types_of_agreements_lang.agreement_type_name',
            'agreements.created_at',
            'custom_agreement_templates.template_name',

            'agreements.status_type_id as agreement_status_id',
            'agreement_status.color as agreement_status_color',
            'agreement_status_lang.status_type_name as agreement_status_name',

            'mediation_contracts.status_type_id as contract_status_id',
            'contract_status.color as contract_status_color',
            'contract_status_lang.status_type_name as contract_status_name'
        );

        // Соглашения одного медиатора (переход из отчёта) — только главному администратору, по всем соглашениям
        $mediatorFilter = $request->filled('mediator_id') && $this->isSuperAdmin($auth_user)
            ? (int) $request->mediator_id
            : null;

        if ($mediatorFilter) {
            $agreements->whereExists(function ($query) use ($mediatorFilter) {
                $query->select(DB::raw(1))
                    ->from('agreement_parties as mp')
                    ->whereColumn('mp.agreement_id', 'agreements.agreement_id')
                    ->where('mp.is_mediator', 1)
                    ->where('mp.user_id', $mediatorFilter);
            });
        }

        // «Показать все соглашения» — только главному администратору; остальным (и обычным админам) всегда только свои
        if (!$mediatorFilter && !($request->has('show_all_agreements') && $this->isSuperAdmin($auth_user))) {
            $this->scopeMyAgreements($agreements, $auth_user->user_id);
        }

        // Быстрые фильтры из блока «Требует действия»
        switch ($request->input('action_filter')) {
            case 'awaiting_my_signature':
                $this->scopeAwaitingMySignature($agreements, $auth_user->user_id);
                break;
            case 'awaiting_others':
                $this->scopeAwaitingOthers($agreements, $auth_user->user_id);
                break;
            case 'completed':
                $this->scopeCompleted($agreements);
                break;
        }

        $agreements->where('types_of_agreements_lang.lang_id', $language->lang_id)
        ->orderBy($sortKey, $sortDirection);

        // Фильтрация по дате
        $created_at_from = $request->created_at_from;
        $created_at_to = $request->created_at_to;

        if ($created_at_from && $created_at_to) {
            $agreements->whereBetween('agreements.created_at', [$created_at_from . ' 00:00:00', $created_at_to . ' 23:59:59']);
        } elseif ($created_at_from) {
            $agreements->where('agreements.created_at', '>=', $created_at_from . ' 00:00:00');
        } elseif ($created_at_to) {
            $agreements->where('agreements.created_at', '<=', $created_at_to . ' 23:59:59');
        }

        // Фильтрация по статусам
        if ($request->filled('agreement_status_id')) {
            $agreements->where('agreements.status_type_id', (int) $request->agreement_status_id);
        }

        if ($request->filled('contract_status_id')) {
            $agreements->where('mediation_contracts.status_type_id', (int) $request->contract_status_id);
        }

        // Поиск по ФИО / ИИН сторон, названию типа соглашения или шаблона
        $search = trim((string) $request->input('search', ''));

        if ($search !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';

            $agreements->where(function ($query) use ($like) {
                $query->where('types_of_agreements_lang.agreement_type_name', 'like', $like)
                ->orWhere('custom_agreement_templates.template_name', 'like', $like)
                ->orWhereExists(function ($subQuery) use ($like) {
                    $subQuery->select(DB::raw(1))
                    ->from('agreement_parties')
                    ->join('users as party_user', 'agreement_parties.user_id', '=', 'party_user.user_id')
                    ->whereColumn('agreement_parties.agreement_id', 'agreements.agreement_id')
                    ->where(function ($userQuery) use ($like) {
                        $userQuery->where('party_user.iin', 'like', $like)
                        ->orWhere('party_user.last_name', 'like', $like)
                        ->orWhere('party_user.first_name', 'like', $like)
                        ->orWhere('party_user.given_name', 'like', $like)
                        ->orWhereRaw("CONCAT_WS(' ', party_user.last_name, party_user.first_name, party_user.given_name) LIKE ?", [$like]);
                    });
                });
            });
        }

        // Метка «Ждёт вашей подписи» в строке — те же условия, что у быстрого фильтра
        $mineInAgreement = DB::table('agreements as nm')->whereColumn('nm.agreement_id', 'agreements.agreement_id')
        ->whereExists($this->unsignedByMeInAgreement($auth_user->user_id));
        $mineInContract = DB::table('agreements as nm')->whereColumn('nm.agreement_id', 'agreements.agreement_id')
        ->whereExists($this->unsignedByMeInContract($auth_user->user_id));

        $agreements->selectRaw(
            '(exists(' . $mineInAgreement->selectRaw('1')->toSql() . ') or exists(' . $mineInContract->selectRaw('1')->toSql() . ')) as needs_my_signature',
            array_merge($mineInAgreement->getBindings(), $mineInContract->getBindings())
        );

        $paginator = $agreements->paginate($per_page)->onEachSide(1);

        // Стороны в строке списка — по ним соглашения и отличают друг от друга
        $parties = $this->listPartiesByUuid(collect($paginator->items())->pluck('uuid'));

        // Главный администратор видит чужие соглашения в списке, но открыть может только те, где он участник
        $openable = $this->participantUuids(collect($paginator->items())->pluck('uuid'), $auth_user->user_id);

        $paginator->getCollection()->transform(function ($row) use ($parties, $openable) {
            $row->parties = $parties[$row->uuid] ?? [];
            $row->can_open = isset($openable[$row->uuid]);
            return $row;
        });

        return response()->json(array_merge($paginator->toArray(), [
            'summary' => $this->get_agreements_summary($auth_user->user_id),
        ]), 200);
    }

    /**
     * Стороны соглашений для списка (без медиатора), в порядке сторон.
     * name — «Иванов И.» или название организации; avatar — только у физлица
     * (у юрлица — инициал организации, а не фото руководителя).
     * [uuid => [{ name, last_name, first_name, avatar, is_legal }, …]]
     */
    private function listPartiesByUuid($uuids)
    {
        if ($uuids->isEmpty()) {
            return [];
        }

        return DB::table('agreement_parties as p')
            ->join('agreements as a', 'a.agreement_id', '=', 'p.agreement_id')
            ->join('users as u', 'u.user_id', '=', 'p.user_id')
            ->whereIn('a.uuid', $uuids->all())
            ->where('p.is_mediator', 0)
            ->orderBy('p.id')
            ->select('a.uuid', 'u.last_name', 'u.first_name', 'u.avatar', 'u.data', 'p.party_snapshot')
            ->get()
            ->groupBy('uuid')
            ->map(function ($parties) {
                return $parties->map(function ($party) {
                    // Имя и организация — как в самом соглашении
                    $this->agreementService->apply_contract_party_snapshot($party);

                    $company = null;

                    if (!empty($party->data)) {
                        try {
                            $data = json_decode(Crypt::decryptString($party->data));
                            $company = !empty($data->is_legal) ? ($data->company_name ?? null) : null;
                        } catch (\Throwable $e) {
                            $company = null;
                        }
                    }

                    if ($company) {
                        return [
                            'name' => $company,
                            'last_name' => $company,
                            'first_name' => null,
                            'avatar' => null,
                            'is_legal' => true,
                        ];
                    }

                    $initial = $party->first_name ? mb_substr($party->first_name, 0, 1) . '.' : '';

                    return [
                        'name' => trim($party->last_name . ' ' . $initial),
                        'last_name' => $party->last_name,
                        'first_name' => $party->first_name,
                        'avatar' => $party->avatar,
                        'is_legal' => false,
                    ];
                })->filter(function ($party) {
                    return $party['name'] !== '';
                })->values()->all();
            })
            ->all();
    }

    /**
     * Счётчики для блока «Требует действия» на дашборде.
     * Считаются всегда по соглашениям текущего пользователя, без учёта фильтров.
     */
    private function get_agreements_summary($userId)
    {
        $base = Agreement::query();
        $this->scopeMyAgreements($base, $userId);

        $awaitingMine = clone $base;
        $awaitingOthers = clone $base;
        $completed = clone $base;

        return [
            'awaiting_my_signature' => $this->scopeAwaitingMySignature($awaitingMine, $userId)->count(),
            'awaiting_others' => $this->scopeAwaitingOthers($awaitingOthers, $userId)->count(),
            'completed' => $this->scopeCompleted($completed)->count(),
        ];
    }

    // Пользователь — инициатор, сторона или представитель стороны
    // uuid соглашений из списка, которые пользователь может открыть (как в canAccessAgreement): [uuid => true]
    private function participantUuids($uuids, $userId)
    {
        if ($uuids->isEmpty()) {
            return [];
        }

        $inContract = DB::table('mediation_contract_parties')
            ->join('mediation_contracts', 'mediation_contracts.mediation_contract_id', '=', 'mediation_contract_parties.mediation_contract_id')
            ->where(function ($q) use ($userId) {
                $q->where('mediation_contract_parties.user_id', $userId)
                    ->orWhere('mediation_contract_parties.representative_id', $userId);
            })
            ->select('mediation_contracts.agreement_id');

        $query = DB::table('agreements')->whereIn('agreements.uuid', $uuids->all());
        $this->scopeMyAgreements($query, $userId);

        $mine = $query->pluck('agreements.uuid')
            ->merge(DB::table('agreements')->whereIn('uuid', $uuids->all())->whereIn('agreement_id', $inContract)->pluck('uuid'));

        return $mine->flip()->map(fn () => true)->all();
    }

    private function scopeMyAgreements($query, $userId)
    {
        return $query->where(function ($q) use ($userId) {
            $q->where('agreements.initiator_id', $userId)
            ->orWhereExists(function ($subQuery) use ($userId) {
                $subQuery->select(DB::raw(1))
                ->from('agreement_parties')
                ->whereColumn('agreement_parties.agreement_id', 'agreements.agreement_id')
                ->where(function ($partyQuery) use ($userId) {
                    $partyQuery->where('agreement_parties.user_id', $userId)
                    ->orWhere('agreement_parties.representative_id', $userId);
                });
            });
        });
    }

    // Есть неподписанная пользователем сторона в соглашении
    private function unsignedByMeInAgreement($userId)
    {
        return function ($subQuery) use ($userId) {
            $subQuery->select(DB::raw(1))
            ->from('agreement_parties as my_ap')
            ->whereColumn('my_ap.agreement_id', 'agreements.agreement_id')
            ->whereNull('my_ap.sigex_sign_id')
            ->where(function ($q) use ($userId) {
                $q->where('my_ap.user_id', $userId)
                ->orWhere('my_ap.representative_id', $userId);
            })
            // Медиатор подписывает последним: пока другие стороны не подписали, его подпись не ждут
            ->where(function ($q) use ($userId) {
                $q->where('my_ap.is_mediator', 0)
                ->orWhereNotExists(function ($others) use ($userId) {
                    $others->select(DB::raw(1))
                    ->from('agreement_parties as other_ap')
                    ->whereColumn('other_ap.agreement_id', 'my_ap.agreement_id')
                    ->where('other_ap.is_mediator', 0)
                    ->whereNull('other_ap.sigex_sign_id')
                    ->whereRaw('COALESCE(other_ap.representative_id, other_ap.user_id) <> ?', [$userId]);
                });
            });
        };
    }

    // Есть неподписанная пользователем сторона в договоре
    private function unsignedByMeInContract($userId)
    {
        return function ($subQuery) use ($userId) {
            $subQuery->select(DB::raw(1))
            ->from('mediation_contract_parties as my_mcp')
            ->join('mediation_contracts as my_mc', 'my_mcp.mediation_contract_id', '=', 'my_mc.mediation_contract_id')
            ->whereColumn('my_mc.agreement_id', 'agreements.agreement_id')
            ->whereNull('my_mcp.sigex_sign_id')
            ->where(function ($q) use ($userId) {
                $q->where('my_mcp.user_id', $userId)
                ->orWhere('my_mcp.representative_id', $userId);
            })
            // Медиатор подписывает последним: пока другие стороны не подписали, его подпись не ждут
            ->where(function ($q) use ($userId) {
                $q->where('my_mcp.is_mediator', 0)
                ->orWhereNotExists(function ($others) use ($userId) {
                    $others->select(DB::raw(1))
                    ->from('mediation_contract_parties as other_mcp')
                    ->whereColumn('other_mcp.mediation_contract_id', 'my_mcp.mediation_contract_id')
                    ->where('other_mcp.is_mediator', 0)
                    ->whereNull('other_mcp.sigex_sign_id')
                    ->whereRaw('COALESCE(other_mcp.representative_id, other_mcp.user_id) <> ?', [$userId]);
                });
            });
        };
    }

    // Договор существует и ещё не подписан полностью
    private function contractNotCompleted()
    {
        return function ($subQuery) {
            $subQuery->select(DB::raw(1))
            ->from('mediation_contracts as st_mc')
            ->whereColumn('st_mc.agreement_id', 'agreements.agreement_id')
            ->where('st_mc.status_type_id', '<>', 13);
        };
    }

    // Пользователю нужно подписать соглашение или договор
    private function scopeAwaitingMySignature($query, $userId)
    {
        return $query->where(function ($q) use ($userId) {
            $q->whereExists($this->unsignedByMeInAgreement($userId))
            ->orWhereExists($this->unsignedByMeInContract($userId));
        });
    }

    // Пользователь всё подписал, но документы ещё не подписаны другими сторонами
    private function scopeAwaitingOthers($query, $userId)
    {
        return $query
        ->whereNotExists($this->unsignedByMeInAgreement($userId))
        ->whereNotExists($this->unsignedByMeInContract($userId))
        ->where(function ($q) {
            $q->where('agreements.status_type_id', '<>', 13)
            ->orWhereExists($this->contractNotCompleted());
        });
    }

    // Соглашение и договор полностью подписаны всеми сторонами
    private function scopeCompleted($query)
    {
        return $query
        ->where('agreements.status_type_id', 13)
        ->whereNotExists($this->contractNotCompleted());
    }

    public function get_agreement(Request $request){
        $language = $this->languageOrDefault($request->lang);

        $agreement = Agreement::leftJoin('types_of_agreements', 'agreements.agreement_type_id', '=', 'types_of_agreements.agreement_type_id')
        ->leftJoin('types_of_agreements_lang', 'types_of_agreements.agreement_type_id', '=', 'types_of_agreements_lang.agreement_type_id')
        ->leftJoin('users as initiator', 'agreements.initiator_id', '=', 'initiator.user_id')
        // ✅ кастомный шаблон
        ->leftJoin('custom_agreement_templates', 'agreements.custom_template_id', '=', 'custom_agreement_templates.template_id')
        ->select(
            'agreements.agreement_id',
            'agreements.agreement_type_id',
            'agreements.custom_template_id',
            'agreements.uuid',
            'agreements.initiator_id',
            'agreements.data',
            'agreements.lang',
            'agreements.sigex_document_id',
            // Платное соглашение: подпись медиатора спишет подпись из пакета
            'agreements.signature_required',
            'custom_agreement_templates.template_name',
            'initiator.first_name as initiator_first_name',
            'initiator.last_name as initiator_last_name',
            'types_of_agreements.agreement_slug',
            'types_of_agreements_lang.agreement_type_name',
            'agreements.created_at'
        )
        ->where('agreements.uuid', $request->uuid)
        ->where('types_of_agreements_lang.lang_id', '=', $language->lang_id)
        ->distinct()
        ->firstOrFail();

        // Только участники соглашения или договора, инициатор и администраторы
        if (!$this->canAccessAgreement(auth()->user(), $agreement)) {
            return response()->json(['message' => __('agreement.access_denied')], 403);
        }

        // Документ открыт — уведомления по нему прочитаны
        app(UserNotifier::class)->markAgreementRead((int) auth()->user()->user_id, (int) $agreement->agreement_id);

        $custom_agreement_types = ['arbitary', 'custom'];

        if(in_array($agreement->agreement_slug, $custom_agreement_types)){
            $agreement->points = json_decode(Crypt::decryptString($agreement->data));
        }
        else{
            $agreement->data = json_decode(Crypt::decryptString($agreement->data));
        }

        $agreement_parties = AgreementParty::leftJoin('users', 'agreement_parties.user_id', '=', 'users.user_id')
        ->select(
            'users.first_name',
            'users.last_name',
            'users.given_name',
            'users.iin',
            'users.data',
            'agreement_parties.user_id',
            'agreement_parties.is_mediator',
            'agreement_parties.sigex_sign_id',
            'agreement_parties.signed_at',
            'agreement_parties.attorney_data',
            'agreement_parties.party_snapshot'
        )
        ->where('agreement_parties.agreement_id', $agreement->agreement_id)
        ->orderBy('id', 'asc')
        ->get();

        foreach ($agreement_parties as $key => $party) {
            // Данные стороны — сохранённые вместе с соглашением, а не текущий профиль
            $this->agreementService->apply_contract_party_snapshot($party);

            if(isset($party->data)){
                $party->data = json_decode(Crypt::decryptString($party->data));

                if(isset($party->data->attorney)){
                    unset($party->data->attorney);
                }

                if(isset($party->attorney_data)){
                    $party->data->attorney = json_decode(Crypt::decryptString($party->attorney_data));
                    unset($party->attorney_data);
                }
            }

            if($party->is_mediator === 1){
                $agreement->mediator_id = $party->user_id;
                unset($party->snapshot_mediator); // служебное поле снимка, странице не нужно
            }
        }

        $agreement->parties = $agreement_parties;

        $contract = MediationContract::where('agreement_id', '=', $agreement->agreement_id)
        ->firstOrFail();

        $contract->data = json_decode(Crypt::decryptString($contract->data));

        $contract_parties = MediationContractParty::leftJoin('users', 'mediation_contract_parties.user_id', '=', 'users.user_id')
        ->select(
            'users.first_name',
            'users.last_name',
            'users.given_name',
            'users.iin',
            'users.data',
            'mediation_contract_parties.user_id',
            'mediation_contract_parties.is_mediator',
            'mediation_contract_parties.sigex_sign_id',
            'mediation_contract_parties.signed_at',
            'mediation_contract_parties.attorney_data',
            'mediation_contract_parties.party_snapshot'
        )
        ->where('mediation_contract_parties.mediation_contract_id', $contract->mediation_contract_id)
        ->orderBy('mediation_contract_parties.id', 'asc')
        ->get();

        foreach ($contract_parties as $key => $party) {
            // Данные стороны — на момент создания договора
            $this->agreementService->apply_contract_party_snapshot($party);

            if(isset($party->data)){
                $party->data = json_decode(Crypt::decryptString($party->data));

                if(isset($party->data->attorney)){
                    unset($party->data->attorney);
                }

                if(isset($party->attorney_data)){
                    $party->data->attorney = json_decode(Crypt::decryptString($party->attorney_data));
                    unset($party->attorney_data);
                }
            }

            if($party->is_mediator === 1){
                $party->mediator = $this->agreementService->contract_party_mediator($party);
            }
        }

        $contract->parties = $contract_parties;

        return response()->json([
            'agreement' => $agreement,
            'contract' => $contract
        ], 200); 
    }

    public function save(Request $request){
        $language = Language::where('lang_tag', '=', $request->lang)->firstOrFail();

        app()->setLocale($request->lang);

        // Редактировать соглашение может только его инициатор.
        // Проверяем на любом шаге, до валидации и до любых изменений в базе.
        if (isset($request->uuid)) {
            $editable_agreement = Agreement::where('uuid', $request->uuid)->firstOrFail();

            if ((int) $editable_agreement->initiator_id !== (int) auth()->user()->user_id) {
                return response()->json([
                    'message' => __('agreement.edit_forbidden')
                ], 403);
            }

            // Полностью подписанное соглашение не редактируется:
            // сохранение сбросило бы подписи всех сторон
            if ((int) $editable_agreement->status_type_id === 13) {
                return response()->json([
                    'message' => __('agreement.edit_forbidden_signed')
                ], 403);
            }
        }

        // Договор, который подписала хотя бы одна сторона, при редактировании соглашения
        // сохраняется как есть: не пересоздаётся, его текст, суммы и стороны не меняются.
        $signed_contract = isset($editable_agreement)
            ? $this->findSignedContract($editable_agreement->agreement_id)
            : null;

        // Медиатор соглашения должен совпадать с медиатором подписанного договора
        if ($signed_contract && in_array($request->step, [2, 4], true) && $request->filled('mediator_id')) {
            if ((int) $request->mediator_id !== (int) $signed_contract->mediator_id) {
                return response()->json([
                    'mediator_id' => [__('agreement.mediator_locked')]
                ], 422);
            }
        }

        $rules = [];

        if ($request->step === 1) {

            $rules = $this->partiesRules($request, $signed_contract);

            $validator = Validator::make($request->all(), $rules);

            if ($validator->fails()) {
                return response()->json($validator->errors(), 422);
            }

            return response()->json([
                'step' => $request->step
            ], 200);
        }
        // Шаг 2 — выбор медиатора
        elseif($request->step === 2){

            $rules = [
                'mediator_id' => $this->mediatorRules($signed_contract, $request['agreement_parties'] ?? []),
                'step' => 'required|numeric',
            ];

            $validator = Validator::make($request->all(), $rules);

            if ($validator->fails()) {
                return response()->json($validator->errors(), 422);
            }

            // Превью шапок на всех языках: язык договора и соглашения выбирают позже (шаги 3 и 4)
            $preview = function ($doctype) use ($request) {
                return collect(array_keys(\App\Services\AgreementService::DOCUMENT_LANG_IDS))
                    ->mapWithKeys(fn ($lang) => [
                        $lang => $this->agreementService->create_agreement_preview($request->agreement_parties, $request->mediator_id, $lang, $doctype),
                    ])
                    ->all();
            };

            return response()->json([
                'step' => $request->step,
                'preview' => $preview('agreement'),
                'contract_preview' => $preview('contract'),
            ], 200);
        }
        // Шаг 3 — формирование договора медиации
        elseif($request->step === 3){

            // Подписанный договор не редактируется — проверять в нём нечего
            $validator = Validator::make($request->all(), array_merge(
                $signed_contract ? [] : $this->contractRules(),
                ['step' => 'required|numeric']
            ));

            if ($validator->fails()) {
                return response()->json($validator->errors(), 422);
            }

            return response()->json([
                'step' => $request->step
            ], 200);
        }
        // Шаг 4 — формирование соглашения и сохранение обоих документов
        else{
            // Стороны и договор проверяем повторно: финальный запрос — единственный,
            // который сохраняет данные, и прийти он может в обход шагов 1 и 3
            $rules = array_merge($this->partiesRules($request, $signed_contract), $signed_contract ? [] : $this->contractRules(), [
                // Медиатор проверяется и здесь: финальный запрос — единственный, который сохраняет данные
                'mediator_id' => $this->mediatorRules($signed_contract, $request['agreement_parties'] ?? []),
                'agreement_type_id' => 'required|numeric',
                'agreement_lang' => 'nullable|in:' . implode(',', array_keys(\App\Services\AgreementService::DOCUMENT_LANG_IDS)),
                'custom_template.name' => "nullable|required_if:custom_template.save,true|string|max:255",
                'step' => 'required|numeric',
            ]);

            $agreementRules = [];

            if(isset($request->agreement_type_id)){
                $agreement_type = AgreementType::findOrFail($request->agreement_type_id);

                // Тип без формы или шаблона PDF скрыт из списка — и сохранить его нельзя
                if (!$this->agreementService->agreement_type_ready($agreement_type->agreement_slug, $agreement_type->agreement_type_component)) {
                    return response()->json([
                        'agreement_type_id' => [__('agreement.agreement_type_unavailable')]
                    ], 422);
                }
            
                switch ($agreement_type->agreement_slug) {
                    case 'debt_repayment':
                        $agreementRules['amount_of_debt'] = 'required|string';
                        $agreementRules['basis_for_issuing_loan'] = 'required|string';

                        if(!empty($request['agreement_data']['basis_for_issuing_loan'])){
                            switch ($request['agreement_data']['basis_for_issuing_loan']) {
                                case 'receipt':
                                    $agreementRules['receipt_date'] = 'required|date';
                                    break;
                                case 'contract':
                                    $agreementRules['contract_num'] = 'required|numeric';
                                    $agreementRules['contract_date'] = 'required|date';
                                    break;
                                default:
                                    # code...
                                    break;
                            }

                            $agreementRules['repayment_start_date'] = 'required|date';
                            $agreementRules['repayment_period'] = 'required|numeric';
                            $agreementRules['bank_id'] = 'required';
                            $agreementRules['iik'] = 'required';
                            $agreementRules['bik'] = 'required';
                        }
                        break;

                    case 'rent_car':
                        $agreementRules['car_brand'] = 'required|string';
                        $agreementRules['car_model'] = 'required|string';
                        $agreementRules['state_registration_number'] = 'required|string';
                        $agreementRules['vin_code'] = 'required|string|size:17';
                        $agreementRules['year_of_release'] = 'required|string|size:4';
                        $agreementRules['body_color_id'] = 'required|numeric';
                        $agreementRules['car_amount'] = 'required|string';
                        $agreementRules['payment_format'] = 'required';
                        $agreementRules['rent_amount'] = 'required|string';
                        $agreementRules['rent_start_date'] = 'required|date';
                        $agreementRules['rent_period'] = 'required|numeric';
                        break;

                    case 'alimony_payments':

                        $agreementRules['monthly_amount'] = 'required|string';
                        $agreementRules['start_payment_date'] = 'required|date';

                        $agreementRules['children'] = 'required|array|min:1';
                        $agreementRules['children.*.first_name'] = 'required|string';
                        $agreementRules['children.*.last_name'] = 'required|string';
                        $agreementRules['children.*.given_name'] = 'nullable|string';
                        $agreementRules['children.*.birth_date'] = 'required|date';
                        break;

                    case 'determining_the_place_of_residence':

                        $agreementRules['children'] = 'required|array|min:1';
                        $agreementRules['children.*.first_name'] = 'required|string';
                        $agreementRules['children.*.last_name'] = 'required|string';
                        $agreementRules['children.*.given_name'] = 'nullable|string';
                        $agreementRules['children.*.birth_date'] = 'required|date';
                        $agreementRules['children.*.residential_address'] = 'required|numeric';
                        break;

                    case 'custom' :
                        $rules["custom_template.id"] = 'nullable||required_if:custom_template.new,false|numeric';
                        break;
                    
                    default:
                        # code...
                        break;
                }

                // Текст произвольного соглашения и соглашения по шаблону: хотя бы один пункт, без пустых
                if (in_array($agreement_type->agreement_slug, ['arbitary', 'custom'])) {
                    $rules['points'] = [
                        'required',
                        'array',
                        'min:1',
                        function ($attribute, $value, $fail) {
                            $empty = $this->findEmptyPoint($value);

                            if ($empty !== null) {
                                $fail(PointHtml::isFree($value)
                                    ? __('agreement.agreement_text_empty')
                                    : __('agreement.agreement_point_empty', ['num' => $empty]));
                            }
                        },
                    ];
                }

                foreach ($agreementRules as $field => $rule) {
                    $rules["agreement_data.$field"] = $rule;
                }
            }

            $validator = Validator::make($request->all(), $rules);

            if ($validator->fails()) {
                return response()->json($validator->errors(), 422);
            }

            // Шаблон соглашения можно использовать и перезаписывать только свой.
            // Проверяем до любых изменений в базе, чтобы ничего не сохранилось частично.
            $custom_template_id = $request->input('custom_template.id');

            if ($custom_template_id && !$this->findOwnAgreementTemplate($custom_template_id)) {
                return response()->json([
                    'custom_template.id' => [
                        __('validation.exists', ['attribute' => __('validation.attributes.custom_template.id')])
                    ]
                ], 422);
            }

            $data = collect($request->except(['lang', 'step']))
            ->map(function ($v){
                return is_string($v) ? strip_tags($v) : $v;
            })
            ->toArray();

            // HTML пунктов — только разметка редактора: он попадает в PDF как есть
            if (isset($data['points'])) {
                $data['points'] = PointHtml::cleanDocument($data['points']);
            }

            // Всё сохранение — одной транзакцией: при сбое на середине соглашение
            // не останется без сторон или без договора. Старые файлы договора удаляем после неё.
            $filesToDelete = [];
            DB::beginTransaction();

            try {

            $custom_agreement_types = ['arbitary', 'custom'];

            $agreement_data = Crypt::encryptString(json_encode(in_array($agreement_type->agreement_slug, $custom_agreement_types) ? $data['points'] : $data['agreement_data']));

            // Язык соглашения — он же язык шаблона, если пользователь его сохраняет
            $agreement_lang = $this->agreementService->document_lang($request->input('agreement_lang'));
            $agreement_lang_id = $this->agreementService->document_lang_id($agreement_lang);

            if(isset($request->uuid)){
                $edit_agreement = Agreement::where('uuid', $request->uuid)
                ->firstOrFail();

                $edit_agreement->data = $agreement_data;
                $edit_agreement->agreement_type_id = $request->agreement_type_id;
                $edit_agreement->sigex_document_id = null;
                $edit_agreement->status_type_id = 11;
                $edit_agreement->lang = $agreement_lang;

                if(isset($request->custom_template)){
                    [$template_id, $template_created] = $this->saveAgreementTemplate($request->custom_template, $agreement_data, $agreement_lang_id);

                    if ($template_id) {
                        $edit_agreement->custom_template_id = $template_id;
                    }

                    // Произвольное соглашение, сохранённое как шаблон, сразу становится соглашением по шаблону
                    if ($template_created) {
                        $edit_agreement->agreement_type_id = 28;
                    }
                }

                $edit_agreement->save();

                $uuid = $request->uuid;

                AgreementParty::where('agreement_id', $edit_agreement->agreement_id)
                ->delete();
            }
            else{
                $new_agreement = new Agreement();
                $new_agreement->uuid = str_replace('-', '', (string) Str::uuid());
                $new_agreement->initiator_id = auth()->user()->user_id;
                $new_agreement->data = $agreement_data;
                $new_agreement->agreement_type_id = $request->agreement_type_id;
                $new_agreement->status_type_id = 11;
                $new_agreement->lang = $agreement_lang;

                if(isset($request->custom_template)){
                    [$template_id, $template_created] = $this->saveAgreementTemplate($request->custom_template, $agreement_data, $agreement_lang_id);

                    if ($template_id) {
                        $new_agreement->custom_template_id = $template_id;
                    }

                    // Произвольное соглашение, сохранённое как шаблон, сразу становится соглашением по шаблону
                    if ($template_created) {
                        $new_agreement->agreement_type_id = 28;
                    }
                }

                // Новое соглашение платное: когда его подпишут все, у медиатора спишется
                // подпись из пакета (если он платит подписями). Создавать можно без ограничений
                $new_agreement->signature_required = true;

                $new_agreement->save();
                $uuid = $new_agreement->uuid;
            }

            $agreement_id = isset($edit_agreement) ? $edit_agreement->agreement_id : $new_agreement->agreement_id;

            // Неподписанный договор пересоздаётся по данным формы,
            // подписанный — остаётся без изменений вместе с файлами и подписями
            $new_mediation_contract = null;

            if (!$signed_contract) {
                if(isset($edit_agreement)){
                    MediationContract::where('agreement_id', $edit_agreement->agreement_id)
                    ->get()
                    ->each(function ($contract) use (&$filesToDelete) {
                        $filesToDelete[] = $contract->uuid;
                    });

                    MediationContract::where('agreement_id', $edit_agreement->agreement_id)->delete();
                }

                // Данные договора: суммы + отредактированные пункты + выбранный шаблон
                $contract_points = PointHtml::cleanDocument($request->input('contract_points', []));
                $contract_lang = $this->agreementService->contract_lang(['lang' => $request->input('contract_lang')]);

                $contract_data = [
                    'prepayment' => $data['contract_data']['prepayment'] ?? null,
                    'award' => $data['contract_data']['award'] ?? null,
                    // Язык договора: шапка, подписи и суммы прописью в PDF
                    'lang' => $contract_lang,
                    'points' => $contract_points,
                    'template_id' => $this->saveContractTemplate($request->input('contract_template', []), $contract_points, $contract_lang),
                ];

                $new_mediation_contract = new MediationContract();
                $new_mediation_contract->uuid = str_replace('-', '', (string) Str::uuid());
                $new_mediation_contract->data = Crypt::encryptString(json_encode($contract_data));
                $new_mediation_contract->agreement_id = $agreement_id;
                $new_mediation_contract->status_type_id = 11;
                $new_mediation_contract->save();
            }

            foreach ($data['agreement_parties'] as $key => $party) {
                $hasAttorney = isset($party['data']['attorney']) && $party['data']['attorney']['includes'] === true;

                // Профиль чужого человека не перезаписываем, только дополняем (см. savePartyUser)
                $representative = $hasAttorney ? $this->savePartyUser($party['data']['attorney']['person']) : null;
                $party_user = $this->savePartyUser($party);

                $new_agreement_party = new AgreementParty();
                $new_agreement_party->user_id = $party_user->user_id;

                if($hasAttorney){
                    $new_agreement_party->representative_id = $representative->user_id;
                    $new_agreement_party->attorney_data = Crypt::encryptString(json_encode($party['data']['attorney']));
                }

                // Данные стороны — как их ввели в это соглашение: по ним документ
                // показывается и проверяется (4 цифры телефона), что бы ни стало с профилем
                $party_snapshot = $this->agreementService->make_party_snapshot_from_input($party);
                $new_agreement_party->party_snapshot = $party_snapshot;
                $new_agreement_party->agreement_id = $agreement_id;
                $new_agreement_party->save();

                if($new_mediation_contract && ($party['data']['contract']['includes'] ?? false) === true){
                    $new_mediation_contract_party = new MediationContractParty();
                    $new_mediation_contract_party->user_id = $new_agreement_party->user_id;

                    if(isset($new_agreement_party->representative_id)){
                        $new_mediation_contract_party->representative_id = $new_agreement_party->representative_id;
                    }

                    if(isset($new_agreement_party->attorney_data)){
                        $new_mediation_contract_party->attorney_data = $new_agreement_party->attorney_data;
                    }

                    $new_mediation_contract_party->mediation_contract_id = $new_mediation_contract->mediation_contract_id;
                    $new_mediation_contract_party->is_mediator = 0;
                    // Данные стороны на момент создания договора — те же, что в соглашении
                    $new_mediation_contract_party->party_snapshot = $party_snapshot;
                    $new_mediation_contract_party->save();
                }
            }

            //Сторона медиатора для соглашения
            $new_party = new AgreementParty();
            $new_party->user_id = $data['mediator_id'];
            $new_party->agreement_id = $agreement_id;
            $new_party->is_mediator = 1;
            // Объединение и сертификат — на момент сохранения: PDF пересобирается после каждой
            // подписи и не должен меняться, если медиатор за это время сменил сертификат
            $new_party->party_snapshot = $this->agreementService->make_contract_party_snapshot($data['mediator_id'], true);
            $new_party->save();

            $this->agreementService->create_agreement_file($uuid, $language->lang_id, false);
            $this->agreementService->create_agreement_file($uuid, $language->lang_id, true);

            if ($new_mediation_contract) {
                //Сторона медиатора для договора
                $new_party = new MediationContractParty();
                $new_party->user_id = $data['mediator_id'];
                $new_party->mediation_contract_id = $new_mediation_contract->mediation_contract_id;
                $new_party->is_mediator = 1;
                $new_party->party_snapshot = $this->agreementService->make_contract_party_snapshot($data['mediator_id'], true);
                $new_party->save();

                $this->agreementService->create_mediation_contract_file($agreement_id, $language->lang_id, false);
                $this->agreementService->create_mediation_contract_file($agreement_id, $language->lang_id, true);
            }

                DB::commit();
            } catch (\Throwable $e) {
                DB::rollBack();
                throw $e;
            }

            // Файлы удалённых договоров медиации — после фиксации транзакции
            foreach ($filesToDelete as $contractUuid) {
                DocumentFiles::deleteAll('contract', $contractUuid);
            }

            // Уведомления участникам — после сохранения: их сбой сохранению не мешает
            app(UserNotifier::class)->documentSaved(
                isset($edit_agreement) ? $edit_agreement : $new_agreement,
                (int) auth()->user()->user_id,
                !isset($edit_agreement)
            );

            return response()->json([
                'status' => 'success',
                'uuid' => $uuid
            ], 200);
        }
    }

    /**
     * Договор медиации соглашения, если его подписала хотя бы одна сторона.
     * Дополнительно возвращает mediator_id — медиатора, указанного в договоре.
     */
    /**
     * Пользователь для стороны (или представителя) соглашения по ИИН.
     *
     * Нового человека создаём по введённым данным. Профиль существующего
     * перезаписывает только он сам; чужой ввод лишь заполняет пустые поля.
     * Иначе любой мог подменить чужие ФИО и телефон (а по телефону открываются
     * документы на публичной странице). Соглашение при этом показывает введённые
     * данные — они сохраняются в нём самом (party_snapshot).
     */
    private function savePartyUser(array $person): User
    {
        $name = function ($value) {
            return isset($value) && $value !== '' ? mb_ucwords($value) : null;
        };

        $incoming = is_array($person['data'] ?? null) ? $person['data'] : [];
        $user = User::where('iin', '=', $person['iin'])->first();

        if (!$user) {
            $user = new User();
            $user->iin = $person['iin'];
            $user->first_name = $name($person['first_name'] ?? null);
            $user->last_name = $name($person['last_name'] ?? null);
            $user->given_name = $name($person['given_name'] ?? null);
            $user->data = Crypt::encryptString(json_encode($incoming));
            $user->save();

            $role = new UserRole();
            $role->user_id = $user->user_id;
            $role->role_type_id = 4;
            $role->save();

            return $user;
        }

        $isSelf = (int) $user->user_id === (int) auth()->id();
        $current = $user->data ? json_decode(Crypt::decryptString($user->data), true) : [];

        foreach (['first_name', 'last_name', 'given_name'] as $field) {
            $value = $name($person[$field] ?? null);

            if ($value !== null && ($isSelf || empty($user->{$field}))) {
                $user->{$field} = $value;
            }
        }

        $user->data = Crypt::encryptString(json_encode(
            $isSelf ? $incoming : $this->fillMissing(is_array($current) ? $current : [], $incoming)
        ));
        $user->save();

        return $user;
    }

    // Дополняет профиль введёнными данными, не меняя уже заполненное.
    // Адрес — целиком: улица из одного адреса с городом из другого — чужой адрес
    private function fillMissing(array $current, array $incoming): array
    {
        foreach ($incoming as $key => $value) {
            // Доверенность и участие в договоре относятся к соглашению, а не к человеку
            if (in_array($key, ['attorney', 'contract'], true)) {
                continue;
            }

            if (in_array($key, ['location', 'company_location'], true)) {
                if (empty($current[$key]['id']) && !empty($value['id'] ?? null)) {
                    $current[$key] = $value;
                }

                continue;
            }

            if (!array_key_exists($key, $current) || $current[$key] === null || $current[$key] === '') {
                $current[$key] = $value;
            }
        }

        return $current;
    }

    private function findSignedContract($agreement_id)
    {
        $contract = MediationContract::where('agreement_id', $agreement_id)->first();

        if (!$contract) {
            return null;
        }

        $isSigned = MediationContractParty::where('mediation_contract_id', $contract->mediation_contract_id)
        ->whereNotNull('sigex_sign_id')
        ->exists();

        if (!$isSigned) {
            return null;
        }

        $contract->mediator_id = MediationContractParty::where('mediation_contract_id', $contract->mediation_contract_id)
        ->where('is_mediator', 1)
        ->value('user_id');

        return $contract;
    }

    /**
     * Правила проверки сторон (шаг 1): число сторон, обязательные поля, участие в договоре,
     * уникальность ИИН сторон, представитель — не сторона.
     * Применяются и на шаге 4: финальный запрос — единственный, который сохраняет данные,
     * и прийти он может в обход шага 1.
     */
    private function partiesRules(Request $request, $signed_contract)
    {
        $rules = [];

        // Не меньше двух сторон и разумный предел — ради читаемости PDF и подписания
        $rules['agreement_parties'] = [
            'required',
            'array',
            function ($attribute, $value, $fail) {
                // Не массив — об этом уже сообщило правило array
                if (!is_array($value)) {
                    return;
                }

                if (count($value) < 2) {
                    $fail(__('agreement.parties_min', ['min' => 2]));
                } elseif (count($value) > self::MAX_PARTIES) {
                    $fail(__('agreement.parties_max', ['max' => self::MAX_PARTIES]));
                }
            },
        ];

        // Дальше перебираем стороны — без массива сторон проверять нечего
        // (правило выше само отклонит запрос)
        if (!is_array($request['agreement_parties'])) {
            return $rules;
        }

        $mediationContractIncludes = false; // Флаг для проверки одной из сторон на медиативный договор

        foreach ($request['agreement_parties'] as $index => $party) {
            if (isset($party['data']['contract']['includes']) && $party['data']['contract']['includes'] === true) {
                    $mediationContractIncludes = true;
                    break;
            }
        }

        // У подписанного договора состав сторон зафиксирован — флаги участия не важны
        if($mediationContractIncludes === false && !$signed_contract){
            $rules = array_merge($rules, [
                "contract.includes" => 'required',
            ]);
        }

        foreach ($request['agreement_parties'] as $index => $party) {
            $rules = array_merge($rules, [
                "agreement_parties.$index.data.is_legal" => 'required|boolean',
                "agreement_parties.$index.first_name" => 'required|string',
                "agreement_parties.$index.last_name" => 'required|string',
                "agreement_parties.$index.iin" => ['required', 'string', 'size:12'],
                "agreement_parties.$index.data.phone" => 'required|regex:/^((?!_).)*$/s',
                "agreement_parties.$index.data.location.id" => 'required|numeric',
                "agreement_parties.$index.data.location.street" => 'required|string|between:2,100',
                "agreement_parties.$index.data.location.house" => 'required',

                "agreement_parties.$index.data.location.village" =>
                    "nullable|required_if:agreement_parties.$index.data.location.is_district,true|string",

                "agreement_parties.$index.data.legal_form_id" =>
                    "nullable|required_if:agreement_parties.$index.data.is_legal,true|numeric",

                "agreement_parties.$index.data.post_type_id" =>
                    "nullable|required_if:agreement_parties.$index.data.is_legal,true|numeric",

                "agreement_parties.$index.data.bin" =>
                    "nullable|required_if:agreement_parties.$index.data.is_legal,true|string|size:12",

                "agreement_parties.$index.data.company_name" =>
                    "nullable|required_if:agreement_parties.$index.data.is_legal,true|string",

                "agreement_parties.$index.data.company_location.id" =>
                    "nullable|required_if:agreement_parties.$index.data.is_legal,true|numeric",

                "agreement_parties.$index.data.company_location.village" =>
                    "nullable|required_if:agreement_parties.$index.data.company_location.is_district,true|string",

                "agreement_parties.$index.data.company_location.street" =>
                    "nullable|required_if:agreement_parties.$index.data.is_legal,true|string|between:2,100",

                "agreement_parties.$index.data.company_location.building" =>
                    "nullable|required_if:agreement_parties.$index.data.is_legal,true",
            ]);

            if(isset($party['data']['attorney']) && $request->agreement_parties[$index]['data']['attorney']['includes'] === true){
                $rules = array_merge($rules, [
                    "agreement_parties.$index.data.attorney.type_id" => 'required|numeric',
                    "agreement_parties.$index.data.attorney.num" => 'required',
                    "agreement_parties.$index.data.attorney.date" => 'required|date',
                    "agreement_parties.$index.data.attorney.person.first_name" => 'required|string',
                    "agreement_parties.$index.data.attorney.person.last_name" => 'required|string',
                    "agreement_parties.$index.data.attorney.person.iin" => ['required', 'string', 'size:12'],
                    "agreement_parties.$index.data.attorney.person.data.phone" => 'required|regex:/^((?!_).)*$/s',
                    "agreement_parties.$index.data.attorney.person.data.location.id" => 'required|numeric',
                    "agreement_parties.$index.data.attorney.person.data.location.street" => 'required|string|between:2,100',
                    "agreement_parties.$index.data.attorney.person.data.location.house" => 'required',
                ]);
            }
        }

        // Один человек — одна роль: стороны не повторяются, представитель — не сторона
        $party_iins = $this->partyIins($request['agreement_parties']);

        foreach ($request['agreement_parties'] as $index => $party) {
            $iin = (string) ($party['iin'] ?? '');

            if ($iin !== '' && $party_iins[$iin] !== $index) {
                $rules["agreement_parties.$index.iin"][] = function ($attribute, $value, $fail) use ($party_iins, $iin) {
                    $fail(__('agreement.party_duplicate', ['num' => $party_iins[$iin] + 1]));
                };
            }

            $attorney_iin = (string) ($party['data']['attorney']['person']['iin'] ?? '');

            if (($party['data']['attorney']['includes'] ?? false) === true && $attorney_iin !== '' && isset($party_iins[$attorney_iin])) {
                $rules["agreement_parties.$index.data.attorney.person.iin"][] = function ($attribute, $value, $fail) use ($party_iins, $attorney_iin) {
                    $fail(__('agreement.attorney_is_party', ['num' => $party_iins[$attorney_iin] + 1]));
                };
            }
        }

        return $rules;
    }

    // Медиаторы, которых можно выбрать: активная запись медиатора и активный пользователь
    // ИИН сторон → номер первой стороны с этим ИИН (с нуля)
    private function partyIins($parties)
    {
        $iins = [];

        foreach ((array) $parties as $index => $party) {
            $iin = (string) ($party['iin'] ?? '');

            if ($iin !== '' && !isset($iins[$iin])) {
                $iins[$iin] = $index;
            }
        }

        return $iins;
    }

    private function activeMediators()
    {
        return Mediator::join('users', 'mediators.user_id', '=', 'users.user_id')
        ->where('mediators.status_type_id', 1)
        ->where('users.status_type_id', 1);
    }

    /**
     * Правила для mediator_id: выбран активный медиатор из реестра.
     * Если договор уже подписан, медиатор в нём зафиксирован (совпадение проверяется
     * в начале save()) — его допускаем, даже если с тех пор он заблокирован.
     */
    private function mediatorRules($signed_contract, $parties = [])
    {
        return [
            'required',
            'integer',
            function ($attribute, $value, $fail) use ($signed_contract, $parties) {
                // Медиатор не может быть стороной соглашения или представителем стороны
                // Ключи-ИИН PHP хранит как числа — приводим обратно к строкам
                $iins = array_map('strval', array_keys($this->partyIins($parties)));

                foreach ((array) $parties as $party) {
                    if (($party['data']['attorney']['includes'] ?? false) === true && !empty($party['data']['attorney']['person']['iin'])) {
                        $iins[] = (string) $party['data']['attorney']['person']['iin'];
                    }
                }

                $mediator_iin = User::where('user_id', $value)->value('iin');

                if ($mediator_iin && in_array((string) $mediator_iin, $iins, true)) {
                    $fail(__('agreement.mediator_is_party'));
                    return;
                }

                if ($signed_contract && (int) $value === (int) $signed_contract->mediator_id) {
                    return;
                }

                if (!$this->activeMediators()->where('mediators.user_id', $value)->exists()) {
                    $fail(__('agreement.mediator_unavailable'));
                }
            },
        ];
    }

    // Шаблон соглашения текущего пользователя (чужие шаблоны не находятся)
    private function findOwnAgreementTemplate($template_id, $orFail = false)
    {
        $query = CustomAgreementTemplate::where('template_id', $template_id)
        ->where('user_id', auth()->user()->user_id);

        return $orFail ? $query->firstOrFail() : $query->first();
    }

    // Шаблон соглашения текущего пользователя, не удалённый (чужие и удалённые не находятся)
    private function findActiveAgreementTemplate($template_id)
    {
        return CustomAgreementTemplate::where('template_id', $template_id)
        ->where('user_id', auth()->user()->user_id)
        ->where('status_type_id', 1)
        ->first();
    }

    // Переименование шаблона соглашения
    public function rename_agreement_template(Request $request)
    {
        $template = $this->findActiveAgreementTemplate($request->template_id);

        if (!$template) {
            return response()->json(['message' => __('agreement.agreement_template_not_found')], 404);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
        ], [], [
            'name' => __('validation.attributes.custom_template.name'),
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $template->template_name = mb_ucwords(strip_tags($request->name));
        $template->save();

        return response()->json([
            'template_id' => $template->template_id,
            'template_name' => $template->template_name,
        ], 200);
    }

    // Удаление шаблона соглашения: скрываем из списка (соглашения, созданные по нему, не меняются)
    public function delete_agreement_template(Request $request)
    {
        $template = $this->findActiveAgreementTemplate($request->template_id);

        if (!$template) {
            return response()->json(['message' => __('agreement.agreement_template_not_found')], 404);
        }

        $template->status_type_id = 2;
        $template->save();

        return response()->json(['status' => 'success'], 200);
    }

    /**
     * Сохраняет текст соглашения как шаблон пользователя, если он об этом попросил.
     * Язык шаблона — язык соглашения на момент сохранения.
     * as_new = true — сохранить как новый шаблон, даже если соглашение основано на существующем;
     * удалённый шаблон тоже сохраняется как новый.
     * Возвращает [id шаблона, на котором основано соглашение (или null), создан ли новый шаблон].
     */
    private function saveAgreementTemplate($custom_template, $agreement_data, $agreement_lang_id)
    {
        $template_id = $custom_template['id'] ?? null;
        $save = ($custom_template['save'] ?? false) === true;
        $as_new = ($custom_template['as_new'] ?? false) === true;

        // Чужой шаблон сюда не попадёт: id проверен до сохранения
        $template = $template_id ? $this->findOwnAgreementTemplate($template_id) : null;

        if (!$save) {
            return [$template ? $template->template_id : null, false];
        }

        $created = $as_new || !$template || (int) $template->status_type_id !== 1;

        if ($created) {
            $template = new CustomAgreementTemplate();
            $template->user_id = auth()->user()->user_id;
        }

        $template->template_name = mb_ucwords(strip_tags($custom_template['name']));
        $template->data = $agreement_data;
        $template->lang_id = $agreement_lang_id;
        $template->save();

        return [$template->template_id, $created];
    }

    // Правила проверки договора медиации (шаг 3 и финальное сохранение)
    private function contractRules()
    {
        return [
            // Суммы медиатор пишет прямо в тексте договора (отдельных полей больше нет)
            'contract_points' => [
                'required',
                'array',
                'min:1',
                // Пустой пункт дал бы в PDF строку с одним номером
                function ($attribute, $value, $fail) {
                    $empty = $this->findEmptyPoint($value);

                    if ($empty !== null) {
                        $fail(PointHtml::isFree($value)
                            ? __('agreement.contract_text_empty')
                            : __('agreement.contract_point_empty', ['num' => $empty]));
                    }
                },
            ],
            'contract_lang' => 'nullable|in:' . implode(',', array_keys(\App\Services\AgreementService::DOCUMENT_LANG_IDS)),
            'contract_template.name' => 'nullable|required_if:contract_template.save,true|string|max:255',
        ];
    }

    /**
     * Номер первого пустого пункта («2.1») в дереве пунктов или null.
     * Пустой — без текста после удаления разметки (таблица или картинка текстом считаются).
     */
    private function findEmptyPoint($points, $prefix = '')
    {
        if (!is_array($points)) {
            return null;
        }

        foreach (array_values($points) as $index => $point) {
            $num = $prefix . ($index + 1);
            $content = is_array($point) ? (string) ($point['content'] ?? '') : '';

            $hasEmbed = preg_match('/<(table|img)\b/i', $content) === 1;
            $text = html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $text = trim(str_replace("\u{00A0}", ' ', $text));

            if (!$hasEmbed && $text === '') {
                return $num;
            }

            $nested = $this->findEmptyPoint($point['children'] ?? [], $num . '.');

            if ($nested !== null) {
                return $nested;
            }
        }

        return null;
    }

    // Шаблон договора текущего пользователя, не удалённый (чужие и удалённые не находятся)
    private function findOwnContractTemplate($template_id)
    {
        return CustomMediationContractTemplate::where('template_id', $template_id)
        ->where('user_id', auth()->user()->user_id)
        ->where('status_type_id', 1)
        ->first();
    }

    // Переименование шаблона договора
    public function rename_contract_template(Request $request)
    {
        $template = $this->findOwnContractTemplate($request->template_id);

        if (!$template) {
            return response()->json(['message' => __('agreement.contract_template_not_found')], 404);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
        ], [], [
            'name' => __('validation.attributes.contract_template.name'),
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $template->template_name = mb_ucwords(strip_tags($request->name));
        $template->save();

        return response()->json([
            'template_id' => $template->template_id,
            'template_name' => $template->template_name,
        ], 200);
    }

    // Удаление шаблона договора: скрываем из списка (договоры, созданные по нему, не меняются)
    public function delete_contract_template(Request $request)
    {
        $template = $this->findOwnContractTemplate($request->template_id);

        if (!$template) {
            return response()->json(['message' => __('agreement.contract_template_not_found')], 404);
        }

        $template->status_type_id = 2;
        $template->save();

        return response()->json(['status' => 'success'], 200);
    }

    /**
     * Сохраняет пункты договора как шаблон пользователя, если он об этом попросил.
     * Язык шаблона — язык договора на момент сохранения.
     * as_new = true — сохранить как новый шаблон, даже если договор основан на существующем.
     * Возвращает id шаблона, на котором основан договор (или null).
     */
    private function saveContractTemplate($contract_template, $contract_points, $contract_lang = 'ru')
    {
        $user_id = auth()->user()->user_id;
        $template_id = $contract_template['id'] ?? null;
        $save = ($contract_template['save'] ?? false) === true;
        $as_new = ($contract_template['as_new'] ?? false) === true;

        // Только свои и не удалённые шаблоны
        $template = $template_id ? $this->findOwnContractTemplate($template_id) : null;

        if (!$save) {
            return $template ? $template->template_id : null;
        }

        if ($as_new || !$template) {
            $template = new CustomMediationContractTemplate();
            $template->user_id = $user_id;
        }

        $template->template_name = mb_ucwords($contract_template['name']);
        $template->data = Crypt::encryptString(json_encode($contract_points));
        $template->lang_id = $this->agreementService->document_lang_id($contract_lang);
        $template->save();

        return $template->template_id;
    }

    /**
     * Подпись документа текущим пользователем (кнопка «Подписать», NCALayer и QR в открытой вкладке).
     * Подписывать может только сторона документа или её представитель.
     */
    public function sign(Request $request)
    {
        $mode = $request->input('mode');

        if (!in_array($mode, ['agreement', 'contract'], true)) {
            return response()->json(['message' => 'Invalid mode'], 422);
        }

        $agreement = Agreement::where('uuid', $request->uuid)->first();

        if (!$agreement) {
            return response()->json(['message' => 'Document not found'], 404);
        }

        if (!$this->isDocumentSigner(auth()->user(), $agreement, $mode)) {
            return response()->json(['message' => __('agreement.sign_forbidden')], 403);
        }

        // Медиатор подписывает последним — после всех сторон документа
        if ($this->agreementService->mediatorMustWait(auth()->id(), $agreement, $mode)) {
            return response()->json(['code' => 4572, 'message' => __('agreement.mediator_signs_last')], 409);
        }

        // Его подпись завершает соглашение и списывает подпись из пакета — без подписей нельзя
        if ($mode === 'agreement' && app(SignatureBalance::class)->blocksMediatorSigning(auth()->id(), $agreement)) {
            return response()->json(['code' => 'no_signatures', 'message' => __('billing.no_signatures')], 409);
        }

        return $this->signDocument($agreement->uuid, $mode, $request->input('signature'), $request->input('lang'));
    }

    /**
     * Сохранить подпись документа: SIGEX, подписи сторон, перегенерация PDF.
     * Без проверки пользователя — её делает вызывающий (sign) или SIGEX
     * (подпись из приложения eGov, AuthController::completeDocumentSign: подпись проверяет SIGEX по ИИН сторон).
     */
    public function signDocument($uuid, $mode, $signature, $lang)
    {
        DB::beginTransaction();

        try {
            $apiUrl = Config::get('constants.sigex_api');

            // Подписи одного соглашения — по очереди: две одновременные первые подписи
            // иначе создали бы в SIGEX два документа, и один перезаписал бы другой
            $agreement = Agreement::where('uuid', $uuid)->lockForUpdate()->firstOrFail();
            $contract = MediationContract::where('agreement_id', $agreement->agreement_id)->first();
            $language = $this->languageOrDefault($lang);

            [$document, $parties, $model, $type] = $this->resolveContext($mode, $agreement, $contract);

            // Формируем список уникальных ИИН для настроек Sigex
            $ids = collect($parties)->map(function ($p) {
                if (isset($p->attorney) && $p->attorney->includes === true) {
                    $iin = $p->attorney->person->iin;
                } else {
                    $iin = $p->iin;
                }
                return 'IIN' . $iin; // Сначала собираем просто плоский список строк
            })
            ->unique() // 🌟 УДАЛЯЕМ ДУБЛИКАТЫ ИИН (если один поверенный за двоих)
            ->map(function ($iin) {
                return [
                    'iin' => $iin
                ];
            })
            ->values()
            ->toArray();

            if (!$document->sigex_document_id) {
                // 📌 Создание документа
                $responseData = $this->sigexRequest('POST', $apiUrl, [
                    'title' => $document->uuid . '.pdf',
                    'signType' => 'cms',
                    'signature' => $signature,
                    'settings' => $this->buildSettings($ids, count($ids)),
                ]);

                $documentId = $responseData['documentId'];
                $fileBytes = DocumentFiles::get($type, 'original', $document->uuid);

                if ($fileBytes === null) {
                    DB::rollBack();
                    return response()->json(['status' => 'error', 'message' => 'File not found'], 404);
                }

                $this->sigexUpload($apiUrl, $documentId, $fileBytes);

                $document->sigex_document_id = $documentId;
                $document->save();
            } else {
                // 📌 Подпись существующего документа
                $this->sigexRequest('POST', $apiUrl . '/' . $document->sigex_document_id, [
                    'signType' => 'cms',
                    'signature' => $signature,
                ]);
            }

            // 📌 Получение актуальных подписей из Sigex
            $responseData = $this->sigexRequest('GET', $apiUrl . '/' . $document->sigex_document_id);

            // Кто подписал сейчас — для уведомлений: стороны, у которых подпись появилась
            $partyIds = collect($parties)->pluck('id')->all();
            $signedBefore = $model::whereIn('id', $partyIds)->whereNotNull('sigex_sign_id')->pluck('id')->all();

            $this->updateSignatures($parties, $responseData['signatures'], $model, $document);

            $signerIds = $model::whereIn('id', array_diff($partyIds, $signedBefore))
                ->whereNotNull('sigex_sign_id')
                ->get(['user_id', 'representative_id'])
                ->map(fn ($party) => $party->representative_id ?: $party->user_id)
                ->all();

            // 📌 Регенерация файла (чтобы наложить штампы подписей на PDF)
            $this->generateDocument($type, $agreement, $language);

            DB::commit();

            // Уведомления участникам: новая подпись, подписан всеми, очередь медиатора
            app(UserNotifier::class)->documentSigned($agreement, $mode, $signerIds);

            // Все стороны подписали — письмо медиатору, что его очередь. После ответа:
            // подписавший не ждёт отправки почты, а сбой почты не влияет на подпись
            $notifyAgreementId = $agreement->agreement_id;
            dispatch(function () use ($notifyAgreementId, $mode) {
                $fresh = Agreement::find($notifyAgreementId);

                if ($fresh) {
                    app(\App\Services\MediatorNotifier::class)->notifyIfMediatorTurn($fresh, $mode);
                }
            })->afterResponse();

            return response()->json([
                'status' => 'success',
                'uuid' => $agreement->uuid
            ]);
        } catch (SigexException $e) {
            DB::rollBack();

            // Ответ SIGEX (например, «подпись не того ИИН») — понятен пользователю
            return response()->json([
                'status' => 'error',
                'sigex_error' => true,
                'message' => $e->getMessage()
            ], 400);
        } catch (\Throwable $e) {
            DB::rollBack();

            // Внутренние подробности — только в лог
            Log::error('Agreement sign failed', [
                'uuid' => $uuid,
                'mode' => $mode,
                'error' => $e->getMessage(),
            ]);

            app(ErrorAlerts::class)->exception($e, 'Сбой при подписании');

            return response()->json([
                'status' => 'error',
                'message' => __('agreement.sign_failed')
            ], 500);
        }
    }

    public function get_cms_file(Request $request){
        $agreement = Agreement::where('uuid', $request->uuid)
        ->firstOrFail();

        if (!in_array($request->type, ['agreement', 'contract'], true)) {
            return response()->json(['message' => 'Invalid type'], 422);
        }

        // .cms содержит сам документ — только тем, кто может его видеть
        if (!$this->canAccessAgreement(auth()->user(), $agreement)) {
            return response()->json(['message' => __('agreement.access_denied')], 403);
        }

        $contract = MediationContract::where('agreement_id', $agreement->agreement_id)->first();

        $api_url = Config::get('constants.sigex_api');

        [$document, $parties, $model, $type] = $this->resolveContext($request->type, $agreement, $contract);

        if($document->sigex_document_id){
            $fileBytes = DocumentFiles::get($type, 'original', $document->uuid);

            if ($fileBytes === null) {
                return response()->json(['status' => 'error', 'message' => 'File not found'], 404);
            }

            $response = Http::withHeaders([
                'Content-Type' => 'application/octet-stream',
                'Content-Length' => strlen($fileBytes),
            ])->withBody(
                $fileBytes,
                'application/octet-stream'
            )->post($api_url.'/'.$document->sigex_document_id.'/buildEzSigner');

            $responseData = $response->json();

            if (!$response->successful() || isset($responseData['message'])) {
                return response()->json([
                    'status' => 'error',
                    'message' => $responseData['message'] ?? 'Unknown error'
                ], 400);
            }

            $cmsBinary = base64_decode($responseData['signature']);

            return response($cmsBinary, 200, [
                'Content-Type' => 'application/pkcs7-mime'
            ]);
        }

        // Документ ещё никто не подписал — в SIGEX его нет
        return response()->json(['message' => __('agreement.cms_not_ready')], 404);
    }

    /* ---------- Доступ ---------- */

    // Язык по коду; неизвестный или пустой — русский (иначе ->lang_id у null и ошибка 500)
    private function languageOrDefault($tag)
    {
        return Language::where('lang_tag', '=', $tag)->first()
            ?? Language::where('lang_tag', '=', 'ru')->first();
    }

    // Чужие соглашения в списке видит только главный администратор; открыть их не может никто (договор присоединения, раздел 9)
    private function isSuperAdmin($user)
    {
        return $user && $user->hasRole('super_admin');
    }

    // Открыть соглашение: инициатор, сторона или представитель стороны соглашения или договора
    private function canAccessAgreement($user, $agreement)
    {
        if (!$user) {
            return false;
        }

        if ((int) $agreement->initiator_id === (int) $user->user_id) {
            return true;
        }

        $userId = $user->user_id;

        $inAgreement = AgreementParty::where('agreement_id', $agreement->agreement_id)
            ->where(function ($query) use ($userId) {
                $query->where('user_id', $userId)->orWhere('representative_id', $userId);
            })
            ->exists();

        if ($inAgreement) {
            return true;
        }

        return MediationContractParty::join('mediation_contracts as access_mc', 'mediation_contract_parties.mediation_contract_id', '=', 'access_mc.mediation_contract_id')
            ->where('access_mc.agreement_id', $agreement->agreement_id)
            ->where(function ($query) use ($userId) {
                $query->where('mediation_contract_parties.user_id', $userId)
                    ->orWhere('mediation_contract_parties.representative_id', $userId);
            })
            ->exists();
    }

    // Подписывать документ: сторона этого документа (соглашения или договора) или её представитель
    private function isDocumentSigner($user, $agreement, $mode)
    {
        if (!$user) {
            return false;
        }

        $userId = $user->user_id;
        $ownParty = function ($query) use ($userId) {
            $query->where('user_id', $userId)->orWhere('representative_id', $userId);
        };

        if ($mode === 'agreement') {
            return AgreementParty::where('agreement_id', $agreement->agreement_id)->where($ownParty)->exists();
        }

        $contract = MediationContract::where('agreement_id', $agreement->agreement_id)->first();

        return $contract
            && MediationContractParty::where('mediation_contract_id', $contract->mediation_contract_id)->where($ownParty)->exists();
    }

    private function resolveContext($mode, $agreement, $contract)
    {
        if ($mode === 'agreement') {
            $parties = AgreementParty::leftJoin('users', 'agreement_parties.user_id', '=', 'users.user_id')
                ->select('agreement_parties.id', 'agreement_parties.representative_id', 'agreement_parties.attorney_data', 'users.iin')
                ->where('agreement_parties.agreement_id', $agreement->agreement_id)
                ->get();

            foreach ($parties as $party) {
                if (!empty($party->attorney_data)) {
                    $party->attorney = json_decode(Crypt::decryptString($party->attorney_data));
                } else {
                    $party->attorney = null;
                }
            }

            return [
                $agreement,
                $parties,
                AgreementParty::class,
                'agreement'
            ];
        }

        if ($mode === 'contract') {
            if (!$contract) {
                throw new \Exception('Contract not found');
            }

            $parties = MediationContractParty::leftJoin('users', 'mediation_contract_parties.user_id', '=', 'users.user_id')
                ->select('mediation_contract_parties.id', 'mediation_contract_parties.representative_id', 'mediation_contract_parties.attorney_data', 'users.iin')
                ->where('mediation_contract_parties.mediation_contract_id', $contract->mediation_contract_id)
                ->get();

            foreach ($parties as $party) {
                if (!empty($party->attorney_data)) {
                    $party->attorney = json_decode(Crypt::decryptString($party->attorney_data));
                } else {
                    $party->attorney = null;
                }
            }

            return [
                $contract,
                $parties,
                MediationContractParty::class,
                'contract'
            ];
        }

        throw new \Exception('Invalid mode');
    }

    private function buildSettings($ids, $limit)
    {
        return [
            'private' => false,
            'signaturesLimit' => $limit,
            'switchToPrivateAfterLimitReached' => false,
            'unique' => ['iin'],
            'signersRequirements' => $ids,
            'strictSignersRequirements' => true,
            'publicDuringPreregistration' => false,
            'publicWhileLessThanSignatures' => 0,
            'documentAccess' => [],
            'forceArchive' => false,
            'tempStorageAfterRegistration' => 0,
        ];
    }

    private function sigexRequest($method, $url, $data = [])
    {
        $response = Http::withHeaders([
            'Content-Type' => 'application/json',
        ])->$method($url, $data);

        $json = $response->json();

        // Проверяем на ошибку
        if (!$response->successful() || isset($json['message'])) {
            
            // 📝 Записываем подробности в лог
            // В лог — без самих подписей и данных документа: только что именно отправляли
            Log::error('Sigex Request Failed', [
                'url'     => $url,
                'method'  => $method,
                'status'  => $response->status(), // HTTP код ответа (400, 404, 500 и т.д.)
                'fields'  => array_keys($data),
                'response'=> $json                 // Что ответил Sigex (там будет точная причина)
            ]);

            // 4xx — ошибка подписанта (не тот ключ, истёк сертификат), об этом не сообщаем
            if ($response->serverError()) {
                app(ErrorAlerts::class)->failure('SIGEX не работает', ['Подписание, код ' . $response->status()]);
            }

            throw new SigexException($json['message'] ?? 'Sigex error');
        }

        return $json;
    }

    private function sigexUpload($apiUrl, $documentId, $fileBytes)
    {
        $response = Http::withHeaders([
            'Content-Type' => 'application/octet-stream',
            'Content-Length' => strlen($fileBytes),
        ])->withBody(
            $fileBytes,
            'application/octet-stream'
        )->post("$apiUrl/$documentId/data");

        $json = $response->json();

        if ($response->serverError()) {
            app(ErrorAlerts::class)->failure('SIGEX не работает', ['Отправка документа, код ' . $response->status()]);
        }

        if (!$response->successful() || isset($json['message'])) {
            throw new SigexException($json['message'] ?? 'Upload error');
        }
    }

    private function updateSignatures($parties, $signatures, $model, $document)
    {
        
        // Карта: [ 'ИИН_подписанта' => [ID строк сторон] ]. Один подписант может подписывать
        // за несколько сторон (представитель по доверенности) — его подпись засчитывается всем
        $index = collect($parties)->groupBy(function ($p) {
            if (isset($p->attorney) && ($p->attorney->includes ?? false) === true) {
                return $p->attorney->person->iin;
            }

            return $p->iin;
        })->map(function ($group) {
            return $group->pluck('id')->all();
        })->toArray();

        $signedIins = [];

        foreach ($signatures as $signature) {
            // Убираем префикс "IIN", приходящий от Sigex
            $iin = str_replace('IIN', '', $signature['userId']);

            if (isset($index[$iin])) {
                $signedIins[] = $iin;

                // Отмечаем подписанными все стороны этого подписанта
                $model::whereIn('id', $index[$iin])->update([
                    'sigex_sign_id' => $signature['signId'],
                    'sigex_sign' => Crypt::encryptString(json_encode($signature)),
                    'signed_at' => Carbon::createFromTimestamp($signature['storedAt'] / 1000, 'Asia/Almaty'),
                ]);
            }
        }

        $totalCount = count($index);
        $signedCount = count(array_unique($signedIins));

        // Логика статусов документа
        if ($signedCount > 0) {
            $document->status_type_id = 12; // Частично подписан
        }

        if ($signedCount === $totalCount && $totalCount > 0) {
            $document->status_type_id = 13; // Полностью подписан всем сторонами
        }

        $document->save();

        // Соглашение подписано всеми — списываем подпись из пакета медиатора (один раз)
        if ($document instanceof Agreement) {
            app(SignatureBalance::class)->chargeSignedAgreement($document);
        }
    }

    private function generateDocument($type, $agreement, $language)
    {
        if ($type === 'agreement') {
            $this->agreementService->create_agreement_file(
                $agreement->uuid,
                $language->lang_id,
                true
            );
        } else {
            $this->agreementService->create_mediation_contract_file(
                $agreement->agreement_id,
                $language->lang_id,
                true
            );
        }
    }
}
