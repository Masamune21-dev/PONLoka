<script setup lang="ts">
import { computed, ref, onBeforeUnmount, watch } from "vue";
import { router } from "@inertiajs/vue3";
import { Copy, Trash2, X } from "@lucide/vue";
import axios from "axios";
import { controlFailure } from "./controlFailure";
import type { Onu } from "./Network.vue";
import type { Port } from "./PonPorts.vue";
const p = defineProps<{
    rows: Onu[];
    en: boolean;
    ports: Port[];
    controls: Record<string, { cli: boolean }>;
    root: string;
    searching: boolean;
}>();
const emit = defineEmits<{ clear: []; sent: [id: string] }>();
const t = (id: string, en: string) => (p.en ? en : id);
const olt = computed(() => p.rows[0]?.binding.olt_id);
const same = computed(() =>
    p.rows.every((r) => r.binding.olt_id === olt.value),
);
const allowed = computed(() =>
    p.rows.every((r) => p.controls[r.binding.olt_id]?.cli),
);
const path = (a: { slot: number; port: number }) => a.slot + "/" + a.port;
const destinations = computed(() =>
    p.ports.filter(
        (d) =>
            d.olt_id === olt.value &&
            !p.rows.some((r) => path(r.binding.address) === path(d)),
    ),
);
const dialog = ref<HTMLDialogElement>();
const action = ref<"copy" | "delete">("copy");
const copying = computed(() => action.value === "copy");
const port = ref("");
const indices = ref<number[]>([]);
const phrase = ref("");
const required = computed(
    () =>
        (copying.value ? t("SALIN", "COPY") : t("HAPUS", "DELETE")) +
        " " +
        p.rows.length,
);
const loading = ref(false);
const busy = ref(false);
const finished = ref(false);
const error = ref("");
const sent = ref(0);
const confirmed = ref<number[]>([]);
const progress = ref("");
let stopped = false;
let lookup: AbortController | undefined;
const ready = computed(
    () =>
        !busy.value &&
        !finished.value &&
        !loading.value &&
        allowed.value &&
        phrase.value.trim() === required.value &&
        (!copying.value ||
            (same.value &&
                destinations.value.some((d) => d.id === port.value) &&
                indices.value.length >= p.rows.length)),
);
function open(a: "copy" | "delete") {
    action.value = a;
    port.value = "";
    indices.value = [];
    phrase.value = "";
    finished.value = false;
    sent.value = 0;
    confirmed.value = [];
    error.value = "";
    progress.value = "";
    stopped = false;
    dialog.value?.showModal();
}
function close() {
    if (busy.value) return;
    dialog.value?.close();
    lookup?.abort();
    if (finished.value) {
        const completed = p.rows.slice(0, sent.value);
        completed.forEach((r) => emit("sent", r.id));
        if (completed.length) router.reload();
    }
}
async function availability() {
    lookup?.abort();
    const controller = (lookup = new AbortController());
    indices.value = [];
    phrase.value = "";
    error.value = "";
    loading.value = false;
    if (!port.value) return;
    loading.value = true;
    try {
        const { data } = await axios.get(
            p.root +
                "/olts/" +
                olt.value +
                "/ports/" +
                port.value +
                "/free-indices",
            { signal: controller.signal, timeout: 10000 },
        );
        if (controller.signal.aborted) return;
        indices.value = data.indices;
        if (indices.value.length < p.rows.length)
            error.value = t(
                "ID kosong tidak cukup. Pilih port lain.",
                "Not enough free IDs. Choose another port.",
            );
    } catch {
        if (!controller.signal.aborted)
            error.value = t(
                "ID kosong tidak dapat dibaca. Periksa akses OLT.",
                "Could not load free IDs. Check OLT access.",
            );
    } finally {
        if (!controller.signal.aborted) loading.value = false;
    }
}
watch(
    () => p.rows.length,
    () => {
        phrase.value = "";
    },
);
function guard(e: BeforeUnloadEvent) {
    e.preventDefault();
    e.returnValue = true;
}
onBeforeUnmount(() => {
    stopped = true;
    lookup?.abort();
    window.removeEventListener("beforeunload", guard);
});
async function run() {
    if (!ready.value) return;
    const rows = [...p.rows];
    busy.value = true;
    window.addEventListener("beforeunload", guard);
    try {
        for (const [i, row] of rows.entries()) {
            if (stopped) break;
            const serial = row.identity.serial;
            const endpoint = copying.value
                ? "/olts/" + row.binding.olt_id + "/provision"
                : "/onus/" + row.id + "/control";
            const body = {
                action: action.value,
                serial,
                confirm: true,
                request_id: crypto.randomUUID(),
                ...(copying.value
                    ? {
                          port_id: port.value,
                          index: indices.value[i],
                          source: row.binding.id,
                      }
                    : {
                          binding_id: row.binding.id,
                          revision: row.binding.revision,
                          delete_serial: serial,
                      }),
            };
            for (;;) {
                if (stopped) break;
                progress.value = t("Mengirim ", "Sending ") + serial;
                try {
                    const response = await axios.post(p.root + endpoint, body, {
                        timeout: 45000,
                    });
                    if (!copying.value && response.data.status === "confirmed")
                        confirmed.value.push(i);
                    else if (response.data.status !== "sent") throw Error();
                    sent.value++;
                    break;
                } catch (e) {
                    const res = axios.isAxiosError(e) ? e.response : undefined;
                    const delay = Number(res?.headers["retry-after"]);
                    if (res?.status === 429 && delay > 0 && delay <= 60) {
                        for (let n = delay; n > 0 && !stopped; n--) {
                            progress.value =
                                t(
                                    "Batas aksi tercapai. Lanjut dalam ",
                                    "Rate limit. Resuming in ",
                                ) +
                                n +
                                " s";
                            await new Promise((resolve) =>
                                setTimeout(resolve, 1000),
                            );
                        }
                        continue;
                    }
                    error.value =
                        serial +
                        " · " +
                        ((!copying.value
                            ? controlFailure(res?.data?.status, p.en)
                            : undefined) ??
                            (res?.status === 409 &&
                            res.data?.reason !== "unknown"
                                ? t(
                                      "Konflik data atau konfigurasi. Periksa ONU dan port tujuan.",
                                      "Conflict. Check the ONU and destination.",
                                  )
                                : res?.status === 403 || res?.status === 404
                                  ? t(
                                        "Periksa izin dan penempatan ONU.",
                                        "Check access and ONU placement.",
                                    )
                                  : t(
                                        "Hasil belum pasti. Periksa OLT sebelum mencoba lagi.",
                                        "Unconfirmed. Check the OLT before retrying.",
                                    )));
                    return;
                }
            }
        }
    } finally {
        progress.value = "";
        finished.value = true;
        busy.value = false;
        window.removeEventListener("beforeunload", guard);
    }
}
</script>
<template>
    <div class="bulk">
        <strong>{{ rows.length }} {{ t("dipilih", "selected") }}</strong>
        <button
            :disabled="searching || !allowed || !same || !destinations.length"
            @click="open('copy')"
        >
            <Copy />{{ t("Salin ke PON", "Copy to PON") }}
        </button>
        <button
            class="remove"
            :disabled="searching || !allowed"
            @click="open('delete')"
        >
            <Trash2 />{{ t("Hapus", "Delete") }}
        </button>
        <button
            :aria-label="t('Batalkan pilihan', 'Clear selection')"
            @click="emit('clear')"
        >
            <X />
        </button>
        <small v-if="!allowed">{{
            t(
                "Aksi memerlukan akses CLI pada setiap OLT yang dipilih.",
                "Actions require CLI access on all selected OLTs.",
            )
        }}</small>
        <small v-else-if="!same || !destinations.length">{{
            t(
                "Untuk menyalin, pilih ONU dari satu OLT dan sisakan PON tujuan lain.",
                "Select ONUs from one OLT and leave a separate destination PON.",
            )
        }}</small>
    </div>
    <dialog
        ref="dialog"
        class="nms-dialog batch"
        aria-labelledby="batch-title"
        @cancel.prevent="close"
    >
        <h2 id="batch-title">
            {{ copying ? t("Salin", "Copy") : t("Hapus", "Delete") }}
            {{ rows.length }} ONU
        </h2>
        <p v-if="!finished">
            {{
                copying
                    ? t(
                          "Konfigurasi sumber tetap ada. ID tujuan diisi otomatis.",
                          "Source configurations are retained. Destination IDs are assigned automatically.",
                      )
                    : t(
                          "Registrasi di OLT akan dihapus. Layanan terputus sampai ONU didaftarkan ulang.",
                          "Registrations will be deleted from the OLT. Service stops until re-registration.",
                      )
            }}
        </p>
        <label v-if="copying"
            >{{ rows[0].olt }} · {{ t("PON tujuan", "Destination PON") }}
            <select
                v-model="port"
                :disabled="busy || finished"
                @change="availability"
            >
                <option value="">{{ t("Pilih port", "Select port") }}</option>
                <option v-for="d in destinations" :key="d.id" :value="d.id">
                    PON {{ path(d) }} {{ d.description }}
                </option>
            </select></label
        >
        <small v-if="loading">{{
            t("Memeriksa ID kosong…", "Checking free IDs…")
        }}</small>
        <ol>
            <li v-for="(r, i) in rows" :key="r.id">
                <div>
                    <strong>{{
                        r.identity.name || r.identity.serial
                    }}</strong><small
                        >{{ r.identity.name ? r.identity.serial + " · " : ""
                        }}{{ r.olt }} · {{ path(r.binding.address) }}:{{
                            r.binding.address.onu_index
                        }}</small
                    >
                </div>
                <span v-if="confirmed.includes(i)">{{
                    t("Terhapus", "Removed")
                }}</span><span v-else-if="i < sent">{{
                    t("Terkirim", "Sent")
                }}</span
                ><span v-else-if="finished">{{
                    i === sent && error
                        ? t("Periksa", "Check")
                        : t("Belum dikirim", "Not sent")
                }}</span
                ><span v-else-if="copying && indices[i]"
                    >ID {{ indices[i] }}</span
                >
            </li>
        </ol>
        <p v-if="error" role="alert">{{ error }}</p>
        <template v-if="!busy && !finished">
            <small>{{
                t(
                    "Perubahan langsung berlaku di OLT melalui Telnet tanpa enkripsi. Biarkan halaman terbuka selama proses.",
                    "Changes apply directly via unencrypted Telnet. Keep this page open.",
                )
            }}</small>
            <label
                >{{ t("Ketik ", "Type ") }}<b>{{ required }}</b
                ><input v-model="phrase" autocomplete="off"
            /></label>
        </template>
        <p v-else role="status">
            {{ sent }} / {{ rows.length }} {{ t("terkirim", "sent") }}.
            {{
                progress ||
                (sent && confirmed.length === sent
                    ? t("Penghapusan terverifikasi.", "Removal verified.")
                    : t(
                          "Periksa hasil setelah polling.",
                          "Verify after polling.",
                      ))
            }}
        </p>
        <footer>
            <button v-if="busy" @click="stopped = true">
                {{
                    t("Hentikan setelah aksi ini", "Stop after current action")
                }}
            </button>
            <template v-else
                ><button @click="close">
                    {{ finished ? t("Tutup", "Close") : t("Batal", "Cancel") }}
                </button>
                <button
                    v-if="!finished"
                    :class="copying ? 'primary' : 'remove'"
                    :disabled="!ready"
                    @click="run"
                >
                    {{ copying ? t("Salin", "Copy") : t("Hapus", "Delete") }}
                    {{ rows.length }} ONU
                </button></template
            >
        </footer>
    </dialog>
</template>
<style scoped>
.bulk,
footer,
li {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}
.bulk {
    padding: 12px;
    background: var(--soft);
}
.bulk strong {
    margin-right: auto;
}
.bulk small {
    flex-basis: 100%;
}
.remove,
[role="alert"] {
    color: var(--red);
}
dialog.batch {
    width: min(540px, calc(100vw - 24px));
}
label,
select,
input,
small {
    display: block;
}
label,
footer {
    margin-top: 14px;
}
select,
input {
    width: 100%;
    margin-top: 6px;
}
ol {
    max-height: 32vh;
    overflow: auto;
    padding: 0;
}
li {
    padding: 8px 0;
    border-bottom: 1px solid var(--border);
    justify-content: space-between;
    overflow-wrap: anywhere;
}
li div {
    flex: 1;
    min-width: 0;
}
small {
    color: var(--muted);
}
footer {
    justify-content: flex-end;
}
</style>
