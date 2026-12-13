<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from "vue";
import { Activity, RefreshCw, X } from "@lucide/vue";
import axios from "axios";
import type { Port } from "./PonPorts.vue";
import RxBadge from "./RxBadge.vue";
import { wibStamp } from "./time";
const p = defineProps<{
    root: string;
    port: Port;
    en: boolean;
    inline: boolean;
}>();
const t = (id: string, en: string) => (p.en ? en : id);
type Row = {
    index: number;
    name: string | null;
    serial: string;
    reading: null | {
        phase: string;
        admin: string | null;
        rx_dbm: number | null;
        tx_dbm: number | null;
        distance_m: number | null;
    };
};
const modal = ref<HTMLDialogElement>(),
    rows = ref<Row[]>([]),
    at = ref(""),
    error = ref(""),
    busy = ref(false),
    auto = ref(false),
    query = ref("");
const visible = computed(() =>
    rows.value.filter((r) =>
        [r.index, r.serial, r.name, r.reading?.phase]
            .join(" ")
            .toLowerCase()
            .includes(query.value.trim().toLowerCase()),
    ),
);
const online = computed(
    () => rows.value.filter((r) => r.reading?.phase === "Online").length,
);
let timer: number | undefined, request: AbortController | undefined;
function schedule() {
    window.clearTimeout(timer);
    if (auto.value && (p.inline || modal.value?.open) && !busy.value)
        timer = window.setTimeout(
            () => (document.hidden ? schedule() : load()),
            15000,
        );
}
watch(auto, schedule);
function stop() {
    auto.value = false;
    window.clearTimeout(timer);
    request?.abort();
    busy.value = false;
}
onBeforeUnmount(stop);
function open() {
    if (p.inline) return load();
    query.value = "";
    at.value = "";
    rows.value = [];
    modal.value?.showModal();
    load();
}
async function load() {
    if (busy.value) return;
    window.clearTimeout(timer);
    busy.value = true;
    error.value = "";
    const ctrl = (request = new AbortController());
    try {
        const result = await axios.post<{ at: string; rows: Row[] }>(
            p.root +
                "/olts/" +
                p.port.olt_id +
                "/ports/" +
                p.port.id +
                "/inspect",
            {},
            { timeout: 22000, signal: ctrl.signal },
        );
        if (ctrl.signal.aborted) return;
        at.value = result.data.at;
        rows.value = result.data.rows;
    } catch (e) {
        if (ctrl.signal.aborted) return;
        auto.value = false;
        const code = axios.isAxiosError(e) ? e.response?.status : 0;
        rows.value = [];
        at.value = "";
        error.value =
            code === 429
                ? t(
                      "Pembacaan dibatasi. Coba lagi sebentar.",
                      "Reading limited. Try again shortly.",
                  )
                : code === 409
                  ? t(
                        "Polling dijeda atau data port berubah. Muat ulang halaman.",
                        "Polling is paused or the port changed. Reload the page.",
                    )
                  : code === 403 || code === 404
                    ? t(
                          "Akses port tidak tersedia.",
                          "Port access is unavailable.",
                      )
                    : t(
                          "Pembacaan SNMP gagal. Periksa koneksi OLT.",
                          "SNMP read failed. Check the OLT connection.",
                      );
    } finally {
        if (!ctrl.signal.aborted) {
            busy.value = false;
            schedule();
        }
    }
}
function reset() {
    stop();
    at.value = "";
    error.value = "";
    rows.value = [];
}
defineExpose({ rows, at, error, busy, auto, online, reset });
</script>
<template>
    <button
        type="button"
        class="live-trigger primary"
        @click="open"
        :aria-haspopup="inline ? undefined : 'dialog'"
        :disabled="busy"
        :title="
            t('Baca langsung ONU pada port ini', 'Read ONUs on this port now')
        "
    >
        <RefreshCw :class="{ rotating: busy }" />{{
            t("Refresh ONU", "Refresh ONUs")
        }}
    </button>
    <Teleport v-if="!inline" to="body">
        <dialog
            ref="modal"
            class="nms-dialog live-port"
            aria-labelledby="live-title"
            @close="reset"
        >
            <div class="top">
                <h2 id="live-title">
                    <Activity />{{ port.olt }} · PON {{ port.slot }}/{{
                        port.port
                    }}
                </h2>
                <button
                    type="button"
                    @click="modal?.close()"
                    :aria-label="t('Tutup', 'Close')"
                >
                    <X />
                </button>
            </div>
            <div class="controls">
                <input
                    type="search"
                    v-model="query"
                    :aria-label="t('Cari ONU', 'Find ONU')"
                    :placeholder="
                        t('ID, seri, nama, status', 'ID, serial, name, status')
                    "
                />
                <label
                    ><input type="checkbox" v-model="auto" />{{
                        t("Otomatis 15 dtk", "Auto 15 sec")
                    }}</label
                >
                <button type="button" :disabled="busy" @click="load">
                    <RefreshCw :class="{ rotating: busy }" />{{
                        error ? t("Coba lagi", "Retry") : "Refresh"
                    }}
                </button>
            </div>
            <div v-if="error" role="alert">{{ error }}</div>
            <div class="stamp" role="status" v-else>
                {{
                    busy
                        ? t("Membaca SNMP…", "Reading SNMP…")
                        : at
                          ? wibStamp(at, en)
                          : ""
                }}
                <b v-if="at">{{ online }} / {{ rows.length }} online</b>
            </div>
            <div class="scroll" v-if="visible.length">
                <table>
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>ONU</th>
                            <th>Status</th>
                            <th>RX</th>
                            <th>TX</th>
                            <th>{{ t("Jarak", "Distance") }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="r in visible" :key="r.index">
                            <td>{{ r.index }}</td>
                            <td>
                                {{ r.name || r.serial
                                }}<small v-if="r.name">{{ r.serial }}</small>
                            </td>
                            <td
                                :class="{
                                    bad: r.reading?.phase === 'LOS',
                                    online: r.reading?.phase === 'Online',
                                }"
                            >
                                {{
                                    r.reading?.phase ??
                                    t("Belum terverifikasi", "Not verified")
                                }}<small
                                    v-if="r.reading?.admin === 'disabled'"
                                    >{{ t("Nonaktif", "Disabled") }}</small
                                >
                            </td>
                            <td>
                                <RxBadge :en="en" :value="r.reading?.rx_dbm" />
                            </td>
                            <td>
                                {{
                                    r.reading?.tx_dbm != null
                                        ? r.reading.tx_dbm.toFixed(2) + " dBm"
                                        : "—"
                                }}
                            </td>
                            <td>
                                {{
                                    r.reading?.distance_m != null
                                        ? r.reading.distance_m + " m"
                                        : "—"
                                }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p v-else-if="at && !busy">
                {{
                    rows.length
                        ? t("Tidak ada hasil.", "No matches.")
                        : t(
                              "Belum ada ONU terdaftar pada port ini.",
                              "No registered ONUs on this port.",
                          )
                }}
            </p>
            <small>{{
                t(
                    "Pembacaan langsung ONU terdaftar. Riwayat dan alarm mengikuti polling rutin.",
                    "Live readings for registered ONUs. History and alarms follow scheduled polling.",
                )
            }}</small>
        </dialog></Teleport
    >
</template>
<style scoped>
dialog.live-port {
    width: min(940px, calc(100vw - 24px));
    padding: 18px;
    display: none;
}
dialog.live-port[open] {
    display: grid;
    gap: 14px;
    grid-template-columns: minmax(0, 1fr);
}
.top,
.controls,
.stamp,
label {
    display: flex;
    align-items: center;
    gap: 10px;
}
.top,
.stamp {
    justify-content: space-between;
}
.top h2 {
    overflow-wrap: anywhere;
}
.controls,
.stamp {
    flex-wrap: wrap;
}
.controls input[type="search"] {
    flex: 1;
    min-width: 170px;
}
label {
    cursor: pointer;
}
input[type="checkbox"] {
    width: 16px;
    height: 16px;
    min-height: 0;
    accent-color: var(--accent);
}
.scroll {
    overflow: auto;
    max-height: 54dvh;
    border-radius: 8px;
    border: 1px solid var(--line);
}
th {
    position: sticky;
    top: 0;
    z-index: 1;
    background: var(--alt);
}
td,
th {
    padding: 10px 12px;
    white-space: nowrap;
}
td:nth-child(2) {
    min-width: 145px;
    white-space: normal;
    overflow-wrap: anywhere;
}
small,
.stamp {
    color: var(--muted);
    font-size: 13px;
}
.live-trigger {
    white-space: nowrap;
}
@media (max-width: 760px) {
    .controls input[type="search"] {
        flex-basis: 100%;
    }
    .controls {
        justify-content: space-between;
    }
    .live-port button,
    label,
    .live-trigger {
        min-height: 44px;
    }
    dialog.live-port {
        padding: 12px;
    }
    .live-trigger {
        padding: 6px;
        font-size: 12px;
    }
    .top h2 {
        font-size: 15px;
    }
    .scroll {
        max-height: 46dvh;
    }
}
</style>
