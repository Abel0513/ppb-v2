<?php
namespace App\Services\Ppb\Line;

/**
 * Escaped fragment with legacy inline presentation. Anchored, position-limited rules only:
 * a line is dropped ONLY when a named rule matches its whole text, and every drop is reported.
 */
final class LongTextFormatter
{
    public const HEADING_MAX = 29;       // always a heading (unless it ends like a sentence with 。)
    public const HEADING_LONG_MAX = 45;  // 30..45 chars: heading only with the structural cues in headingLong()
    public const META_RUN_MAX = 6;
    public const SIG_TAIL_LINES = 3;
    public const RECOMMEND_WINDOW = 12;
    public const RECOMMEND_MAX_LINES = 6;
    public const RECOMMEND_MAX_CHARS = 300;
    private const BLANK = '/^[\p{Z}\s\x{FEFF}\x{200B}]*$/u';
    private const ASSOC = '中華民國運動彩券發展協會';
    private const NUM = '/^運彩編號[\s：:]*[0-9０-９—\-–－_＿?？]{0,8}\s*(?:[｜|丨].{0,60})?$/u';
    private const TIME = '/^(?:賽事|開賽|比賽)時間\s*[：:]\s*(?:[0-9０-９]{1,2}\s*月\s*[0-9０-９]{1,2}\s*日?|[0-9０-９]{1,2}\s*[\/\-]\s*[0-9０-９]{1,2})(?:[\s　]*[（(]?週?[一二三四五六日天]?[）)]?)?(?:[\s　]*[0-9０-９]{1,2}\s*[：:]\s*[0-9０-９]{2})?$/u';
    private const AUTHOR = '/^文\s*[\/／]\s*[^\s\/／，。、；：:]{1,20}(?:[\s　]+[^\s\/／，。、；：:]{1,20}){0,2}$/u';
    private const MATCHUP = '/^[^\s@＠，。、；：:]{1,20}(?:\s[^\s@＠，。、；：:]{1,20}){0,2}\s*[@＠]\s*[^\s@＠，。、；：:]{1,20}(?:\s[^\s@＠，。、；：:]{1,20}){0,2}$/u';
    private const BYLINE = '/^[Bb]y\s*[^\s，。]{1,20}$/u';
    private const SEP = '/^[—－─━―–\-＝=_＿*＊~～·•]{3,}$/u';
    private const RECOMMEND = '/^(?:[【\[]?本場推薦[】\]]?\s*[：:]|本場推薦(?=\s*【))/u';

    public static function isBlank(string $line): bool { return (bool) preg_match(self::BLANK, $line); }
    public static function trimU(string $s): string { return (string) preg_replace('/^[\p{Z}\s\x{FEFF}\x{200B}]+|[\p{Z}\s\x{FEFF}\x{200B}]+$/u', '', $s); }

    public static function normalize(string $text): string
    {
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $text));
        while ($lines && self::isBlank($lines[0])) array_shift($lines);
        while ($lines && self::isBlank($lines[count($lines) - 1])) array_pop($lines);
        return implode("\n", $lines);
    }

    private function titleOf(string $t): ?string
    {
        if (preg_match('/^運彩分析解盤》\S.{0,150}$/u', $t)) return $t;
        if (preg_match('/^[《※【]\s*每日名家解盤\s*[》※】]\s*(.{1,150})$/u', $t, $m)) return '運彩分析解盤》'.$m[1];
        return null;
    }

    /** First non-blank line, or the 2nd/3rd one when only a short preface precedes it. */
    public function originalTitle(string $text): ?string
    {
        $n = 0;
        foreach (explode("\n", self::normalize($text)) as $l) {
            if (self::isBlank($l)) continue;
            if ($n++ > 2) break;
            $t = $this->titleOf(self::trimU($l));
            if ($t !== null) return $t;
        }
        return null;
    }

    public function protectTitle(string $original, string $adjusted): string
    {
        $title = $this->originalTitle($original);
        if ($title === null) return self::normalize($adjusted);
        $lines = explode("\n", self::normalize($adjusted));
        if ($this->originalTitle($adjusted) !== null) {
            foreach ($lines as $i => $l) { if ($this->titleOf(self::trimU($l)) !== null) { array_splice($lines, $i, 1); break; } }
        }
        array_unshift($lines, $title);
        return implode("\n", $lines);
    }

    private function safe(string $text): string { return str_replace(['{', '}'], ['&#123;', '&#125;'], e($text)); }

    private function isMeta(string $t): ?string
    {
        if (mb_strlen($t) > 90) return null;
        foreach (['M-NUM' => self::NUM, 'M-TIME' => self::TIME, 'M-AUTHOR' => self::AUTHOR, 'M-MATCHUP' => self::MATCHUP, 'M-BYLINE' => self::BYLINE] as $id => $re) {
            if (preg_match($re, $t)) return $id;
        }
        // Merged meta line: every segment (split on 2+ spaces / ideographic space) must itself be meta.
        $parts = preg_split('/[\s]{2,}|　+/u', $t, -1, PREG_SPLIT_NO_EMPTY);
        if (count($parts) > 1 && count($parts) <= 4) {
            foreach ($parts as $p) if ($this->isMeta(self::trimU($p)) === null) return null;
            return 'M-MERGED';
        }
        return null;
    }

    private function headingLong(string $t, ?string $next): bool
    {
        if (preg_match('/[。！？；!?;]/u', $t) || preg_match('/[，、：:；;,.．]$/u', $t)) return false;
        return $next !== null && (mb_strlen($next) >= 50 || str_contains($next, '。'));
    }

    /** @return array{title:string,items:array,dropped:array,flags:array} */
    public function classify(string $text, string $name = '', bool $dropMeta = true): array
    {
        $lines = explode("\n", self::normalize($text));
        $nb = [];                                   // non-blank entries: n=1-based source line, t=trimmed
        foreach ($lines as $i => $l) if (!self::isBlank($l)) $nb[] = ['n' => $i + 1, 't' => self::trimU($l), 'k' => null, 'rule' => null];
        $dropped = []; $flags = [];
        $title = '運彩分析解盤'; $start = 0;
        for ($i = 0; $i < min(3, count($nb)); $i++) {
            $tt = $this->titleOf($nb[$i]['t']);
            if ($tt !== null) { $title = $tt; $nb[$i]['k'] = 'TITLE'; $start = $i + 1; break; }
        }
        if ($start === 0) $flags[] = 'title_generated';
        $run = 0;
        for ($i = $start; $dropMeta && $i < count($nb) && $run < self::META_RUN_MAX; $i++, $run++) {
            $rule = $this->isMeta($nb[$i]['t']);
            if ($rule === null) break;
            $nb[$i]['k'] = 'META'; $nb[$i]['rule'] = $rule;
        }
        // Signature: only the last SIG_TAIL_LINES remaining lines.
        $idx = array_keys(array_filter($nb, fn ($e) => $e['k'] === null));
        $name = self::trimU($name);
        for ($c = 0; $c < self::SIG_TAIL_LINES && $idx; $c++) {
            $i = $idx[count($idx) - 1]; $t = $nb[$i]['t'];
            $isSig = false;
            if ($t === self::ASSOC || preg_match('/^[~～〜∼][\s　]*'.self::ASSOC.'$/u', $t)) $isSig = true;
            elseif (preg_match('/^([^\s，。、；：:~～〜∼]{1,20})(?:[\s　]*[~～〜∼][\s　]*|[\s　]+)'.self::ASSOC.'$/u', $t, $pm)) {
                $isSig = $pm[1] === $name || mb_strlen($pm[1]) <= 6;   // a longer prefix is content, not a byline
            }
            if ($isSig) { $nb[$i]['k'] = 'SIG'; $nb[$i]['rule'] = 'S-1'; array_pop($idx); continue; }
            if ($c === 0 && preg_match('/^(.+?)[\s　]*(?:'.($name !== '' ? preg_quote($name, '/') : '[^\s，。、；：:]{1,20}').')?[\s　]*[~～〜∼][\s　]*'.self::ASSOC.'$/us', $t, $m) && self::trimU($m[1]) !== '') {
                $nb[$i]['t'] = self::trimU($m[1]); $nb[$i]['cut'] = mb_substr($t, mb_strlen($nb[$i]['t'])); $nb[$i]['rule'] = 'S-3'; $flags[] = 'signature_cut';
                break;
            }
            if ($c === 0 && $name !== '' && preg_match('/^(.+?)[\s　]+'.preg_quote($name, '/').'[\s　]+'.self::ASSOC.'$/us', $t, $m) && self::trimU($m[1]) !== '') {
                $nb[$i]['t'] = self::trimU($m[1]); $nb[$i]['cut'] = mb_substr($t, mb_strlen($nb[$i]['t'])); $nb[$i]['rule'] = 'S-3'; $flags[] = 'signature_cut';
            }
            break;
        }
        // Recommendation: first marker inside the last RECOMMEND_WINDOW remaining lines.
        $idx = array_keys(array_filter($nb, fn ($e) => $e['k'] === null));
        $win = array_slice($idx, -self::RECOMMEND_WINDOW);
        foreach ($win as $pos => $i) {
            if (!preg_match(self::RECOMMEND, $nb[$i]['t'])) continue;
            $nb[$i]['k'] = 'RECMARK'; $count = 0;
            foreach (array_slice($idx, array_search($i, $idx) + 1) as $j) {
                if ($count >= self::RECOMMEND_MAX_LINES || mb_strlen($nb[$j]['t']) > self::RECOMMEND_MAX_CHARS) { $flags[] = 'recommend_block_long'; break; }
                $nb[$j]['k'] = 'REC'; $count++;
            }
            break;
        }
        $rest = array_values(array_keys(array_filter($nb, fn ($e) => $e['k'] === null)));
        foreach ($rest as $p => $i) {
            $t = $nb[$i]['t'];
            if (preg_match(self::SEP, $t)) { $nb[$i]['k'] = 'SEP'; $nb[$i]['rule'] = 'D-1'; continue; }
            if (str_starts_with($t, '▍')) { $nb[$i]['k'] = 'SECTION'; continue; }
            $len = mb_strlen($t);
            $next = null;
            for ($q = $p + 1; $q < count($rest); $q++) { $c = $nb[$rest[$q]]; if ($c['k'] === null) { $next = $c['t']; break; } }
            $sentence = (bool) preg_match('/[。．]$/u', $t);
            if ($len <= self::HEADING_MAX) $nb[$i]['k'] = $sentence ? 'BODY' : 'HEADING';
            elseif ($len <= self::HEADING_LONG_MAX && $this->headingLong($t, $next)) $nb[$i]['k'] = 'HEADING';
            else $nb[$i]['k'] = 'BODY';
        }
        foreach ($nb as $e) {
            if (in_array($e['k'], ['META', 'SEP', 'SIG'], true)) $dropped[] = ['line' => $e['n'], 'rule' => $e['rule'], 'text' => $e['t']];
            elseif (isset($e['cut'])) $dropped[] = ['line' => $e['n'], 'rule' => 'S-3', 'text' => $e['cut']];
        }
        return ['title' => $title, 'items' => $nb, 'dropped' => $dropped, 'flags' => array_values(array_unique($flags))];
    }

    public function format(string $text, string $name, string $gameInfo, string $gameTime): array
    {
        $r = $this->formatWithReport($text, $name, $gameInfo, $gameTime);
        return ['title' => $r['title'], 'content' => $r['content']];
    }

    /** Standalone post: no game data, so no generated header and no meta-line removal (title/signature rules still apply). */
    public function formatStandalone(string $text, string $name): array
    {
        $r = $this->formatWithReport($text, $name, '', '', false);
        return ['title' => $r['title'], 'content' => $r['content']];
    }

    public function formatWithReport(string $text, string $name, string $gameInfo, string $gameTime, bool $withGameHeader = true): array
    {
        $c = $this->classify($text, $name, $withGameHeader);
        $info = fn ($value, $class) => '<div class="'.$class.'" style="font-size:16px; font-weight:600; color:#800000; line-height:16px; margin-bottom:10px;">'.$this->safe($value).'</div>';
        $content = $withGameHeader ? $info($gameInfo, 'ppb-long-start').$info('賽事時間：'.$gameTime, 'ppb-long-meta').$info('文／'.$name, 'ppb-long-meta') : '';
        $first = true; $tags = 0;
        foreach ($c['items'] as $e) {
            if (!in_array($e['k'], ['BODY', 'HEADING', 'SECTION', 'RECMARK', 'REC'], true)) continue;
            $line = preg_replace('/<\/?(?:strong|b|em|i|u)\b[^>]*>/i', '', $e['t'], -1, $n1);
            $line = preg_replace('/\*\*(.+?)\*\*/us', '$1', $line, -1, $n2); $tags += $n1 + $n2;
            if ($e['k'] === 'RECMARK') $content .= '<br><hr><br>';
            if ($e['k'] === 'SECTION') { $content .= ($first ? '' : '<br>').'<hr>'; $first = false; }
            if ($e['k'] === 'RECMARK' || $e['k'] === 'REC') {
                $content .= '<div class="ppb-long-recommend" style="font-size:25px; font-weight:600; color:#ff0000; line-height:26px; margin-bottom:10px;">'.$this->safe($line).'</div>';
            } elseif ($e['k'] === 'SECTION') {
                $content .= '<div class="ppb-long-heading" style="color:#339966;"><h4><span style="color:#339966;"><strong>'.$this->safe($line).'</strong></span></h4></div>';
            } else {
                $style = $e['k'] === 'HEADING' ? 'font-weight:700;font-size:1rem;color:#0000ff;' : 'font-weight:400;font-size:1rem;color:#333;';
                $safe = $this->safe($line);
                if ($e['k'] === 'BODY' && preg_match('/^[#＃]\S/u', $line)) {
                    $parts = preg_split('/\s+/', $line, 2); $safe = '<span style="color:#008080;font-weight:600;">'.$this->safe($parts[0]).'</span> '.$this->safe($parts[1] ?? '');
                }
                $content .= '<div class="ppb-long-line" style="line-height:1.5;margin:20px 0;"><span style="'.$style.'">'.$safe.'</span></div>';
            }
        }
        $content .= '<div class="ppb-long-end" style="margin-bottom:23px;"><br><strong><span style="color:#ff00ff;">'.$this->safe($name).'</span> <span style="color:#0000ff;">中華民國運動彩券發展協會</span></strong></div>';
        return ['title' => $c['title'], 'content' => $content, 'dropped' => $c['dropped'], 'flags' => $c['flags'], 'stripped_tags' => $tags];
    }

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
            } finally { libxml_clear_errors(); libxml_use_internal_errors($old); }
        }
        return true;
    }
}
