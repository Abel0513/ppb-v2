<?php
namespace App\Support\Ppb;
final class MaskedLineId
{
    public static function mask(string $id):string{return mb_strlen($id)<12?'••••':mb_substr($id,0,4).'…'.mb_substr($id,-4);}
    public static function redact(?string $text):string{return preg_replace_callback('/U[0-9a-f]{32}/',fn($m)=>self::mask($m[0]),(string)$text);}
}
