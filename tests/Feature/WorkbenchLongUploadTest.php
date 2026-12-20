<?php
namespace Tests\Feature;

use App\Services\Ppb\Line\ManuscriptArchive;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB,Http,Storage};
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

class WorkbenchLongUploadTest extends TestCase
{
    use LineBusinessFixture;
    private function upload(bool $standalone, UploadedFile $file)
    {
        return $this->postJson('https://v2.csdatw.xyz/liff/longtext'.($standalone?'/standalone':''),[
            'request_id'=>(string)Str::uuid(),'mode'=>'file','file'=>$file,
            ...($standalone?['category'=>117]:['pick_id'=>1,'revision_token'=>$this->token(1)]),
        ]);
    }
    public static function unsupportedFiles():array
    {
        $out=[];foreach([false,true] as $standalone)foreach(['bad.exe','bad.txt.exe','bad.zip','noextension'] as $name)$out[]=[$standalone,$name];return $out;
    }
    #[DataProvider('unsupportedFiles')]
    public function test_unsupported_extension_returns_legacy_400_before_archive_or_writes(bool $standalone,string $name):void
    {
        $this->businessDatabase();$before=$this->businessSnapshot();$archive=\Mockery::mock(ManuscriptArchive::class);$archive->shouldNotReceive('fileMeta');$this->app->instance(ManuscriptArchive::class,$archive);
        $this->upload($standalone,UploadedFile::fake()->createWithContent($name,'unsupported upload'))
            ->assertStatus(400)->assertExactJson(['code'=>400,'msg'=>'只支援 docx / odt / txt / pdf']);
        self::assertSame($before,$this->businessSnapshot());self::assertSame(0,DB::table('ppb_manuscript_versions')->count());self::assertSame(0,DB::table('ppb_standalone_posts')->count());Http::assertNothingSent();
    }
    public static function emptyFiles():array
    {
        $out=[];foreach([false,true] as $standalone)foreach(['zero','blank','docx','odt'] as $type)$out[]=[$standalone,$type];return $out;
    }
    private function emptyFile(string $type):UploadedFile
    {
        if($type==='zero'||$type==='blank')return UploadedFile::fake()->createWithContent('empty.txt',$type==='zero'?'':" \r\n\t ");
        $path=tempnam(sys_get_temp_dir(),'ppb-empty-');
        try{
            $zip=new \ZipArchive;$zip->open($path,\ZipArchive::OVERWRITE);
            if($type==='docx'){$zip->addFromString('[Content_Types].xml','<Types/>');$zip->addFromString('word/document.xml','<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p/></w:body></w:document>');}
            else {$zip->addFromString('mimetype','application/vnd.oasis.opendocument.text');$zip->addFromString('content.xml','<office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0"><office:body><office:text><text:p> </text:p></office:text></office:body></office:document-content>');}
            $zip->close();return UploadedFile::fake()->createWithContent('empty.'.$type,file_get_contents($path));
        }finally{unlink($path);}
    }
    #[DataProvider('emptyFiles')]
    public function test_empty_parsed_file_returns_legacy_500_without_archive_or_writes(bool $standalone,string $type):void
    {
        $this->businessDatabase();$before=$this->businessSnapshot();$archive=\Mockery::mock(ManuscriptArchive::class);$archive->shouldNotReceive('fileMeta');$this->app->instance(ManuscriptArchive::class,$archive);
        $this->upload($standalone,$this->emptyFile($type))->assertStatus(500)->assertExactJson(['code'=>500,'msg'=>'檔案解析失敗']);
        self::assertSame($before,$this->businessSnapshot());self::assertSame(0,DB::table('ppb_manuscript_versions')->count());self::assertSame(0,DB::table('ppb_standalone_posts')->count());Http::assertNothingSent();
    }
    #[DataProvider('entrances')]
    public function test_supported_uppercase_txt_still_archives_and_saves(bool $standalone):void
    {
        $this->businessDatabase();Storage::fake('local');
        $this->upload($standalone,UploadedFile::fake()->createWithContent('analysis.TXT','有效長文內容。'))->assertOk();
        $version=DB::table('ppb_manuscript_versions')->sole();self::assertSame('txt',$version->raw_file_ext);Storage::disk('local')->assertExists($version->raw_file_path);Http::assertNothingSent();
    }
    public static function entrances():array{return [[false],[true]];}
    public function test_both_workbench_file_inputs_keep_the_exact_supported_accept_list():void
    {
        $this->businessDatabase();$html=$this->get('https://v2.csdatw.xyz/analyst')->assertOk()->getContent();
        $dom=new \DOMDocument;@$dom->loadHTML($html);$x=new \DOMXPath($dom);
        foreach(['modal-file-input','lt-file-input'] as $id)self::assertSame('.docx,.odt,.txt,.pdf',$x->query('//input[@id="'.$id.'"]')->item(0)->getAttribute('accept'));
    }

    public function test_html_upload_errors_return_to_form_with_message(): void
    {
        $this->businessDatabase();
        $url='https://v2.csdatw.xyz/liff/longtext';
        foreach ([false,true] as $standalone) {
            $form = $url.($standalone?'?mode=standalone':'');
            $this->from($form)->post($url.($standalone?'/standalone':''), [
                'request_id'=>(string)Str::uuid(),'mode'=>'file','file'=>UploadedFile::fake()->createWithContent('bad.zip','bad'),
                ...($standalone?['category'=>117]:['pick_id'=>1,'revision_token'=>$this->token(1)]),
            ])->assertRedirect($form)->assertSessionHasErrors(['file'=>'檔案格式不支援，請選擇 docx、odt、txt 或 pdf。']);
            $this->from($form)->post($url.($standalone?'/standalone':''), [
                'request_id'=>(string)Str::uuid(),'mode'=>'file','file'=>$this->emptyFile('blank'),
                ...($standalone?['category'=>117]:['pick_id'=>1,'revision_token'=>$this->token(1)]),
            ])->assertRedirect($form)->assertSessionHasErrors('file');
        }
        Http::assertNothingSent();
    }
}
