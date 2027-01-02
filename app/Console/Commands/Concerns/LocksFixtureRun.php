<?php

namespace App\Console\Commands\Concerns;

use Illuminate\Support\Facades\Cache;

trait LocksFixtureRun
{
    private function withFixtureLock(callable $run): int
    {
        $result = Cache::lock('ppb:command:'.$this->getName(), 7200)->get($run);
        if ($result === false) {
            $this->info($this->getName().' 執行中，略過重複執行');

            return self::SUCCESS;
        }

        return $result;
    }
}
