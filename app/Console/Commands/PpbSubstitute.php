<?php

namespace App\Console\Commands;

use App\Models\PpbGame;
use App\Services\Ppb\Line\ExpertPublisher;
use App\Services\Ppb\Substitute\Drafts;
use App\Services\Ppb\Substitute\Form;
use App\Services\Ppb\Substitute\GenerateDraft;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Console\Output\OutputInterface;

final class PpbSubstitute extends Command
{
    protected $signature = 'ppb:substitute {--game= : V2 game id} {--only=* : Restrict preparation to these assignment IDs} {--dry-run : Preview only} {--assignment= : Simulate a missing assignment in preview}';

    protected $description = 'Prepare missing Expert picks and BONUS without changing attendance or publishing';

    public function handle(Drafts $drafts, ExpertPublisher $publisher, Form $form, GenerateDraft $generator): int
    {
        $dry = $this->option('dry-run');
        $form->preview($dry);
        $id = $this->option('game');
        $target = $this->option('assignment');
        if (($id !== null && (! ctype_digit($id) || ! $id)) || ($target !== null && (! $dry || ! $id || ! ctype_digit($target) || ! $target))) {
            return self::INVALID;
        }
        $now = now('Asia/Taipei')->toImmutable();
        $games = PpbGame::where('status', 'scheduled');
        if ($id) {
            $games->whereKey($id);
        } else {
            // Prepare the same window as the upcoming BaoTa Expert invocation.
            $window = $now->hour < 13 ? $now->setTime(11, 0) : $now->setTime(16, 0);
            $games->whereBetween('recommended_at', [$window->subMinutes(90)->utc(), $window->addMinutes(90)->utc()]);
        }
        $failed = $count = 0;
        foreach ($games->orderBy('id')->get() as $game) {
            try {
                $g = $drafts->context($game);
                if (! $g || (! $dry && $g['start']?->isPast())) {
                    continue;
                }
                $rows = $publisher->picks($game);
                $slots = array_filter($rows, fn ($p) => $target ? ($p->id == (int) $target && in_array($p->kind, ['pick', 'bonus'], true)) : $drafts->vacant($p));
                if ($only = $this->option('only')) {
                    $slots = array_filter($slots, fn ($slot) => in_array((string) $slot->id, $only, true));
                }
                if (! $slots) {
                    continue;
                }
                $before = $count;
                $compare = [];
                $stats = null;
                $odds = [];
                // Reserve the current market before doing any historical backfill.
                foreach ($slots as $slot) {
                    if ($slot->kind === 'bonus' && ($dry || ! $drafts->read($drafts->key($game, $g, $slot)))) {
                        try {
                            $odds = $form->odds($g);
                        } catch (\Throwable) {
                            $odds = [];
                        }
                        if ($dry) {
                            $this->line('JBOT '.json_encode($form->diagnostics()));
                        }
                        break;
                    }
                }
                foreach ($slots as $p) {
                    $key = $drafts->key($game, $g, $p);
                    if (! $dry && ($cached = $drafts->read($key))) {
                        $compare[] = $cached['body'];
                        $count++;

                        continue;
                    }
                    try {
                        if ($stats === null) {
                            try {
                                $stats = $form->recent($g);
                            } catch (\Throwable) {
                                $stats = [];
                            }
                            if ($dry) {
                                $this->line('JBOT '.json_encode($form->diagnostics()));
                            }
                        }
                        ['market' => $market, 'body' => $body, 'src' => $src, 'background' => $background] =
                            $generator->make($g, $rows, $p, $stats, $odds, $compare);
                        if ($dry) $this->line('BACKGROUND '.json_encode($generator->diagnostics()));
                        $compare[] = $body;
                        if (! $dry) {
                            if ($g['start']?->isPast()) {
                                throw new \RuntimeException;
                            }
                            // Keep the first valid concurrent preparation. Replace malformed entries only.
                            $draft = $market + compact('body');
                            if (!Cache::add($key, $draft, now()->addDays(7)) && !$drafts->read($key)) {
                                Cache::put($key, $draft, now()->addDays(7));
                            }
                            if (!$drafts->read($key)) {
                                throw new \RuntimeException;
                            }
                        }
                        $count++;
                        $source = $p->kind === 'pick' ? 'schedule' : (isset($market['fallback']) ? 'unpriced' : 'odds');
                        $this->line("game=$game->id assignment=$p->id source=$source teams=".count($stats).' peers='.count($src).' facts='.count($background));
                        if ($dry) {
                            $this->output->writeln($market['title']."\n".$body, OutputInterface::OUTPUT_RAW);
                        }
                    } catch (\Throwable) {
                        $failed++;
                        $this->warn("game=$game->id assignment=$p->id failed");
                    }
                }
                // Publish the ready marker only after the requested drafts are readable.
                $ready = $count - $before;
                if (! $dry && $ready && (! $only || $ready === count(array_unique($only)))
                    && ! Cache::put('ppb:prepared:'.$game->id, true, now()->addDays(7))) {
                    throw new \RuntimeException('無法儲存代稿準備狀態。');
                }
            } catch (\Throwable) {
                $failed++;
                $this->warn("game=$game->id unavailable");
            }
        }
        $this->line("ready=$count failed=$failed");

        if ($id && $this->option('only') && $count !== count(array_unique($this->option('only')))) {
            $this->error('指定的代班席位未全部準備完成。');
            return self::FAILURE;
        }

        return $failed || ($id && ! $count) ? self::FAILURE : self::SUCCESS;
    }
}
