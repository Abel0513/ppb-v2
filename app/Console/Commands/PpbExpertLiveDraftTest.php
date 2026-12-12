<?php
namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/** Explicit CLI only: no real game, DB, GPT, publication flags or schedules. */
class PpbExpertLiveDraftTest extends Command
{
    protected $signature = 'ppb:expert-live-draft-test {--confirm : 僅建立、驗證並刪除本次專用合成 Expert 草稿}';
    protected $description = 'Opt-in synthetic Expert draft POST/ACF/readback/PUT/force-delete acceptance';
    private const BASE = 'https://csdatw.com/wp-json/wp/v2/expert';
    private const ACF = 'https://csdatw.com/wp-json/acf/v3/expert/';

    public function handle(): int
    {
        if (!$this->option('confirm')) {
            $this->line('DRY-RUN：會建立一篇合成 Expert draft，寫入與讀回 ACF、PUT 更新、force delete 並確認刪除。未加 --confirm：零 HTTP、零 DB。');
            return self::SUCCESS;
        }
        if (config('ppb_line.wp_site') !== 'https://csdatw.com' || !config('ppb_line.wp_user') || !config('ppb_line.wp_app_password')) {
            $this->line('RESULT FAIL EXPERT_DRAFT_CONFIG_INVALID');
            return self::FAILURE;
        }
        $client = Http::withBasicAuth(config('ppb_line.wp_user'), config('ppb_line.wp_app_password'))->withoutRedirecting()->timeout(30);
        $marker = 'ppb-v2-expert-test-'.Str::uuid();
        $post = ['title'=>$marker,'slug'=>$marker,'status'=>'draft','content'=>'Synthetic Expert acceptance '.$marker];
        $updated = array_replace($post,['title'=>$marker.' updated','content'=>$post['content'].' updated']);
        $fields = $this->fields();
        $id = null; $owned = false; $passed = false; $cleaned = false; $stage = 'CREATE';
        try {
            // Exactly one create. A missing/ambiguous id is never retried or used for speculative deletion.
            $res = $client->post(self::BASE,$post);
            $candidate = $res->json('id');
            if ($res->status() !== 201 || !is_int($candidate) || $candidate < 1) throw new \RuntimeException();
            $id = $candidate;
            $stage = 'OWNERSHIP';
            $this->ownedPost($client,$id,$post,$updated);
            $owned = true;
            $this->line('EXPERT_DRAFT_ID '.$id);
            $stage = 'ACF_WRITE';
            if (!$client->post(self::ACF.$id,['fields'=>$fields])->successful()) throw new \RuntimeException();
            $stage = 'READBACK';
            $this->verify($client,$id,$post,$updated,$post,$fields);
            $stage = 'UPDATE';
            if (!$client->put(self::BASE.'/'.$id,$updated)->successful()) throw new \RuntimeException();
            $stage = 'UPDATED_READBACK';
            $this->verify($client,$id,$post,$updated,$updated,$fields);
            $passed = true;
        } catch (Throwable $error) {
            // No exception message, HTTP body or auth header may enter output/logs.
            $this->line('RESULT FAIL EXPERT_DRAFT_'.$stage.'_FAILED');
            if ($id !== null && !$owned) $this->line('EXPERT_DRAFT_CANDIDATE_ID '.$id);
        } finally {
            if ($owned) {
                try {
                    // Re-read immediately before deletion: never delete a published, altered or unrelated article.
                    $this->ownedPost($client,$id,$post,$updated);
                    $res = $client->delete(self::BASE.'/'.$id.'?force=true');
                    if (!$res->successful() || $res->json('deleted') !== true) throw new \RuntimeException();
                    if ($client->get(self::BASE.'/'.$id,['context'=>'edit'])->status() !== 404) throw new \RuntimeException();
                    $cleaned = true;
                    $this->line('PASS EXPERT_DRAFT_DELETED');
                } catch (Throwable $error) {
                    $this->line('RESULT FAIL EXPERT_DRAFT_CLEANUP_UNVERIFIED ID '.$id);
                }
            }
        }
        if (!$passed || !$cleaned) return self::FAILURE;
        $this->line('RESULT PASS EXPERT_DRAFT_POST_ACF_PUT_DELETE');
        return self::SUCCESS;
    }

    private function ownedPost(PendingRequest $client, int $id, array $initial, array $updated, bool $diagnose = false): array
    {
        $res = $client->get(self::BASE.'/'.$id,['context'=>'edit']);
        $data = $res->json();
        if (!$res->successful() || !is_array($data)) {
            if ($diagnose) $this->readbackFailure($res->successful()?'post':'http_status',$res->successful()?$data:$res->status());
            throw new \RuntimeException();
        }
        $checks = [
            'post.id'=>[($data['id']??null) === $id,$data['id']??null],
            'post.type'=>[($data['type']??null) === 'expert',$data['type']??null],
            'post.status'=>[($data['status']??null) === 'draft',$data['status']??null],
            'post.slug'=>[($data['slug']??null) === $initial['slug'],$data['slug']??null],
            'post.title.raw'=>[in_array($data['title']['raw']??null,[$initial['title'],$updated['title']],true),$data['title']['raw']??null],
            'post.content.raw'=>[in_array($data['content']['raw']??null,[$initial['content'],$updated['content']],true),$data['content']['raw']??null],
        ];
        foreach ($checks as $name=>[$ok,$read]) if (!$ok) {
            if ($diagnose) $this->readbackFailure($name,$read);
            throw new \RuntimeException();
        }
        return $data;
    }

    private function verify(PendingRequest $client, int $id, array $initial, array $updated, array $expected, array $fields): void
    {
        $data = $this->ownedPost($client,$id,$initial,$updated,true);
        foreach (['title','content'] as $part) if ($data[$part]['raw'] !== $expected[$part]) $this->readbackFailure('post.'.$part.'.raw',$data[$part]['raw']);
        $res = $client->get(self::ACF.$id);
        if (!$res->successful()) $this->readbackFailure('acf.http_status',$res->status());
        $acf = $res->json('acf'); $alternate = $res->json('fields');
        if ($acf !== null && $alternate !== null && $acf !== $alternate) $this->readbackFailure('acf/fields',$acf);
        $actual = $acf ?? $alternate;
        if (!is_array($actual)) $this->readbackFailure('acf',$actual);
        foreach ($fields as $name=>$value) {
            if (!array_key_exists($name,$actual)) $this->readbackFailure($name,null,false);
            $read = $actual[$name];
            if ($name === '日期') {
                if (!$this->sameAcfDate($value,$read)) $this->readbackFailure($name,$read);
                continue;
            }
            if ($value === '' && ($read === null || $read === false)) $read = '';
            if (is_int($value) && is_bool($read)) $read = (int) $read;
            if (!is_scalar($read) || (string)$read !== (string)$value) $this->readbackFailure($name,$actual[$name]);
        }
        $this->line('PASS EXPERT_DRAFT_READBACK');
    }

    /** Diagnostics contain only fixed expected field names/types, never values, headers or response bodies. */
    private function readbackFailure(string $field, mixed $read, bool $present = true): never
    {
        $this->line('EXPERT_DRAFT_READBACK_MISMATCH field='.$field.' type='.($present?get_debug_type($read):'missing'));
        throw new \RuntimeException();
    }

    private function sameAcfDate(string $expected, mixed $read): bool
    {
        if (!is_string($read)) return false;
        if ($read === $expected) return true;
        // Owner's read-only ACF evidence: 12月12日 下午 11:00. The display omits year/seconds;
        // compare every represented component only. This does not change the Y-m-d H:i:s write format.
        if (!preg_match('/\A([0-9]{1,2})月([0-9]{1,2})日 (上午|下午) ([0-9]{1,2}):([0-9]{2})\z/u',$read,$parts)) return false;
        if ((int)$parts[4]<1 || (int)$parts[4]>12 || (int)$parts[5]>59) return false;
        $date=\Carbon\CarbonImmutable::createFromFormat('!Y-m-d H:i:s',$expected,'Asia/Taipei');
        $hour=(int)$parts[4]%12+($parts[3]==='下午'?12:0);
        return (int)$parts[1]===$date->month && (int)$parts[2]===$date->day
            && $hour===$date->hour && (int)$parts[5]===$date->minute;
    }

    private function fields(): array
    {
        $fields = ['賽事編號'=>'8888','日期'=>'2026-01-01 00:00:00','聯盟'=>'V2 SYNTHETIC TEST','賽事主隊'=>'TEST HOME','賽事客隊'=>'TEST AWAY'];
        foreach (range(1,5) as $i) {
            $fields['分析師'.$i] = 'V2 TEST '.$i;
            $fields['分析師'.$i.'照片'] = '';
            $fields['分析師'.$i.'狀態'] = '正常';
            $fields['分析師'.$i.'推薦'] = '特殊玩法';
            $fields['分析師'.$i.'推薦投注'] = 'TEST PICK '.$i;
            $fields['分析師'.$i.'推薦短文'] = 'Synthetic content '.$i;
        }
        return $fields + ['合盤推薦'=>'特殊玩法','分析師Bonus'=>'','分析師bonus照片'=>'','分析師bonus狀態'=>'連勝中',
            'Bonus推薦投注'=>'','Bonus推薦短文'=>'','有長文'=>0];
    }
}
