<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ppb;

use App\Http\Controllers\Controller;
use App\Services\Ppb\PickResultToggle;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** ADM:2113-2140 response envelope: {status, msg, is_win}; shift.tpl toggleWin alerts msg || '更新失敗'. */
class PickResultController extends Controller
{
    public function assignment(int $game, int $assignment, PickResultToggle $toggle): JsonResponse
    {
        // ADM:2118-2121: a missing / zero pick id is 缺少參數.
        if ($game < 1 || $assignment < 1) return self::failure('缺少參數', 422);
        return $this->respond(fn () => $toggle->forAssignment($game, $assignment));
    }

    public function legacy(int $game, int $sourcePick, PickResultToggle $toggle): JsonResponse
    {
        if ($game < 1 || $sourcePick < 1) return self::failure('缺少參數', 422);
        return $this->respond(fn () => $toggle->forLegacyPick($game, $sourcePick));
    }

    public static function failure(string $message, int $status): JsonResponse
    {
        return response()->json(['status' => 0, 'msg' => $message], $status, ['Cache-Control' => 'no-store']);
    }

    private function respond(callable $action): JsonResponse
    {
        try {
            $result = $action();
        } catch (HttpExceptionInterface $error) {
            return self::failure($error->getMessage() ?: '更新失敗', $error->getStatusCode());
        } catch (\Throwable $error) {
            // ADM:2133-2139: a failed save answers {status:0,msg:'更新失敗'} instead of a framework 500 page.
            report($error);
            return self::failure('更新失敗', 500);
        }
        return response()->json(['status' => 1, 'msg' => '更新成功', 'is_win' => $result['is_win']], 200, ['Cache-Control' => 'no-store']);
    }
}
