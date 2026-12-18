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
    public function publish(int $id): void
    {
        if(!config('ppb_line.enabled')||config('ppb_line.mode')!=='production'||!app(LinePolicy::class)->ready()||!config('ppb_line.wp_publish_enabled')||config('ppb_line.wp_site')!=='https://csdatw.com'||!config('ppb_line.wp_user')||!config('ppb_line.wp_app_password'))return;
        $job=DB::transaction(function()use($id){
            $post=DB::table('ppb_standalone_posts')->where('id',$id)->lockForUpdate()->sole();
            $author=PpbAnalyst::whereKey($post->author_analyst_id)->where('status','active')->where('author_id','>',0)->first();
            $submitter=PpbAnalyst::whereKey($post->submitted_analyst_id)->where('status','active')->first();
            if(!$author||!$submitter||!app(LinePolicy::class)->allowed($submitter->id)||$post->status!=='submitted')return null;
            $version=app(ManuscriptArchive::class)->latest('standalone',$post->id);if(!$version||$version->render_html===null)app(ManuscriptArchive::class)->unavailable();
            $request=(string)Str::uuid();DB::table('ppb_standalone_posts')->where('id',$id)->update(['status'=>'processing','wp_site'=>'https://csdatw.com','wp_request_id'=>$request,'updated_at'=>now()]);
            return compact('post','author','version','request');
        });if(!$job)return;
        try{
            $p=$job['post'];$payload=['template_id'=>$p->template_id,'post_type'=>'post','post_status'=>'publish','post_author'=>(int)$job['author']->author_id,
                'post_title'=>$p->title,'categories'=>[(int)$p->category_id],'tags'=>config('ppb_line.standalone_tags',[145,151,119]),'replacements'=>['{{content}}'=>$job['version']->render_html]];
            if($p->wp_post_id)$payload['target_post_id']=(int)$p->wp_post_id;else$payload['slug']=now('Asia/Taipei')->format('md').'_L'.now('Asia/Taipei')->format('His'); // LLF:348
            $client=Http::withBasicAuth(config('ppb_line.wp_user'),config('ppb_line.wp_app_password'))->withoutRedirecting()->timeout(30);
            $res=$client->post('https://csdatw.com/wp-json/yl/v1/clone-from-template',$payload);$wp=$res->json('post_id');
            if(!$res->successful()||!is_int($wp)||$wp<=0||($p->wp_post_id&&(int)$p->wp_post_id!==$wp))throw new \RuntimeException();
            $verify=$client->get('https://csdatw.com/wp-json/wp/v2/posts/'.$wp,['context'=>'edit']);
            if(!$verify->successful()||$verify->json('id')!==$wp||$verify->json('status')!=='publish'||$verify->json('author')!==$payload['post_author']||!app(LongTextFormatter::class)->validPublishedContent($verify->json('content.raw'),$verify->json('content.rendered')))throw new \RuntimeException();
            $url=$verify->json('link');if(!is_string($url)||strlen($url)>500||!preg_match('~^https://csdatw\.com/[^\s]*$~D',$url))$url=null;
            DB::transaction(function()use($job,$wp,$verify,$url){
                $row=DB::table('ppb_standalone_posts')->where('id',$job['post']->id)->lockForUpdate()->sole();
                if($row->status!=='processing'||$row->wp_request_id!==$job['request'])return;
                app(ManuscriptArchive::class)->attachPublished($job['version']->id,(string)($verify->json('content.raw')?:($verify->json('content.rendered')??'')),new WpId('post',$wp));
                DB::table('ppb_standalone_posts')->where('id',$row->id)->update(['status'=>'published','wp_post_id'=>$wp,'wp_url'=>$url,'updated_at'=>now()]);
            });
        }catch(\Throwable $e){DB::table('ppb_standalone_posts')->where('id',$id)->where('wp_request_id',$job['request'])->update(['status'=>'uncertain','updated_at'=>now()]);}
    }
}
