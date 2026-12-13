<script setup lang="ts">
import TrafficChart from "./TrafficChart.vue";
import OpticalModule, { type Optics } from "./OpticalModule.vue";
import { wibStamp } from "./time";
import { computed, nextTick, ref, watch } from "vue";
import { useProvision } from "./provision";
import type { Connection } from "./OltStatus.vue";
import {
    ChartNoAxesCombined,
    Network,
    RefreshCw,
    Link2,
    Unlink,
    ScanEye,
} from "@lucide/vue";
const p = defineProps<{ url: string; connection: Connection; en: boolean }>();
const t = (a: string, b: string) => (p.en ? b : a);
const { busy, run } = useProvision(p.url, p.en);
type Uplink = {
    name: string;
    link: string;
    speed: string;
    admin: string;
    mode: string;
    duplex: string;
    native: string;
    vlans: number[];
    optics?: Optics;
};
const manual = ref<Uplink[]>([]);
const items = computed(() =>
    manual.value.length ? manual.value : (p.connection.uplinks ?? []),
);
const online = computed(
    () => items.value.filter((i) => i.link.toLowerCase() === "up").length,
);
const traffic = ref("");
const graph = ref<HTMLDivElement>();
async function showTraffic(name: string) {
    traffic.value = traffic.value === name ? "" : name;
    await nextTick();
    graph.value?.scrollIntoView({ block: "nearest" });
}
const detail = ref<HTMLElement>();
watch(
    () => p.connection.uplinks_at,
    () => {
        manual.value = [];
    },
);
const selectedPort = (name: string) =>
    /^x?gei_1\/\d+\/\d+$/.test(name) && p.connection.cli_transport === "telnet";
const selected = ref<Uplink>(),
    iface = ref(""),
    vid = ref<number>(),
    q = ref("");
async function load() {
    const res = await run(
        "uplinks",
        {},
        t("Baca daftar uplink?", "Read uplinks?"),
        p.connection.ip + " · show interface port-status",
        true,
    );
    if (res) {
        manual.value = res.items;
        selected.value = undefined;
    }
}
async function inspect(name: string) {
    const res = await run(
        "uplink",
        { interface: name },
        t("Baca detail uplink?", "Read uplink details?"),
        p.connection.ip + " · " + name + " · SFP & VLAN",
        true,
    );
    if (res) {
        selected.value = res;
        iface.value = name;
        await nextTick();
        detail.value?.scrollIntoView({ block: "start" });
        q.value = "";
        vid.value = undefined;
    }
}
async function change(bind: boolean, vlan: number) {
    const name = selected.value!.name;
    const res = await run(
        bind ? "bind" : "unbind",
        { interface: name, vlan },
        (bind ? "Bind" : "Unbind") + " VLAN " + vlan + "?",
        p.connection.ip +
            " · " +
            name +
            " · VLAN " +
            vlan +
            " (tagged)\n" +
            (bind
                ? t(
                      "Gunakan VLAN yang sudah dibuat di OLT.",
                      "Use an existing VLAN.",
                  )
                : t(
                      "Layanan yang melewati VLAN ini dapat terputus.",
                      "Services on this VLAN may be interrupted.",
                  )),
    );
    if (res) {
        selected.value = { ...res, optics: selected.value?.optics };
        vid.value = undefined;
        q.value = "";
        manual.value = manual.value.map((i) => (i.name === name ? res : i));
    }
}
</script>
<template>
    <section class="panel work">
        <div class="work-actions">
            <h2>
                <Network />Port uplink
                <span class="total">{{ items.length }}</span>
            </h2>
            <strong v-if="items.length" class="online">{{ online }} UP</strong>
            <small v-if="manual.length">CLI</small>
            <small v-else-if="connection.uplinks_at"
                >SNMP · {{ wibStamp(connection.uplinks_at, en) }}</small
            >
        </div>
        <p v-if="connection.paused || connection.error" class="warn">
            {{
                t(
                    "Polling terhenti. Data terakhir mungkin sudah berubah.",
                    "Polling interrupted. Last readings may be stale.",
                )
            }}
        </p>
        <div v-if="items.length" class="uplink-grid">
            <article
                v-for="i in items"
                :key="i.name"
                :class="{ active: selected?.name === i.name }"
            >
                <div>
                    <strong>{{ i.name }}</strong><span
                        class="state"
                        :class="{
                            online: i.link === 'up',
                            bad: i.link === 'down',
                            warn: i.link !== 'up' && i.link !== 'down',
                        }"
                        >{{ i.link.toUpperCase() }}</span
                    >
                </div>
                <div>
                    <small>Admin · {{ i.admin.toUpperCase() }}</small
                    ><small>{{ i.speed ? i.speed + " Mbps" : "—" }}</small>
                </div>
                <div class="actions">
                    <button
                        type="button"
                        :aria-pressed="traffic === i.name"
                        :aria-label="t('Trafik ', 'Traffic ') + i.name"
                        @click="showTraffic(i.name)"
                    >
                        <ChartNoAxesCombined />{{ t("Trafik", "Traffic") }}
                    </button>
                    <button
                        v-if="selectedPort(i.name)"
                        :disabled="busy"
                        @click="inspect(i.name)"
                        :aria-label="'SFP & VLAN ' + i.name"
                    >
                        SFP &amp; VLAN
                    </button>
                </div>
            </article>
        </div>
        <p v-else>
            {{
                connection.uplinks_at
                    ? t(
                          "Tidak ada GEI atau XGEI pada polling terakhir.",
                          "No GEI or XGEI interfaces in the last poll.",
                      )
                    : t(
                          "Menunggu deteksi port dari polling SNMP.",
                          "Waiting for SNMP port discovery.",
                      )
            }}
        </p>
        <small v-if="connection.cli_transport !== 'telnet'">{{
            t(
                "Atur Telnet di Edit OLT untuk membaca SFP dan VLAN.",
                "Configure Telnet in Edit OLT to read SFP and VLANs.",
            )
        }}</small>
        <details v-else>
            <summary>
                {{ t("Pemeriksaan manual via CLI", "Manual CLI check") }}
            </summary>
            <form class="work-actions" @submit.prevent="inspect(iface)">
                <button type="button" :disabled="busy" @click="load">
                    <RefreshCw />{{ t("Baca daftar", "Read ports") }}
                </button>
                <input
                    required
                    aria-label="Interface"
                    v-model.trim="iface"
                    placeholder="xgei_1/19/1"
                    pattern="x?gei_1/[0-9]+/[0-9]+"
                />
                <button class="primary" :disabled="busy">
                    <ScanEye aria-hidden="true" />{{
                        t("Baca detail", "Read details")
                    }}
                </button>
            </form>
        </details>
    </section>
    <div v-if="traffic" ref="graph">
        <TrafficChart
            :url="url"
            :port="traffic"
            :name="traffic"
            :en="en"
            :refresh="connection.uplinks_at"
        />
    </div>
    <section
        class="panel work"
        style="scroll-margin-top: 90px"
        v-if="selected"
        ref="detail"
    >
        <div class="work-actions">
            <h2>{{ selected.name }}</h2>
            <button
                :disabled="busy"
                type="button"
                @click="inspect(selected.name)"
            >
                <RefreshCw />{{ t("Baca ulang", "Read again") }}
            </button>
        </div>
        <div class="work-grid port-metrics">
            <div
                v-for="(value, key) in {
                    Link: selected.link,
                    Admin: selected.admin,
                    Mode: selected.mode,
                    Duplex: selected.duplex,
                    Mbps: selected.speed,
                    'Native VLAN': selected.native,
                }"
                :key="key"
            >
                <small>{{ key }}</small><strong>{{ value }}</strong>
            </div>
        </div>
        <OpticalModule
            :url="url"
            :name="selected.name"
            :data="selected.optics"
            :en="en"
        />
        <h2>Tagged VLAN · {{ selected.vlans.length }}</h2>
        <form class="work-actions" @submit.prevent="vid && change(true, vid)">
            <input
                v-model="vid"
                aria-label="VLAN ID"
                required
                type="number"
                min="2"
                max="4094"
                placeholder="VLAN ID"
            />
            <button
                class="primary"
                :disabled="
                    busy ||
                    !vid ||
                    selected.vlans.includes(vid) ||
                    String(vid) === selected.native
                "
            >
                <Link2 aria-hidden="true" />Bind VLAN
            </button>
            <input
                type="search"
                v-model.trim="q"
                :aria-label="t('Cari VLAN', 'Find VLAN')"
                :placeholder="t('Cari VLAN', 'Find VLAN')"
            />
        </form>
        <div class="work-actions">
            <button
                v-for="v in selected.vlans.filter((v) => String(v).includes(q))"
                :key="v"
                :disabled="busy || v === 1 || String(v) === selected.native"
                @click="change(false, v)"
            >
                <Unlink aria-hidden="true" />{{ v }} <small>Unbind</small>
            </button>
        </div>
    </section>
</template>

<style scoped>
.uplink-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(255px, 100%), 1fr));
    gap: var(--card-gap);
}
article {
    display: grid;
    gap: 14px;
    background: var(--alt);
    padding: 16px;
    border: 1px solid var(--line);
    border-radius: 10px;
}
article.active {
    border-color: var(--accent);
}
article div {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 6px;
    flex-wrap: wrap;
}
article button {
    color: var(--accent);
    border-color: var(--border);
    font-size: 13px;
}
article .actions button {
    flex: 1;
    padding-inline: 7px;
    white-space: nowrap;
}
article .actions button[aria-pressed="true"] {
    background: var(--soft);
    border-color: var(--accent);
}
article strong {
    font-size: 16px;
}
summary {
    cursor: pointer;
    color: var(--accent);
    font-weight: 600;
}
details[open] summary {
    margin-bottom: 14px;
}
</style>
