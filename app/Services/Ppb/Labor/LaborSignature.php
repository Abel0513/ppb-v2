<?php
namespace App\Services\Ppb\Labor;

use Illuminate\Validation\ValidationException;

/** Bounded pen coordinates -> a black, transparent PNG. No GD, uploaded images, fonts or external renderer. */
final class LaborSignature
{
    public const WIDTH = 900;
    public const HEIGHT = 300;

    public function png(array $strokes): string
    {
        $fail = static fn () => throw ValidationException::withMessages(['strokes'=>'請在簽名區手寫簽名後再送出。']);
        if (!$strokes || count($strokes)>64 || !array_is_list($strokes)) $fail();
        $rows = array_fill(0, self::HEIGHT, str_repeat("\0", self::WIDTH * 4));
        $points = 0; $length = 0; $minX = self::WIDTH; $maxX = 0; $minY = self::HEIGHT; $maxY = 0;
        foreach ($strokes as $stroke) {
            if (!is_array($stroke) || !array_is_list($stroke) || count($stroke)<2) $fail();
            $previous = null;
            foreach ($stroke as $point) {
                if (++$points>3000 || !is_array($point) || array_keys($point)!==[0,1]
                    || !is_int($point[0]) || !is_int($point[1]) || $point[0]<0 || $point[0]>=self::WIDTH || $point[1]<0 || $point[1]>=self::HEIGHT) $fail();
                [$x,$y] = $point; $minX=min($minX,$x); $maxX=max($maxX,$x); $minY=min($minY,$y); $maxY=max($maxY,$y);
                if ($previous !== null) {
                    [$a,$b] = $previous; $steps=max(abs($x-$a),abs($y-$b),1); $length += $steps;
                    if ($length>40000) $fail();
                    for ($i=0;$i<=$steps;$i++) {
                        $px=(int)round($a+($x-$a)*$i/$steps); $py=(int)round($b+($y-$b)*$i/$steps);
                        for ($dy=-1;$dy<=1;$dy++) for ($dx=-1;$dx<=1;$dx++) {
                            $nx=$px+$dx; $ny=$py+$dy;
                            if ($nx>=0 && $nx<self::WIDTH && $ny>=0 && $ny<self::HEIGHT) $rows[$ny][$nx*4+3]="\xff";
                        }
                    }
                }
                $previous=$point;
            }
        }
        if ($length<30 || max($maxX-$minX,$maxY-$minY)<15) $fail();
        $chunk = static fn ($type,$data) => pack('N',strlen($data)).$type.$data.pack('N',crc32($type.$data));
        return "\x89PNG\r\n\x1a\n".$chunk('IHDR',pack('NNCCCCC',self::WIDTH,self::HEIGHT,8,6,0,0,0))
            .$chunk('IDAT',gzcompress("\0".implode("\0",$rows),6)).$chunk('IEND','');
    }
}
