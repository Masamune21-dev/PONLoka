<script setup lang="ts">
import { wibStamp } from "./time";
import DeviceControls from "./DeviceControls.vue";
import RxBadge from "./RxBadge.vue";
import { ref, nextTick, onUnmounted, watch } from "vue";
import { Link } from "@inertiajs/vue3";
import axios from "axios";
import {
    X,
    Router,
    CopyPlus,
    Copy,
    ClipboardList,
    ChartLine,
    Pencil,
    Bell,
    RadioTower,
    LoaderCircle,
    Server,
} from "@lucide/vue";
import OnuLabel from "./OnuLabel.vue";
import type { Onu } from "./Network.vue";
import { notify } from "./feedback";

const emit = defineEmits<{ deleted: [] }>();
const p = defineProps<{
    root: string;
    en: boolean;
    states: Record<string, string>;
    labelOlts: string[];
    readOlts: string[];
    controls: Record<string, { cli: boolean; admin: boolean }>;
}>();
const t = (id: string, en: string) => (p.en ? en : id);
const modal = ref<HTMLDialogElement>();
const editor = ref<InstanceType<typeof OnuLabel>>();
const selected = ref<Onu>();
const detailPath = ref("");
const editing = ref(false);
const busy = ref(false);
const controlsRef = ref<InstanceType<typeof DeviceControls>>();
const confirming = ref(false),
    sending = ref(false);
function dismiss() {
    if (!sending.value) {
        if (confirming.value) controlsRef.value?.back();
        else close();
    }
}
const error = ref("");
const manualCopy = ref("");
type Result = {
    phase: string;
    admin: string | null;
    rx_dbm: number | null;
    tx_dbm: number | null;
    distance_m: number | null;
    observed_at: string;
};
const result = ref<Result>();
let controller: AbortController | undefined;
function reset() {
    controller?.abort();
    controller = undefined;
    selected.value = undefined;
    result.value = undefined;
    editing.value = false;
    confirming.value = false;
    sending.value = false;
    busy.value = false;
    error.value = "";
    manualCopy.value = "";
}
function close() {
    modal.value?.close();
    reset();
}
onUnmounted(reset);
async function open(row: Onu, path: string) {
    reset();
    selected.value = row;
    detailPath.value = path;
    await nextTick();
    modal.value?.showModal();
}
defineExpose({ open });
async function edit() {
    editing.value = true;
    await nextTick();
    editor.value?.edit();
    await nextTick();
    modal.value?.querySelector("input")?.focus();
}
watch(
    () => p.labelOlts,
    (ids) => {
        if (
            editing.value &&
            selected.value &&
            !ids.includes(selected.value.binding.olt_id)
        )
            close();
    },
);
function address(r: Onu) {
    const a = r.binding.address;
    return r.olt + " · PON " + a.slot + "/" + a.port + " · ONU " + a.onu_index;
}
function power(v: number | null) {
    return v == null ? "—" : v.toFixed(2) + " dBm";
}
function range(v: number | null) {
    return v == null ? "—" : v + " m";
}
function stamp(v: string | null) {
    return v ? wibStamp(v, p.en) : "—";
}
async function copy(r: Onu, report = false) {
    const live = result.value;
    const text = report
        ? [
              address(r),
              r.identity.serial,
              live ? live.phase : p.states[r.state.oper],
              "RX " + power(live ? live.rx_dbm : r.optical.onu_rx_dbm),
              "TX " + power(live ? live.tx_dbm : r.optical.onu_tx_dbm),
              t("Jarak ", "Distance ") +
                  range(live ? live.distance_m : r.optical.distance_m),
              stamp(live ? live.observed_at : r.state.observed_at),
          ].join("\n")
        : r.identity.serial;
    try {
        await navigator.clipboard.writeText(text);
        if (selected.value?.id === r.id) close();
        notify(
            report
                ? t("Ringkasan ONU disalin.", "ONU summary copied.")
                : t("Nomor seri disalin.", "Serial number copied."),
        );
    } catch {
        if (selected.value?.id !== r.id) return;
        manualCopy.value = text;
        error.value = t(
            "Browser tidak mengizinkan penyalinan. Pilih teks untuk menyalinnya.",
            "Clipboard unavailable. Select the text to copy it.",
        );
    }
}
async function inspect(r: Onu) {
    if (busy.value) return;
    const request = (controller = new AbortController());
    busy.value = true;
    result.value = undefined;
    error.value = "";
    manualCopy.value = "";
    try {
        const response = await axios.post<Result>(
            p.root + "/onus/" + r.id + "/inspect",
            { binding_id: r.binding.id, revision: r.binding.revision },
            { signal: request.signal, timeout: 9000 },
        );
        if (!request.signal.aborted) result.value = response.data;
    } catch (e) {
        if (request.signal.aborted) return;
        const code = axios.isAxiosError(e) ? e.response?.status : null;
        error.value =
            code === 429
                ? t(
                      "Terlalu banyak pemeriksaan. Coba lagi dalam satu menit.",
                      "Check limit reached. Try again in a minute.",
                  )
                : code === 409 || code === 404
                  ? t(
                        "Periksa penempatan ONU, izin, dan status pemantauan OLT.",
                        "Check ONU placement, access and OLT monitoring.",
                    )
                  : t(
                        "Pembacaan SNMP gagal atau nomor seri tidak cocok. Data tersimpan tetap sama.",
                        "SNMP read failed or serial did not match. Stored data is unchanged.",
                    );
    } finally {
        if (!request.signal.aborted) busy.value = false;
    }
}
</script>
<template>
    <dialog
        ref="modal"
        aria-labelledby="onu-actions-title"
        class="nms-dialog onu-actions"
        :class="{ narrow: editing || confirming }"
        @cancel.prevent="dismiss"
    >
        <template v-if="selected">
            <div class="actions-title">
                <h2 id="onu-actions-title">
                    <Router />
                    {{
                        editing
                            ? t(
                                  "Ubah nama dan deskripsi",
                                  "Edit name and description",
                              )
                            : t("Aksi ONU", "ONU actions")
                    }}
                </h2>
                <button
                    type="button"
                    :aria-label="t('Tutup', 'Close')"
                    @click="close"
                    :disabled="sending"
                >
                    <X />
                </button>
            </div>
            <div class="target">
                <div class="identity">
                    <strong v-if="selected.identity.name">{{
                        selected.identity.name
                    }}</strong>
                    <div class="serial">
                        <code>{{ selected.identity.serial }}</code>
                        <button
                            v-if="!editing && !confirming"
                            type="button"
                            @click="copy(selected)"
                            :title="t('Salin nomor seri', 'Copy serial number')"
                            :aria-label="
                                t('Salin nomor seri', 'Copy serial number')
                            "
                        >
                            <Copy />
                        </button>
                    </div>
                </div>
                <span
                    class="state"
                    :class="
                        result
                            ? result.phase.toLowerCase().replace(' ', '_')
                            : selected.state.oper
                    "
                    ><i></i
                    >{{ result?.phase ?? states[selected.state.oper] }}</span
                >
                <small>{{ address(selected) }}</small>
            </div>
            <OnuLabel
                v-if="editing"
                ref="editor"
                :identity="selected.identity"
                :editable="labelOlts.includes(selected.binding.olt_id)"
                :en="en"
                :endpoint="root + '/onus/' + selected.id + '/label'"
                @done="close"
            />
            <template v-else>
                <DeviceControls
                    v-if="readOlts.includes(selected.binding.olt_id)"
                    ref="controlsRef"
                    :row="selected"
                    :root="root"
                    :en="en"
                    :busy="busy"
                    :access="controls[selected.binding.olt_id]"
                    @confirming="confirming = $event"
                    @sending="sending = $event"
                    @deleted="emit('deleted')"
                    @done="close"
                />
                <template v-if="!confirming">
                    <div class="signal" role="status">
                        <div class="signal-head">
                            <div>
                                <h3>
                                    {{ t("Sinyal optik", "Optical signal") }}
                                </h3>
                                <small>{{
                                    stamp(
                                        result
                                            ? result.observed_at
                                            : selected.state.observed_at,
                                    )
                                }}</small>
                            </div>
                            <button
                                v-if="
                                    readOlts.includes(selected.binding.olt_id)
                                "
                                class="inspect"
                                type="button"
                                :disabled="busy"
                                @click="inspect(selected)"
                            >
                                <LoaderCircle
                                    v-if="busy"
                                    class="rotating"
                                /><RadioTower v-else />{{
                                    busy
                                        ? t("Membaca…", "Reading…")
                                        : t("Cek sinyal", "Check signal")
                                }}
                            </button>
                        </div>
                        <div class="metrics">
                            <div>
                                <small>RX (dBm)</small
                                ><RxBadge
                                    :value="
                                        result
                                            ? result.rx_dbm
                                            : selected.optical.onu_rx_dbm
                                    "
                                    :online="
                                        result
                                            ? result.phase === 'Online'
                                            : selected.state.oper === 'online'
                                    "
                                    :en="en"
                                />
                            </div>
                            <div>
                                <small>TX</small
                                >{{
                                    power(
                                        result
                                            ? result.tx_dbm
                                            : selected.optical.onu_tx_dbm,
                                    )
                                }}
                            </div>
                            <div>
                                <small>{{ t("Jarak", "Distance") }}</small
                                >{{
                                    range(
                                        result
                                            ? result.distance_m
                                            : selected.optical.distance_m,
                                    )
                                }}
                            </div>
                            <div>
                                <small>Admin</small
                                >{{
                                    (result
                                        ? result.admin
                                        : selected.diagnostics.admin_state) ===
                                    "active"
                                        ? t("Aktif", "Active")
                                        : (result
                                                ? result.admin
                                                : selected.diagnostics
                                                      .admin_state) ===
                                            "disabled"
                                          ? t("Nonaktif", "Disabled")
                                          : "—"
                                }}
                            </div>
                        </div>
                    </div>
                    <div v-if="error" role="alert">{{ error }}</div>
                    <textarea
                        v-if="manualCopy"
                        readonly
                        :aria-label="t('Teks untuk disalin', 'Text to copy')"
                        :value="manualCopy"
                        @focus="($event.target as HTMLTextAreaElement).select()"
                    ></textarea>
                    <div class="menu">
                        <Link :href="detailPath + '#optics'" @click="close"
                            ><ChartLine />{{
                                t("Riwayat sinyal", "Signal history")
                            }}</Link
                        >
                        <Link
                            :href="
                                root +
                                '/alarms?q=' +
                                encodeURIComponent(selected.identity.serial)
                            "
                            @click="close"
                            ><Bell />{{
                                t("Alarm aktif", "Active alarms")
                            }}</Link
                        >
                        <Link
                            :href="root + '/olts/' + selected.binding.olt_id"
                            @click="close"
                            ><Server />{{
                                t("Detail OLT", "OLT details")
                            }}</Link
                        >
                        <button type="button" @click="copy(selected, true)">
                            <ClipboardList />{{
                                t("Salin ringkasan", "Copy summary")
                            }}
                        </button>
                        <button
                            type="button"
                            v-if="labelOlts.includes(selected.binding.olt_id)"
                            @click="edit"
                        >
                            <Pencil />{{
                                t(
                                    "Ubah nama dan deskripsi",
                                    "Edit name and description",
                                )
                            }}
                        </button>
                        <Link
                            v-if="controls[selected.binding.olt_id]?.cli"
                            :href="
                                root +
                                '/olts/' +
                                selected.binding.olt_id +
                                '/unconfigured?register=1&copy=' +
                                selected.binding.id
                            "
                            @click="close"
                            ><CopyPlus />{{
                                t("Salin ke port lain", "Copy to another port")
                            }}</Link
                        >
                    </div>
                </template></template
            ></template
        >
    </dialog>
</template>
<style scoped>
dialog.onu-actions {
    width: min(560px, calc(100vw - 24px));
    padding: 0;
    border-radius: var(--panel-radius);
    --space: var(--inset, 18px);
}
dialog.onu-actions.narrow {
    width: min(460px, calc(100vw - 24px));
}
.actions-title,
.signal-head,
.serial,
.menu > * {
    display: flex;
    align-items: center;
    gap: 8px;
}
.actions-title,
.signal-head {
    justify-content: space-between;
}
.actions-title {
    padding: 10px var(--space);
    border-bottom: 1px solid var(--line);
    background: var(--paper);
    position: sticky;
    top: 0;
    z-index: 1;
}
.actions-title button,
.serial button {
    padding: 0;
    width: 36px;
    min-height: 36px;
}
.actions-title h2 svg,
.menu svg,
.serial button,
.inspect {
    color: var(--accent);
}
.target {
    margin: 14px var(--space);
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    align-items: start;
    gap: 3px 10px;
    overflow-wrap: anywhere;
}
.identity strong {
    font-size: 16px;
    line-height: 1.35;
}
.serial button {
    min-height: 30px;
    width: 30px;
    background: transparent;
    border: 0;
}
.serial button:hover {
    background: var(--soft);
}
.serial svg {
    width: 16px;
    height: 16px;
}
.serial code {
    font-size: 14px;
    font-weight: 600;
}
.target small {
    grid-column: 1/-1;
    font-size: 13px;
}
small {
    color: var(--muted);
    font-weight: 400;
}
.control-box,
.verify-action,
.signal,
[role="alert"] {
    margin: 0 var(--space) var(--space);
}
.signal {
    background: var(--alt);
    padding: 12px 14px;
    border-radius: var(--control-radius);
    font-variant-numeric: tabular-nums;
}
.signal h3 {
    font-size: 14px;
    font-weight: 600;
    margin: 0;
}
.inspect {
    flex: none;
    font-size: 13px;
    padding: 6px 10px;
}
.metrics,
.menu {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
}
.metrics {
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 8px;
    margin-top: 12px;
    font-weight: 600;
}
.metrics small {
    margin-bottom: 4px;
}
.menu {
    border-top: 1px solid var(--line);
    padding: 10px calc(var(--space) - 8px);
    gap: 2px 8px;
}
.menu > * {
    min-height: 42px;
    padding: 8px;
    justify-content: flex-start;
    text-align: left;
    border: 0;
    border-radius: var(--control-radius);
    background: transparent;
    color: var(--text);
    font-size: 14px;
    font-weight: 600;
    line-height: 1.35;
}
.menu > *:hover,
.menu > *:focus-visible {
    background: var(--soft);
    color: var(--accent);
    text-decoration: none;
}
.onu-actions :deep(.onu-label) {
    padding: var(--space);
    border-top: 1px solid var(--line);
    background: var(--paper);
}
.onu-actions :deep(.onu-label form div) {
    justify-content: flex-end;
}
.onu-actions :deep(.onu-label :is(input, textarea, label)) {
    min-width: 0;
    width: 100%;
}
textarea {
    width: calc(100% - 2 * var(--space));
    margin: 0 var(--space) 12px;
    padding: 10px;
    background: var(--alt);
    border-radius: 8px;
    min-height: 100px;
}
@media (max-width: 540px) {
    .metrics {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
    .menu {
        gap: 2px;
    }
    .menu > * {
        font-size: 13px;
        gap: 6px;
    }
    .onu-actions :deep(button),
    .menu > * {
        min-height: 44px;
    }
    .serial button,
    .actions-title button {
        width: 44px;
        flex: none;
    }
    .signal {
        padding: 10px;
    }
    .signal-head {
        flex-wrap: wrap;
    }
}
</style>
