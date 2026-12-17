<?php

namespace App\Http\Controllers;

use App\Models\Language;
use App\Services\JoiningContracts;
use App\Services\MediatorApplications;
use Illuminate\Http\Request;
use Validator;

/**
 * Проверка заявок медиаторов — только администратор (middleware admin в routes/api.php).
 */
class MediatorApplicationController extends Controller
{
    private $applications;

    public function __construct(MediatorApplications $applications)
    {
        $this->applications = $applications;
    }

    // ?status=pending|returned|signing|approved|rejected, ?search=ФИО
    public function index(Request $request, JoiningContracts $contracts)
    {
        $status = in_array($request->status, [
            MediatorApplications::PENDING, MediatorApplications::RETURNED, MediatorApplications::SIGNING,
            MediatorApplications::APPROVED, MediatorApplications::REJECTED,
        ], true) ? $request->status : null;

        $langId = Language::where('lang_tag', $this->setLang($request))->value('lang_id');

        $list = $this->applications->listForAdmin($status, mb_substr((string) $request->search, 0, 100), (int) $langId);
        $signed = $contracts->latestSigned(array_column(array_column($list['applications'], 'user'), 'user_id'));

        foreach ($list['applications'] as &$application) {
            $application['contract'] = $contracts->format($signed->get($application['user']['user_id']));
        }

        return response()->json($list + [
            'pending' => $this->applications->pendingCount(),
            'contract_enabled' => JoiningContracts::enabled(),
        ], 200);
    }

    public function pendingCount()
    {
        return response()->json(['pending' => $this->applications->pendingCount()], 200);
    }

    public function certificate($id)
    {
        return CabinetController::certificateResponse(optional($this->applications->find((int) $id))->cert_file);
    }

    public function approve(Request $request, $id)
    {
        $this->setLang($request);

        return $this->result($this->applications->approve((int) $id, auth()->id()));
    }

    // status: returned — на доработку, rejected — отказ. Без пояснения медиатор не поймёт, что делать
    public function decline(Request $request, $id)
    {
        $this->setLang($request);

        $validator = Validator::make($request->all(), [
            'status' => 'required|in:' . MediatorApplications::RETURNED . ',' . MediatorApplications::REJECTED,
            'comment' => 'required|string|max:1000',
        ], ['comment.required' => __('mediator.comment_required')]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        return $this->result(
            $this->applications->decline((int) $id, $request->status, trim($request->comment), auth()->id())
        );
    }

    private function result(?string $error)
    {
        return $error
            ? response()->json(['message' => __($error)], 422)
            : response()->json(['ok' => true], 200);
    }

    private function setLang(Request $request): string
    {
        $lang = in_array($request->lang, ['ru', 'kk'], true) ? $request->lang : 'ru';
        app()->setLocale($lang);

        return $lang;
    }
}
