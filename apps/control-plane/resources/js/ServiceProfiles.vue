<script setup lang="ts">
import { wibStamp } from "./time";
import { useProvision } from "./provision";
import { notify, confirmAction } from "./feedback";
import { ref, computed } from "vue";
import { Link, router } from "@inertiajs/vue3";
import { List, RefreshCw, Plus, X, Save, Trash2 } from "@lucide/vue";
import type { Connection } from "./OltStatus.vue";
export type Profile = {
    name: string;
    kind: string;
    details: Record<string, string>;
};
const p = defineProps<{ connection: Connection; en: boolean; url: string }>();
const t = (id: string, en: string) => (p.en ? en : id);
const q = ref(""),
    kind = ref(""),
    busy = ref(false),
    error = ref("");
const visible = computed(() =>
    (p.connection.catalog ?? []).filter(
        (o) =>
            (!kind.value || o.kind === kind.value) &&
            [o.name, o.kind, ...Object.values(o.details)]
                .join(" ")
                .toLowerCase()
                .includes(q.value.trim().toLowerCase()),
    ),
);
const saving = useProvision(p.url, p.en);
const creating = ref(false);
const types = ["T-CONT", "Traffic", "VLAN", "IP", "ONU"];
const defaults = () => ({
    kind: "T-CONT",
    name: "",
    type: 4,
    maximum: "",
    sir: "",
    pir: "",
    vlan: "",
    tag: "tag",
    pri: 0,
    gateway: "",
    dns: "",
    dns2: "",
    notes: "",
});
const form = ref(defaults());
async function save(remove?: Profile) {
    const item = remove ?? form.value;
    const ok = await saving.run(
        remove ? "remove" : "add",
        remove ? { kind: item.kind, name: item.name } : form.value,
        remove
            ? t("Hapus profil dari OLT?", "Delete profile from OLT?")
            : t("Tambah profil di OLT?", "Create profile on OLT?"),
        p.connection.ip +
            " · " +
            item.kind +
            " · " +
            item.name +
            (remove
                ? t(
                      " · Pastikan tidak dipakai layanan aktif.",
                      " · Check that no active service uses it.",
                  )
                : ""),
    );
    if (ok) {
        creating.value = false;
        form.value = defaults();
        kind.value = item.kind;
        q.value = "";
        router.reload({ only: ["connection"] });
    }
}
async function load() {
    if (
        busy.value ||
        !(await confirmAction(
            t("Baca profil layanan?", "Read service profiles?"),
            t(
                "Telnet mengirim kredensial tanpa enkripsi. Baca profil layanan dari ",
                "Telnet sends credentials in clear text. Read service profiles from ",
            ) +
                p.connection.ip +
                ":" +
                p.connection.cli_port +
                "?\n\nshow gpon profile tcont\nshow gpon onu profile vlan\nshow gpon onu profile ip\nshow onu-type\nshow gpon profile traffic",
            t("Baca profil", "Read profiles"),
            p.en,
        ))
    )
        return;
    busy.value = true;
    error.value = "";
    router.post(
        p.url + "/service-profiles",
        { confirm: true, confirm_profiles: true },
        {
            preserveScroll: true,
            onSuccess: () =>
                notify(
                    t(
                        "Profil layanan diperbarui.",
                        "Service profiles updated.",
                    ),
                ),
            onError: (e) => {
                error.value =
                    e.access_check === "cooldown"
                        ? t(
                              "Tunggu satu menit sejak akses CLI terakhir.",
                              "Wait one minute after the last CLI access.",
                          )
                        : e.catalog === "incomplete"
                          ? t(
                                "Data profil tidak lengkap. Hasil sebelumnya dipertahankan.",
                                "Incomplete catalog. Last results retained.",
                            )
                          : t(
                                "Profil gagal dibaca. Periksa izin dan akses CLI.",
                                "Read failed. Check CLI access and permissions.",
                            );
            },
            onFinish: () => {
                busy.value = false;
            },
        },
    );
}
</script>
<template>
    <section class="panel catalog">
        <div class="section-head">
            <div>
                <h2>
                    <List />{{ t("Katalog layanan", "Service catalog")
                    }}<span v-if="connection.catalog_at" class="total">{{
                        connection.catalog?.length
                    }}</span>
                </h2>
                <small v-if="connection.catalog_at"
                    >{{ t("Terakhir dibaca", "Last read") }} ·
                    {{ wibStamp(connection.catalog_at, en) }}</small
                >
                <small v-else>{{
                    t(
                        "Profil T-CONT, Traffic, VLAN, IP, dan tipe ONU",
                        "T-CONT, Traffic, VLAN, IP and ONU type profiles",
                    )
                }}</small>
            </div>
            <button
                v-if="connection.cli_transport === 'telnet'"
                class="read-profiles"
                type="button"
                :disabled="busy"
                @click="load"
            >
                <RefreshCw />{{
                    busy
                        ? t("Membaca…", "Reading…")
                        : t("Baca profil", "Read profiles")
                }}
            </button>
        </div>
        <div class="work" v-if="connection.cli_transport === 'telnet'">
            <div class="work-actions">
                <button
                    class="primary"
                    :disabled="busy || saving.busy.value"
                    @click="
                        creating = !creating;
                        form.kind = kind || 'T-CONT';
                    "
                >
                    <X v-if="creating" aria-hidden="true" /><Plus
                        v-else
                        aria-hidden="true"
                    />{{
                        creating
                            ? t("Batal", "Cancel")
                            : t("Tambah profil", "Add profile")
                    }}</button
                ><small
                    v-if="connection.catalog?.length && !connection.catalog_at"
                    >{{
                        t(
                            "Jenis yang diubah sudah dibaca ulang. Pilih Baca profil untuk menyegarkan semua jenis.",
                            "Changed profile type refreshed. Read profiles to refresh all types.",
                        )
                    }}</small
                >
            </div>
            <form v-if="creating" @submit.prevent="save()" class="work-grid">
                <label
                    >{{ t("Jenis", "Type")
                    }}<select v-model="form.kind">
                        <option v-for="k in types" :key="k">{{ k }}</option>
                    </select></label
                >
                <label
                    >{{ t("Nama", "Name")
                    }}<input required maxlength="64" v-model.trim="form.name"
                /></label>
                <template v-if="form.kind === 'T-CONT'"
                    ><label
                        >Type<select v-model="form.type">
                            <option v-for="i in 5" :key="i">{{ i }}</option>
                        </select></label
                    ><label
                        >Maximum (kbps)<input
                            v-model="form.maximum"
                            required
                            type="number"
                            min="64"
                            max="9953280" /></label
                ></template>
                <template v-if="form.kind === 'Traffic'"
                    ><label
                        >SIR (kbps)<input
                            v-model="form.sir"
                            required
                            type="number"
                            min="64"
                            max="9953280" /></label
                    ><label
                        >PIR (kbps)<input
                            v-model="form.pir"
                            required
                            type="number"
                            :min="form.sir || 64"
                            max="9953280" /></label
                ></template>
                <template v-if="form.kind === 'VLAN'"
                    ><label
                        >CVLAN<input
                            required
                            type="number"
                            min="1"
                            max="4094"
                            v-model="form.vlan" /></label
                    ><label
                        >Tag mode<select v-model="form.tag">
                            <option>tag</option>
                            <option>untag</option>
                            <option>translate</option>
                        </select></label
                    ><label
                        >Priority<input
                            type="number"
                            min="0"
                            max="7"
                            required
                            v-model="form.pri" /></label
                ></template>
                <template v-if="form.kind === 'IP'"
                    ><label
                        >Gateway<input
                            required
                            v-model.trim="form.gateway" /></label
                    ><label>DNS 1<input v-model.trim="form.dns" /></label
                    ><label>DNS 2<input v-model.trim="form.dns2" /></label
                ></template>
                <label v-if="form.kind === 'ONU'"
                    >{{ t("Deskripsi", "Description") }} GPON<input
                        v-model.trim="form.notes"
                        maxlength="80"
                /></label>
                <button class="primary" :disabled="saving.busy.value || busy">
                    <Save aria-hidden="true" />{{
                        t("Simpan profil", "Save profile")
                    }}
                </button>
            </form>
        </div>
        <div v-if="error" role="alert" class="toolbar">
            {{ error }}
        </div>
        <div
            class="empty-catalog"
            v-if="!connection.catalog_at && !connection.catalog?.length"
        >
            <template v-if="connection.cli_transport === 'telnet'">
                <strong>{{
                    t("Profil belum dibaca", "No profiles loaded")
                }}</strong>
                <p>
                    {{
                        t(
                            "Pilih Baca profil untuk mengambil data dari OLT melalui Telnet. Periksa tujuan sebelum mengonfirmasi.",
                            "Select Read profiles to load the catalog via Telnet. Verify the destination before confirming.",
                        )
                    }}
                </p>
            </template>
            <template v-else
                ><strong>{{
                    t(
                        "Pembacaan profil memerlukan akses Telnet",
                        "Profile reading requires Telnet access",
                    )
                }}</strong>
                <p>
                    {{
                        t(
                            "Periksa pengaturan CLI di Edit OLT.",
                            "Check the CLI settings in Edit OLT.",
                        )
                    }}
                </p>
                <Link :href="url" class="inline-action">{{
                    t("Buka detail OLT", "Open OLT details")
                }}</Link></template
            >
        </div>
        <template v-else>
            <div class="toolbar">
                <div
                    class="choices"
                    role="group"
                    :aria-label="t('Jenis profil', 'Profile type')"
                >
                    <button
                        v-for="type in ['', ...types]"
                        :key="type"
                        type="button"
                        :aria-pressed="kind === type"
                        @click="kind = type"
                    >
                        {{ type || t("Semua", "All") }}
                        <b>{{
                            connection.catalog?.filter(
                                (row) => !type || row.kind === type,
                            ).length
                        }}</b>
                    </button>
                </div>
                <input
                    type="search"
                    v-model="q"
                    :aria-label="t('Cari profil', 'Search profiles')"
                    :placeholder="t('Nama, VLAN, IP', 'Name, VLAN, IP')"
                />
            </div>
            <div class="results">
                <table>
                    <thead>
                        <tr>
                            <th>{{ t("Jenis", "Type") }}</th>
                            <th>{{ t("Nama profil", "Profile name") }}</th>
                            <th>Parameter</th>
                            <th class="row-actions">
                                {{ t("Aksi", "Action") }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="o in visible" :key="o.kind + o.name">
                            <td :data-label="t('Jenis', 'Type')">
                                {{ o.kind }}
                            </td>
                            <td :data-label="t('Nama', 'Name')">
                                {{ o.name }}
                            </td>
                            <td data-label="Parameter">
                                <span>{{
                                    Object.entries(o.details)
                                        .map(([k, v]) => k + " " + v)
                                        .join(" · ")
                                }}</span>
                            </td>
                            <td
                                class="row-actions"
                                :data-label="t('Aksi', 'Action')"
                            >
                                <button
                                    class="action-icon danger"
                                    :title="
                                        t('Hapus profil ', 'Delete profile ') +
                                        o.kind +
                                        ' · ' +
                                        o.name
                                    "
                                    :aria-label="
                                        t('Hapus profil ', 'Delete profile ') +
                                        o.kind +
                                        ' · ' +
                                        o.name
                                    "
                                    :disabled="busy || saving.busy.value"
                                    @click="save(o)"
                                >
                                    <Trash2 aria-hidden="true" />
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <div v-if="!visible.length" class="toolbar">
                    {{ t("Tidak ada hasil yang cocok.", "No matches.") }}
                </div>
            </div>
        </template>
    </section>
</template>
<style scoped src="./olt-panel.css"></style>
<style scoped>
.read-profiles {
    background: var(--accent);
    color: var(--on);
    border-color: var(--accent);
}
.empty-catalog {
    padding: 36px 20px;
    text-align: center;
    border-top: 1px solid var(--line);
}
.empty-catalog p {
    margin: 8px auto;
    max-width: 58ch;
    color: var(--muted);
}
</style>
