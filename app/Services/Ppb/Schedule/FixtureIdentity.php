<?php
namespace App\Services\Ppb\Schedule;
use Carbon\CarbonImmutable;
final class FixtureIdentity
{
    public static function text(mixed $value,int $max):?string
    {
        if(!is_string($value)||!mb_check_encoding($value,'UTF-8')||preg_match('/[\x00-\x1f\x7f<>]/u',$value))return null;
        $s=preg_replace('/^[\p{Z}\s]+|[\p{Z}\s]+$/u','',$value);
        return $s!==''&&mb_strlen($s)<=$max?$s:null;
    }
    public static function key(array $r):string{return json_encode([$r['sport'],$r['league'],$r['away'],$r['home'],$r['game_time']],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);}
    public static function row(object|array $value):array
    {
        $r=(array)$value;$wall=null;
        try{if(!empty($r['starts_at']))$wall=CarbonImmutable::parse($r['starts_at'],'UTC')->tz('Asia/Taipei')->format('Y-m-d H:i:s');}catch(\Throwable $e){}
        return ['id'=>(int)($r['id']??0),'sport'=>(string)($r['sport']??''),'league'=>(string)($r['league']??''),'away'=>(string)($r['away_team']??''),'home'=>(string)($r['home_team']??''),'game_time'=>$wall,'protected'=>(bool)($r['protected']??false)];
    }
    public static function stamp(object|array $value):string
    {
        $r=(array)$value;return sha1(implode('|',[$r['sport']??'',$r['league']??'',$r['away_team']??'',$r['home_team']??'',$r['starts_at']??'']));
    }
    public static function columns(array $r):array
    {
        return ['sport'=>$r['sport'],'league'=>$r['league'],'away_team'=>$r['away'],'home_team'=>$r['home'],
            'matchup_text'=>$r['away'].'@'.$r['home'],'starts_at'=>CarbonImmutable::parse($r['game_time'],'Asia/Taipei')->utc()->format('Y-m-d H:i:s')];
    }
}
