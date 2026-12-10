<?php
namespace Tests\Support;

/** Reads the formatter's HTML back into [ROLE, text] blocks (header/gap/signature excluded unless asked). */
final class LongPostBlocks
{
    /** @return list<array{0:string,1:string}> roles: HEADING BODY SECTION RECOMMEND, plus SIG and GAP */
    public static function of(string $html): array
    {
        $d = new \DOMDocument; $old = libxml_use_internal_errors(true);
        $d->loadHTML('<?xml encoding="UTF-8"><body>'.$html.'</body>'); libxml_clear_errors(); libxml_use_internal_errors($old);
        $out = [];
        foreach ($d->getElementsByTagName('body')->item(0)->childNodes as $n) {
            if (!($n instanceof \DOMElement) || $n->tagName !== 'div') continue;
            $c = $n->getAttribute('class'); $t = trim(preg_replace('/\s+/u', ' ', $n->textContent));
            if (str_contains($c, 'ppb-long-start') || str_contains($c, 'ppb-long-meta')) continue;
            if (str_contains($c, 'ppb-long-end')) { $out[] = ['SIG', $t, $n->getElementsByTagName('span')->item(0)->textContent]; continue; }
            if (str_contains($c, 'ppb-long-gap')) { $out[] = ['GAP', '']; continue; }
            if (str_contains($c, 'ppb-long-recommend')) { $out[] = ['RECOMMEND', $t]; continue; }
            if (str_contains($c, 'ppb-long-heading')) { $out[] = ['SECTION', $t]; continue; }
            $sp = $n->getElementsByTagName('span')->item(0);
            $out[] = [str_contains((string) $sp?->getAttribute('style'), '#0000ff') ? 'HEADING' : 'BODY', $t];
        }
        return $out;
    }
}
