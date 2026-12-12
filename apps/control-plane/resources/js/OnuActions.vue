<script setup lang="ts">
import { wibStamp } from "./time";
import DeviceControls from "./DeviceControls.vue";
import RxBadge from "./RxBadge.vue";
import { ref, nextTick, onUnmounted, watch } from "vue";
import { Link } from "@inertiajs/vue3";
import axios from "axios";
import {
    X,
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
        @cancel.prevent="dismiss"
    >
        <template v-if="selected">
            <div class="actions-title">
                <h2 id="onu-actions-title">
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
                    @click="dismiss"
                    :disabled="sending"
                >
                    <X />
                </button>
            </div>
            <div class="target">
                <strong>{{
                    selected.identity.name || selected.identity.serial
                }}</strong>
                <code v-if="selected.identity.name">{{
                    selected.identity.serial
                }}</code>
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
                    @done="close"
                />
                <template v-if="!confirming">
                    <Link
                        v-if="controls[selected.binding.olt_id]?.cli"
                        class="back"
                        :href="
                            root +
                            '/olts/' +
                            selected.binding.olt_id +
                            '/unconfigured?register=1&copy=' +
                            selected.binding.id
                        "
                        @click="close"
                        ><Copy />{{
                            t(
                                "Salin ONU ke port lain",
                                "Copy ONU to another port",
                            )
                        }}</Link
                    >
                    <section v-if="result" class="live" role="status">
                        <strong>{{ result.phase }}</strong> ·
                        {{ stamp(result.observed_at) }}
                        <div>
                            RX
                            <RxBadge :value="result.rx_dbm" :en="en" expanded />
                            · TX
                            {{ power(result.tx_dbm) }}
                        </div>
                        <div>
                            {{ t("Jarak", "Distance") }}
                            {{ range(result.distance_m) }} · Admin
                            {{ result.admin ?? "—" }}
                        </div>
                    </section>
                    <div v-if="error" role="alert">{{ error }}</div>
                    <textarea
                        v-if="manualCopy"
                        readonly
                        :aria-label="t('Teks untuk disalin', 'Text to copy')"
                        :value="manualCopy"
                        @focus="($event.target as HTMLTextAreaElement).select()"
                    ></textarea>
                    <div class="menu">
                        <button
                            v-if="readOlts.includes(selected.binding.olt_id)"
                            class="inspect"
                            :disabled="busy"
                            @click="inspect(selected)"
                        >
                            <LoaderCircle
                                v-if="busy"
                                class="rotating"
                            /><RadioTower v-else />{{
                                busy
                                    ? t("Membaca…", "Reading…")
                                    : t(
                                          "Cek sinyal langsung",
                                          "Check live signal",
                                      )
                            }}
                        </button>
                        <Link :href="detailPath + '#optics'" @click="close"
                            ><ChartLine />{{
                                t(
                                    "Detail dan riwayat sinyal",
                                    "Details and signal history",
                                )
                            }}</Link
                        >
                        <button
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
                            :href="
                                root +
                                '/alarms?q=' +
                                encodeURIComponent(selected.identity.serial)
                            "
                            @click="close"
                            ><Bell />{{
                                t("Lihat alarm aktif", "View active alarms")
                            }}</Link
                        >
                        <Link
                            :href="root + '/olts/' + selected.binding.olt_id"
                            @click="close"
                            ><Server />{{
                                t("Detail OLT", "OLT details")
                            }}</Link
                        >
                        <button @click="copy(selected)">
                            <Copy />{{
                                t("Salin nomor seri", "Copy serial number")
                            }}
                        </button>
                        <button @click="copy(selected, true)">
                            <ClipboardList />{{
                                t("Salin ringkasan ONU", "Copy ONU summary")
                            }}
                        </button>
                    </div>
                </template></template
            >
        </template>
    </dialog>
</template>
<style scoped>
textarea {
    width: 100%;
    padding: 10px;
    background: var(--alt);
    border-radius: 8px;
    min-height: 100px;
}
.actions-title,
.menu > * {
    display: flex;
    align-items: center;
    gap: 12px;
}
.actions-title {
    justify-content: space-between;
}
.actions-title button {
    padding: 6px 10px;
}
.target,
.live {
    padding: 12px 14px;
    background: var(--soft);
    border-radius: 10px;
    overflow-wrap: anywhere;
    margin: 12px 0;
}
.target strong,
.target code {
    display: block;
}
.target small {
    color: var(--muted);
    margin-top: 4px;
}
.live {
    font-size: 13px;
    line-height: 1.7;
}
.menu {
    display: grid;
    gap: 3px;
    margin-top: 10px;
}
.menu > * {
    min-height: 42px;
    padding: 9px 12px;
    border: 0;
    border-radius: 8px;
    justify-content: flex-start;
    text-align: left;
    background: transparent;
    color: var(--text);
    font-size: 14px;
    font-weight: 600;
}
.menu svg {
    color: var(--accent);
    flex: none;
}
.menu > *:hover,
.menu > *:focus-visible,
.menu .inspect {
    background: var(--soft);
    color: var(--accent);
    text-decoration: none;
}
</style>
