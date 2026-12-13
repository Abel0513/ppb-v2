<?php
namespace App\Http\Controllers\Ppb;
use App\Services\Ppb\Line\{LineBindingAdmin,LinePendingContacts};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth,Validator};

class LineAnalystController
{
    private function ownerOnly():void
    {
        $a=Auth::guard('ppb')->user();abort_unless($a&&$a->is_active&&$a->roles()->where('code','owner')->exists(),403);
    }
    private function input(Request $request,array $rules):array
    {
        abort_if($request->hasAny(['line_id','line_name','line_user_id','user_hash','provider_id','channel_id']),422,'LINE_PENDING_INPUT');
        $v=Validator::make($request->only(array_keys($rules)),$rules);abort_if($v->fails(),422,'LINE_PENDING_INPUT');return $v->validated();
    }
    private function positiveId():array{return ['required','integer','min:1','max:'.PHP_INT_MAX,function($attribute,$value,$fail){if(!is_int($value)&&!(is_string($value)&&preg_match('/^[1-9][0-9]*$/D',$value)))$fail('LINE_PENDING_INPUT');}];}
    private function rules():array{return ['analyst_id'=>$this->positiveId(),'revision_token'=>['required','string','regex:/^[a-f0-9]{64}$/D'],'formal_name'=>['nullable','string','max:100','not_regex:/[\x00-\x1f\x7f]/']];}
    public function index(Request $request,LineBindingAdmin $admin,LinePendingContacts $pending)
    {
        $this->ownerOnly();
        $data=$this->input($request,['q'=>['nullable','string','max:100'],'filter'=>['nullable','in:all,unbound,bound,anomaly,inactive'],'page'=>['nullable','integer','min:1'],'pending_page'=>['nullable','integer','min:1']]);
        $keyword=\App\Support\Ppb\MaskedLineId::redact(trim($data['q']??''));$filter=$data['filter']??'all';
        // Only validated, redacted filters may be echoed into pagination URLs.
        $request->query->replace(array_merge($data,['q'=>$keyword,'filter'=>$filter]));
        try{$analysts=$admin->overview($keyword,$filter,(int)($data['page']??1),$request->url());$linePending=$pending->listing();$blocked=$admin->blocked();$unbindBlocked=$admin->blocked(false);}
        catch(\Illuminate\Database\QueryException $e){throw new \RuntimeException('LINE_ADMIN_READ_FAILED');}
        return response()->view('ppb.line-analysts',compact('analysts','keyword','filter','linePending','blocked','unbindBlocked'))->header('Cache-Control','no-store, private');
    }
    public function bind(Request $request,string $contact,LinePendingContacts $pending)
    {
        $this->ownerOnly();$data=$this->input($request,$this->rules());
        $pending->bind((int)$contact,(int)$data['analyst_id'],$data['revision_token'],$data['formal_name']??null,(int)$request->user('ppb')->id);
        return redirect()->route('ppb.line-analysts.index')->with('status','LINE 已綁定至既有分析師。');
    }
    public function unbind(Request $request,string $analyst,LineBindingAdmin $admin)
    {
        $this->ownerOnly();$data=$this->input($request,['revision_token'=>$this->rules()['revision_token'],'confirm'=>['required','in:1']]);
        $recoverable=$admin->change((int)$analyst,$data['revision_token'],(int)$request->user('ppb')->id);
        return redirect()->route('ppb.line-analysts.index')->with('status',$recoverable?'LINE 已解除綁定，原紀錄已保留並返回待綁定清單。':'已解除。此 LINE 沒有可還原的資料，分析師重新私訊官方帳號後會出現在待綁定清單。');
    }
    public function swap(Request $request,string $analyst,LineBindingAdmin $admin)
    {
        $this->ownerOnly();$data=$this->input($request,['revision_token'=>$this->rules()['revision_token'],'contact_id'=>$this->positiveId(),'contact_revision'=>$this->rules()['revision_token'],'formal_name'=>$this->rules()['formal_name'],'confirm'=>['required','in:1']]);
        $recoverable=$admin->change((int)$analyst,$data['revision_token'],(int)$request->user('ppb')->id,(int)$data['contact_id'],$data['contact_revision'],$data['formal_name']??null);
        return redirect()->route('ppb.line-analysts.index')->with('status',$recoverable?'LINE 已換綁，原綁定已保留歷史並返回待綁定清單。':'LINE 已換綁，歷史紀錄已保留。原 LINE 沒有可還原的資料，分析師重新私訊官方帳號後會出現在待綁定清單。');
    }
}
