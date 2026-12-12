<?php
namespace App\Services\Ppb\PublicPages;

/** Shape only: preserve each existing service's numbers and nulls, no recalculation. */
final class RankingJson
{
    public static function row(string $id,string $name,array $performance):array
    {
        $row=compact('id','name');
        foreach(['month'=>'month','recent10'=>'recent10','bonus'=>'bonus'] as $prefix=>$period){
            $stats=$performance[$period];
            $row[$prefix.'_rate']=$stats['rate'];$row[$prefix.'_win']=$stats['wins'];$row[$prefix.'_lose']=$stats['losses'];
        }
        return $row;
    }
}
