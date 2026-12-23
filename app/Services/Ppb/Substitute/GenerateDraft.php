<?php

namespace App\Services\Ppb\Substitute;

use App\Models\PpbAnalyst;

final class GenerateDraft
{
    public function __construct(private Markets $markets, private Writer $writer) {}

    public function diagnostics(): array
    {
        return $this->writer->diagnostics();
    }

    public function make(array $g, array $rows, object $p, array $stats, array $odds, array $compare): array
    {
        $market = $this->markets->choose($g, $stats, $p->kind === 'bonus' ? $odds : null);
        $src = $this->peers($rows, $p);
        $away = $g['awayShort'];
        $home = $g['homeShort'];
        try {
            $background = $this->writer->background($src, $away, $home);
        } catch (\Throwable) {
            $background = [];
        }
        $ctx = compact('stats', 'background', 'away', 'home') + [
            'sport' => $g['sportLabel'], 'league' => $g['league'],
            'matchup' => $g['matchup'], 'pick' => $market['pick'],
        ];
        $body = $this->writer->write($ctx, array_merge($src, $compare), $market['line'] ?? null);
        if (! $body) {
            throw new \RuntimeException;
        }
        return compact('market', 'body', 'src', 'background');
    }

    private function peers(array $rows, object $slot): array
    {
        try {
            $names = PpbAnalyst::whereIn('id', array_column($rows, 'current_analyst_id'))->get(['name', 'display_name', 'line_name', 'line_id'])->flatMap(fn ($profile) => array_values($profile->getAttributes()))->filter()->all();
            $src = [];
            foreach ($rows as $p) {
                if ($p->kind !== 'pick' || $p->current_analyst_id == $slot->current_analyst_id || !\App\Services\Ppb\ManuscriptStatus::formal($p->submission_status) || ! trim((string) $p->recommend_pick)) {
                    continue;
                }
                $text = trim(strip_tags(html_entity_decode((string) $p->analysis_text)));
                if (! $text || mb_strlen($text) > 600 || preg_match('~https?:|@|line\s*id|分析師|賽後|終場|已完賽|\d{8,}|Bearer|sk-~iu', $text)) {
                    continue;
                }
                $text = str_ireplace($names, '＊', $text);
                if (! in_array($text, $src, true)) {
                    $src['S'.(count($src) + 1)] = $text;
                }
            }

            return $src;
        } catch (\Throwable) {
            return [];
        }
    }
}
