<?php
namespace Tests\Feature;

use App\Services\Ppb\Evaluation\LegacyReader;
use Illuminate\Support\Facades\{DB, Schema};
use Mockery;
use Tests\TestCase;

/** Old ppbaos.com entry URLs keep working on V2 (owner decision: still-used old URLs are implemented on V2). */
class LegacyEntryRedirectTest extends TestCase
{
    private const HOST = 'https://v2.csdatw.xyz';

    public function test_old_login_and_home_entries_redirect_to_v2_login_or_admin(): void
    {
        foreach (['/csdatw', '/csdatw.html', '/eveonline_Index_logindl.html', '/eveonline_Index_quit.html'] as $url) {
            $this->get(self::HOST.$url)->assertStatus(302)->assertRedirect(self::HOST.'/admin/login');
        }
        foreach (['/eveonline', '/eveonline_Index_index.html'] as $url) {
            $this->get(self::HOST.$url)->assertStatus(302)->assertRedirect(self::HOST.'/admin');
        }
        // Old login POST endpoint: redirected as GET target, credentials are not forwarded.
        $this->post(self::HOST.'/eveonline_Index_logindl.html', ['username' => 'x', 'loginpassword' => 'y'])->assertStatus(302)->assertRedirect(self::HOST.'/admin/login');
    }

    public function test_old_admin_and_public_pages_redirect_and_keep_pagination_and_search(): void
    {
        $cases = [
            '/eveonline_AdminSchedule_shift.html' => '/admin/games',
            '/eveonline_AdminSchedule_shift_p_2.html' => '/admin/games?p=2',
            '/eveonline_AdminSchedule_shift' => '/admin/games',
            '/Admin/AdminSchedule/shift' => '/admin/games',
            '/eveonline_AdminSchedule_shiftPublic.html' => '/analysts/rotation',
            '/eveonline_AdminSchedule_shiftPublic_p_2.html' => '/analysts/rotation?p=2',
            '/eveonline_AdminSchedule_shiftPublic.html?p=3&match_no=G37' => '/analysts/rotation?p=3&match_no=G37',
            '/eveonline_AdminSchedule_shiftPublic_match_no_G37.html' => '/analysts/rotation?match_no=G37',
            '/eveonline_AdminSchedule_shiftPublic_p_4_match_date_2026-12-01.html' => '/analysts/rotation?p=4&match_date=2026-12-01',
            '/eveonline_AdminSchedule_analystperformance.html' => '/analysts/performance',
            '/eveonline_AdminSchedule_videoschedule.html' => '/admin/schedule/videos',
            '/eveonline_AdminSchedule_attendanceRecord.html' => '/admin/schedule/attendance',
            '/eveonline_AnalystRating_index.html' => '/admin/rating/index',
            '/eveonline_AnalystRating_salary.html' => '/admin/rating/salary',
            '/eveonline_AnalystRating_index.html?month=2026-11' => '/admin/rating/index?month=2026-11',
        ];
        foreach ($cases as $url => $target) {
            $this->get(self::HOST.$url)->assertStatus(302)->assertRedirect(self::HOST.$target);
        }
    }

    public function test_compat_mode_index_php_entries_redirect(): void
    {
        $cases = [
            '/index.php?s=/Admin/AdminSchedule/shiftPublic/p/3' => '/analysts/rotation?p=3',
            '/index.php?s=/Admin/AdminSchedule/shift.html' => '/admin/games',
            '/index.php?s=Admin/AnalystRating/salary' => '/admin/rating/salary',
            '/index.php?s=/Admin/AdminSchedule/analystperformance' => '/analysts/performance',
            '/index.php?s=/Admin/Index/quit' => '/admin/login',
        ];
        foreach ($cases as $url => $target) {
            $this->get(self::HOST.$url)->assertStatus(302)->assertRedirect(self::HOST.$target);
        }
        $this->get(self::HOST.'/index.php?s=/Line/Liff/uploadPick')->assertNotFound();
    }

    public function test_old_analyststats_maps_public_id_to_v2_evaluation_subject(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge();
        Schema::create('ppb_submissions', function ($t) { $t->id(); $t->unsignedBigInteger('legacy_source_pick_id')->nullable(); $t->unsignedBigInteger('submitted_analyst_id')->nullable(); $t->unsignedBigInteger('game_id')->nullable(); $t->string('kind')->nullable(); $t->string('status')->nullable(); });
        Schema::create('ppb_legacy_pick_contents', function ($t) { $t->id(); $t->unsignedBigInteger('source_pick_id')->nullable(); $t->unsignedBigInteger('legacy_analyst_id')->nullable(); $t->unsignedBigInteger('game_id')->nullable(); $t->string('kind')->nullable(); });
        Schema::create('ppb_analysts', function ($t) { $t->id(); $t->string('name')->nullable(); $t->string('display_name')->nullable(); $t->string('status')->default('active'); $t->integer('user_type')->default(0); });
        DB::table('ppb_analysts')->insert([['id' => 4, 'name' => 'Legacy Four', 'user_type' => 0], ['id' => 1041, 'name' => 'Native', 'user_type' => 0]]);
        (require database_path('migrations/2026_12_15_000028_create_ppb_public_analyst_ids.php'))->up();
        DB::table('ppb_public_analyst_ids')->insert([['public_id' => 4, 'subject_type' => 'legacy', 'subject_id' => 4], ['public_id' => 73, 'subject_type' => 'v2', 'subject_id' => 1041]]);
        $reader = Mockery::mock(LegacyReader::class);
        $reader->shouldReceive('profiles')->andReturn([['id' => 4, 'sort_id' => 1, 'user_type' => 0, 'rating_level' => 1, 'analyst_level' => 0]]);
        $this->app->instance(LegacyReader::class, $reader);

        $this->get(self::HOST.'/eveonline_AdminSchedule_analyststats.html?id=4&month=2026-11')->assertStatus(302)
            ->assertRedirect(self::HOST.'/admin/evaluations/legacy/4?month=2026-11');
        // Native analyst: old-style URL carries the public id (73), V2 page uses the subject id (1041).
        $this->get(self::HOST.'/eveonline_AdminSchedule_analyststats.html?id=73')->assertStatus(302)
            ->assertRedirect(self::HOST.'/admin/evaluations/v2/1041');
        $this->get(self::HOST.'/index.php?s=/Admin/AdminSchedule/analyststats/id/73')->assertStatus(302)
            ->assertRedirect(self::HOST.'/admin/evaluations/v2/1041');
        // Internal V2 id is not a public id.
        $this->get(self::HOST.'/eveonline_AdminSchedule_analyststats.html?id=1041')->assertNotFound()->assertSee('找不到該分析師');
        $this->get(self::HOST.'/eveonline_AdminSchedule_analyststats.html?id=999')->assertNotFound()->assertSee('找不到該分析師');
        $this->get(self::HOST.'/eveonline_AdminSchedule_analyststats.html')->assertStatus(400)->assertSee('缺少分析師ID');
    }

    public function test_liff_entries_and_unknown_old_entries_are_not_redirected(): void
    {
        foreach (['/User_Liff_dashboard.html', '/User_Liff_linelogin.html', '/Line_Liff_uploadPick.html', '/liff_upload.html', '/eveonline_AdminSchedule_unknownAction.html'] as $url) {
            $this->get(self::HOST.$url)->assertNotFound();
        }
    }
}
