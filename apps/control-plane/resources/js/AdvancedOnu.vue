<script setup lang="ts">
import ConfigRows from "./ConfigRows.vue";
import { wanIp, nextId, type Config } from "./advancedOnu";
import { Link } from "@inertiajs/vue3";
const p = defineProps<{ config: Config; en: boolean; url: string }>();
const c = p.config;
const t = (a: string, b: string) => (p.en ? b : a);
function addGem() {
    const id = nextId(c.gemports);
    c.gemports.push({
        id,
        name: String(id),
        tcont: c.tconts.find((r) => r.id === id)?.id ?? c.tconts[0].id,
        traffic_up: "",
        traffic_down: "",
    });
}
function addPort() {
    const id = nextId(c.service_ports);
    c.service_ports.push({ id, vport: id, user_vlan: "", vlan: "" });
}
function addService() {
    let id = 1;
    while (c.services.some((r) => r.name === "Service" + id)) id++;
    const port = c.service_ports[c.services.length];
    const gem = c.gemports[c.services.length] ?? c.gemports[0];
    c.services.push({
        name: "Service" + id,
        mode: "vlanpri",
        gem: gem.id,
        cos: 0,
        vlan: port?.vlan ?? "",
    });
}
function addUni() {
    for (const port_type of ["eth", "wifi", "veip"]) {
        for (let port = 1; port <= 8; port++)
            if (
                !c.vlan_ports.some(
                    (r) => r.port_type === port_type && r.port === port,
                )
            ) {
                c.vlan_ports.push({
                    port_type,
                    port,
                    mode: "tag",
                    def_vlan: "",
                    priority: "",
                });
                return;
            }
    }
}
</script>
<template>
    <div class="advanced">
        <ConfigRows
            title="T-CONT"
            :rows="c.tconts"
            :max="8"
            :en="en"
            @add="
                c.tconts.push({
                    id: nextId(c.tconts),
                    name: String(nextId(c.tconts)),
                    profile: '',
                    gap: 'mode0',
                })
            "
            @remove="c.tconts.splice($event, 1)"
        >
            <template #hint
                ><small
                    >{{
                        t(
                            "Pilih profil dari OLT atau ketik namanya.",
                            "Select a profile from the OLT or type its name.",
                        )
                    }}
                    <Link
                        :href="url + '/profiles'"
                        target="_blank"
                        rel="noopener"
                        >{{ t("Profil layanan", "Service profiles") }}</Link
                    ></small
                ></template
            >
            <template #default="{ row: r }">
                <label
                    >ID<input
                        type="number"
                        min="1"
                        max="8"
                        required
                        v-model.number="r.id"
                /></label>
                <label
                    >{{ t("Nama", "Name")
                    }}<input maxlength="64" v-model.trim="r.name"
                /></label>
                <label
                    >{{ t("Profil", "Profile")
                    }}<input list="T-CONT" required v-model.trim="r.profile"
                /></label>
                <label
                    >Gap<input
                        v-model.trim="r.gap"
                        pattern="mode[0-9]"
                        placeholder="mode0"
                /></label>
            </template>
        </ConfigRows>
        <ConfigRows
            title="GEM Port"
            :rows="c.gemports"
            :max="128"
            :en="en"
            @add="addGem"
            @remove="c.gemports.splice($event, 1)"
            v-slot="{ row: r }"
        >
            <label
                >ID<input
                    type="number"
                    required
                    min="1"
                    max="128"
                    v-model.number="r.id"
            /></label>
            <label
                >{{ t("Nama", "Name")
                }}<input v-model.trim="r.name" maxlength="64"
            /></label>
            <label class="pair"
                >T-CONT<select required v-model.number="r.tcont">
                    <option v-for="(tc, i) in c.tconts" :key="i" :value="tc.id">
                        {{ tc.id }} · {{ tc.profile || tc.name }}
                    </option>
                </select></label
            >
            <label class="pair"
                >Traffic upstream<input
                    list="Traffic"
                    v-model.trim="r.traffic_up"
            /></label>
            <label class="pair"
                >Traffic downstream<input
                    list="Traffic"
                    :required="!!r.traffic_up"
                    v-model.trim="r.traffic_down"
            /></label>
        </ConfigRows>
        <ConfigRows
            title="Service-port"
            :rows="c.service_ports"
            :max="128"
            :en="en"
            @add="addPort"
            @remove="c.service_ports.splice($event, 1)"
            v-slot="{ row: r }"
        >
            <label
                >ID<input
                    type="number"
                    required
                    min="1"
                    max="128"
                    v-model.number="r.id"
            /></label>
            <label
                >VPort<input
                    type="number"
                    required
                    min="1"
                    max="128"
                    v-model.number="r.vport"
            /></label>
            <label
                >User VLAN<input
                    type="number"
                    required
                    min="1"
                    max="4094"
                    v-model="r.user_vlan"
            /></label>
            <label
                >VLAN<input
                    type="number"
                    required
                    min="1"
                    max="4094"
                    v-model="r.vlan"
            /></label>
        </ConfigRows>
        <ConfigRows
            :title="t('Layanan', 'Service')"
            :rows="c.services"
            :max="128"
            :en="en"
            @add="addService"
            @remove="c.services.splice($event, 1)"
            v-slot="{ row: r }"
        >
            <label class="pair"
                >{{ t("Nama layanan", "Service name")
                }}<input required v-model.trim="r.name" maxlength="64"
            /></label>
            <label class="pair"
                >Mode<select v-model="r.mode">
                    <option value="vlanpri">VLAN + Priority</option>
                    <option value="transparent">Transparent</option>
                </select></label
            >
            <label class="pair"
                >GEM<select v-model.number="r.gem" required>
                    <option v-for="(g, i) in c.gemports" :key="i" :value="g.id">
                        {{ g.id }} · T-CONT {{ g.tcont }}
                    </option>
                </select></label
            >
            <template v-if="r.mode === 'vlanpri'"
                ><label
                    >CoS<input
                        type="number"
                        min="0"
                        max="7"
                        required
                        v-model.number="r.cos"
                /></label>
                <label
                    >VLAN<input
                        type="number"
                        min="1"
                        max="4094"
                        required
                        v-model="r.vlan" /></label
            ></template>
        </ConfigRows>
        <ConfigRows
            title="UNI VLAN"
            optional
            :rows="c.vlan_ports"
            :max="24"
            :en="en"
            @add="addUni"
            @remove="c.vlan_ports.splice($event, 1)"
            v-slot="{ row: r }"
        >
            <label
                >{{ t("Jenis", "Type")
                }}<select v-model="r.port_type">
                    <option value="eth">Ethernet</option>
                    <option value="wifi">WiFi</option>
                    <option value="veip">VEIP</option>
                </select></label
            >
            <label
                >Port<input
                    v-model.number="r.port"
                    type="number"
                    min="1"
                    max="8"
                    required
            /></label>
            <label class="pair"
                >Mode<select v-model="r.mode">
                    <option
                        v-for="m in ['tag', 'hybrid', 'trunk', 'transparent']"
                        :key="m"
                    >
                        {{ m }}
                    </option>
                </select></label
            >
            <template v-if="['tag', 'hybrid'].includes(r.mode)">
                <label class="pair"
                    >Default VLAN<input
                        v-model="r.def_vlan"
                        type="number"
                        min="1"
                        max="4094"
                /></label>
                <label class="pair"
                    >Priority<input
                        v-model="r.priority"
                        type="number"
                        min="0"
                        max="7"
                /></label>
            </template>
        </ConfigRows>
        <ConfigRows
            title="WAN-IP"
            optional
            :rows="c.wan_ips"
            :max="8"
            :en="en"
            @add="c.wan_ips.push(wanIp(nextId(c.wan_ips)))"
            @remove="c.wan_ips.splice($event, 1)"
        >
            <template #hint
                ><small>{{
                    t(
                        "Kosongkan untuk bridge. OLT membentuk binding dari konfigurasi WAN-IP.",
                        "Leave empty for bridge. The OLT derives bindings from WAN-IP.",
                    )
                }}</small></template
            >
            <template #default="{ row: w }">
                <label
                    >ID<input
                        type="number"
                        min="1"
                        max="8"
                        required
                        v-model.number="w.id"
                /></label>
                <label
                    >Host<input
                        type="number"
                        min="1"
                        max="16"
                        required
                        v-model.number="w.host"
                /></label>
                <label
                    >Mode<select v-model="w.mode">
                        <option value="pppoe">PPPoE</option>
                        <option value="dhcp">DHCP</option>
                        <option value="static">Static IP</option>
                    </select></label
                >
                <label
                    >VLAN profile<input
                        list="VLAN"
                        v-model.trim="w.vlan_profile"
                /></label>
                <template v-if="w.mode === 'pppoe'">
                    <label class="pair"
                        >Username PPPoE<input
                            autocomplete="off"
                            required
                            v-model.trim="w.pppoe_username"
                    /></label>
                    <label class="pair"
                        >Password PPPoE<input
                            type="password"
                            autocomplete="new-password"
                            required
                            v-model="w.pppoe_password"
                    /></label>
                </template>
                <template v-if="w.mode === 'static'">
                    <label
                        >IP profile<input
                            list="IP"
                            required
                            v-model.trim="w.ip_profile"
                    /></label>
                    <label class="pair"
                        >IPv4<input required v-model.trim="w.static_ip"
                    /></label>
                    <label
                        >Prefix<input
                            type="number"
                            required
                            min="1"
                            max="32"
                            v-model.number="w.static_mask_length"
                    /></label>
                </template>
                <label class="toggle pair"
                    ><input type="checkbox" v-model="w.ping_response" />Ping
                    response</label
                >
                <label class="toggle pair"
                    ><input
                        type="checkbox"
                        v-model="w.traceroute_response"
                    />Traceroute response</label
                >
            </template>
        </ConfigRows>
        <section class="panel management">
            <h2>{{ t("Manajemen ONU", "ONU management") }}</h2>
            <label class="toggle"
                ><input type="checkbox" v-model="c.tr069" />TR-069 · ACS</label
            >
            <div class="settings" v-if="c.tr069">
                <label class="wide-field"
                    >ACS URL<input type="url" required v-model.trim="c.acs_url"
                /></label>
                <label
                    >Username ACS<input
                        autocomplete="off"
                        required
                        v-model.trim="c.acs_username"
                /></label>
                <label
                    >Password ACS<input
                        type="password"
                        autocomplete="new-password"
                        required
                        v-model="c.acs_password"
                /></label>
            </div>
            <label class="toggle"
                ><input type="checkbox" v-model="c.remote_ont" />Remote
                ONT</label
            >
            <div class="settings" v-if="c.remote_ont">
                <label
                    >ID<input
                        type="number"
                        min="1"
                        max="4095"
                        required
                        v-model.number="c.remote_ont_id"
                /></label>
                <label
                    >Mode<select v-model="c.remote_ont_mode">
                        <option>forward</option>
                        <option>discard</option>
                    </select></label
                >
                <label
                    >{{ t("Protokol", "Protocol")
                    }}<select v-model="c.remote_ont_protocol">
                        <option
                            v-for="protocol in [
                                'web',
                                'telnet',
                                'ssh',
                                'ftp',
                                'tftp',
                                'snmp',
                            ]"
                            :key="protocol"
                        >
                            {{ protocol }}
                        </option>
                    </select></label
                >
            </div>
        </section>
    </div>
</template>
<style scoped>
.advanced,
.management,
.settings,
label {
    display: grid;
    gap: var(--card-gap);
    min-width: 0;
    grid-template-columns: minmax(0, 1fr);
}
.management {
    padding: 16px;
}
.settings {
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 180px), 1fr));
    gap: 12px;
}
.wide-field {
    grid-column: 1/-1;
}
label {
    gap: 5px;
    font-weight: 600;
    font-size: 13px;
    align-content: start;
}
small {
    margin-top: 6px;
    color: var(--muted);
}
input,
select {
    width: 100%;
    font-weight: 400;
    font-size: 14px;
    min-width: 0;
    padding-inline: 9px;
}
.toggle {
    display: flex;
    align-items: center;
    gap: 9px;
    cursor: pointer;
    min-height: 32px;
}
.toggle input {
    accent-color: var(--accent);
    width: 18px;
    height: 18px;
    min-width: 18px;
    min-height: 18px;
}
@container (min-width:641px) {
    .pair {
        grid-column: span 2;
    }
}
</style>
