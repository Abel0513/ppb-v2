<?php
namespace App\Services\Ppb\Labor;


use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Crypt,DB,Storage};
use Illuminate\Support\Str;

/** Shared by the owner dialog and authorized signers. Never flash private inputs or return storage paths. */
final class LaborProfileEditor
{
    private const FIELDS=['name','phone','identity_number','registered_address','mailing_address','account','payment_method','nationality'];

    private const IMAGE_RULES=['file','image','mimes:jpeg,jpg,png','mimetypes:image/jpeg,image/png','max:5120'];

    public static function revision(?object $row): string
    {
        // Separate uploads change only the image path. An image-only first insert holds {}.
        return hash_hmac('sha256', $row ? Crypt::decryptString($row->details_encrypted) : '{}', config('app.key'));
    }

    public function show(Request $request, LaborProfile $profile, int $id)
    {
        $person = $profile->person($id);
        $row = $profile->details($id);
        $details=array_fill_keys(self::FIELDS,''); $details['name']=$person->name;
        if ($row) $details=array_replace($details,json_decode(Crypt::decryptString($row->details_encrypted),true,512,JSON_THROW_ON_ERROR));
        return response()->json(['details'=>$details,'front_uploaded'=>(bool)($row->front_path??null),'back_uploaded'=>(bool)($row->back_path??null)]);
    }
    public function save(Request $request, LaborProfile $profile, int $id, ?string $revision = null)
    {
        $profile->person($id);
        // JSON validation responses avoid placing private fields in flashed session input.
        abort_unless($request->expectsJson(),406);
        $rules=[];
        foreach (self::FIELDS as $field) $rules[$field]=['present','nullable','string','max:'.match($field){'name'=>100,'phone'=>50,'identity_number'=>30,'payment_method'=>20,default=>500}];
        $rules['payment_method'][]='in:bank,cash';
        $rules['nationality'][]='in:domestic,foreign_183,foreign_under_183';
        foreach (['front','back'] as $side) $rules[$side]=['nullable',...self::IMAGE_RULES];
        return $this->persist($profile, $id, $request->validate($rules), revision: $revision);
    }

    public function upload(Request $request, LaborProfile $profile, int $id, string $side)
    {
        abort_unless($request->expectsJson(),406);
        $profile->person($id);
        $data = $request->validate([$side=>['required',...self::IMAGE_RULES]]);
        return $this->persist($profile, $id, $data, true);
    }

    private function persist(LaborProfile $profile, int $id, array $data, bool $imageOnly = false, ?string $revision = null)
    {
        $new=[]; $old=[]; $disk=Storage::disk('labor_private');
        try {
            foreach (['front','back'] as $side) {
                if (!isset($data[$side])) continue;
                $file=$data[$side];
                $bytes=app(LaborIdStamp::class)->render($file,$side);
                $extension=getimagesizefromstring($bytes)[2]===IMAGETYPE_PNG?'png':'jpg';
                $path=$profile->value.'-details/'.$id.'/'.Str::uuid().'.'.$extension;
                $new[$side.'_path']=$path;
                abort_unless($disk->put($path,$bytes,['visibility'=>'private']),503,'圖片暫時無法儲存。');
            }
            $missing = DB::transaction(function () use ($profile,$id,$data,$new,$imageOnly,$revision,&$old) {
                // Lock the master row so first-save and subsequent replacements share one lock.
                $person = $profile->person($id, lock: true);
                $row = $profile->details($id);
                if ($revision !== null && !hash_equals(self::revision($row), $revision)) {
                    abort(409, '勞報資料已更新，請關閉再開啟核對。');
                }
                foreach ($new as $key=>$path) if ($row && $row->$key) $old[]=$row->$key;
                if ($imageOnly) {
                    $values = $new + ['updated_at'=>now()];
                    if ($row) {
                        DB::table($profile->table())->where('id',$row->id)->update($values);
                    } else {
                        DB::table($profile->table())->insert($values + [
                            $profile->key()=>$id, 'created_at'=>now(), 'details_encrypted'=>Crypt::encryptString('{}'),
                        ]);
                    }
                    return [];
                }
                $details=[]; foreach (self::FIELDS as $field) $details[$field]=$data[$field]??'';
                // A hidden account is still submitted. A blank value must not erase the saved bank details.
                if ($row && $details['payment_method'] !== 'bank' && trim($details['account']) === '') {
                    $saved = json_decode(Crypt::decryptString($row->details_encrypted), true, 512, JSON_THROW_ON_ERROR);
                    $details['account'] = $saved['account'] ?? '';
                }
                $values=$new+['details_encrypted'=>Crypt::encryptString(json_encode($details,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)),'updated_at'=>now()];
                if ($row) DB::table($profile->table())->where('id',$row->id)->update($values);
                else DB::table($profile->table())->insert($values+[$profile->key()=>$id,'created_at'=>now()]);
                if ($profile === LaborProfile::Analyst) return [];
                $images = [];
                foreach (['front','back'] as $side) {
                    if (isset($new[$side.'_path']) || !empty($row->{$side.'_path'})) $images[$side] = true;
                }
                if (trim($details['name']) === '') $details['name'] = $person->name;
                return LaborReportDefaults::missing($details, $images);
            });
        } catch (\Throwable $error) {
            foreach ($new as $path) { try {$disk->delete($path);} catch (\Throwable) {} }
            if ($error instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface && $error->getStatusCode() === 409) throw $error;
            abort(503,'勞報資料暫時無法儲存，請稍後再試。');
        }
        if ($old) {
            DB::afterCommit(function () use ($old, $disk) {
                foreach ($old as $path) { try {$disk->delete($path);} catch (\Throwable) {} }
            });
        }
        if ($imageOnly) return response()->json(['message'=>'圖片已上傳。']);
        $message = '勞報資料已儲存。';
        if ($missing) $message .= '缺少資料：'.implode('、', $missing).'。';
        return response()->json(['message'=>$message]);
    }
    public function image(Request $request, LaborProfile $profile, int $id, string $side)
    {
        abort_unless(in_array($side,['front','back'],true),404);
        $profile->person($id);
        $row = $profile->details($id);
        $path=$row?->{$side.'_path'}; $disk=Storage::disk('labor_private');
        abort_unless($path && $disk->exists($path),404);
        return response()->file($disk->path($path),['Content-Type'=>$disk->mimeType($path),'X-Content-Type-Options'=>'nosniff','Content-Disposition'=>'inline']);
    }
}
