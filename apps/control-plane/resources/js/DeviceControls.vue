<script setup lang="ts">
import { computed, ref } from "vue";
import axios from "axios";
import { controlFailure } from "./controlFailure";
import { RotateCw, Power, PowerOff, Trash2, TriangleAlert } from "@lucide/vue";
import type { Onu } from "./Network.vue";
import { notify } from "./feedback";
const p = defineProps<{
    row: Onu;
    root: string;
    en: boolean;
    access?: { admin: boolean; cli: boolean };
    busy: boolean;
}>();
const emit = defineEmits<{
    confirming: [value: boolean];
    sending: [value: boolean];
    done: [];
    deleted: [];
}>();
const t = (id: string, en: string) => (p.en ? en : id);
const options = [
    {
        key: "reboot",
        label: "Reboot",
        icon: RotateCw,
        id: "ONU akan dimulai ulang. Koneksi pelanggan akan terputus sementara.",
        en: "The ONU will restart. Service will be interrupted temporarily.",
    },
    {
        key: "enable",
        label: "Enable",
        icon: Power,
        id: "Aktifkan kembali layanan ONU ini.",
        en: "Enable service for this ONU.",
    },
    {
        key: "disable",
        label: "Disable",
        icon: PowerOff,
        id: "Koneksi pelanggan akan terputus sampai ONU diaktifkan kembali.",
        en: "Service will stop until this ONU is enabled again.",
    },
    {
        key: "delete",
        label: "Delete",
        icon: Trash2,
        id: "Registrasi ONU akan dihapus dari OLT. Pelanggan perlu didaftarkan ulang untuk kembali terhubung.",
        en: "Remove this registration from the OLT. Restoring service requires registering the ONU again.",
    },
] as const;
type Action = (typeof options)[number];
const choice = ref<Action>();
const serial = ref("");
const pending = ref(false);
const error = ref("");
const cancel = ref<HTMLButtonElement>();
const cli = (a: Action) => a.key === "delete" || a.key === "reboot";
function blocked(a: Action) {
    if (p.busy || pending.value) return true;
    if (cli(a))
        return (
            !p.access?.cli ||
            (a.key === "reboot" && p.row.state.oper !== "online")
        );
    return (
        !p.access?.admin ||
        p.row.diagnostics.admin_state !==
            (a.key === "enable" ? "disabled" : "active")
    );
}
const valid = computed(
    () =>
        choice.value &&
        !blocked(choice.value) &&
        (choice.value.key !== "delete" ||
            serial.value.trim() === p.row.identity.serial),
);
function choose(item?: Action) {
    if (pending.value) return;
    choice.value = item;
    serial.value = "";
    error.value = "";
    emit("confirming", !!item);
    if (item) requestAnimationFrame(() => cancel.value?.focus());
}
defineExpose({ back: () => choose() });
async function submit() {
    const a = choice.value;
    if (!a || !valid.value) return;
    pending.value = true;
    emit("sending", true);
    let success = false,
        deleted = false;
    try {
        const response = await axios.post(
            p.root + "/onus/" + p.row.id + "/control",
            {
                action: a.key,
                confirm: true,
                request_id: crypto.randomUUID(),
                binding_id: p.row.binding.id,
                revision: p.row.binding.revision,
                serial: p.row.identity.serial,
                delete_serial: serial.value.trim() || null,
            },
            { timeout: 30000 },
        );
        deleted =
            a.key === "delete" &&
            response.status === 200 &&
            response.data.status === "confirmed";
        success =
            deleted ||
            (response.status === 202 && response.data.status === "sent");
        if (!success) throw Error();
    } catch (e) {
        const code = axios.isAxiosError(e) ? e.response?.status : undefined;
        const message = axios.isAxiosError(e)
            ? e.response?.data?.status
            : undefined;
        chooseAfterFailure();
        error.value =
            controlFailure(message, p.en) ??
            (code === 409
                ? t(
                      "Status atau penempatan berubah, atau ada aksi dalam satu menit terakhir. Muat ulang sebelum mencoba lagi.",
                      "Status or placement changed, or a recent action exists. Refresh first.",
                  )
                : code === 403 || code === 404
                  ? t(
                        "Periksa izin dan profil akses OLT.",
                        "Check permissions and access profiles.",
                    )
                  : code === 429
                    ? t(
                          "Batas tindakan tercapai. Tunggu satu menit.",
                          "Action limit reached. Wait one minute.",
                      )
                    : t(
                          "Hasil belum terkonfirmasi. Periksa perangkat sebelum mengulangi tindakan.",
                          "Result unconfirmed. Check the device before repeating this action.",
                      ));
    } finally {
        pending.value = false;
        emit("sending", false);
    }
    if (success) {
        const sn = p.row.identity.serial;
        emit("done");
        if (deleted) {
            notify(
                sn +
                    t(
                        " · Registrasi ONU di port ini telah dihapus.",
                        " · ONU registration removed from this port.",
                    ),
            );
            emit("deleted");
            return;
        }
        if (a.key === "delete") {
            notify(
                sn +
                    t(
                        " · Penghapusan belum terverifikasi. Polling akan memeriksa ulang. Jangan kirim ulang.",
                        " · Removal not yet verified. Polling will check again. Do not resend.",
                    ),
                "info",
            );
            return;
        }
        notify(
            a.label +
                " · " +
                p.row.identity.serial +
                t(
                    " — perintah dikirim. Tunggu polling berikutnya.",
                    " — command sent. Await the next poll.",
                ),
            "info",
        );
    }
}
function chooseAfterFailure() {
    choice.value = undefined;
    serial.value = "";
    emit("confirming", false);
}
</script>
<template>
    <div v-if="!choice" class="control-box">
        <div class="device-buttons">
            <button
                v-for="a in options"
                type="button"
                :key="a.key"
                :class="a.key"
                :disabled="blocked(a)"
                @click="choose(a)"
            >
                <component :is="a.icon" />{{ a.label }}
            </button>
        </div>
        <small v-if="!access?.cli || !access?.admin"
            >{{
                t(
                    "Periksa akses OLT untuk mengaktifkan",
                    "Check OLT access to enable",
                )
            }}
            {{
                [
                    !access?.cli ? "Telnet" : null,
                    !access?.admin ? "SNMP Write" : null,
                ]
                    .filter(Boolean)
                    .join(" / ")
            }}.</small
        >
        <div v-if="error" role="alert">{{ error }}</div>
    </div>
    <div v-else class="verify-action">
        <h3><TriangleAlert />{{ choice.label }} ONU?</h3>
        <p>{{ en ? choice.en : choice.id }}</p>
        <small>{{
            cli(choice)
                ? t(
                      "Telnet mengirim kredensial tanpa enkripsi.",
                      "Telnet transmits credentials in clear text.",
                  )
                : "SNMP Write · v2c"
        }}</small>
        <label v-if="choice.key === 'delete'"
            >{{ t("Ketik ulang nomor seri", "Retype the serial number")
            }}<input
                v-model="serial"
                autocomplete="off"
                spellcheck="false"
                :disabled="pending"
        /></label>
        <div class="buttons">
            <button
                type="button"
                ref="cancel"
                :disabled="pending"
                @click="choose()"
            >
                {{ t("Batal", "Cancel") }}
            </button>
            <button
                type="button"
                :disabled="!valid"
                :class="choice.key === 'enable' ? 'primary' : 'danger'"
                @click="submit"
            >
                {{ pending ? t("Mengirim…", "Sending…") : choice.label }}
            </button>
        </div>
    </div>
</template>
<style scoped>
.device-buttons {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 8px;
}
.device-buttons button {
    padding: 9px 5px;
    min-width: 0;
}
@media (max-width: 540px) {
    .device-buttons {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
    .buttons button {
        flex: 1;
    }
}
.verify-action {
    border-top: 1px solid var(--line);
    padding-top: 16px;
}
.verify-action p,
small {
    line-height: 1.5;
}
.verify-action h3 {
    font-size: 17px;
    margin: 0;
}
.verify-action input {
    font-family: "IBM Plex Mono", monospace;
}
.verify-action label {
    font-weight: 600;
}
.device-buttons button:not(:disabled):hover {
    border-color: currentColor;
}

.enable {
    color: var(--green);
}
.delete {
    color: var(--red);
}
.disable,
.verify-action svg {
    color: var(--amber);
}
button:disabled {
    cursor: not-allowed;
    color: var(--muted);
    background: var(--alt);
    border-color: var(--line);
    font-weight: 400;
}
.buttons,
h3 {
    display: flex;
    gap: 10px;
    align-items: center;
}
h3 {
    font-weight: 600;
}
.buttons {
    justify-content: flex-end;
    margin-top: 18px;
    flex-wrap: wrap;
}
.danger:not(:disabled) {
    background: #b42318;
    color: white;
    border-color: #b42318;
}
small {
    margin-top: 10px;
    color: var(--muted);
}
.verify-action p {
    padding: 0;
    margin-top: 10px;
}
label {
    display: grid;
    gap: 6px;
    margin-top: 14px;
}
input {
    min-width: 0;
    width: 100%;
}
</style>
