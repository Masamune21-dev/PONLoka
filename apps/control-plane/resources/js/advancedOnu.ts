export function wanIp(id: number) {
    return {
        id,
        mode: "pppoe",
        host: id,
        vlan_profile: "",
        pppoe_username: "",
        pppoe_password: "",
        ip_profile: "",
        static_ip: "",
        static_mask_length: 24,
        ping_response: false,
        traceroute_response: false,
    };
}
export function newConfig() {
    return {
        tconts: [{ id: 1, name: "1", profile: "", gap: "mode0" }],
        gemports: [
            { id: 1, name: "1", tcont: 1, traffic_up: "", traffic_down: "" },
        ],
        service_ports: [{ id: 1, vport: 1, user_vlan: "", vlan: "" }],
        services: [
            { name: "Internet", mode: "vlanpri", gem: 1, cos: 0, vlan: "" },
        ],
        vlan_ports: [] as {
            port_type: string;
            port: number;
            mode: string;
            def_vlan: string;
            priority: string;
        }[],
        wan_ips: [] as ReturnType<typeof wanIp>[],
        tr069: false,
        acs_url: "",
        acs_username: "",
        acs_password: "",
        remote_ont: false,
        remote_ont_id: 1,
        remote_ont_mode: "forward",
        remote_ont_protocol: "web",
    };
}
export type Config = ReturnType<typeof newConfig>;
export function nextId(rows: { id: number }[]) {
    let n = 1;
    while (rows.some((r) => r.id === n)) n++;
    return n;
}
export function problem(c: Config, en: boolean) {
    for (const [title, ids] of [
        ["T-CONT", c.tconts.map((r) => r.id)],
        ["GEM", c.gemports.map((r) => r.id)],
        ["Service-port", c.service_ports.map((r) => r.id)],
        ["Service", c.services.map((r) => r.name.toLowerCase())],
        ["UNI", c.vlan_ports.map((r) => r.port_type + " " + r.port)],
        ["WAN-IP", c.wan_ips.map((r) => r.id)],
    ] as const) {
        if (new Set<string | number>(ids).size !== ids.length)
            return (
                title +
                (en
                    ? ": duplicate ID or name."
                    : " memiliki ID atau nama ganda.")
            );
    }
    for (const g of c.gemports)
        if (!c.tconts.some((t) => t.id === g.tcont))
            return (
                "GEM " +
                g.id +
                (en
                    ? " needs a valid T-CONT."
                    : " memerlukan T-CONT yang tersedia.")
            );
    for (const s of c.services)
        if (!c.gemports.some((g) => g.id === s.gem))
            return (
                s.name +
                (en ? " needs a valid GEM." : " memerlukan GEM yang tersedia.")
            );
    return "";
}
export function payload(c: Config, maskSecrets = false) {
    return {
        tconts: c.tconts,
        gemports: c.gemports,
        service_ports: c.service_ports,
        services: c.services.map((r) =>
            r.mode === "transparent"
                ? { name: r.name, mode: r.mode, gem: r.gem }
                : r,
        ),
        vlan_ports: c.vlan_ports.map((r) =>
            ["tag", "hybrid"].includes(r.mode)
                ? r
                : { port_type: r.port_type, port: r.port, mode: r.mode },
        ),
        wan_ips: c.wan_ips.map((w) => ({
            id: w.id,
            mode: w.mode,
            host: w.host,
            vlan_profile: w.vlan_profile,
            ping_response: w.ping_response,
            traceroute_response: w.traceroute_response,
            ...(w.mode === "pppoe"
                ? {
                      pppoe_username: w.pppoe_username,
                      pppoe_password: maskSecrets ? "MASKED" : w.pppoe_password,
                  }
                : {}),
            ...(w.mode === "static"
                ? {
                      ip_profile: w.ip_profile,
                      static_ip: w.static_ip,
                      static_mask_length: w.static_mask_length,
                  }
                : {}),
        })),
        ...(c.tr069
            ? {
                  tr069: true,
                  acs_url: c.acs_url,
                  acs_username: c.acs_username,
                  acs_password: maskSecrets ? "MASKED" : c.acs_password,
              }
            : {}),
        ...(c.remote_ont
            ? {
                  remote_ont: true,
                  remote_ont_id: c.remote_ont_id,
                  remote_ont_mode: c.remote_ont_mode,
                  remote_ont_protocol: c.remote_ont_protocol,
              }
            : {}),
    };
}
