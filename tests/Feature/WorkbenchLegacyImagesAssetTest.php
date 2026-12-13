<?php
namespace Tests\Feature;
use PHPUnit\Framework\TestCase;
/** Old-site workbench navbar images (dashboard.tpl:723,730). Bytes must equal the old site's public files. */
class WorkbenchLegacyImagesAssetTest extends TestCase
{
    private const FILES=[
        'LOGO3.png'=>['bc68c840b662e7826398cc3b6dc2b6e09d0f6cb3c78dcb22b6586d0880c39c73',123048,[512,512]],
        'user.png'=>['d14ae1ddc024bb47026b2ee4d165b3e4ccb0f9dc40cf8061e8bc8af1b02e2227',1440,[30,30]],
    ];
    public function test_navbar_images_are_the_old_site_originals():void
    {
        foreach(self::FILES as $name=>[$sha,$size,$dim]){
            $path=dirname(__DIR__,2).'/public/Public/ui/images/'.$name;
            self::assertFileExists($path);
            self::assertSame($sha,hash_file('sha256',$path),$name);
            self::assertSame($size,filesize($path),$name);
            self::assertSame($dim,array_slice(getimagesize($path),0,2),$name);
        }
    }
}
