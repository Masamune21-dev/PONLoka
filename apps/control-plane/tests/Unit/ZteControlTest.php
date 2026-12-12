<?php

namespace Tests\Unit;

use App\Infrastructure\Agent\TelnetIacFilter;
use App\Infrastructure\Agent\ZteControl;
use PHPUnit\Framework\TestCase;

final class ZteControlTest extends TestCase
{
    public function test_cli_requires_serial_matching_context_and_exact_confirmation(): void
    {
        $driver = new class extends ZteControl
        {
            public function run($socket, $action, $serial, $ok)
            {
                return $this->execute($socket, new TelnetIacFilter, 'LAB#', (object) ['slot' => 2, 'port' => 1, 'onu_index' => 5, 'serial' => $serial], $action, fn () => $ok);
            }
        };
        $script = <<<'SCRIPT'
    $listener=stream_socket_server('tcp://127.0.0.1:0');
    echo explode(':',stream_socket_get_name($listener,false))[1]."\n";
    $client=stream_socket_accept($listener,4);
    stream_set_timeout($client,4);
    $commands=['terminal length 0'=>'LAB#','show gpon onu detail-info gpon-onu_1/2/1:5'=>"ONU interface: gpon-onu_1/2/1:5\r\n Serial number: ABCD00000001\r\nLAB#"];
    if($argv[1]!=='serial'){
        $commands['conf t']='LAB(config)#';
        if($argv[1]==='delete'){
            $commands['interface gpon-olt_1/2/1']='LAB(config-if)#';
            $commands['no onu 5']='LAB(config-if)#';
        }else{
            $commands['pon-onu-mng gpon-onu_1/2/1:5']='LAB(gpon-onu-mng)#';
            if($argv[1]!=='verify'){
                $commands['reboot']=$argv[1]==='error'?"%Error 1\r\nLAB(gpon-onu-mng)#":"Confirm to reboot? [y/n]:";
                if($argv[1]!=='error')$commands['y']='LAB(gpon-onu-mng)#';
            }
        }
    }
    foreach($commands as $expected=>$response){
        if(trim((string)fgets($client))!==$expected)exit(2);
        fwrite($client,$expected."\r\n".$response);
    }
    if(fgets($client)!==false)exit(3);
SCRIPT;
        foreach (['serial' => 'mismatch', 'verify' => 'mismatch', 'reboot' => 'sent', 'delete' => 'sent', 'error' => 'unknown'] as $mode => $expected) {
            $child = proc_open([PHP_BINARY, '-r', $script, $mode], [1 => ['pipe', 'w']], $pipes);
            $port = (int) fgets($pipes[1]);
            $socket = stream_socket_client("tcp://127.0.0.1:$port");
            stream_set_timeout($socket, 1);
            $status = $driver->run($socket, $mode === 'delete' ? 'delete' : 'reboot', $mode === 'serial' ? 'ABCD00000002' : 'ABCD00000001', $mode !== 'verify');
            fclose($socket);
            fclose($pipes[1]);
            $this->assertSame(0, proc_close($child), $mode);
            $this->assertSame($expected,$status,$mode);
        }
    }
}
