<?php
namespace Tests\Support;
/** External legacy oracle: literal LLF:719-833, source zip plus 2026-12-11 owner probe. */
final class LegacyLongTextOracle
{
    public function format(string $text,string $name,string $gameInfo,string $gameTime,bool $headers=true): array
    {
        // WPF:907,911, not just LLF getTitle.
        $originalTitle=$this->originalTitle($text);
        $title=$originalTitle!==null?$originalTitle:$this->getTitle($text);
        if($title!==null){$lines=explode("\n",str_replace("\r",'',$text));array_shift($lines);$text=implode("\n",$lines);}
        // Render methods apply the single owner-retained HTML escaping difference.
        $info=str_replace('&amp;thinsp;','&thinsp;',e($gameInfo));
        $html=$headers?$this->gameInfoCSS($info).$this->gameInfoCSS('賽事時間：'.e($gameTime)).$this->gameInfoCSS('文／'.e($name)):'';
        return ['title'=>$title??'運彩分析解盤','content'=>$html.$this->longTextAnalysis($text).$this->signInfoCSS(' '.$name.' 中華民國運動彩券發展協會')];
    }
    /** LSR:149-153, literal source oracle. */
    private function originalTitle($text) {
        $lines=explode("\n",str_replace("\r",'',(string)$text));$line=trim($lines[0]);
        if(preg_match('/\d{1,2}\s*[\/月-]\s*\d{1,2}/u',$line)&&preg_match('/[@＠]/u',$line)&&preg_match('/By\s*\S/iu',$line))return $line;
        return null;
    }
    private function signInfoCSS($signInfo) {
        $parts   = array_map('e',preg_split('/\s+/',trim($signInfo)));
        $first   = ' <span style="color:#ff00ff;">' . $parts[0] . '</span>';
        $rest    = '';
        if (count($parts) > 1) {
            $restParts = array_slice($parts, 1);
            $restSpans = array_map(function($p) {
                return '<span style="color:#0000ff;">' . $p . '</span>';
            }, $restParts);
            $rest = ' ' . implode(' ', $restSpans);
        }
        $styled = $first . $rest;

        return '<p style="margin-bottom:23px;">'
            . '<br />'
            . '<span style="display:inline-block; width:1.3em; height:2px; background:#ff00ff; vertical-align:middle; margin-right:1px; white-space:nowrap;"></span>'
            . '<span style="color:#800080;"><strong>' . $styled . '</strong></span>'
            . '</p>' . "\n";
    }

    private function gameInfoCSS($gameInfo) {
        $gameInfo = str_replace("\n", '　', $gameInfo);
        return '<div style="font-size:16px; font-weight:600; color:#800000; line-height:16px; font-family:\'Noto Sans TC\', sans-serif; margin-bottom:10px;">'
            . $gameInfo . '</div>';
    }

    private function getTitle($text) {
        if (empty($text)) return null;
        $s = str_replace("\r", '', $text);
        if (strpos($s, '運彩分析解盤》') !== false) {
            $lines = explode("\n", $s);
            return isset($lines[0]) ? trim($lines[0]) : null;
        }
        return null;
    }

    private function longTextAnalysis($text) {
        $rText     = '';
        $firstFlag = true;
        $rFlag     = false;

        $s     = str_replace("\r", '', (string)$text);
        $lines = explode("\n", $s);
        $lines = array_values(array_filter($lines, function($l) { return trim($l) !== ''; }));

        foreach ($lines as $i => $line) {
            $trimmed = trim($line);
            // 過濾署名行（分析師名稱~中華民國運動彩券發展協會）


            if (preg_match('/^[—－]/', $trimmed)) {
                continue;
            } elseif (preg_match('/賽.*時.*間/u', $line) && $i < 5) {
                continue;
            } if (preg_match('/~中華民國運動彩券發展協會/u', $line)) {
                continue;
            } elseif (preg_match('/(?:文／|編號|@)/u', $line) && $i < 5) {
                continue;
            } elseif (preg_match('/本場推薦/u', $line) && $i > 5) {
                $rFlag  = true;
                $rText .= '<br /><hr /><br />' . $this->recommendCSS($line);
            } elseif ($rFlag) {
                $rText .= $this->recommendCSS($line);
            } elseif (mb_strpos($line, '▍') !== false) {
                $rText .= $this->subheadingCSS($line, $firstFlag);
                $firstFlag = false;
            } else {
                $rText .= $this->contentCSS($line);
            }
        }

        return $rText;
    }

    private function contentCSS($content) {
        $safe    = preg_replace('/<\/?strong>/i', '', (string)$content);
        $boxCSS  = 'line-height:1.5; margin:20px 0;';
        $fontNormal   = "font-weight:400 !important;font-size:1rem; color:#333 !important;font-family:'Noto Sans TC','PingFang TC','Microsoft JhengHei',sans-serif !important;";
        $fontBlueBold = "font-weight:700 !important;font-size:1rem; color:#0000ff !important;font-family:'Noto Sans TC','PingFang TC','Microsoft JhengHei',sans-serif !important;";

        $originalLength=mb_strlen($safe);$trimmed=trim($safe);$safe=e($safe);

        // 全英文行
        if (preg_match('/^[A-Za-z0-9 ,.\'\'\-()]+$/', $trimmed)) {
            $wordCount = count(preg_split('/\s+/', $trimmed));
            if ($wordCount < 10) {
                return "<div style=\"{$boxCSS}\"><span style=\"{$fontBlueBold}\">{$safe}</span></div>\n";
            }
        }

        // 字數 < 30 → 藍色粗體
        if ($originalLength < 30) {
            return "<div style=\"{$boxCSS}\"><span style=\"{$fontBlueBold}\">{$safe}</span></div>\n";
        }

        // # 或 ＃ 開頭
        $parts = array_map('e',preg_split('/\s+/', $trimmed));
        if (preg_match('/^[#＃]/', $parts[0])) {
            $parts[0] = '<span style="color:#008080; font-weight:600;">' . $parts[0] . '</span>';
        }
        $rebuilt = implode(' ', $parts);

        return "<div style=\"{$boxCSS}\"><span style=\"{$fontNormal}\">{$rebuilt}</span></div>\n";
    }

    private function recommendCSS($text) {
        $text = str_replace("\n", '　', e($text));
        return '<div style="font-size:25px; font-weight:600; color:#ff0000; line-height:26px; font-family:\'Noto Sans TC\', sans-serif; margin-bottom:10px;">'
            . $text . '</div>';
    }

    private function subheadingCSS($text, $firstFlag) {
        $text=e($text);
        $newline = $firstFlag ? '' : '<br />';
        return $newline . '<hr /><h4><span style="color:#339966;"><strong>' . $text . '</strong></span></h4>' . "\n";
    }


}
