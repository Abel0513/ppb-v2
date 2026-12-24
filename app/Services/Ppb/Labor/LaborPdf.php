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

    public function sign(string $template, string $png): string
    {
        $pdf = new Fpdi('P', 'mm');
        $pdf->SetAutoPageBreak(false); $pdf->SetMargins(0, 0, 0);
        $count = $pdf->setSourceFile($template);
        if ($count !== 1) throw new \RuntimeException('LABOR_TEMPLATE_PAGES');
        $page = $pdf->importPage(1); $size = $pdf->getTemplateSize($page);
        $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
        $pdf->useTemplate($page);
        $pdf->Image($png, self::X, self::Y, self::WIDTH, self::HEIGHT, 'PNG');
        return $pdf->Output('S');
    }
}
