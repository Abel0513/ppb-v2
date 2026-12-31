<?php

namespace Tests\Unit;

use App\Services\Ppb\Labor\LaborIdStamp;
use App\Services\Ppb\Labor\LaborImageOrientation;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

final class LaborIdStampTest extends TestCase
{
    public function test_card_layout_and_text_heights_after_resampling(): void
    {
        foreach (['front','back'] as $side) {
            $front = $side === 'front';
            // Synthetic blocks only: name, birth/issue dates, lower-right number;
            // family fields, birthplace, address, and barcode on the reverse.
            $protected = $front
                ? [[.08,.48,.40,.62],[.08,.65,.50,.93],[.69,.82,.99,.93]]
                : [[.04,.05,.39,.44],[.04,.46,.98,.54],[.02,.55,.98,.78],[.05,.81,.95,.97]];
            foreach ([[250,157,1200,754],[1440,900,1440,900],[500,900,1200,2160],[950,370,1200,467]] as [$w,$h,$ow,$oh]) {
                $source = imagecreatetruecolor($w,$h);
                imagefill($source,0,0,0xffffff);
                foreach ($protected as [$l,$t,$r,$b]) {
                    imagefilledrectangle($source,(int)($w*$l),(int)($h*$t),(int)($w*$r),(int)($h*$b),0xcccccc);
                }
                ob_start();
                imagepng($source);
                $original = ob_get_clean();
                $file = UploadedFile::fake()->createWithContent('card.png',$original);
                $bytes = (new LaborIdStamp)->render($file,$side);
                $result = imagecreatefromstring($bytes);
                self::assertSame([$ow,$oh],[imagesx($result),imagesy($result)]);
                self::assertLessThanOrEqual(5*1024*1024,strlen($bytes));
                $left=$ow; $top=$oh; $right=0; $bottom=0; $solid=0;
                $reference = imagecreatetruecolor($ow,$oh);
                imagecopyresampled($reference,$source,0,0,0,0,$ow,$oh,$w,$h);
                for ($y=0;$y<$oh;$y++) for ($x=0;$x<$ow;$x++) {
                    $pixel=imagecolorat($result,$x,$y);
                    if ($pixel===imagecolorat($reference,$x,$y)) continue;
                    $left=min($x,$left); $top=min($y,$top);
                    $right=max($x,$right); $bottom=max($y,$bottom);
                    // 70% #D0021B over white.
                    if (abs(($pixel>>16)-222)<4 && abs((($pixel>>8)&255)-78)<4 && abs(($pixel&255)-95)<4) $solid++;
                }
                self::assertGreaterThan(100,$solid);
                self::assertGreaterThanOrEqual($ow*($front?.52:.40),$left);
                self::assertGreaterThanOrEqual($oh*($front?.18:.05),$top);
                self::assertLessThanOrEqual($ow*.98,$right+1);
                self::assertLessThanOrEqual($oh*($front?.66:.45),$bottom+1);
                foreach ($protected as [$l,$t,$r,$b]) {
                    self::assertTrue($right<$l*$ow || $bottom<$t*$oh || $left>=$r*$ow || $top>=$b*$oh);
                }
                $standard = $w===250 || $w===1440;
                self::assertEqualsWithDelta($standard?.42:.34,($right-$left+1)/$ow,.002);
                // Measure actual ink rows, excluding the frame and rounded corners.
                $runs=[];
                for ($y=$top+10;$y<=$bottom-10;$y++) {
                    for ($x=$left+24;$x<=$right-24;$x++) {
                        if (((imagecolorat($result,$x,$y)>>8)&255)>=180) continue;
                        if (!isset($previous) || $previous!==$y-1) $runs[]=0;
                        $runs[count($runs)-1]++;
                        $previous=$y;
                        break;
                    }
                }
                unset($previous);
                self::assertCount(2,$runs);
                self::assertGreaterThanOrEqual($standard?44:30,$runs[0]);
                if ($standard) self::assertGreaterThanOrEqual(30,$runs[1]);
            }
        }
    }

    public function test_noisy_png_is_encoded_under_five_mib_without_shrinking(): void
    {
        // A noisy palette PNG is small on input but expands to true colour in GD.
        $im=imagecreate(2048,1400);
        for ($i=0;$i<256;$i++) imagecolorallocate($im,$i,($i*67)%256,($i*119)%256);
        for ($y=0;$y<1400;$y++) {
            $row=random_bytes(2048);
            for ($x=0;$x<2048;$x++) imagesetpixel($im,$x,$y,ord($row[$x]));
        }
        ob_start();
        imagepng($im);
        $file=UploadedFile::fake()->createWithContent('noise.png',ob_get_clean());
        $out=(new LaborIdStamp)->render($file,'back');
        self::assertLessThanOrEqual(5*1024*1024,strlen($out));
        self::assertSame([2048,1400,IMAGETYPE_JPEG],array_slice(getimagesizefromstring($out),0,3));
    }

    public function test_png_exif_is_corrected_before_placing_the_stamp(): void
    {
        $png=UploadedFile::fake()->image('photo.png',600,960)->getContent();
        $chunk='eXIfII'.pack('vVvvvVVV',42,8,1,274,3,1,8,0);
        $bytes=substr($png,0,33).pack('N',strlen($chunk)-4).$chunk.pack('N',crc32($chunk)).substr($png,33);
        $file=UploadedFile::fake()->createWithContent('photo.png',$bytes);
        $out=(new LaborIdStamp)->render($file,'back');
        self::assertSame([1200,750,IMAGETYPE_PNG],array_slice(getimagesizefromstring($out),0,3));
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
        foreach ([6=>[1200,750,1160,40],3=>[1200,1920,1140,1860],8=>[1200,750,40,710]] as $value=>[$w,$h,$x,$y]) {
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
        self::assertSame([1200,800],array_slice(getimagesizefromstring((new LaborIdStamp)->render($file,'front')),0,2));
    }
}
