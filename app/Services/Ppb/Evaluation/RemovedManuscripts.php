<?php
namespace App\Services\Ppb\Evaluation;
use Illuminate\Support\Facades\{DB,Schema};

/** ADM:1391-1395,1422-1425,3059,3095-3121: a removed pick cannot re-enter via its retained archive. */
final class RemovedManuscripts
{
    public static function legacyIds():array
    {
        if(!\App\Support\Ppb\RequestMemo::hasTable('ppb_schedule_events'))return [];
        $ids=[];
        foreach(DB::table('ppb_schedule_events')->where('event','manuscript.legacy_removed')->select('detail_json')->cursor() as $row){
            $data=json_decode((string)$row->detail_json,true);
            foreach(is_array($data['source_pick_ids']??null)?$data['source_pick_ids']:[] as $id)if(is_int($id)&&$id>0)$ids[$id]=true;
        }
        return array_keys($ids);
    }
    public static function filter(array $rows):array
    {
        $removed=array_fill_keys(self::legacyIds(),true);
        return array_values(array_filter($rows,fn($r)=>($r['_source_type']??null)!=='legacy'||!isset($removed[(int)$r['_source_id']])));
    }
}
