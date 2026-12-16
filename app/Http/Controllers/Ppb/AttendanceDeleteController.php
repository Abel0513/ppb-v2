<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ppb;

use App\Http\Controllers\Controller;
use App\Services\Ppb\Evaluation\AttendanceDeletions;
use App\Services\Ppb\Evaluation\EvaluationInputs;
use App\Services\Ppb\Evaluation\EvaluationWriteLock;
use App\Services\Ppb\Evaluation\LegacyAttendanceSource;
use App\Services\Ppb\Evaluation\LocalEvaluationData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class AttendanceDeleteController extends Controller
{
    private const NATIVE_RECEIPT = 'attendance_deleted';

    public function __invoke(Request $request, LegacyAttendanceSource $source, LocalEvaluationData $data, EvaluationInputs $inputs): JsonResponse
    {
        $base = $request->validate(['source' => 'required|string|in:legacy,v2', 'request_id' => 'required|string|uuid']);
        $legacy = $base['source'] === 'legacy';
        $positiveId = ['required', 'integer', 'min:1', static function ($attribute, $value, $fail): void {
            if (!is_int($value) && !is_string($value)) {
                $fail('The :attribute field must be an integer.');
            }
        }];
        $target = $request->validate($legacy ? [
            'legacy_record_id' => $positiveId,
            'subject_type' => 'missing', 'subject_id' => 'missing', 'game_id' => 'missing',
        ] : [
            'subject_type' => 'required|string|in:legacy,v2',
            'subject_id' => $positiveId, 'game_id' => $positiveId,
            'legacy_record_id' => 'missing',
        ]);
        // D2: live legacy rows cannot be deleted before cutover; absolutely no receipt/tombstone writes.
        if($legacy)return response()->json(['status'=>0,'msg'=>'舊資料轉入後才能刪除']);
        $requestId = strtolower($base['request_id']);
        $actor = (int) $request->user('ppb')->getAuthIdentifier();

        $delete = function (callable $assertHeld) use ($request, $legacy, $target, $requestId, $actor, $source, $data, $inputs): array {
            $assertHeld();
            // The evaluation lock serializes receipt creation. Read the JSON
            // lookup without locking unrelated schedule event rows or gaps.
            $nativeReceipt = DB::table('ppb_schedule_events')->where('event', self::NATIVE_RECEIPT)
                ->where('detail_json->request_id', $requestId)->first();

            return DB::transaction(function () use ($assertHeld, $request, $legacy, $target, $requestId, $actor, $source, $data, $inputs, $nativeReceipt): array {
                $assertHeld();
                $tableReady = Schema::hasTable(AttendanceDeletions::TABLE);
                abort_if($legacy && !$tableReady, 503, '出缺勤刪除功能尚未就緒。');

                $legacyReceipt = $tableReady ? DB::table(AttendanceDeletions::TABLE)
                    ->where('request_id', $requestId)->lockForUpdate()->first() : null;
                if ($legacyReceipt) {
                    abort_unless($legacy && (int) $legacyReceipt->legacy_record_id === (int) $target['legacy_record_id']
                        && (int) $legacyReceipt->actor_id === $actor, 409, '此請求編號已使用。');

                    return ['request_id' => $requestId];
                }

                if ($nativeReceipt) {
                    $receipt = json_decode($nativeReceipt->detail_json, true, flags: JSON_THROW_ON_ERROR);
                    abort_unless(!$legacy && (int) $nativeReceipt->game_id === (int) $target['game_id']
                        && (int) $nativeReceipt->actor_id === $actor && $receipt['subject_type'] === $target['subject_type']
                        && $receipt['subject_id'] === (int) $target['subject_id'], 409, '此請求編號已使用。');

                    return ['request_id' => $requestId];
                }

                $event = $legacy
                    ? throw new \LogicException('LEGACY_DELETE_FORBIDDEN')
                    : $this->deleteNative($target, $requestId, $actor, $data, $inputs);

                DB::table('ppb_auth_audits')->insert([
                    'account_id' => $actor, 'event' => $event,
                    'ip' => substr((string) $request->ip(), 0, 45),
                    'user_agent' => substr((string) $request->userAgent(), 0, 255),
                    'created_at' => now(),
                ]);

                return ['request_id' => $requestId];
            });
        };

        // Share production exclusion with evaluation saves, including their
        // source-hash check. SQLite serializes writes for the isolated tests.
        $result = DB::connection()->getDriverName() === 'sqlite'
            ? $delete(static function (): void {})
            : (new EvaluationWriteLock)->run($delete);

        return response()->json(['status'=>1,'msg'=>'刪除成功']+$result);
    }

    private function deleteNative(array $target, string $requestId, int $actor, LocalEvaluationData $data, EvaluationInputs $inputs): string
    {
        $gameId = (int) $target['game_id'];
        $type = $target['subject_type'];
        $id = (int) $target['subject_id'];
        $game = DB::table('ppb_games')->where('id', $gameId)->lockForUpdate()->first(['id']);
        abort_unless($game && Schema::hasTable('ppb_evaluation_attendance'), 404, '找不到出缺勤紀錄。');

        $subject = $data->roster()[$type.':'.$id] ?? ['type'=>$type,'id'=>$id,'native_id'=>null];
        // ADM:565 / 614: an unknown analyst still has a real attendance row; find-pick may return nothing.
        $corrections = $data->corrections(gameId: $gameId);
        $rows = $inputs->attendanceRows($data->records(attendanceOnly: true, gameId: $gameId), $corrections);
        abort_unless(collect($rows)->contains(fn ($row) => $row['subject_type'] === $type && $row['subject_id'] === $id),
            404, '找不到出缺勤紀錄。');

        $selected=collect($rows)->first(fn($row)=>$row['subject_type']===$type&&(int)$row['subject_id']===$id);
        // D2 / ADM:621-636: physical removal; late never cancels a derived absence.
        if((int)$selected['attendance_status']===2){
            abort_unless(Schema::hasTable('ppb_attendance_waivers'),503,'出缺勤刪除功能尚未就緒。');
            $submission=DB::table('ppb_submissions as p')->join('ppb_assignments as a','a.id','=','p.assignment_id')
                ->where('p.game_id',$gameId)->whereColumn('p.game_id','a.game_id')
                ->where('a.original_analyst_id',(int)$subject['native_id'])->whereColumn('p.submitted_analyst_id','!=','a.original_analyst_id')
                ->whereIn('p.status',['submitted','approved','changes_requested','legacy_imported'])
                ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('ppb_attendance_waivers as w')->whereColumn('w.submission_id','p.id'))
                ->orderBy('p.id')->lockForUpdate()->value('p.id');
            if($submission)DB::table('ppb_attendance_waivers')->insert(['submission_id'=>$submission,'subject_type'=>$type,'subject_id'=>$id,'game_id'=>$gameId,'source_status'=>2,'actor_id'=>$actor,'request_id'=>$requestId,'created_at'=>now()]);
            // C2 gap / ADM:626-633: the old delete clears is_substitute on the pick even when the substitute has no content.
            // Without a submission row there is nothing to waive, so record the cleared assignment itself.
            if(!$submission && (int)($subject['native_id']??0)>0 && Schema::hasTable('ppb_schedule_events')){
                $waivers=\App\Services\Ppb\Evaluation\AttendanceWaivers::class;
                $cleared=$waivers::clearedAssignments([$gameId]);
                $waivedSubmissions=$waivers::clearedSubmissions([$gameId]);
                $candidates=DB::table('ppb_assignments')->where('game_id',$gameId)->where('status','active')->whereIn('kind',['pick','bonus','long'])
                    ->where('original_analyst_id',(int)$subject['native_id'])->whereColumn('current_analyst_id','!=','original_analyst_id')->orderBy('id')->lockForUpdate()->pluck('id');
                foreach($candidates as $assignmentId){
                    $assignmentId=(int)$assignmentId;
                    if(isset($cleared[$assignmentId]))continue;
                    $rows=DB::table('ppb_submissions')->where('assignment_id',$assignmentId)->pluck('id');
                    if($rows->contains(fn($sid)=>!isset($waivedSubmissions[(int)$sid])))continue; // a manuscript row exists: the waiver path above owns it
                    DB::table('ppb_schedule_events')->insert(['game_id'=>$gameId,'actor_id'=>$actor,'event'=>$waivers::CLEARED_EVENT,
                        'detail_json'=>json_encode(['assignment_id'=>$assignmentId,'substitution_id'=>$waivers::substitutionMark($assignmentId),'subject_type'=>$type,'subject_id'=>$id,'request_id'=>$requestId],JSON_THROW_ON_ERROR),
                        'created_at'=>now()]);
                    break; // old find() clears one pick
                }
            }
        }
        DB::table('ppb_evaluation_attendance')->where('subject_type',$type)->where('subject_id',$id)->where('game_id',$gameId)->delete();
        DB::table('ppb_schedule_events')->insert([
            'game_id' => $gameId, 'actor_id' => $actor, 'event' => self::NATIVE_RECEIPT,
            'detail_json' => json_encode([
                'request_id' => $requestId, 'subject_type' => $type, 'subject_id' => $id,
            ], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);

        $event = 'attendance.deleted#v2:'.$type.':'.$id.':'.$gameId;

        // The audit column is 48 characters. The receipt retains full IDs.
        return strlen($event) <= 48 ? $event : 'attendance.deleted#v2';
    }
}
