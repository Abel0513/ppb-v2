<?php
namespace App\Http\Controllers\Ppb;

use App\Services\Ppb\Labor\LaborReports;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Illuminate\Validation\ValidationException;

class LaborSignController
{
    public function show() { return view('ppb.labor.sign'); }
    public function open(Request $request,LaborReports $reports)
    {
        $data=$request->validate(['sign_token'=>['required','string','regex:/^[a-f0-9]{64}$/D']]);
        $request->session()->forget('ppb_labor_grant');
        $grant=$reports->open($data['sign_token']);
        $request->session()->migrate(true);
        $request->session()->put('ppb_labor_grant',$grant);
        return response()->json(['ok'=>true,'profile'=>route('ppb.staff-doc.profile', ['s'.$grant['id']])]);
    }
    public function document(Request $request,LaborReports $reports)
    {
        $row=$reports->authorized($request->session()->get('ppb_labor_grant',[]));
        try { abort_unless(hash_equals($row->template_sha256,hash('sha256',$reports->disk()->get($row->blank_path))),503); }
        catch (\Throwable) { abort(503,'範本暫時無法核對。'); }
        return response()->file($reports->disk()->path($row->blank_path),['Content-Type'=>'application/pdf']);
    }
    public function submit(Request $request,LaborReports $reports)
    {
        abort_if(strlen($request->getContent())>131072,413,'簽名資料過大，請清除後重簽。');
        $grant = $request->session()->get('ppb_labor_grant',[]);
        $report = $reports->authorized($grant);
        if ($request->has('report')) {
            abort_unless((string)$report->id === $request->query('report'), 403);
            $grant['version'] = $request->query('version');
        }
        $data=$request->validate(['strokes'=>['required','array','max:64']]);
        try { $reports->sign($grant,$data['strokes'],$request->ip(),$request->userAgent()); }
        catch (HttpExceptionInterface|ValidationException $e) { throw $e; }
        catch (\Throwable) { abort(503,'簽名尚未儲存，請稍後再試。'); }
        $request->session()->forget('ppb_labor_grant');
        return response()->json(['ok'=>true,'message'=>'簽名已完成，謝謝。']);
    }
}
