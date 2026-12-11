<?php
namespace App\Services\Ppb\PublicPages;

/** ThinkPHP 3.2 Page::show, rollPage=10; source/provenance in tests/Fixtures/thinkphp-page. */
final class ThinkPageWindow
{
    public function build(int $pages,int $requested,bool $hasRows=true):array
    {
        $pages=max(1,$pages);$current=min($pages,max(1,$requested));
        $out=['current'=>$current,'first'=>null,'previous'=>null,'numbers'=>[],'next'=>null,'last'=>null];
        if(!$hasRows)return $out;
        // Page.class.php: now_cool_page=rollPage/2; ceil is 5 when rollPage=10.
        $cool=5;
        $out['previous']=$current>1?$current-1:null;
        $out['next']=$current<$pages?$current+1:null;
        $out['first']=$pages>10&&$current-$cool>=1?1:null;
        $out['last']=$pages>10&&$current+$cool<$pages?$pages:null;
        for($i=1;$i<=10;$i++){
            if($current-$cool<=0)$number=$i;
            elseif($current+$cool-1>=$pages)$number=$pages-10+$i;
            else $number=$current-$cool+$i;
            if($number<=0)continue;
            if($number>$pages)break;
            // Upstream emits no numeric link/current marker for a one-page result.
            if($number!==$current||$pages!==1)$out['numbers'][]=$number;
        }
        return $out;
    }
}
