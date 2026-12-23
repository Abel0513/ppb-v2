<?php
namespace App\Services\Ppb\Line;

use App\Models\{PpbAssignment,PpbGame};
use Illuminate\Support\Facades\{DB,Storage};
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Private originals and append-only submission versions. No manuscript data in exception chains/logs. */
class ManuscriptArchive
{
    public function unavailable(): never {throw new HttpException(503,'LINE_ARCHIVE_UNAVAILABLE');}

    public function storeRawFile(string $tmpPath,string $ext): array
    {
        try {
            $ext=strtolower($ext);
            if(!in_array($ext,['docx','odt','txt','pdf'],true)||!is_file($tmpPath)||filesize($tmpPath)>LongTextReader::MAX_BYTES)$this->unavailable();
            $bytes=file_get_contents($tmpPath);if($bytes===false)$this->unavailable();
            $sha=hash('sha256',$bytes);$path='ppb/manuscripts/raw/'.substr($sha,0,2).'/'.$sha.'.'.$ext;
            $disk=Storage::disk('local');
            if(!$disk->exists($path) && !$disk->put($path,$bytes,['visibility'=>'private']))$this->unavailable();
            if(!hash_equals($sha,hash('sha256',$disk->get($path))))$this->unavailable();
            return ['raw_file_path'=>$path,'raw_file_sha256'=>$sha,'raw_file_ext'=>$ext,'raw_file_bytes'=>strlen($bytes),'raw_file_name'=>null];
        } catch (\Throwable $e) {$this->unavailable();}
    }

    public function fileMeta(\Illuminate\Http\UploadedFile $file): array
    {
        $meta=$this->storeRawFile($file->getRealPath(),$file->getClientOriginalExtension());
        $meta['raw_file_name']=mb_substr(preg_replace('/[\x00-\x1f\x7f\\\\\/]/u','_',basename($file->getClientOriginalName())),0,120);
        return $meta;
    }

    /** Locks the subject so concurrent append operations cannot choose the same version number. */
    public function record(string $type,int $subject,int $analyst,string $kind,string $source,string $raw,?string $request=null,?array $file=null): object
    {
        try {
            if(!in_array($type,['assignment','standalone'],true)||!in_array($source,['line_dm','liff','admin','republish','automatic'],true)||!in_array($kind,['pick','bonus','long','standalone'],true))$this->unavailable();
            return DB::transaction(function()use($type,$subject,$analyst,$kind,$source,$raw,$request,$file){
                if($type==='assignment'){
                    $hint=PpbAssignment::findOrFail($subject);PpbGame::whereKey($hint->game_id)->lockForUpdate()->firstOrFail();PpbAssignment::whereKey($subject)->lockForUpdate()->firstOrFail();
                    if ($kind === 'long' && $source === 'republish') {
                        $state = DB::table('ppb_line_manuscript_states')->where('assignment_id',$subject)->lockForUpdate()->first();
                        if ($state && ($state->wp_request_id || in_array($state->wp_status,['processing','uncertain'],true))) {
                            throw new HttpException(409, '官網長文尚待確認，請先完成對帳。');
                        }
                    }
                }else DB::table('ppb_standalone_posts')->where('id',$subject)->lockForUpdate()->sole();
                $query=DB::table('ppb_manuscript_versions')->where('subject_type',$type)->where('subject_id',$subject);
                if($request!==null && ($old=(clone $query)->where('request_id',$request)->first())){
                    if(!hash_equals($old->raw_sha256,hash('sha256',$raw)))$this->unavailable();return $old;
                }
                $last=(clone $query)->orderByDesc('version_no')->lockForUpdate()->first();
                $meta=[];
                if($file){
                    foreach(['raw_file_path','raw_file_sha256','raw_file_ext','raw_file_name','raw_file_bytes']as$key)$meta[$key]=$file[$key]??null;
                    $expected='ppb/manuscripts/raw/'.substr((string)$meta['raw_file_sha256'],0,2).'/'.$meta['raw_file_sha256'].'.'.$meta['raw_file_ext'];
                    if(!preg_match('/^[a-f0-9]{64}$/D',(string)$meta['raw_file_sha256'])||!in_array($meta['raw_file_ext'],['docx','odt','txt','pdf'],true)||$meta['raw_file_path']!==$expected||!Storage::disk('local')->exists($expected)
                        ||!hash_equals($meta['raw_file_sha256'],hash('sha256',Storage::disk('local')->get($expected))))$this->unavailable();
                }
                $id=DB::table('ppb_manuscript_versions')->insertGetId($meta+['subject_type'=>$type,'subject_id'=>$subject,'version_no'=>($last?->version_no??0)+1,
                    'analyst_id'=>$analyst,'kind'=>$kind,'source'=>$source,'request_id'=>$request,'raw_text'=>$raw,'raw_sha256'=>hash('sha256',$raw),'created_at'=>now()]);
                return DB::table('ppb_manuscript_versions')->where('id',$id)->sole();
            });
        }catch(HttpException $e){throw $e;}
        catch(\Throwable $e){$this->unavailable();}
    }
    public function latest(string $type,int $id): ?object
    {
        return DB::table('ppb_manuscript_versions')->where('subject_type',$type)->where('subject_id',$id)->orderByDesc('version_no')->first();
    }
    private function attach(int $version,array $values): void
    {
        try{DB::transaction(function()use($version,$values){
            $row=DB::table('ppb_manuscript_versions')->where('id',$version)->lockForUpdate()->sole();$update=[];
            foreach($values as$key=>$value){if($row->$key!==null){if((string)$row->$key!==(string)$value)throw new \RuntimeException('LINE_ARCHIVE_IMMUTABLE');}else$update[$key]=$value;}
            if($update)DB::table('ppb_manuscript_versions')->where('id',$version)->update($update);
        });}catch(\Throwable $e){$this->unavailable();}
    }
    public function attachAdjusted(int $version,string $text): void {$this->attach($version,['adjusted_text'=>$text]);}
    public function attachRender(int $version,string $html): void {$this->attach($version,['render_html'=>$html]);}
    public function attachPublished(int $version,string $html,WpId $wp): void
    {
        if($wp->kind!=='post')throw new \InvalidArgumentException('POST_ID_REQUIRED');
        if (!app(LongTextFormatter::class)->validPublishedContent($html)) $this->unavailable();
        $row=DB::table('ppb_manuscript_versions')->where('id',$version)->sole();
        $this->attach($version,['published_html'=>$html,'published_wp_id'=>$wp->id,'published_at'=>$row->published_at??now()->toDateTimeString()]);
    }
    public function republish(int $assignment): ?object
    {
        $old=$this->latest('assignment',$assignment);if(!$old)return null;
        $meta=[];foreach(['raw_file_path','raw_file_sha256','raw_file_ext','raw_file_name','raw_file_bytes']as$key)$meta[$key]=$old->$key;
        return $this->record('assignment',$assignment,(int)$old->analyst_id,$old->kind,'republish',$old->raw_text,(string)\Illuminate\Support\Str::uuid(),$old->raw_file_path?$meta:null);
    }
}
