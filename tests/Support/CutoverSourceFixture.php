<?php
namespace Tests\Support;

trait CutoverSourceFixture
{
    private function sourcePDO(): \PDO
    {
        require_once base_path('scripts/legacy/export-cutover-snapshot.php');
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(\PDO::ATTR_STRINGIFY_FETCHES, true);
        $pdo->sqliteCreateFunction('DATE_FORMAT', static function ($date, $format) {
            if ($format !== '%Y-%m') throw new \RuntimeException('SYNTHETIC_DATE_FORMAT_UNSUPPORTED');
            return (new \DateTimeImmutable($date))->format('Y-m');
        }, 2);
        foreach ([
            'pay_attendance_record'=>'id INTEGER,gid INTEGER,uid INTEGER,attendance_status INTEGER',
            'pay_schedule' => 'id INTEGER,expert_id INTEGER,game_type INTEGER,game_id INTEGER,recommended_time TEXT,lottery_no TEXT,matchup TEXT,play_type INTEGER,play_value TEXT,market_type INTEGER,reviewer INTEGER,fixture_snapshot TEXT',
            'pay_analyst_pick' => 'id INTEGER,gid INTEGER,game_id INTEGER,analyst_name INTEGER,is_substitute INTEGER,is_win INTEGER,is_bonus INTEGER,is_long INTEGER,recommend_pick TEXT,short_analysis TEXT',
            'pay_analyst_profiles' => 'id INTEGER,analyst_name TEXT,line_name TEXT,line_id TEXT,user_type INTEGER',
            'pay_sport_schedule' => 'id INTEGER,game_time TEXT,sport TEXT,league TEXT,away TEXT,home TEXT',
            'pay_video_schedule' => 'id INTEGER,schedule_date TEXT,schedule_week TEXT,matchup TEXT,host_name TEXT,guest_1_name TEXT,guest_2_name TEXT,guest_3_name TEXT,editor_name TEXT',
        ] as $table => $columns) $pdo->exec('CREATE TABLE '.$table.' ('.$columns.')');
        return $pdo;
    }

    private function sourceInsert(\PDO $pdo, string $table, array $row): void
    {
        $pdo->prepare('INSERT INTO '.$table.' ('.implode(',', array_keys($row)).') VALUES ('.implode(',', array_fill(0,count($row),'?')).')')->execute(array_values($row));
    }

    private function sourceGame(array $overrides = []): array
    {
        return $overrides + ['id'=>8100,'game_type'=>2,'game_id'=>17,'recommended_time'=>'2026-11-08 11:00:00',
            'lottery_no'=>'0123','matchup'=>'TestLeague Away@Home','play_type'=>1,'play_value'=>'-1.5','market_type'=>1,'reviewer'=>51,'fixture_snapshot'=>null];
    }

    private function sourcePick(array $overrides = []): array
    {
        return $overrides + ['id'=>11001,'gid'=>8100,'game_id'=>17,'analyst_name'=>51,'is_substitute'=>0,'is_win'=>1,
            'is_bonus'=>0,'is_long'=>0,'recommend_pick'=>'Synthetic Pick','short_analysis'=>'Synthetic Analysis'];
    }
}
