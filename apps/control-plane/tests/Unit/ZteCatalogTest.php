<?php

namespace Tests\Unit;

use App\Infrastructure\Agent\ZteCatalog;
use App\Infrastructure\Agent\ZteLoginCheck;
use PHPUnit\Framework\TestCase;

class ZteCatalogTest extends TestCase
{
    public function test_invalid_fields_are_not_stored(): void
    {
        $this->assertSame([], ZteCatalog::parse('IP', "Profile name: bad\nGateway: 300.2.2.1"));
        $this->assertSame([], ZteCatalog::parse('VLAN', "Profile name: bad\nCVLAN priority: 5"));
        $this->assertSame([], ZteCatalog::parse('T-CONT', 'Profile name: truncated'));
    }

    public function test_fixed_catalog_session_and_truncation(): void
    {
        $script = <<<'SCRIPT'
    $listener=stream_socket_server('tcp://127.0.0.1:0');
    echo explode(':',stream_socket_get_name($listener,false))[1]."\n";
    $client=stream_socket_accept($listener,4);
    stream_set_timeout($client,3);
    fwrite($client,'Username: ');
    foreach(['operator'=>'Password: ','test-token'=>"\r\nLAB#",'show gpon profile tcont'=>"Profile name: gold\r\n4 0 0 9000\r\nLAB#",'show gpon onu profile vlan'=>"Profile name: internet\r\n--More--",'show gpon onu profile ip'=>"Profile name: wan\r\nGateway: 192.0.2.1\r\nLAB#",'show onu-type'=>"ONU type name: test\r\nPON type: GPON\r\nLAB#","show gpon profile traffic"=>"Profile name: gold\r\n100 200 0 0\r\nLAB#"] as $expected=>$response){
        if(trim(fgets($client))!==$expected)exit(2);
        if($argv[1]==='partial' && $expected==='show onu-type')break;
        fwrite($client,$response);
        if(str_contains($response,'--More--')){
            if(fread($client,1)!==' ')exit(3);
            fwrite($client,"CVLAN: 123\r\nTag mode: tag\r\nLAB#");
        }
    }
    fclose($client);
SCRIPT;
        foreach (['full', 'partial'] as $mode) {
            $child = proc_open([PHP_BINARY, '-r', $script, $mode], [1 => ['pipe', 'w']], $pipes);
            $port = (int) fgets($pipes[1]);
            $rows = (new ZteLoginCheck)->catalog('127.0.0.1', $port, ['username' => 'operator', 'password' => 'test-token']);
            fclose($pipes[1]);
            $this->assertSame(0, proc_close($child));
            if ($mode === 'partial') {
                $this->assertSame([], $rows);
            } else {
                $this->assertCount(5, $rows);
                $this->assertSame('200', $rows[4]['details']['PIR']);
                $this->assertSame('9000', $rows[0]['details']['Max']);
                $this->assertSame('123', $rows[1]['details']['CVLAN']);
                $this->assertSame('192.0.2.1', $rows[2]['details']['Gateway']);
                $this->assertSame('GPON', $rows[3]['details']['PON']);
            }
        }
    }
}
