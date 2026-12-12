<?php
namespace App\Console\Commands;
use Illuminate\Console\Command;
use App\Services\Ppb\Evaluation\{LegacyReader,PublicAnalystIdentity};
final class PpbAllocatePublicAnalystIds extends Command {
 protected $signature='ppb:allocate-public-analyst-ids {--confirm} {--snapshot-dir=}';
 protected $description='Allocate unified public analyst ids; no legacy writes';
 public function handle(LegacyReader $reader,PublicAnalystIdentity $ids):int {
  $dir=$this->option('snapshot-dir');
  if($dir){$bytes=file_get_contents($dir.'/analyst_public_ids.json');$manifest=json_decode(file_get_contents($dir.'/manifest.json'),true,512,JSON_THROW_ON_ERROR);$profiles=json_decode($bytes,true,512,JSON_THROW_ON_ERROR);$entry=$manifest['analyst_public_ids.json']??[];if(!hash_equals($entry['sha256']??'',hash('sha256',$bytes))||($entry['rows']??null)!==count($profiles))throw new \RuntimeException('PUBLIC_ANALYST_SNAPSHOT_INVALID');}
  else $profiles=$reader->profiles();
  if(!$this->option('confirm')){$this->line('DRY_RUN PUBLIC_ANALYST_IDS; use --confirm to allocate');return self::SUCCESS;}
  $this->line(json_encode($ids->allocate($profiles)));return self::SUCCESS;
 }
}
