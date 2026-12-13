<script setup lang="ts">
import OltTerminal from "./OltTerminal.vue";
import OpticalModule from "./OpticalModule.vue";
import UserProfile from "./UserProfile.vue";
import Management from "./Management.vue";
import {
    BookOpen,
    ScrollText,
    UsersRound,
    Settings2,
    FileChartColumn,
    Menu as MoreMenu,
    X as CloseMenu,
} from "@lucide/vue";
import { formatWib, wibStamp } from "./time";
import RegisterOnu, { type Registration } from "./RegisterOnu.vue";
import Uplinks from "./Uplinks.vue";
import { Network as UplinkIcon, UserPlus } from "@lucide/vue";
import RxBadge from "./RxBadge.vue";
import { notify } from "./feedback";
import ServiceProfiles from "./ServiceProfiles.vue";
import UnconfiguredOnus from "./UnconfiguredOnus.vue";
import TrafficChart from "./TrafficChart.vue";
import PonTraffic from "./PonTraffic.vue";
import OltCards from "./OltCards.vue";
import OltSummary from "./OltSummary.vue";
import OltStatus, { type Connection } from "./OltStatus.vue";
import InventoryEditor, {
    type DeviceRecord,
    type Site,
} from "./InventoryEditor.vue";
import SlotMap from "./SlotMap.vue";
import BulkOnus from "./BulkOnus.vue";
import OnuActions from "./OnuActions.vue";
import OnuLabel, { type Identity } from "./OnuLabel.vue";
import QuickSearch from "./QuickSearch.vue";
import PollTrend from "./PollTrend.vue";
import AlarmCenter, { type Incident } from "./AlarmCenter.vue";
import PortLive from "./PortLive.vue";
import PonPorts, { type Port } from "./PonPorts.vue";
import OnuHistory, { type HistoryData } from "./OnuHistory.vue";
import { rxThresholds } from "./rx";
import {
    defineAsyncComponent,
    provide,
    computed,
    ref,
    onUnmounted,
    watch,
} from "vue";
import LabAgents, { type LabAgent } from "./LabAgents.vue";
import Brand from "./Brand.vue";
import OnuWarnings, { type DuplicateGroup } from "./OnuWarnings.vue";
import PollSwitch from "./PollSwitch.vue";
import PollHistory, { type PollJob } from "./PollHistory.vue";
import { Head, Link, router, usePoll } from "@inertiajs/vue3";
import {
    Cable,
    Radio,
    ListChecks,
    Ellipsis,
    SlidersHorizontal,
    Search,
    X,
    Activity,
    Bell,
    PanelLeft,
    CircleCheck,
    ChartPie,
    RadioTower,
    ShieldCheck,
    FlaskConical,
    LayoutDashboard,
    Server,
    Router,
    RefreshCw,
    LogOut,
    Sun,
    Moon,
    Monitor,
    ArrowLeft,
    LoaderCircle,
    Plus,
    ChevronRight,
    ChevronLeft,
    ChevronsLeft,
    ChevronsRight,
    Clock3,
    TriangleAlert,
} from "@lucide/vue";

type Filters = {
    q?: string;
    status?: string;
    last_down?: string;
    admin_state?: string;
    cause_code?: string;
    olt_id?: string;
    port_id?: string;
    limit?: string;
    page?: number;
    site_id?: string;
};
export type Onu = {
    id: string;
    identity: Identity;
    diagnostics: {
        type: string | null;
        admin_state: string | null;
        phase: string | null;
        cause: string | null;
        cause_code: number | null;
    };
    site: string;
    olt: string;
    model: string;
    binding: {
        id: string;
        olt_id: string;
        revision: number;
        address: { slot: number; port: number; onu_index: number };
    };
    state: {
        oper: string;
        last_down: { oper: string; seen_at: string } | null;
        observed_at: string | null;
        freshness: string;
    };
    optical: {
        distance_m: number | null;
        onu_tx_dbm: number | null;
        onu_rx_dbm: number | null;
    };
};
type Olt = DeviceRecord & {
    duplicates?: DuplicateGroup[];
    poll_minutes: number;
    polling_paused: boolean | null;
    site: string;
    online: number;
    total: number;
    los: number;
    last_success_at: string | null;
};
const p = defineProps<{
    tenant: {
        name: string;
        id: string;
        simulation: boolean;
        polling_enabled: boolean;
        rx_limits: number[];
    };
    view: string;
    access: string[];
    refreshSeconds: number;
    filters: Filters;
    causes: { code: number; label: string | null }[];
    summary: { total: number; stale: number; counts: Record<string, number> };
    olts: Olt[];
    cli: { terminal: boolean } | null;
    connection: Connection | null;
    managedSites: Site[];
    inventoryChanges: {
        id: string;
        actor: string;
        action: "olt.create" | "olt.edit" | "pon.create" | "pon.edit";
        changes: Record<string, string | null>;
        created_at: string;
    }[];
    page?: {
        data: Onu[];
        meta: { total: number; last: number; number: number; limit: number };
    };
    detail?: Onu;
    canLabel: boolean;
    labelOlts: string[];
    onuControls: Record<string, { admin: boolean; cli: boolean }>;
    history?: HistoryData | null;
    staleSeconds: number;
    agents: LabAgent[];
    ports: Port[];
    deviceId: string | null;
    ponId: string | null;
    deviceInfo: boolean;
    registration: Registration | null;
    copies: { target: string; status: string }[];
    oltSection:
        "uplinks" | "detail" | "ports" | "unconfigured" | "profiles" | null;
    alarms: Incident[];
    actorId: number;
    profile: { name: string; role: string | null };
    alarmCount: number;
    operations?: PollJob[] | null;
}>();
provide(
    rxThresholds,
    computed(() => p.tenant.rx_limits),
);
const ages = computed(() =>
    Object.fromEntries(
        p.olts.map((o) => [o.id, p.staleSeconds * (o.poll_minutes || 1)]),
    ),
);
const staleAfter = (id: string) => ages.value[id] ?? p.staleSeconds;
usePoll(p.refreshSeconds * 1000, {
    only: [
        "tenant",
        "alarms",
        "ports",
        "managedSites",
        "inventoryChanges",
        "connection",
        "cli",
        "alarmCount",
        "history",
        "agents",
        "copies",
        "registration",
        "operations",
        "summary",
        "olts",
        "page",
        "causes",
        "detail",
        "canLabel",
        "labelOlts",
        "onuControls",
    ],
    showProgress: false,
});
const pollDevices = computed(() => {
    const allowed = new Set(
        p.managedSites
            .filter((site) => site.can_connect)
            .map((site) => site.id),
    );
    return p.olts
        .filter((o) => !o.inventory_only && o.polling_paused !== null)
        .map((o) => ({
            id: o.id,
            name: o.name,
            site: o.site,
            enabled: !o.polling_paused,
            editable: allowed.has(o.site_id),
        }));
});
const breakdown = computed(() =>
    Object.entries(states.value)
        .map(([key, label]) => ({
            key,
            label,
            count: p.summary.counts[key] || 0,
        }))
        .filter((item) => item.count > 0),
);
const incidents = computed(() =>
    p.olts.filter((o) => o.los).sort((a, b) => b.los - a.los),
);
const affectedPorts = computed(() =>
    incidents.value.length === 1
        ? p.ports
              .filter(
                  (port) =>
                      port.olt_id === incidents.value[0].id && port.los > 0,
              )
              .sort((a, b) => b.los - a.los)
        : [],
);
const percentage = computed(() =>
    p.summary.total
        ? new Intl.NumberFormat(en.value ? "en" : "id", {
              style: "percent",
              maximumFractionDigits: 1,
          }).format(p.summary.counts.online / p.summary.total)
        : "—",
);
const root = "/t/" + p.tenant.id;
const en = ref(document.documentElement.lang === "en");
function t(id: string, eng: string) {
    return en.value ? eng : id;
}
function locale() {
    en.value = !en.value;
    localStorage.locale = document.documentElement.lang = en.value
        ? "en"
        : "id";
}
const mode = ref(document.documentElement.dataset.theme || "system");
function theme() {
    mode.value =
        mode.value === "dark"
            ? "light"
            : mode.value === "light"
              ? "system"
              : "dark";
    localStorage.theme = document.documentElement.dataset.theme = mode.value;
}
const nav = computed(
    () =>
        [
            ["overview", t("Ringkasan", "Overview"), LayoutDashboard],
            ["olts", "OLT", Server],
            ["onus", "ONU", Router],
            ["alarms", t("Alarm", "Alarms"), Bell],
            ["operations", "Polling", Activity],
        ] as const,
);
const tools = computed(() =>
    (
        [
            ["reports", t("Laporan", "Reports"), FileChartColumn],
            ["audit", t("Log audit", "Audit log"), ScrollText],
            ["users", t("Pengguna", "Users"), UsersRound],
            ["roles", t("Peran dan akses", "Roles and access"), ShieldCheck],
            ["settings", t("Pengaturan", "Settings"), Settings2],
            ["guide", t("Panduan", "Guide"), BookOpen],
        ] as const
    ).filter(([key]) => p.access.includes(key)),
);
const moduleTitle = computed(
    () => tools.value.find(([key]) => key === p.view)?.[1],
);
const toolMenu = ref<HTMLDialogElement>();
const moduleRefresh = ref(0);
const states = computed<Record<string, string>>(() => ({
    online: "Online",
    los: "LOS",
    dying_gasp: "Dying gasp",
    offline: "Offline",
    unknown: t("Tidak diketahui", "Unknown"),
    other: t("Lainnya", "Other"),
}));
const now = ref(Date.now());
const timer = setInterval(() => (now.value = Date.now()), 10000);
onUnmounted(() => clearInterval(timer));
function seconds(at: string | null) {
    return at
        ? Math.max(0, Math.floor((now.value - Date.parse(at)) / 1000))
        : Infinity;
}
function age(at: string | null) {
    const s = seconds(at);
    return !at
        ? t("Belum ada data", "No data")
        : s < 60
          ? s + t(" dtk", " sec")
          : s < 3600
            ? Math.floor(s / 60) + t(" mnt", " min")
            : s < 86400
              ? Math.floor(s / 3600) + t(" jam", " hr")
              : formatWib(at, en.value, "date");
}
const stale = computed(() =>
    p.olts.filter(
        (o) =>
            !o.inventory_only && seconds(o.last_success_at) > staleAfter(o.id),
    ),
);
const device = computed(() => p.olts.find((o) => o.id === p.deviceId));
const actions = ref<InstanceType<typeof OnuActions>>();
const readOlts = computed(() =>
    p.tenant.simulation
        ? []
        : p.olts
              .filter(
                  (o) =>
                      !o.inventory_only &&
                      o.vendor === "ZTE" &&
                      ["C300", "C320"].includes(o.model) &&
                      p.managedSites.some(
                          (s) => s.id === o.site_id && s.can_connect,
                      ),
              )
              .map((o) => o.id),
);
const editor = ref<InstanceType<typeof InventoryEditor>>();
const canManage = computed(() =>
    p.managedSites.some((site) => site.id === device.value?.site_id),
);
const pon = computed(() => p.ports.find((o) => o.id === p.ponId));
const livePort = computed(
    () =>
        (!p.detail &&
            (pon.value ||
                (p.view === "onus" &&
                    p.ports.find((item) => item.id === p.filters.port_id)))) ||
        undefined,
);
const live = ref<InstanceType<typeof PortLive>>();
const liveStats = computed(() => {
    const snapshot = live.value;
    if (!snapshot?.at || p.view !== "onus") return null;
    return {
        online: snapshot.online,
        total: snapshot.rows.length,
        los: snapshot.rows.filter((r) => r.reading?.phase === "LOS").length,
        at: snapshot.at,
    };
});
watch(
    () => p.olts.find((o) => o.id === livePort.value?.olt_id)?.last_success_at,
    (at) => {
        const snapshot = live.value;
        if (
            at &&
            snapshot?.at &&
            !snapshot.auto &&
            !snapshot.busy &&
            Date.parse(at) > Date.parse(snapshot.at)
        )
            snapshot.reset();
    },
);
const liveRows = computed(() => {
    const snapshot = live.value;
    const data = p.page?.data ?? [];
    if (!snapshot?.at || !livePort.value) return data;
    const port = livePort.value;
    const samples = new Map(snapshot.rows.map((row) => [row.index, row]));
    return data.map((row) => {
        const address = row.binding.address;
        const sample = samples.get(address.onu_index);
        if (
            port.olt_id !== row.binding.olt_id ||
            port.slot !== address.slot ||
            port.port !== address.port ||
            sample?.serial !== row.identity.serial
        )
            return row;
        const reading = sample.reading;
        const oper =
            reading?.phase.toLowerCase().replace(" ", "_") ?? "unknown";
        return {
            ...row,
            state: {
                ...row.state,
                oper: states.value[oper] ? oper : "other",
                observed_at: reading ? snapshot.at : null,
            },
            diagnostics: {
                ...row.diagnostics,
                admin_state: reading?.admin ?? null,
                phase: reading?.phase ?? null,
            },
            optical: {
                distance_m: reading?.distance_m ?? null,
                onu_rx_dbm: reading?.rx_dbm ?? null,
                onu_tx_dbm: reading?.tx_dbm ?? null,
            },
        };
    });
});
function deleted() {
    live.value?.reset();
    if (p.detail) router.visit(url(p.filters), { replace: true });
    else router.reload();
}
const devicePath = computed(() => root + "/olts/" + p.deviceId);
const portPath = computed(() => devicePath.value + "/ports");
const deviceTabs = computed(() => [
    {
        id: "detail",
        name: t("Detail OLT", "OLT details"),
        icon: Server,
        href: devicePath.value,
    },
    { id: "ports", name: "Port PON", icon: Cable, href: portPath.value },
    ...(!device.value?.inventory_only
        ? [
              {
                  id: "unconfigured",
                  name: t("ONU Unconfigured", "Unconfigured ONUs"),
                  icon: Radio,
                  href: devicePath.value + "/unconfigured",
              },
              ...(p.managedSites.some(
                  (site) =>
                      site.id === device.value?.site_id && site.can_connect,
              )
                  ? [
                        {
                            id: "uplinks",
                            name: "Uplink",
                            icon: UplinkIcon,
                            href: devicePath.value + "/uplinks",
                        },
                        {
                            id: "profiles",
                            name: t("Profil Layanan", "Service profiles"),
                            icon: ListChecks,
                            href: devicePath.value + "/profiles",
                        },
                    ]
                  : []),
          ]
        : []),
]);
const sectionTitle = computed(() =>
    p.registration
        ? p.registration.source
            ? t("Salin ONU", "Copy ONU")
            : "Register ONU"
        : deviceTabs.value.find((tab) => tab.id === p.oltSection)?.name,
);
const inventoryEvents = computed(() => ({
    "olt.create": t("OLT ditambahkan", "OLT added"),
    "olt.edit": t("OLT diubah", "OLT updated"),
    "pon.create": t("Port ditambahkan", "Ports added"),
    "pon.edit": t("Deskripsi port diubah", "Port description updated"),
}));
const deviceQuery = ref("");
const visibleOlts = computed(() =>
    p.olts.filter((o) =>
        [
            o.name,
            o.site,
            o.model,
            o.vendor,
            o.chassis_serial,
            o.detected_serial,
            o.detected_firmware,
            o.rack,
            o.firmware,
        ]
            .join(" ")
            .toLowerCase()
            .includes(deviceQuery.value.trim().toLowerCase()),
    ),
);
function switchPort(e: Event) {
    const target = (e.target as HTMLSelectElement).value;
    router.visit(
        portPath.value + "/" + target + (p.view === "onus" ? "/onus" : ""),
    );
}
const query = ref(p.filters.q ?? "");
const status = ref(p.filters.status ?? "");
const adminFilter = ref(p.filters.admin_state ?? "");
const causeFilter = ref(p.filters.cause_code ?? "");
function causeLabel(label: string | null, code: number) {
    const name =
        !label || label === "Unknown"
            ? t("Tidak dikenal", "Unknown")
            : label === "DyingGasp"
              ? "Dying gasp"
              : label;
    return name + " (" + code + ")";
}
function oltCause(r: Onu) {
    const d = r.diagnostics;
    return d.cause_code === null ? "—" : causeLabel(d.cause, d.cause_code);
}
const downFilter = ref(p.filters.last_down ?? "");
const downTime = (s: string) => formatWib(s, en.value, "minute");
const port = ref(p.filters.port_id ?? "");
const olt = ref(
    p.filters.olt_id ??
        p.ports.find((item) => item.id === port.value)?.olt_id ??
        "",
);
const moreFilters = ref(false);
const filterButton = ref<HTMLButtonElement>();
const activeFilters = computed(() => {
    const items: { label: string; clear: () => void }[] = [];
    if (!p.ponId && olt.value)
        items.push({
            label: p.olts.find((o) => o.id === olt.value)?.name ?? "OLT",
            clear: () => {
                olt.value = "";
                port.value = "";
            },
        });
    if (!p.ponId && port.value) {
        const item = p.ports.find((o) => o.id === port.value);
        items.push({
            label: item ? "PON " + item.slot + "/" + item.port : "PON",
            clear: () => {
                port.value = "";
            },
        });
    }
    if (downFilter.value)
        items.push({
            label:
                t("Terakhir", "Last") + " · " + states.value[downFilter.value],
            clear: () => {
                downFilter.value = "";
            },
        });
    if (adminFilter.value)
        items.push({
            label:
                adminFilter.value === "active"
                    ? t("Admin aktif", "Admin active")
                    : t("Admin nonaktif", "Admin disabled"),
            clear: () => {
                adminFilter.value = "";
            },
        });
    if (causeFilter.value) {
        const code = Number(causeFilter.value);
        items.push({
            label:
                "OLT · " +
                causeLabel(
                    p.causes.find((c) => c.code === code)?.label ?? null,
                    code,
                ),
            clear: () => {
                causeFilter.value = "";
            },
        });
    }
    return items;
});
function closeFilters() {
    if (!moreFilters.value) return;
    moreFilters.value = false;
    filterButton.value?.focus();
}
function url(filters: Filters = {}, id = "") {
    const params = new URLSearchParams();
    for (const [k, v] of Object.entries(filters)) {
        if (p.ponId && ["olt_id", "port_id"].includes(k)) continue;
        if (v && k !== "cursor") params.set(k, String(v));
    }
    return (
        (p.ponId ? portPath.value + "/" + p.ponId + "/onus" : root + "/onus") +
        (id ? "/" + id : "") +
        (params.size ? "?" + params : "")
    );
}
const searching = ref(false);
let searchTimer: ReturnType<typeof setTimeout> | undefined;
let cancelSearch: (() => void) | undefined;
function clearPending() {
    clearTimeout(searchTimer);
    cancelSearch?.();
    cancelSearch = undefined;
}
const picked = ref(new Map<string, Onu>());
const pageRows = computed(() => p.page?.data ?? []);
const checkedCount = computed(
    () => pageRows.value.filter((r) => picked.value.has(r.id)).length,
);
function selectRow(row: Onu, checked: boolean) {
    if (checked) picked.value.set(row.id, row);
    else picked.value.delete(row.id);
}
function selectPage(event: Event) {
    const checked = (event.target as HTMLInputElement).checked;
    pageRows.value.forEach((row) => selectRow(row, checked));
}
const numbers = computed(() => {
    const { number, last } = p.page!.meta;
    const start = Math.max(1, Math.min(number - 2, last - 4));
    return Array.from({ length: Math.min(5, last) }, (_, i) => start + i);
});
function jump(number: number, limit = p.page!.meta.limit) {
    if (searching.value) return;
    searching.value = true;
    router.visit(url({ ...p.filters, page: number, limit: String(limit) }), {
        only: ["page", "filters", "onuControls"],
        preserveState: true,
        preserveScroll: true,
        onSuccess: () => {
            document
                .querySelector(".onu-list")
                ?.scrollIntoView({ block: "start" });
        },
        onFinish: () => {
            searching.value = false;
        },
    });
}
function search() {
    picked.value.clear();
    clearPending();
    searching.value = true;
    router.visit(
        url({
            limit: p.filters.limit,
            q: query.value.trim(),
            status: status.value,
            last_down: downFilter.value,
            admin_state: adminFilter.value,
            cause_code: causeFilter.value,
            olt_id: olt.value,
            port_id: port.value,
            site_id: p.filters.site_id,
        }),
        {
            only: ["page", "filters"],
            preserveState: true,
            preserveScroll: true,
            replace: true,
            showProgress: false,
            onCancelToken: (token) => {
                cancelSearch = () => token.cancel();
            },
            onFinish: () => {
                cancelSearch = undefined;
                searching.value = false;
            },
        },
    );
}
if (p.view === "onus" && !p.detail) {
    watch(query, () => {
        clearPending();
        searching.value = true;
        searchTimer = setTimeout(search, 300);
    });
    watch([status, downFilter, adminFilter, causeFilter, olt, port], search);
    const removeListener = router.on("before", ({ detail }) => {
        if (!detail.visit.only.length) clearTimeout(searchTimer);
    });
    onUnmounted(() => {
        removeListener();
        clearTimeout(searchTimer);
    });
}
function address(r: Onu) {
    const a = r.binding.address;
    return [a.slot, a.port, a.onu_index].join("/");
}
function tx(r: Onu) {
    return r.optical.onu_tx_dbm?.toFixed(2) ?? "—";
}
function distance(r: Onu) {
    return r.optical.distance_m == null ? "—" : r.optical.distance_m + " m";
}
const refreshing = ref(false);
function refresh() {
    if (moduleTitle.value) {
        moduleRefresh.value++;
        return;
    }
    refreshing.value = true;
    router.reload({
        onSuccess: () =>
            notify(t("Tampilan diperbarui.", "View refreshed."), "info"),
        onFinish: () => (refreshing.value = false),
    });
}
function logout() {
    router.post("/logout");
}
const folded = ref(localStorage.getItem("folded") === "1");
function fold() {
    folded.value = !folded.value;
    localStorage.setItem("folded", folded.value ? "1" : "0");
}
const description = computed(
    () =>
        detailText() ??
        (
            {
                users: t(
                    "Kelola akun operator dan lokasi yang bisa mereka akses.",
                    "Manage operator accounts and site access.",
                ),
                roles: t(
                    "Tentukan tindakan yang diizinkan untuk setiap peran.",
                    "Choose what each role can do.",
                ),
                settings: t(
                    "Kelola pemantauan, notifikasi dan backup OLT.",
                    "Manage monitoring, notifications and OLT backups.",
                ),
                guide: t(
                    "Temukan langkah kerja untuk pemantauan dan pengelolaan jaringan.",
                    "Find instructions for monitoring and managing the network.",
                ),
                audit: t(
                    "Telusuri aktivitas akun dan perubahan konfigurasi dalam waktu WIB.",
                    "Review account activity and configuration changes in WIB.",
                ),
                reports: t(
                    "Pilih data dan perangkat, lalu unduh seluruh hasil filter.",
                    "Choose a data set and device, then download all matching records.",
                ),
                overview: t(
                    "Pantau kondisi jaringan dan temukan gangguan lebih cepat.",
                    "Monitor network health and spot outages.",
                ),
                olts: t(
                    "Klik nama OLT untuk melihat detail perangkat. Pilih Port PON untuk melihat daftar port.",
                    "Select an OLT name to view its details or Port PON to browse its ports.",
                ),
                onus: t(
                    "Pilih nomor seri untuk melihat sinyal dan riwayat ONU.",
                    "Select a serial to see signal levels and ONU history.",
                ),
                alarms: t(
                    "Tinjau LOS terkonfirmasi dan tindak lanjut operator.",
                    "Review confirmed LOS alarms and operator actions.",
                ),
                operations: t(
                    "Pantau hasil pemeriksaan otomatis setiap OLT.",
                    "Track automatic checks for each OLT.",
                ),
            } as Record<string, string>
        )[p.view],
);
function detailText() {
    if (device.value && !p.detail)
        return [
            device.value.name,
            device.value.vendor + " " + device.value.model,
            device.value.site,
            pon.value?.description,
        ]
            .filter(Boolean)
            .join(" · ");
    return p.detail
        ? p.detail.olt + " • " + p.detail.site + " • " + address(p.detail)
        : null;
}
const focusPorts = computed(() =>
    [...p.ports]
        .sort(
            (a, b) =>
                b.los - a.los ||
                b.dying_gasp - a.dying_gasp ||
                b.total - a.total,
        )
        .slice(0, 6),
);
const TrafficPicker = defineAsyncComponent(() => import("./TrafficPicker.vue"));
const chosenPort = ref("");
const monitored = computed(
    () =>
        p.ports.find((port) => port.id === chosenPort.value) ??
        p.ports.find(
            (port) =>
                port.traffic?.down_mbps != null ||
                port.traffic?.up_mbps != null,
        ) ??
        p.ports[0],
);
watch(
    monitored,
    (port) => {
        if (p.view === "overview" && port) chosenPort.value = port.id;
    },
    { immediate: true },
);
const stats = computed(() => [
    {
        label: "Total OLT",
        value: p.olts.length,
        href: root + "/olts",
        icon: Server,
        tone: "blue",
        note: stale.value.length
            ? stale.value.length + t(" terlambat", " stale")
            : t("Inventaris perangkat", "Device inventory"),
    },
    {
        label: "Total ONU",
        value: p.summary.total,
        href: url(),
        icon: Router,
        tone: "blue",
        note: p.ports.length + t(" port PON", " PON ports"),
    },
    {
        label: "ONU online",
        value: p.summary.counts.online,
        href: url({ status: "online" }),
        icon: CircleCheck,
        tone: "green",
        note: percentage.value + t(" dari total", " of total"),
    },
    {
        label: t("Alarm aktif", "Active alarms"),
        value: p.alarmCount,
        href: root + "/alarms",
        icon: Bell,
        tone: p.alarmCount ? "red" : "green",
        note: t("LOS terkonfirmasi", "Confirmed LOS"),
    },
]);
const ring = computed(() => {
    let start = 0;
    return p.summary.total
        ? "conic-gradient(" +
              breakdown.value
                  .map((b) => {
                      const end = start + (b.count * 100) / p.summary.total;
                      const color =
                          (
                              {
                                  online: "#109a82",
                                  los: "#e55754",
                                  dying_gasp: "#eba23b",
                                  offline: "#6e829d",
                                  other: "#7380cb",
                              } as Record<string, string>
                          )[b.key] ?? "#abb8c8";
                      const part = color + " " + start + "% " + end + "%";
                      start = end;
                      return part;
                  })
                  .join(",") +
              ")"
        : "var(--line)";
});
</script>
<template>
    <div class="shell" :class="{ folded }">
        <InventoryEditor
            v-if="managedSites.length"
            ref="editor"
            :root="root"
            :sites="managedSites"
            :live="!tenant.simulation"
            :polling-enabled="!!tenant.polling_enabled"
            :connection="connection"
            :en="en"
        />
        <OnuActions
            v-if="view === 'onus'"
            ref="actions"
            @deleted="deleted"
            :root="root"
            :en="en"
            :states="states"
            :label-olts="labelOlts"
            :read-olts="readOlts"
            :controls="onuControls"
        />
        <aside>
            <Brand /><small class="subtitle">Network Management</small>
            <div class="group-label">{{ t("Operasional", "Operations") }}</div>
            <nav :aria-label="t('Operasional', 'Operations')">
                <Link
                    v-for="[key, title, icon] in nav"
                    :key="key"
                    :title="title"
                    :href="root + '/' + key"
                    :aria-current="
                        (deviceId ? 'olts' : view) === key ? 'page' : undefined
                    "
                    ><component :is="icon" /><span class="nav-name">{{
                        title
                    }}</span
                    ><span
                        v-if="
                            key === 'olts' || key === 'onus' || key === 'alarms'
                        "
                        class="nav-total"
                        >{{
                            key === "alarms"
                                ? alarmCount
                                : key === "olts"
                                  ? olts.length
                                  : summary.total
                        }}</span
                    ></Link
                >
                <button
                    class="more-nav"
                    @click="toolMenu?.showModal()"
                    :class="{ selected: moduleTitle }"
                >
                    <MoreMenu />{{ t("Menu", "More") }}
                </button>
            </nav>
            <div class="group-label">{{ t("Manajemen", "Management") }}</div>
            <nav class="extra-nav" :aria-label="t('Manajemen', 'Management')">
                <Link
                    v-for="[key, title, icon] in tools"
                    :key="key"
                    :href="root + '/' + key"
                    :title="title"
                    :aria-current="view === key ? 'page' : undefined"
                    ><component :is="icon" /><span class="nav-name">{{
                        title
                    }}</span></Link
                >
            </nav>
            <Teleport to="body"
                ><dialog
                    class="tool-menu"
                    ref="toolMenu"
                    :aria-label="t('Manajemen', 'Management')"
                >
                    <div class="menu-account">
                        <UserProfile :profile="profile" :en="en" />
                        <button
                            @click="toolMenu?.close()"
                            :aria-label="t('Tutup', 'Close')"
                        >
                            <CloseMenu />
                        </button>
                    </div>
                    <Link
                        v-for="[key, title, icon] in tools"
                        :key="key"
                        :href="root + '/' + key"
                        @click="toolMenu?.close()"
                        :aria-current="view === key ? 'page' : undefined"
                        ><component :is="icon" />{{ title }}</Link
                    >
                </dialog></Teleport
            >
            <UserProfile class="foot" :profile="profile" :en="en" />
        </aside>
        <div class="workspace">
            <header>
                <button
                    class="collapse-nav"
                    @click="fold"
                    :aria-expanded="!folded"
                    :aria-label="t('Panel navigasi', 'Navigation panel')"
                >
                    <PanelLeft />
                </button>
                <QuickSearch
                    :tenant="tenant.id"
                    :root="root"
                    :en="en"
                    :olts="olts"
                /><strong
                    class="tenant-name"
                    v-if="tenant.name !== 'PONLoka'"
                    >{{ tenant.name }}</strong
                ><span class="simulation" v-if="tenant.simulation"
                    ><FlaskConical />{{ t("Simulasi", "Simulation") }}</span
                >
                <div
                    class="tools"
                    :class="{ 'push-tools': tenant.name === 'PONLoka' }"
                >
                    <Link
                        class="alarm-bell"
                        :href="root + '/alarms'"
                        :aria-label="
                            t('Alarm aktif', 'Active alarms') + ' ' + alarmCount
                        "
                        ><Bell /><b v-if="alarmCount">{{ alarmCount }}</b></Link
                    >
                    <button
                        @click="locale"
                        :aria-label="
                            t('EN · Ganti bahasa', 'ID · Change language')
                        "
                    >
                        {{ en ? "ID" : "EN" }}</button><button
                        @click="theme"
                        :aria-label="t('Tema', 'Theme') + ' ' + mode"
                    >
                        <component
                            :is="
                                mode === 'system'
                                    ? Monitor
                                    : mode === 'light'
                                      ? Sun
                                      : Moon
                            "
                        />
                    </button>
                    <button
                        @click="logout"
                        :title="t('Keluar', 'Logout')"
                        :aria-label="t('Keluar', 'Logout')"
                    >
                        <LogOut />
                    </button>
                </div>
            </header>
            <main>
                <Head
                    :title="
                        device
                            ? [
                                  'PONLoka',
                                  detail?.identity.serial ?? sectionTitle,
                                  device.name,
                              ]
                                  .filter(Boolean)
                                  .join(' · ')
                            : 'PONLoka NMS'
                    "
                />
                <div class="crumbs" v-if="device">
                    <Link :href="root + '/olts'"><Server /> OLT</Link
                    ><ChevronRight />
                    <Link :href="devicePath">{{ device.name }}</Link>
                    <template v-if="pon"
                        ><ChevronRight /><Link
                            class="port-back"
                            :href="portPath"
                            >Port PON</Link
                        ></template
                    >
                    <template v-if="pon && view === 'onus'"
                        ><ChevronRight /><Link :href="portPath + '/' + pon.id"
                            >PON {{ pon.slot }}/{{ pon.port }}</Link
                        ><ChevronRight /><span>{{
                            detail ? detail.identity.serial : "ONU"
                        }}</span></template
                    >
                </div>
                <div class="heading">
                    <div>
                        <h1 v-if="device && !detail">
                            {{
                                pon
                                    ? (view === "onus"
                                          ? "ONU · PON "
                                          : "Detail PON ") +
                                      pon.slot +
                                      "/" +
                                      pon.port
                                    : sectionTitle
                            }}
                        </h1>
                        <h1 v-else-if="moduleTitle">{{ moduleTitle }}</h1>
                        <h1 v-else>
                            {{
                                detail
                                    ? detail.identity.serial
                                    : view === "alarms"
                                      ? t("Pusat alarm", "Alarm center")
                                      : view === "operations"
                                        ? t(
                                              "Riwayat polling",
                                              "Polling history",
                                          )
                                        : view === "overview"
                                          ? t(
                                                "Ringkasan jaringan",
                                                "Network overview",
                                            )
                                          : view === "olts"
                                            ? t(
                                                  "Inventaris OLT",
                                                  "OLT inventory",
                                              )
                                            : t(
                                                  "Pemantauan ONU",
                                                  "ONU monitoring",
                                              )
                            }}
                        </h1>
                        <p v-if="description">{{ description }}</p>
                    </div>
                    <div class="heading-actions">
                        <OltTerminal
                            v-if="device && cli?.terminal"
                            :key="devicePath"
                            :url="devicePath"
                            :name="device.name"
                            :en="en"
                        />
                        <button
                            v-if="detail"
                            type="button"
                            class="action-trigger"
                            @click="
                                actions?.open(detail, url(filters, detail.id))
                            "
                        >
                            <Ellipsis />{{ t("Aksi ONU", "ONU actions") }}
                        </button>
                        <PortLive
                            ref="live"
                            :inline="view === 'onus'"
                            v-if="
                                livePort && readOlts.includes(livePort.olt_id)
                            "
                            :key="view + livePort.id"
                            :root="root"
                            :en="en"
                            :port="livePort"
                        />
                        <button
                            v-if="
                                !['settings', 'guide'].includes(view) &&
                                !(
                                    view === 'onus' &&
                                    livePort &&
                                    readOlts.includes(livePort.olt_id)
                                )
                            "
                            :disabled="refreshing"
                            @click="refresh"
                            :aria-label="t('Muat ulang', 'Reload')"
                        >
                            <RefreshCw :class="{ rotating: refreshing }" /><span
                                class="wide"
                                >{{ t("Muat ulang", "Reload") }}</span
                            ></button
                        ><button
                            class="primary new-olt"
                            v-if="
                                view === 'olts' &&
                                !device &&
                                managedSites.length
                            "
                            @click="editor?.open()"
                        >
                            <Plus />{{ t("Tambah OLT", "Add OLT") }}
                        </button>
                    </div>
                </div>
                <template
                    v-if="view === 'operations' || oltSection === 'detail'"
                >
                    <template v-for="o in olts" :key="o.id">
                        <OnuWarnings
                            v-if="
                                o.duplicates?.length &&
                                (view === 'operations' || device?.id === o.id)
                            "
                            :groups="o.duplicates"
                            :olt="o.name"
                            :at="o.last_success_at"
                            :en="en"
                        />
                    </template>
                </template>
                <PollSwitch
                    :devices="view === 'operations' ? pollDevices : undefined"
                    v-if="!tenant.simulation && view === 'operations'"
                    :enabled="!!tenant.polling_enabled"
                    :root="root"
                    :editable="access.includes('settings')"
                    :en="en"
                />
                <Link
                    v-else-if="
                        !tenant.simulation &&
                        !tenant.polling_enabled &&
                        ['olts', 'onus', 'alarms', 'overview'].includes(view)
                    "
                    :href="root + '/operations'"
                    class="back warn"
                    ><Activity />{{
                        t(
                            "Polling jaringan nonaktif · Data terakhir",
                            "Network polling off · Last known data",
                        )
                    }}</Link
                >
                <div
                    v-if="device"
                    role="navigation"
                    :aria-label="t('Menu OLT', 'OLT navigation')"
                    class="olt-tabs"
                >
                    <Link
                        v-for="tab in deviceTabs"
                        :key="tab.id"
                        :href="tab.href"
                        :class="{
                            'device-link': deviceInfo
                                ? tab.id === 'ports'
                                : tab.id === 'detail',
                        }"
                        :aria-current="
                            oltSection === tab.id ? 'page' : undefined
                        "
                    >
                        <component :is="tab.icon" />{{ tab.name }}</Link
                    >
                </div>
                <div
                    v-if="
                        device &&
                        !detail &&
                        (deviceInfo || oltSection === 'ports')
                    "
                    class="device-bar panel"
                >
                    <div>
                        <small>{{
                            pon ? "Total ONU" : "Port PON"
                        }}</small><strong>{{
                            pon ? (liveStats?.total ?? pon.total) : ports.length
                        }}</strong
                        ><PonTraffic :en="en" v-if="pon" :port="pon" />
                    </div>
                    <div>
                        <small>ONU online</small
                        ><strong class="online"
                            >{{ (liveStats ?? pon ?? device).online }} /
                            {{ (liveStats ?? pon ?? device).total }}</strong
                        >
                    </div>
                    <div>
                        <small>LOS</small
                        ><strong
                            :class="{ bad: (liveStats ?? pon ?? device).los }"
                            >{{ (liveStats ?? pon ?? device).los }}</strong
                        >
                    </div>
                    <div>
                        <small>{{ t("Usia data", "Data age") }}</small><strong
                            :class="{
                                warn:
                                    !device.inventory_only &&
                                    seconds(
                                        liveStats?.at ?? device.last_success_at,
                                    ) > staleAfter(device.id),
                            }"
                            >{{
                                device.inventory_only
                                    ? t("Tanpa agen", "No agent")
                                    : age(
                                          liveStats?.at ??
                                              device.last_success_at,
                                      )
                            }}</strong
                        >
                    </div>
                    <select
                        v-if="pon"
                        aria-label="PON"
                        :value="pon.id"
                        @change="switchPort"
                    >
                        <option v-for="o in ports" :key="o.id" :value="o.id">
                            PON {{ o.slot }}/{{ o.port
                            }}{{ o.description ? " · " + o.description : "" }}
                        </option>
                    </select>
                </div>
                <Link
                    v-if="pon && view === 'onus' && !detail"
                    class="back"
                    :href="portPath + '/' + pon.id"
                    >← Detail PON {{ pon.slot }}/{{ pon.port }}</Link
                >
                <template v-if="pon && view === 'olts'">
                    <section class="panel work">
                        <div class="work-actions">
                            <h2>
                                <Cable />gpon-olt_1/{{ pon.slot }}/{{
                                    pon.port
                                }}
                            </h2>
                            <Link class="back" :href="url()">
                                {{ t("Daftar ONU", "ONU list") }}
                                <ChevronRight aria-hidden="true" /></Link
                            ><Link
                                v-if="readOlts.includes(pon.olt_id)"
                                :href="
                                    devicePath +
                                    '/unconfigured?register=1&pon=' +
                                    pon.slot +
                                    '/' +
                                    pon.port
                                "
                                class="inline-action"
                                ><UserPlus aria-hidden="true" />Register
                                ONU</Link
                            >
                        </div>
                        <div class="work-grid port-metrics">
                            <div>
                                <small>Link</small
                                ><strong
                                    :class="
                                        pon.oper === 'up' ? 'online' : 'warn'
                                    "
                                    >{{ pon.oper.toUpperCase() }}</strong
                                >
                            </div>
                            <div>
                                <small>{{
                                    t("Deskripsi", "Description")
                                }}</small><strong>{{
                                    pon.description || "—"
                                }}</strong>
                            </div>
                            <div>
                                <small>RX min / max</small
                                ><strong
                                    >{{ pon.min_rx ?? "—" }} /
                                    {{ pon.max_rx ?? "—" }} dBm</strong
                                >
                            </div>
                            <div>
                                <small>{{
                                    t("Sampel RX", "RX samples")
                                }}</small><strong
                                    >{{ pon.rx_count }} ONU</strong
                                >
                            </div>
                            <div>
                                <small>Traffic</small
                                ><PonTraffic
                                    :en="en"
                                    v-if="pon.traffic"
                                    :port="pon"
                                /><strong v-else>—</strong>
                            </div>
                            <div>
                                <small>{{
                                    t("Terakhir dibaca", "Last read")
                                }}</small><strong>{{
                                    pon.link_observed_at
                                        ? wibStamp(pon.link_observed_at, en)
                                        : "—"
                                }}</strong>
                            </div>
                        </div>
                        <OpticalModule
                            :key="pon.id"
                            :url="devicePath"
                            :port="pon.id"
                            :name="'gpon-olt_1/' + pon.slot + '/' + pon.port"
                            :en="en"
                            :enabled="!!cli"
                        />
                        <div class="work-actions">
                            <Link :href="url({ status: 'online' })"
                                >{{ pon.online }} Online</Link
                            ><Link :href="url({ status: 'los' })"
                                >{{ pon.los }} LOS</Link
                            ><Link :href="url({ status: 'dying_gasp' })"
                                >{{ pon.dying_gasp }} Dying gasp</Link
                            >
                            <button
                                v-if="canManage"
                                @click="editor?.open(device, pon)"
                            >
                                {{ t("Edit deskripsi", "Edit description") }}
                            </button>
                        </div>
                        <div
                            v-for="c in copies.filter((c) =>
                                c.target.includes(
                                    '@' + pon!.slot + '/' + pon!.port + '/',
                                ),
                            )"
                            :key="c.target"
                        >
                            <b>{{ t("Salinan", "Copy") }}</b> · {{ c.target }} ·
                            {{ c.status }}
                        </div>
                    </section>
                    <TrafficChart
                        :url="devicePath"
                        :port="pon.id"
                        :name="'PON ' + pon.slot + '/' + pon.port"
                        :en="en"
                        :refresh="pon.link_observed_at"
                    />
                </template>
                <RegisterOnu
                    v-else-if="
                        connection &&
                        registration &&
                        oltSection === 'unconfigured'
                    "
                    :registration="registration"
                    :ports="ports"
                    :connection="connection"
                    :url="devicePath"
                    :en="en"
                />
                <Uplinks
                    v-else-if="connection && oltSection === 'uplinks'"
                    :connection="connection"
                    :url="devicePath"
                    :en="en"
                />
                <UnconfiguredOnus
                    :register="
                        readOlts.includes(deviceId ?? '')
                            ? devicePath + '/unconfigured?register=1'
                            : ''
                    "
                    v-else-if="connection && oltSection === 'unconfigured'"
                    :connection="connection"
                    :ports="ports"
                    :root="portPath"
                    :en="en"
                    :stale="
                        connection.paused ||
                        !!connection.error ||
                        seconds(connection.discovery_read_at) >
                            staleAfter(deviceId ?? '')
                    "
                />
                <ServiceProfiles
                    v-else-if="connection && oltSection === 'profiles'"
                    :url="devicePath"
                    :connection="connection"
                    :en="en"
                />
                <template v-else-if="device && deviceInfo"
                    ><OltSummary
                        :device="device"
                        :connection="connection"
                        :en="en"
                        :editable="canManage"
                        @edit="editor?.open(device)"
                    />
                    <OltCards
                        v-if="connection?.cards?.length"
                        :cards="connection.cards"
                        :observed="connection.cards_read_at"
                        :en="en"
                    />
                    <SlotMap :ports="ports" :root="portPath" :en="en" />
                    <details
                        v-if="canManage && inventoryChanges.length"
                        class="panel inventory-history"
                    >
                        <summary>
                            {{ t("Riwayat inventaris", "Inventory history") }} ·
                            {{ inventoryChanges.length }}
                        </summary>
                        <div v-for="entry in inventoryChanges" :key="entry.id">
                            <strong>{{ inventoryEvents[entry.action] }}</strong>
                            <span v-if="entry.action === 'pon.create'"
                                >Slot {{ entry.changes.slot }} · PON
                                {{ entry.changes.first }}–{{
                                    entry.changes.last
                                }}</span
                            >
                            <span v-else-if="entry.action === 'pon.edit'"
                                >PON {{ entry.changes.slot }}/{{
                                    entry.changes.port
                                }}
                                · {{ entry.changes.description || "—" }}</span
                            >
                            <span v-else>{{
                                [
                                    entry.changes.name,
                                    entry.changes.vendor,
                                    entry.changes.model,
                                    entry.changes.chassis_serial,
                                    entry.changes.firmware,
                                    entry.changes.rack,
                                ]
                                    .filter(Boolean)
                                    .join(" · ")
                            }}</span>
                            <small
                                >{{ entry.actor }} ·
                                {{ downTime(entry.created_at) }} WIB</small
                            >
                        </div>
                    </details>
                    <LabAgents
                        v-if="agents.length"
                        :agents="agents"
                        :en="en"
                        :root="root"
                        :now="now"
                    />
                    <OltStatus
                        :polling-enabled="!!tenant.polling_enabled"
                        v-if="connection && device"
                        :connection="connection"
                        :en="en"
                        :editable="canManage"
                        :url="root + '/olts/' + device.id"
                    />
                </template>
                <PonPorts
                    v-else-if="device && !pon"
                    :editable="canManage"
                    @edit="editor?.open(device, $event)"
                    :ports="ports"
                    :en="en"
                    :root="portPath"
                />
                <Management
                    :tenant="tenant"
                    v-else-if="moduleTitle"
                    :key="view + moduleRefresh"
                    :actor-id="actorId"
                    :root="root"
                    :view="view"
                    :access="access"
                    :en="en"
                    :ports="ports"
                    :olts="olts"
                />
                <AlarmCenter
                    v-else-if="view === 'alarms'"
                    :items="alarms"
                    :en="en"
                    :tenant="tenant.id"
                    :actor="actorId"
                    :states="states"
                    :now="now"
                    :stale-seconds="staleSeconds"
                    :ages="ages"
                />
                <PollHistory
                    v-else-if="view === 'operations'"
                    :jobs="operations ?? []"
                    :en="en"
                />
                <section
                    v-else-if="
                        !tenant.simulation &&
                        !olts.length &&
                        (view === 'overview' || view === 'olts')
                    "
                    class="panel empty-olts"
                >
                    <Server />
                    <h2>{{ t("Belum ada OLT", "No OLTs yet") }}</h2>
                    <p>
                        {{
                            t(
                                "Daftarkan perangkat untuk melihat port PON dan ONU setelah pembacaan SNMP pertama berhasil.",
                                "Register a device to see PON ports and ONUs after the first successful SNMP read.",
                            )
                        }}
                    </p>
                    <Link v-if="view === 'overview'" :href="root + '/olts'">{{
                        t("Buka inventaris OLT", "Open OLT inventory")
                    }}</Link>
                </section>
                <template v-else-if="view !== 'onus'">
                    <template v-if="view === 'overview'">
                        <div class="kpis">
                            <Link
                                v-for="stat in stats"
                                :key="stat.label"
                                class="panel kpi"
                                :class="stat.tone"
                                :href="stat.href"
                            >
                                <div>
                                    <span>{{ stat.label }}</span><strong>{{
                                        stat.value
                                    }}</strong
                                    ><small>{{ stat.note }}</small>
                                </div>
                                <component :is="stat.icon" aria-hidden="true"
                            /></Link>
                        </div>
                        <div
                            class="dashboard"
                            :class="{ 'has-traffic': monitored }"
                        >
                            <TrafficChart
                                v-if="monitored"
                                :url="root + '/olts/' + monitored.olt_id"
                                :name="
                                    'PON ' +
                                    monitored.slot +
                                    '/' +
                                    monitored.port
                                "
                                :port="monitored.id"
                                :en="en"
                                :refresh="monitored.link_observed_at"
                            >
                                <template #selector>
                                    <div class="port-choice">
                                        <TrafficPicker
                                            v-if="ports.length > 1"
                                            :ports="ports"
                                            :selected="monitored"
                                            :en="en"
                                            @choose="chosenPort = $event"
                                        />
                                        <strong v-else
                                            >{{ monitored.olt }} · PON
                                            {{ monitored.slot }}/{{
                                                monitored.port
                                            }}</strong
                                        >
                                        <Link
                                            :href="
                                                root +
                                                '/olts/' +
                                                monitored.olt_id +
                                                '/ports/' +
                                                monitored.id
                                            "
                                            >{{
                                                t(
                                                    "Detail port",
                                                    "Port details",
                                                )
                                            }}<ChevronRight
                                        /></Link>
                                    </div> </template
                            ></TrafficChart>
                            <div class="network-status">
                                <section class="panel health">
                                    <div class="panel-title">
                                        <h2>
                                            <ChartPie />{{
                                                t("Status ONU", "ONU status")
                                            }}
                                        </h2>
                                        <Link :href="url()">{{
                                            t("Semua ONU", "All ONUs")
                                        }}</Link>
                                    </div>
                                    <div class="donut-wrap">
                                        <div
                                            class="donut"
                                            :style="{ background: ring }"
                                        >
                                            <div>
                                                <strong>{{
                                                    percentage
                                                }}</strong><small>Online</small>
                                            </div>
                                        </div>
                                        <div class="legend">
                                            <Link
                                                v-for="item in breakdown"
                                                :key="item.key"
                                                :href="
                                                    url({ status: item.key })
                                                "
                                                ><i :class="item.key"></i
                                                >{{ item.label }}
                                                <b>{{ item.count }}</b></Link
                                            >
                                        </div>
                                    </div>
                                </section>
                                <section class="panel attention">
                                    <div class="panel-title">
                                        <h2>
                                            <TriangleAlert
                                                v-if="incidents.length"
                                            /><CircleCheck
                                                v-else
                                                class="online"
                                            />
                                            {{
                                                t(
                                                    "Gangguan LOS",
                                                    "LOS incidents",
                                                )
                                            }}
                                        </h2>
                                        <span
                                            v-if="incidents.length"
                                            class="bad"
                                            >{{ summary.counts.los }} ONU
                                            LOS</span
                                        >
                                    </div>
                                    <Link
                                        class="issue"
                                        v-for="o in incidents"
                                        :key="o.id"
                                        :href="
                                            url({ olt_id: o.id, status: 'los' })
                                        "
                                    >
                                        <Server />
                                        <div>
                                            <b>{{ o.name }}</b><small
                                                >{{ o.site }} · {{ o.vendor }}
                                                {{ o.model }}</small
                                            >
                                        </div>
                                        <span>{{ o.los }} LOS</span
                                        ><ChevronRight
                                    /></Link>
                                    <div
                                        v-if="affectedPorts.length"
                                        class="affected"
                                    >
                                        <Link
                                            v-for="port in affectedPorts"
                                            :key="port.id"
                                            :href="
                                                url({
                                                    olt_id: port.olt_id,
                                                    port_id: port.id,
                                                    status: 'los',
                                                })
                                            "
                                            :aria-label="
                                                'PON ' +
                                                port.slot +
                                                '/' +
                                                port.port +
                                                ' · ' +
                                                port.los +
                                                ' ONU LOS'
                                            "
                                            >PON {{ port.slot }}/{{ port.port }}
                                            <b>{{ port.los }}</b></Link
                                        >
                                    </div>
                                    <p v-if="!incidents.length">
                                        {{
                                            t(
                                                "Tidak ada ONU berstatus LOS.",
                                                "No ONUs reporting LOS.",
                                            )
                                        }}
                                    </p>
                                </section>
                            </div>
                            <section
                                v-if="focusPorts.length"
                                class="panel focus-ports"
                            >
                                <div class="panel-title">
                                    <h2>
                                        <Cable />{{
                                            t("Prioritas PON", "PON priorities")
                                        }}
                                    </h2>
                                    <small>{{ ports.length }} PON</small>
                                </div>
                                <div class="focus-grid">
                                    <Link
                                        v-for="item in focusPorts"
                                        :key="item.id"
                                        :href="
                                            root +
                                            '/olts/' +
                                            item.olt_id +
                                            '/ports/' +
                                            item.id
                                        "
                                    >
                                        <small>{{ item.olt }}</small><b
                                            >PON {{ item.slot }}/{{
                                                item.port
                                            }}</b
                                        ><span
                                            :class="item.los ? 'bad' : 'online'"
                                            >{{ item.los }} LOS</span
                                        >
                                        <progress
                                            aria-label="ONU online"
                                            :value="item.online"
                                            :max="item.total || 1"
                                        ></progress>
                                        <small
                                            >{{ item.online }} /
                                            {{ item.total }} online ·
                                            {{ item.dying_gasp }} dying
                                            gasp</small
                                        >
                                    </Link>
                                </div>
                            </section>
                            <PollTrend
                                :jobs="operations ?? []"
                                :en="en"
                                :root="root"
                            />
                        </div>
                        <div class="notice warn" v-if="stale.length">
                            <Clock3 />
                            <div>
                                <b
                                    >{{
                                        t(
                                            "Data terlambat pada",
                                            "Delayed data for",
                                        )
                                    }}
                                    {{ stale.length }} OLT.</b
                                >
                                {{
                                    t(
                                        "Status terakhir ditampilkan.",
                                        "Showing last known status.",
                                    )
                                }}
                                {{
                                    stale
                                        .slice(0, 3)
                                        .map((o) => o.site)
                                        .join(", ")
                                }}{{ stale.length > 3 ? "…" : "" }}
                            </div>
                        </div>
                    </template>
                    <section id="devices" class="panel inventory">
                        <div class="panel-title">
                            <h2>
                                {{ t("Daftar OLT", "OLT list") }}
                                <span class="total">{{
                                    visibleOlts.length
                                }}</span>
                            </h2>
                            <input
                                v-if="view === 'olts'"
                                type="search"
                                v-model="deviceQuery"
                                :aria-label="t('Cari OLT', 'Search OLT')"
                                :placeholder="
                                    t(
                                        'Nama, lokasi, model, seri, rak',
                                        'Name, site, model, serial, rack',
                                    )
                                "
                            />
                            <Link
                                v-if="view === 'overview'"
                                :href="root + '/olts'"
                                >{{ t("Lihat semua", "View all") }}</Link
                            >
                        </div>
                        <table>
                            <thead>
                                <tr>
                                    <th>OLT</th>
                                    <th class="wide">
                                        {{ t("Lokasi", "Site") }}
                                    </th>
                                    <th class="wide">Model</th>
                                    <th class="num">Online</th>
                                    <th class="num">LOS</th>
                                    <th class="num">
                                        {{ t("Usia data", "Age") }}
                                    </th>
                                    <th class="num wide" v-if="view === 'olts'">
                                        {{ t("Aksi", "Actions") }}
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <template v-for="o in visibleOlts" :key="o.id"
                                    ><tr>
                                        <td>
                                            <Link
                                                class="device"
                                                :href="
                                                    root +
                                                    '/olts/' +
                                                    o.id +
                                                    (view === 'olts'
                                                        ? ''
                                                        : '/ports')
                                                "
                                                ><Server class="wide" />{{
                                                    o.name
                                                }}</Link
                                            ><small class="compact">{{
                                                o.model
                                            }}</small>
                                        </td>
                                        <td class="wide">{{ o.site }}</td>
                                        <td class="wide">
                                            {{ o.vendor }} {{ o.model }}
                                        </td>
                                        <td class="num">
                                            <div class="capacity">
                                                <span class="track wide"
                                                    ><i
                                                        :style="{
                                                            width:
                                                                (o.total
                                                                    ? (100 *
                                                                          o.online) /
                                                                      o.total
                                                                    : 0) + '%',
                                                        }"
                                                    ></i></span
                                                >{{ o.online }} / {{ o.total }}
                                            </div>
                                        </td>
                                        <td class="num" :class="{ bad: o.los }">
                                            {{ o.los }}
                                        </td>
                                        <td
                                            class="num"
                                            :class="{
                                                warn:
                                                    !o.inventory_only &&
                                                    seconds(o.last_success_at) >
                                                        staleAfter(o.id),
                                            }"
                                        >
                                            <Clock3 class="wide age-icon" />{{
                                                o.inventory_only
                                                    ? t(
                                                          "Tanpa agen",
                                                          "No agent",
                                                      )
                                                    : age(o.last_success_at)
                                            }}
                                        </td>
                                        <td
                                            v-if="view === 'olts'"
                                            class="num wide"
                                        >
                                            <div class="olt-actions">
                                                <Link
                                                    :href="
                                                        root + '/olts/' + o.id
                                                    "
                                                    >{{
                                                        t("Detail", "Details")
                                                    }}</Link><Link
                                                    :href="
                                                        root +
                                                        '/olts/' +
                                                        o.id +
                                                        '/ports'
                                                    "
                                                    >Port PON <ChevronRight
                                                /></Link>
                                            </div>
                                        </td>
                                    </tr>
                                    <tr
                                        class="compact olt-mobile"
                                        v-if="view === 'olts'"
                                    >
                                        <td colspan="4">
                                            <div class="olt-actions">
                                                <Link
                                                    :href="
                                                        root + '/olts/' + o.id
                                                    "
                                                    >{{
                                                        t("Detail", "Details")
                                                    }}</Link><Link
                                                    :href="
                                                        root +
                                                        '/olts/' +
                                                        o.id +
                                                        '/ports'
                                                    "
                                                    >Port PON <ChevronRight
                                                /></Link>
                                            </div>
                                        </td></tr
                                ></template>
                            </tbody>
                        </table>
                        <p v-if="!visibleOlts.length">
                            {{ t("Tidak ada OLT yang cocok.", "No OLTs.") }}
                        </p>
                    </section>
                </template>
                <template v-else-if="detail">
                    <Link class="back" :href="url(filters)"
                        ><ArrowLeft /> {{ t("Daftar ONU", "ONU list") }}</Link
                    >
                    <div class="onu-detail">
                        <section class="panel identity">
                            <div class="panel-title">
                                <h2>
                                    <RadioTower />{{ detail.olt }} ·
                                    {{ detail.model }}
                                </h2>
                                <span>{{ detail.site }}</span>
                            </div>
                            <OnuLabel
                                :key="detail.id"
                                :identity="detail.identity"
                                :en="en"
                                :editable="canLabel"
                                :endpoint="
                                    root + '/onus/' + detail.id + '/label'
                                "
                            />
                            <dl>
                                <template v-if="!tenant.simulation"
                                    ><dt>{{ t("Tipe ONU", "ONU type") }}</dt>
                                    <dd>
                                        {{ detail.diagnostics.type || "—" }}
                                    </dd>
                                    <dt>
                                        {{ t("Status admin", "Admin state") }}
                                    </dt>
                                    <dd>
                                        {{
                                            detail.diagnostics.admin_state ===
                                            "active"
                                                ? t("Aktif", "Active")
                                                : detail.diagnostics
                                                        .admin_state ===
                                                    "disabled"
                                                  ? t(
                                                        "Dinonaktifkan",
                                                        "Disabled",
                                                    )
                                                  : "—"
                                        }}
                                    </dd>
                                    <dt>{{ t("Fase ONU", "ONU phase") }}</dt>
                                    <dd>
                                        {{ detail.diagnostics.phase || "—" }}
                                    </dd></template
                                >
                                <dt>Status</dt>
                                <dd :class="detail.state.oper">
                                    {{ states[detail.state.oper] }}
                                </dd>
                                <dt>
                                    {{ t("Waktu observasi", "Observed at") }}
                                </dt>
                                <dd>
                                    <time
                                        v-if="detail.state.observed_at"
                                        :datetime="detail.state.observed_at"
                                        >{{
                                            wibStamp(
                                                detail.state.observed_at,
                                                en,
                                            )
                                        }}</time><template v-else>—</template>
                                    <span
                                        v-if="
                                            seconds(detail.state.observed_at) >
                                            staleAfter(detail.binding.olt_id)
                                        "
                                        class="warn"
                                        >{{ t("Terlambat", "Stale") }}</span
                                    >
                                </dd>
                                <dt>
                                    {{ t("Gangguan terakhir", "Last down") }}
                                </dt>
                                <dd>
                                    <template v-if="detail.state.last_down"
                                        >{{
                                            states[detail.state.last_down.oper]
                                        }}
                                        <time
                                            :datetime="
                                                detail.state.last_down.seen_at
                                            "
                                            >{{
                                                downTime(
                                                    detail.state.last_down
                                                        .seen_at,
                                                )
                                            }}
                                            WIB</time
                                        >
                                        <small class="down-note">{{
                                            t(
                                                "Waktu gangguan teramati oleh NMS.",
                                                "Time observed by the NMS.",
                                            )
                                        }}</small> </template
                                    ><template v-else>{{
                                        t("Belum tercatat", "No record")
                                    }}</template>
                                </dd>
                                <template v-if="!tenant.simulation"
                                    ><dt>
                                        {{
                                            t(
                                                "Penyebab terakhir dari OLT",
                                                "Last cause from OLT",
                                            )
                                        }}
                                    </dt>
                                    <dd>
                                        {{ oltCause(detail)
                                        }}<small class="down-note">{{
                                            t(
                                                "Kode terakhir dari perangkat bisa berasal dari kejadian sebelumnya.",
                                                "The device code may refer to an earlier event.",
                                            )
                                        }}</small>
                                    </dd></template
                                >
                                <dt>{{ t("Jarak ONU", "ONU distance") }}</dt>
                                <dd>{{ distance(detail) }}</dd>
                                <dt>TX ONU (dBm)</dt>
                                <dd>
                                    <strong>{{ tx(detail) }} dBm</strong>
                                </dd>
                                <dt>RX (dBm)</dt>
                                <dd>
                                    <RxBadge
                                        :value="detail.optical.onu_rx_dbm"
                                        :online="detail.state.oper === 'online'"
                                        :en="en"
                                        expanded
                                    />
                                </dd>
                                <dt>Slot / PON / ONU</dt>
                                <dd>{{ address(detail) }}</dd>
                                <dt>
                                    {{
                                        t("Revisi binding", "Binding revision")
                                    }}
                                </dt>
                                <dd>{{ detail.binding.revision }}</dd>
                                <dt>UUID</dt>
                                <dd>
                                    <code>{{ detail.id }}</code>
                                </dd>
                            </dl>
                        </section>
                        <OnuHistory
                            v-if="history"
                            :data="history"
                            :en="en"
                            :states="states"
                        />
                    </div>
                </template>
                <template v-else-if="page">
                    <div
                        class="snmp-result panel"
                        v-if="live && (live.at || live.busy || live.error)"
                    >
                        <span role="status" aria-live="polite">{{
                            live.busy
                                ? t("Membaca SNMP…", "Reading SNMP…")
                                : live.error ||
                                  "SNMP · " +
                                      wibStamp(live.at, en) +
                                      " · " +
                                      live.online +
                                      " / " +
                                      live.rows.length +
                                      " online"
                        }}</span>
                        <label v-if="live.at"
                            ><input type="checkbox" v-model="live.auto" />{{
                                t("Otomatis 15 dtk", "Auto 15 sec")
                            }}</label
                        >
                        <button type="button" @click="live.reset()">
                            {{
                                t(
                                    "Kembali ke data polling",
                                    "Back to polling data",
                                )
                            }}
                        </button>
                    </div>
                    <form
                        class="filter panel"
                        @submit.prevent="search"
                        @keydown.esc="closeFilters"
                    >
                        <div class="filter-main">
                            <div class="onu-search">
                                <Search aria-hidden="true" />
                                <input
                                    v-model="query"
                                    type="search"
                                    autocomplete="off"
                                    maxlength="100"
                                    :placeholder="
                                        t(
                                            'Nama, deskripsi, seri, tipe ONU',
                                            'Name, description, serial, ONU type',
                                        )
                                    "
                                    :aria-label="t('Cari ONU', 'Search ONUs')"
                                />
                            </div>
                            <select v-model="status" aria-label="Status">
                                <option value="">
                                    {{ t("Semua status", "All states") }}
                                </option>
                                <option
                                    v-for="(label, key) in states"
                                    :value="key"
                                    :key="key"
                                >
                                    {{ label }}
                                </option>
                            </select>

                            <button
                                type="button"
                                ref="filterButton"
                                class="filter-toggle"
                                :aria-expanded="moreFilters"
                                aria-controls="onu-more"
                                @click="moreFilters = !moreFilters"
                            >
                                <SlidersHorizontal aria-hidden="true" />Filter
                                <span v-if="activeFilters.length">{{
                                    activeFilters.length
                                }}</span>
                            </button>
                        </div>
                        <div
                            id="onu-more"
                            v-show="moreFilters"
                            class="filter-options"
                        >
                            <label v-if="!pon"
                                >OLT<select
                                    v-model="olt"
                                    aria-label="OLT"
                                    @change="port = ''"
                                >
                                    <option value="">
                                        {{ t("Semua OLT", "All OLTs") }}
                                    </option>
                                    <option
                                        v-for="o in olts"
                                        :value="o.id"
                                        :key="o.id"
                                    >
                                        {{ o.name }}
                                    </option>
                                </select></label
                            >
                            <label v-if="!pon"
                                >PON<select v-model="port" aria-label="PON">
                                    <option value="">
                                        {{ t("Semua PON", "All PONs") }}
                                    </option>
                                    <option
                                        v-for="item in ports.filter(
                                            (o) => !olt || o.olt_id === olt,
                                        )"
                                        :key="item.id"
                                        :value="item.id"
                                    >
                                        {{ !olt ? item.olt + " · " : ""
                                        }}{{ item.slot }}/{{ item.port }}
                                    </option>
                                </select></label
                            >
                            <label
                                >{{ t("Gangguan terakhir", "Last down")
                                }}<select
                                    v-model="downFilter"
                                    :aria-label="
                                        t('Gangguan terakhir', 'Last down')
                                    "
                                >
                                    <option value="">
                                        {{
                                            t("Semua riwayat", "All histories")
                                        }}
                                    </option>
                                    <option
                                        v-for="k in [
                                            'los',
                                            'dying_gasp',
                                            'offline',
                                        ]"
                                        :key="k"
                                        :value="k"
                                    >
                                        {{ t("Terakhir", "Last") }} ·
                                        {{ states[k] }}
                                    </option>
                                </select></label
                            >
                            <template v-if="!tenant.simulation">
                                <label
                                    >{{ t("Status admin", "Admin state")
                                    }}<select
                                        v-model="adminFilter"
                                        :aria-label="
                                            t('Status admin', 'Admin state')
                                        "
                                    >
                                        <option value="">
                                            {{
                                                t(
                                                    "Semua status admin",
                                                    "All admin states",
                                                )
                                            }}
                                        </option>
                                        <option value="active">
                                            {{
                                                t("Admin aktif", "Admin active")
                                            }}
                                        </option>
                                        <option value="disabled">
                                            {{
                                                t(
                                                    "Admin nonaktif",
                                                    "Admin disabled",
                                                )
                                            }}
                                        </option>
                                    </select></label
                                >
                                <label
                                    >{{ t("Penyebab dari OLT", "OLT cause")
                                    }}<select
                                        v-model="causeFilter"
                                        :aria-label="
                                            t('Penyebab dari OLT', 'OLT cause')
                                        "
                                    >
                                        <option value="">
                                            {{
                                                t(
                                                    "Semua penyebab OLT",
                                                    "All OLT causes",
                                                )
                                            }}
                                        </option>
                                        <option
                                            v-for="item in causes"
                                            :value="String(item.code)"
                                            :key="item.code"
                                        >
                                            {{
                                                causeLabel(
                                                    item.label,
                                                    item.code,
                                                )
                                            }}
                                        </option>
                                    </select></label
                                ></template
                            >
                        </div>
                        <div
                            class="filter-active"
                            v-if="!moreFilters && activeFilters.length"
                        >
                            <button
                                type="button"
                                v-for="(item, i) in activeFilters"
                                :key="i"
                                @click="item.clear"
                                :aria-label="
                                    t('Hapus filter ', 'Remove filter ') +
                                    item.label
                                "
                            >
                                {{ item.label }}<X aria-hidden="true" />
                            </button>
                        </div>
                    </form>
                    <div class="result-note">
                        <span role="status"
                            ><LoaderCircle
                                class="rotating"
                                v-if="searching"
                            />{{
                                searching
                                    ? t("Mencari…", "Searching…")
                                    : page.meta.total
                                      ? (page.meta.number - 1) *
                                            page.meta.limit +
                                        1 +
                                        "–" +
                                        ((page.meta.number - 1) *
                                            page.meta.limit +
                                            page.data.length) +
                                        t(" dari ", " of ") +
                                        page.meta.total +
                                        " ONU"
                                      : "0 ONU"
                            }}</span
                        >
                        <label class="per-page"
                            >{{ t("Baris", "Rows")
                            }}<select
                                :disabled="searching"
                                :value="page.meta.limit"
                                @change="
                                    jump(
                                        1,
                                        Number(
                                            ($event.target as HTMLSelectElement)
                                                .value,
                                        ),
                                    )
                                "
                            >
                                <option
                                    v-for="size in [
                                        ...new Set([
                                            10,
                                            25,
                                            50,
                                            100,
                                            page.meta.limit,
                                        ]),
                                    ]"
                                    :key="size"
                                    :value="size"
                                >
                                    {{ size }}
                                </option>
                            </select></label
                        >
                        <Link
                            class="reset-link"
                            v-if="
                                query ||
                                status ||
                                activeFilters.length ||
                                filters.site_id
                            "
                            :href="url()"
                            >{{ t("Reset filter", "Reset filters") }}</Link
                        >
                    </div>
                    <section class="panel onu-list" :aria-busy="searching">
                        <BulkOnus
                            v-if="picked.size"
                            :rows="[...picked.values()]"
                            :en="en"
                            :ports="ports"
                            :controls="onuControls"
                            :root="root"
                            :searching="searching"
                            @clear="picked.clear()"
                            @sent="picked.delete($event)"
                        />
                        <table>
                            <thead>
                                <tr>
                                    <th class="pick">
                                        <label
                                            ><input
                                                type="checkbox"
                                                :aria-label="
                                                    t(
                                                        'Pilih semua di halaman ini',
                                                        'Select this page',
                                                    )
                                                "
                                                :disabled="
                                                    searching ||
                                                    !page.data.length
                                                "
                                                :checked="
                                                    checkedCount > 0 &&
                                                    checkedCount ===
                                                        page.data.length
                                                "
                                                :indeterminate="
                                                    checkedCount > 0 &&
                                                    checkedCount <
                                                        page.data.length
                                                "
                                                @change="selectPage"
                                        /></label>
                                    </th>
                                    <th>
                                        {{ t("Nomor seri", "Serial")
                                        }}<small v-if="!tenant.simulation">{{
                                            t("Tipe ONU", "ONU type")
                                        }}</small>
                                    </th>
                                    <th class="wide">
                                        {{
                                            t(
                                                "Nama / Deskripsi",
                                                "Name / Description",
                                            )
                                        }}
                                    </th>
                                    <th class="wide">
                                        {{
                                            pon
                                                ? "Slot / PON / ONU"
                                                : "OLT · Slot / PON / ONU"
                                        }}
                                    </th>
                                    <th>Status</th>
                                    <th class="wide">
                                        {{ t("Gangguan terakhir", "Last down")
                                        }}<small>WIB</small>
                                    </th>
                                    <th class="num wide">RX / TX (dBm)</th>
                                    <th class="num age-col">
                                        {{ t("Usia data", "Age") }}
                                    </th>
                                    <th class="action-col">
                                        {{ t("Aksi", "Actions") }}
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="r in liveRows"
                                    :key="r.id"
                                    :class="{ picked: picked.has(r.id) }"
                                >
                                    <td class="pick">
                                        <label
                                            ><input
                                                type="checkbox"
                                                :aria-label="
                                                    t('Pilih ', 'Select ') +
                                                    r.identity.serial
                                                "
                                                :disabled="searching"
                                                :checked="picked.has(r.id)"
                                                @change="
                                                    selectRow(
                                                        r,
                                                        (
                                                            $event.target as HTMLInputElement
                                                        ).checked,
                                                    )
                                                "
                                        /></label>
                                    </td>
                                    <td>
                                        <div class="compact onu-caption">
                                            <b>{{
                                                r.identity.name || "—"
                                            }}</b><small>{{
                                                r.identity.description || "—"
                                            }}</small>
                                        </div>
                                        <Link :href="url(filters, r.id)"
                                            ><code>{{
                                                r.identity.serial
                                            }}</code></Link
                                        ><small
                                            v-if="r.diagnostics.type"
                                            class="onu-type"
                                            >{{ r.diagnostics.type }}</small
                                        ><small class="compact"
                                            >{{ r.site }} · {{ address(r) }} ·
                                            RX
                                            <RxBadge
                                                :value="r.optical.onu_rx_dbm"
                                                :online="
                                                    r.state.oper === 'online'
                                                "
                                                :en="en"
                                            />
                                            · TX {{ tx(r) }} dBm ·
                                            {{ distance(r) }}</small
                                        >
                                        <small
                                            class="age-inline"
                                            :class="{
                                                warn:
                                                    seconds(
                                                        r.state.observed_at,
                                                    ) >
                                                    staleAfter(
                                                        r.binding.olt_id,
                                                    ),
                                            }"
                                        >
                                            {{
                                                seconds(r.state.observed_at) >
                                                staleAfter(r.binding.olt_id)
                                                    ? t("Terlambat", "Stale")
                                                    : t("Usia data", "Age")
                                            }}
                                            ·
                                            {{
                                                age(r.state.observed_at)
                                            }}</small
                                        >
                                        <small
                                            class="compact last-down"
                                            v-if="r.state.last_down"
                                            >{{ t("Terakhir", "Last") }} ·
                                            {{ states[r.state.last_down.oper]
                                            }}<br />{{
                                                downTime(
                                                    r.state.last_down.seen_at,
                                                )
                                            }}
                                            WIB</small
                                        >
                                    </td>
                                    <td class="wide onu-caption">
                                        <Link :href="url(filters, r.id)">{{
                                            r.identity.name || "—"
                                        }}</Link><small>{{
                                            r.identity.description || "—"
                                        }}</small>
                                    </td>
                                    <td class="wide">
                                        <template v-if="!pon"
                                            >{{ r.olt }}<br /></template
                                        >{{ address(r)
                                        }}<small>{{ distance(r) }}</small>
                                    </td>
                                    <td :class="r.state.oper">
                                        <span class="state"
                                            ><i :class="r.state.oper"></i
                                            >{{ states[r.state.oper] }}</span
                                        >
                                        <small
                                            v-if="
                                                r.diagnostics.admin_state ===
                                                'disabled'
                                            "
                                            class="warn"
                                            >{{
                                                t(
                                                    "Admin nonaktif",
                                                    "Admin disabled",
                                                )
                                            }}</small
                                        >
                                        <small
                                            class="compact"
                                            v-if="
                                                r.diagnostics.cause_code !==
                                                null
                                            "
                                            >OLT · {{ oltCause(r) }}</small
                                        >
                                    </td>
                                    <td class="wide last-down">
                                        <template v-if="r.state.last_down"
                                            >{{ states[r.state.last_down.oper]
                                            }}<small
                                                ><time
                                                    :datetime="
                                                        r.state.last_down
                                                            .seen_at
                                                    "
                                                    >{{
                                                        downTime(
                                                            r.state.last_down
                                                                .seen_at,
                                                        )
                                                    }}</time
                                                ></small
                                            ></template
                                        ><template v-else>—</template>
                                        <small
                                            class="olt-cause"
                                            v-if="
                                                r.diagnostics.cause_code !==
                                                null
                                            "
                                            >OLT · {{ oltCause(r) }}</small
                                        >
                                    </td>
                                    <td class="num wide">
                                        <RxBadge
                                            :value="r.optical.onu_rx_dbm"
                                            :online="r.state.oper === 'online'"
                                            :en="en"
                                        /><small>TX {{ tx(r) }}</small>
                                    </td>
                                    <td
                                        class="num age-col"
                                        :class="{
                                            warn:
                                                seconds(r.state.observed_at) >
                                                staleAfter(r.binding.olt_id),
                                        }"
                                    >
                                        {{ age(r.state.observed_at)
                                        }}<small
                                            v-if="
                                                seconds(r.state.observed_at) >
                                                staleAfter(r.binding.olt_id)
                                            "
                                            >{{
                                                t("Terlambat", "Stale")
                                            }}</small
                                        >
                                    </td>
                                    <td class="action-col">
                                        <button
                                            class="action-trigger"
                                            type="button"
                                            aria-haspopup="dialog"
                                            :aria-label="
                                                t('Aksi ONU ', 'ONU actions ') +
                                                r.identity.serial
                                            "
                                            @click="
                                                actions?.open(
                                                    r,
                                                    url(filters, r.id),
                                                )
                                            "
                                        >
                                            <Ellipsis />
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                        <p v-if="!page.data.length">
                            {{
                                t(
                                    "Tidak ada ONU yang cocok.",
                                    "No matching ONU.",
                                )
                            }}
                        </p>
                        <div
                            v-if="page.meta.last > 1"
                            role="navigation"
                            :aria-label="t('Halaman ONU', 'ONU pages')"
                            class="pager"
                        >
                            <button
                                :disabled="searching || page.meta.number === 1"
                                :aria-label="t('Pertama', 'First')"
                                @click="jump(1)"
                            >
                                <ChevronsLeft />
                            </button>
                            <button
                                :disabled="searching || page.meta.number === 1"
                                :aria-label="t('Sebelumnya', 'Previous')"
                                @click="jump(page.meta.number - 1)"
                            >
                                <ChevronLeft />
                            </button>
                            <button
                                v-for="n in numbers"
                                class="page-num"
                                :key="n"
                                :disabled="searching || n === page.meta.number"
                                :aria-current="
                                    n === page.meta.number ? 'page' : undefined
                                "
                                @click="jump(n)"
                            >
                                {{ n }}
                            </button>
                            <span
                                >{{ page.meta.number }} /
                                {{ page.meta.last }}</span
                            >
                            <button
                                :disabled="
                                    searching ||
                                    page.meta.number === page.meta.last
                                "
                                :aria-label="t('Berikutnya', 'Next')"
                                @click="jump(page.meta.number + 1)"
                            >
                                <ChevronRight />
                            </button>
                            <button
                                :disabled="
                                    searching ||
                                    page.meta.number === page.meta.last
                                "
                                :aria-label="t('Terakhir', 'Last')"
                                @click="jump(page.meta.last)"
                            >
                                <ChevronsRight />
                            </button>
                        </div></section
                ></template>
            </main>
        </div>
    </div>
</template>
<style scoped>
.snmp-result {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px 16px;
    padding: 10px var(--inset);
    font-size: 13px;
}
.snmp-result span {
    margin-right: auto;
    font-variant-numeric: tabular-nums;
}
.snmp-result label {
    display: flex;
    align-items: center;
    gap: 8px;
    cursor: pointer;
    min-height: 44px;
}
.snmp-result input {
    width: 16px;
    height: 16px;
    min-height: 0;
    accent-color: var(--accent);
}

@media (max-width: 760px) {
    .heading:has(.live-trigger) {
        flex-wrap: wrap;
    }
    .heading:has(.live-trigger) .heading-actions {
        flex-wrap: wrap;
        max-width: 100%;
    }
}

.network-status {
    display: grid;
    grid-template-rows: minmax(auto, 1.15fr) minmax(145px, 1fr);
    gap: var(--card-gap);
    min-width: 0;
}
.network-status .health {
    display: grid;
    grid-template-rows: auto 1fr;
}
.health .legend a {
    padding: 6px 0;
    align-items: center;
    color: var(--muted);
}
.health .legend a:hover {
    color: var(--accent);
}
.health .legend b {
    color: var(--text);
}
.health .donut-wrap {
    padding: 6px var(--inset) 22px;
}
.network-status .attention {
    max-height: 280px;
    overflow: auto;
}
.attention .panel-title {
    border-bottom: 1px solid var(--line);
}
.attention .issue:first-of-type {
    border: 0;
}
.attention .issue div {
    min-width: 0;
    overflow-wrap: anywhere;
}
.attention .issue {
    margin-inline: var(--inset);
}
.affected {
    display: flex;
    flex-wrap: wrap;
    padding: 0 var(--inset) var(--inset);
    gap: 8px;
}
.affected a {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 12px;
    background: var(--bg);
    border-radius: 6px;
    padding: 6px 9px;
}
.affected b {
    color: var(--red);
}
@media (max-width: 760px) {
    .affected a {
        min-height: 44px;
    }
}
.port-choice,
.port-choice a {
    display: flex;
    align-items: center;
    gap: 6px;
}
.port-choice {
    font-size: 13px;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 16px;
}
.port-choice strong {
    overflow-wrap: anywhere;
}
.port-choice a {
    flex: none;
}
.port-choice a svg {
    width: 15px;
}
.focus-ports .focus-grid {
    grid-template-columns: repeat(auto-fit, minmax(min(178px, 100%), 1fr));
    gap: 10px;
    padding: 0 var(--inset) var(--inset);
}
.focus-grid a {
    border-color: var(--line);
    background: var(--paper);
    grid-template-columns: minmax(0, 1fr) auto;
}
.focus-grid a:hover {
    background: var(--soft);
    border-color: var(--accent);
}
.focus-grid a small {
    white-space: normal;
    overflow-wrap: anywhere;
}
.focus-grid a progress {
    height: 5px;
}
@media (min-width: 761px) {
    .dashboard:not(.has-traffic) .network-status {
        grid-column: 1/-1;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        grid-template-rows: auto;
    }
    .dashboard:not(.has-traffic) .trend,
    .dashboard:not(:has(.focus-ports)) .trend {
        grid-column: 1/-1;
    }
}
@media (max-width: 1199px) {
    .dashboard {
        grid-template-columns: minmax(0, 1fr);
    }
    .network-status {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        grid-template-rows: auto;
    }
}
@media (max-width: 760px) {
    .network-status {
        grid-template-columns: minmax(0, 1fr);
    }
    .port-choice {
        flex-wrap: nowrap;
        gap: 6px;
    }
    .port-choice a svg {
        display: none;
    }
    .port-choice strong {
        min-width: 0;
    }
    .port-choice a,
    .health .legend a {
        min-height: 44px;
    }
    .focus-ports .focus-grid {
        grid-template-columns: repeat(auto-fit, minmax(min(135px, 100%), 1fr));
    }
    .health .donut-wrap {
        flex-wrap: wrap;
    }
}
</style>
