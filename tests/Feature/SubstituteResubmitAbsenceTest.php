<?php
namespace Tests\Feature;

use App\Services\Ppb\Evaluation\EvaluationService;
use App\Services\Ppb\Line\{LineMessaging, AnalystPortal};
use Illuminate\Support\Facades\{DB, Http, Cache, Schema};
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

/** Owner decision 2026-12-16: after B takes over A's open 代班, A resubmitting (DM or LIFF) is blocked,
 * B is never marked absent, and A keeps the 曠職 record and monthly evaluation absence count. */
class SubstituteResubmitAbsenceTest extends TestCase
{
    use LineBusinessFixture;

    private $messaging; private int $sequence = 0;

    private function prepare(): void
    {
        $this->businessDatabase(); Cache::flush();
        $reader = \Mockery::mock(\App\Services\Ppb\Evaluation\LegacyReader::class); $reader->shouldReceive('ratingHistory')->andReturn([]);
        $this->app->instance(\App\Services\Ppb\Evaluation\LegacyReader::class, $reader);
        Schema::create('ppb_evaluations', function ($t) { $t->id(); $t->string('subject_type'); $t->integer('subject_id'); $t->string('month'); $t->integer('next_rating_level')->nullable(); $t->integer('revision')->default(1); });
        Schema::create('ppb_evaluation_ratings', function ($t) { $t->id(); $t->string('source_type'); $t->integer('source_id'); $t->string('subject_type'); $t->integer('subject_id'); $t->string('month'); $t->integer('result_state')->nullable(); foreach (\App\Services\Ppb\Evaluation\LegacyScheduleCalculator::RATING_FIELDS as $f) $t->integer($f)->default(0); });
        Schema::create('ppb_evaluation_videos', function ($t) { $t->id(); $t->dateTime('scheduled_at'); foreach ([1, 2, 3] as $i) $t->string('guest_'.$i)->nullable(); $t->boolean('cancelled')->default(false); });
        config(['ppb_line.webhook_enabled' => true, 'ppb_line.messaging_channel_id' => '102', 'ppb_line.production_messaging_channel_id' => '202',
            'ppb_line.messaging_channel_secret' => 'synthetic-message-secret', 'ppb_line.webhook_destination' => 'U'.str_repeat('c', 32),
            'ppb_line.messaging_api_token' => 'synthetic-token', 'ppb_line.temporary_names' => []]);
        DB::statement('CREATE TABLE ppb_line_pending_contacts (id INTEGER PRIMARY KEY,realm_hash TEXT,user_hash TEXT,line_user_id_encrypted TEXT NOT NULL,line_display_name_encrypted TEXT,status TEXT,created_at DATETIME,updated_at DATETIME,UNIQUE(realm_hash,user_hash))');
        DB::statement('CREATE TABLE ppb_line_webhook_receipts (id INTEGER PRIMARY KEY,realm_hash TEXT,event_hash TEXT,status TEXT,result_code TEXT,created_at DATETIME,updated_at DATETIME,UNIQUE(realm_hash,event_hash))');
        $this->messaging = new class extends LineMessaging {
            public array $replies = [], $pushes = [];
            public function profile(string $user): ?string { return 'Synthetic LINE contact'; }
            public function reply(string $token, array $message): bool { $this->replies[] = $message; return true;}
            public function push(string $user, string $text): bool { $this->pushes[] = $text; return true;}
        };
        $this->app->instance(LineMessaging::class, $this->messaging);
        // A = analyst 8 owns assignment 3 and admin opened it for 代班; B = analyst 7.
        DB::table('ppb_assignments')->where('id', 3)->update(['current_analyst_id' => 8, 'original_analyst_id' => 8]);
        DB::table('ppb_submissions')->where('id', 3)->update(['submitted_analyst_id' => 8]);
        DB::table('ppb_line_manuscript_states')->insert(['assignment_id' => 3, 'open_substitute' => 1]);
        DB::table('ppb_games')->where('id', 1)->update(['recommended_at' => now('UTC')->addMinutes(30)]); // 2026-12-31 Taipei, inside the December evaluation month
    }

    private function event(array $fields = [], string $user = 'a'): array
    {
        return array_replace_recursive(['type' => 'message', 'webhookEventId' => 'synthetic-'.++$this->sequence, 'replyToken' => 'synthetic-reply',
            'source' => ['type' => 'user', 'userId' => 'U'.str_repeat($user, 32)], 'message' => ['type' => 'text', 'text' => "推薦大分\n".str_repeat('文', 30)]], $fields);
    }
    private function send(array $events)
    {
        $body = json_encode(['destination' => config('ppb_line.webhook_destination'), 'events' => $events], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $signature = base64_encode(hash_hmac('sha256', $body, config('ppb_line.messaging_channel_secret'), true));
        return $this->call('POST', 'https://v2.csdatw.xyz/api/line/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_LINE_SIGNATURE' => $signature], $body);
    }
    private function code(): string { return DB::table('ppb_line_webhook_receipts')->orderByDesc('id')->value('result_code'); }
    private function choices(): array
    {
        $reply = end($this->messaging->replies);
        return array_values(array_filter($reply['quickReply']['items'] ?? [], fn ($i) => str_contains($i['action']['data'] ?? '', ':s:')));
    }
    /** Returns [result_code, reply text] after the sender picks assignment 3 (or the first choice when 3 is absent). */
    private function dmUpload(string $user): array
    {
        $this->send([$this->event([], $user)])->assertOk();
        $menu = $this->code();
        $choices = $this->choices();
        if (!$choices) return [$menu, end($this->messaging->replies)['text'] ?? null, []];
        $pick = collect($choices)->first(fn ($c) => str_contains($c['action']['label'], '代')) ?? $choices[0];
        $labels = array_map(fn ($c) => $c['action']['label'], $choices);
        $this->send([$this->event(['type' => 'postback', 'postback' => ['data' => $pick['action']['data']]], $user)])->assertOk();
        return [$this->code(), end($this->messaging->replies)['text'] ?? null, $labels];
    }

    private function attendance(): array
    {
        return DB::table('ppb_evaluation_attendance')->orderBy('id')->get()->map(fn ($r) => [$r->subject_type, (int) $r->subject_id, (int) $r->game_id, $r->attendance_status === null ? null : (int) $r->attendance_status])->all();
    }
    private function evaluation(int $id): array
    {
        $r = app(EvaluationService::class)->loadLocal(['type' => 'v2', 'id' => $id, 'native_id' => $id], '2026-12');
        return ['attendance' => $r['inputs']['attendance'], 'absences' => count($r['current']['selected']['absences']), 'deductions' => $r['current']['deductions'], 'absent_salary' => $r['current']['salary']['absent'], 'counts' => $r['current']['counts']];
    }
    private function state(): string
    {
        return json_encode([DB::table('ppb_assignments')->orderBy('id')->get(), DB::table('ppb_submissions')->orderBy('id')->get(),
            DB::table('ppb_substitutions')->orderBy('id')->get(), DB::table('ppb_evaluation_attendance')->orderBy('id')->get(),
            DB::table('ppb_line_manuscript_states')->orderBy('assignment_id')->get()], JSON_UNESCAPED_UNICODE);
    }

    private function takeoverByB(): array
    {
        [$code, $reply, $labels] = $this->dmUpload('a');
        self::assertSame('SAVED', $code, 'B DM takeover reply: '.json_encode($reply, JSON_UNESCAPED_UNICODE).' labels '.json_encode($labels, JSON_UNESCAPED_UNICODE));
        self::assertSame(7, (int) DB::table('ppb_assignments')->where('id', 3)->value('current_analyst_id'));
        self::assertSame(8, (int) DB::table('ppb_assignments')->where('id', 3)->value('original_analyst_id'));
        self::assertSame(7, (int) DB::table('ppb_submissions')->where('id', 3)->value('submitted_analyst_id'));
        self::assertSame([['v2', 8, 1, 2]], $this->attendance(), 'A is 曠職, B is not');
        return $this->evaluationSnapshot();
    }
    private function evaluationSnapshot(): array { return ['A' => $this->evaluation(8), 'B' => $this->evaluation(7)]; }

    public function test_original_owner_dm_resubmit_after_takeover_is_blocked_and_absence_stays_with_original_owner(): void
    {
        $this->prepare();
        $before = $this->takeoverByB();
        self::assertCount(1, array_filter($before['A']['attendance'], fn ($a) => (int) $a['attendance_status'] === 2));
        self::assertSame(-100, $before['A']['absent_salary'], 'A monthly evaluation carries one 曠職 deduction');
        self::assertSame([], array_filter($before['B']['attendance'], fn ($a) => (int) $a['attendance_status'] === 2));
        self::assertSame(0, $before['B']['absent_salary'], 'B has no 曠職 deduction');
        $state = $this->state();
        [$code, $reply, $labels] = $this->dmUpload('b');
        self::assertSame('MENU_READY', $code);
        self::assertSame([], $labels, 'the taken-over pick is no longer offered to A');
        self::assertSame('目前沒有安排您的班次，請聯繫排班人員確認。', $reply);
        self::assertSame($state, $this->state());
        self::assertSame([['v2', 8, 1, 2]], $this->attendance());
        self::assertSame($before, $this->evaluationSnapshot());
        Http::assertNothingSent();
    }

    public function test_original_owner_dm_menu_opened_before_takeover_is_blocked_on_click(): void
    {
        $this->prepare();
        // A selects the open 代班 in A's own DM menu before B takes over.
        $this->send([$this->event([], 'b')])->assertOk();
        $aChoices = $this->choices();
        $before = $this->takeoverByB();
        $state = $this->state();
        $pick = collect($aChoices)->first(fn ($c) => str_contains($c['action']['label'], '代'));
        self::assertNotNull($pick, 'A saw the open 代班 in the DM menu');
        $this->travel(11)->seconds();
        $this->send([$this->event(['type' => 'postback', 'postback' => ['data' => $pick['action']['data']]], 'b')])->assertOk();
        self::assertSame('SUBMISSION_REJECTED', $this->code());
        self::assertSame('目前沒有安排您的班次，請聯繫排班人員確認。', end($this->messaging->replies)['text'] ?? null);
        self::assertSame($state, $this->state());
        self::assertSame([['v2', 8, 1, 2]], $this->attendance());
        self::assertSame($before, $this->evaluationSnapshot());
        Http::assertNothingSent();
    }

    public function test_original_owner_liff_resubmit_after_takeover_is_blocked_and_absence_stays_with_original_owner(): void
    {
        $this->prepare();
        $before = $this->takeoverByB();
        $state = $this->state();
        $this->withSession(['ppb_line_identity' => $this->lineIdentity(8)]);
        $listed = $this->get('https://v2.csdatw.xyz/liff/upload')->assertOk()->viewData('picks');
        self::assertNotContains(3, array_column($listed, 'pick_id'));
        $r = $this->sendManuscript(3, false, ['recommend_pick' => 'A 重傳', 'short_analysis' => 'A 重傳內容']);
        $r->assertNotFound();
        self::assertSame($state, $this->state());
        self::assertSame([['v2', 8, 1, 2]], $this->attendance());
        self::assertSame($before, $this->evaluationSnapshot());
        // Service-level DM path as well.
        try { app(AnalystPortal::class)->submit(8, 3, 'short', 'A 重傳內容', 'A 重傳', $this->token(3), (string) \Illuminate\Support\Str::uuid(), true); $dm = 'saved'; }
        catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $dm = $e->getStatusCode(); }
        self::assertSame(404, $dm);
        self::assertSame($state, $this->state());
        self::assertSame($before, $this->evaluationSnapshot());
        Http::assertNothingSent();
    }


    public function test_administrative_move_then_line_takeover_charges_only_the_last_owner(): void
    {
        $this->prepare();
        DB::table('ppb_analysts')->insert(['id'=>9,'name'=>'原排班','user_type'=>0,'status'=>'active']);
        DB::table('ppb_assignments')->where('id',3)->update(['original_analyst_id'=>9]);
        DB::table('ppb_substitutions')->insert(['assignment_id'=>3,'from_analyst_id'=>9,'to_analyst_id'=>8,'performed_by_account_id'=>42]);
        self::assertSame('SAVED', $this->dmUpload('a')[0]);
        self::assertSame([['v2',8,1,2]], $this->attendance());
        foreach ([9=>0,8=>-100,7=>0] as $id=>$amount) {
            $evaluation = $this->evaluation($id);
            self::assertSame($amount, $evaluation['absent_salary']);
            self::assertSame((int) ($id === 8), $evaluation['absences']);
        }
    }
}
