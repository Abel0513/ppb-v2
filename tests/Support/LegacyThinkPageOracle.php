<?php
namespace Think {
    // Only framework URL/config adapters are stubbed; upstream Page.php is byte-for-byte unchanged.
    function C($key){return null;}
    function U($action,$parameters){return '/think-page?'.http_build_query($parameters);}
}
namespace Tests\Support {
    final class LegacyThinkPageOracle
    {
        public static function tokens(int $pages,int $current,bool $hasRows=true):array
        {
            require_once __DIR__.'/../Fixtures/thinkphp-page/Page.class.php';
            if(!defined('ACTION_NAME'))define('ACTION_NAME','public_rotation_fixture');
            $before=$_GET;
            try{
                $_GET=['p'=>$current];$page=new \Think\Page($hasRows?$pages*10:0,10);
                $page->rollPage=10;$page->lastSuffix=false;
                foreach(['first'=>'«','prev'=>'‹','next'=>'›','last'=>'»','theme'=>'%FIRST% %UP_PAGE% %LINK_PAGE% %DOWN_PAGE% %END%'] as $key=>$value)$page->setConfig($key,$value);
                $html=$page->show();if(trim($html)==='')return [];
                $doc=new \DOMDocument;@$doc->loadHTML('<?xml encoding="UTF-8">'.$html);$xpath=new \DOMXPath($doc);
                $out=[];foreach($xpath->query('//body/div/*') as $node)$out[]=$node->textContent;
                return $out;
            }finally{$_GET=$before;}
        }
    }
}
