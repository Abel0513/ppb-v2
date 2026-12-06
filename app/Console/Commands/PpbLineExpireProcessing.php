<?php
namespace App\Console\Commands;

use App\Services\Ppb\Line\LineOperations;
use Illuminate\Console\Command;

class PpbLineExpireProcessing extends Command
{
    protected $signature = 'ppb:line-expire-processing';
    protected $description = 'Mark V2 LINE publication attempts older than 15 minutes uncertain; never resend';
    public function handle(LineOperations $operations): int
    {
        $this->line('expired='.$operations->expire());
        return self::SUCCESS;
    }
}
