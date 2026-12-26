<?php
// Development-only evidence fixture: isolated in-memory DB, never run on production.
require dirname(__DIR__,2).'/vendor/autoload.php';
$evidenceDir=$argv[1]??null;
if(!$evidenceDir) throw new RuntimeException('Usage: php render-analyst-list.php output-dir');
if(!is_dir($evidenceDir)) mkdir($evidenceDir,0700,true);
class AnalystListEvidence extends Tests\TestCase {
    use Tests\Support\LineAdminFixture;
    public function capture():void {
        global $evidenceDir;
        $this->setUp();$this->database();$this->staff();
        Illuminate\Support\Facades\DB::statement('ALTER TABLE ppb_analysts ADD COLUMN internal_notes TEXT');
        Illuminate\Support\Facades\DB::table('ppb_analysts')->where('id',7)->update(['name'=>'元']);
        Illuminate\Support\Facades\DB::table('ppb_analysts')->where('id',8)->update(['name'=>'子乃花']);
        Illuminate\Support\Facades\Storage::fake('labor_private');
        $base='https://v2.csdatw.xyz/admin/analysts';
        foreach(['index'=>'','edit'=>'/7/edit?modal=1','saved'=>null] as $name=>$path){
            $html=$path!==null?$this->get($base.$path)->getContent():view('ppb.analysts-edit-saved')->render();
            file_put_contents($evidenceDir.'/analyst-list-'.$name.'.html',$html);
        }
        $this->tearDown();
    }
}
(new AnalystListEvidence('capture'))->capture();
