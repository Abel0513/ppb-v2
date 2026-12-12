<?php
namespace App\Services\Ppb\LegacySnapshot;

use Illuminate\Database\ConnectionInterface;
use RuntimeException;

/** Owner D8 cutover: import existing identities only; no WordPress/GPT client or publisher. */
final class SnapshotExpertIdentities
{
    private const SITE = 'https://csdatw.com';
    public function __construct(private ConnectionInterface $db) {}

    /** Validate all source identities before the snapshot transaction writes anything. */
    public function prepare(array $games):array
    {
        $plan=[];$owners=[];
        foreach($games as $game){
            $source=$game['id'];
            if(!is_int($source)||$source<1)throw new RuntimeException('V2_EXPERT_SOURCE_ID_INVALID');
            $raw=$game['expert_id']??null;
            if($raw===null||$raw===''||$raw===0||$raw==='0'){
                $plan[$source]=['expert_id'=>null,'reason'=>array_key_exists('expert_id',$game)?'empty_or_zero':'field_missing'];continue;
            }
            if((!is_int($raw)&&!is_string($raw))||!preg_match('/^[1-9][0-9]*$/D',(string)$raw)
                ||(string)(int)$raw!==(string)$raw)throw new RuntimeException('V2_EXPERT_SOURCE_ID_INVALID');
            $id=(int)$raw;$owners[$id][]=$source;$plan[$source]=['expert_id'=>$id,'reason'=>null];
        }
        $conflicts=[];
        foreach($owners as $id=>$sources)if(count($sources)>1)$conflicts[]=['reason'=>'duplicate_source_expert_id','expert_id'=>$id,'source_schedule_ids'=>$sources];
        if($conflicts)throw new ExpertIdentityConflict($conflicts);
        return $plan;
    }

    /** Caller owns the snapshot transaction. Game locks match ExpertPublisher's claim ordering. */
    public function import(array $plan,array $gameIds):array
    {
        $count=['inserted'=>0,'updated'=>0,'skipped'=>0];$reasons=[];$inserts=[];$conflicts=[];
        $skip=function(string $reason)use(&$count,&$reasons){++$count['skipped'];$reasons[$reason]=($reasons[$reason]??0)+1;};
        foreach($plan as $source=>$item){
            if($item['expert_id']===null){$skip($item['reason']);continue;}
            if(!isset($gameIds[$source])){$skip('game_mapping_conflict');continue;}
            $gameId=$gameIds[$source];$expertId=$item['expert_id'];
            $this->db->table('ppb_games')->where('id',$gameId)->lockForUpdate()->firstOrFail();
            $existing=$this->db->table('ppb_game_expert_publications')->where('game_id',$gameId)->lockForUpdate()->first();
            $owner=$this->db->table('ppb_game_expert_publications')->where('wp_site',self::SITE)->where('wp_expert_id',$expertId)->lockForUpdate()->first();
            if($owner&&(int)$owner->game_id!==$gameId){
                $conflicts[]=['reason'=>'expert_id_owned_by_other_game','expert_id'=>$expertId,'source_schedule_ids'=>[$source],'target_game_id'=>$gameId,'existing_game_id'=>(int)$owner->game_id];continue;
            }
            // Never fill/replace an existing row, even if its id is null or status is uncertain.
            if($existing){$skip('existing_row');continue;}
            $inserts[]=['game_id'=>$gameId,'wp_site'=>self::SITE,'wp_expert_id'=>$expertId,'status'=>'published','created_at'=>now(),'updated_at'=>now()];
        }
        if($conflicts)throw new ExpertIdentityConflict($conflicts);
        foreach($inserts as $row){$this->db->table('ppb_game_expert_publications')->insert($row);++$count['inserted'];}
        return ['counts'=>$count,'skipped_reasons'=>$reasons];
    }
}
