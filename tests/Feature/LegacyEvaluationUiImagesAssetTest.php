<?php
namespace Tests\Feature;
use PHPUnit\Framework\TestCase;
/** Old-site static images for the single analyst evaluation page (spec §2-f). Bytes must equal the old site's public files. */
class LegacyEvaluationUiImagesAssetTest extends TestCase
{
    private const FILES=[
        'rank_a.png'=>'a1136258b6a3c083bccfb35d2deab9a69b18f870ac92e98b119f6617db956654',
        'rank_b.png'=>'936533474924b9f7999c5ab1aa9e9965dbf4d427de8ac324b3385b7457ccd127',
        'rank_c.png'=>'dcf18c04ad04d2ed12c7a4932a9e02452eb27d23b381cb18dab254062ad4d363',
        'rank_s.png'=>'cc3ff3219b9c9c2553cd9102837e8225f5dde7bb512b7cde99ffcbea1c720c8a',
    ];
    public function test_rank_badges_are_the_old_site_originals():void
    {
        foreach(self::FILES as $name=>$sha){
            $path=dirname(__DIR__,2).'/public/Public/ui/images/'.$name;
            self::assertFileExists($path);
            self::assertSame($sha,hash_file('sha256',$path),$name);
        }
    }
    public function test_avatar_files_are_real_images_named_by_analyst():void
    {
        $dir=dirname(__DIR__,2).'/public/Public/ui/images/';
        foreach(['鬍子哥','羅蘋哥','子乃花','哆啦','BONBON','Rooney'] as $name){
            $path=$dir.$name.'.png';
            self::assertFileExists($path,$name);
            self::assertIsArray(getimagesize($path),$name);
        }
        // Old site itself has no file for these names; none must be invented.
        foreach(['運彩卡特球','阿WI','元','阿國','大青','超小咖','班長'] as $name)self::assertFileDoesNotExist($dir.$name.'.png',$name);
    }
}
