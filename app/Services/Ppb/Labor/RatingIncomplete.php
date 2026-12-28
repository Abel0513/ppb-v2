<?php

namespace App\Services\Ppb\Labor;

use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class RatingIncomplete extends HttpException
{
    public const MESSAGE = '本月評級尚未更新（請先到分析師評級頁按「更新當月評級」），分析師報酬單暫不可發送';

    public function __construct()
    {
        parent::__construct(422, self::MESSAGE);
    }

    public function render(Request $request)
    {
        return $request->expectsJson()
            ? response()->json(['message' => self::MESSAGE], 422)
            : back()->with('status', self::MESSAGE);
    }
}
