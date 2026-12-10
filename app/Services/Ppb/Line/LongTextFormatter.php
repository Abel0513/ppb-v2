<?php
namespace App\Services\Ppb\Line;

/** Pure escaped fragment with legacy inline presentation and stable inspection markers. */
final class LongTextFormatter
{
    public static function normalize(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        // Anchored, possessive scans avoid quadratic array shifts on whitespace-heavy files.
        $strip = static fn (string $value): string => preg_replace('/\A(?:[ \t]*\n)++/', '', $value);
        $text = strrev($strip(strrev($strip($text))));
        return trim($text) === '' ? '' : $text;
    }

    /** Preserve the confirmed first-line title grammar, including literal comparison symbols. */
    public function originalTitle(string $text): ?string
    {
        $first = trim(explode("\n", self::normalize($text), 2)[0]);
        return str_contains($first, '運彩分析解盤》') ? $first : null;
    }

    public function protectTitle(string $original, string $adjusted): string
    {
        $title = $this->originalTitle($original);
        if ($title === null) return self::normalize($adjusted);
        $lines = explode("\n", self::normalize($adjusted));
        if ($this->originalTitle($adjusted) !== null) array_shift($lines);
        array_unshift($lines, $title);
        return implode("\n", $lines);
    }

    private function safe(string $text): string
    {
        // Brace entities preserve visible CSS-looking input without emitting a raw selector.
        return str_replace(['{', '}'], ['&#123;', '&#125;'], e($text));
    }

    public function format(string $text, string $name, string $gameInfo, string $gameTime): array
    {
        $text = self::normalize($text);
        $lines = explode("\n", $text);
        $title = $this->originalTitle($text) ?? '運彩分析解盤';
        if ($this->originalTitle($text) !== null) array_shift($lines);
        $info = fn ($value, $class) => '<div class="'.$class.'" style="font-size:16px; font-weight:600; color:#800000; line-height:16px; margin-bottom:10px;">'.$this->safe($value).'</div>';
        $content = $info($gameInfo, 'ppb-long-start').$info('賽事時間：'.$gameTime, 'ppb-long-meta').$info('文／'.$name, 'ppb-long-meta');
        $first = true; $recommend = false; $index = 0;
        foreach ($lines as $line) {
            if (trim($line) === '') {
                $content .= '<div class="ppb-long-gap" style="height:1em"><br></div>';
                continue;
            }
            // Preserve the old nonempty-line index for the five-line metadata filter.
            $i = $index++;
            if (preg_match('/^[—－]/u', trim($line)) || ($i < 5 && preg_match('/賽.*時.*間|文／|編號|@/u', $line))
                || str_contains($line, '~中華民國運動彩券發展協會')) continue;
            $line = preg_replace('/<\/?strong>/i', '', $line);
            if (str_contains($line, '本場推薦')) { $recommend = true; $content .= '<br><hr><br>'; }
            if (str_contains($line, '▍')) { $content .= ($first ? '' : '<br>').'<hr>'; $first = false; }
            if ($recommend) {
                $content .= '<div class="ppb-long-recommend" style="font-size:25px; font-weight:600; color:#ff0000; line-height:26px; margin-bottom:10px;">'.$this->safe($line).'</div>';
            } elseif (str_contains($line, '▍')) {
                $content .= '<div class="ppb-long-heading" style="color:#339966;"><h4><span style="color:#339966;"><strong>'.$this->safe($line).'</strong></span></h4></div>';
            } else {
                $short = mb_strlen($line) < 30 || (preg_match('/^[A-Za-z0-9 , .\'\-()]+$/D', trim($line)) && count(preg_split('/\s+/', trim($line))) < 10);
                $style = $short ? 'font-weight:700;font-size:1rem;color:#0000ff;' : 'font-weight:400;font-size:1rem;color:#333;';
                $safe = $this->safe($line);
                if (!$short && preg_match('/^[#＃]/u', trim($line))) {
                    $parts = preg_split('/\s+/', trim($line)); $head = array_shift($parts);
                    $safe = '<span style="color:#008080;font-weight:600;">'.$this->safe($head).'</span> '.$this->safe(implode(' ', $parts));
                }
                $content .= '<div class="ppb-long-line" style="line-height:1.5;margin:20px 0;"><span style="'.$style.'">'.$safe.'</span></div>';
            }
        }
        $parts = preg_split('/\s+/', trim($name.' 中華民國運動彩券發展協會'));
        $firstName = array_shift($parts);
        $content .= '<div class="ppb-long-end" style="margin-bottom:23px;"><br><strong><span style="color:#ff00ff;">'.$this->safe($firstName).'</span> <span style="color:#0000ff;">'.$this->safe(implode(' ', $parts)).'</span></strong></div>';
        return ['title' => $title, 'content' => $content];
    }

    /** Missing Elementor markers mean unavailable inspection, never evidence of corruption. */
    public function validPublishedContent($raw, $rendered = null): bool
    {
        foreach ([$raw, $rendered] as $html) {
            if (!is_string($html) || trim($html) === '') continue;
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
                // An unavailable representation cannot establish a content mismatch.
            } finally {
                libxml_clear_errors();
                libxml_use_internal_errors($old);
            }
        }
        return true;
    }
}
