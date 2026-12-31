<?php
namespace App\Services\Ppb\Labor;

use Illuminate\Support\Facades\{Crypt,DB,Schema,Storage};

/** Shared field and image defaults for analyst and staff PDFs. */
final class LaborReportDefaults
{
    public const LABELS=['name'=>'姓名','phone'=>'聯絡電話','identity_number'=>'身分證','registered_address'=>'戶籍地址',
        'mailing_address'=>'通訊地址','account'=>'帳戶','payment_method'=>'支領方式','nationality'=>'國籍','front'=>'身分證圖片正面','back'=>'身分證圖片反面'];

    public function capture(int $analyst): array
    {
        return $this->snapshot(LaborProfile::Analyst, $analyst);
    }

    public function captureStaff(int $staff, string $name): array
    {
        return $this->snapshot(LaborProfile::Staff, $staff, $name);
    }

    private function snapshot(LaborProfile $profile, int $id, string $fallbackName = ''): array
    {
        $row = Schema::hasTable($profile->table()) ? $profile->details($id) : null;
        $saved=$row?json_decode(Crypt::decryptString($row->details_encrypted),true,512,JSON_THROW_ON_ERROR):[];
        $fields=[]; $images=[]; $disk=Storage::disk('labor_private');
        foreach (self::LABELS as $key=>$label) {
            if (in_array($key,['front','back'],true)) {
                $path=$row?->{$key.'_path'};
                if ($path && $disk->exists($path)) {
                    $bytes=$disk->get($path); $size=getimagesizefromstring($bytes);
                    if (!$size || !in_array($size['mime'],['image/png','image/jpeg'],true)) throw new \RuntimeException('LABOR_PROFILE_IMAGE_INVALID');
                    $images[$key]=$bytes;
                }
                continue;
            }
            $value=is_string($saved[$key]??null)?trim($saved[$key]):'';
            if ($key === 'name' && $value === '') $value = $fallbackName;
            if ($key==='payment_method' && !in_array($value,['bank','cash'],true)) $value='';
            if ($key==='nationality' && !in_array($value,['domestic','foreign_183','foreign_under_183'],true)) $value='';
            $fields[$key]=$value;
        }
        $missing = self::missing($fields, $images);
        return compact('fields','images','missing')+['has_profile'=>(bool)$row];
    }

    public static function missing(array $fields, array $images): array
    {
        $missing = [];
        foreach (self::LABELS as $key => $label) {
            if ($key === 'account' && ($fields['payment_method'] ?? '') !== 'bank') continue;
            if (!isset($images[$key]) && trim($fields[$key] ?? '') === '') $missing[] = $label;
        }
        return $missing;
    }
}
