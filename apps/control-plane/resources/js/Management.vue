<script setup lang="ts">
import { computed, onMounted, ref, watch, onUnmounted } from "vue";
import { router } from "@inertiajs/vue3";
import { defaultLimits } from "./rx";
import SettingsForm from "./SettingsForm.vue";
import DeviceSettings from "./DeviceSettings.vue";
import { HardDrive, HeartPulse, Radio, Timer, RotateCcw } from "@lucide/vue";
import type { Port } from "./PonPorts.vue";
import { Link } from "@inertiajs/vue3";
import axios from "axios";
import {
    BookOpen,
    Bell,
    Building2,
    Send,
    Server,
    Activity,
    FileChartColumn,
    ShieldCheck as RoleIcon,
    ChevronDown,
    ScrollText,
    UsersRound,
    Search,
    FolderOpen,
    ChevronLeft,
    ChevronRight,
    Download,
    Pencil,
    Plus,
    Save,
    Trash2,
    ShieldCheck,
} from "@lucide/vue";
import { confirmAction, notify } from "./feedback";
import { formatWib } from "./time";
const p = defineProps<{
    tenant: { polling_enabled: boolean; simulation: boolean };
    actorId: number;
    ports: Port[];
    view: string;
    root: string;
    access: string[];
    en: boolean;
    olts: { name: string; id: string }[];
}>();
const t = (a: string, b: string) => (p.en ? b : a);
type Role = { id?: number; name: string; abilities: string[] };
type Member = {
    id?: number;
    name: string;
    email: string;
    password?: string;
    enabled: boolean;
    sites: string[];
    role_id?: number;
    abilities: string[];
};
type Config = {
    rx_limits: number[];
    name: string;
    refresh_seconds: number;
    confirmations: number;
    telegram: boolean;
    recovery: boolean;
    chat: string;
    token?: string;
    remove?: boolean;
    has_token: boolean;
    failed: number;
};
type Log = {
    id: number;
    actor: string;
    created_at: string;
    action: string;
    status: number;
    target: string;
};
type Page = {
    data: (string | number)[][];
    columns: string[];
    total: number;
    last_page: number;
};
const search = ref(""),
    busy = ref(false),
    saving = ref(false),
    error = ref(""),
    page = ref(1);
const config = ref<Config>(),
    roles = ref<Role[]>([]),
    users = ref<Member[]>([]),
    sites = ref<{ id: string; name: string }[]>([]),
    abilities = ref<string[]>([]);
const user = ref<Member>(),
    role = ref<Role>(),
    logs = ref<Log[]>([]),
    report = ref<Page>();
const total = ref(0),
    last = ref(1);
const day = (ago: number) =>
    new Date(Date.now() + 7 * 3600000 - ago * 86400000)
        .toISOString()
        .slice(0, 10);
const filters = ref({
    kind: "olts",
    olt: "",
    port: "",
    from: day(6),
    until: day(0),
});
const supportsPon = computed(() =>
    ["ports", "onus", "alarms"].includes(filters.value.kind),
);
const availablePorts = computed(() =>
    p.ports.filter(
        (port) => !filters.value.olt || port.olt_id === filters.value.olt,
    ),
);
watch(
    () => filters.value.olt,
    () => {
        filters.value.port = "";
    },
    { flush: "sync" },
);
watch(supportsPon, (enabled) => {
    if (!enabled) filters.value.port = "";
});
const historical = computed(() =>
    ["polling", "alarms"].includes(filters.value.kind),
);
const query = computed(() =>
    new URLSearchParams({
        kind: filters.value.kind,
        olt: filters.value.olt,
        ...(supportsPon.value && filters.value.port
            ? { port_id: filters.value.port }
            : {}),
        ...(historical.value
            ? { from: filters.value.from, until: filters.value.until }
            : {}),
    }).toString(),
);
const api = p.root + "/manage/" + p.view;
const reportPath = p.root + "/reports/";
const labels = computed<Record<string, string>>(() => ({
    "inventory.read": t(
        "Lihat inventaris dan alarm",
        "View inventory and alarms",
    ),
    "inventory.manage": t("Kelola inventaris", "Manage inventory"),
    "olt.connection.manage": t(
        "Kelola koneksi, provisioning dan aksi ONU",
        "Manage connections, provisioning and ONU actions",
    ),
    "olt.terminal": t(
        "Terminal CLI langsung (akses penuh)",
        "Live CLI terminal (full access)",
    ),
    "onu.label": t("Ubah label ONU", "Edit ONU labels"),
    "alarm.ack": t("Tandai alarm", "Acknowledge alarms"),
    "alarm.assign": t("Tugaskan alarm", "Assign alarms"),
    "alarm.silence": t("Senyapkan alarm", "Silence alarms"),
    "reports.read": t("Lihat dan ekspor laporan", "View and export reports"),
    "audit.read": t("Baca log semua lokasi", "Read logs for all sites"),
    "settings.manage": t("Pengaturan semua lokasi", "Settings for all sites"),
    "users.manage": t("Kelola pengguna dan peran", "Manage users and roles"),
}));
const tabs = computed(() => [
    { id: "general", icon: Building2, label: t("Umum", "General") },
    { id: "rx", icon: Radio, label: t("Redaman ONU", "ONU RX") },
    { id: "polling", icon: Timer, label: "Polling" },
    { id: "alarms", icon: Bell, label: "Alarm LOS" },
    { id: "telegram", icon: Send, label: "Telegram" },
    { id: "system", icon: HeartPulse, label: t("Sistem", "System") },
    { id: "backup", icon: HardDrive, label: "Backup" },
]);
const tab = ref("general");
let savedConfig = "";
async function selectTab(next: string) {
    if (tab.value === next || saving.value || testing.value || busy.value)
        return;
    if (savedConfig && JSON.stringify(config.value) !== savedConfig) {
        if (
            !(await confirmAction(
                t("Buang perubahan?", "Discard changes?"),
                t(
                    "Perubahan di tab ini belum disimpan.",
                    "This tab has unsaved changes.",
                ),
                t("Buang", "Discard"),
                p.en,
            ))
        )
            return;
        config.value = JSON.parse(savedConfig);
    }
    tab.value = next;
}
const savedChat = ref("");
const testing = ref(false);
async function testBot() {
    if (
        !(await confirmAction(
            t("Kirim pesan tes?", "Send test message?"),
            "Telegram · " + savedChat.value,
            t("Kirim", "Send"),
            p.en,
        ))
    )
        return;
    testing.value = true;
    try {
        await axios.post(p.root + "/preferences/telegram", {
            chat: savedChat.value,
        });
        notify(t("Pesan tes terkirim.", "Test message sent."));
    } catch (e) {
        notify(
            axios.isAxiosError(e) && e.response?.status === 429
                ? t(
                      "Tunggu satu menit sebelum mencoba lagi.",
                      "Wait a minute before retrying.",
                  )
                : t(
                      "Tes gagal. Periksa token, ID chat, dan izin bot.",
                      "Test failed. Check token, chat ID and bot permissions.",
                  ),
            "error",
        );
    } finally {
        testing.value = false;
    }
}
const rxLabels = computed(() => [
    t("Kritis bawah", "Low critical"),
    t("Waspada bawah", "Low warning"),
    t("Waspada atas", "High warning"),
    t("Kritis atas", "High critical"),
]);
const rxValid = computed(() =>
    config.value?.rx_limits.every(
        (v, i, a) => Number.isFinite(v) && (!i || v > a[i - 1]),
    ),
);
let seq = 0;
async function load(n = 1) {
    const current = ++seq;
    page.value = n;
    busy.value = true;
    error.value = "";
    try {
        if (p.view === "guide") return;
        const { data } = await axios.get(
            p.view === "reports" ? reportPath + "preview?" + query.value : api,
            { params: { page: n, search: search.value } },
        );
        if (current !== seq) return;
        if (p.view === "settings") {
            config.value = data;
            savedChat.value = data.chat;
            savedConfig = JSON.stringify(data);
        } else if (["roles", "users"].includes(p.view)) {
            roles.value = data.roles;
            users.value = data.users;
            sites.value = data.sites;
            abilities.value = data.abilities;
        } else {
            total.value = data.total;
            last.value = data.last_page;
            if (p.view === "audit") logs.value = data.data;
            else report.value = data;
        }
    } catch (e) {
        if (current === seq)
            error.value = t(
                "Gagal memuat data. Periksa akses dan filter.",
                "Unable to load. Check filters and access.",
            );
    } finally {
        if (current === seq) busy.value = false;
    }
}
let timer: number;
watch([query, search], () => {
    if (p.view !== "audit" && p.view !== "reports") return;
    clearTimeout(timer);
    seq++;
    busy.value = true;
    timer = window.setTimeout(() => load(), 250);
});
onMounted(() => load());
onUnmounted(() => {
    clearTimeout(timer);
    seq++;
});
async function save(data: Config | Role | Member, remove = false) {
    if (saving.value) return;
    if (
        (remove ||
            ("enabled" in data && !data.enabled) ||
            ("id" in data && data.id)) &&
        !(await confirmAction(
            remove
                ? t("Hapus peran?", "Delete role?")
                : t("Simpan perubahan akses?", "Save access changes?"),
            data.name +
                " · " +
                t("Perubahan langsung berlaku.", "Changes apply immediately."),
            remove ? t("Hapus", "Delete") : t("Simpan", "Save"),
            p.en,
        ))
    )
        return;
    saving.value = true;
    try {
        await axios.post(api, remove ? { ...data, remove } : data);
        user.value = undefined;
        role.value = undefined;
        notify(t("Perubahan disimpan.", "Changes saved."));
        if (p.view === "settings") {
            await load();
            router.reload({ only: ["tenant", "refreshSeconds"] });
            return;
        }
        await load();
    } catch (e) {
        notify(
            axios.isAxiosError(e) && e.response?.status === 422
                ? e.response.data.message
                : t("Gagal menyimpan perubahan.", "Could not save changes."),
            "error",
        );
    } finally {
        saving.value = false;
    }
}
function editUser(m?: Member) {
    user.value = m
        ? { ...m, sites: [...m.sites] }
        : {
              name: "",
              email: "",
              enabled: true,
              sites: sites.value.length === 1 ? [sites.value[0].id] : [],
              abilities: [],
          };
}
function editRole(r?: Role) {
    role.value = r
        ? { ...r, abilities: [...r.abilities] }
        : { name: "", abilities: ["inventory.read"] };
}
const match = (v: string) =>
    v.toLowerCase().includes(search.value.trim().toLowerCase());
const members = computed(() =>
    users.value.filter((u) => match(u.name + " " + u.email)),
);
const ownRole = computed(
    () => users.value.find((u) => u.id === p.actorId)?.role_id,
);
const groups = computed(() => roles.value.filter((r) => match(r.name)));
const topics: Record<string, typeof Server> = {
    olts: Server,
    onus: Activity,
    alarms: Bell,
    settings: Send,
    roles: RoleIcon,
    reports: FileChartColumn,
};
const guides = computed(() =>
    [
        [
            "olts",
            t("Hubungkan OLT ZTE", "Connect a ZTE OLT"),
            t(
                "Buka OLT → Tambah OLT. Pilih C300 atau C320 dan lokasi. Gunakan alamat manajemen dan port yang sudah diizinkan di server. Isi community baca, lalu simpan dan periksa hasil polling.",
                "Open OLT → Add OLT. Choose a site and C300 or C320. Enter the approved management endpoint and read community. Save and check polling.",
            ),
        ],
        [
            "olts",
            t("Daftarkan ONU", "Register an ONU"),
            t(
                "Klik nama OLT → ONU Unconfigured. Pilih ikon registrasi pada seri yang sesuai. Periksa PON dan indeks kosong. Pilih layanan, lalu tinjau konfigurasi sebelum konfirmasi.",
                "Select an OLT → Unconfigured ONU. Choose the register icon for the serial number. Check the PON, free index and service before confirming.",
            ),
        ],
        [
            "onus",
            t("Periksa redaman", "Check optical power"),
            t(
                "Cari seri atau nama pelanggan. Klik seri untuk melihat RX dalam dBm, riwayat sinyal dan penyebab putus terakhir. Cocokkan waktu pengamatan WIB dengan waktu gangguan.",
                "Search for a serial or name. Select the serial to see RX in dBm, signal history and the last disconnection cause. Compare observation and incident times in WIB.",
            ),
        ],
        [
            "alarms",
            t("Tangani LOS", "Respond to LOS"),
            t(
                "Buka alarm aktif. Periksa apakah ONU lain pada PON yang sama ikut terdampak. Tandai alarm dan tugaskan petugas. Status pulih diperbarui dari polling.",
                "Check active incidents and other ONUs on the same port. Acknowledge and assign the alarm. Polling confirms recovery.",
            ),
        ],
        [
            "settings",
            t("Aktifkan Telegram", "Enable Telegram"),
            t(
                "Tambahkan bot ke grup tujuan dan beri izin mengirim pesan. Masukkan token bot serta ID chat, lalu aktifkan notifikasi. Alarm baru dikirim saat ambang konfirmasi tercapai.",
                "Add the bot to the group with permission to send messages. Enter the token and chat ID and enable alerts. Confirmed incidents trigger delivery.",
            ),
        ],
        [
            "roles",
            t("Atur akses operator", "Set operator access"),
            t(
                "Buat peran dan centang izin yang diperlukan. Buka Pengguna, buat akun dan pilih lokasi. Pengaturan dan audit mencakup seluruh lokasi.",
                "Create a role, select permissions, then add a user and select sites. Settings and audit cover all sites.",
            ),
        ],
        [
            "reports",
            t("Unduh laporan", "Download a report"),
            t(
                "Pilih jenis laporan dan OLT. Untuk Port PON, Status ONU dan Alarm LOS, pilih port bila diperlukan. Untuk alarm dan polling pilih tanggal WIB. Tombol PDF, XLSX dan CSV mengunduh seluruh hasil filter.",
                "Choose a type and OLT. Optionally filter PON ports, ONU status and LOS alarms by port. For alarms and polling choose dates in WIB. Export buttons download all matching rows.",
            ),
        ],
    ].filter(
        ([key, title, body]) =>
            (["olts", "onus", "alarms"].includes(key) ||
                p.access.includes(key)) &&
            match(title + " " + body),
    ),
);
</script>
<template>
    <div class="management" :aria-busy="busy">
        <p v-if="error" role="alert">
            {{ error }}
            <button @click="load()">{{ t("Coba lagi", "Retry") }}</button>
        </p>
        <template v-if="view === 'settings' && config">
            <nav class="olt-tabs" :aria-label="t('Pengaturan', 'Settings')">
                <a
                    v-for="item in tabs"
                    :key="item.id"
                    :href="'#' + item.id"
                    :aria-current="tab === item.id ? 'page' : undefined"
                    @click.prevent="selectTab(item.id)"
                    ><component :is="item.icon" />{{ item.label }}</a
                >
            </nav>
            <DeviceSettings
                v-if="['polling', 'system', 'backup'].includes(tab)"
                :key="tab"
                :tab="tab"
                :tenant="tenant"
                :en="en"
                :root="root"
            />
            <SettingsForm
                v-else-if="tab === 'general'"
                :en="en"
                :disabled="saving || testing || !rxValid"
                @save="save(config)"
            >
                <template #title
                    ><Building2 />{{ t("Umum", "General") }}</template
                >
                <template #description>{{
                    t(
                        "Identitas organisasi dan interval pembaruan dasbor.",
                        "Organization and dashboard refresh interval.",
                    )
                }}</template>

                <label
                    >{{ t("Nama organisasi", "Organization name")
                    }}<input v-model.trim="config.name" required maxlength="80"
                /></label>
                <label
                    >{{ t("Pembaruan tampilan", "Page refresh")
                    }}<select v-model="config.refresh_seconds">
                        <option
                            v-for="n in [15, 30, 60, 120]"
                            :key="n"
                            :value="n"
                        >
                            {{ n }} {{ t("detik", "seconds") }}
                        </option>
                    </select></label
                >
                <small class="span"
                    >ZTE C300 / C320 &nbsp; · &nbsp; Asia/Jakarta (WIB)</small
                >
            </SettingsForm>
            <SettingsForm
                v-else-if="tab === 'alarms'"
                :en="en"
                :disabled="saving || testing || !rxValid"
                @save="save(config)"
            >
                <template #title><Bell />Alarm LOS</template>
                <template #description>{{
                    t(
                        "Ambang yang sama berlaku untuk konfirmasi gangguan dan pemulihan.",
                        "The same threshold applies to incidents and recovery.",
                    )
                }}</template>

                <label class="span"
                    >{{ t("Konfirmasi status", "Status confirmation")
                    }}<span class="threshold"
                        ><input
                            type="number"
                            min="2"
                            max="10"
                            required
                            v-model.number="config.confirmations"
                        />{{
                            t(
                                "kali polling berturut-turut",
                                "consecutive polls",
                            )
                        }}</span
                    ></label
                >
            </SettingsForm>
            <SettingsForm
                v-else-if="tab === 'telegram'"
                :en="en"
                :disabled="saving || testing || !rxValid"
                @save="save(config)"
            >
                <template #title><Send />Bot Telegram</template>
                <template #description>{{
                    t(
                        "Pesan berisi nama OLT, port, seri ONU dan waktu kejadian.",
                        "Messages include OLT, port, ONU serial and incident time.",
                    )
                }}</template>

                <label class="check span switch"
                    ><input
                        type="checkbox"
                        v-model="config.telegram"
                        @change="config.remove = false"
                    />{{
                        t("Kirim notifikasi LOS", "Send LOS notifications")
                    }}</label
                >
                <label
                    >{{ t("Token bot", "Bot token")
                    }}<input
                        type="password"
                        autocomplete="new-password"
                        v-model.trim="config.token"
                        :disabled="config.remove"
                        :required="config.telegram && !config.has_token"
                        :placeholder="
                            config.has_token
                                ? t('Token tersimpan', 'Saved token')
                                : t('Masukkan token', 'Enter token')
                        "
                /></label>
                <label
                    >Chat ID<input
                        v-model.trim="config.chat"
                        :required="config.telegram"
                        :placeholder="
                            t('ID grup atau channel', 'Group or channel ID')
                        "
                /></label>
                <label
                    class="check span"
                    v-if="config.has_token && !config.telegram"
                    ><input type="checkbox" v-model="config.remove" />{{
                        t("Hapus token tersimpan", "Remove saved token")
                    }}</label
                >
                <label class="check span switch"
                    ><input
                        type="checkbox"
                        v-model="config.recovery"
                        :disabled="!config.telegram"
                    />{{
                        t(
                            "Kirim pemberitahuan saat pulih",
                            "Notify on recovery",
                        )
                    }}</label
                >
                <div class="actions span">
                    <button
                        type="button"
                        :disabled="
                            testing ||
                            saving ||
                            !config.has_token ||
                            !config.chat ||
                            config.chat !== savedChat ||
                            !!config.token ||
                            config.remove
                        "
                        @click="testBot"
                    >
                        <Send />{{
                            testing
                                ? t("Mengirim…", "Sending…")
                                : t("Kirim pesan tes", "Send test message")
                        }}
                    </button>
                    <small>{{
                        t(
                            "Tes memakai token dan ID chat yang sudah disimpan.",
                            "Tests use the saved token and chat ID.",
                        )
                    }}</small>
                </div>
                <strong class="span" v-if="config.failed"
                    >{{
                        t(
                            "Pesan gagal setelah tiga percobaan",
                            "Messages failed after three attempts",
                        )
                    }}
                    · {{ config.failed }}</strong
                >
            </SettingsForm>
            <SettingsForm
                v-else-if="tab === 'rx'"
                :en="en"
                :disabled="saving || testing || !rxValid"
                @save="save(config)"
            >
                <template #title>
                    <Radio />{{ t("Batas RX ONU", "ONU RX thresholds") }}
                </template>
                <template #description>{{
                    t(
                        "Warna pada daftar ONU dan grafik mengikuti batas ini. Alarm LOS tetap berdasarkan status perangkat.",
                        "These thresholds control list and chart colors. LOS alarms use device status.",
                    )
                }}</template>

                <label v-for="(label, i) in rxLabels" :key="i"
                    >{{ label }} (dBm)<input
                        type="number"
                        required
                        step="0.01"
                        min="-50"
                        max="10"
                        v-model.number="config.rx_limits[i]"
                /></label>
                <small v-if="rxValid" class="span"
                    >{{ t("Rentang baik", "Healthy range") }} ·
                    {{ config.rx_limits[1] }} &lt; RX &lt;
                    {{ config.rx_limits[2] }} dBm</small
                >
                <small class="span" role="alert" v-else>{{
                    t(
                        "Isi batas dari nilai terkecil ke terbesar.",
                        "Enter thresholds in ascending order.",
                    )
                }}</small>
                <div class="span">
                    <button
                        type="button"
                        @click="config.rx_limits = [...defaultLimits]"
                    >
                        <RotateCcw />{{
                            t("Kembalikan nilai awal", "Restore defaults")
                        }}
                    </button>
                </div>
            </SettingsForm>
        </template>
        <div class="panel" v-else-if="view === 'guide'">
            <div class="panel-title">
                <h2>
                    <BookOpen />{{ t("Panduan operator", "Operator guide") }}
                </h2>
                <input
                    type="search"
                    v-model="search"
                    :placeholder="t('Cari topik', 'Search topics')"
                    :aria-label="t('Cari topik', 'Search topics')"
                />
            </div>
            <details v-for="[key, title, body] in guides" :key="title">
                <summary>
                    <component :is="topics[key]" />{{ title }}<ChevronDown />
                </summary>
                <p>{{ body }}</p>
                <Link :href="root + '/' + key">{{
                    t("Buka halaman", "Open page")
                }}</Link>
            </details>
            <p class="empty" v-if="!guides.length">
                {{ t("Topik tidak ditemukan.", "No matching topics.") }}
            </p>
        </div>
        <template v-else-if="view === 'users' || view === 'roles'">
            <form v-if="role" class="panel block" @submit.prevent="save(role)">
                <h2>
                    <RoleIcon />
                    {{
                        role.id
                            ? t("Ubah peran", "Edit role")
                            : t("Buat peran", "New role")
                    }}
                </h2>
                <label
                    >{{ t("Nama peran", "Role name")
                    }}<input required maxlength="60" v-model.trim="role.name"
                /></label>
                <div class="fields access-list">
                    <label class="check" v-for="a in abilities" :key="a"
                        ><input
                            type="checkbox"
                            v-model="role.abilities"
                            :value="a"
                            :disabled="
                                a === 'inventory.read' ||
                                (a === 'users.manage' &&
                                    !!role.id &&
                                    role.id === ownRole)
                            "
                        />{{ labels[a] }}</label
                    >
                </div>
                <small>{{
                    t(
                        "Untuk aksi perangkat, pilih juga Kelola inventaris. Kelola pengguna dan peran memberikan hak administrator di semua lokasi.",
                        "For device actions also select inventory management. Managing users and roles grants administrator privileges across all sites.",
                    )
                }}</small>
                <div class="form-footer">
                    <button type="button" @click="role = undefined">
                        {{ t("Batal", "Cancel") }}</button><button
                        class="primary"
                        :disabled="saving"
                    >
                        {{ t("Simpan", "Save") }}
                    </button>
                </div>
            </form>
            <form
                v-else-if="user"
                class="panel block"
                @submit.prevent="save(user)"
            >
                <h2>
                    <UsersRound />
                    {{
                        user.id
                            ? t("Ubah pengguna", "Edit user")
                            : t("Tambah pengguna", "Add user")
                    }}
                </h2>
                <div class="fields">
                    <label
                        >{{ t("Nama", "Name")
                        }}<input
                            required
                            maxlength="80"
                            v-model.trim="user.name" /></label
                    ><label
                        >Email<input
                            type="email"
                            required
                            :readonly="!!user.id"
                            v-model.trim="user.email"
                    /></label>
                    <label
                        >{{ t("Kata sandi", "Password")
                        }}<input
                            type="password"
                            autocomplete="new-password"
                            minlength="12"
                            maxlength="72"
                            :required="!user.id"
                            :placeholder="
                                user.id
                                    ? t('Kosongkan jika tetap', 'Blank to keep')
                                    : t(
                                          'Minimal 12 karakter',
                                          'At least 12 characters',
                                      )
                            "
                            v-model="user.password"
                    /></label>
                    <label
                        >{{ t("Peran", "Role")
                        }}<select required v-model="user.role_id">
                            <option disabled :value="undefined">
                                {{ t("Pilih peran", "Select role") }}
                            </option>
                            <option
                                v-for="r in roles"
                                :key="r.id"
                                :value="r.id"
                            >
                                {{ r.name }}
                            </option>
                        </select></label
                    >
                </div>
                <strong>{{ t("Lokasi", "Sites") }}</strong>
                <div class="actions">
                    <label class="check" v-for="s in sites" :key="s.id"
                        ><input
                            type="checkbox"
                            :value="s.id"
                            v-model="user.sites"
                        />{{ s.name }}</label
                    >
                </div>
                <label class="check"
                    ><input type="checkbox" v-model="user.enabled" />{{
                        t("Akun aktif", "Enabled")
                    }}</label
                >
                <div class="form-footer">
                    <button type="button" @click="user = undefined">
                        {{ t("Batal", "Cancel") }}</button><button
                        class="primary"
                        :disabled="saving || !user.sites.length"
                    >
                        {{ t("Simpan", "Save") }}
                    </button>
                </div>
            </form>
            <div v-else class="panel">
                <Teleport defer to=".heading-actions">
                    <button
                        class="primary add-record"
                        v-if="view === 'roles'"
                        @click="editRole()"
                    >
                        <Plus />{{ t("Buat peran", "New role") }}
                    </button>
                    <button
                        class="primary add-record"
                        v-else-if="roles.length"
                        @click="editUser()"
                    >
                        <Plus />{{ t("Tambah pengguna", "Add user") }}
                    </button>
                    <Link
                        v-else-if="!busy"
                        class="primary add-record"
                        :href="root + '/roles'"
                        ><Plus />{{ t("Buat peran", "New role") }}</Link
                    >
                </Teleport>
                <div class="panel-title">
                    <h2>
                        {{
                            view === "users"
                                ? t("Daftar pengguna", "User list")
                                : t("Daftar peran", "Role list")
                        }}<span class="total">{{
                            view === "users" ? members.length : groups.length
                        }}</span>
                    </h2>
                    <input
                        type="search"
                        v-model="search"
                        :placeholder="
                            view === 'users'
                                ? t('Nama atau email', 'Name or email')
                                : t('Nama peran', 'Role name')
                        "
                        :aria-label="t('Cari nama', 'Search name')"
                    />
                </div>
                <div
                    class="scroll accounts"
                    v-if="view === 'users' ? members.length : groups.length"
                >
                    <table v-if="view === 'users'">
                        <thead>
                            <tr>
                                <th>{{ t("Pengguna", "User") }}</th>
                                <th>{{ t("Peran", "Role") }}</th>
                                <th>{{ t("Lokasi", "Sites") }}</th>
                                <th>Status</th>
                                <th>{{ t("Aksi", "Actions") }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="u in members" :key="u.id">
                                <td>
                                    <b>{{ u.name }}</b><small>{{
                                        u.email
                                    }}</small>
                                </td>
                                <td :data-label="t('Peran', 'Role')">
                                    {{
                                        roles.find((r) => r.id === u.role_id)
                                            ?.name ??
                                        (u.abilities.includes("users.manage")
                                            ? "Admin"
                                            : t(
                                                  "Izin langsung",
                                                  "Direct access",
                                              ))
                                    }}
                                </td>
                                <td :data-label="t('Lokasi', 'Sites')">
                                    {{
                                        sites
                                            .filter((s) =>
                                                u.sites.includes(s.id),
                                            )
                                            .map((s) => s.name)
                                            .join(", ")
                                    }}
                                </td>
                                <td :data-label="'Status'">
                                    <span
                                        class="status-label"
                                        :class="{ active: u.enabled }"
                                        >{{
                                            u.enabled
                                                ? t("Aktif", "Active")
                                                : t("Nonaktif", "Disabled")
                                        }}</span
                                    >
                                </td>
                                <td :data-label="t('Aksi', 'Actions')">
                                    <button
                                        v-if="u.role_id && u.id !== actorId"
                                        @click="editUser(u)"
                                        :aria-label="
                                            t('Ubah ', 'Edit ') + u.name
                                        "
                                    >
                                        <Pencil /></button
                                    ><span
                                        class="protected"
                                        v-else
                                        :title="
                                            t(
                                                'Akun dilindungi',
                                                'Protected account',
                                            )
                                        "
                                        ><ShieldCheck
                                    /></span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <table v-else>
                        <thead>
                            <tr>
                                <th>{{ t("Peran", "Role") }}</th>
                                <th>{{ t("Hak akses", "Permissions") }}</th>
                                <th>{{ t("Pengguna", "Users") }}</th>
                                <th>{{ t("Aksi", "Actions") }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in groups" :key="r.id">
                                <td>{{ r.name }}</td>
                                <td
                                    :data-label="t('Hak akses', 'Permissions')"
                                    class="permissions"
                                >
                                    {{
                                        r.abilities
                                            .map((a) => labels[a])
                                            .join(" · ")
                                    }}
                                </td>
                                <td :data-label="t('Pengguna', 'Users')">
                                    {{
                                        users.filter((u) => u.role_id === r.id)
                                            .length
                                    }}
                                </td>
                                <td :data-label="t('Aksi', 'Actions')">
                                    <div class="actions">
                                        <button
                                            @click="editRole(r)"
                                            :aria-label="
                                                t('Ubah ', 'Edit ') + r.name
                                            "
                                        >
                                            <Pencil /></button
                                        ><button
                                            :disabled="
                                                saving ||
                                                users.some(
                                                    (u) => u.role_id === r.id,
                                                )
                                            "
                                            @click="save(r, true)"
                                            :aria-label="
                                                t('Hapus ', 'Delete ') + r.name
                                            "
                                        >
                                            <Trash2 />
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div
                    v-if="
                        !busy && !(view === 'users' ? members : groups).length
                    "
                    class="empty"
                >
                    <template v-if="!search && view === 'roles'"
                        ><RoleIcon />
                        <h2>{{ t("Belum ada peran", "No roles yet") }}</h2>
                        <small>{{
                            t(
                                "Buat peran untuk menentukan hak akses sebelum menambahkan pengguna.",
                                "Create a role to assign permissions before adding users.",
                            )
                        }}</small></template
                    >
                    <template v-else
                        ><Search />{{
                            t("Nama tidak ditemukan.", "No matching name.")
                        }}</template
                    >
                </div>
            </div>
        </template>
        <div class="panel" v-else>
            <div class="report-tools" v-if="view === 'reports'">
                <div class="actions">
                    <label
                        >{{ t("Jenis laporan", "Report type")
                        }}<select v-model="filters.kind">
                            <option value="olts">
                                {{ t("Inventaris OLT", "OLT inventory") }}
                            </option>
                            <option value="ports">
                                {{ t("Port PON", "PON ports") }}
                            </option>
                            <option value="onus">
                                {{ t("Status ONU", "ONU status") }}
                            </option>
                            <option value="alarms">Alarm LOS</option>
                            <option value="polling">Polling</option>
                        </select></label
                    >
                    <label
                        >OLT<select v-model="filters.olt">
                            <option value="">
                                {{ t("Semua OLT", "All OLTs") }}
                            </option>
                            <option v-for="o in olts" :value="o.id" :key="o.id">
                                {{ o.name }}
                            </option>
                        </select></label
                    >
                    <label v-if="supportsPon"
                        >{{ t("Port PON", "PON port") }}
                        <select
                            v-model="filters.port"
                            :disabled="!availablePorts.length"
                        >
                            <option value="">
                                {{
                                    availablePorts.length
                                        ? t("Semua port PON", "All PON ports")
                                        : t("Tidak ada port", "No ports")
                                }}
                            </option>
                            <option
                                v-for="port in availablePorts"
                                :key="port.id"
                                :value="port.id"
                            >
                                {{
                                    !filters.olt && olts.length > 1
                                        ? port.olt + " · "
                                        : ""
                                }}PON {{ port.slot }}/{{ port.port
                                }}{{
                                    port.description
                                        ? " · " + port.description
                                        : ""
                                }}
                            </option>
                        </select></label
                    >
                    <template v-if="historical"
                        ><label
                            >{{ t("Dari", "From") }} (WIB)<input
                                type="date"
                                v-model="filters.from"
                                :max="filters.until" /></label
                        ><label
                            >{{ t("Sampai", "Until") }} (WIB)<input
                                type="date"
                                v-model="filters.until"
                                :min="filters.from" /></label
                    ></template>
                </div>
                <div class="exports" v-if="!busy && !error && total">
                    <a
                        class="download"
                        v-for="ext in ['pdf', 'xlsx', 'csv']"
                        :key="ext"
                        :href="reportPath + ext + '?' + query"
                        download
                        ><Download />{{ ext.toUpperCase() }}</a
                    >
                </div>
            </div>
            <div class="panel-title" v-else>
                <h2>
                    <ScrollText />{{ t("Aktivitas pengguna", "User activity")
                    }}<span class="total">{{ total }}</span>
                </h2>
                <input
                    v-model="search"
                    type="search"
                    :placeholder="
                        t('Pengguna, aksi, target', 'User, action, target')
                    "
                    :aria-label="t('Cari log', 'Search logs')"
                />
            </div>
            <div class="scroll" v-if="!error && !busy">
                <table v-if="view === 'audit'">
                    <thead>
                        <tr>
                            <th>{{ t("Waktu", "Time") }} WIB</th>
                            <th>{{ t("Pengguna", "User") }}</th>
                            <th>{{ t("Aksi", "Action") }}</th>
                            <th>Target</th>
                            <th>HTTP</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="l in logs" :key="l.id">
                            <td>
                                {{
                                    formatWib(
                                        l.created_at.replace(" ", "T") + "Z",
                                        en,
                                    )
                                }}
                            </td>
                            <td :data-label="t('Pengguna', 'User')">
                                {{ l.actor }}
                            </td>
                            <td :data-label="t('Aksi', 'Action')">
                                {{ l.action }}
                            </td>
                            <td :data-label="'Target'">
                                {{ l.target || "—" }}
                            </td>
                            <td :data-label="'HTTP'">
                                <span
                                    class="status-label"
                                    :class="{
                                        active: l.status < 400,
                                        failed: l.status >= 400,
                                    }"
                                    >{{ l.status }}</span
                                >
                            </td>
                        </tr>
                    </tbody>
                </table>
                <table v-else-if="report" :class="filters.kind">
                    <thead>
                        <tr>
                            <th v-for="c in report.columns" :key="c">
                                {{ c }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(row, i) in report.data" :key="i">
                            <td
                                v-for="(cell, j) in row"
                                :key="j"
                                :data-label="report.columns[j]"
                            >
                                {{ cell }}
                            </td>
                        </tr>
                    </tbody>
                </table>
                <p v-if="!total" class="empty">
                    <FolderOpen />
                    {{ t("Belum ada data.", "No data yet.") }}
                </p>
            </div>
            <div class="pagination" v-if="!error && !busy && total">
                <small>{{ total }} {{ t("data", "records") }}</small>
                <div class="actions" v-if="last > 1">
                    <button
                        :disabled="page === 1"
                        @click="load(page - 1)"
                        :aria-label="t('Sebelumnya', 'Previous')"
                    >
                        <ChevronLeft /></button
                    >{{ page }} / {{ last
                    }}<button
                        :disabled="page >= last"
                        @click="load(page + 1)"
                        :aria-label="t('Berikutnya', 'Next')"
                    >
                        <ChevronRight />
                    </button>
                </div>
            </div>
        </div>
        <p role="status" v-if="busy">{{ t("Memuat…", "Loading…") }}</p>
    </div>
</template>
<style scoped>
.management,
.block,
label,
.fields {
    display: grid;
    min-width: 0;
    gap: var(--card-gap);
    grid-template-columns: minmax(0, 1fr);
}
.panel-title {
    flex-wrap: wrap;
}
.panel-title input {
    width: min(280px, 100%);
}
.actions,
.form-footer,
.check,
.threshold,
.pagination,
.download,
.exports,
.report-tools,
.add-record {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
}
.block {
    padding: var(--inset);
}
.block h2,
.form-footer {
    padding: var(--inset);
}
.block h2 {
    margin: calc(-1 * var(--inset)) calc(-1 * var(--inset)) 0;
    border-bottom: 1px solid var(--line);
}
.block .form-footer {
    margin: 0 calc(-1 * var(--inset)) calc(-1 * var(--inset));
}
.form-footer {
    border-top: 1px solid var(--line);
    justify-content: flex-end;
    padding-block: 14px;
}
small {
    display: block;
    color: var(--muted);
    font-size: 13px;
    line-height: 1.55;
}
.fields {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 14px 18px;
    align-items: start;
}
.span {
    grid-column: 1/-1;
}
label {
    font-weight: 600;
    gap: 6px;
}
label input,
label select,
.threshold {
    font-weight: 400;
    min-width: 0;
    width: 100%;
}
.block > label:not(.check) {
    max-width: 480px;
}
.threshold input {
    width: 82px;
}
.check {
    font-weight: 400;
    flex-wrap: nowrap;
    cursor: pointer;
    gap: 10px;
}
.check input {
    width: 17px;
    height: 17px;
    min-height: 0;
    padding: 0;
    flex: none;
    accent-color: var(--accent);
    cursor: pointer;
}
.switch input {
    appearance: none;
    background: var(--muted);
    border: 0;
    border-radius: 20px;
    width: 34px;
    height: 20px;
    display: flex;
    align-items: center;
    padding: 3px;
}
.switch input:checked {
    background: var(--accent);
}
.switch input:before {
    content: "";
    width: 14px;
    height: 14px;
    background: var(--paper);
    border-radius: 50%;
}
.switch input:checked:before {
    transform: translateX(14px);
}
.switch:has(:disabled) {
    color: var(--muted);
}
.switch input:disabled {
    opacity: 0.55;
    cursor: default;
}
.access-list {
    gap: 0 20px;
}
.access-list .check {
    padding: 12px 0;
    border-bottom: 1px solid var(--line);
}
.scroll {
    overflow: auto;
}
.scroll table {
    min-width: 100%;
    width: max-content;
}
.scroll th,
.scroll td {
    white-space: nowrap;
    text-align: left;
}
.scroll .permissions {
    min-width: 230px;
    max-width: 520px;
    white-space: normal;
}
.accounts :is(th, td):last-child {
    text-align: right;
}
.accounts .actions {
    justify-content: end;
    flex-wrap: nowrap;
    gap: 6px;
}
.accounts button,
.protected {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 36px;
    padding: 0;
    color: var(--accent);
}
.protected {
    color: var(--muted);
}
.accounts button:last-child:has(svg.lucide-trash-2) {
    color: var(--red);
}
.status-label {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font-size: 12px;
    font-weight: 600;
    padding: 3px 8px;
    border-radius: 6px;
    background: var(--alt);
    color: var(--muted);
}
.status-label:before {
    content: "";
    height: 6px;
    width: 6px;
    border-radius: 50%;
    background: currentColor;
}
.active {
    color: var(--green);
    background: color-mix(in srgb, var(--green) 9%, var(--paper));
}
.failed {
    color: var(--red);
    background: color-mix(in srgb, var(--red) 9%, var(--paper));
}
.panel .empty {
    display: grid;
    justify-items: center;
    text-align: center;
    gap: 8px;
    padding: 44px var(--inset);
    border-top: 1px solid var(--line);
}
.empty > svg {
    color: var(--accent);
    width: 32px;
    height: 32px;
    margin-bottom: 4px;
}
details {
    border-top: 1px solid var(--line);
}
summary {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 16px var(--inset);
    font-weight: 600;
    cursor: pointer;
}
summary::-webkit-details-marker {
    display: none;
}
summary svg:last-child {
    margin-left: auto;
    color: var(--muted);
}
summary:hover,
details[open] {
    background: var(--soft);
}
details[open] summary svg:last-child {
    transform: rotate(180deg);
}
details p {
    max-width: 78ch;
    line-height: 1.7;
    padding: 0 var(--inset) 12px calc(var(--inset) + 30px);
}
details a {
    display: inline-flex;
    padding: 0 0 16px calc(var(--inset) + 30px);
}
h2 svg,
summary svg {
    color: var(--accent);
}
.report-tools {
    justify-content: space-between;
    padding: 16px var(--inset);
    align-items: end;
    gap: 16px;
}
.report-tools .actions {
    flex: 1 1 380px;
    align-items: end;
}
.report-tools label {
    flex: 1 1 142px;
    max-width: 260px;
    font-size: 13px;
}
.report-tools select,
.report-tools input {
    font-size: 14px;
}
.exports {
    gap: 6px;
}
.download {
    border: 1px solid var(--border);
    border-radius: var(--control-radius);
    padding: 0 11px;
    min-height: 38px;
    gap: 6px;
    font-size: 13px;
}
.download:hover {
    background: var(--soft);
    text-decoration: none;
}
.download svg {
    width: 16px;
    height: 16px;
}
.pagination {
    justify-content: space-between;
    padding: 12px var(--inset);
    border-top: 1px solid var(--line);
    font-size: 13px;
}
.pagination button {
    padding: 6px;
    width: 36px;
}
.olts :is(td, th):nth-child(n + 4),
.onus :is(td, th):nth-child(n + 6) {
    text-align: right;
}
.olts td:first-child,
.onus td:first-child {
    font-weight: 600;
}
.olts td:nth-child(5) {
    color: var(--green);
}
.add-record {
    border-radius: var(--control-radius);
    min-height: 38px;
    padding: 7px 13px;
    font-size: 13px;
    white-space: nowrap;
}
@media (max-width: 640px) {
    .fields {
        grid-template-columns: minmax(0, 1fr);
    }
    .panel-title input {
        width: 100%;
    }
    .report-tools label {
        flex: 1 1 40%;
        min-width: 0;
        max-width: none;
    }
    .exports {
        width: 100%;
    }
    .download {
        flex: 1;
        justify-content: center;
        padding-inline: 6px;
    }
    .scroll td,
    .scroll th {
        padding: 12px;
    }
}

@media (max-width: 640px) {
    .scroll table,
    .scroll tbody,
    .scroll tr,
    .scroll td {
        display: block;
        width: 100%;
        min-width: 0;
        max-width: none;
    }
    .scroll thead {
        position: absolute;
        width: 1px;
        height: 1px;
        overflow: hidden;
        clip-path: inset(50%);
    }
    .scroll tbody tr {
        padding: 14px;
        border-top: 1px solid var(--line);
    }
    .scroll tr td {
        padding: 0;
        border: 0;
        white-space: normal;
        overflow-wrap: anywhere;
        text-align: left;
        font-size: 14px;
    }
    .scroll tr td:first-child {
        font-weight: 600;
        padding-bottom: 4px;
    }
    .scroll tr td:not(:first-child) {
        display: grid;
        grid-template-columns: 35% minmax(0, 1fr);
        align-items: baseline;
        justify-items: end;
        gap: 10px;
        text-align: right;
        margin-top: 6px;
        font-size: 13px;
    }
    .scroll tr td:not(:first-child):before {
        content: attr(data-label);
        justify-self: start;
        text-align: left;
        font-weight: 400;
        color: var(--muted);
    }
    .scroll.accounts tr td:last-child {
        align-items: center;
    }
    .scroll tr:hover {
        background: var(--paper);
    }
}
@media (max-width: 380px) {
    .report-tools label {
        flex-basis: 100%;
    }
}
</style>
