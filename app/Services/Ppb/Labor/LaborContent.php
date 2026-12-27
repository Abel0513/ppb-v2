<?php
namespace App\Services\Ppb\Labor;

use Illuminate\Support\Facades\Crypt;

/** Semantic content used by LaborPdf::withDefaults, never generated PDF bytes or file metadata. */
final class LaborContent
{
    public function canonical(array $snapshot): array
    {
        $fields=[];
        foreach(['name','phone','identity_number','registered_address','mailing_address','account','nationality','payment_method'] as $key)
            $fields[$key]=(string)($snapshot['fields'][$key]??'');
        $images=[];
        foreach(['front','back'] as $side)$images[$side]=isset($snapshot['images'][$side])?$this->imageContent($snapshot['images'][$side]):null;
        $pages=[];
        foreach($snapshot['settlement']['pages'] as $page){
            $values=[];foreach(['gross','salary_tax','business_tax','health','net'] as $key)$values[$key]=(int)$page[$key];$pages[]=$values;
        }
        return ['version'=>1,'template'=>LaborPdf::SHA,'fields'=>$fields,'images'=>$images,
            'service_date'=>$snapshot['settlement']['service_date'],'pages'=>$pages];
    }
    public function seal(array $snapshot): string
    {
        // Personal data is encrypted just like the analyst labor master, not copied to plain JSON.
        return Crypt::encryptString($this->encode($snapshot));
    }
    public function matches(string $sealed,array $snapshot): bool
    {
        // An unreadable snapshot must fail visibly; it must never be treated as an equal document.
        return hash_equals(Crypt::decryptString($sealed),$this->encode($snapshot));
    }
    private function encode(array $snapshot): string
    {
        return json_encode($this->canonical($snapshot),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    }
    private function imageContent(string $bytes): string
    {
        $image=@imagecreatefromstring($bytes);if($image===false)throw new \RuntimeException('LABOR_CONTENT_IMAGE_INVALID');
        try {
            // Decode to pixels, dropping upload filenames, EXIF and PNG timestamp metadata.
            imagepalettetotruecolor($image);imagesavealpha($image,true);ob_start();
            try {if(!imagepng($image,null,6))throw new \RuntimeException('LABOR_CONTENT_IMAGE_INVALID');$png=ob_get_contents();}
            finally {ob_end_clean();}
            return hash('sha256',$png);
        } finally {imagedestroy($image);}
    }
}
