<?php
namespace App\Http\Controllers\Ppb;
use App\Http\Controllers\Controller;
use App\Services\Ppb\Schedule\JbotSuggester;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Schema};
class ScheduleSyncController extends Controller
{
    public function suggestion(Request $request,JbotSuggester $suggester)
    {
        $v=$request->validate(['fixture_id'=>['required','integer','min:1'],'current'=>['nullable','string','max:255']]);
        return response()->json($suggester->suggest((int)$v['fixture_id'],(string)($v['current']??'')),200,['Cache-Control'=>'private, no-store']);
    }
}
