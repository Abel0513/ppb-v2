<?php
namespace App\Services\Ppb;

use Carbon\CarbonImmutable;

/** Presentation only; no salary/grade calculation or persistence. */
final class RatingPagePresenter
{
    public static function analystUrl(array $subject,string $month):string
    {
        // Owner provisional target: centralized for later confirmation, always leave the iframe.
        return route('ppb.evaluations.show',['type'=>$subject['type'],'id'=>$subject['id'],'month'=>$month,'from'=>'AnalystRating']);
    }
    public static function months(string $month):array
    {
        $now=CarbonImmutable::now('Asia/Taipei')->startOfMonth();$rows=[];
        for($i=0;$i<8;$i++){$date=$now->subMonths($i);$rows[]=['value'=>$date->format('Y-m'),'label'=>$date->format('Y年n月')];}
        if(!in_array($month,array_column($rows,'value'),true)){$date=CarbonImmutable::createFromFormat('!Y-m',$month,'Asia/Taipei');array_unshift($rows,['value'=>$month,'label'=>$date->format('Y年n月')]);}
        return $rows;
    }
    public static function row(array $subject,?array $cells,string $month):array
    {
        $row=['subject_key'=>$subject['type'].':'.$subject['id'],'member_name'=>$subject['label'],'analyst_id'=>$subject['id'],'analyst_url'=>self::analystUrl($subject,$month),'summary_url'=>route('ppb.rating.summary',['type'=>$subject['type'],'id'=>$subject['id'],'month'=>$month]),'_loading'=>$cells===null,'_failed'=>isset($cells['failed']),'_reload'=>$cells===null||isset($cells['_stale'])];
        foreach(['short_analysis'=>'short','late_amount'=>'late','absent_amount'=>'absent','long_analysis'=>'long','video_fee'=>'video','total_salary'=>'total','rank_next'=>'next_rating','rank_current'=>'rating','score_current'=>'score_0','score_prev1'=>'score_1','score_prev2'=>'score_2'] as $old=>$new)$row[$old]=$cells[$new]??null;
        $row['signed_base'] = $cells['signed_base'] ?? null;
        $row['other_amount']=0;
        foreach(['rank_next','rank_current'] as $key)if(!in_array($row[$key],['S','A','B','C','D'],true))$row[$key]='-';
        [$row['rating_change'],$row['rating_change_class']]=self::change($row['rank_next'],$row['rank_current']);return $row;
    }
    public static function change(string $next,string $current):array
    {
        $order=['S'=>4,'A'=>3,'B'=>2,'C'=>1];if(!isset($order[$next],$order[$current]))return ['無資料','change-none'];
        return $order[$next]>$order[$current]?['升級','change-up']:($order[$next]<$order[$current]?['降級','change-down']:['維持','change-stay']);
    }
    public static function total(array $rows,string $field):int|string
    {
        if($field==='other_amount')return array_sum(array_column($rows,$field));
        if(collect($rows)->contains(fn($r)=>$r['_failed']))return '讀取失敗';
        if(collect($rows)->contains(fn($r)=>$r['_loading']))return '載入中...';
        return array_sum(array_map(fn($r)=>(int)$r[$field],$rows));
    }
    public static function amount(array $row,string $field):int|string
    {
        return $row['_failed']?'讀取失敗':($row['_loading']?'載入中...':(int)$row[$field]);
    }
}
