<?php
namespace Tests\Feature;

use Symfony\Component\Process\Process;
use Tests\TestCase;

class RobotFaviconTest extends TestCase
{
    private function assertPng(string $bytes,int $size):void
    {
        self::assertGreaterThan(32,strlen($bytes));self::assertSame("\x89PNG\r\n\x1a\n",substr($bytes,0,8));
        $image=getimagesizefromstring($bytes);self::assertIsArray($image);self::assertSame([$size,$size],[$image[0],$image[1]]);self::assertSame('image/png',$image['mime']);
    }
    public function test_all_standalone_heads_include_the_shared_versioned_asset_links():void
    {
        $found=[];
        foreach(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'))) as $file){
            if(!$file->isFile()||!str_ends_with($file->getFilename(),'.blade.php'))continue;
            $text=file_get_contents($file->getPathname());if(!preg_match('/<head\b[^>]*>/i',$text))continue;
            $relative=str_replace(resource_path('views').'/', '',$file->getPathname());
            if(in_array($relative,['ppb/legacy-admin/videos.blade.php','ppb/legacy-admin/analyst-list.blade.php','ppb/line/stats-legacy.blade.php','ppb/legacy-admin/attendance.blade.php','ppb/evaluations/show.blade.php','ppb/rating/index.blade.php','ppb/rating/salary.blade.php','ppb/rating/rating.blade.php'],true)){self::assertStringNotContainsString("@include('ppb.partials.favicon')",$text);continue;}
            $found[]=str_replace(resource_path('views').'/', '',$file->getPathname());
            self::assertSame(1,substr_count($text,"@include('ppb.partials.favicon')"),$file->getFilename());
            self::assertMatchesRegularExpression("~<head\\b[^>]*>.*?@include\\('ppb\\.partials\\.favicon'\\).*?</head>~si",$text);
        }
        sort($found);$expected=['ppb/labor/salary-link.blade.php','ppb/labor/sign.blade.php','ppb/labor/staff-link.blade.php','ppb/deployment-check.blade.php','ppb/layout.blade.php','ppb/line/home.blade.php','ppb/line/logged-out.blade.php','ppb/public/analysts.blade.php','ppb/line/liff.blade.php','ppb/line/portal.blade.php','ppb/login.blade.php','ppb/public-articles.blade.php','ppb/public-overview.blade.php','ppb/public/ranking.blade.php','ppb/public/rotation.blade.php','welcome.blade.php'];sort($expected);self::assertSame($expected,$found);
        $html=view('ppb.partials.favicon')->render();$dom=new \DOMDocument();@$dom->loadHTML($html);$links=$dom->getElementsByTagName('link');self::assertSame(4,$links->length);
        foreach(['favicon.ico'=>['icon','any'],'favicon-16x16.png'=>['icon','16x16'],'favicon-32x32.png'=>['icon','32x32'],'apple-touch-icon.png'=>['apple-touch-icon','180x180']] as $file=>[$rel,$sizes]){
            $match=[];foreach($links as $link)if($link->getAttribute('href')===asset($file).'?v=20261212-robot')$match[]=$link;
            self::assertCount(1,$match);self::assertSame($rel,$match[0]->getAttribute('rel'));self::assertSame($sizes,$match[0]->getAttribute('sizes'));
        }
    }
    public function test_png_magic_dimensions_and_ico_png_frames_are_valid_and_nonempty():void
    {
        foreach(['favicon-16x16.png'=>16,'favicon-32x32.png'=>32,'apple-touch-icon.png'=>180,'icon-192.png'=>192] as $file=>$size)$this->assertPng(file_get_contents(public_path($file)),$size);
        $ico=file_get_contents(public_path('favicon.ico'));self::assertGreaterThan(54,strlen($ico));self::assertSame("\x00\x00\x01\x00\x03\x00",substr($ico,0,6));
        $offset=54;
        foreach([16,32,48] as $i=>$size){
            $entry=unpack('Cwidth/Cheight/Ccolors/Creserved/vplanes/vbits/Vlength/Voffset',substr($ico,6+16*$i,16));
            self::assertSame([$size,$size,1,32],[$entry['width'],$entry['height'],$entry['planes'],$entry['bits']]);self::assertSame($offset,$entry['offset']);
            $png=substr($ico,$entry['offset'],$entry['length']);self::assertSame($entry['length'],strlen($png));$this->assertPng($png,$size);
            if($size!==48)self::assertSame(file_get_contents(public_path('favicon-'.$size.'x'.$size.'.png')),$png);
            $offset+=$entry['length'];
        }
        self::assertSame(strlen($ico),$offset,'No missing/trailing ICO frame data.');
    }
    public function test_actual_static_get_favicon_is_200_nonempty_and_exact_committed_bytes():void
    {
        // Static files bypass Laravel routes in production. Test a real public-root server,
        // rather than introducing an application route solely to make this assertion pass.
        $socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);self::assertIsResource($socket);$address=stream_socket_get_name($socket,false);fclose($socket);
        $server=new Process([PHP_BINARY,'-S',$address,'-t',public_path()],base_path());$server->setTimeout(10);
        try{
            $server->start();self::assertTrue($server->waitUntil(fn($type,$output)=>str_contains($output,'started')));
            $body=file_get_contents('http://'.$address.'/favicon.ico',false,stream_context_create(['http'=>['method'=>'GET','timeout'=>2]]));
            self::assertStringContainsString('200',$http_response_header[0]);self::assertNotFalse($body);self::assertGreaterThan(0,strlen($body));self::assertSame(file_get_contents(public_path('favicon.ico')),$body);
        }finally{$server->stop(1);}
    }
}
