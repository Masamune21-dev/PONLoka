<script setup lang="ts">
import { notify, confirmAction } from "./feedback";
import { ref, computed, nextTick } from "vue";
import { useForm } from "@inertiajs/vue3";
import { X, Server, Cable } from "@lucide/vue";
import type { Connection } from "./OltStatus.vue";
import type { Port } from "./PonPorts.vue";
export type DeviceRecord = {
    id: string;
    name: string;
    site_id: string;
    vendor: string;
    model: string;
    rack: string | null;
    firmware: string | null;
    chassis_serial: string | null;
    detected_serial?: string | null;
    detected_firmware?: string | null;
    inventory_only: boolean;
    inventory_revision: number;
};
export type Site = { id: string; name: string; can_connect: boolean };
const p = defineProps<{
    sites: Site[];
    live: boolean;
    pollingEnabled: boolean;
    connection: Connection | null;
    en: boolean;
    root: string;
}>();
const t = (id: string, en: string) => (p.en ? en : id);
const dialog = ref<HTMLDialogElement>();
const device = ref<DeviceRecord>();
const port = ref<Port>();
const form = useForm({
    connect: false,
    ip: "",
    snmp_port: 161,
    community: "",
    write_action: "keep",
    write_community: "",
    cli_action: "keep",
    cli_transport: "ssh",
    cli_port: 22,
    cli_username: "",
    cli_password: "",
    site_id: "",
    name: "",
    vendor: "ZTE",
    model: "",
    rack: "",
    firmware: "",
    chassis_serial: "",
    revision: 0,
    description: "",
});
const permitted = computed(
    () =>
        p.live &&
        !port.value &&
        p.sites.some((s) => s.id === form.site_id && s.can_connect),
);
const connected = computed(() => permitted.value && form.connect);
function clearSecrets() {
    form.community =
        form.write_community =
        form.cli_username =
        form.cli_password =
            "";
}
function selectMode() {
    clearSecrets();
    form.write_action = form.cli_action = "keep";
    form.cli_transport = p.connection?.cli_transport ?? "ssh";
    form.cli_port = p.connection?.cli_port ?? 22;
    if (connected.value) {
        form.vendor = "ZTE";
        if (!["C300", "C320"].includes(form.model)) form.model = "";
    }
}
const title = computed(() =>
    port.value
        ? t("Deskripsi PON", "PON description") +
          " " +
          port.value.slot +
          "/" +
          port.value.port
        : device.value
          ? t("Edit OLT", "Edit OLT")
          : t("Tambah OLT", "Add OLT"),
);
async function open(olt?: DeviceRecord, record?: Port) {
    device.value = olt;
    port.value = record;
    form.reset();
    form.clearErrors();
    form.site_id = olt?.site_id ?? p.sites[0]?.id ?? "";
    if (olt && !record) {
        form.name = olt.name;
        form.vendor = olt.vendor;
        form.model = olt.model;
        form.rack = olt.rack ?? "";
        form.firmware = olt.firmware ?? "";
        form.chassis_serial = olt.chassis_serial ?? "";
        form.revision = olt.inventory_revision;
    }
    form.connect = permitted.value && (!olt || !!p.connection);
    form.ip = p.connection?.ip ?? "";
    form.snmp_port = p.connection?.port ?? 161;
    selectMode();
    if (record) {
        form.description = record.description ?? "";
        form.revision = record.inventory_revision;
    }
    await nextTick();
    dialog.value?.showModal();
}
defineExpose({ open });
async function save() {
    if (form.processing) return;
    if (connected.value && device.value) {
        const remove = [
            form.write_action === "remove" ? "SNMP Write" : "",
            form.cli_action === "remove"
                ? t("CLI dan katalog layanan", "CLI and service catalog")
                : "",
        ].filter(Boolean);
        if (
            remove.length &&
            !(await confirmAction(
                t("Hapus profil akses?", "Remove access profiles?"),
                device.value.name +
                    " · " +
                    remove.join(", ") +
                    "\n" +
                    t(
                        "NMS akan menghapus data akses yang dipilih. Konfigurasi perangkat tetap sama.",
                        "NMS will remove the selected access data. Device configuration stays unchanged.",
                    ),
                t("Hapus dan simpan", "Remove and save"),
                p.en,
            ))
        )
            return;
    }
    const url =
        p.root +
        "/olts" +
        (device.value ? "/" + device.value.id : "") +
        (port.value ? "/ports/" + port.value.id : "");
    form.transform((data) => ({
        ...data,
        connect: connected.value,
        community: connected.value ? data.community : "",
        write_community:
            connected.value && data.write_action === "replace"
                ? data.write_community
                : "",
        cli_username:
            connected.value && data.cli_action === "replace"
                ? data.cli_username
                : "",
        cli_password:
            connected.value && data.cli_action === "replace"
                ? data.cli_password
                : "",
    }));
    form.submit(device.value ? "patch" : "post", url, {
        preserveState: "errors",
        preserveScroll: !!device.value,
        onFinish: clearSecrets,
        onSuccess: () => {
            notify(
                port.value
                    ? t("Deskripsi PON disimpan.", "PON description saved.")
                    : device.value
                      ? t("Perubahan OLT disimpan.", "OLT updated.")
                      : t("OLT ditambahkan.", "OLT added."),
            );
            clearSecrets();
            dialog.value?.close();
        },
    });
}
const message = computed(() => {
    if (form.errors.cli_port === "not_allowed")
        return t(
            "Protokol dan port CLI belum diizinkan admin untuk IP di lokasi ini.",
            "The CLI protocol and port are not approved for this IP at this site.",
        );
    if (form.errors.write_community === "same_read")
        return t(
            "Gunakan community tulis yang berbeda dari community baca.",
            "Use a separate write community.",
        );
    if (form.errors.ip === "not_allowed")
        return t(
            "IP dan port belum diizinkan untuk lokasi ini. Minta admin mendaftarkan alamat di server NMS.",
            "Ask the NMS administrator to authorize this IP and port for this site.",
        );
    if (form.errors.ip === "duplicate")
        return t(
            "Alamat SNMP sudah terdaftar.",
            "SNMP address already registered.",
        );
    if (form.errors.revision)
        return t(
            "Data sudah berubah. Tutup dan buka kembali formulir.",
            "The record changed. Close and reopen this form.",
        );
    if (form.errors.name === "duplicate")
        return t("Nama OLT sudah digunakan.", "OLT name already in use.");
    if (form.errors.chassis_serial === "duplicate")
        return t(
            "Nomor seri sasis sudah digunakan.",
            "Chassis serial already in use.",
        );
    return Object.values(form.errors)[0];
});
</script>
<template>
    <dialog
        class="inventory-modal"
        ref="dialog"
        aria-labelledby="editor-title"
        @close="clearSecrets"
        :class="{ expanded: connected }"
        @cancel="form.processing && $event.preventDefault()"
    >
        <form @submit.prevent="save">
            <div class="row">
                <h2 id="editor-title">
                    <component :is="port ? Cable : Server" />{{ title }}
                </h2>
                <button
                    type="button"
                    :aria-label="t('Tutup', 'Close')"
                    :disabled="form.processing"
                    @click="dialog?.close()"
                >
                    <X />
                </button>
            </div>
            <p v-if="connected && !pollingEnabled">
                {{
                    t(
                        "Koneksi akan disimpan. Pengujian menunggu polling jaringan diaktifkan.",
                        "Connection will be saved. Testing waits until network polling resumes.",
                    )
                }}
            </p>
            <p v-else-if="connected">
                {{
                    t(
                        "Uji koneksi hanya membaca PON dan ONU melalui SNMP.",
                        "The connection test only reads PON ports and ONUs via SNMP.",
                    )
                }}
            </p>
            <p v-else>
                {{
                    t(
                        "Disimpan di inventaris NMS. Konfigurasi perangkat tetap sama.",
                        "Saved in NMS inventory only. Device settings stay unchanged.",
                    )
                }}
            </p>
            <template v-if="!port"
                ><div class="profiles">
                    <div class="column">
                        <div class="fields" v-if="live">
                            <label v-if="permitted && !connection"
                                >{{ t("Pemantauan", "Monitoring")
                                }}<select
                                    v-model="form.connect"
                                    @change="selectMode"
                                >
                                    <option :value="true">SNMP v2c</option>
                                    <option :value="false">
                                        {{
                                            t(
                                                "Inventaris saja",
                                                "Inventory only",
                                            )
                                        }}
                                    </option>
                                </select></label
                            >
                            <label
                                >{{ t("Lokasi", "Site")
                                }}<select
                                    name="site_id"
                                    :disabled="!!device"
                                    v-model="form.site_id"
                                    @change="
                                        form.connect = permitted;
                                        selectMode();
                                    "
                                >
                                    <option
                                        v-for="s in sites"
                                        :key="s.id"
                                        :value="s.id"
                                    >
                                        {{ s.name }}
                                    </option>
                                </select></label
                            >
                        </div>
                        <label v-else
                            >{{ t("Lokasi", "Site")
                            }}<select
                                name="site_id"
                                required
                                :disabled="!!device"
                                v-model="form.site_id"
                            >
                                <option
                                    v-for="s in sites"
                                    :key="s.id"
                                    :value="s.id"
                                >
                                    {{ s.name }}
                                </option>
                            </select></label
                        >
                        <label
                            >{{ t("Nama OLT", "OLT name")
                            }}<input
                                name="name"
                                required
                                maxlength="64"
                                placeholder="OLT-01"
                                v-model.trim="form.name"
                        /></label>
                        <div class="fields">
                            <label
                                >Vendor<input
                                    name="vendor"
                                    required
                                    readonly
                                    maxlength="40"
                                    v-model.trim="form.vendor"
                            /></label>
                            <label
                                >Model<select
                                    name="model"
                                    required
                                    :disabled="
                                        !!connection ||
                                        (!!device && !device.inventory_only)
                                    "
                                    v-model="form.model"
                                >
                                    <option value="" disabled>
                                        {{ t("Pilih model", "Select model") }}
                                    </option>
                                    <option>C300</option>
                                    <option>C320</option>
                                </select></label
                            >
                        </div>
                        <section v-if="connected" class="endpoint">
                            <strong>SNMP Read</strong>
                            <div class="fields">
                                <label
                                    >{{ t("IPv4 manajemen", "Management IPv4")
                                    }}<input
                                        required
                                        name="ip"
                                        maxlength="15"
                                        :readonly="!!connection"
                                        v-model.trim="form.ip"
                                        autocomplete="off"
                                /></label>
                                <label
                                    >Port UDP<input
                                        required
                                        name="snmp_port"
                                        type="number"
                                        min="1"
                                        max="65535"
                                        :readonly="!!connection"
                                        v-model.number="form.snmp_port"
                                /></label>
                            </div>
                            <label
                                >{{
                                    t(
                                        "Community baca saja",
                                        "Read-only community",
                                    )
                                }}<input
                                    name="community"
                                    type="password"
                                    :required="!connection"
                                    :placeholder="
                                        connection
                                            ? t(
                                                  'Kosongkan jika tetap',
                                                  'Leave blank to keep',
                                              )
                                            : ''
                                    "
                                    autocomplete="new-password"
                                    maxlength="128"
                                    v-model="form.community"
                            /></label>
                            <small v-if="!connection">{{
                                t(
                                    "Gunakan IP dan port yang sudah diizinkan admin untuk lokasi ini.",
                                    "Use an IP and port approved by the administrator for this site.",
                                )
                            }}</small>
                        </section>
                    </div>
                    <div class="column advanced" v-if="connected">
                        <section class="endpoint">
                            <label
                                >SNMP Write<select
                                    name="write_action"
                                    v-model="form.write_action"
                                    @change="form.write_community = ''"
                                >
                                    <option value="keep">
                                        {{
                                            connection?.has_write
                                                ? t(
                                                      "Pertahankan profil",
                                                      "Keep profile",
                                                  )
                                                : t(
                                                      "Tidak digunakan",
                                                      "Not configured",
                                                  )
                                        }}
                                    </option>
                                    <option value="replace">
                                        {{
                                            connection?.has_write
                                                ? t(
                                                      "Ganti community",
                                                      "Replace community",
                                                  )
                                                : t(
                                                      "Tambah community",
                                                      "Add community",
                                                  )
                                        }}
                                    </option>
                                    <option
                                        v-if="connection?.has_write"
                                        value="remove"
                                    >
                                        {{
                                            t("Hapus profil", "Remove profile")
                                        }}
                                    </option>
                                </select></label
                            >
                            <label v-if="form.write_action === 'replace'"
                                >{{ t("Community tulis", "Write community")
                                }}<input
                                    type="password"
                                    name="write_community"
                                    required
                                    maxlength="128"
                                    autocomplete="new-password"
                                    v-model="form.write_community"
                            /></label>
                        </section>
                        <section class="endpoint">
                            <label
                                >{{ t("Akses CLI", "CLI access")
                                }}<select
                                    name="cli_action"
                                    v-model="form.cli_action"
                                    @change="
                                        form.cli_username = form.cli_password =
                                            ''
                                    "
                                >
                                    <option value="keep">
                                        {{
                                            connection?.cli_transport
                                                ? t("Pertahankan", "Keep") +
                                                  " " +
                                                  connection.cli_transport.toUpperCase() +
                                                  " · " +
                                                  connection.cli_port
                                                : t(
                                                      "Tidak digunakan",
                                                      "Not configured",
                                                  )
                                        }}
                                    </option>
                                    <option value="replace">
                                        {{
                                            connection?.cli_transport
                                                ? t(
                                                      "Ganti profil",
                                                      "Replace profile",
                                                  )
                                                : t(
                                                      "Tambah profil",
                                                      "Add profile",
                                                  )
                                        }}
                                    </option>
                                    <option
                                        v-if="connection?.cli_transport"
                                        value="remove"
                                    >
                                        {{
                                            t("Hapus profil", "Remove profile")
                                        }}
                                    </option>
                                </select></label
                            >
                            <template v-if="form.cli_action === 'replace'">
                                <div class="fields">
                                    <label
                                        >{{ t("Protokol", "Protocol")
                                        }}<select
                                            name="cli_transport"
                                            v-model="form.cli_transport"
                                            @change="
                                                form.cli_port =
                                                    form.cli_transport === 'ssh'
                                                        ? 22
                                                        : 23
                                            "
                                        >
                                            <option value="ssh">SSH</option>
                                            <option value="telnet">
                                                Telnet
                                            </option>
                                        </select></label
                                    >
                                    <label
                                        >Port TCP<input
                                            name="cli_port"
                                            type="number"
                                            v-model.number="form.cli_port"
                                            required
                                            min="1"
                                            max="65535"
                                    /></label>
                                </div>
                                <small
                                    v-if="form.cli_transport === 'telnet'"
                                    class="warn"
                                    >{{
                                        t(
                                            "Telnet mengirim kredensial tanpa enkripsi.",
                                            "Telnet sends credentials in clear text.",
                                        )
                                    }}</small
                                >
                                <label
                                    >Username CLI<input
                                        name="cli_username"
                                        required
                                        maxlength="128"
                                        v-model.trim="form.cli_username"
                                        autocomplete="off"
                                /></label>
                                <label
                                    >{{ t("Kata sandi CLI", "CLI password")
                                    }}<input
                                        name="cli_password"
                                        required
                                        type="password"
                                        maxlength="512"
                                        autocomplete="new-password"
                                        v-model="form.cli_password"
                                /></label>
                            </template>
                        </section>
                        <small>{{
                            t(
                                "Profil opsional disimpan terenkripsi. Perintah tulis dan terminal CLI belum aktif.",
                                "Optional profiles are stored encrypted. Write operations and the CLI terminal are disabled.",
                            )
                        }}</small>
                    </div>
                </div>
                <details :open="!connected">
                    <summary v-if="connected">
                        {{ t("Informasi tambahan", "Additional information") }}
                    </summary>
                    <label
                        >{{ t("Nomor seri sasis", "Chassis serial")
                        }}<input
                            name="chassis_serial"
                            :placeholder="device?.detected_serial ?? undefined"
                            maxlength="80"
                            v-model.trim="form.chassis_serial"
                    /></label>
                    <div class="fields">
                        <label
                            >Firmware<input
                                name="firmware"
                                :placeholder="
                                    device?.detected_firmware ?? undefined
                                "
                                maxlength="100"
                                v-model.trim="form.firmware"
                        /></label>
                        <label
                            >{{ t("Rak / posisi", "Rack / position")
                            }}<input
                                name="rack"
                                maxlength="100"
                                v-model.trim="form.rack"
                        /></label>
                    </div>
                </details>
                <small v-if="!device && !connected">{{
                    t(
                        "OLT baru belum terhubung ke agen polling.",
                        "New OLTs have no polling agent.",
                    )
                }}</small>
            </template>
            <template v-else>
                <strong>{{ device?.name }}</strong>
                <label
                    >{{ t("Deskripsi port", "Port description")
                    }}<input
                        name="description"
                        maxlength="160"
                        v-model.trim="form.description"
                /></label>
            </template>
            <div role="alert" class="bad" v-if="form.hasErrors">
                {{ message }}
            </div>
            <div class="row">
                <button
                    type="button"
                    :disabled="form.processing"
                    @click="dialog?.close()"
                >
                    {{ t("Batal", "Cancel") }}</button><button
                    class="primary"
                    :disabled="form.processing"
                >
                    {{
                        form.processing
                            ? t("Menyimpan…", "Saving…")
                            : pollingEnabled && connected && !connection
                              ? t("Simpan & uji SNMP", "Save & test SNMP")
                              : t("Simpan", "Save")
                    }}
                </button>
            </div>
        </form>
    </dialog>
</template>
<style scoped>
.endpoint,
details[open] {
    display: grid;
    gap: 12px;
    min-width: 0;
}
.endpoint {
    padding: 14px;
    background: var(--soft);
    border-radius: 12px;
}
summary {
    cursor: pointer;
    color: var(--accent);
    font-weight: 600;
}
input,
select {
    min-width: 0;
}
.profiles,
.column {
    display: grid;
    gap: 14px;
    min-width: 0;
    align-content: start;
    grid-template-columns: minmax(0, 1fr);
}
.expanded form > .row:last-child {
    position: sticky;
    bottom: -1px;
    background: var(--paper);
    box-shadow: 0 24px var(--paper);
    padding-top: 10px;
    border-top: 1px solid var(--line);
}
.expanded {
    scroll-padding-bottom: 76px;
}
@media (min-width: 800px) and (max-height: 840px) {
    dialog.expanded {
        max-height: 96dvh;
        padding: 16px 22px;
    }
    .expanded form,
    .expanded .column,
    .expanded .endpoint {
        gap: 9px;
    }
    .expanded .endpoint {
        padding: 10px 14px;
    }
    .expanded .advanced > small {
        font-size: 12px;
    }
}
dialog.expanded {
    width: min(844px, 94vw);
}
@media (min-width: 800px) {
    .expanded .profiles {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 24px;
    }
}
@media (max-width: 440px) {
    .endpoint .fields {
        grid-template-columns: minmax(0, 1fr);
    }
}
dialog {
    margin: auto;
    width: min(490px, 94vw);
    max-height: 92dvh;
    border: 1px solid var(--border);
    border-radius: 18px;
    color: var(--text);
    background: var(--paper);
    padding: clamp(14px, 3vw, 24px);
}
dialog::backdrop {
    background: #030c20b8;
    backdrop-filter: blur(6px);
}
form,
label {
    display: grid;
    gap: 12px;
    min-width: 0;
    grid-template-columns: minmax(0, 1fr);
}
label {
    gap: 5px;
    font-weight: 600;
}
input,
select {
    width: 100%;
    font-weight: 400;
}
.fields {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 12px;
}
.row {
    display: flex;
    justify-content: space-between;
    align-items: center;
}
p,
small {
    color: var(--muted);
    font-size: 13px;
}
strong {
    overflow-wrap: anywhere;
}
</style>
