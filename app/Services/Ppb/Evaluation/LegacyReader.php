<?php
declare(strict_types=1);
namespace App\Services\Ppb\Evaluation;

/** Same fixed reader used by SSM. No old DB credentials, shell or URL in V2. */
class LegacyReader
{
    public const SNAPSHOT_FORMAT = 'ppb-evaluation-source-v1';

    public function query(array $query): array
    {
        $path = '/run/ppb-v2-legacy-reader.sock';
        $st = @lstat($path);
        if (!$st || ($st['mode'] & 0170000) !== 0140000 || $st['uid'] !== 0 || ($st['mode'] & 0007) !== 0) {
            throw new \RuntimeException('LEGACY_READER_SOCKET_NOT_VERIFIED');
        }
        $request = json_encode($query, JSON_THROW_ON_ERROR)."\n";
        if (strlen($request) > 12000) throw new \RuntimeException('LEGACY_READER_REQUEST_LIMIT');
        $stream = @stream_socket_client('unix://'.$path, $errno, $error, 5, STREAM_CLIENT_CONNECT);
        if (!$stream) throw new \RuntimeException('LEGACY_READER_UNAVAILABLE');
        try {
            stream_set_timeout($stream, 30);
            $offset = 0;
            while ($offset < strlen($request)) {
                $written = @fwrite($stream, substr($request, $offset));
                if (!$written) throw new \RuntimeException('LEGACY_READER_REQUEST_INCOMPLETE');
                $offset += $written;
            }
            $raw = '';
            while (!str_contains($raw, "\n")) {
                $part = @fread($stream, 65536);
                if ($part === false || $part === '' || strlen($raw) + strlen($part) > 1048576) {
                    throw new \RuntimeException('LEGACY_READER_RESPONSE_INCOMPLETE');
                }
                $raw .= $part;
            }
            $value = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
            if (($value['result'] ?? '') === 'STOP') {
                $reason = $value['reason'] ?? '';
                if ($reason === 'SELECT_COLUMNS_DENIED') {
                    throw new \RuntimeException('LEGACY_READER_BOUNDARY_NOT_PROVEN:SELECT_COLUMNS_DENIED');
                }
                if (is_string($reason) && preg_match('/^READONLY_DB_(CONFIG|CONNECT|IDENTITY|GRANTS|TRANSACTION|QUERY|ROLLBACK|OUTPUT)_(FAILED|PDO|1045|2002|1203|1040|3024|1226(_MAX_(QUESTIONS|USER_CONNECTIONS|CONNECTIONS_PER_HOUR))?)$/D', $reason)) {
                    // Public controllers intentionally hide exceptions behind a generic 503.
                    error_log('PPB_LEGACY_READER_STOP '.$reason);
                    throw new \RuntimeException('LEGACY_READER_BOUNDARY_NOT_PROVEN:'.$reason);
                }
            }
            $data = $value['data'] ?? [];
            if (($value['result'] ?? '') !== 'PASS' || ($data['db_actor'] ?? '') !== 'ppb_legacy_ro@localhost'
                || ($data['transaction_readonly'] ?? false) !== true || ($data['old_db_write_grants'] ?? true) !== false
                || ($data['global_privileges'] ?? true) !== false || ($data['database_writes'] ?? 1) !== 0) {
                throw new \RuntimeException('LEGACY_READER_BOUNDARY_NOT_PROVEN');
            }
            return $data;
        } finally {
            fclose($stream);
        }
    }

    public function snapshot(int $id,string $month): array
    {
        $data=$this->query(['operation'=>'evaluation_snapshot','analyst_id'=>$id,'month'=>$month]);$s=$data['snapshot']??[];
        if(($data['transaction_isolation']??null)!=='REPEATABLE-READ'||($s['format']??null)!==self::SNAPSHOT_FORMAT
            ||($s['analyst_id']??null)!==$id||($s['month']??null)!==$month||(int)($s['profile']['id']??0)!==$id
            ||($s['transactional_tables_verified']??null)!==7||!preg_match('/^[a-f0-9]{64}$/D',$s['source_sha256']??'')){
            throw new \RuntimeException('LEGACY_SNAPSHOT_SCOPE_NOT_PROVEN');
        }
        $prior=\DateTimeImmutable::createFromFormat('!Y-m',$month)->modify('-1 month')->format('Y-m');
        if(($s['previous_month']??null)!==$prior||!is_array($s['video_counts']??null)){
            throw new \RuntimeException('LEGACY_SNAPSHOT_COVERAGE_NOT_PROVEN');
        }
        foreach([$prior,$month] as $period){
            if(!array_key_exists($period,$s['video_counts'])||!is_int($s['video_counts'][$period])||$s['video_counts'][$period]<0){
                throw new \RuntimeException('LEGACY_SNAPSHOT_COVERAGE_NOT_PROVEN');
            }
        }
        return $s;
    }

    /** ADM:2847–2886: actual authored months, SELECT only; never fabricate six tabs. */
    /** Request-local: analyst id => months, filled once by one unfiltered scan (see scanAvailableMonths). */
    private ?array $availableMonthsByAnalyst=null;
    private bool $availableMonthsScanned=false;

    public function availableMonths(int $id): array
    {
        // The analyst list asks for every legacy analyst in turn; one scan of the same rows
        // replaces one paged read per analyst. Falls back to the per-analyst read when the
        // scan cannot prove full coverage (too many rows, analyst_name not returned, or an invalid row
        // that may belong to an analyst outside the list).
        if($this->availableMonthsByAnalyst===null){
            try {
                [$this->availableMonthsScanned, $this->availableMonthsByAnalyst] = LegacyDisplayCache::read(
                    'scan:months:'.now('Asia/Taipei')->format('Y-m-d'), fn() => $this->scanAvailableMonths()
                );
            } catch (\RuntimeException $e) {
                // Only a denied projection can benefit from a narrower read. Never retry a DB outage.
                if (!in_array($e->getMessage(), ['SELECT_COLUMNS_DENIED', 'LEGACY_READER_BOUNDARY_NOT_PROVEN:SELECT_COLUMNS_DENIED'], true)) throw $e;
                $this->availableMonthsScanned = false;
                $this->availableMonthsByAnalyst = [];
            }
        }
        if($this->availableMonthsScanned)return $this->availableMonthsByAnalyst[$id]??[];
        return LegacyDisplayCache::read('months:'.$id.':'.now('Asia/Taipei')->format('Y-m-d'), fn()=>$this->availableMonthsForAnalyst($id));
    }

    /** Same rows, window and checks as availableMonthsForAnalyst(), grouped by analyst_name.
     *  @return array{0:bool,1:array<int,list<string>>} */

    private function scanAvailableMonths(): array
    {
        $now=\Carbon\CarbonImmutable::now('Asia/Taipei');
        $start=$now->subMonthsWithOverflow(6)->startOfMonth()->format('Y-m-d H:i:s');
        $end=$now->endOfMonth()->format('Y-m-d H:i:s');$byAnalyst=[];
        for($offset=0;$offset<=5000;$offset+=50){
            $result=$this->query(['operation'=>'select','table'=>'pay.pay_analyst_pick','columns'=>['id','analyst_name','recommended_time'],
                'filters'=>[['column'=>'recommended_time','op'=>'>=','value'=>$start],['column'=>'recommended_time','op'=>'<=','value'=>$end]],'limit'=>50,'offset'=>$offset]);
            foreach($result['rows'] as $row){
                if(!array_key_exists('analyst_name',$row))return [false,[]];
                $month=substr($row['recommended_time'],0,7);
                if(!preg_match('/^20[0-9]{2}-(0[1-9]|1[0-2])$/D',$month)||$row['recommended_time']<$start||$row['recommended_time']>$end)return [false,[]]; // let the per-analyst read decide
                $byAnalyst[(int)$row['analyst_name']][$month]=true;
            }
            if(count($result['rows'])<50){
                // Every row in the window was read, so each analyst has at most as many rows as the
                // per-analyst read would page through: its MONTH_COVERAGE_LIMIT cannot apply here.
                $out=[];
                foreach($byAnalyst as $aid=>$months){
                    $values=array_keys($months);rsort($values);$out[$aid]=array_slice($values,0,6);
                }
                // Analysts without rows in the window get [], exactly like the per-analyst read.
                return [true,$out];
            }
        }
        return [false,[]];
    }

    private function availableMonthsForAnalyst(int $id): array
    {
        $now=\Carbon\CarbonImmutable::now('Asia/Taipei');
        $start=$now->subMonthsWithOverflow(6)->startOfMonth()->format('Y-m-d H:i:s');
        $end=$now->endOfMonth()->format('Y-m-d H:i:s');$months=[];
        for($offset=0;$offset<=5000;$offset+=50){
            $result=$this->query(['operation'=>'select','table'=>'pay.pay_analyst_pick','columns'=>['id','recommended_time'],
                'filters'=>[['column'=>'analyst_name','op'=>'=','value'=>$id],['column'=>'recommended_time','op'=>'>=','value'=>$start],['column'=>'recommended_time','op'=>'<=','value'=>$end]],'limit'=>50,'offset'=>$offset]);
            foreach($result['rows'] as $row){$month=substr($row['recommended_time'],0,7);if(!preg_match('/^20[0-9]{2}-(0[1-9]|1[0-2])$/D',$month)||$row['recommended_time']<$start||$row['recommended_time']>$end)throw new \RuntimeException('MONTH_COVERAGE_INVALID');$months[$month]=true;}
            if(count($result['rows'])<50){$values=array_keys($months);rsort($values);return array_slice($values,0,6);}
        }
        throw new \RuntimeException('MONTH_COVERAGE_LIMIT');
    }

    /** J/F3: existing allowed rating columns; no snapshot/catalog/grant changes. */
    /** Request-local rating history per analyst, filled once by one unfiltered scan. */
    private ?array $ratingHistoryByAnalyst=null;
    private bool $ratingHistoryScanned=false;

    public function ratingHistory(int $id):array
    {
        // List pages ask for every legacy analyst in turn; one scan of the same rows replaces
        // one paged read per analyst. Falls back to the per-analyst read when the scan cannot
        // prove full coverage or meets a row the per-analyst read would have to validate itself.
        if($this->ratingHistoryByAnalyst===null){
            try {
                [$this->ratingHistoryScanned, $this->ratingHistoryByAnalyst] = LegacyDisplayCache::read(
                    'scan:ratings:'.now('Asia/Taipei')->format('Y-m-d'), fn() => $this->scanRatingHistory()
                );
            } catch (\RuntimeException $e) {
                // Only a denied projection can benefit from a narrower read. Never retry a DB outage.
                if (!in_array($e->getMessage(), ['SELECT_COLUMNS_DENIED', 'LEGACY_READER_BOUNDARY_NOT_PROVEN:SELECT_COLUMNS_DENIED'], true)) throw $e;
                $this->ratingHistoryScanned = false;
                $this->ratingHistoryByAnalyst = [];
            }
        }
        if($this->ratingHistoryScanned)return $this->ratingHistoryByAnalyst[$id]??[];
        return LegacyDisplayCache::read('ratings:'.$id.':'.now('Asia/Taipei')->format('Y-m'), fn()=>$this->ratingHistoryForAnalyst($id));
    }

    /** Same rows, filter and checks as ratingHistoryForAnalyst(), grouped by analyst_id, same order.
     *  @return array{0:bool,1:array<int,list<array<string,mixed>>>} */
    private function scanRatingHistory(): array
    {
        $month=\Carbon\CarbonImmutable::now('Asia/Taipei')->format('Y-m');$byAnalyst=[];
        for($offset=0;$offset<=5000;$offset+=50){
            $page=$this->query(['operation'=>'select','table'=>'pay.pay_analyst_monthly_rating','columns'=>['analyst_id','rating_month','rating_level'],'filters'=>[['column'=>'rating_month','op'=>'<=','value'=>$month]],'limit'=>50,'offset'=>$offset])['rows'];
            foreach($page as $row){
                if(!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D',(string)$row['rating_month'])||$row['rating_month']>$month)return [false,[]];
                $byAnalyst[(int)$row['analyst_id']][]=$row;
            }
            if(count($page)<50)return [true,$byAnalyst];
        }
        return [false,[]];
    }

    private function ratingHistoryForAnalyst(int $id):array
    {
        $out=[];$month=\Carbon\CarbonImmutable::now('Asia/Taipei')->format('Y-m');
        for($offset=0;$offset<=5000;$offset+=50){
            $page=$this->query(['operation'=>'select','table'=>'pay.pay_analyst_monthly_rating','columns'=>['analyst_id','rating_month','rating_level'],'filters'=>[['column'=>'analyst_id','op'=>'=','value'=>$id],['column'=>'rating_month','op'=>'<=','value'=>$month]],'limit'=>50,'offset'=>$offset])['rows'];
            foreach($page as $row){if((int)$row['analyst_id']!==$id||!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D',$row['rating_month'])||$row['rating_month']>$month)throw new \RuntimeException('RATING_HISTORY_SCOPE_INVALID');$out[]=$row;}
            if(count($page)<50)return $out;
        }
        throw new \RuntimeException('RATING_HISTORY_COVERAGE_LIMIT');
    }

    public function profiles(): array
    {
        return LegacyDisplayCache::read('profiles', fn()=>$this->readProfiles(), 300);
    }

    private function readProfiles(): array
    {
        $rows = [];
        for ($offset = 0; $offset <= 5000; $offset += 50) {
            $data = $this->query(['operation'=>'select','table'=>'pay.pay_analyst_profiles',
                'columns'=>['id','sort_id','user_type','rating_level','analyst_level'],'limit'=>50,'offset'=>$offset]);
            $page = $data['rows']; $rows = array_merge($rows, $page);
            if (count($page) < 50) return $rows;
        }
        throw new \RuntimeException('LEGACY_PROFILE_COVERAGE_LIMIT');
    }
}
