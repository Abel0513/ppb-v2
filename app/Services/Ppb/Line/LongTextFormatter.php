<?php
namespace App\Services\Ppb\Line;

/** Pure escaped fragment. All CSS belongs to WP template 20855. */
final class LongTextFormatter
{
    public static function normalize(string $text): string
    {
        return str_replace(["\r\n", "\r"], "\n", $text);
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
        $content = '<div class="ppb-long-start">'.$this->safe($gameInfo).'</div>'
            .'<div class="ppb-long-meta">'.$this->safe('賽事時間：'.$gameTime).'</div>'
            .'<div class="ppb-long-meta">'.$this->safe('文／'.$name).'</div>';
        $recommend = false;
        foreach (explode("\n", $text) as $line) {
            if (trim($line) === '') {
                $content .= '<div class="ppb-long-gap"><br></div>';
                continue;
            }
            if (str_contains($line, '本場推薦')) $recommend = true;
            $class = $recommend ? 'ppb-long-recommend' : (str_contains($line, '▍') ? 'ppb-long-heading' : 'ppb-long-line');
            $content .= '<div class="'.$class.'">'.$this->safe($line).'</div>';
        }
        $content .= '<div class="ppb-long-end">'.$this->safe($name.' 中華民國運動彩券發展協會').'</div>';
        return ['title' => $this->originalTitle($text) ?? '運彩分析解盤', 'content' => $content];
    }

    /** Check fixed markers independently of a template's optional yl-post-card wrapper/CSS. */
    public function validPublishedContent($raw): bool
    {
        if (!is_string($raw) || $raw === '') return false;
        $outsideStyle = preg_replace('/<style\b[^>]*>.*?<\/style\s*>/is', '', $raw);
        if (preg_match('/\byl-post-card\s*\{/i', $outsideStyle)) return false;
        $old = libxml_use_internal_errors(true);
        try {
            $doc = new \DOMDocument;
            $doc->loadHTML('<?xml encoding="UTF-8">'.$raw, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new \DOMXPath($doc);
            $count = fn ($class) => $xpath->query('//*[contains(concat(" ",normalize-space(@class)," ")," '.$class.' ")]')->length;
            return $count('ppb-long-start') === 1 && $count('ppb-long-end') === 1 && $count('yl-post-card') <= 1;
        } catch (\Throwable $e) {
            return false;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($old);
        }
    }
}
