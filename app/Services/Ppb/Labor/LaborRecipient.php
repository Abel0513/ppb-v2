<?php
namespace App\Services\Ppb\Labor;
use App\Models\PpbAnalyst;
use App\Services\Ppb\Line\{LineBindings,LineMessaging,LinePendingContacts,LinePolicy,LineWebhook};
use Illuminate\Support\Facades\DB;
/** Same verified current-realm recipient rule for signature links and salary cards. */
final class LaborRecipient
{
    public function forAnalyst(int $id): string
    {
        $bindings=app(LineBindings::class); $policy=app(LinePolicy::class);
        if (!$policy->ready() || !$policy->allowed($id)) abort(422,'LINE 設定或分析師試行名單尚未就緒。');
        $a=PpbAnalyst::findOrFail($id); $user=null;
        if (config('ppb_line.mode')==='production') $user=$a->line_id;
        elseif (config('ppb_line.mode')==='test') {
            $rows=$bindings->testQuery()->where('analyst_id',$id)->limit(2)->get();
            if ($rows->count()===1) {
                $contacts=DB::table('ppb_line_pending_contacts')->where('realm_hash',app(LineWebhook::class)->realm())->where('user_hash',$rows[0]->user_hash)->limit(2)->get();
                if ($contacts->count()===1) $user=app(LinePendingContacts::class)->identity($contacts[0]);
            }
        }
        abort_unless(is_string($user) && preg_match('/^U[0-9a-f]{32}$/D',$user)
            && $bindings->resolve($user)?->id===$id,422,'找不到目前模式可用的 LINE 綁定，未發送。');
        return $user;
    }
}
