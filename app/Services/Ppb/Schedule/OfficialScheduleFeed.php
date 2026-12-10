<?php
namespace App\Services\Ppb\Schedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
class OfficialScheduleFeed
{
    public const URL='https://blob.sportslottery.com.tw/apidata/Live/BetSchedule.json';
    public function fetch():array
    {
        try{
            if(config('ppb_schedule.official_url')!==self::URL)throw new ScheduleSyncException('OFFICIAL_URL_INVALID');
            $r=Http::withHeaders(['Cache-Control'=>'no-cache','Pragma'=>'no-cache'])->withoutRedirecting()->timeout(15)->get(self::URL.'?'.now()->timestamp);
            if($r->status()!==200||strlen($r->body())>12000000)throw new ScheduleSyncException('OFFICIAL_HTTP_INVALID');
            $shape=json_decode($r->body(),false,512,JSON_THROW_ON_ERROR);
            if(!is_object($shape)||!is_array($shape->list??null))throw new ScheduleSyncException('OFFICIAL_LIST_INVALID');
            $json=json_decode($r->body(),true,512,JSON_THROW_ON_ERROR);
            return $this->validate($json);
        }catch(ScheduleSyncException $e){throw $e;}catch(\Throwable $e){throw new ScheduleSyncException('OFFICIAL_FETCH_INVALID');}
    }
    public function validate(mixed $data):array
    {
        $now=CarbonImmutable::now('Asia/Taipei');$ms=$now->getTimestampMs();
        if(!is_array($data)||!is_int($data['udt']??null)||$data['udt']<$ms-172800000||$data['udt']>$ms+300000)throw new ScheduleSyncException('OFFICIAL_UDT_INVALID');
        $list=$data['list']??null;if(!is_array($list)||!array_is_list($list)||count($list)<1||count($list)>5000)throw new ScheduleSyncException('OFFICIAL_LIST_INVALID');
        $rows=[];
        foreach($list as$r){
            if(!is_array($r)||!is_int($r['kdt']??null)||$r['kdt']%1000!==0||$r['kdt']<1000000000000||$r['kdt']>4102444800000)throw new ScheduleSyncException('OFFICIAL_ROW_INVALID');
            $row=[];foreach(['sport'=>['sn',20],'league'=>['ln',50],'away'=>['atn',50],'home'=>['htn',50]]as$key=>[$input,$max]){
                $value=FixtureIdentity::text($r[$input]??null,$max);if($value===null)throw new ScheduleSyncException('OFFICIAL_TEXT_INVALID');$row[$key]=$value;
            }
            // Official kdt encodes Taipei wall clock as if it were UTC, not an actual epoch instant.
            $row['game_time']=gmdate('Y-m-d H:i:s',intdiv($r['kdt'],1000));$day=substr($row['game_time'],0,10);
            if($day>$now->addDays(31)->format('Y-m-d'))throw new ScheduleSyncException('OFFICIAL_HORIZON_INVALID');
            if($day<$now->format('Y-m-d'))continue;$rows[FixtureIdentity::key($row)]=$row;
        }
        if(!$rows)throw new ScheduleSyncException('OFFICIAL_NO_FUTURE_ROWS');ksort($rows,SORT_STRING);$rows=array_values($rows);
        return ['udt'=>$data['udt'],'rows'=>$rows,'fingerprint'=>hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR))];
    }
}
