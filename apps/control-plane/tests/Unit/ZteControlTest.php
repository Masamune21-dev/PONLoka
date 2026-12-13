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
    $mode=$argv[1];
    $detail="ONU interface: gpon-onu_1/2/1:5\r\n Serial number: ABCD00000001\r\nLAB#";
    $commands=['show gpon onu detail-info gpon-onu_1/2/1:5'=>match ($mode) {
        'paged'=>"gpon-onu_1/2/1:5 detail info:\r\n--More--",
        'conflict'=>"SN: ABCD00000002\r\n".$detail,
        'port_change'=>str_replace(':5',':6',$detail),
        'missing'=>"ONU interface: gpon-onu_1/2/1:5\r\nLAB#",
        'denied'=>"%Error 20200\r\nLAB#",
        default=>$detail,
    }];
    if(!in_array($mode,['serial','conflict','port_change','missing','denied'])){
        $info="%Info 20272: Enter configuration commands, one per line. End with CTRL/Z.\r\n";
        $commands['conf t']=match ($mode) {
            'config_error'=>"%Error\r\nLAB#",
            'banner_error'=>$info."%Error 20200\r\nLAB(config)#",
            'warning'=>$info."%Warning: allow others configure, must avoid conflict.\r\nLAB(config)#",
            'unknown_banner'=>"%Info 99999: Invalid command\r\nLAB(config)#",
            'banner','reboot'=>$info.'LAB(config)#',
            default=>'LAB(config)#',
        };
        if(in_array($mode,['config_error','banner_error','unknown_banner','warning'])){
            // Must stop before entering a port.
        }elseif(!in_array($mode,['reboot','verify','error'])){
            $commands['interface gpon-olt_1/2/1']=$mode==='port_error'?'OTHER(config-if)#':'LAB(config-if)#';
            if(!in_array($mode,['port_error','delete_verify'])){
                $commands['no onu 5']=$mode==='delete_error'?"%Error\r\nLAB(config-if)#":'LAB(config-if)#';
            }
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
        if($mode==='banner' && $expected==='conf t'){
            fwrite($client,$expected."\r\n%In");
            usleep(30000);
            fwrite($client,substr($response,3));
        }else{
            fwrite($client,$expected."\r\n".$response);
        }
        if($response!=='' && str_ends_with($response,'--More--')){
            if(fread($client,1)!==' ')exit(4);
            fwrite($client,"\r\n SN : ABCD00000001\r\nLAB#");
        }
    }
    if(fgets($client)!==false)exit(3);
SCRIPT;
        foreach (['serial' => 'mismatch', 'verify' => 'mismatch', 'reboot' => 'sent', 'delete' => 'sent', 'error' => 'unknown',
            'banner' => 'sent', 'banner_error' => 'cli_rejected', 'unknown_banner' => 'cli_rejected', 'warning' => 'cli_config_warning',
            'paged' => 'sent', 'conflict' => 'mismatch', 'port_change' => 'mismatch',
            'missing' => 'cli_identity', 'denied' => 'cli_detail', 'config_error' => 'cli_rejected',
            'port_error' => 'cli_port', 'delete_verify' => 'mismatch', 'delete_error' => 'unknown',
        ] as $mode => $expected) {
            $child = proc_open([PHP_BINARY, '-r', $script, $mode], [1 => ['pipe', 'w']], $pipes);
            $port = (int) fgets($pipes[1]);
            $socket = stream_socket_client("tcp://127.0.0.1:$port");
            stream_set_timeout($socket, 1);
            $status = $driver->run($socket, in_array($mode, ['reboot', 'verify', 'error']) ? 'reboot' : 'delete', $mode === 'serial' ? 'ABCD00000002' : 'ABCD00000001', ! in_array($mode, ['verify', 'delete_verify']));
            fclose($socket);
            fclose($pipes[1]);
            $this->assertSame(0, proc_close($child), $mode);
            $this->assertSame($expected,$status,$mode);
        }
    }
}
