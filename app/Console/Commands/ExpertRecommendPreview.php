<?php

namespace App\Console\Commands;

use App\Models\PpbGame;
use App\Services\Ppb\Line\ExpertPublisher;
use App\Services\Ppb\Substitute\Drafts;
use App\Services\Ppb\Substitute\Form;
use App\Services\Ppb\Substitute\GenerateDraft;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

final class ExpertRecommendPreview extends Command
{
    protected $signature = 'ppb:expert-recommend-preview {--game= : V2 賽事 ID}';

    protected $description = '呼叫 GPT 試產一篇自動代稿短文，只輸出推薦與內文';

    public function handle(Drafts $drafts, ExpertPublisher $publisher, Form $form, GenerateDraft $generator): int
    {
        $id = $this->option('game');
        if (! is_string($id) || ! ctype_digit($id) || (int) $id < 1 || ! ($game = PpbGame::find($id))) {
            $this->error('請用 --game 指定存在的 V2 賽事 ID。');

            return self::INVALID;
        }
        if (! config('ppb_line.gpt_api_key')) {
            $this->error('尚未設定 GPT 金鑰。');

            return self::FAILURE;
        }

        // Simulate a pick even after publication. Exclude the substitute's own prior text.
        $slot = (object) ['kind' => 'pick', 'current_analyst_id' => 18];
        $context = $drafts->previewContext($game);
        $rows = $publisher->picks($game);
        // Database cache reads can delete expired entries.
        $stats = config('cache.stores.'.config('cache.default').'.driver') === 'database'
            ? [] : $form->recent($context, cacheOnly: true);
        try {
            $result = $generator->make($context, $rows, $slot, $stats, [], []);
        } catch (\RuntimeException) {
            $this->error('GPT 試產失敗或沒有通過審稿的短文。');

            return self::FAILURE;
        }

        $this->output->writeln([$result['market']['title'], $result['body']], OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
