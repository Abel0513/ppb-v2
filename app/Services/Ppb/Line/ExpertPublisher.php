<?php
namespace App\Services\Ppb\Line;
use App\Models\{PpbAssignment,PpbGame,PpbAnalyst};
use Illuminate\Support\Facades\{DB,Http};
use Illuminate\Support\Str;

/** TODO(owner): legacy publishExpert endpoint/ACF schema are unavailable in the supplied Liff sources.
 * Expert post_type is known; REST base/field mapping remain explicitly unconfirmed and default disabled. */
class ExpertPublisher
{
    public function payload(PpbAssignment $a,object $s): array
    {
        // TODO(owner): confirm against legacy publishExpert(), including ACF keys and game_number semantics.
        $g=$a->game;$author=PpbAnalyst::findOrFail($a->current_analyst_id);
        return ['title'=>'運彩編號'.($g->lotteryNumber()??'8888').'｜'.$g->matchup_text,'status'=>'publish','author'=>(int)$author->author_id,
            'acf'=>['game_number'=>$g->lotteryNumber()??'8888','recommend_pick'=>$s->recommend_pick,'analysis_text'=>$s->analysis_text,'is_bonus'=>$a->kind==='bonus']];
    }
    public function acceptId(WpId $id): int {if($id->kind!=='expert')throw new \InvalidArgumentException('EXPERT_ID_REQUIRED');return $id->id;}
    public function publish(PpbAssignment $hint): void
    {
        $base=(string)config('ppb_line.wp_expert_rest_base');
        if(!config('ppb_line.enabled')||config('ppb_line.mode')!=='production'||!app(LinePolicy::class)->ready()||!config('ppb_line.wp_publish_enabled')||!config('ppb_line.wp_expert_publish_enabled')
            ||!preg_match('/^[a-z][a-z0-9_-]{0,63}$/D',$base)||in_array($base,['posts','pages','media','users','comments','categories','tags','types','statuses','taxonomies','settings','search'],true)||config('ppb_line.wp_site')!=='https://csdatw.com'||!config('ppb_line.wp_user')||!config('ppb_line.wp_app_password'))return;
        $job=DB::transaction(function()use($hint){
            $game=PpbGame::whereKey($hint->game_id)->lockForUpdate()->firstOrFail();$a=PpbAssignment::whereKey($hint->id)->lockForUpdate()->firstOrFail();$a->setRelation('game',$game);
            if(!in_array($a->kind,['pick','bonus'],true)||$a->status!=='active'||$game->status!=='scheduled')return null;
            $s=DB::table('ppb_submissions')->where('assignment_id',$a->id)->lockForUpdate()->sole();
            $author=PpbAnalyst::whereKey($a->current_analyst_id)->where('status','active')->first();
            if(!$author||(int)$author->author_id<=0||!app(LinePolicy::class)->allowed($author->id)||$s->kind!==$a->kind||(int)$s->submitted_analyst_id!==(int)$a->current_analyst_id||!in_array($s->status,['submitted','approved','changes_requested'],true))return null;
            $payload=$this->payload($a,$s);$hash=hash('sha256',json_encode($payload,JSON_THROW_ON_ERROR));$old=DB::table('ppb_expert_publications')->where('assignment_id',$a->id)->lockForUpdate()->first();
            if($old && (in_array($old->status,['processing','uncertain'],true)||($old->status==='published'&&$old->payload_sha256===$hash)))return null;
            $request=(string)Str::uuid();$values=['wp_request_id'=>$request,'status'=>'processing','payload_sha256'=>$hash,'updated_at'=>now()];
            if($old)DB::table('ppb_expert_publications')->where('id',$old->id)->update($values);
            else DB::table('ppb_expert_publications')->insert($values+['assignment_id'=>$a->id,'wp_site'=>'https://csdatw.com','created_at'=>now()]);
            return compact('game','a','payload','old','request');
        });if(!$job)return;
        try{
            $client=Http::withBasicAuth(config('ppb_line.wp_user'),config('ppb_line.wp_app_password'))->withoutRedirecting()->timeout(20);
            $url='https://csdatw.com/wp-json/wp/v2/'.$base;$res=$client->post($url.($job['old']?->wp_expert_id?'/'.$job['old']->wp_expert_id:''),$job['payload']);
            $id=$res->json('id');if(!$res->successful()||!is_int($id)||$id<=0||($job['old']?->wp_expert_id && (int)$job['old']->wp_expert_id!==$id))throw new \RuntimeException();
            $verified=$client->get($url.'/'.$id,['context'=>'edit']);
            if(!$verified->successful()||$verified->json('id')!==$id||$verified->json('status')!=='publish'||$verified->json('author')!==$job['payload']['author']||$verified->json('type')!=='expert')throw new \RuntimeException();
            $expert=$this->acceptId(new WpId('expert',$id));
            DB::transaction(function()use($job,$expert){
                $game=PpbGame::whereKey($job['game']->id)->lockForUpdate()->firstOrFail();PpbAssignment::whereKey($job['a']->id)->lockForUpdate()->firstOrFail();
                $row=DB::table('ppb_expert_publications')->where('assignment_id',$job['a']->id)->lockForUpdate()->sole();
                if($row->status!=='processing'||$row->wp_request_id!==$job['request'])return;
                DB::table('ppb_expert_publications')->where('id',$row->id)->update(['wp_expert_id'=>$expert,'status'=>'published','updated_at'=>now()]);
                if(!$game->wp_locked_at)$game->forceFill(['wp_locked_at'=>now()])->save();
                LineAudit::event($game->id,'line.expert_verified',['assignment_id'=>$job['a']->id,'expert_publication_id'=>$row->id]);
            });
        }catch(\Throwable $e){DB::table('ppb_expert_publications')->where('assignment_id',$job['a']->id)->where('wp_request_id',$job['request'])->update(['status'=>'uncertain','updated_at'=>now()]);}
    }
}
