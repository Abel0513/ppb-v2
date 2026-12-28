<?php
namespace App\Http\Controllers\Ppb;

use App\Services\Ppb\AnalystScheduleTags;
use App\Services\Ppb\AssignmentEligibility;
use App\Http\Controllers\Controller;
use App\Models\PpbAccount;
use App\Models\PpbAnalyst;
use App\Models\PpbGame;
use App\Services\Ppb\GameStartTime;
use App\Services\Ppb\Evaluation\PublicAnalystIdentity;
use App\Services\Ppb\Evaluation\EvaluationSubjects;
use Illuminate\Support\Facades\Schema;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use App\Services\Ppb\Line\LineBindingAdmin;
use App\Services\Ppb\Line\LinePendingContacts;
use App\Support\Ppb\MaskedLineId;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** PPB AN1 | 2026-11-04 | Preserve legacy analyst user_type=3 without granting schedule permissions. */
/** PPB A3 | 2026-11-03 | Analyst roster, separate from A2 login accounts. */
class AnalystController extends Controller
{
    public function index(Request $request): View
    {
        $category=$request->validate(['category'=>'sometimes|in:analyst,admin,temporary'])['category']??'analyst';
        if ($category!=='analyst') {
            $people=DB::table('ppb_staff')->where('category',$category)->orderByDesc('id')->get();
            $lineOwner = $this->lineOwner();
            return view('ppb.analysts-index',compact('category','people','lineOwner')
                + ($lineOwner ? app(LineBindingAdmin::class)->staffOverview($people) : []));
        }
        $lineOwner = $this->lineOwner();
        if ($lineOwner) {
            return $this->ownerIndex($request, app(LineBindingAdmin::class), app(LinePendingContacts::class));
        }

        $keyword = MaskedLineId::redact(trim((string) $request->query('q', '')));
        $analysts = PpbAnalyst::query()->select(['id','account_id','name','display_name','status','user_type','color','background','rating_level','analyst_level'])->with('account:id,username')
            ->when($keyword !== '', fn ($q) => $q->where(function ($s) use ($keyword) {
                $like = '%'.addcslashes($keyword, '%_\\').'%';
                $s->where('name', 'like', $like)->orWhere('display_name', 'like', $like);
            }))->orderByDesc('id')->paginate(20)->appends(['q' => $keyword]);
        return view('ppb.analysts-index', compact('analysts','keyword','lineOwner'))
            ->with('visibility', $this->listVisibility($analysts));
    }

    private function ownerIndex(Request $request, LineBindingAdmin $admin, LinePendingContacts $pending): View
    {
        abort_if($request->hasAny(['line_id','line_name','line_user_id','user_hash','provider_id','channel_id']), 422, 'LINE_PENDING_INPUT');
        $validator = Validator::make($request->query(), [
            'q' => ['nullable','string','max:100'],
            'filter' => ['nullable','in:all,unbound,bound,anomaly,inactive'],
            'page' => ['nullable','integer','min:1'],
            'pending_page' => ['nullable','integer','min:1'],
        ]);
        abort_if($validator->fails(), 422, 'LINE_PENDING_INPUT');
        $data = $validator->validated();
        $keyword = MaskedLineId::redact(trim($data['q'] ?? ''));
        $filter = $data['filter'] ?? 'all';
        // Both pagers retain only validated, redacted query values.
        $request->query->replace(array_merge($data, compact('filter'), ['q' => $keyword]));
        try {
            $analysts = $admin->overview($keyword, $filter, (int) ($data['page'] ?? 1), $request->url());
            $linePending = $pending->listing();
            $blocked = $admin->blocked();
            $unbindBlocked = $admin->blocked(false);
        } catch (\Illuminate\Database\QueryException $e) {
            throw new \RuntimeException('LINE_ADMIN_READ_FAILED');
        }

        return view('ppb.analysts-index', compact('analysts', 'keyword', 'filter', 'linePending', 'blocked', 'unbindBlocked'))
            ->with('lineOwner', true)->with('visibility', $this->listVisibility($analysts));
    }

    private function listVisibility(\Illuminate\Contracts\Pagination\LengthAwarePaginator $analysts): array
    {
        // Both list variants use the same page of IDs without exposing private analyst fields.
        if (!Schema::hasColumn('ppb_analysts', 'schedule_visible')) {
            return [];
        }

        return DB::table('ppb_analysts')->whereIn('id', collect($analysts->items())->pluck('id'))
            ->pluck('schedule_visible', 'id')->all();
    }

    public function scheduleVisibility(Request $request, PpbAnalyst $analyst): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate(['schedule_visible' => ['required', 'boolean']]);
        $visible = (bool) $data['schedule_visible'];
        // Use the query builder so no other profile field (including updated_at) is touched.
        DB::table('ppb_analysts')->where('id', $analyst->id)->update(['schedule_visible' => $visible]);

        return response()->json(['schedule_visible' => $visible]);
    }

    public function create(): View { return $this->form(null); }
    public function edit(PpbAnalyst $analyst): View { return $this->form($analyst); }

    private function form(?PpbAnalyst $analyst): View
    {
        if ($analyst) {
            $analyst = clone $analyst;
            unset($analyst->line_id, $analyst->line_name);
            $analyst->syncOriginal();
        }

        $scheduleTags = AnalystScheduleTags::options();
        $checkedTags = $analyst && $scheduleTags ? (AnalystScheduleTags::forAnalysts([$analyst->id])[$analyst->id] ?? []) : [];
        return view($analyst && request()->boolean('modal') ? 'ppb.analysts-edit-modal' : 'ppb.analysts-form', compact('analyst', 'scheduleTags', 'checkedTags'));
    }

    public function store(Request $request): RedirectResponse
    {
        if($error=$this->linePreflight($request,null))return $error;
        $data = $this->validated($request, null);
        // Owner L1: allocate on explicit analyst creation, never on a public GET.
        $identityReady=\Illuminate\Support\Facades\Schema::hasTable('ppb_public_analyst_ids');
        $profiles=$identityReady?app(\App\Services\Ppb\Evaluation\PublicAnalystIdentity::class)->reservations():[];
        try{$analyst = $this->write(function () use ($request, $data,$identityReady,$profiles) {
            $analyst = PpbAnalyst::create(\Illuminate\Support\Arr::except($data,['line_id','schedule_visible','schedule_tags','new_schedule_tag']));
            AnalystScheduleTags::save($analyst->id, $data);
            $this->lineWrite($data,$analyst);
            if($identityReady)app(\App\Services\Ppb\Evaluation\PublicAnalystIdentity::class)->allocate($profiles);
            $this->audit($request, 'analyst.created#'.$analyst->id);
            return $analyst;
        });}catch(HttpExceptionInterface $e){if($error=$this->lineFormError($request,$e->getMessage()))return $error;throw $e;}
        return redirect()->route('ppb.analysts.index')->with('status', '分析師資料已建立（ID '.$analyst->id.'）。');
    }

    public function update(Request $request, PpbAnalyst $analyst): RedirectResponse|View
    {
        if($error=$this->linePreflight($request,$analyst))return $error;
        $data = $this->validated($request, $analyst);
        try{$this->write(function () use ($request, $data, $analyst) {
            // First read in this transaction. Scheduling locks the same people before writing.
            // Read duties without locking games here to avoid reversing the game → analyst order.
            $analyst = PpbAnalyst::whereKey($analyst->id)->lockForUpdate()->firstOrFail();
            $inactive = $data['status'] === 'inactive';
            if ($inactive || $analyst->user_type !== $data['user_type']) {
                $this->checkFutureDuties($analyst, $inactive, $data['user_type']);
            }
            $this->lineWrite($data,$analyst);
            $analyst->update(\Illuminate\Support\Arr::except($data,['line_id','schedule_visible','schedule_tags','new_schedule_tag']));
            AnalystScheduleTags::save($analyst->id, $data);
            if (in_array($data['user_type'], [0, 1], true) && Schema::hasTable('ppb_public_analyst_ids')) {
                $identity = app(PublicAnalystIdentity::class);
                $subject = app(EvaluationSubjects::class)->forNative((int) $analyst->id);
                if ($identity->id($subject) === null) {
                    $identity->allocate($identity->reservations());
                }
            }
            $this->audit($request, 'analyst.updated#'.$analyst->id);
        });}catch(HttpExceptionInterface $e){if($error=$this->lineFormError($request,$e->getMessage()))return $error;throw $e;}
        if ($request->boolean('modal')) return view('ppb.analysts-edit-saved');
        return redirect()->route('ppb.analysts.index')->with('status', '分析師資料已更新。');
    }

    private function checkFutureDuties(PpbAnalyst $analyst, bool $inactive, int $type): void
    {
        $checkPicks = $inactive || !in_array($type, AssignmentEligibility::WRITERS, true);
        $checkReview = $inactive || !in_array($type, AssignmentEligibility::REVIEWERS, true);
        if (!$checkPicks && !$checkReview) return;

        $games = PpbGame::where('status', 'scheduled')
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '>', now('UTC')));
        $clock = app(GameStartTime::class);
        $future = static function (PpbGame $game) use ($clock): bool {
            $start = $clock->actual($game) ?? $game->recommended_at;
            return !$start || $start->isFuture();
        };
        if ($checkPicks && (clone $games)->whereHas('assignments', fn ($q) => $q
            ->where('current_analyst_id', $analyst->id)->where('status', 'active')
            ->when(Schema::hasColumn('ppb_games', 'has_long_article'), fn ($q) => $q
                ->where(fn ($q) => $q->where('kind', '!=', 'long')->orWhere('ppb_games.has_long_article', true))))
            ->get()->contains($future)) {
            abort(422, $inactive ? '這位分析師仍有尚未開賽的有效排班，請先重新指派後再停用。'
                : '這位分析師仍有尚未開賽的稿件指派，請先改派或保留分析師身分。');
        }
        if ($checkReview && $games->where('reviewer_analyst_id', $analyst->id)->get()->contains($future)) {
            abort(422, '仍有尚未開賽的核稿班次，請先改派核稿人員。');
        }
    }

    private function lineOwner():bool
    {
        $actor=Auth::guard('ppb')->user();return $actor&&$actor->is_active&&$actor->roles()->where('code','owner')->exists();
    }
    private function lineFormError(Request $request,?string $code):?RedirectResponse
    {
        if($code===null||!isset(LineBindingAdmin::MANUAL_ERRORS[$code]))return null;
        // Never flash private LINE fields, including when JSON clients hit this HTML form action.
        return back()->withErrors(['line_id'=>LineBindingAdmin::MANUAL_ERRORS[$code]])->withInput($request->except(['line_id','line_name','_token','_method']));
    }
    private function linePreflight(Request $request,?PpbAnalyst $analyst):?RedirectResponse
    {
        $value=$request->input('line_id');if($value===null||$value==='')return null;
        if(!$this->lineOwner())return $this->lineFormError($request,'LINE_OWNER_REQUIRED');
        $status=$request->input('status');
        $code=app(LineBindingAdmin::class)->manualProblem($analyst,$value,is_string($status)?$status:'');
        return $this->lineFormError($request,$code);
    }

    private function lineWrite(array $data,PpbAnalyst $analyst):void
    {
        // D3/D5: never prefill the full ID; blank hand-paste means keep. Explicit removal uses owner unbind.
        $value=$data['line_id']??null;if($value===null||$value==='')return;
        $actor=Auth::guard('ppb')->user();abort_unless($this->lineOwner(),403,'LINE_OWNER_REQUIRED');
        app(\App\Services\Ppb\Line\LineBindingAdmin::class)->manual((int)$analyst->id,$value,$data['line_name']??null,(int)$actor->id);
    }

    private function validated(Request $request, ?PpbAnalyst $analyst): array
    {
        $canPrivate=Auth::guard('ppb')->user()->hasPpbPermission('accounts.manage');
        abort_if($request->hasAny(['line_id','line_name'])&&!$canPrivate,403);
        $strictInteger=static function($attribute,$value,$fail):void{
            if(!is_int($value)&&!(is_string($value)&&preg_match('/^[0-9]+$/D',$value)))$fail($attribute.' 必須是整數，不接受布林或小數。');
        };
        $data = $request->validate([
            'id'=>['missing'],
            'schedule_visible'=>['sometimes','boolean'],
            'schedule_tags'=>['sometimes','array'],
            'schedule_tags.*'=>[$strictInteger,'integer','distinct','exists:ppb_analyst_tags,id'],
            'new_schedule_tag'=>['nullable','string','max:40','not_in:全部','not_regex:/[\x00-\x1F\x7F]/'],
            'color'=>['sometimes','nullable','string','regex:/^#[0-9a-fA-F]{6}$/D'],
            'background'=>['sometimes','nullable','string','regex:/^#[0-9a-fA-F]{6}$/D'],
            'wp_photo'=>['sometimes','nullable',$strictInteger,'integer','min:1','max:'.PHP_INT_MAX],
            'author_id'=>['sometimes','nullable',$strictInteger,'integer','min:0','max:'.PHP_INT_MAX],
            'rating_level'=>['sometimes','nullable',$strictInteger,'integer',Rule::in([0,1,2,3])],
            'analyst_level'=>['sometimes','nullable',$strictInteger,'integer',Rule::in([0,1])],
            'line_id'=>['sometimes','nullable','string','max:255','not_regex:/[\x00-\x1F\x7F]/'],
            'line_name'=>['sometimes','nullable','string','max:255','not_regex:/[\x00-\x1F\x7F]/'],
            'name' => ['required', 'string', 'max:100'],
            'display_name' => ['nullable', 'string', 'max:100'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
            'user_type'=>['required',$strictInteger,Rule::in(['0','1','2','3',0,1,2,3])],
            'account_id' => ['nullable', $strictInteger, 'integer', Rule::exists('ppb_accounts', 'id')],
            'internal_notes' => ['nullable', 'string', 'max:2000'],
        ]);
        if (!empty($data['account_id'])) {
            $account = PpbAccount::findOrFail($data['account_id']);
            abort_unless($account->roles()->where('code','analyst')->exists(), 422, '只能綁定分析師角色的帳號。');
            abort_if($account->roles()->whereIn('code',['owner','manager'])->exists(), 422, '管理員帳號不能綁定分析師主檔。');
            abort_if(PpbAnalyst::where('account_id', $account->id)
                ->when($analyst, fn ($q) => $q->whereKeyNot($analyst->id))->exists(), 422, '該帳號已綁定其他分析師。');
        }
        $data['user_type'] = (int)$data['user_type'];
        foreach(['account_id','display_name','internal_notes'] as $field){
            if(!$analyst||array_key_exists($field,$data))$data[$field]=$data[$field]??null;
        }
        return $data;
    }

    private function write(callable $save): mixed
    {
        try{return DB::transaction($save);}
        catch(\Illuminate\Database\QueryException $error){
            // QueryException includes SQL bindings. Never chain private LINE
            // input into ordinary exception reports, even after a rollback.
            throw new \RuntimeException('ANALYST_MASTER_WRITE_FAILED_DB_'.(int)($error->errorInfo[1]??0));
        }
    }

    private function audit(Request $request, string $event): void
    {
        DB::table('ppb_auth_audits')->insert([
            'account_id' => Auth::guard('ppb')->id(), 'event' => $event,
            'ip' => substr((string)$request->ip(),0,45),
            'user_agent' => substr((string)$request->userAgent(),0,255),
            'created_at' => now(),
        ]);
    }
}
