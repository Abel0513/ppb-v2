<?php
namespace App\Services\Ppb\Schedule;
/** Pure deterministic planner. existing rows use wall-clock fields and an explicit protected bit. */
class OfficialSchedulePlanner
{
    public function plan(array $officialRows,array $existingRows,string $nowWall,?array $previousVerifiedKeys):array
    {
        usort($existingRows,fn($a,$b)=>$a['id']<=>$b['id']);$official=[];foreach($officialRows as$r)$official[FixtureIdentity::key($r)]=$r;ksort($official,SORT_STRING);
        $p=['insert'=>[],'update'=>[],'delete'=>[],'retained'=>[],'unmatched'=>[],'protected_kept'=>[],'verified_keys'=>[]];$groups=[];$retained=[];$previous=array_fill_keys($previousVerifiedKeys??[],true);$today=substr($nowWall,0,10).' 00:00:00';
        $remove=function($r,$reason)use(&$p){if($r['protected']??false)$p['protected_kept'][]=$r['id'];else$p['delete'][]=['id'=>$r['id'],'reason'=>$reason];};
        foreach($existingRows as$r){
            if($r['game_time']!==null&&$r['game_time']<$today){$remove($r,'expired');continue;}
            $valid=$r['game_time']!==null;foreach(['sport'=>20,'league'=>50,'away'=>50,'home'=>50]as$k=>$max)if(FixtureIdentity::text($r[$k]??null,$max)!==($r[$k]??null))$valid=false;
            if(!$valid){$p['unmatched'][]=$r['id'];if($r['protected']??false)$p['protected_kept'][]=$r['id'];continue;}
            $key=FixtureIdentity::key($r);
            if(isset($official[$key])){$r['exact']=true;$groups[$key][]=$r;continue;}
            if($previousVerifiedKeys!==null){
                if(isset($previous[$key])){
                    if($r['game_time']<=$nowWall){
                        if(!isset($retained[$key])){$retained[$key]=true;$p['retained'][]=['id'=>$r['id'],'key'=>$key];if($r['protected']??false)$p['protected_kept'][]=$r['id'];}
                        else$remove($r,'matched_variant');
                    }else$remove($r,'previously_verified_no_longer_listed');
                    continue;
                }
            }else{
                $candidates=[];foreach($official as$k=>$o)if([$r['sport'],$r['league'],$r['away'],$r['home']]===[$o['sport'],$o['league'],$o['away'],$o['home']]&&in_array(strtotime($o['game_time'].' UTC')-strtotime($r['game_time'].' UTC'),[18000,21600,28800],true))$candidates[]=$k;
                if(count($candidates)===1){$r['exact']=false;$groups[$candidates[0]][]=$r;continue;}
            }
            $p['unmatched'][]=$r['id'];if($r['protected']??false)$p['protected_kept'][]=$r['id'];
        }
        foreach($official as$key=>$o){
            $g=$groups[$key]??[];usort($g,fn($a,$b)=>(int)($b['protected']??false)<=>(int)($a['protected']??false)?:((int)$b['exact']<=>(int)$a['exact'])?:$a['id']<=>$b['id']);
            if(!$g)$p['insert'][]=$o;
            else{
                $win=array_shift($g);if($win['protected']??false){$p['protected_kept'][]=$win['id'];if(!$win['exact'])$p['insert'][]=$o;}
                elseif(!$win['exact'])$p['update'][]=['id'=>$win['id'],'row'=>$o];
                foreach($g as$loser)$remove($loser,'matched_variant');
            }
        }
        $p['verified_keys']=array_values(array_unique(array_merge(array_keys($official),array_keys($retained))));sort($p['verified_keys'],SORT_STRING);
        foreach(['unmatched','protected_kept']as$k){$p[$k]=array_values(array_unique($p[$k]));sort($p[$k],SORT_NUMERIC);}
        usort($p['delete'],fn($a,$b)=>$a['id']<=>$b['id']);usort($p['retained'],fn($a,$b)=>$a['id']<=>$b['id']);
        return $p;
    }
    public function counts(array $p):array
    {
        $c=[];foreach(['insert','update','delete','retained','unmatched','protected_kept']as$k)$c[$k]=count($p[$k]);$c['previous_removed']=count(array_filter($p['delete'],fn($r)=>$r['reason']==='previously_verified_no_longer_listed'));return $c;
    }
}
