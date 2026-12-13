<?php
// Test-only worker: verified disposable socket, fixed SQL, metadata-only output.
$sock=$argv[1]??'';if(!preg_match('~^/tmp/ppb-concurrent-[a-f0-9]{12}/mysqld\.sock$~D',$sock))exit(2);
try{
    $pdo=new PDO('mysql:unix_socket='.$sock.';dbname=mysql;charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $data=json_decode(fgets(STDIN),true);if(!is_string($data['hash']??null)||!preg_match('/^[a-f0-9]{64}$/D',$data['hash']))exit(2);
    echo "attempting\n";fflush(STDOUT);
    $q=$pdo->prepare('INSERT INTO ppb_line_bindings(provider_id,channel_id,user_hash,analyst_id) VALUES(?,?,?,?)');$q->execute(['300','301',$data['hash'],8]);echo "unexpected-success\n";exit(3);
}catch(PDOException $e){echo 'conflict:'.(int)($e->errorInfo[1]??0)."\n";exit(($e->errorInfo[1]??0)===1062?0:2);}
