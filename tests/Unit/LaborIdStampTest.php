<?php

namespace Tests\Unit;

use App\Services\Ppb\Labor\LaborIdStamp;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

final class LaborIdStampTest extends TestCase
{
    public function test_all_changed_pixels_stay_inside_the_lower_right_safe_zone(): void
    {
        foreach ([[960,600,'front',.68,.82],[960,600,'back',.68,.85],[500,900,'front',.78,.91],[950,370,'back',.78,.91]] as [$w,$h,$side,$left,$top]) {
            // Synthetic card: shaded protected text blocks, no real identity information.
            $source = imagecreatetruecolor($w,$h);
            imagefill($source,0,0,0xffffff);
            imagefilledrectangle($source,0,0,(int)($w*.65),$h-1,0xcccccc);
            imagefilledrectangle($source,0,0,$w-1,(int)($h*.8),0xeeeeee);
            ob_start();
            imagepng($source);
            $original = ob_get_clean();
            $file = UploadedFile::fake()->createWithContent('card.png',$original);
            $bytes = (new LaborIdStamp)->render($file,$side);
            $result = imagecreatefromstring($bytes);
            self::assertSame([$w,$h],[imagesx($result),imagesy($result)]);
            self::assertNotSame(hash('sha256',$original),hash('sha256',$bytes));
            $minX=$w; $minY=$h; $maxX=0; $maxY=0; $red=0;
            for ($y=0;$y<$h;$y++) for ($x=0;$x<$w;$x++) {
                $pixel=imagecolorat($result,$x,$y);
                if ($pixel===imagecolorat($source,$x,$y)) continue;
                $minX=min($x,$minX); $minY=min($y,$minY);
                $maxX=max($x,$maxX); $maxY=max($y,$maxY);
                if (($pixel>>16)>210 && ($pixel&255)>=140 && ($pixel&255)<=180) $red++;
            }
            self::assertGreaterThan(40,$red);
            self::assertGreaterThanOrEqual((int)($w*$left),$minX);
            self::assertGreaterThanOrEqual((int)($h*$top),$minY);
            self::assertLessThan($w-1,$maxX);
            self::assertLessThan($h-1,$maxY);
        }
    }

    public function test_png_exif_is_corrected_before_placing_the_stamp(): void
    {
        $png=UploadedFile::fake()->image('photo.png',600,960)->getContent();
        $chunk='eXIfII'.pack('vVvvvVVV',42,8,1,274,3,1,8,0);
        $bytes=substr($png,0,33).pack('N',strlen($chunk)-4).$chunk.pack('N',crc32($chunk)).substr($png,33);
        $file=UploadedFile::fake()->createWithContent('photo.png',$bytes);
        $out=(new LaborIdStamp)->render($file,'back');
        self::assertSame([960,600,IMAGETYPE_PNG],array_slice(getimagesizefromstring($out),0,3));
    }

    public function test_portrait_jpeg_is_oriented_before_stamping_and_metadata_is_removed(): void
    {
        $jpeg=UploadedFile::fake()->image('photo.jpg',600,960)->getContent();
        $exif="Exif\0\0II".pack('vVvvvVVV',42,8,1,274,3,1,6,0);
        $bytes=substr($jpeg,0,2)."\xff\xe1".pack('n',strlen($exif)+2).$exif.substr($jpeg,2);
        $file=UploadedFile::fake()->createWithContent('photo.jpg',$bytes);
        $out=(new LaborIdStamp)->render($file,'front');
        self::assertSame([960,600,IMAGETYPE_JPEG],array_slice(getimagesizefromstring($out),0,3));
        self::assertStringNotContainsString("Exif\0\0",$out);
    }
}
