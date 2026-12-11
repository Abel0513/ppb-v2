<?php
namespace Tests\Feature;
use PHPUnit\Framework\TestCase;
class PublicAnalystBannerAssetTest extends TestCase
{
    public function test_committed_banner_is_the_owner_verified_original_jpeg():void
    {
        $path=dirname(__DIR__,2).'/public/Public/ui/images/analyst_performance.jpg';
        self::assertFileExists($path,'Original banner must be committed; a test fixture or missing-file guard is not delivery.');
        self::assertSame('a6e148455d408f79c29b594ffc9c8cbbee92f7b950f331f33db9f212418f685e',hash_file('sha256',$path));
        $image=getimagesize($path);self::assertIsArray($image);self::assertSame(1700,$image[0]);self::assertSame(307,$image[1]);self::assertSame('image/jpeg',$image['mime']);
    }
}
