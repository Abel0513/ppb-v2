<?php
namespace App\Services\Ppb\Line;

use App\Models\{PpbGame, PpbAssignment};
use Illuminate\Support\Facades\{DB, Crypt};

/** Durable encrypted memoization, without a migration or a cache-lifetime dependency. */
class LineRenderSnapshot
{
    private function event(array $job): string
    {
        // Existing event VARCHAR(40): 12-byte prefix + 28 hex characters.
        return 'line.render.'.substr(hash('sha256', $job['a']->id.':'.hash('sha256', $job['s']->analysis_text)), 0, 28);
    }

    private function read(array $job): ?string
    {
        $rows = DB::table('ppb_schedule_events')->where('game_id', $job['game']->id)
            ->where('event', $this->event($job))->orderBy('id')->limit(17)->get();
        if ($rows->isEmpty()) return null;
        try {
            $cipher = '';
            $count = $rows->count();
            if ($count > 16) throw new \RuntimeException();
            foreach ($rows as $i => $row) {
                $part = json_decode($row->detail_json, true, 32, JSON_THROW_ON_ERROR);
                if (($part['part'] ?? null) !== $i || ($part['count'] ?? null) !== $count || !is_string($part['data'] ?? null)) {
                    throw new \RuntimeException();
                }
                $cipher .= $part['data'];
            }
            $data = json_decode(Crypt::decryptString($cipher), true, 32, JSON_THROW_ON_ERROR);
            if (($data['assignment_id'] ?? null) !== (int) $job['a']->id
                || ($data['source_sha256'] ?? null) !== hash('sha256', $job['s']->analysis_text)
                || !is_string($data['text'] ?? null)) throw new \RuntimeException();
            return app(LongTextReader::class)->text($data['text']);
        } catch (\Throwable $e) {
            // Fail closed; never regenerate a different rendering or expose ciphertext/exception data.
            throw new \RuntimeException('LINE_RENDER_SNAPSHOT_INVALID');
        }
    }

    public function prepare(array $job, callable $generate): string
    {
        $existing = $this->read($job);
        if ($existing !== null) return $existing;
        $text = $generate(); // GPT, if enabled, remains outside every DB transaction/retry.
        return DB::transaction(function () use ($job, $text) {
            PpbGame::whereKey($job['game']->id)->lockForUpdate()->firstOrFail();
            PpbAssignment::whereKey($job['a']->id)->lockForUpdate()->firstOrFail();
            $submission = DB::table('ppb_submissions')->where('id', $job['s']->id)->lockForUpdate()->first();
            $state = DB::table('ppb_line_manuscript_states')->where('assignment_id', $job['a']->id)->lockForUpdate()->first();
            if (!$submission || hash('sha256', $submission->analysis_text) !== hash('sha256', $job['s']->analysis_text)
                || !$state || $state->wp_status !== 'processing' || $state->wp_request_id !== $job['request']) {
                throw new \RuntimeException('LINE_RENDER_SNAPSHOT_STALE');
            }
            $existing = $this->read($job);
            if ($existing !== null) return $existing;
            $cipher = Crypt::encryptString(json_encode([
                'assignment_id' => (int) $job['a']->id,
                'source_sha256' => hash('sha256', $job['s']->analysis_text),
                'text' => $text,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            // TEXT is bytes, not characters. ASCII ciphertext chunks remain safely below 65535.
            $chunks = str_split($cipher, 46000);
            if (count($chunks) > 16) throw new \RuntimeException('LINE_RENDER_SNAPSHOT_LIMIT');
            foreach ($chunks as $i => $chunk) {
                DB::table('ppb_schedule_events')->insert([
                    'game_id' => $job['game']->id, 'actor_id' => null, 'event' => $this->event($job),
                    'detail_json' => json_encode(['part' => $i, 'count' => count($chunks), 'data' => $chunk], JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                ]);
            }
            return $text;
        });
    }
}
