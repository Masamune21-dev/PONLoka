<script setup lang="ts">
import axios from "axios";
import { computed, ref, onMounted } from "vue";
import { router } from "@inertiajs/vue3";
import {
    RefreshCw,
    Timer,
    Download,
    HardDrive,
    HeartPulse,
    CircleCheck,
    CircleAlert,
    Clock,
} from "@lucide/vue";
import { confirmAction, notify } from "./feedback";
import { wibStamp } from "./time";
import SettingsForm from "./SettingsForm.vue";
import PollSwitch from "./PollSwitch.vue";
const p = defineProps<{
    root: string;
    tab: string;
    en: boolean;
    tenant: { simulation: boolean; polling_enabled: boolean };
}>();
const t = (id: string, en: string) => (p.en ? en : id);
const title = computed(() =>
    p.tab === "system"
        ? t("Kesehatan sistem", "System health")
        : p.tab === "backup"
          ? t("Backup konfigurasi OLT", "OLT configuration backup")
          : t("Interval polling per OLT", "Polling interval by OLT"),
);
const icon = computed(() =>
    p.tab === "system" ? HeartPulse : p.tab === "backup" ? HardDrive : Timer,
);
type Plan = {
    id: string;
    name: string;
    terminal: boolean;
    poll_minutes: number;
    daily_at: string | null;
    keep: number | null;
    result: string | null;
    attempt_day: string | null;
    files: { id: number; created_at: string }[];
};
type Health = {
    database: boolean;
    scheduler: boolean | null;
    reader: boolean;
    entity: boolean;
    terminal: boolean;
    checked: string;
    heartbeat: number | null;
};
const health = ref<Health>();
const checks = computed(
    () =>
        [
            ["database", t("Basis data", "Database")],
            ["scheduler", t("Penjadwal", "Scheduler")],
            ["reader", "SNMP · olt-reader"],
            ["entity", "SNMP · olt-entity"],
            ["terminal", t("Port lokal terminal", "Local terminal port")],
        ] as const,
);
const devices = ref<Plan[]>([]);
const selected = ref("");
const device = computed(() =>
    devices.value.find((d) => d.id === selected.value),
);
const busy = ref(false),
    error = ref(false),
    enabled = ref(false),
    daily = ref("02:00"),
    keep = ref(7),
    minutes = ref(1);
const api = p.root + "/preferences/";
function reset() {
    const d = device.value;
    enabled.value = !!d?.daily_at;
    daily.value = d?.daily_at ?? "02:00";
    keep.value = d?.keep ?? 7;
    minutes.value = d?.poll_minutes ?? 1;
}
async function load() {
    error.value = false;
    busy.value = true;
    try {
        if (p.tab === "system")
            health.value = (await axios.get(api + "health")).data;
        else {
            const { data } = await axios.get<Plan[]>(api + "plans");
            devices.value = data.filter(
                (d) => p.tab === "polling" || d.terminal,
            );
            if (!device.value) selected.value = devices.value[0]?.id ?? "";
            reset();
        }
    } catch {
        error.value = true;
    } finally {
        busy.value = false;
    }
}
onMounted(load);
async function save() {
    const d = device.value;
    if (!d || busy.value) return;
    const backup = p.tab === "backup";
    if (
        backup &&
        !(await confirmAction(
            t("Simpan jadwal backup?", "Save backup schedule?"),
            d.name +
                " · " +
                (enabled.value
                    ? daily.value +
                      " WIB · " +
                      keep.value +
                      t(" salinan terakhir", " latest copies")
                    : t(
                          "Backup otomatis akan dihentikan. Salinan lama tetap tersedia.",
                          "Automatic backup will stop. Existing copies remain available.",
                      )),
            t("Simpan", "Save"),
            p.en,
        ))
    )
        return;
    busy.value = true;
    try {
        await axios.post(
            api + d.id + (backup ? "/plan" : "/interval"),
            backup
                ? {
                      enabled: enabled.value,
                      daily_at: daily.value,
                      keep: keep.value,
                  }
                : { poll_minutes: minutes.value },
        );
        notify(t("Perubahan disimpan.", "Changes saved."));
        if (!backup) router.reload({ only: ["olts", "summary"] });
        await load();
    } catch {
        notify(
            backup
                ? t(
                      "Gagal menyimpan. Periksa akses Telnet, izin CLI dan status polling OLT.",
                      "Could not save. Check Telnet access, CLI rights and polling status.",
                  )
                : t("Interval gagal disimpan.", "Could not save interval."),
            "error",
        );
    } finally {
        busy.value = false;
    }
}
async function download(d: Plan, id: number) {
    if (
        !(await confirmAction(
            t("Unduh konfigurasi?", "Download configuration?"),
            t(
                "Berkas berisi data sensitif. Simpan di tempat aman.",
                "The file contains sensitive data. Store it securely.",
            ),
            t("Unduh", "Download"),
            p.en,
        ))
    )
        return;
    busy.value = true;
    try {
        const { data } = await axios.post(
            api + d.id + "/files/" + id,
            {},
            { responseType: "blob" },
        );
        const link = document.createElement("a");
        link.href = URL.createObjectURL(data);
        link.download = "olt-" + d.id + "-" + id + ".cfg";
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 10000);
    } catch {
        notify(t("Gagal mengunduh backup.", "Download failed."), "error");
    } finally {
        busy.value = false;
    }
}
</script>
<template>
    <PollSwitch
        v-if="tab === 'polling' && !tenant.simulation"
        :root="root"
        :enabled="!!tenant.polling_enabled"
        editable
        :en="en"
    />
    <div class="panel" v-if="tab === 'system' || !device || error || busy">
        <div class="panel-title">
            <h2><component :is="icon" />{{ title }}</h2>
            <button
                v-if="tab === 'system' || error"
                :disabled="busy"
                @click="load"
            >
                <RefreshCw />{{ t("Periksa", "Check") }}
            </button>
        </div>
        <div class="body">
            <p v-if="error" role="alert">
                {{ t("Gagal membaca pengaturan.", "Could not load settings.") }}
            </p>
            <p v-else-if="busy" role="status">
                {{ t("Memproses…", "Working…") }}
            </p>
            <template v-else-if="health">
                <div class="row" v-for="[key, label] in checks" :key="key">
                    <span
                        >{{ label
                        }}<small
                            v-if="key === 'scheduler' && health.heartbeat"
                            >{{ wibStamp(health.heartbeat * 1000, en) }}</small
                        ></span
                    >
                    <strong v-if="health[key] === null"
                        ><Clock />{{
                            t("Belum terdeteksi", "Not detected yet")
                        }}</strong
                    >
                    <strong class="good" v-else-if="health[key]"
                        ><CircleCheck />{{ t("Tersedia", "Available") }}</strong
                    >
                    <strong class="bad" v-else
                        ><CircleAlert />{{
                            t("Perlu diperiksa", "Check service")
                        }}</strong
                    >
                </div>
                <small
                    >{{ t("Diperiksa", "Checked") }} ·
                    {{ wibStamp(health.checked, en) }}</small
                >
            </template>
            <p v-else>
                {{
                    t(
                        "Tidak ada OLT yang dapat Anda kelola. Periksa koneksi dan hak akses perangkat.",
                        "No manageable OLTs. Check device connections and access rights.",
                    )
                }}
            </p>
        </div>
    </div>
    <SettingsForm
        v-else
        :en="en"
        :disabled="tab === 'polling' && minutes === device.poll_minutes"
        @save="save"
    >
        <template #title><component :is="icon" />{{ title }}</template>
        <template #description
            >{{
                tab === "backup"
                    ? t(
                          "Backup harian via CLI ZTE. Salinan terenkripsi dirotasi setelah backup berhasil.",
                          "Daily backups use the ZTE CLI. Encrypted copies rotate after a successful backup.",
                      )
                    : t(
                          "Interval menentukan seberapa sering status ONU dan alarm LOS diperiksa. Muat ulang dasbor diatur di tab Umum.",
                          "This interval controls ONU and LOS checks. Dashboard refresh is set under General.",
                      )
            }}
        </template>
        <label
            >OLT<select v-model="selected" @change="reset">
                <option v-for="d in devices" :key="d.id" :value="d.id">
                    {{ d.name }}
                </option>
            </select></label
        >
        <label v-if="tab === 'polling'"
            >Interval<select v-model="minutes">
                <option v-for="n in [1, 2, 3, 5]" :key="n" :value="n">
                    {{ n }} {{ t("menit", "min") }}
                </option>
            </select></label
        >
        <template v-else>
            <label
                >{{ t("Backup otomatis", "Automatic backup")
                }}<select v-model="enabled">
                    <option :value="false">
                        {{ t("Nonaktif", "Off") }}
                    </option>
                    <option :value="true">
                        {{ t("Setiap hari", "Daily") }}
                    </option>
                </select></label
            >
            <template v-if="enabled"
                ><label
                    >{{ t("Jam", "Time") }} (WIB)<input
                        required
                        type="time"
                        v-model="daily" /></label
                ><label
                    >{{ t("Jumlah salinan", "Copies to keep")
                    }}<input
                        required
                        type="number"
                        min="1"
                        max="30"
                        v-model.number="keep" /></label
            ></template>
        </template>

        <template #history v-if="tab === 'backup'"
            ><div class="body history">
                <small v-if="device.result"
                    >{{ device.attempt_day }} ·
                    {{
                        device.result === "ok"
                            ? t("Berhasil", "Succeeded")
                            : device.result === "running"
                              ? t("Sedang diproses", "In progress")
                              : t(
                                    "Gagal, periksa akses CLI",
                                    "Failed, check CLI access",
                                )
                    }}</small
                >
                <small v-if="!device.files.length">{{
                    t("Belum ada salinan.", "No saved copies.")
                }}</small>
                <div class="row" v-for="file in device.files" :key="file.id">
                    {{ wibStamp(file.created_at.replace(" ", "T") + "Z", en)
                    }}<button type="button" @click="download(device, file.id)">
                        <Download />{{ t("Unduh", "Download") }}
                    </button>
                </div>
            </div></template
        >
    </SettingsForm>
</template>
<style scoped>
.body {
    padding: var(--inset);
    display: grid;
    gap: var(--card-gap);
}
p,
small {
    color: var(--muted);
    margin: 0;
    line-height: 1.6;
}
small {
    font-size: 13px;
    display: block;
}
.row,
strong {
    display: flex;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
}
.history {
    border-top: 1px solid var(--line);
}
.body p {
    padding: 0;
}

.row {
    justify-content: space-between;
    padding-bottom: 14px;
    border-bottom: 1px solid var(--line);
}
strong {
    gap: 6px;
    font-size: 13px;
}
.good {
    color: var(--green);
}
.bad {
    color: var(--red);
}
</style>
