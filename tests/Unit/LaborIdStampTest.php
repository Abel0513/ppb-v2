<?php

namespace Tests\Unit;

use App\Services\Ppb\Labor\LaborIdStamp;
use App\Services\Ppb\Labor\LaborImageOrientation;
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
            $minX=$w; $minY=$h; $maxX=0; $maxY=0; $red=0; $solid=0;
            for ($y=0;$y<$h;$y++) for ($x=0;$x<$w;$x++) {
                $pixel=imagecolorat($result,$x,$y);
                if ($pixel===imagecolorat($source,$x,$y)) continue;
                $minX=min($x,$minX); $minY=min($y,$minY);
                $maxX=max($x,$maxX); $maxY=max($y,$maxY);
                if (($pixel>>16)>210 && ($pixel&255)>=110 && ($pixel&255)<=180) {
                    $red++;
                    if (($pixel&255)<=120) $solid++;
                }
            }
            self::assertGreaterThan(40,$red);
            // On white, 55% red leaves about 115 blue. Small stamps have antialiased edges only.
            if ($w===960) self::assertGreaterThan(40,$solid);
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

    private function jpegWithExif(string $jpeg, string $tiff): string
    {
        // An unrelated APP1 and a padded marker precede the actual EXIF segment.
        $exif="Exif\0\0".$tiff;
        return substr($jpeg,0,2)."\xff\xe1\0\x05xmp\xff\xff\xe1".pack('n',strlen($exif)+2).$exif.substr($jpeg,2);
    }

    public function test_pure_php_reader_rotates_both_byte_orders_before_stamping(): void
    {
        // Blue corner makes clockwise, counterclockwise and 180° distinguishable.
        $source=imagecreatetruecolor(600,960);
        imagefilledrectangle($source,0,0,70,70,0x0000ff);
        ob_start();
        imagejpeg($source,null,95);
        $jpeg=ob_get_clean();
        foreach ([6=>[960,600,930,30],3=>[600,960,570,930],8=>[960,600,30,570]] as $value=>[$w,$h,$x,$y]) {
            foreach (['II','MM'] as $order) {
                // IFD0 offset 12; Orientation is the second entry.
                $little=$order==='II';
                $tiff=$order.pack($little?'vV':'nN',42,12)."pad!"
                    .pack($little?'v':'n',2).str_repeat("\0",12)
                    .pack($little?'vvVvvV':'nnNnnN',0x0112,3,1,$value,0,0);
                $bytes=$this->jpegWithExif($jpeg,$tiff);
                self::assertSame($value,LaborImageOrientation::read($bytes));
                $file=UploadedFile::fake()->createWithContent('photo.jpg',$bytes);
                $out=(new LaborIdStamp)->render($file,'front');
                self::assertSame([$w,$h,IMAGETYPE_JPEG],array_slice(getimagesizefromstring($out),0,3));
                self::assertGreaterThan(200,imagecolorat(imagecreatefromstring($out),$x,$y)&255);
                self::assertStringNotContainsString("Exif\0\0",$out);
            }
        }
    }

    public function test_missing_or_malformed_orientation_defaults_to_one(): void
    {
        $jpeg=UploadedFile::fake()->image('card.jpg',360,240)->getContent();
        $header="II".pack('vVv',42,8,1);
        foreach (['',$jpeg,"\xff\xd8\xff\xe1\xff\xff","\xff\xd8\xff","\xff\xd8\xff\xe1\0\0"] as $bytes) {
            self::assertSame(1,LaborImageOrientation::read($bytes));
        }
        foreach (['bad','MM'.pack('nN',42,0xffffffff),$header,
            $header.pack('vvVV',274,3,1,9),$header.pack('vvVV',274,4,1,6),
            $header.pack('vvVV',274,3,2,6)] as $tiff) {
            self::assertSame(1,LaborImageOrientation::read($this->jpegWithExif($jpeg,$tiff)));
        }
        $file=UploadedFile::fake()->createWithContent('card.jpg',$this->jpegWithExif($jpeg,$header));
        self::assertSame([360,240],array_slice(getimagesizefromstring((new LaborIdStamp)->render($file,'front')),0,2));
    }
}
