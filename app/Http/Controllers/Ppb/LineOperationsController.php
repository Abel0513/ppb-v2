<?php
namespace App\Http\Controllers\Ppb;

use App\Http\Controllers\Controller;
use App\Models\PpbAssignment;
use App\Services\Ppb\Line\LineOperations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class LineOperationsController extends Controller
{
    public function offer(Request $request, PpbAssignment $assignment, LineOperations $operations)
    {
        $data = $request->validate(['open' => ['required', 'boolean'], 'revision_token' => ['required', 'regex:/^[a-f0-9]{64}$/D']]);
        $revision = $operations->offer($assignment, (bool) $data['open'], $data['revision_token'], (int) Auth::guard('ppb')->id());
        $message = $data['open'] ? '已開放代班。' : '已取消開放。';
        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'open_substitute' => (bool) $data['open'],
                'revision_token' => $revision, 'message' => $message]);
        }
        return back()->with('status', $message);
    }
    public function reconcile(Request $request, PpbAssignment $assignment, LineOperations $operations)
    {
        $data = $request->validate(['revision_token' => ['required', 'regex:/^[a-f0-9]{64}$/D']]);
        $operations->reconcile($assignment, $data['revision_token'], (int) Auth::guard('ppb')->id());
        return back()->with('status', '已核對發布狀態。');
    }
}
