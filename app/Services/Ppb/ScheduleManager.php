<?php
namespace App\Services\Ppb;

use App\Models\PpbAssignment;
use App\Models\PpbGame;
use App\Support\Ppb\RequestMemo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * PPB B1. Every number operation holds a scope-row lock and a DB transaction.
 * Old submissions are linked to ppb_games.id, NEVER the display label G/E number.
 * No WordPress network action is taken here.
 */
class ScheduleManager
{
    /** Exact V2 storage composition, shared by saving and the published-long guard. */
    public static function matchupText(?string $league,?string $matchup):string
    {
        return trim(($league!==''?$league.' ':'').$matchup);
    }

    private function reject(string $message): never {
        throw ValidationException::withMessages(['schedule'=>$message]);
    }
    /** Shared lock order for admin WP number coordination; must be inside a transaction. */
    public function scope(string $month, int $type): void {
        DB::table('ppb_schedule_scopes')->insertOrIgnore(['month_key'=>$month,'game_type'=>$type]);
        DB::table('ppb_schedule_scopes')->where('month_key',$month)
            ->where('game_type',$type)->lockForUpdate()->first();
    }
    private function active(string $month,int $type) {
        return PpbGame::where('month_key',$month)->where('game_type',$type)
            ->whereNotNull('active_number');
    }
    // Historical duplicates keep their display number even if the active owner is deleted.
    private function reservedNumbers(string $month,int $type) {
        return PpbGame::where('month_key',$month)->where('game_type',$type)
            ->where(fn($q)=>$q->whereNotNull('active_number')->orWhere('status','!=','cancelled'));
    }
    // Current reads are required even when a caller already opened a
    // REPEATABLE READ transaction before invoking this nested service.
    private function verifiedWp(PpbGame $game): bool {
        return $game->wp_locked_at!==null || $game->publications()->where('status','published')
            ->whereNotNull('verified_at')->orderBy('id')->lockForUpdate()->first(['id'])!==null;
    }
    private function unresolvedWp(PpbGame $game): bool {
        return $game->hasUnresolvedWp(lock: true);
    }
    private function assignmentHistory(PpbAssignment $assignment): bool {
        return $this->lineHistory([$assignment->id]) || $assignment->substitutions()->orderBy('id')->lockForUpdate()->first(['id'])!==null
            || DB::table('ppb_submissions')->where('assignment_id',$assignment->id)
                ->orderBy('id')->lockForUpdate()->first(['id'])!==null;
    }
    private function attachedHistory(PpbGame $game): bool {
        $assignments=$game->assignments()->orderBy('id')->lockForUpdate()->get(['id']);
        if ($this->lineHistory($assignments->pluck('id')->all())) return true;
        if ($game->submissions()->orderBy('id')->lockForUpdate()->first(['id'])!==null) return true;
        if ($assignments->isNotEmpty() && DB::table('ppb_substitutions')->whereIn('assignment_id',$assignments->pluck('id')->all())
            ->orderBy('id')->lockForUpdate()->first(['id'])!==null) return true;
        return DB::table('ppb_schedule_events')->where('game_id',$game->id)->where('event','legacy_archived_pick')
            ->orderBy('id')->lockForUpdate()->first(['id'])!==null;
    }
    private function lineHistory(array $ids): bool
    {
        return Schema::hasTable('ppb_line_manuscript_states') && DB::table('ppb_line_manuscript_states')->whereIn('assignment_id', $ids)
            ->where(fn ($q) => $q->where('open_substitute', true)->orWhere('wp_status', '!=', 'pending')->orWhereNotNull('content_sha256')->orWhereNotNull('wp_post_id'))
            ->orderBy('assignment_id')->lockForUpdate()->first(['assignment_id']) !== null;
    }
    private function removeEmptyLineState(array $ids): void
    {
        if (Schema::hasTable('ppb_manuscript_drafts')) DB::table('ppb_manuscript_drafts')->whereIn('assignment_id',$ids)->delete();
        if (Schema::hasTable('ppb_line_manuscript_states')) DB::table('ppb_line_manuscript_states')->whereIn('assignment_id', $ids)
            ->where('open_substitute', false)->where('wp_status', 'pending')->whereNull('content_sha256')->whereNull('wp_post_id')->delete();
    }
    private function event(int $gameId,string $action,array $details=[]): void {
        DB::table('ppb_schedule_events')->insert([
            'game_id'=>$gameId,'actor_id'=>Auth::guard('ppb')->id(),
            'event'=>$action,'detail_json'=>json_encode($details,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
            'created_at'=>now(),
        ]);
    }
    /** Inserts before next occupied slot, stopping at a released number or any locked WP row. */
    private function openNumber(string $month,int $type,int $target): void {
        if ($target < 1) $this->reject('插入位置無效。');
        $occupied = $this->active($month,$type)
            ->where('active_number','>=',$target)->orderBy('active_number')->lockForUpdate()->get();
        $toShift=[];
        $cursor=$target;
        foreach ($occupied as $game) {
            if ($game->active_number !== $cursor) break; // available gap
            if ($this->verifiedWp($game) || $this->unresolvedWp($game)) {
                $this->reject('插入位置後有已上傳或待查 WordPress 的賽事，無法順延；請新增至最後。');
            }
            // PPB INS1: submitted, substituted and archived legacy exception rows never move.
            if ($this->attachedHistory($game)) {
                $this->reject('插入位置後存在已有投稿、代班或歷史例外的賽事，無法安全順延；請新增至最後。');
            }
            $toShift[]=$game;
            $cursor++;
        }
        if ($this->reservedNumbers($month,$type)->whereNull('active_number')
            ->whereBetween('game_number',[$target,$cursor])->lockForUpdate()->first(['id'])) {
            $this->reject('插入位置與歷史賽事編號重複，請新增至最後。');
        }
        // Descending updates keep unique(month,type,active_number) satisfied.
        for ($n=count($toShift)-1;$n>=0;$n--) {
            $item=$toShift[$n]; $from=(int)$item->game_number;
            $item->update(['game_number'=>$from+1,'active_number'=>$from+1]);
            $this->event($item->id,'renumber.insert',['old'=>$from,'new'=>$from+1]);
        }
    }
    /** Pull the next contiguous non-WP entry into a vacated slot; stop at gaps or locks. */
    private function compactAfter(string $month,int $type,int $vacated): void {
        for ($target=$vacated;$target<100000;$target++) {
            if ($this->reservedNumbers($month,$type)->where('game_number',$target)->lockForUpdate()->first(['id'])) break;
            $next=$this->active($month,$type)->where('active_number',$target+1)->lockForUpdate()->first();
            if (!$next || $this->verifiedWp($next) || $this->unresolvedWp($next)
                || $this->attachedHistory($next)) break; // PPB INS1: preserve all attached history.
            $old=(int)$next->game_number;
            $next->update(['game_number'=>$target,'active_number'=>$target]);
            $this->event($next->id,'renumber.compact',['old'=>$old,'new'=>$target]);
        }
    }
    /** Called with the month/type scope locked. Keep the existing order within each time slot. */
    private function reorderForTime(PpbGame $edited): void
    {
        $month = $edited->month_key;
        $type = $edited->game_type;
        if (!$edited->active_number) $this->reject('歷史賽事沒有現行編號，無法安全重排。');

        $oldTime = $edited->getOriginal('recommended_at');
        $newTime = $edited->recommended_at;
        if (!$oldTime) $this->reject('原推薦時間無法確認，無法安全重排。');
        $earlier = $newTime->lt($oldTime);
        $vacated = $edited->active_number;
        $moves = [];

        // Walk only in the direction of the edit. Cross old-time ties, stop at new-time
        // ties or a pre-existing inversion; never sort the surrounding schedule.
        while ($next = $this->active($month, $type)
            ->where('active_number', $earlier ? '<' : '>', $vacated)
            ->orderBy('active_number', $earlier ? 'desc' : 'asc')->lockForUpdate()->first()) {
            $time = $next->recommended_at;
            if (!$time || ($earlier
                ? $time->lte($newTime) || $time->gt($oldTime)
                : $time->gte($newTime) || $time->lt($oldTime))) break;

            $moves[$next->id] = [$next, $vacated];
            $vacated = $next->active_number;
        }
        if (!$moves) return;
        $moves[$edited->id] = [$edited, $vacated];

        foreach ($moves as [$game]) {
            if ($game->game_number !== $game->active_number || !$game->recommended_at || $game->status === 'cancelled') {
                $this->reject("{$game->display_code} 的編號或推薦時間無法確認，無法安全重排。");
            }
            if ($this->verifiedWp($game) || $this->unresolvedWp($game) || $this->attachedHistory($game)) {
                $this->reject("{$game->display_code} 已有投稿、代班、發布或歷史紀錄，無法安全重排，推薦時間未變更。");
            }
        }
        $targets = array_column($moves, 1);
        if ($this->reservedNumbers($month, $type)->whereNull('active_number')
            ->whereIn('game_number', $targets)->lockForUpdate()->first(['id'])) {
            $this->reject('重排涉及歷史保留編號，推薦時間未變更。');
        }

        // Release only the moving rows inside this transaction to satisfy the unique active index.
        PpbGame::whereKey(array_keys($moves))->update(['active_number' => null]);
        foreach ($moves as [$game, $target]) {
            $old = $game->game_number;
            $game->update(['game_number' => $target, 'active_number' => $target]);
            $this->event($game->id, 'renumber.time', ['old' => $old, 'new' => $target]);
        }
    }

    private function nextNumber(string $month,int $type): int {
        $last=$this->reservedNumbers($month,$type)->orderByDesc('game_number')->lockForUpdate()->first(['game_number']);
        return 1+(int)($last?->game_number ?? 0);
    }
    private function resolveNumber(string $month,int $type,string $position,?int $anchorId): int {
        if ($position==='append') return $this->nextNumber($month,$type);
        if (!in_array($position,['before','after'],true) || !$anchorId) $this->reject('請選擇有效的插入位置。');
        $anchor=PpbGame::whereKey($anchorId)->lockForUpdate()->first();
        if (!$anchor || $anchor->month_key!==$month || $anchor->game_type!==$type ||
            $anchor->status==='cancelled' || !$anchor->active_number) {
            $this->reject('插入參考賽事不在同月、同類型的現行班表內。');
        }
        $number=$anchor->active_number+($position==='after'?1:0);
        $this->openNumber($month,$type,$number);
        return $number;
    }
    public function create(array $data,array $slots,string $position='append',?int $anchorId=null): PpbGame {
        if (($data['status'] ?? null) === 'cancelled') $this->reject('不支援取消賽事，請使用刪除流程。');
        return DB::transaction(function () use ($data,$slots,$position,$anchorId) {
            $month=$data['month_key']; $type=$data['game_type'];
            $this->scope($month,$type);
            $num=$this->resolveNumber($month,$type,$position,$anchorId);
            AssignmentEligibility::lock(AssignmentEligibility::roster($slots),
                $data['reviewer_analyst_id'] ?? null);
            $game=PpbGame::create($data+['game_number'=>$num,'active_number'=>$num,'status'=>'scheduled']);
            $this->syncSlots($game,$slots);
            $this->event($game->id,'game.created',['number'=>$game->display_code,'position'=>$position]);
            return $game;
        },3);
    }
    public function update(PpbGame $game,array $data,array $slots,?string $expectedVersion=null,bool $wpMetadataOnly=false,bool $numberSynchronized=false): PpbGame {
        $expectedVersion ??= ScheduleVersion::game($game);
        return DB::transaction(function () use ($game,$data,$slots,$expectedVersion,$wpMetadataOnly,$numberSynchronized) {
            // Scope lock precedes game lock (consistent with insert/delete/cancel).
            $this->scope((string)$game->month_key,(int)$game->game_type);
            $locked=PpbGame::whereKey($game->id)->lockForUpdate()->firstOrFail();
            $children=$locked->assignments()->orderBy('id')->lockForUpdate()->get();
            $numberOnly = ($wpMetadataOnly || $numberSynchronized) && array_keys($data) === ['lottery_no']
                && !array_filter($slots['short'] ?? []) && empty($slots['bonus']) && empty($slots['long'])
                && empty($slots['_clear']) && empty($slots['_content']);
            if (!$numberOnly || !hash_equals(ScheduleVersion::number($locked), $expectedVersion)) {
                ScheduleVersion::assert($expectedVersion, ScheduleVersion::game($locked, $children, lock: true, content: $numberSynchronized ? ($slots['_content'] ?? []) : null));
            }
            if ($locked->status==='cancelled') $this->reject('已取消的賽事只能查看歷史。');
            if (($data['month_key'] ?? $locked->month_key) !== $locked->month_key ||
                ($data['game_type'] ?? $locked->game_type) !== $locked->game_type) {
                $this->reject('既有賽事不可直接跨月份或 G/E 類型搬移，請使用取消與重新建立。');
            }
            if (isset($data['recommended_at'])) {
                $locked->recommended_at = $data['recommended_at'];
                if ($locked->isDirty('recommended_at')) $this->reorderForTime($locked);
            }
            $written = $children->where('status','active')->whereIn('kind',['pick','bonus']);
            $existing = empty($slots['_content']) ? collect() : app(\App\Services\Ppb\Line\AssignmentManuscripts::class)->batch($written, true);
            if(!empty($slots['_content']))foreach($written as $a){
                $key=$a->kind==='bonus'?'b':(string)$a->slot_no;if(!isset($slots['_content'][$key]))continue;
                $rows = $existing->get($a->id);
                abort_if($rows && $rows->count() > 1, 409, 'LINE_SUBMISSION_CONFLICT');
                $s = $rows?->first();
                if ($s && $s->assignment_id === null) {
                    [$changes] = app(FormManuscripts::class)->changes($a, $s, $slots['_content'][$key]);
                    $next = $a->kind === 'bonus' ? ($slots['bonus'] ?? null) : ($slots['short'][$key] ?? null);
                    if (!$changes && (!$next || (int) $next === (int) $a->current_analyst_id)
                        && !in_array($a->kind.':'.$a->slot_no, $slots['_clear'] ?? [], true)) {
                        unset($slots['_content'][$key]);
                        continue;
                    }
                    DB::table('ppb_submissions')->where('id', $s->id)->whereNull('assignment_id')->update(['assignment_id'=>$a->id]);
                }
            }
            $verified = $this->verifiedWp($locked);
            if ($this->unresolvedWp($locked)) {
                $this->reject('已有 WP 發布或待查紀錄，先確認 WP 狀態才可編輯。');
            }
            $writers = AssignmentEligibility::roster($slots);
            foreach ($children->where('status', 'active') as $child) {
                $key = $child->kind.':'.$child->slot_no;
                $next = $child->kind === 'pick' ? ($slots['short'][$child->slot_no] ?? null) : ($slots[$child->kind] ?? null);
                if ($child->kind === 'long' && !($data['has_long_article'] ?? $locked->has_long_article)) {
                    continue;
                }
                if ($wpMetadataOnly && !$next && !in_array($key, $slots['_clear'] ?? [], true)) {
                    $writers[] = $child->current_analyst_id;
                }
            }
            $reviewer = array_key_exists('reviewer_analyst_id', $data) ? $data['reviewer_analyst_id'] : $locked->reviewer_analyst_id;
            AssignmentEligibility::lock($writers, $reviewer, [...$children->pluck('current_analyst_id'), $locked->reviewer_analyst_id]);
            if ($wpMetadataOnly) {
                if (!$verified) $this->reject('WP 狀態已變更，請重新讀取賽事。');
                $numberChanged = array_key_exists('lottery_no', $data) && $data['lottery_no'] !== $locked->lotteryNumber();
                if ($numberChanged) {
                    if(!$numberSynchronized){
                    $ownedClear = config('ppb_line.long_number_swap_enabled')
                        && app(\App\Services\Ppb\Line\LongNumberSwap::class)->canClear($locked);
                    if($ownedClear){
                        if($data['lottery_no']!==null&&!is_string($data['lottery_no']))$this->reject('編號格式錯誤：只能填 1–10 位數字，留空或填 0 代表清空（8888）');
                        try{app(\App\Services\Ppb\Line\LongNumberDocument::class)->number($data['lottery_no']??'');}
                        catch(\App\Services\Ppb\Line\LongNumberException $e){$this->reject('編號格式錯誤：只能填 1–10 位數字，留空或填 0 代表清空（8888）');}
                    }
                    if (!$ownedClear && (!is_string($data['lottery_no']) || trim($data['lottery_no']) === '' || $data['lottery_no'] === '8888'
                        || !app(\App\Services\Ppb\Line\LineOperations::class)->canFillLotteryNumber($locked))) {
                        $this->reject('僅可補填已確認以 8888 佔位發布的長文編號。');
                    }
                    }
                    $notes = json_decode((string) $locked->notes, true);
                    if (!is_array($notes)) $notes = ['notes' => $locked->notes];
                    if ($data['lottery_no'] === null) unset($notes['lottery_no']);
                    else $notes['lottery_no'] = $data['lottery_no'];
                    $locked->notes = json_encode($notes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                    if(!$numberSynchronized)DB::table('ppb_line_manuscript_states')->whereIn('assignment_id', $children->where('kind', 'long')->pluck('id'))
                        ->where('wp_status', 'published')->update(['wp_status' => 'pending', 'updated_at' => now()]);
                    $this->event($locked->id, 'line.number_corrected', ['assignment_ids' => $children->where('kind', 'long')->pluck('id')->all()]);
                }
                // ADM:1365-1485: wp_locked_at retains the numbering latch, not a blanket field lock.
                $metadata=array_diff_key($data,array_flip(['lottery_no','notes','game_number','active_number','status','month_key','game_type']));
                if(isset($data['notes'])){
                    $notes=json_decode((string)$data['notes'],true);$oldNotes=json_decode((string)$locked->notes,true);
                    if(is_array($notes)){$notes['lottery_no']=$oldNotes['lottery_no']??null;$metadata['notes']=json_encode($notes,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);}
                }
                $locked->update($metadata);
                // ADM:1365-1426: submitted short/BONUS attribution is editable; long content is not.
                $reassign = [];
                $short = [];
                $retained = $children->keyBy('id');
                foreach($children as $child){
                    // D19 / ADM:1391-1395,1422-1425,1462-1468: explicit empty slots remove manuscripts.
                    if(($child->kind!=='long'||$locked->has_long_article)&&in_array($child->kind.':'.$child->slot_no,$slots['_clear']??[],true)||($child->kind==='long'&&$locked->has_long_article&&in_array('long:1',$slots['_clear']??[],true))){
                        $this->removeEditedSlot($child);$retained->forget($child->id);continue;
                    }
                    if($child->kind==='long'&&!$locked->has_long_article)continue;
                    $next=$child->kind==='pick'?($slots['short'][$child->slot_no]??null):($child->kind==='bonus'?($slots['bonus']??null):($child->kind==='long'?($slots['long']??null):null));
                    if ($child->kind === 'pick') $short[$child->slot_no] = (int)($next ?: $child->current_analyst_id);
                    if ($next && (int)$next !== (int)$child->current_analyst_id) $reassign[] = [$child, (int)$next];
                }
                $missing = $slots;
                foreach ($children as $child) {
                    if ($child->kind === 'pick') unset($missing['short'][$child->slot_no]);
                    else unset($missing[$child->kind]);
                }
                // Number-only edits must tolerate pre-existing multi-seat takeovers.
                if (array_filter($missing['short'] ?? []) || array_filter($reassign, fn ($move) => $move[0]->kind === 'pick')) {
                    $this->assertDistinctShorts($short + ($missing['short'] ?? []), $children);
                }
                $this->moveSeats($reassign, fn () => $this->fillPublishedSlots($locked, $retained, $missing));
                app(FormManuscripts::class)->apply($locked,$slots['_content']??[]);
                $this->event($locked->id, 'game.updated', ['number' => $locked->display_code, 'wp_metadata_only' => true]);
                return $locked;
            }
            // ADM:1446-1452: an existing long post retains #177's number-only synchronization gate.
            if(!$numberSynchronized && $verified && array_key_exists('lottery_no',$data) && $data['lottery_no']!==$locked->lotteryNumber())
                $this->reject('已發布長文的編號請使用編號同步流程。');
            if($numberSynchronized){$notes=json_decode((string)($data['notes']??$locked->notes),true);if(!is_array($notes))$notes=['notes'=>$locked->notes];
                if(($data['lottery_no']??null)===null)unset($notes['lottery_no']);else $notes['lottery_no']=$data['lottery_no'];$data['notes']=json_encode($notes,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);unset($data['lottery_no']);}
            unset($data['game_number'],$data['active_number'],$data['status']);
            $locked->update($data);
            if (!$numberOnly) $this->syncSlots($locked,$slots);
            app(FormManuscripts::class)->apply($locked,$slots['_content']??[]);
            $this->event($locked->id,'game.updated',['number'=>$locked->display_code]);
            return $locked;
        },3);
    }
    /** D2: fill an unpublished game's missing number without synchronizing/removing any slots. */
    public function fillUnpublishedLotteryNumber(PpbGame $game,string $number,string $version):void
    {
        DB::transaction(function()use($game,$number,$version){
            $this->scope((string)$game->month_key,(int)$game->game_type);
            $locked=PpbGame::whereKey($game->id)->lockForUpdate()->firstOrFail();
            $children=$locked->assignments()->orderBy('id')->lockForUpdate()->get();
            ScheduleVersion::assert($version, ScheduleVersion::number($locked));
            if($locked->status!=='scheduled'||!in_array(trim((string)$locked->lotteryNumber()),['','8888'],true)||$this->verifiedWp($locked)||$this->unresolvedWp($locked))
                $this->reject('賽事狀態或編號已變更，無法自動補號。');
            $notes=json_decode((string)$locked->notes,true);
            if(!is_array($notes))$notes=['notes'=>$locked->notes];
            $notes['lottery_no']=$number;
            $locked->update(['notes'=>json_encode($notes,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
            $this->event($locked->id,'game.updated',['number'=>$locked->display_code,'jbot_number_filled'=>true]);
        },3);
    }
    /** Published attribution stays intact. An empty, unarchived slot can still be filled. */
    private function fillPublishedSlots(PpbGame $game, $existing, array $slots): void
    {
        $archived = DB::table('ppb_schedule_events')->where('game_id', $game->id)
            ->where('event', 'legacy_archived_pick')->orderBy('id')->lockForUpdate()->pluck('detail_json');
        if ($archived->isNotEmpty() || $this->attachedHistory($game)) {
            // Submission and archive lineage may refer to slots no longer visible in V2.
            if (array_filter([...($slots['short'] ?? []), $slots['bonus'] ?? null, $slots['long'] ?? null])) {
                $this->reject('此賽事有稿件或歷史指派，請保留既有名額。');
            }
            return;
        }
        $candidates = [];
        foreach ($slots['short'] ?? [] as $slot => $analyst) $candidates[] = ['pick', $slot, $analyst];
        $candidates[] = ['bonus', 1, $slots['bonus'] ?? null];
        if ($game->has_long_article) $candidates[] = ['long', 1, $slots['long'] ?? null];
        foreach ($candidates as [$kind, $slot, $analyst]) {
            if (!$analyst || $existing->contains(fn ($row) => $row->kind === $kind && $row->slot_no === $slot)) continue;
            if ($existing->contains(fn ($row) => $row->kind === $kind
                && in_array($analyst, [(int) $row->original_analyst_id, (int) $row->current_analyst_id], true))) {
                $this->reject('同類型既有名額已指派此分析師。');
            }
            $existing->push(PpbAssignment::create([
                'game_id' => $game->id, 'kind' => $kind, 'slot_no' => $slot, 'status' => 'active',
                'original_analyst_id' => $analyst, 'current_analyst_id' => $analyst,
            ]));
        }
    }

    /** D19 / ADM:1366-1469: reassign in place; empty slots remove their manuscripts. */
    private function syncSlots(PpbGame $game,array $slots): void {
        $wanted=[];
        foreach (range(1,5) as $n) {
            if (!empty($slots['short'][$n])) $wanted['pick:'.$n]=['kind'=>'pick','slot_no'=>$n,'analyst'=>(int)$slots['short'][$n]];
        }
        if (!empty($slots['bonus'])) $wanted['bonus:1']=['kind'=>'bonus','slot_no'=>1,'analyst'=>(int)$slots['bonus']];
        if ($game->has_long_article && !empty($slots['long']) && empty($slots['_preserve_legacy_long'])) {
            $wanted['long:1']=['kind'=>'long','slot_no'=>1,'analyst'=>(int)$slots['long']];
        }
        $existing=PpbAssignment::where('game_id',$game->id)->whereIn('kind',['pick','bonus','long'])->lockForUpdate()->get();
        $this->assertDistinctShorts($slots['short'] ?? [], $existing);
        $keep=[];$reassign=[];$remove=[];
        foreach ($existing as $assignment) {
            $key=$assignment->kind.':'.$assignment->slot_no;
            $new=$wanted[$key] ?? null;
            // Owner §2-4: unchecked means hidden, never removal/reassignment of the retained long slot.
            if($assignment->kind==='long'&&!$game->has_long_article)continue;
            if ($new && (int)$assignment->current_analyst_id===$new['analyst'] && $assignment->status==='active') {
                $keep[$key]=true; continue;
            }
            // ADM:1365-1426: backend may reassign a normal/BONUS pick after publication.
            // D19 / ADM:1366-1469: keep the same manuscript on reassignment, with or without Expert.
            if($new && in_array($assignment->kind,['pick','bonus','long'],true)){
                $reassign[]=[$assignment,$new['analyst']];$keep[$key]=true;continue;
            }
            $remove[]=$assignment;
        }
        // ADM:1366-1396 rewrites each old slot in place, so moving or swapping analysts between
        // slots is legal there. Clear vacated slots first, then move reassigned rows through a
        // per-row temporary kind so ppb_assign_unique_origin never sees a transient duplicate.
        foreach ($remove as $assignment) $this->removeEditedSlot($assignment);
        $this->moveSeats($reassign, function () use ($wanted, $keep, $game) {
            foreach ($wanted as $key=>$row) {
                if (isset($keep[$key])) continue;
                PpbAssignment::create([
                    'game_id'=>$game->id, 'original_analyst_id'=>$row['analyst'],
                    'current_analyst_id'=>$row['analyst'],'kind'=>$row['kind'],
                    'slot_no'=>$row['slot_no'],'status'=>'active',
                ]);
            }
        });
    }

    /** Multiple takeovers can already share an author. Never add a new duplicate. */
    public static function newDuplicate(array $short, $existing): bool
    {
        $ids = array_filter(array_map('intval', $short));
        $counts = array_count_values($ids);
        if (count($counts) === count($ids)) return false;
        $before = collect($existing)->where('kind', 'pick')->where('status', 'active')
            ->pluck('current_analyst_id', 'slot_no');
        foreach ($ids as $slot => $author) {
            if ($counts[$author] > 1 && (int) $before->get($slot) !== $author) return true;
        }
        return false;
    }

    private function assertDistinctShorts(array $short, $existing): void
    {
        if (self::newDuplicate($short, $existing)) {
            $this->reject('短文五個名額不得重複指派同一位分析師。');
        }
    }

    private function moveSeats(array $reassign, callable $fill): void
    {
        try {
            app(\App\Services\Ppb\Line\AssignmentManuscripts::class)->bindImports(collect($reassign)->pluck(0));
            foreach ($reassign as [$assignment]) PpbAssignment::whereKey($assignment->id)->update(['kind'=>'~'.$assignment->id]);
            foreach ($reassign as [$assignment,$analyst]) {
                $this->preserveImportedAuthor($assignment);
                \App\Services\Ppb\Line\LineOperations::closeOffer($assignment->id);
                $identity=['current_analyst_id'=>$analyst];
                if((int)$assignment->original_analyst_id===(int)$assignment->current_analyst_id)$identity['original_analyst_id']=$analyst;
                $assignment->update($identity);
                DB::table('ppb_submissions')->where('assignment_id',$assignment->id)->update(['submitted_analyst_id'=>$analyst,'updated_at'=>now()]);
            }
            foreach ($reassign as [$assignment]) PpbAssignment::whereKey($assignment->id)->update(['kind'=>$assignment->kind]);
            $fill();
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            // A completed takeover keeps the absent analyst as original_analyst_id on that slot.
            $this->reject('這位分析師在本場已有同類型的班（含被代班的原班），不能再排一次。');
        }
    }
    /** @return list<object> Long post identifiers captured before removing the locked assignments. */
    public function delete(PpbGame $game,?string $expectedVersion=null): array {
        $expectedVersion ??= ScheduleVersion::game($game);
        return DB::transaction(function () use ($game,$expectedVersion) {
            $this->scope((string)$game->month_key,(int)$game->game_type);
            $locked=PpbGame::whereKey($game->id)->lockForUpdate()->firstOrFail();
            $children=$locked->assignments()->orderBy('id')->lockForUpdate()->get();
            ScheduleVersion::assertRoster($expectedVersion, $locked, $children);
            $states = $requests = collect();
            if (Schema::hasTable('ppb_line_manuscript_states')) {
                $manuscripts = DB::table('ppb_line_manuscript_states')->whereIn('assignment_id', $children->pluck('id'))
                    ->orderBy('assignment_id')->lockForUpdate()->get();
                $states = $manuscripts->pluck('wp_status');
                $requests = $manuscripts->pluck('wp_request_id')->filter()->unique();
            }
            if (Schema::hasTable('ppb_game_expert_publications')) {
                $states = $states->concat(DB::table('ppb_game_expert_publications')->where('game_id', $locked->id)
                    ->lockForUpdate()->pluck('status'));
            }
            if ($states->contains('processing')) $this->reject('目前有官網發布作業進行中，請稍後再試。');
            if ($states->contains('uncertain')) $this->reject('官網發布結果尚待核對，請先完成對帳再刪除賽事。');
            $this->assertGameRemoval($locked, $requests);
            if ($locked->status==='cancelled') $this->reject('已取消賽事保留歷史，不再刪除。');
            $longIds = $children->where('kind', 'long')->pluck('id');
            $posts = $longIds->isNotEmpty() && Schema::hasTable('ppb_line_manuscript_states')
                ? DB::table('ppb_line_manuscript_states')->whereIn('assignment_id', $longIds)
                    ->whereNotNull('wp_post_id')->lockForUpdate()->get(['wp_post_id', 'wp_site'])->all()
                : [];
            $num=$locked->active_number;
            $this->event($locked->id,'game.deleted',['original_number'=>$locked->display_code]);
            // D20 / ADM:1722-1792: local dependent rows first, never delete an Expert article.
            // Final D20 owner decision: remove V2 records only, in this same transaction.
            // Attendance must precede manuscripts because waivers can reference them.
            foreach(['ppb_game_expert_publications','ppb_evaluation_attendance','ppb_pick_results',
                'ppb_legacy_wp_articles','ppb_legacy_pick_contents'] as $table)
                if(Schema::hasTable($table))DB::table($table)->where('game_id',$locked->id)->delete();
            if (Schema::hasTable('ppb_manuscript_versions')) {
                DB::table('ppb_manuscript_versions')->where('subject_type', 'assignment')
                    ->whereIn('subject_id', $children->pluck('id'))->delete();
            }
            $this->removeAssignments($children->pluck('id')->all());
            DB::table('ppb_submissions')->where('game_id',$locked->id)->delete();
            DB::table('ppb_publications')->where('game_id',$locked->id)->delete();
            if (!$locked->delete()) $this->reject('賽事刪除失敗，請重新整理後再試。');
            if ($num) $this->compactAfter($locked->month_key,(int)$locked->game_type,(int)$num);
            return $posts;
        },3);
    }
    /** D19/D20: referenced submissions are owner-review blockers, not data to cascade away. */
    public function assertAssignmentsRemovable(array $ids):void
    {
        $subIds=DB::table('ppb_submissions')->whereIn('assignment_id',$ids)->pluck('id')->all();
        $this->assertSubmissionRefs($subIds);
    }
    private function assertSubmissionRefs(array $subIds, ?int $deletingGameId = null): void
    {
        $blocks = $this->referenceBlocks(array_fill_keys($subIds, $deletingGameId));
        if ($blocks) $this->reject(reset($blocks));
    }

    /** @return list<array{string,string}> Only schema is memoized, never the rows blocking deletion. */
    private function submissionReferences(): array
    {
        return RequestMemo::remember('schedule.submissionReferences', static function () {
            $refs = [];
            if (RequestMemo::hasTable('ppb_attendance_waivers')) {
                $refs[] = ['ppb_attendance_waivers', 'submission_id'];
            }
            if (RequestMemo::hasTable('ppb_evaluation_attendance')) {
                $refs[] = ['ppb_evaluation_attendance', 'waived_submission_id'];
            }
            foreach (Schema::getTables() as $table) {
                $name = $table['name'];
                if (!str_starts_with($name, 'ppb_')) continue;
                foreach (Schema::getForeignKeys($name) as $fk) {
                    if ($fk['foreign_table'] === 'ppb_submissions' && $fk['foreign_columns'] === ['id']
                        && count($fk['columns']) === 1 && !in_array([$name, $fk['columns'][0]], $refs, true)) {
                        $refs[] = [$name, $fk['columns'][0]];
                    }
                }
            }
            return $refs;
        });
    }

    /** @param array<int, int|null> $owners Submission to game being deleted, or null for slot removal. */
    private function referenceBlocks(array $owners): array
    {
        if (!$owners) return [];
        $blocks = [];
        foreach ($this->submissionReferences() as [$table, $column]) {
            $attendance = $table === 'ppb_evaluation_attendance';
            $rows = DB::table($table)->whereIn($column, array_keys($owners))
                ->get($attendance ? [$column, 'game_id'] : [$column]);
            foreach ($rows as $row) {
                $owner = $owners[$row->$column];
                // Only whole-game removal also removes that same game's attendance.
                if ($attendance && $owner !== null && (int) $row->game_id === (int) $owner) continue;
                $blocks[$owner ?? 0] ??= $attendance || $table === 'ppb_attendance_waivers'
                    ? '稿件有評鑑豁免參照，刪除規則未確認，請先核對。'
                    : '稿件有評鑑或評分 FK 參照，刪除規則未確認，請先核對。';
            }
        }
        return $blocks;
    }

    // Both edit paths hold the game and assignment locks and have verified the revision.
    private function removeEditedSlot(PpbAssignment $assignment): void
    {
        $ids = [$assignment->id];
        $posts = [];
        if ($assignment->kind === 'long' && Schema::hasTable('ppb_line_manuscript_states')) {
            DB::table('ppb_submissions')->whereIn('assignment_id', $ids)->lockForUpdate()->get(['id']);
            $posts = DB::table('ppb_line_manuscript_states')->whereIn('assignment_id', $ids)
                ->whereNotNull('wp_post_id')->lockForUpdate()->get(['wp_site', 'wp_post_id'])->all();
        }
        $this->removeAssignments($ids);
        if ($posts) {
            $gameId = $assignment->game_id;
            DB::afterCommit(fn () => app(\App\Services\Ppb\Line\LongPostDeletion::class)->attemptPosts($gameId, $posts));
        }
    }

    private function removeAssignments(array $ids):void
    {
        $this->assertAssignmentsRemovable($ids);
        // D19 / ADM:1391-1395,1422-1425: retain immutable V2 source copies, but mark deleted picks
        // in the same transaction so read-time monthly reports cannot resurrect those copies.
        $sources=DB::table('ppb_submissions')->whereIn('assignment_id',$ids)->whereNotNull('legacy_source_pick_id')->pluck('legacy_source_pick_id');
        if(Schema::hasTable('ppb_line_manuscript_states'))$sources=$sources->concat(DB::table('ppb_line_manuscript_states')->whereIn('assignment_id',$ids)->whereNotNull('legacy_source_pick_id')->pluck('legacy_source_pick_id'));
        if($sources->isNotEmpty()){
            $game=DB::table('ppb_assignments')->whereIn('id',$ids)->value('game_id');
            $this->event((int)$game,'manuscript.legacy_removed',['source_pick_ids'=>$sources->map(fn($id)=>(int)$id)->unique()->values()->all()]);
        }
        foreach(['ppb_manuscript_drafts','ppb_line_manuscript_states','ppb_substitutions','ppb_expert_publications'] as $table)
            if(Schema::hasTable($table))DB::table($table)->whereIn('assignment_id',$ids)->delete();
        // ADM:1391-1395, 1422-1425 (shiftEdit) and 1761 (shiftDelete) drop the analyst_pick row with its is_win.
        if(Schema::hasTable('ppb_pick_results'))DB::table('ppb_pick_results')->where('source_type','assignment')->whereIn('source_id',$ids)->delete();
        DB::table('ppb_submissions')->whereIn('assignment_id',$ids)->delete();
        DB::table('ppb_assignments')->whereIn('id',$ids)->delete();
    }
    private function preserveImportedAuthor(PpbAssignment $a):void
    {
        $s=DB::table('ppb_submissions')->where('assignment_id',$a->id)->where('status','legacy_imported')->whereNotNull('legacy_source_pick_id')->lockForUpdate()->first();
        if(!$s||!Schema::hasTable('ppb_line_manuscript_states'))return;
        $old=DB::table('ppb_line_manuscript_states')->where('assignment_id',$a->id)->lockForUpdate()->first();
        if($old&&$old->legacy_source_pick_id)return;
        $proof=['legacy_source_pick_id'=>$s->legacy_source_pick_id,'source_analyst_id'=>$s->submitted_analyst_id,'updated_at'=>now()];
        if($old)DB::table('ppb_line_manuscript_states')->where('assignment_id',$a->id)->update($proof);
        else DB::table('ppb_line_manuscript_states')->insert($proof+['assignment_id'=>$a->id,'created_at'=>now()]);
    }
    private function assertGameRemoval(PpbGame $game, iterable $requests): void
    {
        $message = '官網發布結果尚待核對，請先完成對帳再刪除賽事。';
        if ($this->unresolvedWp($game)) $this->reject($message);
        // A verified publication retires its line-UUID placeholder as failed.
        // A missing placeholder is not evidence that the request was resolved.
        foreach ($requests as $request) {
            if (!$game->publications()->where('wp_post_id', 'line-'.$request)
                ->where('status', 'failed')->lockForUpdate()->first(['id'])) {
                $this->reject($message);
            }
        }

        // Final D20 decision: this game's attendance/Expert rows are removed atomically.
        // Other games' waiver references and scoring references remain protected.
        $this->assertSubmissionRefs(DB::table('ppb_submissions')->where('game_id',$game->id)->pluck('id')->all(),(int)$game->id);
    }
    /** Read-only UI projection of D20 / ADM:1722-1792; delete() remains authoritative under lock. */
    public function deletionBlockReasons(iterable $games): array
    {
        $blocks = $owners = [];
        foreach ($games as $game) {
            if ($game->status === 'cancelled') {
                $blocks[$game->id] = '已取消賽事保留歷史，不再刪除。';
                continue;
            }
            foreach ($game->submissions as $submission) $owners[$submission->id] = $game->id;
        }
        return $blocks + $this->referenceBlocks($owners);
    }
}
