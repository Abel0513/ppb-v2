<?php
namespace App\Http\Controllers\Ppb;

use App\Http\Controllers\Controller;
use App\Models\{PpbAnalyst, PpbAssignment};
use App\Services\Ppb\Line\{AnalystPortal, LongTextReader};
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class LinePortalController extends Controller
{
    public function __construct(private AnalystPortal $portal) {}

    private function month(Request $request): string
    {
        $data = $request->validate(['month' => ['nullable', 'date_format:Y-m', 'after_or_equal:2000-01', 'before_or_equal:2999-12']]);
        return $data['month'] ?? now('Asia/Taipei')->format('Y-m');
    }

    public function page(Request $request, PpbAnalyst $analyst, string $page)
    {
        if ($page === 'analyst') {
            $v=$request->validate(['p'=>['nullable','integer'],'page'=>['nullable','integer']]);
            $canChooseAuthor=app(\App\Services\Ppb\Line\StandalonePosts::class)->mayChooseAuthor($analyst->id);
            $authors=$canChooseAuthor?app(\App\Services\Ppb\Line\StandalonePosts::class)->authors():collect();
            // ULF:10,213 / DSH:750-762: standalone sidebar entry is separate from the four-ID author picker.
            $hasMultiPage=$canChooseAuthor && \Illuminate\Support\Facades\DB::table('ppb_legacy_analyst_links')->where('analyst_id',$analyst->id)->whereIn('legacy_analyst_id',[3,5,49])->exists();
            return response()->view('ppb.line.home',app(\App\Services\Ppb\Line\AnalystWorkbench::class)->page($analyst->id,(int)($v['p']??$v['page']??1))
                +['label'=>$analyst->display_name?:$analyst->name,'canChooseAuthor'=>$canChooseAuthor,'authors'=>$authors,'hasMultiPage'=>$hasMultiPage]);
        }
        if($page==='stats'){
            $subject=app(\App\Services\Ppb\Evaluation\EvaluationSubjects::class)->forNative((int)$analyst->id);
            $id=app(\App\Services\Ppb\Evaluation\PublicAnalystIdentity::class)->id($subject);
            if($id===null)return response('找不到分析師',404);
            return redirect()->route('ppb.public.analyst_stats_liff',['id'=>$id] + ($request->filled('month') ? ['month'=>$this->month($request)] : []));
        }
        $month = $this->month($request);
        if(in_array($page,['longtext','upload'],true))$request->validate(['pick_id'=>['nullable','integer','min:1']]);
        $label = $analyst->display_name ?: $analyst->name;
        $standalone=$page==='longtext' && $request->query('mode')==='standalone';
        $canChooseAuthor=$standalone && app(\App\Services\Ppb\Line\StandalonePosts::class)->mayChooseAuthor($analyst->id);
        // ULF:219-224: eligible author types; retain V2 active/WP-author guards and id order.
        $authors=$canChooseAuthor?app(\App\Services\Ppb\Line\StandalonePosts::class)->authors():collect();
        $picks = !$standalone && in_array($page, ['schedule', 'upload', 'longtext'], true) ? $this->portal->picks((int) $analyst->id, $month, $page) : [];
        if ($page === 'upload') $picks = array_values(array_filter($picks, fn ($p) => $p['editable']));
        if ($page === 'longtext') $picks = array_values(array_filter($picks, fn ($p) => $p['is_long'] && $p['editable']));
        $videos = $page === 'schedule' ? $this->portal->videos((int) $analyst->id, $month) : [];
        $viewer = $this->viewerKey($analyst);
        return response()->view('ppb.line.portal', compact('viewer', 'page', 'month', 'label', 'picks', 'videos','standalone','canChooseAuthor','authors'));
    }

    private function viewerKey(PpbAnalyst $analyst): string
    {
        return hash_hmac('sha256', 'liff-viewer:'.$analyst->id, config('app.key'));
    }

    public function sessionToken(Request $request)
    {
        return response()->json([
            'viewer' => $this->viewerKey($request->attributes->get('ppb_line_analyst')),
            'token' => $request->session()->token(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function submit(Request $request)
    {
        $analyst = $request->attributes->get('ppb_line_analyst');
        $kind = (string) $request->route('kind');
        $data = $request->validate([
            'pick_id' => ['required', 'integer', 'min:1'], 'revision_token' => ['required', 'regex:/^[a-f0-9]{64}$/D'],
            'request_id' => ['required', 'uuid'], 'recommend_pick' => [$kind === 'long' ? 'nullable' : 'required', 'string', 'max:3000'],
            'short_analysis' => ['nullable', 'string', 'max:60000'], 'text' => ['nullable', 'string', 'max:60000'],
            'file' => ['nullable', 'file', 'max:5120'], 'mode' => ['nullable', Rule::in(['text', 'file'])],
            'line_id' => ['prohibited'], 'analyst_id' => ['prohibited'], 'author_id' => ['prohibited'], 'url' => ['prohibited'],
        ]);
        // Authorize ownership before parsing a file or disclosing local manuscript content.
        $assignment = PpbAssignment::whereKey($data['pick_id'])->firstOrFail();
        abort_unless($this->portal->accessible($assignment, (int) $analyst->id, $kind), 404);
        $reader = app(LongTextReader::class);
        $rawFile=null;
        $rawText=(string)$request->input($kind==='long'?'text':'short_analysis','');
        if ($kind === 'long') {
            $mode = $data['mode'] ?? 'text';
            abort_if(($mode === 'text' && $request->hasFile('file')) || ($mode === 'file' && trim((string) ($data['text'] ?? '')) !== ''), 422, 'LINE_CONTENT_MODE_CONFLICT');
            abort_if($mode === 'file' && !$request->hasFile('file'), 422, 'LINE_FILE_REQUIRED');
            $text = $mode === 'file' ? $this->readLongFile($request->file('file'),$reader) : $reader->text((string) ($data['text'] ?? ''));
            if ($mode==='file') $rawFile=app(\App\Services\Ppb\Line\ManuscriptArchive::class)->fileMeta($request->file('file'));
        } else {
            abort_if($request->hasFile('file'), 422);
            $text = $reader->text((string) ($data['short_analysis'] ?? ''));
            abort_if(trim($data['recommend_pick']) === '', 422);
        }
        $this->portal->submit((int) $analyst->id, (int) $data['pick_id'], $kind, $text,
            trim((string) ($data['recommend_pick'] ?? '')), $data['revision_token'], $data['request_id'], false, $rawFile ? (strtolower($request->file('file')->getClientOriginalExtension())==='txt' ? (string)file_get_contents($request->file('file')->getRealPath()) : $text) : $rawText, $rawFile,
            workbench: $request->routeIs('ppb.workbench.longtext'));
        try {
            app(\App\Services\Ppb\Line\LineManuscriptEffects::class)->run((int) $data['pick_id'], $kind);
        } catch (\Throwable $e) {
            // The manuscript transaction has committed. Never log exception text/request credentials.
            try { \App\Services\Ppb\Line\LineAudit::event((int) $assignment->game_id, 'line.effects_unavailable', ['assignment_id' => (int) $assignment->id]); } catch (\Throwable $auditFailure) {
                \Illuminate\Support\Facades\Log::warning('LINE_EFFECT_AUDIT_UNAVAILABLE');
            }
        }
        app(\App\Services\Ppb\Schedule\UploadLotteryNumber::class)->fillAfterResponse((int)$assignment->game_id);
        $status = \Illuminate\Support\Facades\DB::table('ppb_line_manuscript_states')->where('assignment_id', $data['pick_id'])->value('wp_status');
        // Legacy liff_upload.html:232 / liff_longtext.html:238 alert 「上傳成功！」; keep the V2 publication state as a suffix unless published.
        $message = '上傳成功！'.($status === 'published' ? '' : '（'.(['uncertain' => '發布待核對', 'processing' => '發布處理中'][$status] ?? '待發布').'）');
        if ($kind === 'long') {
            $message = \App\Services\Ppb\Line\LongPublishNotice::afterUpload($assignment->refresh(), $status);
        }
        if ($request->expectsJson()) return response()->json(['code' => 200, 'msg' => $message, 'publication_warning' => $kind === 'long' && $status !== 'published' ? $message : null, 'publication_status' => $status, 'next_request_id' => (string) \Illuminate\Support\Str::uuid()]);
        return redirect()->route('ppb.line.liff.'.($kind === 'long' ? 'longtext' : 'upload'))->with('line_status', $message);
    }

    public function standalone(Request $request)
    {
        $analyst=$request->attributes->get('ppb_line_analyst');
        $data=$request->validate(['category'=>['required','integer','between:1,9999999'],'author_analyst_id'=>['nullable','integer','min:1'],
            'request_id'=>['required','uuid'],'mode'=>['nullable',Rule::in(['text','file'])],'text'=>['nullable','string','max:60000'],'file'=>['nullable','file','max:5120'],
            'pick_id'=>['prohibited'],'line_id'=>['prohibited'],'analyst_id'=>['prohibited'],'url'=>['prohibited']],['category.required'=>'請選擇文章分類']);
        $service=app(\App\Services\Ppb\Line\StandalonePosts::class);
        abort_if(isset($data['author_analyst_id'])&&!$service->mayChooseAuthor($analyst->id),422,'LINE_AUTHOR_PICKER_DENIED');
        $mode=$data['mode']??'text';$reader=app(LongTextReader::class);$raw=(string)$request->input('text','');$file=null;
        abort_if(($mode==='text'&&$request->hasFile('file'))||($mode==='file'&&trim($raw)!==''),422,'LINE_CONTENT_MODE_CONFLICT');
        if($mode==='file'){
            abort_unless($request->hasFile('file'),422,'LINE_FILE_REQUIRED');
            $text=$this->readLongFile($request->file('file'),$reader);$file=app(\App\Services\Ppb\Line\ManuscriptArchive::class)->fileMeta($request->file('file'));$raw=$file['raw_file_ext']==='txt'?(string)file_get_contents($request->file('file')->getRealPath()):$text;
        }else$text=$reader->text($raw);
        $post=$service->submit($analyst->id,$data,$text,$raw,$file);$service->publish($post->id);
        $published=\Illuminate\Support\Facades\DB::table('ppb_standalone_posts')->where('id',$post->id)->where('submitted_analyst_id',$analyst->id)->firstOrFail();
        // StandalonePosts::publish stores only the verified WP readback link. No new external call.
        $view=$published->status==='published' && $published->wp_site==='https://csdatw.com' && (int)$published->wp_post_id>0
            && is_string($published->wp_url) && strlen($published->wp_url)<=500 && preg_match('~^https://csdatw\\.com/[^\\s]*$~D',$published->wp_url)
            ? $published->wp_url : '';
        if($request->expectsJson())return response()->json(['id'=>$post->id,'status'=>$published->status,'view'=>$view]);
        return redirect()->route('ppb.line.liff.longtext',['mode'=>'standalone'])->with('line_status','上傳成功，已保存獨立長文。');
    }
    /** Legacy Line/LiffController::uploadLongArticleText: reject before archiving either upload path. */
    private function readLongFile(\Illuminate\Http\UploadedFile $file, LongTextReader $reader): string
    {
        if (!in_array(strtolower($file->getClientOriginalExtension()), ['docx','odt','txt','pdf'], true)) {
            throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json(['code'=>400,'msg'=>'只支援 docx / odt / txt / pdf'],400));
        }
        try { return $reader->read($file); }
        catch (\App\Services\Ppb\Line\EmptyLongText $e) {
            throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json(['code'=>500,'msg'=>'檔案解析失敗'],500));
        }
    }

    public function autosave(Request $request)
    {
        // D18 / ULF:716-753: both fields overwrite the official manuscript, never a draft.
        $data=$request->validate(['pick_id'=>['required','integer','min:1'],'revision_token'=>['required','string','regex:/^[a-f0-9]{64}$/D'],
            'retry_token'=>['sometimes','string','regex:/^[a-f0-9]{64}$/D'],
            'recommend_pick'=>['present','nullable','string','max:3000'],'short_analysis'=>['present','nullable','string','max:60000'],
            'line_id'=>['prohibited'],'analyst_id'=>['prohibited'],'author_id'=>['prohibited']]);
        $tokens=app(\App\Services\Ppb\Line\WorkbenchAutosave::class)->save($request->attributes->get('ppb_line_analyst')->id,$data,
            workbench: $request->routeIs('ppb.workbench.autosave'));
        return response()->json(['saved'=>true]+$tokens);
    }

    public function draft(Request $request)
    {
        $data=$request->validate(['pick_id'=>['required','integer','min:1'],'revision_token'=>['required','regex:/^[a-f0-9]{64}$/D'],
            'draft_seq'=>['required','integer','min:1'],'recommend_pick'=>['nullable','string','max:3000'],'short_analysis'=>['nullable','string','max:60000'],
            'line_id'=>['prohibited'],'analyst_id'=>['prohibited'],'author_id'=>['prohibited'],'url'=>['prohibited']]);
        return response()->json(['saved'=>app(\App\Services\Ppb\Line\ManuscriptDrafts::class)->save($request->attributes->get('ppb_line_analyst')->id,$data)]);
    }

    public function content(Request $request, int $assignment)
    {
        $analyst = $request->attributes->get('ppb_line_analyst');
        abort_if($request->has('url'), 422, 'LINE_REMOTE_CONTENT_FORBIDDEN');
        return response()->json(['code' => 200, 'content' => $this->portal->content((int) $analyst->id, $assignment)]);
    }
}
