import json
import subprocess
import unittest
from pathlib import Path


class ReaderOutage(unittest.TestCase):
    def test_stage_and_allowlisted_resource_only(self):
        code = r"""
        require $argv[1];
        $out=[];
        foreach([[1226,'max_questions'],[1226,'max_user_connections'],[1226,'private'],
                 [1045,'private'],[2002,'private'],[9999,'private']] as [$number,$resource]){
            $e=new PDOException("private '$resource' resource");
            $e->errorInfo=['42000',$number,'private'];
            $out[]=readerFailure($e,$number===1226?'IDENTITY':'CONNECT');
        }
        $out[]=readerFailure(new RuntimeException('WRONG_READONLY_DB_ACTOR'),'IDENTITY');
        $out[]=readerFailure(new JsonException('private'),'CONFIG');
        echo json_encode($out);
        """
        worker = Path(__file__).resolve().parents[1] / 'db-worker.php'
        self.assertEqual(json.loads(subprocess.check_output(['php', '-r', code, str(worker)])), [
            'READONLY_DB_IDENTITY_1226_MAX_QUESTIONS',
            'READONLY_DB_IDENTITY_1226_MAX_USER_CONNECTIONS',
            'READONLY_DB_IDENTITY_1226', 'READONLY_DB_CONNECT_1045',
            'READONLY_DB_CONNECT_2002', 'READONLY_DB_CONNECT_PDO',
            'WRONG_READONLY_DB_ACTOR', 'READONLY_DB_CONFIG_FAILED',
        ])
