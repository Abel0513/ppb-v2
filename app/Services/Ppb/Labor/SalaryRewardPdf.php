<?php
namespace App\Services\Ppb\Labor;

class SalaryRewardPdf
{
    public function render(array $data): string
    {
        // LaborRewardPdfController:863–885. Built-in mPDF Sun-ExtA is the source PDF's CJK font.
        $dir=storage_path('app/private/labor/mpdf');
        if (!is_dir($dir) && !mkdir($dir,0700,true) && !is_dir($dir)) throw new \RuntimeException('SALARY_PDF_TEMP');
        $max=max(array_map(fn($s)=>count($s['columns']),$data['sections']));
        $pdf=new \Mpdf\Mpdf(['mode'=>'zh-TW','format'=>'A4','orientation'=>$max>=7?'L':'P',
            'margin_left'=>10,'margin_right'=>10,'margin_top'=>10,'margin_bottom'=>12,
            'autoScriptToLang'=>true,'autoLangToFont'=>true,'tempDir'=>$dir]);
        $pdf->SetTitle($data['analyst_name'].'-'.$data['salary_month'].'-勞務報酬');
        $pdf->SetAuthor($data['company_name']); $pdf->SetDisplayMode('fullwidth');
        $pdf->WriteHTML(app(SalaryRewardTemplate::class)->render($data));
        return $pdf->Output('','S');
    }
}
