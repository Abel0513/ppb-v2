<?php
namespace Tests\Feature;

use App\Services\Ppb\Labor\{LaborPdf,LaborSettlement,LaborSignature};
use Illuminate\Support\Facades\{Http,Storage};
use setasign\Fpdi\PdfParser\{PdfParser,StreamReader};
use setasign\Fpdi\PdfReader\PdfReader;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class LaborPdfDateLayoutTest extends TestCase
{
    private function reader(string $path): PdfReader
    {
        return new PdfReader(new PdfParser(StreamReader::createByFile($path)));
    }
    private function report(): string
    {
        Storage::fake('labor_private');Http::preventStrayRequests();Http::fake();
        $pdf=app(LaborPdf::class);$pdf->template();
        $bytes=$pdf->withDefaults(['has_profile'=>false,'fields'=>[],'images'=>[],
            'settlement'=>app(LaborSettlement::class)->build('2026-11',45000)]);
        Storage::disk('labor_private')->put('date.pdf',$bytes);
        return Storage::disk('labor_private')->path('date.pdf');
    }
    public function test_every_page_date_has_the_source_label_baseline_and_unchanged_date_text(): void
    {
        $path=$this->report();
        $source=$this->reader(resource_path('ppb/private/labor-reward-template.pdf'))->getPage(1)->getContentStream();
        // Read the original label's PDF text matrix, not a duplicated new-layout constant.
        self::assertSame(1,preg_match('/384\.79\s+([\d.]+)\s+Tm/',$source,$label));
        $reader=$this->reader($path);self::assertSame(3,$reader->getPageCount());
        for($i=1;$i<=3;$i++) {
            self::assertSame(1,preg_match('/BT\s+459\.213\s+([\d.]+)\s+Td/',$reader->getPage($i)->getContentStream(),$date));
            self::assertEqualsWithDelta((float)$label[1],(float)$date[1],.01,'date baseline must match source label on page '.$i);
        }
        $p=new Process(['pdftotext','-raw',$path,'-']);$p->mustRun();
        self::assertSame(3,substr_count($p->getOutput(),'2026 年 11 月 1 日'));Http::assertNothingSent();
    }
    public function test_yellow_covers_the_old_date_on_every_page_and_survives_signing(): void
    {
        $path=$this->report();$disk=Storage::disk('labor_private');
        $disk->put('signature.png',app(LaborSignature::class)->png([[[50,150],[150,60],[100,230],[250,100],[370,190],[530,80],[700,170]]]));
        $disk->put('signed.pdf',app(LaborPdf::class)->sign($path,$disk->path('signature.png')));
        foreach(['date','signed'] as $name)(new Process(['pdftoppm','-scale-to','1600','-png',$disk->path($name.'.pdf'),$disk->path($name)]))->mustRun();
        for($i=1;$i<=3;$i++) {
            $plain=imagecreatefrompng($disk->path('date-'.$i.'.png'));$signed=imagecreatefrompng($disk->path('signed-'.$i.'.png'));
            $w=imagesx($plain);$h=imagesy($plain);
            // Test both unsigned and signed output; FPDI may round placement by 0.001pt,
            // so compare text geometry below instead of requiring identical antialias pixels.
            foreach([$plain,$signed] as $image) {
                foreach([26.0,31.0] as $y)foreach([150.0,159.5,160.1,165.0,180.0,196.8] as $x) {
                    $rgb=imagecolorsforindex($image,imagecolorat($image,(int)($x/210.015*$w),(int)($y/297.011*$h)));
                    self::assertGreaterThan(245,$rgb['red']);self::assertGreaterThan(245,$rgb['green']);self::assertLessThan(10,$rgb['blue']);
                }
                // Beyond the new text, the original 月 must be completely covered.
                for($x=192.0;$x<197.0;$x+=.5)for($y=26.5;$y<30.8;$y+=.5) {
                    $rgb=imagecolorsforindex($image,imagecolorat($image,(int)($x/210.015*$w),(int)($y/297.011*$h)));
                    self::assertSame([255,255,0],[$rgb['red'],$rgb['green'],$rgb['blue']],'old 月 must be covered');
                }
            }
            imagedestroy($plain);imagedestroy($signed);
        }
        $geometry=[];
        foreach(['date','signed'] as $name) {
            $p=new Process(['pdftotext','-bbox',$disk->path($name.'.pdf'),'-']);$p->mustRun();
            $xml=new \DOMDocument;$xml->loadXML($p->getOutput(),LIBXML_NONET);$words=[];
            foreach($xml->getElementsByTagName('word') as $word)if(in_array($word->textContent,['2026','勞務期間：'],true)) {
                $words[]=array_map(fn($key)=>(float)$word->getAttribute($key),['xMin','xMax','yMin','yMax']);
            }
            $geometry[]=$words;
        }
        self::assertCount(6,$geometry[0]);self::assertCount(6,$geometry[1]);
        foreach($geometry[0] as $i=>$word)foreach($word as $j=>$value)self::assertEqualsWithDelta($value,$geometry[1][$i][$j],.01,'signing must preserve date and label geometry');
        Http::assertNothingSent();
    }
}

