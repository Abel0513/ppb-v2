<?php
namespace App\Services\Ppb\Line;

/** Legacy publishPost/longTextAnalysis presentation, escaping all manuscript/profile values. */
final class LongTextFormatter
{
    /** Recognize the confirmed V2/legacy title marker on the first line only.
     * The unavailable old helper is not evidence for guessing other title grammars. */
    public function originalTitle(string $text): ?string
    {
        $first = trim(explode("\n", str_replace("\r", '', $text), 2)[0]);
        return str_contains($first, '運彩分析解盤》') ? $first : null;
    }

    public function protectTitle(string $original, string $adjusted): string
    {
        $title = $this->originalTitle($original);
        if ($title === null) return $adjusted;
        $lines = explode("\n", str_replace("\r", '', $adjusted));
        if ($this->originalTitle($adjusted) !== null) array_shift($lines);
        array_unshift($lines, $title);
        return implode("\n", $lines);
    }

    public function format(string $text, string $name, string $gameInfo, string $gameTime): array
    {
        $text = str_replace("\r", '', $text);
        $lines = explode("\n", $text); $title = '運彩分析解盤';
        if (str_contains($text, '運彩分析解盤》')) $title = trim(array_shift($lines));
        $info = static fn ($s) => '<div style="font-size:16px; font-weight:600; color:#800000; line-height:16px; margin-bottom:10px;">'.e($s).'</div>';
        $content = $info($gameInfo).$info('賽事時間：'.$gameTime).$info('文／'.$name);
        $first = true; $recommend = false;
        $lines = array_values(array_filter($lines, fn ($l) => trim($l) !== ''));
        foreach ($lines as $i => $line) {
            if (preg_match('/^[—－]/u', trim($line)) || ($i < 5 && preg_match('/賽.*時.*間|文／|編號|@/u', $line))
                || str_contains($line, '~中華民國運動彩券發展協會')) continue;
            if ($i > 5 && str_contains($line, '本場推薦')) { $recommend = true; $content .= '<br><hr><br>'; }
            if ($recommend) $content .= '<div style="font-size:25px; font-weight:600; color:#ff0000; line-height:26px; margin-bottom:10px;">'.e($line).'</div>';
            elseif (str_contains($line, '▍')) {
                $content .= ($first ? '' : '<br>').'<hr><h4><span style="color:#339966;"><strong>'.e($line).'</strong></span></h4>';
                $first = false;
            } else {
                $plain = preg_replace('/<\/?strong>/i', '', $line);
                $short = mb_strlen($plain) < 30 || (preg_match('/^[A-Za-z0-9 , .\'\-()]+$/D', trim($plain)) && count(preg_split('/\s+/', trim($plain))) < 10);
                $style = $short ? 'font-weight:700;font-size:1rem;color:#0000ff;' : 'font-weight:400;font-size:1rem;color:#333;';
                $safe = e($plain);
                if (!$short && preg_match('/^[#＃]/u', trim($plain))) {
                    $parts = preg_split('/\s+/', trim($plain)); $head = array_shift($parts);
                    $safe = '<span style="color:#008080;font-weight:600;">'.e($head).'</span> '.e(implode(' ', $parts));
                }
                $content .= '<div style="line-height:1.5;margin:20px 0;"><span style="'.$style.'">'.$safe.'</span></div>';
            }
        }
        $parts = preg_split('/\s+/', trim($name.' 中華民國運動彩券發展協會'));
        $firstName = array_shift($parts);
        $content .= '<p style="margin-bottom:23px;"><br><strong><span style="color:#ff00ff;">'.e($firstName).'</span> <span style="color:#0000ff;">'.e(implode(' ', $parts)).'</span></strong></p>';
        return ['title' => preg_replace('/\s+/u', ' ', $title), 'content' => $content];
    }
}
