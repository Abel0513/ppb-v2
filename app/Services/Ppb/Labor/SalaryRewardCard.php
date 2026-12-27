<?php
namespace App\Services\Ppb\Labor;
use Carbon\CarbonImmutable;
/** Legacy card copy; controlled PDF link and owner-decided send-date deadline. */
final class SalaryRewardCard
{
    public function message(string $name,string $month,array $notice,string $pdfUrl,string $laborUrl,string $signUrl): array
    {
        $date=CarbonImmutable::createFromFormat('!Y-m',$month,'Asia/Taipei');
        $analyst=['analyst_name'=>$name]; $monthText=$date->format('n月份');
        $salaryMonthTitle=$date->format('Y年n月'); $nextMonthTitle=$date->addMonth()->format('n月份');
        // Owner decision: three weekdays after this delivery date, excluding today.
        $deadline=CarbonImmutable::now('Asia/Taipei')->startOfDay();
        for ($days=0;$days<3;) {
            $deadline=$deadline->addDay();
            if (!$deadline->isWeekend()) $days++;
        }
        $deadlineText=$deadline->format('m 月 d 日');
        $score=$notice['score']; $level=$notice['next_level_text']; $changeText=$notice['change_text'];
        $text = "各位夥伴您好：\n";
        $text .= "本月薪資明細已發送，請您確認。\n\n";
        $text .= "本月(" . $salaryMonthTitle . ")CSDA分析師評鑑分數為：" . $score . "分\n";
        $text .= $nextMonthTitle . "將 " . $changeText . " 為 " . $level . "級\n\n";
        $text .= "若對內容有任何疑問或需要更正、釋疑的地方，請於 " . $deadlineText . "（含當日）前提出。\n";
        $text .= "逾期恕不再受理，感謝您的配合。\n\n";
        $text .= "— 中華民國運動彩券發展協會 敬上";
    
        $flexMsg = array(
            'type' => 'flex',
            'altText' => '薪資明細通知',
            'contents' => array(
                'type' => 'bubble',
                'size' => 'mega',
                'body' => array(
                    'type' => 'box',
                    'layout' => 'vertical',
                    'paddingAll' => '20px',
                    'spacing' => 'md',
                    'contents' => array(
                        array(
                            'type' => 'text',
                            'text' => '📄 ' . $analyst['analyst_name'] . '-' . $monthText . '分析費用',
                            'weight' => 'bold',
                            'size' => 'xl',
                            'color' => '#222222',
                            'wrap' => true
                        ),
                        array(
                            'type' => 'separator',
                            'margin' => 'md'
                        ),
                        array(
                            'type' => 'text',
                            'text' => '📢 薪資明細公告',
                            'weight' => 'bold',
                            'size' => 'md',
                            'color' => '#1DB446',
                            'margin' => 'md'
                        ),
                        array(
                            'type' => 'text',
                            'text' => $text,
                            'size' => 'sm',
                            'color' => '#555555',
                            'wrap' => true,
                            'margin' => 'sm'
                        )
                    )
                ),
                'footer' => array(
                    'type' => 'box',
                    'layout' => 'vertical',
                    'spacing' => 'md',
                    'contents' => array(
                        array(
                            'type' => 'button',
                            'style' => 'primary',
                            'color' => '#1DB446',
                            'action' => array(
                                'type' => 'uri',
                                'label' => '查看報酬單',
                                'uri' => $pdfUrl
                            )
                        ),
                        array('type'=>'button','style'=>'primary','color'=>'#1DB446','action'=>array('type'=>'uri','label'=>'查看勞報單','uri'=>$laborUrl)),
                        array('type'=>'button','style'=>'primary','color'=>'#1DB446','action'=>array('type'=>'uri','label'=>'勞報簽名','uri'=>$signUrl))
                    )
                )
            )
        );
    
        return $flexMsg;
    }
}
