<?php

namespace App\Infrastructure\Agent;

use DomainException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class ZtePlan
{
    public const TOKEN = 'regex:/^[A-Za-z0-9_.-]{1,64}$/D';

    public static function profile(array $d, bool $remove): array
    {
        $base = Validator::make($d, ['kind' => 'required|in:ONU,T-CONT,VLAN,IP,Traffic', 'name' => ['required', 'string', self::TOKEN]])->validate();
        $name = $base['name'];
        $kind = $base['kind'];
        $prefix = match ($kind) {
            'ONU' => 'onu-type','T-CONT' => 'profile tcont','VLAN' => 'onu profile vlan','IP' => 'onu profile ip','Traffic' => 'profile traffic'
        };
        $line = "$prefix $name";
        if (! $remove) {
            $rate = 'required|integer|between:64,9953280';
            $v = Validator::make($d, match ($kind) {
                'ONU' => ['notes' => ['nullable', 'string', 'regex:/^[a-zA-Z0-9_. -]{1,80}$/D']],
                'T-CONT' => ['type' => 'required|integer|between:1,5', 'maximum' => $rate],
                'Traffic' => ['sir' => $rate, 'pir' => $rate.'|gte:sir'],
                'VLAN' => ['vlan' => 'required|integer|between:1,4094', 'tag' => 'required|in:tag,untag,translate', 'pri' => 'required|integer|between:0,7'],
                'IP' => ['gateway' => 'required|ipv4', 'dns' => 'nullable|ipv4', 'dns2' => 'nullable|ipv4']
            })->validate();
            $line .= match ($kind) {
                'ONU' => ' gpon'.(empty($v['notes']) ? '' : ' description "'.$v['notes'].'"'),
                'T-CONT' => sprintf(' type %d maximum %d', $v['type'], $v['maximum']),
                'Traffic' => sprintf(' sir %d pir %d', $v['sir'], $v['pir']),
                'VLAN' => sprintf(' tag-mode %s cvlan %d pri %d', $v['tag'], $v['vlan'], $v['pri']),
                'IP' => ' gateway '.$v['gateway'].(empty($v['dns']) ? '' : ' primary-dns '.$v['dns']).(empty($v['dns2']) ? '' : ' secondary-dns '.$v['dns2'])
            };
        }

        return [$kind === 'ONU' ? 'pon' : 'gpon', ($remove ? 'no ' : '').$line, 'exit'];
    }

    public static function register(array $d, string $port, int $id): array
    {
        $token = ['required', 'string', self::TOKEN];
        $option = ['nullable', 'string', self::TOKEN];
        $identity = [
            'serial' => ['required', 'string', 'regex:/^[A-Z0-9]{12,16}$/D'], 'type' => $token,
            'name' => ['required', 'string', 'regex:/^[a-zA-Z0-9_. -]{1,64}$/D'],
            'description' => ['nullable', 'string', 'regex:/^[a-zA-Z0-9_. ()-]{1,100}$/D'],
        ];
        if (array_key_exists('advanced', $d)) {
            $v = Validator::make($d, $identity + ['advanced' => 'required|array'])->validate();
            [$if, $mng] = ZteAdvancedRegistration::blocks($v['advanced']);
            return self::create($port, $id, $v['type'], $v['serial'], [
                'name '.$v['name'], 'description '.($v['description'] ?? $v['name']), ...$if,
            ], $mng);
        }
        $v = Validator::make($d, $identity + [
            'services' => 'required|array|list|min:1|max:8',
            'services.*.tcont' => $token, 'services.*.service' => [...$token, 'distinct'],
            'services.*.vlan' => 'required|integer|distinct|between:1,4094',
            'services.*.user' => 'nullable|integer|between:1,4094',
            'services.*.up' => $option, 'services.*.down' => $option,
            'wan' => 'required|in:bridge,dhcp,pppoe,static', 'vlan_profile' => $option,
            'username' => ['required_if:wan,pppoe', 'nullable', 'string', 'regex:/^[a-zA-Z0-9_.@+-]{1,64}$/D'],
            'password' => ['required_if:wan,pppoe', 'nullable', 'string', 'regex:/^[a-zA-Z0-9_.@!+$-]{1,64}$/D'],
            'ip_profile' => ['required_if:wan,static', ...$option],
            'ip' => 'required_if:wan,static|nullable|ipv4', 'mask' => 'required_if:wan,static|nullable|ipv4',
        ])->validate();
        $bridge = $v['wan'] === 'bridge';
        $if = ['name '.$v['name'], 'description '.($v['description'] ?? $v['name'])];
        $mng = [];
        foreach ($v['services'] as $i => $row) {
            $n = $i + 1;
            $vlan = (int) $row['vlan'];
            $user = (int) ($row['user'] ?? $vlan);
            $if[] = "tcont $n name $n profile ".$row['tcont'];
            $if[] = "gemport $n name $n tcont $n";
            if (! empty($row['up']) || ! empty($row['down'])) {
                if (empty($row['up']) || empty($row['down'])) {
                    throw ValidationException::withMessages(['services' => 'Isi profil upstream dan downstream.']);
                }
                $if[] = "gemport $n traffic-limit upstream ".$row['up'].' downstream '.$row['down'];
            }
            $if[] = "encrypt $n enable downstream";
            if ($bridge) {
                $if[] = "switchport mode hybrid vport $n";
            }
            $if[] = "service-port $n vport $n user-vlan $user vlan $vlan";
            $mng[] = 'service '.$row['service'].($bridge ? ' type internet' : '')." gemport $n cos 0 vlan $vlan";
        }
        if (! $bridge) {
            $wan = match ($v['wan']) {
                'dhcp' => 'dhcp',
                'pppoe' => 'pppoe username '.$v['username'].' password '.$v['password'],
                'static' => 'static ip-profile '.$v['ip_profile'].' ip-address '.$v['ip'].' mask '.$v['mask']
            };
            $mng[] = 'wan-ip 1 mode '.$wan.(empty($v['vlan_profile']) ? '' : ' vlan-profile '.$v['vlan_profile']).' host 1';
        }

        return self::create($port, $id, $v['type'], $v['serial'], $if, $mng);
    }

    private static function create(string $port, int $id, string $type, string $serial, array $if, array $mng): array
    {
        $onu = "gpon-onu_1/$port:$id";

        return ["interface gpon-olt_1/$port", "onu $id type $type sn $serial", 'exit', "interface $onu", ...$if, 'exit', "pon-onu-mng $onu", ...$mng, 'exit'];
    }

    // Never replay unparsed output or masked passwords from the OLT.
    public static function copy(string $port, int $id, object $src, callable $read): array
    {
        $sn = $src->serial;
        $base = "1/$src->slot/$src->port";
        $onu = "gpon-onu_$base:$src->onu_index";
        $olt = $read("show running-config interface gpon-olt_$base");
        if (! preg_match("/^\\h*onu $src->onu_index type ([a-zA-Z0-9_.-]+) sn $sn\\h*\\r?$/mi", $olt, $match)) {
            throw new DomainException('source_changed');
        }
        $groups = [];
        foreach (["show running-config interface $onu" => "interface $onu", "show onu running config $onu" => "pon-onu-mng $onu"] as $cmd => $header) {
            $rows = [];
            $started = false;
            foreach (preg_split('/[\r\n]+/', $read($cmd)) as $line) {
                $line = trim($line);
                if (! $started) {
                    $started = $line === $header;

                    continue;
                }
                if (in_array($line, ['!', 'exit', 'end'], true)) {
                    break;
                }
                // C300 derives WAN service bindings from wan-ip and rejects a replay of this display line.
                if ($line === '' || preg_match('/^wan \d+ service [\w.-]+$/D', $line)) {
                    continue;
                }
                if (! preg_match('~^(?:name|description|tcont|gemport|encrypt|switchport|service-port|service|wan-ip|vlan|remote-ont|security-mgmt|flow|qos|port|dhcp-ip|ip-host|multicast|igmp|tr069-mgmt|tr069-server|voip|eth|wifi|ssid|vport|sn-bind|management|fec|traffic-limit|onu-profile) [a-zA-Z0-9_.:/ ()@+$,!%-]{1,250}$~D', $line) || preg_match('/\b(?:cipher|encrypted|hide|hidden|masked)\b/i', $line)) {
                    throw new DomainException('unsupported_config');
                }
                $rows[] = $line;
            }
            if (! $rows || count($rows) > 120) {
                throw new DomainException('unsupported_config');
            }
            $groups[] = $rows;
        }

        return self::create($port, $id, $match[1], $sn, ...$groups);
    }
}
