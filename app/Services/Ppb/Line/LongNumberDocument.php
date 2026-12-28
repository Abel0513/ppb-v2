<?php

namespace App\Services\Ppb\Line;

/** Byte-preserving operations on the single owner-confirmed Elementor editor. No rendering. */
final class LongNumberDocument
{
    public function snapshot(array $p, string $expectedStatus = 'publish'): array
    {
        foreach (['id', 'author', 'status', 'slug', 'link', 'date', 'date_gmt', 'title', 'content', 'meta'] as $k) {
            if (! array_key_exists($k, $p)) {
                throw new LongNumberException('SWAP_POST_SHAPE');
            }
        }
        if (! is_int($p['id']) || $p['id'] <= 0 || ! is_int($p['author']) || $p['author'] <= 0 || ! in_array($expectedStatus, ['publish', 'draft'], true) || $p['status'] !== $expectedStatus) {
            throw new LongNumberException('SWAP_POST_IDENTITY');
        }
        foreach (['slug', 'link', 'date', 'date_gmt'] as $k) {
            if (! is_string($p[$k]) || $p[$k] === '') {
                throw new LongNumberException('SWAP_POST_SHAPE');
            }
        }
        if (! preg_match('~^https://(?:www\.)?csdatw\.com/[^\s]*$~D', $p['link'])) {
            throw new LongNumberException('SWAP_POST_IDENTITY');
        }
        if (! is_string($p['title']['raw'] ?? null) || ! is_string($p['content']['raw'] ?? null) || ! is_string($p['content']['rendered'] ?? null)) {
            throw new LongNumberException('SWAP_POST_SHAPE');
        }
        $meta = $p['meta']['_elementor_data'] ?? null;
        if (! is_string($meta) || strlen($meta) > 8000000) {
            throw new LongNumberException('SWAP_META_UNAVAILABLE');
        }
        $settings = $p['meta']['_elementor_page_settings'] ?? [];
        if (is_string($settings) && $settings !== '') {
            $decoded = json_decode($settings, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $settings = $decoded;
            }
        }
        if (! in_array($settings, [null, '', []], true)) {
            throw new LongNumberException('SWAP_PAGE_SETTINGS');
        }
        foreach (['categories', 'tags'] as $taxonomy) {
            if (isset($p[$taxonomy]) && (! is_array($p[$taxonomy]) || array_filter($p[$taxonomy], fn ($id) => ! is_int($id) || $id <= 0))) {
                throw new LongNumberException('SWAP_POST_SHAPE');
            }
        }
        $this->tree($meta);

        return ['id' => $p['id'], 'author' => $p['author'], 'status' => $p['status'], 'slug' => $p['slug'], 'link' => $p['link'],
            'date' => $p['date'], 'date_gmt' => $p['date_gmt'], 'title' => $p['title']['raw'], 'raw' => $p['content']['raw'], 'rendered' => $p['content']['rendered'], 'elementor' => $meta, 'page_settings' => [], 'categories' => $p['categories'] ?? [], 'tags' => $p['tags'] ?? []];
    }

    public function tree(string $raw): array
    {
        try {
            $tree = json_decode($raw, true, 128, JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            throw new LongNumberException('SWAP_META_INVALID');
        }
        $w = $tree[1]['elements'][1] ?? null;
        if (! is_array($w) || ($w['id'] ?? null) !== '2fbce247' || ($w['elType'] ?? null) !== 'widget' || ($w['widgetType'] ?? null) !== 'text-editor' || ! is_string($w['settings']['editor'] ?? null)) {
            throw new LongNumberException('SWAP_WIDGET_STRUCTURE');
        }
        $ids = 0;
        array_walk_recursive($tree, function ($value, $key) use (&$ids) {
            if ($key === 'id' && $value === '2fbce247') {
                $ids++;
            }
        });
        if ($ids !== 1) {
            throw new LongNumberException('SWAP_WIDGET_STRUCTURE');
        }

        return $tree;
    }

    public function editor(array $post): string
    {
        return $this->tree($post['elementor'])[1]['elements'][1]['settings']['editor'];
    }

    public function clean(array $post): void
    {
        $editor = $this->editor($post);
        if (! app(LongTextFormatter::class)->validPublishedContent('', $post['rendered']) || ! app(LongTextFormatter::class)->validPublishedContent('', $editor)) {
            throw new LongNumberException('SWAP_CSS_POLLUTION');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $doc = new \DOMDocument;
            $doc->loadHTML('<?xml encoding="UTF-8">'.$editor, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $visible = [];
            foreach ((new \DOMXPath($doc))->query('//text()') as $node) {
                $visible[] = $node->nodeValue;
            }
            if ($doc->getElementsByTagName('style')->length || $doc->getElementsByTagName('script')->length || preg_match('/\bstyle\b|yl-post-card\s*\{/iu', implode("\n", $visible))) {
                throw new LongNumberException('SWAP_CSS_POLLUTION');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if ($editor === '' || substr_count($post['rendered'], $editor) !== 1) {
            throw new LongNumberException('SWAP_RENDERED_MISMATCH');
        }
    }

    public function template(array $template): array
    {
        if (($template['id'] ?? null) !== 20855) {
            throw new LongNumberException('SWAP_TEMPLATE_ID');
        }
        $raw = $template['meta']['_elementor_data'] ?? null;
        if (! is_string($raw)) {
            throw new LongNumberException('SWAP_TEMPLATE_META');
        }
        $settings = $template['meta']['_elementor_page_settings'] ?? [];
        if (is_string($settings) && $settings !== '') {
            $settings = json_decode($settings, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new LongNumberException('SWAP_PAGE_SETTINGS');
            }
        }
        if (! in_array($settings, [null, '', []], true)) {
            throw new LongNumberException('SWAP_PAGE_SETTINGS');
        }
        $tree = $this->tree($raw);
        $editor = $tree[1]['elements'][1]['settings']['editor'];
        if (preg_match_all(self::NUMBER_HEADER, $editor) > 1) {
            throw new LongNumberException('SWAP_TEMPLATE_NUMBER');
        }
        if (substr_count($editor, '{{content}}') !== 1) {
            throw new LongNumberException('SWAP_TEMPLATE_MARKER');
        }

        return $tree;
    }

    public function content(array $post, array $templateTree): string
    {
        $tree = $this->tree($post['elementor']);
        $editor = $tree[1]['elements'][1]['settings']['editor'];
        $pattern = $templateTree[1]['elements'][1]['settings']['editor'];
        $tree[1]['elements'][1]['settings']['editor'] = '{{content}}';
        $templateTree[1]['elements'][1]['settings']['editor'] = '{{content}}';
        if ($tree !== $templateTree) {
            throw new LongNumberException('SWAP_MANUAL_LAYOUT');
        }
        [$prefix,$suffix] = explode('{{content}}', $pattern, 2);
        if (! str_starts_with($editor, $prefix) || ! str_ends_with($editor, $suffix) || strlen($editor) < strlen($prefix) + strlen($suffix)) {
            throw new LongNumberException('SWAP_TEMPLATE_MARKER');
        }

        $content = substr($editor, strlen($prefix), strlen($editor) - strlen($prefix) - strlen($suffix));
        if ($post['raw'] !== '') {
            $raw = $this->header($post['raw'], 'SWAP_RAW_CONTENT');
            $header = $this->header($editor, 'SWAP_RAW_CONTENT');
            $aligned = substr_replace($post['raw'], $header['number'], $raw['offset'], strlen($raw['number']));
            if ($aligned !== $editor && $aligned !== $content && ! $this->sameArticle($aligned, $content)) {
                throw new LongNumberException('SWAP_RAW_CONTENT');
            }
        }

        return $content;
    }

    /** Compare visible text only. Never use the comparison copy as the WP payload. */
    private function articleText(string $html): string
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[\s\p{Z}]+/u', '', $text);
        if ($text === null) {
            throw new LongNumberException('SWAP_RAW_CONTENT');
        }

        return $text;
    }

    private function sameArticle(string $raw, string $content): bool
    {
        $expected = $this->articleText($content);
        if (! str_starts_with($expected, '運彩編號') || preg_match('~<script\b~i', $raw)) {
            return false;
        }

        // A site stylesheet may follow the cards. Do not strip styles from the article.
        $withoutStyle = preg_replace('~<style\b[^>]*>[^<]*</style>\s*\z~i', '', $raw, 1, $styles);
        if ($withoutStyle === null || preg_match('~<style\b~i', $withoutStyle)) {
            return false;
        }
        $actual = $this->articleText($withoutStyle);

        // Only the time block immediately following the Elementor matchup can differ.
        // Match its exact text prefix so a second time in the manuscript remains protected.
        if (preg_match('~\A((?:\s*<[^>]+>)*\s*運彩編號\s*[0-9]+\s*[｜|][^<]*</(?:div|p)>\s*<(?:div|p)\b[^>]*>\s*賽事時間[：:])~us', $content, $header)) {
            $prefix = $this->articleText($header[1]);
            $time = '~\A'.preg_quote($prefix, '~').'\d{1,2}月\d{1,2}日\d{2}:\d{2}~u';
            if (preg_match($time, $expected, $match) && preg_match($time, $actual, $source)) {
                $actual = $match[0].substr($actual, strlen($source[0]));
            }
        }

        if (! str_starts_with($actual, $expected)) {
            return false;
        }
        $tail = substr($actual, strlen($expected));

        if ($tail === '') {
            return ! $styles;
        }
        if (preg_match('~\AFacebookLINE討論群CSDA證照班招生(?:卡片)?\z~iu', $tail)) {
            return true;
        }

        // Cards can include link captions. Require the entire surplus to belong
        // to the site card or its three links, never discard arbitrary trailing text.
        if (! preg_match('~Facebook.*LINE討論群.*CSDA.*證照班招生~iu', $tail)) {
            return false;
        }
        $doc = new \DOMDocument;
        $doc->loadHTML('<?xml encoding="UTF-8">'.$withoutStyle, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($doc);
        foreach ($xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " yl-post-card ")]') as $card) {
            if ($this->articleText($doc->saveHTML($card)) === $tail) {
                return true;
            }
        }
        $links = $xpath->query('//a');
        if ($links->length < 3) {
            return false;
        }
        $labels = [];
        foreach (['Facebook', 'LINE討論群', 'CSDA'] as $i => $marker) {
            $label = $this->articleText($doc->saveHTML($links->item($links->length - 3 + $i)));
            if (stripos($label, $marker) === false) {
                return false;
            }
            $labels[] = $label;
        }

        return implode('', $labels) === $tail;
    }

    public function fingerprint(array $post): string
    {
        $copy = $post;
        unset($copy['date'],$copy['date_gmt']);

        return hash('sha256', json_encode($copy, JSON_THROW_ON_ERROR));
    }

    /** Legacy Application/Common/Library/LongNumberRepair.php:5-9. */
    public function number(mixed $number): string
    {
        if (! is_string($number) && ! is_int($number) && ! is_float($number)) {
            throw new LongNumberException('SWAP_NUMBER_INVALID');
        }
        $number = trim((string) $number);
        if ($number === '' || $number === '0') {
            return '8888';
        }
        if (! preg_match('/^[0-9]{1,10}$/D', $number)) {
            throw new LongNumberException('SWAP_NUMBER_INVALID');
        }

        return $number;
    }

    private const NUMBER_HEADER = '/(運彩編號\s*)([0-9]+)(?=\s*[｜|])/u';

    private function header(string $text, string $code): array
    {
        if (preg_match_all(self::NUMBER_HEADER, $text, $matches, PREG_OFFSET_CAPTURE) !== 1) {
            throw new LongNumberException($code);
        }

        return ['number' => $matches[2][0][0], 'offset' => $matches[2][0][1]];
    }

    /** Translate a decoded byte boundary to its original JSON token boundary, without reserializing siblings. */
    private function tokenOffset(string $token, int $offset): int
    {
        $decoded = 0;
        for ($i = 1; $i < strlen($token) - 1;) {
            if ($decoded === $offset) {
                return $i;
            }
            $length = 1;
            if ($token[$i] === '\\') {
                $length = ($token[$i + 1] ?? '') === 'u' ? 6 : 2;
                if ($length === 6 && preg_match('/^\\\\u[dD][89aAbB][0-9a-fA-F]{2}\\\\u[dD][c-fC-F][0-9a-fA-F]{2}$/', substr($token, $i, 12))) {
                    $length = 12;
                }
                $piece = json_decode('"'.substr($token, $i, $length).'"', true, 512, JSON_THROW_ON_ERROR);
                $decoded += strlen($piece);
            } else {
                $decoded++;
            }
            $i += $length;
        }
        if ($decoded === $offset) {
            return strlen($token) - 1;
        }
        throw new LongNumberException('SWAP_META_ENCODING');
    }

    public function replace(array $before, mixed $old, mixed $new, bool $preserveTitle = false, ?string $gameTime = null): array
    {
        $old = $this->number($old);
        $new = $this->number($new);
        $editor = $this->editor($before);
        $header = $this->header($editor, 'SWAP_PLACEHOLDER_COUNT');
        if ($header['offset'] > 500) {
            throw new LongNumberException('SWAP_HEADER_POSITION');
        }
        if (! in_array($header['number'], [$old, $new], true)) {
            throw new LongNumberException('SWAP_NUMBER_MISMATCH');
        }
        // Only touch digits in the number and the immediately following game-time line.
        // Work backwards so decoded offsets remain valid even across month/day width changes.
        $edits = [];
        if ($gameTime !== null && preg_match(
            '~\G[0-9]+\s*[｜|][^<]*</(div|p)>\s*<(?:div|p)\b[^>]*>\s*賽事時間[：:]\s*(\d{1,2})月(\d{1,2})日\s+(\d{2}):(\d{2})(?=\s*</(?:div|p)>)~u',
            $editor, $parts, PREG_OFFSET_CAPTURE, $header['offset']
        )) {
            preg_match_all('/[0-9]+/', $gameTime, $digits);
            foreach ([3, 2, 1, 0] as $index) {
                [$current, $offset] = $parts[$index + 2];
                if ($current !== $digits[0][$index]) $edits[] = [$offset, strlen($current), $digits[0][$index]];
            }
        }
        if ($header['number'] !== $new) $edits[] = [$header['offset'], strlen($header['number']), $new];
        // Raw has its own markup, time and footer. Only its own number offset is valid.
        $next = $before;
        if ($before['raw'] !== '') {
            $mirror = $this->header($before['raw'], 'SWAP_RAW_CONTENT');
            $next['raw'] = substr_replace($before['raw'], $new, $mirror['offset'], strlen($mirror['number']));
        }
        if (!$edits) return $next;
        $nextEditor = $editor;
        $raw = $before['elementor'];
        $matches = [];
        for ($i = 0,$length = strlen($raw); $i < $length; $i++) {
            if ($raw[$i] === '"') {
                $start = $i;
                for ($i++; $i < $length; $i++) {
                    if ($raw[$i] === '\\') {
                        $i++;

                        continue;
                    }if ($raw[$i] === '"') {
                        break;
                    }
                }
                $token = substr($raw, $start, $i - $start + 1);
                if (json_decode($token, true) === $editor) {
                    $matches[] = [$start, $token];
                }
            }
        }
        if (count($matches) !== 1) {
            throw new LongNumberException('SWAP_META_ENCODING');
        }
        [$start,$token] = $matches[0];
        $nextToken = $token;
        foreach ($edits as [$offset, $length, $value]) {
            $from = $this->tokenOffset($token, $offset);
            $to = $this->tokenOffset($token, $offset + $length);
            $nextToken = substr_replace($nextToken, $value, $from, $to - $from);
            $nextEditor = substr_replace($nextEditor, $value, $offset, $length);
        }
        $next['elementor'] = substr_replace($raw, $nextToken, $start, strlen($token));
        $next['rendered'] = str_replace($editor, $nextEditor, $before['rendered']);
        if (! $preserveTitle && str_contains($before['title'], '運彩編號')) {
            $title = $this->header($before['title'], 'SWAP_TITLE_MISMATCH');
            if (! in_array($title['number'], [$old, $new], true)) {
                throw new LongNumberException('SWAP_TITLE_MISMATCH');
            }
            $next['title'] = substr_replace($before['title'], $new, $title['offset'], strlen($title['number']));
        }

        return $next;
    }

    public function verifyNumber(array $post, mixed $expected): void
    {
        $expected = $this->number($expected);
        $actual = $this->header($post['rendered'], 'SWAP_RENDERED_MISMATCH');
        if ($actual['number'] !== $expected) {
            throw new LongNumberException('SWAP_RENDERED_MISMATCH');
        }
    }

    public function matches(array $post, array $expected, bool $dates = true): bool
    {
        return hash_equals($this->fingerprint($expected), $this->fingerprint($post)) && (! $dates || [$post['date'], $post['date_gmt']] === [$expected['date'], $expected['date_gmt']]);
    }
}
