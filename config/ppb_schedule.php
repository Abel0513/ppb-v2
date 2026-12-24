<?php
return [
    'sync_mode'=>env('PPB_OFFICIAL_SCHEDULE_SYNC_MODE','preview'),
    'official_url'=>'https://blob.sportslottery.com.tw/apidata/Live/BetSchedule.json',
    'auto_judge_max_gpt_calls'=>env('PPB_AUTO_JUDGE_MAX_GPT_CALLS',20),
    'jbot_enabled'=>env('PPB_JBOT_SUGGEST_ENABLED',false),
    'jbot_token'=>env('PPB_JBOT_TOKEN',''),
    'jbot_base_url'=>'https://api.sportsbot.tech/v2/odds',
    'jbot_cache_seconds'=>env('PPB_JBOT_CACHE_SECONDS',600),
    'jbot_min_interval_seconds'=>env('PPB_JBOT_MIN_INTERVAL_SECONDS',8),
    'jbot_match_window_minutes'=>env('PPB_JBOT_MATCH_WINDOW_MINUTES',15),
    // Source: https://sportsbot.tech/api/sportslottery/ ; exact league before exact sport.
    'jbot_sport_map'=>['leagues'=>['美國職籃'=>'NBA','美國職棒'=>'MLB','美國大聯盟'=>'MLB','中華職棒'=>'CPB','日本職棒'=>'NPB','韓國職棒'=>'KBO','英雄聯盟'=>'LOL','絕對武力'=>'CST'],
        'sports'=>['足球'=>'FTB','冰球'=>'ICE','網球'=>'TNS','排球'=>'VLB','羽球'=>'BAD','桌球'=>'TBT','籃球'=>'BSK','棒球'=>'BSE']],
    'jbot_team_aliases'=>[],
    // Backup lottery-number lookup (Taiwan lookup API). Empty URL or token disables it.
    'lottery_backup_url'=>env('PPB_LOTTERY_BACKUP_URL',''),
    'lottery_backup_token'=>env('PPB_LOTTERY_BACKUP_TOKEN',''),
];
