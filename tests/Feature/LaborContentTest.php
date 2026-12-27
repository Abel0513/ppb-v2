<?php
namespace Tests\Feature;

use App\Services\Ppb\Labor\{LaborContent,LaborSettlement};
use Tests\TestCase;

class LaborContentTest extends TestCase
{
    private function snapshot(): array
    {
        config(['app.key'=>'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=']);
        return ['fields'=>['name'=>'元','phone'=>'','identity_number'=>'','registered_address'=>'','mailing_address'=>'','account'=>'','nationality'=>'domestic','payment_method'=>'bank'],
            'images'=>[],'settlement'=>app(LaborSettlement::class)->build('2026-11',3333),'missing'=>[],'has_profile'=>true];
    }
    private function png(int $red): string
    {
        $im=imagecreatetruecolor(20,20);imagefill($im,0,0,imagecolorallocate($im,$red,20,20));ob_start();imagepng($im);$png=ob_get_clean();imagedestroy($im);return $png;
    }
    public function test_compares_only_printed_semantics_and_encrypts_private_fields(): void
    {
        $s=$this->snapshot();$content=app(LaborContent::class);$sealed=$content->seal($s);$other=$s;
        $other['missing']=['國籍'];$other['has_profile']=false;$other['revision']=99;$other['filename']='different.pdf';$other['generated_at']='2099-01-01';
        $other['settlement']['sheet_limit']=20000; // Same sheets and actual printed amounts.
        self::assertTrue($content->matches($sealed,$other));self::assertStringNotContainsString('元',$sealed);self::assertNotSame($sealed,$content->seal($s));self::assertTrue($content->matches($sealed,$s));
        foreach(array_keys($s['fields']) as $key){$changed=$s;$changed['fields'][$key].='changed';self::assertFalse($content->matches($sealed,$changed),$key);}
        $changed=$s;$changed['settlement']=app(LaborSettlement::class)->build('2026-11',3334);self::assertFalse($content->matches($sealed,$changed));
        $changed=$s;$changed['settlement']=app(LaborSettlement::class)->build('2026-12',3333);self::assertFalse($content->matches($sealed,$changed));
        $changed=$s;$changed['settlement']['pages'][0]['health']=1;self::assertFalse($content->matches($sealed,$changed));
    }
    public function test_images_compare_pixels_and_distinguish_front_from_back(): void
    {
        $s=$this->snapshot();$s['images']=['front'=>$this->png(100),'back'=>$this->png(150)];$content=app(LaborContent::class);$sealed=$content->seal($s);
        // Append harmless bytes after IEND: different file bytes, same decoded image.
        $same=$s;$same['images']['front'].='upload metadata';self::assertNotSame($s['images']['front'],$same['images']['front']);self::assertTrue($content->matches($sealed,$same));
        $changed=$s;$changed['images']['front']=$s['images']['back'];$changed['images']['back']=$s['images']['front'];self::assertFalse($content->matches($sealed,$changed));
        $changed=$s;unset($changed['images']['back']);self::assertFalse($content->matches($sealed,$changed));
    }
}
