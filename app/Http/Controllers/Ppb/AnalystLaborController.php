<?php
namespace App\Http\Controllers\Ppb;

use App\Models\PpbAnalyst;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Crypt,DB,Schema,Storage};
use Illuminate\Support\Str;

/** Owner-only JSON dialog. Never flash private inputs or return storage paths. */
final class AnalystLaborController
{
    private const FIELDS=['name','phone','identity_number','registered_address','mailing_address','account','payment_method','nationality'];

    private function ready(): void
    {
        abort_unless(Schema::hasTable('ppb_analyst_labor_details'),503,'勞報資料表尚未建立，請依 migration 閘門處理。');
    }
    public function show(PpbAnalyst $analyst)
    {
        $this->ready();
        $row=DB::table('ppb_analyst_labor_details')->where('analyst_id',$analyst->id)->first();
        $details=array_fill_keys(self::FIELDS,''); $details['name']=$analyst->name;
        if ($row) $details=array_replace($details,json_decode(Crypt::decryptString($row->details_encrypted),true,512,JSON_THROW_ON_ERROR));
        return response()->json(['details'=>$details,'front_uploaded'=>(bool)($row->front_path??null),'back_uploaded'=>(bool)($row->back_path??null)]);
    }
    public function save(Request $request,PpbAnalyst $analyst)
    {
        $this->ready();
        // JSON validation responses avoid placing private fields in flashed session input.
        abort_unless($request->expectsJson(),406);
        $rules=[];
        foreach (self::FIELDS as $field) $rules[$field]=['present','nullable','string','max:'.match($field){'name'=>100,'phone'=>50,'identity_number'=>30,'payment_method'=>20,default=>500}];
        $rules['payment_method'][]='in:bank,cash';
        $rules['nationality'][]='in:domestic,foreign_183,foreign_under_183';
        foreach (['front','back'] as $side) $rules[$side]=['nullable','file','image','mimes:jpeg,jpg,png','mimetypes:image/jpeg,image/png','max:5120'];
        $data=$request->validate($rules);
        $new=[]; $old=[]; $disk=Storage::disk('labor_private');
        try {
            foreach (['front','back'] as $side) {
                if (!$request->hasFile($side)) continue;
                $file=$request->file($side);
                $extension=$file->getMimeType()==='image/png'?'png':'jpg';
                $path='analyst-details/'.$analyst->id.'/'.Str::uuid().'.'.$extension;
                $new[$side.'_path']=$path;
                abort_unless($disk->put($path,$file->getContent(),['visibility'=>'private']),503,'圖片暫時無法儲存。');
            }
            DB::transaction(function () use ($analyst,$data,$new,&$old) {
                // Lock the master row so first-save and subsequent replacements share one lock.
                PpbAnalyst::whereKey($analyst->id)->lockForUpdate()->firstOrFail();
                $row=DB::table('ppb_analyst_labor_details')->where('analyst_id',$analyst->id)->first();
                foreach ($new as $key=>$path) if ($row && $row->$key) $old[]=$row->$key;
                $details=[]; foreach (self::FIELDS as $field) $details[$field]=$data[$field]??'';
                $values=$new+['details_encrypted'=>Crypt::encryptString(json_encode($details,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)),'updated_at'=>now()];
                if ($row) DB::table('ppb_analyst_labor_details')->where('id',$row->id)->update($values);
                else DB::table('ppb_analyst_labor_details')->insert($values+['analyst_id'=>$analyst->id,'created_at'=>now()]);
            });
        } catch (\Throwable) {
            foreach ($new as $path) { try {$disk->delete($path);} catch (\Throwable) {} }
            abort(503,'勞報資料暫時無法儲存，請稍後再試。');
        }
        foreach ($old as $path) { try {$disk->delete($path);} catch (\Throwable) {} }
        return response()->json(['message'=>'勞報資料已儲存。']);
    }
    public function image(PpbAnalyst $analyst,string $side)
    {
        $this->ready(); abort_unless(in_array($side,['front','back'],true),404);
        $row=DB::table('ppb_analyst_labor_details')->where('analyst_id',$analyst->id)->first();
        $path=$row?->{$side.'_path'}; $disk=Storage::disk('labor_private');
        abort_unless($path && $disk->exists($path),404);
        return response()->file($disk->path($path),['Content-Type'=>$disk->mimeType($path),'X-Content-Type-Options'=>'nosniff','Content-Disposition'=>'inline']);
    }
}
