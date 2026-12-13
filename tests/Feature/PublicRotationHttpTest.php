<?php
namespace Tests\Feature;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class PublicRotationHttpTest extends TestCase
{
    public function test_c_real_http_404_bytes_status_and_large_pages_with_valid_page_regression():void
    {
        $socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);self::assertNotFalse($socket);$address=stream_socket_get_name($socket,false);fclose($socket);
        $process=new Process(['php','-S',$address,base_path('tests/Support/rotation-http-router.php')],base_path(),[
            'PPB_ROTATION_HTTP_FIXTURE'=>'1','APP_ENV'=>'testing','APP_KEY'=>'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
            'DB_CONNECTION'=>'sqlite','DB_DATABASE'=>':memory:','CACHE_STORE'=>'array','SESSION_DRIVER'=>'array',
        ]);$process->start();
        try{
            $deadline=microtime(true)+10;do{$ready=@stream_socket_client('tcp://'.$address,$errno,$error,0.1);if($ready){fclose($ready);break;}usleep(10000);}while(microtime(true)<$deadline&&$process->isRunning());self::assertNotFalse($ready);
            $get=function($query)use($address){$body=file_get_contents('http://'.$address.'/analysts/rotation'.$query,false,stream_context_create(['http'=>['ignore_errors'=>true,'timeout'=>10]]));self::assertNotFalse($body);return [$body,$http_response_header];};
            foreach(['?p=0','?p=abc','?p=-1','?p=','?p=%20','?p=0&r=1','?p=2&r=-5','?p=3&r=-1'] as $q){
                [$body,$headers]=$get($q);self::assertStringContainsString('404',$headers[0]);self::assertSame(479,strlen($body));self::assertSame('c870990950ca5802e260be6786d1e6a148b1acdfeed4fa9bb6acce744488c0b5',hash('sha256',$body));self::assertMatchesRegularExpression('/content-type: text\/html/i',implode("\n",$headers));self::assertStringNotContainsString('data-game-id',$body);
            }
            [$first,$h]=$get('?p=1');self::assertStringContainsString('200',$h[0]);self::assertStringContainsString('class="card" data-game-id="1"',$first);self::assertStringContainsString('推 讓分 +2.5',$first);
            [$alias]=$get('?p=1.5&r=10');self::assertSame($first,$alias);
            foreach([1000001,99999999] as $page){[$body,$h]=$get('?p='.$page);self::assertStringContainsString('200',$h[0]);self::assertStringNotContainsString('class="card" data-game-id=',$body);self::assertStringContainsString('第 '.$page.' 頁',$body);}
            [$body,$h]=$get('?p=0&r=0');self::assertStringContainsString('200',$h[0]);self::assertStringContainsString('第 0 頁',$body);
        }finally{$process->stop(0);self::assertFalse($process->isRunning());}
    }
}
