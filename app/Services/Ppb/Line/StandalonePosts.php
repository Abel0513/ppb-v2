<?php
namespace App\Services\Ppb\Line;
use App\Models\PpbAnalyst;
use Illuminate\Support\Facades\{DB,Http,Schema};
use Illuminate\Support\Str;

class StandalonePosts
{
    /** TODO(owner): picker IDs denote legacy analysts, mapped explicitly; category accepts any positive ID.
     * author_analyst_id is a V2 analyst key, never a raw WP author key. */
    public function authors()
    {
        return PpbAnalyst::where('status','active')->where('author_id','>',0)->whereIn('user_type',[0,1])->orderBy('id')->get();
    }

    public function mayChooseAuthor(int $id): bool
    {
        $legacy=config('ppb_line.standalone_author_picker_analyst_ids',[]);
        return $legacy && Schema::hasTable('ppb_legacy_analyst_links') && DB::table('ppb_legacy_analyst_links')->whereIn('legacy_analyst_id',$legacy)->where('analyst_id',$id)->exists();
    }
    public function submit(int $submitter,array $data,string $text,string $raw,?array $file=null): object
    {
        abort_if(isset($data['author_analyst_id'])&&!$this->mayChooseAuthor($submitter),422,'LINE_AUTHOR_PICKER_DENIED');
        $author=(int)($data['author_analyst_id']??$submitter);
        // ULF:219-224; V2 guard beyond LLF:307-322: a selected author must also be type 0/1.
        abort_unless(PpbAnalyst::whereKey($author)->where('status','active')->where('author_id','>',0)
            ->when(isset($data['author_analyst_id']),fn($q)=>$q->whereIn('user_type',[0,1]))->exists(),422,'LINE_AUTHOR_UNAVAILABLE');
        $category=(int)$data['category'];$template=(int)(config('ppb_line.standalone_category_templates', [376=>27624])[$category]??config('ppb_line.standalone_default_template',20855));
        $hash=hash('sha256',json_encode([$category,$template,$author,$text,$raw,$file['raw_file_sha256']??null],JSON_THROW_ON_ERROR));
        $existing=DB::table('ppb_standalone_posts')->where('submitted_analyst_id',$submitter)->where('request_id',$data['request_id'])->first();
        if($existing){abort_unless(hash_equals($existing->content_sha256,$hash),409,'LINE_REQUEST_CONFLICT');return $existing;}
        // LLF:330: standalone LIFF corrects once at intake; raw text/hash remain the original input.
        $adjust=config('ppb_line.enabled') && config('ppb_line.mode')==='production' && app(LinePolicy::class)->ready()
            && app(LinePolicy::class)->allowed($submitter) && config('ppb_line.gpt_adjustment_enabled',false);
        if($adjust)$text=app(LineManuscriptEffects::class)->renderInput($text);
        try { return DB::transaction(function()use($submitter,$data,$author,$category,$template,$hash,$text,$raw,$file,$adjust){
            PpbAnalyst::whereKey($submitter)->lockForUpdate()->firstOrFail();
            $old=DB::table('ppb_standalone_posts')->where('submitted_analyst_id',$submitter)->where('request_id',$data['request_id'])->lockForUpdate()->first();
            if($old){abort_unless(hash_equals($old->content_sha256,$hash),409,'LINE_REQUEST_CONFLICT');return $old;}
            $name=PpbAnalyst::findOrFail($author);$formatted=app(LongTextFormatter::class)->formatStandalone($text,$name->display_name?:$name->name);
            $title=$this->title($formatted['title']);
            $id=DB::table('ppb_standalone_posts')->insertGetId(['submitted_analyst_id'=>$submitter,'author_analyst_id'=>$author,'category_id'=>$category,'template_id'=>$template,'title'=>$title,'status'=>'submitted','request_id'=>$data['request_id'],'content_sha256'=>$hash,'created_at'=>now(),'updated_at'=>now()]);
            $version=app(ManuscriptArchive::class)->record('standalone',$id,$submitter,'standalone','liff',$raw,$data['request_id'],$file);
            if($adjust)app(ManuscriptArchive::class)->attachAdjusted($version->id,$text);
            app(ManuscriptArchive::class)->attachRender($version->id,$formatted['content']);
            return DB::table('ppb_standalone_posts')->where('id',$id)->sole();
        }); } catch (\Illuminate\Database\QueryException $e) { app(ManuscriptArchive::class)->unavailable(); }
    }
    private function title(string $title): string {return mb_substr(trim(preg_replace('/\s+/u',' ',preg_replace('/<\/?[A-Za-z][A-Za-z0-9:-]*(?:\s[^<>]*?)?\s*\/?>/u','',$title))),0,255);}
    private function enabled(): bool
    {
        return config('ppb_line.enabled') && config('ppb_line.mode') === 'production' && app(LinePolicy::class)->ready()
            && config('ppb_line.wp_publish_enabled') && config('ppb_line.wp_site') === 'https://csdatw.com'
            && config('ppb_line.wp_user') && config('ppb_line.wp_app_password');
    }

    // Standalone posts have no game. Reserve scope 0 in the append-only event log.
    private function eventKey(string $request): string
    {
        return 'post.'.str_replace('-', '', $request);
    }

    private function client()
    {
        return Http::withBasicAuth(config('ppb_line.wp_user'), config('ppb_line.wp_app_password'))
            ->withoutRedirecting()->timeout(15);
    }

    public function publish(int $id): void
    {
        if (!$this->enabled()) return;
        $job = DB::transaction(function () use ($id) {
            $post = DB::table('ppb_standalone_posts')->where('id', $id)->lockForUpdate()->sole();
            if ($post->status !== 'submitted') return null;
            $author = PpbAnalyst::whereKey($post->author_analyst_id)->where('status','active')->where('author_id','>',0)->first();
            $submitter = PpbAnalyst::whereKey($post->submitted_analyst_id)->where('status','active')->first();
            if (!$author || !$submitter || !app(LinePolicy::class)->allowed($submitter->id)) return null;
            $version = app(ManuscriptArchive::class)->latest('standalone', $id);
            if (!$version || !trim((string)$version->render_html)) app(ManuscriptArchive::class)->unavailable();
            $request = (string) Str::uuid();
            $created = now('Asia/Taipei');
            $proof = [
                'post_id'=>$id, 'wp_request_id'=>$request, 'version_id'=>$version->id,
                'author'=>(int)$author->author_id, 'target'=>$post->wp_post_id ? (int)$post->wp_post_id : null,
                'slug'=>$post->wp_post_id ? null : $created->format('md').'_L'.$created->format('His'),
                'not_before_gmt'=>$created->copy()->utc()->format('Y-m-d\TH:i:s'),
                'render_sha256'=>hash('sha256', $version->render_html),
                'title_sha256'=>hash('sha256', $post->title),
            ];
            LineAudit::event(0, $this->eventKey($request), $proof);
            DB::table('ppb_standalone_posts')->where('id',$id)->update([
                'status'=>'processing','wp_site'=>'https://csdatw.com','wp_request_id'=>$request,'updated_at'=>now(),
            ]);
            return [$post, $version, $proof];
        });
        if (!$job) return;
        [$post, $version, $proof] = $job;
        $claim = fn () => DB::table('ppb_standalone_posts')->where('id',$id)->where('status','processing')
            ->where('wp_request_id',$proof['wp_request_id']);
        try {
            $payload = ['template_id'=>$post->template_id,'post_type'=>'post','post_status'=>'publish',
                'post_author'=>$proof['author'],'post_title'=>$post->title,'categories'=>[(int)$post->category_id],
                'tags'=>config('ppb_line.standalone_tags',[145,151,119]),'replacements'=>['{{content}}'=>$version->render_html]];
            if ($proof['target']) $payload['target_post_id'] = $proof['target'];
            else $payload['slug'] = $proof['slug'];
            $res = $this->client()->timeout(30)->post('https://csdatw.com/wp-json/yl/v1/clone-from-template', $payload);
            $wp = $res->json('post_id');
            if (!is_int($wp) || $wp <= 0 || ($proof['target'] && $wp !== $proof['target'])) {
                throw new \RuntimeException('LINE_WP_UNCERTAIN');
            }
            // A candidate cannot be used as an update target before readback.
            $proof['candidate'] = $wp;
            LineAudit::event(0, $this->eventKey($proof['wp_request_id']), $proof);
            if (!$res->successful() || !$this->confirm($proof, 'processing')) throw new \RuntimeException('LINE_WP_UNVERIFIED');
        } catch (\Throwable) {
            $claim()->update(['status'=>'uncertain','updated_at'=>now()]);
        }
    }

    /** Read-only on WordPress. Never authorize another create from a failed lookup. */
    public function reconcile(int $id): bool
    {
        if (!$this->enabled()) return false;
        $row = DB::table('ppb_standalone_posts')->where('id',$id)->where('status','uncertain')
            ->where('wp_site','https://csdatw.com')->first();
        if (!$row?->wp_request_id) return false;
        $json = DB::table('ppb_schedule_events')->where('game_id',0)->where('event',$this->eventKey($row->wp_request_id))
            ->orderByDesc('id')->value('detail_json');
        $proof = json_decode((string)$json,true);
        if (($proof['post_id'] ?? null) !== $id || ($proof['wp_request_id'] ?? null) !== $row->wp_request_id) return false;
        try {
            return $this->confirm($proof, 'uncertain');
        } catch (\Throwable) {
            return false;
        }
    }

    private function confirm(array $proof, string $status): bool
    {
        $wp = $proof['candidate'] ?? $proof['target'];
        $publication = app(LongPublication::class);
        if ($wp) {
            $response = $this->client()->get('https://csdatw.com/wp-json/wp/v2/posts/'.$wp, ['context'=>'edit']);
            $remote = $response->json();
            if (!$response->ok() || !is_int($wp) || !is_array($remote)) return false;
            if (!$proof['target'] && $status === 'uncertain' && !isset($remote['slug'])) return false;
            $result = $publication->verify($remote, $proof, $wp, $proof['author']);
        } elseif (isset($proof['not_before_gmt'])) {
            $result = $publication->findCreated($this->client(), $proof, $proof['author']);
        } else {
            $remote = $publication->exactSlug($this->client(), $proof['slug']);
            $result = $publication->verify($remote, $proof, $remote['id'], $proof['author']);
        }
        $wp = $result['post']['id'];
        return DB::transaction(function () use ($proof, $status, $result, $wp) {
            $post = DB::table('ppb_standalone_posts')->where('id',$proof['post_id'])->lockForUpdate()->sole();
            $archive = app(ManuscriptArchive::class);
            $version = $archive->latest('standalone', $post->id);
            if ($post->status !== $status || $post->wp_request_id !== $proof['wp_request_id']
                || $post->wp_site !== 'https://csdatw.com' || (int)$post->wp_post_id !== (int)$proof['target']
                || $version?->id !== $proof['version_id'] || hash('sha256', (string)$version->render_html) !== $proof['render_sha256']
                || hash('sha256', $post->title) !== $proof['title_sha256']) return false;
            $archive->attachPublished($version->id, $result['html'], new WpId('post', $wp));
            $url = $result['url'];
            DB::table('ppb_standalone_posts')->where('id',$post->id)->update([
                'status'=>'published','wp_post_id'=>$wp,'wp_url'=>strlen((string)$url)<=500 ? $url : null,
                'wp_request_id'=>null,'updated_at'=>now(),
            ]);
            return true;
        });
    }
}
