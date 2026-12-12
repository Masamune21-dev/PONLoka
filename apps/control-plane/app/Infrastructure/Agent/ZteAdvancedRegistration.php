<?php

namespace App\Infrastructure\Agent;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class ZteAdvancedRegistration
{
    /** Build the interface and ONU management blocks for C300/C320 registration. */
    public static function blocks(array $input): array
    {
        $token = ['required', 'string', ZtePlan::TOKEN];
        $optional = ['nullable', 'string', ZtePlan::TOKEN];
        $vlan = 'required|integer|between:1,4094';
        $credential = 'regex:/^[A-Za-z0-9_.@!+$-]{1,64}$/D';
        foreach (['tr069', 'remote_ont'] as $flag) {
            if (array_key_exists($flag, $input) && ! is_bool($input[$flag])) {
                throw ValidationException::withMessages([$flag => 'Invalid toggle']);
            }
        }
        $config = Validator::make($input, [
            'tconts' => 'required|array|list|max:8',
            'tconts.*.id' => 'required|integer|between:1,8|distinct',
            'tconts.*.name' => $optional,
            'tconts.*.profile' => $token,
            'tconts.*.gap' => ['nullable', 'string', 'regex:/^mode[0-9]$/D'],
            'gemports' => 'required|array|list|max:128',
            'gemports.*.id' => 'required|integer|between:1,128|distinct',
            'gemports.*.name' => $optional,
            'gemports.*.tcont' => 'required|integer|between:1,8',
            'gemports.*.traffic_up' => $optional,
            'gemports.*.traffic_down' => ['required_with:gemports.*.traffic_up', ...$optional],
            'service_ports' => 'required|array|list|max:128',
            'service_ports.*.id' => 'required|integer|between:1,128|distinct',
            'service_ports.*.vport' => 'required|integer|between:1,128',
            'service_ports.*.user_vlan' => $vlan,
            'service_ports.*.vlan' => $vlan,
            'services' => 'required|array|list|max:128',
            'services.*.name' => [...$token, 'distinct:ignore_case'],
            'services.*.mode' => 'required|in:vlanpri,transparent',
            'services.*.gem' => 'required|integer|between:1,128',
            'services.*.cos' => 'required_if:services.*.mode,vlanpri|nullable|integer|between:0,7',
            'services.*.vlan' => 'required_if:services.*.mode,vlanpri|nullable|integer|between:1,4094',
            'vlan_ports' => 'array|list|max:24',
            'vlan_ports.*.port_type' => 'required|in:eth,wifi,veip',
            'vlan_ports.*.port' => 'required|integer|between:1,8',
            'vlan_ports.*.mode' => 'required|in:tag,hybrid,trunk,transparent',
            'vlan_ports.*.def_vlan' => 'nullable|integer|between:1,4094',
            'vlan_ports.*.priority' => 'nullable|integer|between:0,7',
            'wan_ips' => 'array|list|max:8',
            'wan_ips.*.id' => 'required|integer|between:1,8|distinct',
            'wan_ips.*.host' => 'required|integer|between:1,16',
            'wan_ips.*.mode' => 'required|in:dhcp,static,pppoe',
            'wan_ips.*.vlan_profile' => $optional,
            'wan_ips.*.pppoe_username' => ['required_if:wan_ips.*.mode,pppoe', 'nullable', 'string', 'regex:/^[A-Za-z0-9_.@+-]{1,64}$/D'],
            'wan_ips.*.pppoe_password' => ['required_if:wan_ips.*.mode,pppoe', 'nullable', 'string', $credential],
            'wan_ips.*.ip_profile' => ['required_if:wan_ips.*.mode,static', ...$optional],
            'wan_ips.*.static_ip' => 'required_if:wan_ips.*.mode,static|nullable|ipv4',
            'wan_ips.*.static_mask_length' => 'required_if:wan_ips.*.mode,static|nullable|integer|between:1,32',
            'wan_ips.*.ping_response' => 'boolean',
            'wan_ips.*.traceroute_response' => 'boolean',
            'tr069' => 'boolean',
            'acs_url' => ['required_if:tr069,true', 'nullable', 'url:http,https', 'max:255', 'regex:~^https?://[a-zA-Z0-9._:/%-]+$~D'],
            'acs_username' => ['required_if:tr069,true', 'nullable', 'string', $credential],
            'acs_password' => ['required_if:tr069,true', 'nullable', 'string', $credential],
            'remote_ont' => 'boolean',
            'remote_ont_id' => 'required_if:remote_ont,true|integer|between:1,4095',
            'remote_ont_mode' => 'required_if:remote_ont,true|in:forward,discard',
            'remote_ont_protocol' => 'required_if:remote_ont,true|in:web,telnet,ssh,ftp,tftp,snmp',
        ])->validate();

        $interface = $management = [];
        foreach ($config['tconts'] as $t) {
            $id = $t['id'];
            $name = isset($t['name']) ? ' name '.$t['name'] : '';
            $interface[] = "tcont $id$name profile ".$t['profile'];
            if (isset($t['gap'])) {
                $interface[] = "tcont $id gap ".$t['gap'];
            }
        }
        $tconts = array_column($config['tconts'], 'id');
        $gems = array_column($config['gemports'], 'id');
        foreach ($config['gemports'] as $g) {
            $id = $g['id'];
            if (! in_array($g['tcont'], $tconts)) {
                throw ValidationException::withMessages(['gemports' => "T-CONT untuk GEM $id tidak ditemukan."]);
            }
            $name = isset($g['name']) ? ' name '.$g['name'] : '';
            $interface[] = "gemport $id$name tcont ".$g['tcont'];
            if (isset($g['traffic_down'])) {
                $up = isset($g['traffic_up']) ? ' upstream '.$g['traffic_up'] : '';
                $interface[] = "gemport $id traffic-limit$up downstream ".$g['traffic_down'];
            }
        }
        foreach ($gems as $gem) {
            $interface[] = "encrypt $gem enable downstream";
        }
        foreach ($config['service_ports'] as $s) {
            $interface[] = "service-port {$s['id']} vport {$s['vport']} user-vlan {$s['user_vlan']} vlan {$s['vlan']}";
        }
        foreach ($config['services'] as $s) {
            if (! in_array($s['gem'], $gems)) {
                throw ValidationException::withMessages(['services' => 'GEM untuk layanan '.$s['name'].' tidak ditemukan.']);
            }
            $tags = $s['mode'] === 'transparent' ? '' : " cos {$s['cos']} vlan {$s['vlan']}";
            $management[] = "service {$s['name']} gemport {$s['gem']}$tags";
        }
        $seen = [];
        foreach ($config['vlan_ports'] ?? [] as $u) {
            $uni = ($u['port_type'] === 'veip' ? 'veip_' : $u['port_type'].'_0/').$u['port'];
            if (isset($seen[$uni])) {
                throw ValidationException::withMessages(['vlan_ports' => "Port UNI $uni digunakan dua kali."]);
            }
            $seen[$uni] = true;
            $line = "vlan port $uni mode ".$u['mode'];
            if (in_array($u['mode'], ['tag', 'hybrid'], true)) {
                if (isset($u['def_vlan'])) {
                    $line .= ' def-vlan '.$u['def_vlan'];
                }
                if (isset($u['priority'])) {
                    $line .= ' priority '.$u['priority'];
                }
            }
            $management[] = $line;
        }
        // C300 derives WAN bindings from wan-ip. The displayed "wan ... service" is not an input command.
        foreach ($config['wan_ips'] ?? [] as $w) {
            $id = $w['id'];
            $mode = match ($w['mode']) {
                'dhcp' => 'dhcp',
                'pppoe' => "pppoe username {$w['pppoe_username']} password {$w['pppoe_password']}",
                'static' => "static ip-profile {$w['ip_profile']} ip-address {$w['static_ip']} mask ".long2ip(-1 << (32 - $w['static_mask_length'])),
            };
            $profile = isset($w['vlan_profile']) ? ' vlan-profile '.$w['vlan_profile'] : '';
            $management[] = "wan-ip $id mode $mode$profile host ".$w['host'];
            $ping = ! empty($w['ping_response']) ? 'enable' : 'disable';
            $trace = ! empty($w['traceroute_response']) ? 'enable' : 'disable';
            if ($ping === 'enable' || $trace === 'enable') {
                $management[] = "wan-ip $id ping-response $ping traceroute-response $trace";
            }
        }
        if (! empty($config['tr069'])) {
            $management[] = 'tr069-mgmt 1 state unlock';
            $management[] = "tr069-mgmt 1 acs {$config['acs_url']} validate basic username {$config['acs_username']} password {$config['acs_password']}";
        }
        if (! empty($config['remote_ont'])) {
            $management[] = "security-mgmt {$config['remote_ont_id']} state enable mode {$config['remote_ont_mode']} protocol {$config['remote_ont_protocol']}";
        }

        return [$interface, $management];
    }
}
