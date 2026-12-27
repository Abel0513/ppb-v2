<?php
namespace App\Services\Ppb\Labor;

use Carbon\CarbonImmutable;

/** Owner-approved first edition, per sheet; not a general tax engine. */
final class LaborSettlement
{
    public function build(string $month,int $amount): array
    {
        abort_unless(preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D',$month),422,'報酬月份格式錯誤。');
        abort_if($amount<0,422,'報酬總合計為負數，無法產生勞報單。');
        $limit=config('ppb_labor.sheet_amount_limit');
        abort_unless(is_int($limit)&&$limit>0,503,'勞報單張上限設定錯誤。');
        $pages=[];$remaining=$amount;
        do {
            $gross=min($remaining,$limit);$remaining-=$gross;
            $pages[]=$this->sheet($gross,'9A');
        } while($remaining>0);
        return ['month'=>$month,'service_date'=>CarbonImmutable::createFromFormat('!Y-m',$month,'Asia/Taipei')->format('Y 年 n 月 1 日'),
            'total'=>$amount,'sheet_limit'=>$limit,'income_type'=>'9A','pages'=>$pages];
    }
    public function sheet(int $gross,string $income): array
    {
        abort_unless($gross>=0 && in_array($income,['9A','50'],true),422,'勞報金額或所得類別錯誤。');
        $salary=$income==='50' && $gross>=40001 ? (int)round($gross*.05,0,PHP_ROUND_HALF_UP):0;
        $business=$income==='9A' && $gross>=20001 ? (int)round($gross*.10,0,PHP_ROUND_HALF_UP):0;
        $health=$gross>=20000 ? (int)round($gross*.0211,0,PHP_ROUND_HALF_UP):0;
        return ['gross'=>$gross,'salary_tax'=>$salary,'business_tax'=>$business,'health'=>$health,'net'=>$gross-$salary-$business-$health];
    }
}
