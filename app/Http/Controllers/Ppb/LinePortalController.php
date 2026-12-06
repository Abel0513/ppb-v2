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
        if ($page === 'analyst') return response()->view('ppb.line.home', ['label' => $analyst->display_name ?: $analyst->name]);
        $month = $this->month($request);
        $label = $analyst->display_name ?: $analyst->name;
        $picks = in_array($page, ['schedule', 'upload', 'longtext'], true) ? $this->portal->picks((int) $analyst->id, $month, $page) : [];
        if ($page === 'upload') $picks = array_values(array_filter($picks, fn ($p) => $p['editable']));
        if ($page === 'longtext') $picks = array_values(array_filter($picks, fn ($p) => $p['is_long'] && $p['editable']));
        $videos = $page === 'schedule' ? $this->portal->videos((int) $analyst->id, $month) : [];
        $stats = $page === 'stats' ? $this->portal->stats((int) $analyst->id, $month) : [];
        return response()->view('ppb.line.portal', compact('page', 'month', 'label', 'picks', 'videos', 'stats'));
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
        if ($kind === 'long') {
            $mode = $data['mode'] ?? 'text';
            abort_if(($mode === 'text' && $request->hasFile('file')) || ($mode === 'file' && trim((string) ($data['text'] ?? '')) !== ''), 422, 'LINE_CONTENT_MODE_CONFLICT');
            abort_if($mode === 'file' && !$request->hasFile('file'), 422, 'LINE_FILE_REQUIRED');
            $text = $mode === 'file' ? $reader->read($request->file('file')) : $reader->text((string) ($data['text'] ?? ''));
        } else {
            abort_if($request->hasFile('file'), 422);
            $text = $reader->text((string) ($data['short_analysis'] ?? ''));
            abort_if(trim($data['recommend_pick']) === '', 422);
        }
        $this->portal->submit((int) $analyst->id, (int) $data['pick_id'], $kind, $text,
            trim((string) ($data['recommend_pick'] ?? '')), $data['revision_token'], $data['request_id']);
        try {
            app(\App\Services\Ppb\Line\LineManuscriptEffects::class)->run((int) $data['pick_id'], $kind);
        } catch (\Throwable $e) {
            // The manuscript transaction has committed. Never log exception text/request credentials.
            try { \App\Services\Ppb\Line\LineAudit::event((int) $assignment->game_id, 'line.effects_unavailable', ['assignment_id' => (int) $assignment->id]); } catch (\Throwable $auditFailure) {
                \Illuminate\Support\Facades\Log::warning('LINE_EFFECT_AUDIT_UNAVAILABLE');
            }
        }
        $status = \Illuminate\Support\Facades\DB::table('ppb_line_manuscript_states')->where('assignment_id', $data['pick_id'])->value('wp_status');
        $message = '上傳成功，已存 V2；'.(['published' => '已發布', 'uncertain' => '發布待核對', 'processing' => '發布處理中'][$status] ?? '待發布').'。';
        if ($request->expectsJson()) return response()->json(['code' => 200, 'msg' => $message, 'publication_status' => $status]);
        return redirect()->route('ppb.line.liff.'.($kind === 'long' ? 'longtext' : 'upload'))->with('line_status', $message);
    }

    public function content(Request $request, int $assignment)
    {
        $analyst = $request->attributes->get('ppb_line_analyst');
        abort_if($request->has('url'), 422, 'LINE_REMOTE_CONTENT_FORBIDDEN');
        return response()->json(['code' => 200, 'content' => $this->portal->content((int) $analyst->id, $assignment)]);
    }
}
