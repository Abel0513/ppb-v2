<?php
// Isolated view fixture: real analyst display name, no production DB or external calls.
$root=dirname(__DIR__,2);
require $root.'/vendor/autoload.php';
$app=require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:','database.connections.sqlite.url'=>null,'session.driver'=>'array','cache.default'=>'array']);
$analyst=new App\Models\PpbAnalyst; $analyst->forceFill(['id'=>7,'name'=>'元']);
echo '<!doctype html><html lang="zh-Hant"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>勞報資料</title><style>'.file_get_contents($root.'/public/assets/ppb/ppb-admin-csda-source.css').'</style><body><main class="admin-content"><div class="admin-content-inner">';
echo view('ppb.labor.analyst-details-dialog',compact('analyst'))->render();
echo '<script>'.file_get_contents($root.'/public/assets/ppb/analyst-labor-details.js').'</script></div></main></body></html>';
