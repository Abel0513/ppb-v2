<?php
namespace App\Services\Ppb\Labor;

use setasign\Fpdi\Fpdi;

/** Import the supplied page intact. Only the transparent signature rectangle is added. */
class LaborPdf
{
    public const SHA = 'ebdf2c96ca18a0b8e2a343ede8fb3f8f4a5854a10db63cb1d0d7e188e908a7bd';
    public const X = 132.0;
    public const Y = 181.0;
    public const WIDTH = 42.0;
    public const HEIGHT = 14.0;

    public function template(): string
    {
        $bytes = file_get_contents(resource_path('ppb/private/labor-reward-template.pdf'));
        if (!is_string($bytes) || !hash_equals(self::SHA, hash('sha256', $bytes))) throw new \RuntimeException('LABOR_TEMPLATE_INVALID');
        return $bytes;
    }

    /** The imported page remains the background; only saved personal data is overlaid. */
    public function withDefaults(array $snapshot): string
    {
        if (!$snapshot['has_profile'] && !isset($snapshot['settlement'])) {
            // The supplied blank has a preprinted domestic tick. Unknown is not domestic.
            $pdf=new Fpdi('P','mm'); $pdf->SetAutoPageBreak(false); $pdf->SetMargins(0,0,0);
            $pdf->setSourceFile(resource_path('ppb/private/labor-reward-template.pdf'));
            $page=$pdf->importPage(1); $size=$pdf->getTemplateSize($page);
            $pdf->AddPage($size['orientation'],[$size['width'],$size['height']]); $pdf->useTemplate($page);
            $pdf->SetFillColor(255,255,255); $pdf->Rect(56.2,36.6,3.5,3.5,'DF');
            return $pdf->Output('S');
        }
        $disk=\Illuminate\Support\Facades\Storage::disk('labor_private');
        $dir=$disk->path('mpdf');
        if (!is_dir($dir) && !mkdir($dir,0700,true) && !is_dir($dir)) throw new \RuntimeException('LABOR_PDF_TEMP');
        $pdf=new \Mpdf\Mpdf(['mode'=>'zh-TW','format'=>[210.015,297.011],'margin_left'=>0,'margin_right'=>0,'margin_top'=>0,'margin_bottom'=>0,
            'default_font'=>'sun-exta','tempDir'=>$dir]);
        $pdf->setSourceFile(resource_path('ppb/private/labor-reward-template.pdf'));
        $tpl=$pdf->importPage(1);
        $sheets=$snapshot['settlement']['pages']??[null];
        foreach($sheets as $i=>$sheet) {
        if($i>0) $pdf->AddPage();
        $pdf->useTemplate($tpl,0,0,210.015,297.011);
        if($sheet!==null) $this->financial($pdf,$snapshot['settlement']['service_date'],$sheet);
        $f=$snapshot['fields'];
        // Rectangles measured from the supplied one-page PDF (mm, top-left origin).
        foreach (['name'=>[42,46,52,8],'phone'=>[42,56,52,8],'identity_number'=>[142,46,56,16],
            'registered_address'=>[42,66,154,10],'mailing_address'=>[61,79,135,10],
            'account'=>[25,170,172,4]] as $key=>[$x,$y,$w,$h]) {
            if (($f[$key]??'')==='') continue;
            $text=htmlspecialchars($f[$key],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
            $pdf->WriteFixedPosHTML('<div style="font-family:sun-exta;font-size:10pt;line-height:1.1">'.$text.'</div>',$x,$y,$w,$h,'auto');
        }
        // Clear the template's preprinted nationality tick; never infer nationality.
        $pdf->SetDrawColor(0,0,0); $pdf->SetFillColor(255,255,255);
        foreach (['domestic'=>56.2,'foreign_183'=>81.6,'foreign_under_183'=>143.1] as $value=>$x) {
            $pdf->Rect($x,36.6,3.5,3.5,'DF');
            if (($f['nationality']??'')===$value) $this->check($pdf,$x,36.6);
        }
        foreach (['bank'=>37.8,'cash'=>104.8] as $value=>$x) {
            if (($f['payment_method']??'')===$value) $this->check($pdf,$x,151.2);
        }
        foreach (['front'=>[12,226,89,56],'back'=>[104,226,95,56]] as $side=>[$x,$y,$w,$h]) {
            if (!isset($snapshot['images'][$side])) continue;
            $size=getimagesizefromstring($snapshot['images'][$side]);
            $scale=min($w/$size[0],$h/$size[1]); $iw=$size[0]*$scale; $ih=$size[1]*$scale;
            $pdf->imageVars[$side]=$snapshot['images'][$side];
            $pdf->Image('var:'.$side,$x+($w-$iw)/2,$y+($h-$ih)/2,$iw,$ih);
        }
        }
        return $pdf->Output('','S');
    }
    private function financial(\Mpdf\Mpdf $pdf,string $date,array $sheet): void
    {
        // Measured from supplied template: date at pt(463,74), amounts at y=386pt.
        // Source highlight: RGB(255,255,0), pt y=71.996..88.940.
        // Source label baseline: 84.36pt; 26.57mm aligns this 9pt font to it.
        $pdf->SetFillColor(255,255,0);
        $pdf->Rect(160,25.4,37.35,5.98,'F');
        $pdf->WriteFixedPosHTML('<div style="font-family:sun-exta;font-size:9pt">'.$date.'</div>',162,26.57,36,6,'auto');
        $pdf->SetFillColor(255,255,255);
        foreach(['gross'=>[36,64],'salary_tax'=>[66,97],'business_tax'=>[99,130],'health'=>[133,169],'net'=>[172,199]] as $key=>[$left,$right]) {
            $pdf->Rect($left,135.8,$right-$left,6.3,'F');
            $pdf->WriteFixedPosHTML('<div style="font-size:12pt;text-align:center">'.number_format($sheet[$key]).'</div>',$left,135.8,$right-$left,7,'auto');
        }
    }

    private function check(\Mpdf\Mpdf $pdf,float $x,float $y): void
    {
        $pdf->SetLineWidth(.4); $pdf->Line($x+.5,$y+1.7,$x+1.4,$y+2.8); $pdf->Line($x+1.4,$y+2.8,$x+3,$y+.5);
    }

    public function sign(string $template, string $png): string
    {
        $pdf = new Fpdi('P', 'mm');
        $pdf->SetAutoPageBreak(false); $pdf->SetMargins(0, 0, 0);
        $count = $pdf->setSourceFile($template);
        if ($count < 1) throw new \RuntimeException('LABOR_TEMPLATE_PAGES');
        for($i=1;$i<=$count;$i++) {
        $page = $pdf->importPage($i); $size = $pdf->getTemplateSize($page);
        $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
        $pdf->useTemplate($page);
        $pdf->Image($png, self::X, self::Y, self::WIDTH, self::HEIGHT, 'PNG');
        }
        return $pdf->Output('S');
    }
}
