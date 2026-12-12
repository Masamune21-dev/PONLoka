<script setup lang="ts">
import { wibStamp } from "./time";
import PonTraffic from "./PonTraffic.vue";
import { ref, computed } from "vue";
import { Link } from "@inertiajs/vue3";
import { Pencil, Cable, LayoutGrid, List } from "@lucide/vue";
export type Port = {
    id: string;
    description: string | null;
    inventory_revision: number;
    oper: string;
    link_observed_at: string | null;
    olt_id: string;
    olt: string;
    slot: number;
    port: number;
    site: string;
    total: number;
    online: number;
    los: number;
    dying_gasp: number;
    min_rx: number | null;
    max_rx: number | null;
    traffic?: {
        sampled_at: number;
        up_mbps: number | null;
        down_mbps: number | null;
    } | null;
    rx_count: number;
    freshness: string;
    members?: {
        serial: string;
        name: string | null;
        description: string | null;
        oper: string;
    }[];
};
const emit = defineEmits<{ edit: [port: Port] }>();
const p = defineProps<{
    editable: boolean;
    ports: Port[];
    root: string;
    en: boolean;
}>();
const t = (id: string, en: string) => (p.en ? en : id);
const selected = ref("");
const needle = ref("");
const losOnly = ref(false);
const cards = ref(true);
const term = computed(() => needle.value.trim().toLowerCase());
const matches = computed(
    () =>
        new Map(
            p.ports.map((o) => [
                o.id,
                term.value
                    ? (o.members?.filter((m) =>
                          [m.serial, m.name, m.description]
                              .join(" ")
                              .toLowerCase()
                              .includes(term.value),
                      ) ?? [])
                    : [],
            ]),
        ),
);

const slots = computed(() => [...new Set(p.ports.map((o) => o.slot))]);
const visible = computed(() =>
    p.ports.filter(
        (o) =>
            (!selected.value || String(o.slot) === selected.value) &&
            (!losOnly.value || o.los > 0) &&
            (("pon " + o.slot + "/" + o.port).includes(term.value) ||
                o.description?.toLowerCase().includes(term.value) ||
                !!matches.value.get(o.id)?.length),
    ),
);
function range(o: Port) {
    return o.min_rx === null || o.max_rx === null
        ? "—"
        : o.min_rx.toFixed(2) + " … " + o.max_rx.toFixed(2);
}
</script>
<template>
    <section class="panel pon">
        <div class="panel-title">
            <h2>
                <Cable />Port PON
                <span class="total">{{ visible.length }}</span>
            </h2>
            <div class="port-tools">
                <input
                    type="search"
                    v-model="needle"
                    :aria-label="t('Cari port', 'Search ports')"
                    :placeholder="
                        t(
                            'PON, nama, deskripsi, seri',
                            'PON, name, description, serial',
                        )
                    "
                />
                <select v-model="selected" aria-label="Slot">
                    <option value="">{{ t("Semua slot", "All slots") }}</option>
                    <option
                        v-for="slot in slots"
                        :value="String(slot)"
                        :key="slot"
                    >
                        Slot {{ slot }}
                    </option>
                </select>
                <button @click="losOnly = !losOnly" :aria-pressed="losOnly">
                    {{ t("Hanya LOS", "LOS only") }}
                </button>
                <button class="toggle-list" @click="cards = !cards">
                    <component :is="cards ? List : LayoutGrid" />{{
                        cards ? t("Tabel", "Table") : t("Kartu", "Cards")
                    }}
                </button>
            </div>
        </div>
        <p>
            {{
                t(
                    "Jumlah ONU berdasarkan penempatan aktif.",
                    "Counts use active ONU bindings.",
                )
            }}
        </p>
        <div class="pon-grid" v-if="cards">
            <article v-for="o in visible" :key="o.id">
                <Link class="port-card" :href="root + '/' + o.id + '/onus'">
                    <strong>PON {{ o.slot }}/{{ o.port }}</strong
                    ><small
                        v-if="o.link_observed_at"
                        :class="{ bad: o.oper === 'down' }"
                        :title="wibStamp(o.link_observed_at, en)"
                        >Link {{ o.oper.toUpperCase() }}</small
                    ><small v-if="o.description">{{ o.description }}</small>
                    <small
                        v-if="o.total && o.freshness !== 'fresh'"
                        class="warn"
                        >{{ t("Data terlambat", "Stale data") }}</small
                    >
                    <div>
                        ONU online <b>{{ o.online }} / {{ o.total }}</b>
                    </div>
                    <span class="track"
                        ><i
                            :style="{
                                width:
                                    (o.total ? (100 * o.online) / o.total : 0) +
                                    '%',
                            }"
                        ></i
                    ></span>
                    <small>RX · {{ range(o) }} dBm</small
                    ><PonTraffic :en="en" :port="o" />
                    <small
                        v-for="m in matches.get(o.id)?.slice(0, 3)"
                        :key="m.serial"
                        >{{ m.name || m.serial }} · {{ m.oper.replace("_", " ")
                        }}<br />{{ m.description }}</small
                    >
                </Link>
                <footer>
                    <Link :href="root + '/' + o.id">Detail</Link>
                    <Link
                        :class="{ bad: o.los }"
                        :href="root + '/' + o.id + '/onus?status=los'"
                        >{{ o.los }} LOS</Link
                    >
                    <Link
                        :class="{ warn: o.dying_gasp }"
                        :href="root + '/' + o.id + '/onus?status=dying_gasp'"
                        >{{ o.dying_gasp }} dying gasp</Link
                    >
                    <button
                        v-if="editable"
                        class="port-edit"
                        :aria-label="
                            t('Edit deskripsi PON ', 'Edit PON description ') +
                            o.slot +
                            '/' +
                            o.port
                        "
                        @click="emit('edit', o)"
                    >
                        <Pencil />
                    </button>
                </footer>
            </article>
        </div>
        <table v-else>
            <thead>
                <tr>
                    <th>Slot / PON</th>
                    <th class="num">Online</th>
                    <th class="num">LOS</th>
                    <th class="wide num">Dying gasp</th>
                    <th class="wide num">RX ONU (dBm)</th>
                    <th class="wide num">ONU</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="o in visible" :key="o.id">
                    <td>
                        <Link :href="root + '/' + o.id"
                            >PON {{ o.slot }}/{{ o.port }}</Link
                        >
                        <PonTraffic :en="en" :port="o" /><small
                            class="port-note"
                            v-if="o.link_observed_at"
                            :class="{ bad: o.oper === 'down' }"
                            :title="wibStamp(o.link_observed_at, en)"
                            >Link {{ o.oper.toUpperCase() }}</small
                        >
                        <small v-if="o.description" class="port-note">{{
                            o.description
                        }}</small>
                        <button
                            v-if="editable"
                            class="port-edit"
                            :aria-label="
                                t(
                                    'Edit deskripsi PON ',
                                    'Edit PON description ',
                                ) +
                                o.slot +
                                '/' +
                                o.port
                            "
                            @click="emit('edit', o)"
                        >
                            <Pencil />
                        </button>
                        <small
                            v-if="o.total && o.freshness !== 'fresh'"
                            class="warn"
                            >{{ t("Data terlambat", "Stale data") }}</small
                        >
                        <small class="compact"
                            >RX {{ range(o) }} dBm · Dying gasp
                            {{ o.dying_gasp }}</small
                        >
                    </td>
                    <td class="num">
                        <div class="capacity">
                            <span class="track wide"
                                ><i
                                    :style="{
                                        width:
                                            (o.total
                                                ? (100 * o.online) / o.total
                                                : 0) + '%',
                                    }"
                                ></i></span
                            >{{ o.online }} / {{ o.total }}
                        </div>
                    </td>
                    <td class="num">
                        <Link
                            v-if="o.los"
                            class="bad"
                            :href="root + '/' + o.id + '/onus?status=los'"
                            >{{ o.los }} LOS</Link
                        ><span v-else>0</span>
                    </td>
                    <td class="wide num">{{ o.dying_gasp }}</td>
                    <td class="wide num">
                        {{ range(o)
                        }}<small>{{ o.rx_count }} / {{ o.total }} ONU</small>
                    </td>
                    <td class="wide num">
                        <Link
                            class="inline-action"
                            :href="root + '/' + o.id + '/onus'"
                            >{{ t("Lihat ONU", "View ONUs") }}</Link
                        >
                    </td>
                </tr>
            </tbody>
        </table>
        <p v-if="!visible.length">
            {{
                ports.length
                    ? t("Tidak ada port yang cocok.", "No matching ports.")
                    : t("Belum ada port terdaftar.", "No ports recorded yet.")
            }}
        </p>
    </section>
</template>
<style scoped>
.panel-title {
    flex-wrap: wrap;
}
.pon p {
    padding-top: 0;
    font-size: 13px;
}
.num {
    white-space: nowrap;
}
.num small {
    color: var(--muted);
}
.port-tools {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
}
.port-tools button[aria-pressed="true"] {
    background: var(--soft);
    color: var(--accent);
    border-color: var(--accent);
}
@media (max-width: 760px) {
    .port-tools input {
        flex-basis: 100%;
    }
    .port-tools select,
    .port-tools button {
        flex: 1;
    }
    .port-tools {
        width: 100%;
    }
    .pon td:first-child {
        width: 48%;
    }
}
.pon-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(250px, 100%), 1fr));
    gap: var(--card-gap);
    padding: 0 var(--card-gap) var(--card-gap);
}
article {
    border-radius: 10px;
    background: var(--bg);
    border: 1px solid var(--border);
    overflow: hidden;
}
article:hover {
    border-color: var(--accent);
}
.port-card {
    display: grid;
    gap: 10px;
    padding: 16px;
    text-decoration: none;
}
.port-card strong,
.port-card div,
footer {
    flex-wrap: wrap;
    display: flex;
    align-items: center;
    justify-content: space-between;
}
.port-card strong {
    font-size: 17px;
}
.port-card div,
.port-card small {
    overflow-wrap: anywhere;
    font-weight: 400;
    color: var(--muted);
}
.port-card b {
    color: var(--text);
}
.track {
    width: 100%;
}
footer {
    flex-wrap: wrap;
    border-top: 1px solid var(--border);
    padding: 10px 16px;
    font-size: 13px;
}
@media (max-width: 760px) {
    .port-tools select {
        flex-basis: 100%;
    }
    .pon-grid {
        padding: 0 12px 12px;
    }
}
.port-note {
    max-width: 240px;
    white-space: normal;
    overflow-wrap: anywhere;
}
.port-edit {
    padding: 6px;
    border: 0;
    color: var(--accent);
}
.port-edit svg {
    width: 16px;
    height: 16px;
}
@media (max-width: 420px) {
    footer {
        padding: 6px 10px;
        flex-wrap: wrap;
    }
}
</style>
