<?php
namespace App\Services\Ppb\Line;

/** WPF:898-921; LLF:719-833. Legacy rendering, with owner-retained HTML escaping. */
final class LongTextFormatter
{
    public static function isBlank(string $line): bool { return (bool)preg_match('/^[\p{Z}\s\x{FEFF}\x{200B}]*$/u',$line); }
    public static function trimU(string $text): string { return (string)preg_replace('/^[\p{Z}\s\x{FEFF}\x{200B}]+|[\p{Z}\s\x{FEFF}\x{200B}]+$/u','',$text); }
    public static function normalize(string $text): string
    {
        $lines=explode("\n",str_replace(["\r\n","\r"],"\n",$text));
        while($lines && self::isBlank($lines[0]))array_shift($lines);
        while($lines && self::isBlank(end($lines)))array_pop($lines);
        return implode("\n",$lines);
    }
    /** LSR:149-161: only the first line, requiring date, matchup and By. */
    public function originalTitle(string $text): ?string
    {
        $first=explode("\n",str_replace("\r",'',$text))[0];
        return preg_match('/\d{1,2}\s*[\/月-]\s*\d{1,2}/u',$first) && preg_match('/[@＠]/u',$first) && preg_match('/By\s*\S/iu',$first) ? trim($first) : null;
    }
    public function protectTitle(string $original,string $adjusted): string
    {
        // LSR:149-161: adjustment without a valid first-line title reverts the entire manuscript.
        $title=$this->originalTitle($original);
        if($title===null)return $adjusted;
        if($this->originalTitle($adjusted)===null)return $original;
        $lines=explode("\n",str_replace("\r",'',$adjusted));$lines[0]=$title;
        return implode("\n",$lines);
    }
    public function format(string $text,string $name,string $gameInfo,string $gameTime): array
    {
        $r=$this->formatWithReport($text,$name,$gameInfo,$gameTime);
        return ['title'=>$r['title'],'content'=>$r['content']];
    }
    public function formatStandalone(string $text,string $name): array
    {
        $r=$this->formatWithReport($text,$name,'','',false);
        return ['title'=>$r['title'],'content'=>$r['content']];
    }
    public function formatWithReport(string $text,string $name,string $gameInfo,string $gameTime,bool $withGameHeader=true): array
    {
        // WPF:906-921; LLF:342-345: standalone uses the same body algorithm, without game headers.
        // WPF:907,911: a valid first-line date/matchup/By title takes precedence, even without the prefix.
        $originalTitle=$this->originalTitle($text);
        $title=$originalTitle!==null?$originalTitle:$this->getTitle($text);
        if($title!==null){$lines=explode("\n",str_replace("\r",'',$text));array_shift($lines);$text=implode("\n",$lines);}
        $content=$withGameHeader?$this->gameInfoCSS($gameInfo).$this->gameInfoCSS('賽事時間：'.$gameTime).$this->gameInfoCSS('文／'.$name):'';
        $content.=$this->longTextAnalysis($text,$name).$this->signInfoCSS(' '.$name.' 中華民國運動彩券發展協會');
        return ['title'=>$title??'運彩分析解盤','content'=>$content,'dropped'=>[],'flags'=>[],'stripped_tags'=>0];
    }
    private function signInfoCSS($signInfo) {
        $parts   = array_map('e', preg_split('/\s+/', trim($signInfo)));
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
        $gameInfo = str_replace('&amp;thinsp;', '&thinsp;', str_replace("\n", '　', e($gameInfo)));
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

    private function longTextAnalysis($text, string $name) {
        $rText     = '';
        $firstFlag = true;
        $rFlag     = false;
        // A known analyst byline is metadata; similar-looking prose/aliases are retained.
        $byline = '/^文／\s*'.preg_quote(trim($name),'/').'\s*$/u';

        $s     = str_replace("\r", '', (string)$text);
        $lines = explode("\n", $s);
        $lines = array_values(array_filter($lines, function($l) { return trim($l) !== ''; }));

        foreach ($lines as $i => $line) {
            $trimmed = trim($line);
            // 過濾署名行（分析師名稱~中華民國運動彩券發展協會）


            // Only line-start metadata labels, never arbitrary 賽/時/間, 編號 or @ in prose.
            // D16 (owner): retain LLF:769 without u, including its byte-wise ▍/─ filtering.
            if (preg_match('/^[—－]/', $trimmed)) {
                continue;
            } elseif (preg_match('/^賽事時間\s*[：:]/u', $trimmed) && $i < 5) {
                continue;
            } if (preg_match('/~中華民國運動彩券發展協會/u', $line)) {
                continue;
            } elseif ((preg_match($byline, $trimmed) || preg_match('/^運彩編號\s*[：:]?\s*(?:[0-9]+|—-)(?:\s*[｜|]|\s*$)/u', $trimmed)) && $i < 5) {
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

        $rawLength = mb_strlen($safe);
        $trimmed = trim($safe); // Classify original text, then escape only the rendered output.
        $safe = e($safe); // Owner-retained safety difference from LLF:793-822.

        // 全英文行
        if (preg_match('/^[A-Za-z0-9 ,.\'\'\-()]+$/', $trimmed)) {
            $wordCount = count(preg_split('/\s+/', $trimmed));
            if ($wordCount < 10) {
                return "<div style=\"{$boxCSS}\"><span style=\"{$fontBlueBold}\">{$safe}</span></div>\n";
            }
        }

        // 字數 < 30 → 藍色粗體
        if ($rawLength < 30) {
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
        $text = e($text); // Owner-retained HTML escaping.
        $newline = $firstFlag ? '' : '<br />';
        return $newline . '<hr /><h4><span style="color:#339966;"><strong>' . $text . '</strong></span></h4>' . "\n";
    }


    public function validPublishedContent($raw, $rendered = null): bool
    {
        $found = false;
        foreach ([$raw, $rendered] as $html) {
            if (!is_string($html) || trim($html) === '') continue;
            if (preg_match('/\{\{\s*content\s*\}\}/iu', html_entity_decode($html, ENT_QUOTES | ENT_HTML5))) return false;
            $found = true;
            // LLF:719-743: repeated legacy signature/header means duplicate injected content.
            if(substr_count($html,'<p style="margin-bottom:23px;">')>1)return false;
            if(preg_match_all('/運彩編號[0-9]+[｜|]/u',$html)>1)return false;
            $outsideStyle = preg_replace('/<style\b[^>]*>.*?<\/style\s*>/is', '', $html);
            if (preg_match('/\byl-post-card\s*\{/i', $outsideStyle)) return false;
            $old = libxml_use_internal_errors(true);
            try {
                $doc = new \DOMDocument;
                $doc->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
                $xpath = new \DOMXPath($doc);
                $count = fn ($class) => $xpath->query('//*[contains(concat(" ",normalize-space(@class)," ")," '.$class.' ")]')->length;
                if ($count('ppb-long-start') > 1 || $count('ppb-long-end') > 1 || $count('yl-post-card') > 1) return false;
            } catch (\Throwable $e) {
            } finally { libxml_clear_errors(); libxml_use_internal_errors($old); }
        }
        return $found;
    }
}
