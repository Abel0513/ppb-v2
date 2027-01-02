<?php

namespace App\Console\Commands;

use App\Models\PpbGame;
use App\Services\Ppb\Evaluation\EvaluationSubjects;
use App\Services\Ppb\Line\AnalystPortal;
use App\Services\Ppb\Line\AssignmentManuscripts;
use App\Services\Ppb\Line\ExpertPublisher;
use App\Services\Ppb\Line\LineAudit;
use App\Services\Ppb\Line\ManuscriptArchive;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Console\Output\OutputInterface;

final class RestoreG3Pick extends Command
{
    protected $signature = 'ppb:restore-g3-pick {--dry-run} {--apply}';

    protected $description = '僅還原 2027-01 G3 小洋短文 8252，預設唯讀預覽';

    private const PICK = '休士頓火箭-15.5';

    private const BODY = '西區第3火箭22勝11敗對第4獨行俠20勝11敗，勝差僅1場，盤口卻開火箭讓15.5分，關鍵在傷兵與動機。火箭三連敗急需止血，主場14勝3敗且陣容完整；獨行俠五連勝，但Flagg右臂挫傷預計缺席，明天還要背靠背，恐怕為了延續賽季續航力不會上場太久';

    private const LOCAL = 'g3.pick_restored';

    private const DONE = 'g3.expert_synced';

    public function handle(ExpertPublisher $publisher): int
    {
        if ($this->option('apply') && $this->option('dry-run')) {
            $this->error('--apply 與 --dry-run 不可同時使用。');

            return self::INVALID;
        }
        try {
            $events = DB::table('ppb_schedule_events')->where('game_id', 816);
            if ((clone $events)->where('event', self::DONE)->exists()) {
                $this->info('已完成，不再寫入或同步。');

                return self::SUCCESS;
            }
            $snapshot = DB::transaction(fn () => $this->inspect($publisher));
            ['game' => $game, 'pub' => $pub, 'row' => $row, 'rows' => $rows, 'retry' => $retry] = $snapshot;
            // A crash after WordPress success but before DONE must not send the same payload again.
            if ($retry && $pub->status === 'published' && $pub->payload_sha256
                && (clone $events)->where('event', self::LOCAL)->pluck('detail_json')->contains(
                    fn ($json) => (json_decode($json, true)['expert_hash'] ?? null) === $pub->payload_sha256)) {
                $this->info('Expert 已同步，不再寫入。');

                return self::SUCCESS;
            }
            $this->line('G3 game=816 assignment=8332 submission=8252 Expert=31143');
            $this->line("目前負責人及作者 #{$row->submitted_analyst_id}，推薦 {$row->recommend_pick}，分析 {$row->analysis_text}");
            $this->line('目標負責人及作者 小洋 #12，推薦 '.self::PICK.'，分析 '.self::BODY);
            $this->change('代班 #58', $snapshot['move'], null);
            $this->change('免除紀錄', $snapshot['waiver'], null);
            $this->change('考勤（小洋）', $snapshot['attendance'], null);
            if ($retry) {
                $this->line('本機已還原，只重試官網。');
            }
            $this->check($publisher->enabled(), 'Expert 發布未啟用');

            // Freeze classification outside the transaction. A failed classification must not replace other cards.
            $proposed = array_map(fn ($p) => clone $p, $rows);
            $pick = collect($proposed)->firstWhere('id', 8332);
            $pick->current_analyst_id = 12;
            $pick->recommend_pick = self::PICK;
            $pick->analysis_text = self::BODY;
            unset($pick->generatedLabel);
            $plan = $publisher->recoveryPlan($game, $proposed, 8332, null);
            $position = $plan['positions'][8332] ?? null;
            $this->check($position !== null, '合盤找不到指派 8332');
            $card = '分析師'.$position;
            $this->line("指派 8332（第 2 順位）排序後對應官網 {$card}");
            $this->showExpertChanges($plan['payload']);
            $fields = $plan['payload']['fields'];
            $this->check(empty($plan['classification']['_failed']), 'GPT 分類失敗，停止更新');
            $this->check($fields[$card] === '小洋' && $fields[$card.'推薦短文'] === self::BODY
                && str_contains($fields[$card.'推薦投注'], self::PICK), '官網合盤分類或署名不符，停止更新');
            if (! $this->option('apply')) {
                return self::SUCCESS;
            }

            DB::transaction(function () use ($snapshot, $publisher, $plan, $retry) {
                $current = $this->inspect($publisher);
                foreach (['pub', 'row', 'rows', 'retry', 'move', 'waiver', 'state'] as $key) {
                    $this->check($current[$key] == $snapshot[$key], '預覽後資料有變動');
                }
                if (! $retry) {
                    $this->restore($current, $plan);
                }
                $game = $current['game'];
                $this->check($publisher->matchesPlan($game, $publisher->picks($game), $plan), '合盤內容已變動');
            });

            $result = $publisher->updateExistingPlan($game, $pub, $plan);
            $this->check($result === 'updated', "本機已還原，Expert 同步未完成 ($result)，請核對後重跑");
            LineAudit::event(816, self::DONE, ['expert_id' => 31143, 'assignment_id' => 8332]);
            $this->info('已還原小洋並更新 Expert 31143。');

            return self::SUCCESS;
        } catch (\DomainException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function change(string $field, mixed $before, mixed $after): void
    {
        $json = fn ($value) => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $this->output->writeln($field.'  '.$json($before).' → '.$json($after), OutputInterface::OUTPUT_RAW);
    }

    private function showExpertChanges(array $payload): void
    {
        $client = Http::withBasicAuth(config('ppb_line.wp_user'), config('ppb_line.wp_app_password'))
            ->withoutRedirecting()->timeout(30);
        try {
            $post = $client->get('https://csdatw.com/wp-json/wp/v2/expert/31143', ['context' => 'edit']);
            $acf = $client->get('https://csdatw.com/wp-json/acf/v3/expert/31143');
        } catch (ConnectionException) {
            throw new \DomainException('無法連線讀取 Expert 31143，停止更新');
        }
        $this->check($post->successful() && $post->json('id') === 31143 && $post->json('type') === 'expert'
            && $post->json('status') === 'publish' && is_string($post->json('content.raw')), '無法核對已發布的 Expert 31143');
        $fields = $acf->json('acf') ?? $acf->json('fields');
        $this->check($acf->successful() && is_array($fields) && $fields !== [], '無法讀取 Expert 31143 的 ACF 欄位');
        foreach ($payload['post'] as $key => $value) {
            $this->change('WP '.$key, $post->json($key === 'content' ? 'content.raw' : $key), $value);
        }
        foreach ($payload['fields'] as $key => $value) {
            $this->change('ACF '.$key, array_key_exists($key, $fields) ? $fields[$key] : '（未回傳）', $value);
        }
    }

    private function inspect(ExpertPublisher $publisher): array
    {
        $game = PpbGame::whereKey(816)->lockForUpdate()->first();
        $this->check($game?->status === 'scheduled' && $game->game_type === 1 && $game->game_number === 3
            && $game->recommended_at?->tz('Asia/Taipei')->format('Y-m-d') === '2027-01-01', '賽事不符');
        $pub = DB::table('ppb_game_expert_publications')->where('game_id', 816)->lockForUpdate()->first();
        $retry = DB::table('ppb_schedule_events')->where('game_id', 816)->where('event', self::LOCAL)->exists();
        $this->check((int) $pub?->wp_expert_id === 31143 && $pub->wp_site === 'https://csdatw.com'
            && ($pub->status === 'published' || ($retry && $pub->status === 'pending')), 'Expert 身分或狀態不符');
        $a = $game->assignments()->whereKey(8332)->lockForUpdate()->first();
        $owner = $retry ? 12 : 18;
        $this->check($a?->kind === 'pick' && $a->status === 'active' && $a->slot_no === 2
            && (int) $a->original_analyst_id === 12 && (int) $a->current_analyst_id === $owner
            && DB::table('ppb_analysts')->where('id', 12)->lockForUpdate()->value('name') === '小洋', '短文指派不符');
        $row = app(AssignmentManuscripts::class)->row($a, true);
        $this->check((int) $row?->id === 8252 && (int) $row->submitted_analyst_id === $owner
            && $row->status === 'submitted' && ! $row->legacy_source_pick_id && $row->submitted_at
            && ! $row->last_edited_by_account_id && ! $row->reviewed_at, '投稿身分或狀態不符');
        $this->check(! DB::table('ppb_pick_results')->where('game_id', 816)->lockForUpdate()->first()
            && ! DB::table('ppb_evaluation_ratings')->where(['source_type' => 'v2', 'source_id' => 8252])->lockForUpdate()->first(),
            '已有判定、重設或人工評鑑');
        $state = app(AnalystPortal::class)->lockManuscriptState($a);
        $this->check($state?->content_sha256 === hash('sha256', $row->analysis_text) && ! $state->open_substitute, '稿件狀態已變動');
        $subject = app(EvaluationSubjects::class)->forNative(12);
        $key = ['game_id' => 816, 'subject_type' => $subject['type'], 'subject_id' => $subject['id']];
        $attendance = DB::table('ppb_evaluation_attendance')->where('game_id', 816)
            ->where(fn ($q) => $q->where($key)->orWhere(['subject_type' => 'v2', 'subject_id' => 12])->orWhere('waived_submission_id', 8252))
            ->lockForUpdate()->first();
        if ($attendance) {
            $this->change('考勤（小洋）', $attendance, $attendance);
            throw new \DomainException('小洋仍有考勤紀錄，請先核對');
        }
        $waiver = DB::table('ppb_attendance_waivers')->where('submission_id', 8252)->lockForUpdate()->first();
        $moves = DB::table('ppb_substitutions')->where('assignment_id', 8332)->lockForUpdate()->get();
        $move = $moves->first();
        $rows = $publisher->picks($game);
        if ($retry) {
            $this->check(! $move && ! $waiver && $row->recommend_pick === self::PICK && $row->analysis_text === self::BODY,
                '還原後資料已變動');
        } else {
            $this->check($moves->count() === 1 && (int) $move->id === 58 && (int) $move->from_analyst_id === 12
                && (int) $move->to_analyst_id === 18 && $move->reason === AnalystPortal::AUTO_REASON
                && ! $move->performed_by_account_id, '代班紀錄不符');
            $this->check($waiver && ! array_diff_assoc($key, (array) $waiver), '考勤免除紀錄不符');
            $this->check(isset(collect($rows)->firstWhere('id', 8332)->generatedLabel)
                && preg_match('/^(?:推\s*(?:全場)?讓分\s*)?達拉斯獨行俠\+15\.5$/uD', trim($row->recommend_pick)), '自動代稿內容已變動');
        }

        return compact('game', 'pub', 'a', 'row', 'rows', 'move', 'state', 'waiver', 'attendance', 'retry');
    }

    private function restore(array $current, array $plan): void
    {
        ['a' => $a,'row' => $row,'state' => $state,'move' => $move,'waiver' => $waiver] = $current;
        LineAudit::event(816, self::LOCAL, [
            'assignment_id' => 8332, 'submission_id' => 8252, 'substitution' => (array) $move,
            'expert_hash' => hash('sha256', json_encode($plan['payload'], JSON_THROW_ON_ERROR)),
            'waiver_id' => $waiver->id, 'before' => AnalystPortal::draftHash($row->recommend_pick, $row->analysis_text),
            'after' => AnalystPortal::draftHash(self::PICK, self::BODY),
        ]);
        DB::table('ppb_substitutions')->where('id', 58)->delete();
        DB::table('ppb_attendance_waivers')->where('id', $waiver->id)->delete();
        $a->update(['current_analyst_id' => 12]);
        // Preserve the real timestamps. Attendance is recorded separately, not inferred from submitted_at.
        DB::table('ppb_submissions')->where('id', 8252)->update([
            'submitted_analyst_id' => 12, 'recommend_pick' => self::PICK, 'analysis_text' => self::BODY,
            'content_body' => null, 'reviewed_at' => null, 'reviewed_by_account_id' => null, 'review_note' => null, 'updated_at' => now(),
        ]);
        app(AnalystPortal::class)->syncState($a, $row, $state, self::BODY);
        app(ManuscriptArchive::class)->record('assignment', 8332, 12, 'pick', 'admin', self::BODY);
    }

    private function check(bool $ok, string $message): void
    {
        if (! $ok) {
            throw new \DomainException($message);
        }
    }
}
