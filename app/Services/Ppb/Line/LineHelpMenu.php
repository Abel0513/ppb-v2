<?php
namespace App\Services\Ppb\Line;

final class LineHelpMenu
{
    public function message():array
    {
        $policy=app(LinePolicy::class);$buttons=[];
        $missing = [];
        foreach (['schedule', 'upload', 'longtext', 'stats', 'analyst'] as $page) {
            if (trim($policy->liffId($page)) === '') $missing[] = 'PPB_LINE_LIFF_'.strtoupper($page).'_ID';
        }
        if ($missing) {
            \Illuminate\Support\Facades\Log::warning('LINE 選單設定不完整', ['missing' => $missing]);
            return ['type'=>'text', 'text'=>'系統設定尚未完成，請通知管理員協助處理。'];
        }
        foreach(['📅 查詢班表'=>'schedule','✍️ 上傳短文'=>'upload','📝 上傳分析文'=>'longtext','🏆 個人戰績'=>'stats',
            '📊 分析師排行'=>'ranking','⏰ 分析師輪值表'=>'rotation','🖥️ 分析師工作台'=>'analyst'] as $label=>$page){
            if(in_array($page,['ranking','rotation'],true))$url=route('ppb.public.'.$page);
            else{$id=trim($policy->liffId($page));$url='https://liff.line.me/'.rawurlencode($id);}
            $buttons[]=['type'=>'button','style'=>'link','height'=>'sm','action'=>['type'=>'uri','label'=>$label,'uri'=>$url]];
        }
        return ['type'=>'flex','altText'=>'運彩分析師助手','contents'=>['type'=>'bubble','body'=>['type'=>'box','layout'=>'vertical','contents'=>[
            ['type'=>'text','text'=>'📋 運彩分析師助手','weight'=>'bold','size'=>'xl'],...$buttons,
            ['type'=>'text','text'=>'如有問題，請聯繫管理員。','size'=>'xs','color'=>'#999999','margin'=>'lg'],
        ]]]];
    }
}
