<?php

namespace App\Services\Ppb\Line;

use App\Models\{PpbAssignment, PpbGame};
use App\Services\Ppb\VerifiedWpRecorder;
use Illuminate\Support\Facades\DB;

final class LongPublication
{
    public function prepare(array $job, object $version, array $payload): array
    {
        $proof = [
            'assignment_id' => $job['a']->id,
            'wp_request_id' => $job['request'],
            'version_id' => $version->id,
            'source_sha256' => $job['state']->content_sha256,
            'render_sha256' => hash('sha256', $payload['replacements']['{{content}}']),
            'title_sha256' => hash('sha256', $payload['post_title']),
            'author' => $payload['post_author'],
            'target' => $payload['target_post_id'] ?? null,
            'slug' => $job['slug'],
            'placeholder_number' => $job['game']->lotteryNumber() === null,
        ];
        LineAudit::event($job['game']->id, 'line.publish_prepared', $proof);
        return $proof;
    }

    public function proof(PpbAssignment $a, object $state): array
    {
        $events = DB::table('ppb_schedule_events')->where('game_id', $a->game_id)
            ->where('event', 'line.publish_prepared')->orderByDesc('id')->pluck('detail_json');
        foreach ($events as $json) {
            $proof = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            if ($state->wp_request_id && $proof['wp_request_id'] === $state->wp_request_id
                && $proof['assignment_id'] === $a->id) {
                return $proof;
            }
        }
        throw new \RuntimeException('LINE_WP_MISSING_PROOF');
    }

    /** Compare the exact replacement, not the template surrounding the Elementor editor. */
    public function verify(array $post, array $proof, int $id, int $author, array $response = []): array
    {
        $raw = $post['content']['raw'] ?? null;
        $rendered = $post['content']['rendered'] ?? null;
        if ($id <= 0 || ($post['id'] ?? null) !== $id || ($post['author'] ?? null) !== $author
            || $proof['author'] !== $author || ($post['status'] ?? null) !== 'publish'
            || ($proof['target'] !== null && $proof['target'] !== $id)
            || ($proof['target'] === null && isset($post['slug']) && strcasecmp($post['slug'], $proof['slug']) !== 0)
            || (isset($post['title']['raw']) && hash('sha256', $post['title']['raw']) !== $proof['title_sha256'])) {
            throw new \RuntimeException('LINE_WP_UNVERIFIED');
        }

        if (!app(LongTextFormatter::class)->validPublishedContent($raw, $rendered)) {
            throw new \RuntimeException('LINE_WP_CONTENT_MISMATCH');
        }
        $template = null;
        $html = $raw ?: $rendered;
        if (isset($post['meta']['_elementor_data'])) {
            $doc = app(LongNumberDocument::class);
            $snapshot = $doc->snapshot($post);
            $template = $doc->template(app(LongNumberWp::class)->template());
            $html = $doc->content($snapshot, $template);
        }
        if (!is_string($html) || $html === '' || !hash_equals($proof['render_sha256'], hash('sha256', $html))) {
            throw new \RuntimeException('LINE_WP_CONTENT_MISMATCH');
        }

        $url = null;
        foreach ([$post['link'] ?? null, $response['view'] ?? null, $response['link'] ?? null] as $candidate) {
            if (!is_string($candidate) || strlen($candidate) > 2048 || preg_match('/[\x00-\x20\x7f]/', $candidate)
                || !filter_var($candidate, FILTER_VALIDATE_URL)) continue;
            $parts = parse_url($candidate);
            if (($parts['scheme'] ?? null) === 'https' && ($parts['host'] ?? null) === 'csdatw.com'
                && !isset($parts['user']) && !isset($parts['pass']) && ($parts['port'] ?? 443) === 443) {
                $url = $candidate;
                break;
            }
        }
        return compact('post', 'proof', 'html', 'url', 'template');
    }

    /** Caller holds the scope, game, assignment and publication state locks. */
    public function finish(PpbGame $game, PpbAssignment $a, object $state, array $result): bool
    {
        $proof = $result['proof'];
        $submission = DB::table('ppb_submissions')->where('assignment_id', $a->id)->lockForUpdate()->first();
        $archive = app(ManuscriptArchive::class);
        $version = $archive->latest('assignment', $a->id);
        if (!$submission || $version?->id !== $proof['version_id'] || $state->wp_request_id !== $proof['wp_request_id']
            || $state->wp_site !== 'https://csdatw.com' || (int)$state->wp_post_id !== (int)$proof['target']
            || (int)$submission->submitted_analyst_id !== (int)$a->current_analyst_id
            || $proof['source_sha256'] !== $state->content_sha256
            || $proof['source_sha256'] !== hash('sha256', (string)$submission->analysis_text)
            || $proof['render_sha256'] !== hash('sha256', (string)$version->render_html)) {
            return false;
        }

        $wp = new WpId('post', $result['post']['id']);
        $content = $result['post']['content'];
        $archive->attachPublished($version->id, ($content['raw'] ?? '') ?: ($content['rendered'] ?? $result['html']), $wp);
        app(VerifiedWpRecorder::class)->recordVerifiedPublication($game, $state->wp_site, $wp);
        if ($result['url'] !== null) {
            DB::table('ppb_submissions')->where('id', $submission->id)->update(['recommend_pick'=>$result['url'], 'updated_at'=>now()]);
        }
        DB::table('ppb_publications')->where('game_id', $game->id)->where('wp_site', $state->wp_site)
            ->where('wp_post_id', 'line-'.$state->wp_request_id)->update(['status'=>'failed', 'updated_at'=>now()]);
        DB::table('ppb_line_manuscript_states')->where('assignment_id', $a->id)->update([
            'wp_status'=>'published', 'wp_post_id'=>$wp->id, 'wp_request_id'=>null, 'updated_at'=>now(),
        ]);
        LineAudit::event($game->id, 'line.publish_verified', [
            'assignment_id'=>$a->id, 'post_id'=>$wp->id, 'placeholder_number'=>$proof['placeholder_number'],
        ]);
        return true;
    }

    public function remember(PpbGame $game, int $assignment, array $result): void
    {
        $title = $result['post']['title']['raw'] ?? null;
        if (config('ppb_line.long_number_swap_enabled') && is_string($title)
            && hash('sha256', $title) === $result['proof']['title_sha256']) {
            app(LongNumberSwap::class)->remember($game, $assignment, $result['post'], $result['html'], $title, $result['template']);
        }
    }
}
