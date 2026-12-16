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
        return $this->respond(fn () => $toggle->forAssignment($game, $assignment));
    }

    public function legacy(int $game, int $sourcePick, PickResultToggle $toggle): JsonResponse
    {
        return $this->respond(fn () => $toggle->forLegacyPick($game, $sourcePick));
    }

    private function respond(callable $action): JsonResponse
    {
        try {
            $result = $action();
        } catch (HttpExceptionInterface $error) {
            return response()->json(['status' => 0, 'msg' => $error->getMessage() ?: '更新失敗'], $error->getStatusCode(), ['Cache-Control' => 'no-store']);
        }
        return response()->json(['status' => 1, 'msg' => '更新成功', 'is_win' => $result['is_win']], 200, ['Cache-Control' => 'no-store']);
    }
}
