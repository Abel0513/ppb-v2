<?php
namespace App\Http\Controllers\Ppb;

use App\Services\Ppb\Line\LinePendingContacts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class LinePendingContactController
{
    public function __invoke(Request $request,string $contact,LinePendingContacts $pending)
    {
        // Do not flash any submitted input or include LINE plaintext in validation messages.
        abort_if($request->hasAny(['line_id','line_name','line_user_id','user_hash','provider_id','channel_id']),422,'LINE_PENDING_INPUT');
        $data=$request->only(['analyst_id','revision_token','formal_name']);
        $validator=Validator::make($data,[
            'analyst_id'=>['required',static function($attribute,$value,$fail){if(!is_int($value)&&!(is_string($value)&&preg_match('/^[1-9][0-9]*$/D',$value)))$fail('LINE_PENDING_INPUT');},'integer','min:1','max:'.PHP_INT_MAX],
            'revision_token'=>['required','string','regex:/^[0-9a-f]{64}$/D'],
            'formal_name'=>['nullable','string','max:100','not_regex:/[\x00-\x1f\x7f]/'],
        ]);
        abort_if($validator->fails(),422,'LINE_PENDING_INPUT');
        $pending->bind((int)$contact,(int)$data['analyst_id'],$data['revision_token'],$data['formal_name']??null,(int)$request->user('ppb')->id);
        return redirect()->route('ppb.analysts.index')->with('status','測試 LINE 已綁定至既有分析師，待綁定紀錄已處理。');
    }
}
