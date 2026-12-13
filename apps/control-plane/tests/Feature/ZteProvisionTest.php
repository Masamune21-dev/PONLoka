<?php

namespace Tests\Feature;

use App\Application\Commands\OltConnection;
use App\Infrastructure\Agent\ZtePlan;
use App\Infrastructure\Agent\ZteProvision;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ZteProvisionTest extends TestCase
{
    public function test_invalid_advanced_configuration_is_rejected_before_provisioning(): void
    {
        $data = ['serial' => 'ZTEG00000001', 'type' => 'LAB', 'name' => 'Customer', 'advanced' => [
            'tconts' => [['id' => 1, 'profile' => 'LAB']],
            'gemports' => [['id' => 1, 'tcont' => 1]],
            'service_ports' => [['id' => 1, 'vport' => 1, 'user_vlan' => 10, 'vlan' => 11]],
            'services' => [['name' => 'NET', 'gem' => 1, 'mode' => 'transparent']],
        ]];
        $this->assertContains('service NET gemport 1', ZtePlan::register($data, '1/1', 1));
        foreach ([
            'gemports.0.tcont' => 2, 'services.0.gem' => 3, 'tconts.1' => $data['advanced']['tconts'][0],
            'tconts.0.profile' => "bad\nexit", 'services.0.mode' => 'vlanpri', 'remote_ont' => true,
            'tr069' => true, 'wan_ips.0' => ['id' => 1, 'mode' => 'pppoe', 'host' => 1],
        ] as $field => $value) {
            $invalid = $data;
            data_set($invalid, 'advanced.'.$field, $value);
            try {
                ZtePlan::register($invalid, '1/1', 1);
                $this->fail("Accepted invalid $field");
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }
    }

    public function test_profile_types_and_command_validation(): void
    {
        foreach ([
            'ONU' => [[], 'onu-type LAB gpon'],
            'Traffic' => [['sir' => 512, 'pir' => 1024], 'profile traffic LAB sir 512 pir 1024'],
            'T-CONT' => [['type' => 4, 'maximum' => 10000], 'profile tcont LAB type 4 maximum 10000'],
            'VLAN' => [['tag' => 'tag', 'pri' => 0, 'vlan' => 11], 'onu profile vlan LAB tag-mode tag cvlan 11 pri 0'],
            'IP' => [['gateway' => '192.0.2.1', 'dns' => '192.0.2.2'], 'onu profile ip LAB gateway 192.0.2.1 primary-dns 192.0.2.2'],
        ] as $kind => [$attrs,$line]) {
            $attrs += ['kind' => $kind, 'name' => 'LAB'];
            $this->assertSame($line, ZtePlan::profile($attrs, false)[1]);
            $this->assertStringStartsWith('no ', ZtePlan::profile($attrs, true)[1]);
        }
        $this->expectException(ValidationException::class);
        ZtePlan::profile(['kind' => 'ONU', 'name' => "LAB\nexit"], false);
    }

    public function test_telnet_executes_only_expected_steps_and_aborts_on_error(): void
    {
        $script = <<<'PHP'
        $server=stream_socket_server('tcp://127.0.0.1:0');
        echo explode(':',stream_socket_get_name($server,false))[1]."\n";
        $client=stream_socket_accept($server,4);
        stream_set_timeout($client,4);
        fwrite($client,'Username: ');
        $steps=['lab'=>'Password: ','token'=>'LAB#','terminal length 0'=>'LAB#',"conf t"=>"%Info 20272: Enter configuration commands, one per line. End with CTRL/Z.\r\nLAB(config)#",'gpon'=>'LAB(config-gpon)#','profile traffic LAB sir 128 pir 512'=>'LAB(config-gpon)#','exit'=>'LAB(config)#','end'=>'LAB#'];
        foreach($steps as $line=>$prompt){
            if(trim(fgets($client))!==$line)exit(2);
            if($argv[1]==='reject'&&str_starts_with($line,'profile')){
                fwrite($client,"\r\n%Error\r\nLAB(config-gpon)#");
                if(fgets($client)!==false)exit(3);
                exit;
            }
            fwrite($client,"\r\n".$prompt);
        }
        PHP;
        $key = tempnam(sys_get_temp_dir(), 'olt-');
        try {
            config(['monitoring.olt_key' => $key]);
            file_put_contents($key, random_bytes(32));
            foreach (['accept', 'reject'] as $mode) {
                $process = proc_open([PHP_BINARY, '-r', $script, $mode], [1 => ['pipe', 'w']], $pipes);
                $device = (object) ['ip' => '127.0.0.1', 'cli_port' => (int) fgets($pipes[1]), 'cli_secret' => OltConnection::cipher()->encryptString(json_encode(['username' => 'lab', 'password' => 'token']))];
                try {
                    $result = (new ZteProvision)->sessionFor($device, function ($send) {
                        ZteProvision::apply(['gpon', 'profile traffic LAB sir 128 pir 512', 'exit'], $send);

                        return ['sent'];
                    });
                    $this->assertSame('accept', $mode);
                    $this->assertSame(['sent'], $result);
                } catch (\DomainException $e) {
                    $this->assertSame('reject', $mode);
                    $this->assertSame('cli', $e->getMessage());
                } finally {
                    fclose($pipes[1]);
                    $this->assertSame(0, proc_close($process));
                }
            }
        } finally {
            unlink($key);
        }
    }
}
