<?php
namespace Tests\Feature;
use App\Services\Ppb\Line\{ManuscriptArchive,LineManuscriptEffects,LineMessaging,WpId};
use Illuminate\Support\Facades\{DB,Http,Storage,Log};
use Illuminate\Http\{Client\Factory,UploadedFile};
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;
class ManuscriptArchiveTest extends TestCase
{
    use LineBusinessFixture;
    private function archive():ManuscriptArchive{return app(ManuscriptArchive::class);}
    public function test_overwrites_append_versions_and_never_trim_original_crlf_or_leading_blanks():void
    {
        $this->businessDatabase();Log::spy();$raw="\r\n  PRIVATE_ORIGINAL_SENTINEL  \r\n\r\n內文  \r\n";
        $this->sendManuscript(1,true,['text'=>$raw])->assertOk();$this->sendManuscript(1,true,['text'=>$raw.'第二版'])->assertOk();$versions=DB::table('ppb_manuscript_versions')->orderBy('version_no')->get();self::assertCount(2,$versions);self::assertSame([1,2],$versions->pluck('version_no')->all());self::assertSame($raw,$versions[0]->raw_text);self::assertSame($raw.'第二版',$versions[1]->raw_text);self::assertSame(hash('sha256',$raw),$versions[0]->raw_sha256);self::assertSame('liff',$versions[0]->source);self::assertNull($versions[0]->adjusted_text);self::assertNull($versions[0]->render_html);self::assertStringNotContainsString('PRIVATE_ORIGINAL_SENTINEL',DB::table('ppb_schedule_events')->pluck('detail_json')->implode(''));Log::shouldNotHaveReceived('warning');Log::shouldNotHaveReceived('error');Http::assertNothingSent();
    }
    public function test_short_original_is_archived_before_reader_normalization():void
    {
        $this->businessDatabase();$raw=" \r\n短文原稿\r\n\r\n保留  \r\n";$this->sendManuscript(3,false,['short_analysis'=>$raw])->assertOk();self::assertSame($raw,$this->archive()->latest('assignment',3)->raw_text);self::assertSame('短文原稿' . "\n\n保留  ",DB::table('ppb_submissions')->where('assignment_id',3)->value('analysis_text'));
    }
    public function test_liff_original_file_is_private_content_addressed_and_idempotent():void
    {
        $this->businessDatabase();Storage::fake('local');Storage::fake('public');$raw="\r\n原始 TXT\r\n\r\n正文\r\n";$file=UploadedFile::fake()->createWithContent('original.txt',$raw);$this->sendManuscript(1,true,['mode'=>'file','text'=>null,'file'=>$file])->assertOk();$v=$this->archive()->latest('assignment',1);$sha=hash('sha256',$raw);$path='ppb/manuscripts/raw/'.substr($sha,0,2).'/'.$sha.'.txt';self::assertSame($path,$v->raw_file_path);self::assertSame($sha,$v->raw_file_sha256);self::assertSame(strlen($raw),$v->raw_file_bytes);self::assertSame($raw,$v->raw_text);self::assertSame('original.txt',$v->raw_file_name);self::assertSame($raw,Storage::disk('local')->get($path));self::assertSame('private',Storage::disk('local')->getVisibility($path));Storage::disk('public')->assertMissing($path);self::assertSame($path,$this->archive()->fileMeta($file)['raw_file_path']);self::assertCount(1,Storage::disk('local')->allFiles());$this->get('https://v2.csdatw.xyz/storage/'.$path)->assertForbidden();
    }
    public function test_line_file_is_saved_before_temporary_download_is_removed():void
    {
        $this->businessDatabase();Storage::fake('local');Storage::fake('public');config(['ppb_line.webhook_enabled'=>true,'ppb_line.messaging_channel_id'=>'102','ppb_line.production_messaging_channel_id'=>'202','ppb_line.messaging_api_token'=>'synthetic']);$raw="\r\nLINE 原始檔\r\n\r\n原稿\r\n";Http::swap((new Factory)->preventStrayRequests()->fake(['https://api-data.line.me/v2/bot/message/123/content'=>Http::response($raw,200,['Content-Type'=>'text/plain'])]));$out=app(LineMessaging::class)->fileWithSource('123','original.txt');self::assertSame($raw,$out['raw_text']);self::assertSame('LINE 原始檔' . "\n\n原稿",$out['text']);self::assertSame($raw,Storage::disk('local')->get($out['source']['raw_file_path']));Storage::disk('public')->assertMissing($out['source']['raw_file_path']);Http::assertSentCount(1);
    }
    public static function invalidFiles():array{return [['php',10],['txt',5242881]];}
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidFiles')]
    public function test_invalid_original_files_are_never_accepted(string $ext,int $bytes):void
    {
        $this->businessDatabase();Storage::fake('local');$before=$this->businessSnapshot();$response=$this->sendManuscript(1,true,['mode'=>'file','text'=>null,'file'=>UploadedFile::fake()->createWithContent('invalid.'.$ext,str_repeat('x',$bytes))]);$response->assertStatus($ext==='php'?400:422);if($ext==='php')$response->assertExactJson(['code'=>400,'msg'=>'只支援 docx / odt / txt / pdf']);self::assertSame($before,$this->businessSnapshot());self::assertSame(0,DB::table('ppb_manuscript_versions')->count());self::assertCount(0,Storage::disk('local')->allFiles());Http::assertNothingSent();
    }
    public function test_failed_private_storage_refuses_submission_without_leaking_raw_text():void
    {
        $this->businessDatabase();$disk=\Mockery::mock(\Illuminate\Contracts\Filesystem\Filesystem::class);$disk->shouldReceive('exists')->once()->andReturn(false);$disk->shouldReceive('put')->once()->andReturn(false);Storage::shouldReceive('disk')->with('local')->once()->andReturn($disk);$before=$this->businessSnapshot();$this->sendManuscript(1,true,['mode'=>'file','text'=>null,'file'=>UploadedFile::fake()->createWithContent('private.txt','PRIVATE_NEVER_LOGGED')])->assertStatus(503)->assertJsonPath('message','LINE_ARCHIVE_UNAVAILABLE');self::assertSame($before,$this->businessSnapshot());self::assertSame(0,DB::table('ppb_manuscript_versions')->count());Http::assertNothingSent();
    }
    public function test_database_archive_failure_rolls_back_and_exposes_no_query_or_manuscript():void
    {
        $this->businessDatabase();Log::spy();$before=$this->businessSnapshot();
        DB::statement("CREATE TRIGGER refuse_version BEFORE INSERT ON ppb_manuscript_versions BEGIN SELECT RAISE(ABORT, 'PRIVATE_DATABASE_SENTINEL'); END");
        $this->sendManuscript(1,true,['text'=>"\r\nPRIVATE_DATABASE_SENTINEL\r\n"])->assertStatus(503)->assertJsonPath('message','LINE_ARCHIVE_UNAVAILABLE')->assertDontSee('PRIVATE_DATABASE_SENTINEL');
        self::assertSame($before,$this->businessSnapshot());self::assertSame(0,DB::table('ppb_line_manuscript_states')->count());self::assertSame(0,DB::table('ppb_manuscript_versions')->count());Log::shouldNotHaveReceived('error');Http::assertNothingSent();
    }
    public function test_attachment_fields_are_fill_once_and_raw_fields_never_change():void
    {
        $this->businessDatabase();$this->sendManuscript(1,true,['text'=>"\r\n原稿\r\n"])->assertOk();$v=$this->archive()->latest('assignment',1);$this->archive()->attachAdjusted($v->id,'校稿');$this->archive()->attachRender($v->id,'<div>render</div>');$this->archive()->attachPublished($v->id,'<div>published</div>',new WpId('post',123));$this->archive()->attachPublished($v->id,'<div>published</div>',new WpId('post',123));foreach(['adjusted','render','published']as$type){try{match($type){'adjusted'=>$this->archive()->attachAdjusted($v->id,'改動'),'render'=>$this->archive()->attachRender($v->id,'改動'),'published'=>$this->archive()->attachPublished($v->id,'改動',new WpId('post',999))};self::fail('Immutable attachment was overwritten');}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){self::assertSame(503,$e->getStatusCode());self::assertSame('LINE_ARCHIVE_UNAVAILABLE',$e->getMessage());}}$after=$this->archive()->latest('assignment',1);self::assertSame($v->raw_text,$after->raw_text);self::assertSame(123,$after->published_wp_id);self::assertSame('校稿',$after->adjusted_text);
    }
    public function test_republish_appends_same_raw_and_file_metadata_without_mutating_prior_version():void
    {
        $this->businessDatabase();$this->sendManuscript(1,true,['text'=>"\r\n原稿\r\n"])->assertOk();$old=$this->archive()->latest('assignment',1);$new=$this->archive()->republish(1);self::assertSame(2,$new->version_no);self::assertSame('republish',$new->source);self::assertSame($old->raw_text,$new->raw_text);self::assertSame($old->raw_sha256,$new->raw_sha256);self::assertNull($new->render_html);self::assertSame(2,DB::table('ppb_manuscript_versions')->count());Http::assertNothingSent();
    }
    public function test_adjusted_render_and_published_are_attached_only_after_verified_effects():void
    {
        $this->businessDatabase();$raw="運彩分析解盤》原稿\n".str_repeat('原文',40);$adjusted="運彩分析解盤》校稿\n".str_repeat('校正',40);$this->sendManuscript(1,true,['text'=>$raw])->assertOk();config(['ppb_line.mode'=>'production','ppb_line.provider_id'=>'200','ppb_line.channel_id'=>'201','ppb_line.production_analyst_ids'=>[7],'ppb_line.wp_publish_enabled'=>true,'ppb_line.wp_site'=>'https://csdatw.com','ppb_line.wp_user'=>'synthetic','ppb_line.wp_app_password'=>'synthetic','ppb_line.gpt_adjustment_enabled'=>true,'ppb_line.gpt_api_key'=>'synthetic','ppb_line.gpt_adjustment_model'=>'synthetic']);$render=null;Http::swap((new Factory)->preventStrayRequests()->fake(function($r)use(&$render,$adjusted){if(str_contains($r->url(),'api.openai.com'))return Http::response(['choices'=>[['message'=>['content'=>$adjusted]]]]);if($r->method()==='POST'){$render=$r['replacements']['{{content}}'];return Http::response(['post_id'=>123]);}return Http::response(['id'=>123,'status'=>'publish','author'=>17,'content'=>['raw'=>$render]]);}));app(LineManuscriptEffects::class)->run(1);$v=$this->archive()->latest('assignment',1);self::assertSame($raw,$v->raw_text);self::assertStringContainsString('校正',$v->adjusted_text);self::assertSame($render,$v->render_html);self::assertSame($render,$v->published_html);self::assertSame(123,$v->published_wp_id);Http::assertSentCount(3);
    }
}
