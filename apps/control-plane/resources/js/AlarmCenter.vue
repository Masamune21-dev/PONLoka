<script setup lang="ts">
import { formatWib } from "./time";
import { notify, confirmAction } from "./feedback";
import { computed, ref, watch } from "vue";
import { Link, router } from "@inertiajs/vue3";
import axios from "axios";
import {
    TriangleAlert,
    Search,
    ArrowLeft,
    CircleCheck,
    CheckCheck,
    UserPlus,
    BellOff,
    BellRing,
    Clock3,
} from "@lucide/vue";
export type Incident = {
    id: string;
    state: "open" | "acknowledged" | "resolved";
    version: number;
    serial: string;
    onu_name: string | null;
    onu_description: string | null;
    site: string;
    olt: string;
    olt_id: string;
    onu_id: string;
    port_id: string | null;
    slot: number;
    port: number;
    onu_index: number;
    oper: string;
    active_binding: boolean;
    first_seen: string;
    opened_at: string;
    resolved_at: string | null;
    observed_at: string | null;
    silenced_until: string | null;
    owner: string | null;
    assigned_to_me: boolean;
    permissions: string[];
    timeline: {
        version: number;
        action: string;
        occurred_at: string;
        actor: string | null;
        note: string | null;
    }[];
};
const p = defineProps<{
    items: Incident[];
    en: boolean;
    now: number;
    tenant: string;
    actor: number;
    states: Record<string, string>;
    staleSeconds: number;
    ages: Record<string, number>;
}>();
const t = (id: string, en: string) => (p.en ? en : id);
const root = "/t/" + p.tenant;
const filter = ref("active");
const needle = ref(new URLSearchParams(window.location.search).get("q") ?? "");
const chosen = ref("");
const labels = computed(() => ({
    open: t("Terbuka", "Open"),
    acknowledged: t("Ditangani", "Acknowledged"),
    resolved: t("Pulih", "Resolved"),
}));
const actions = computed<Record<string, string>>(() => ({
    opened: t("LOS terkonfirmasi", "LOS confirmed"),
    resolved: t("Kembali online", "Back online"),
    assign: t("Penugasan", "Assigned"),
    ack: labels.value.acknowledged,
    silence: t("Dibisukan", "Silenced"),
    unsilence: t("Bisu dibatalkan", "Unsilenced"),
}));
const matches = computed(() =>
    p.items.filter((a) =>
        [
            a.serial,
            a.onu_name,
            a.onu_description,
            a.olt,
            a.site,
            a.owner,
            "PON " + a.slot + "/" + a.port + ":" + a.onu_index,
        ]
            .join(" ")
            .toLowerCase()
            .includes(needle.value.trim().toLowerCase()),
    ),
);
const groups = computed(() => [
    {
        key: "active",
        title: t("Semua aktif", "All active"),
        items: matches.value.filter((a) => a.state !== "resolved"),
    },
    ...Object.entries(labels.value).map(([key, title]) => ({
        key,
        title,
        items: matches.value.filter((a) => a.state === key),
    })),
]);
const visible = computed(
    () => groups.value.find((g) => g.key === filter.value)!.items,
);
function elapsed(a: Incident) {
    const minutes = Math.max(
        0,
        Math.floor(
            ((a.resolved_at ? Date.parse(a.resolved_at) : p.now) -
                Date.parse(a.first_seen)) /
                60000,
        ),
    );
    if (minutes < 1) return "< 1 " + t("mnt", "min");
    if (minutes < 60) return minutes + t(" mnt", " min");
    const hours = Math.floor(minutes / 60);
    return hours < 24
        ? hours + t(" jam ", "h ") + (minutes % 60) + t(" mnt", "m")
        : Math.floor(hours / 24) +
              t(" hari ", "d ") +
              (hours % 24) +
              t(" jam", "h");
}
const queue = ref<HTMLElement>();
const selected = computed(
    () => visible.value.find((a) => a.id === chosen.value) ?? visible.value[0],
);
const stamp = (s: string) => formatWib(s, p.en, "compact");
const muted = (a: Incident) =>
    !!a.silenced_until && Date.parse(a.silenced_until) > p.now;
const stale = (a: Incident) =>
    !a.observed_at ||
    p.now - Date.parse(a.observed_at) >
        (p.ages[a.olt_id] ?? p.staleSeconds) * 1000;
const busy = ref(false),
    error = ref(""),
    reason = ref(""),
    duration = ref(60),
    silencing = ref(false);
const detail = ref<HTMLElement>();
watch(
    () => selected.value?.id,
    () => {
        reason.value = "";
        silencing.value = false;
        error.value = "";
    },
);
function pick(id: string) {
    chosen.value = id;
    if (window.innerWidth < 1100)
        detail.value?.scrollIntoView({ block: "start" });
}
async function act(action: string) {
    const alarm = selected.value;
    if (!alarm || busy.value) return;
    if (
        action === "silence" &&
        !(await confirmAction(
            t("Bisukan alarm?", "Silence alarm?"),
            alarm.serial +
                " · " +
                alarm.olt +
                " · " +
                duration.value +
                t(" menit", " minutes") +
                "\n" +
                reason.value.trim(),
            t("Bisukan", "Silence"),
            p.en,
        ))
    )
        return;
    if (
        alarm.id !== selected.value?.id ||
        alarm.version !== selected.value.version
    )
        return;
    busy.value = true;
    error.value = "";
    const input =
        action === "assign"
            ? { assignee_id: p.actor }
            : action === "silence"
              ? {
                    reason: reason.value.trim(),
                    until: new Date(
                        Date.now() + duration.value * 60000,
                    ).toISOString(),
                }
              : {};
    try {
        await axios.post(
            "/api/v2/tenants/" +
                p.tenant +
                "/alarms/" +
                alarm.id +
                "/" +
                action,
            input,
            {
                headers: {
                    "Idempotency-Key": crypto.randomUUID(),
                    "If-Match": '"' + alarm.version + '"',
                },
            },
        );
        notify(
            action === "assign"
                ? t("Alarm ditugaskan kepada Anda.", "Alarm assigned to you.")
                : actions.value[action],
        );
        reason.value = "";
        silencing.value = false;
        if (action === "ack" && filter.value === "open")
            filter.value = "active";
    } catch {
        error.value = t(
            "Perubahan belum dikonfirmasi. Periksa status terbaru dan izin Anda.",
            "Change unconfirmed. Check the current state and permissions.",
        );
    } finally {
        router.reload({
            only: ["alarms", "alarmCount"],
            onFinish: () => (busy.value = false),
        });
    }
}
</script>
<template>
    <div class="panel alarm-bar">
        <div
            class="groups"
            role="group"
            :aria-label="t('Filter alarm', 'Alarm filter')"
        >
            <button
                v-for="g in groups"
                :key="g.key"
                :aria-pressed="filter === g.key"
                @click="filter = g.key"
            >
                {{ g.title }} <span>{{ g.items.length }}</span>
            </button>
        </div>
        <label class="lookup"
            ><Search aria-hidden="true" /><input
                type="search"
                class="queue-search"
                v-model="needle"
                :aria-label="t('Cari alarm', 'Search alarms')"
                :placeholder="
                    t(
                        'Cari nama, seri, OLT, PON…',
                        'Search name, serial, OLT, PON…',
                    )
                "
        /></label>
        <small v-if="items.length === 100">{{
            t(
                "Filter mencakup 100 alarm terbaru, dengan prioritas alarm aktif.",
                "Filters cover 100 recent alarms, prioritizing active alarms.",
            )
        }}</small>
    </div>
    <section v-if="!visible.length" class="panel empty">
        <h2>
            {{
                needle
                    ? t("Alarm tidak ditemukan", "No alarms found")
                    : t(
                          "Tidak ada alarm dalam kategori ini",
                          "No alarms in this category",
                      )
            }}
        </h2>
        <button v-if="needle" @click="needle = ''">
            {{ t("Hapus pencarian", "Clear search") }}
        </button>
    </section>
    <div v-else class="incident-layout">
        <section ref="queue" class="panel queue">
            <div class="panel-title">
                <h2>{{ t("Antrean alarm", "Alarm queue") }}</h2>
                <small>{{ t("Durasi LOS", "LOS duration") }}</small>
            </div>
            <div class="entries">
                <button
                    v-for="a in visible"
                    :key="a.id"
                    class="incident"
                    :aria-pressed="selected?.id === a.id"
                    @click="pick(a.id)"
                >
                    <span
                        ><b>LOS · {{ a.onu_name || a.serial }}</b
                        ><small v-if="a.onu_name">{{ a.serial }}</small>
                        <small
                            >{{ a.olt }} · PON {{ a.slot }}/{{ a.port }}:{{
                                a.onu_index
                            }}</small
                        ></span
                    >
                    <span class="right"
                        ><span class="badge" :class="a.state">{{
                            labels[a.state]
                        }}</span>
                        <small :title="stamp(a.opened_at) + ' WIB'"
                            ><BellOff
                                v-if="muted(a)"
                                :aria-label="t('Dibisukan', 'Silenced')"
                            />{{ elapsed(a) }}</small
                        ></span
                    >
                </button>
            </div>
        </section>
        <section class="panel incident-detail" ref="detail" v-if="selected">
            <button
                class="return"
                @click="queue?.scrollIntoView({ block: 'start' })"
            >
                <ArrowLeft />{{ t("Kembali ke antrean", "Back to queue") }}
            </button>
            <div class="detail-heading">
                <div>
                    <h2>
                        <CircleCheck
                            v-if="selected.state === 'resolved'"
                            class="online"
                        /><TriangleAlert v-else class="bad" />{{
                            selected.onu_name || selected.serial
                        }}
                    </h2>
                    <small
                        >ONU LOS · Major
                        <template v-if="selected.onu_name"
                            >· {{ selected.serial }}</template
                        ></small
                    >
                    <small v-if="selected.onu_description">{{
                        selected.onu_description
                    }}</small>
                </div>
                <span class="badge" :class="selected.state">{{
                    labels[selected.state]
                }}</span>
            </div>
            <dl>
                <div>
                    <dt>OLT · {{ t("Lokasi", "Site") }}</dt>
                    <dd>{{ selected.olt }} · {{ selected.site }}</dd>
                </div>
                <div>
                    <dt>Port PON · ONU ID</dt>
                    <dd>
                        {{ selected.slot }}/{{ selected.port }} ·
                        {{ selected.onu_index }}
                    </dd>
                </div>
                <div>
                    <dt>{{ t("LOS pertama", "First LOS") }}</dt>
                    <dd>{{ stamp(selected.first_seen) }} WIB</dd>
                </div>
                <div>
                    <dt>{{ t("Penanggung jawab", "Owner") }}</dt>
                    <dd>
                        {{
                            selected.owner ??
                            t("Belum ditugaskan", "Unassigned")
                        }}
                    </dd>
                </div>
                <div>
                    <dt>{{ t("Status ONU terakhir", "Last ONU state") }}</dt>
                    <dd v-if="selected.active_binding">
                        {{ states[selected.oper] }}
                        <span class="warn" v-if="stale(selected)"
                            >· {{ t("Data terlambat", "Stale data") }}</span
                        >
                    </dd>
                    <dd class="warn" v-else>
                        {{ t("Penempatan berakhir", "Binding ended") }}
                    </dd>
                </div>
                <div>
                    <dt>{{ t("Durasi LOS", "LOS duration") }}</dt>
                    <dd>{{ elapsed(selected) }}</dd>
                </div>
            </dl>
            <div v-if="muted(selected)" class="silenced warn">
                {{ t("Dibisukan sampai", "Silenced until") }}
                {{ stamp(selected.silenced_until!) }} WIB
            </div>
            <div class="jump">
                <Link
                    v-if="selected.active_binding"
                    :href="root + '/onus/' + selected.onu_id"
                    >{{ t("Detail ONU", "ONU details") }}</Link
                >
                <Link
                    v-if="selected.port_id"
                    :href="
                        root +
                        '/olts/' +
                        selected.olt_id +
                        '/ports/' +
                        selected.port_id +
                        '/onus'
                    "
                    >{{ t("Semua ONU di PON", "All ONUs on PON") }}</Link
                >
            </div>
            <div
                v-if="
                    selected.state !== 'resolved' && selected.permissions.length
                "
                class="controls"
            >
                <button
                    v-if="
                        selected.state === 'open' &&
                        selected.permissions.includes('alarm.ack')
                    "
                    class="primary"
                    :disabled="busy"
                    @click="act('ack')"
                >
                    <CheckCheck />{{ t("Tandai ditangani", "Acknowledge") }}
                </button>
                <button
                    v-if="
                        !selected.assigned_to_me &&
                        selected.permissions.includes('alarm.assign')
                    "
                    :disabled="busy"
                    @click="act('assign')"
                >
                    <UserPlus />{{ t("Tugaskan ke saya", "Assign to me") }}
                </button>
                <template v-if="selected.permissions.includes('alarm.silence')">
                    <button
                        v-if="muted(selected)"
                        :disabled="busy"
                        @click="act('unsilence')"
                    >
                        <BellRing />{{ t("Batalkan bisu", "Unsilence") }}
                    </button>
                    <button
                        v-else
                        :disabled="busy"
                        :aria-expanded="silencing"
                        @click="silencing = !silencing"
                    >
                        <BellOff />{{ t("Bisukan", "Silence") }}
                    </button>
                </template>
                <form
                    v-if="silencing && !muted(selected)"
                    @submit.prevent="act('silence')"
                >
                    <input
                        v-model="reason"
                        required
                        maxlength="250"
                        :placeholder="t('Alasan', 'Reason')"
                        :aria-label="t('Alasan', 'Reason')"
                    />
                    <select
                        v-model="duration"
                        :aria-label="t('Durasi', 'Duration')"
                    >
                        <option
                            v-for="n in [15, 30, 60, 120]"
                            :key="n"
                            :value="n"
                        >
                            {{ n }} {{ t("menit", "min") }}
                        </option>
                    </select>
                    <button class="primary" :disabled="busy || !reason.trim()">
                        {{ t("Simpan", "Save") }}
                    </button>
                </form>
            </div>
            <p v-if="error" role="alert">{{ error }}</p>
            <div class="panel-title">
                <h2><Clock3 />{{ t("Riwayat alarm", "Alarm timeline") }}</h2>
            </div>
            <div
                class="event"
                v-for="event in selected.timeline"
                :key="event.version"
            >
                <div>
                    <b>{{ actions[event.action] }}</b> ·
                    {{ event.actor ?? t("Sistem", "System")
                    }}<small v-if="event.note">{{ event.note }}</small>
                </div>
                <small>{{ stamp(event.occurred_at) }} WIB</small>
            </div>
        </section>
    </div>
</template>
<style scoped>
.alarm-bar,
.groups,
.lookup,
.controls,
.controls form,
.jump,
.detail-heading,
.event,
.incident,
.right small,
.empty {
    display: flex;
    align-items: center;
    gap: 10px;
}
.alarm-bar,
.controls,
.controls form,
.event,
.jump,
.empty {
    flex-wrap: wrap;
}
.alarm-bar {
    padding: 10px 14px;
    justify-content: space-between;
}
.alarm-bar > small {
    flex-basis: 100%;
}
.groups {
    gap: 4px;
    flex-wrap: wrap;
}
.groups button,
.return {
    border: 0;
    color: var(--muted);
    font-size: 13px;
    padding: 7px 10px;
}
.groups button[aria-pressed="true"] {
    color: var(--accent);
    background: var(--soft);
}
.groups span {
    font-variant-numeric: tabular-nums;
}
.lookup {
    flex: 1 1 245px;
    max-width: 370px;
    position: relative;
}
.lookup svg {
    position: absolute;
    left: 12px;
    color: var(--muted);
}
.queue-search {
    width: 100%;
    padding-left: 38px;
}
.empty {
    justify-content: center;
    padding: 48px 14px;
}
.incident-layout {
    display: grid;
    grid-template-columns: minmax(330px, 0.85fr) minmax(0, 1.35fr);
    gap: var(--card-gap);
    align-items: start;
}
.queue,
.incident-detail {
    scroll-margin-top: 84px;
    overflow-wrap: anywhere;
}
.queue {
    position: sticky;
    top: 84px;
}
.entries {
    max-height: max(330px, calc(100dvh - 329px));
    overflow: auto;
}
.incident {
    width: 100%;
    padding: 14px var(--inset);
    border: none;
    border-top: 1px solid var(--line);
    border-radius: 0;
    text-align: left;
    color: var(--text);
    justify-content: space-between;
}
.incident[aria-pressed="true"] {
    background: var(--soft);
    box-shadow: inset 3px 0 var(--accent);
}
.incident:focus-visible {
    outline-offset: -3px;
}
.incident > span:first-child,
.detail-heading > div {
    min-width: 0;
}
small,
dt {
    color: var(--muted);
    font-size: 13px;
    font-weight: 400;
}
small {
    display: block;
    margin-top: 3px;
}
.right {
    flex: none;
    align-self: flex-start;
}
.right small {
    justify-content: flex-end;
    gap: 5px;
    margin-top: 7px;
}
.badge {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font-size: 12px;
    font-weight: 600;
    white-space: nowrap;
    color: var(--amber);
}
.badge:before {
    content: "";
    width: 7px;
    height: 7px;
    background: currentColor;
    border-radius: 50%;
}
.badge.open {
    color: var(--red);
}
.badge.resolved {
    color: var(--green);
}
.detail-heading,
.event {
    justify-content: space-between;
}
.detail-heading {
    padding: var(--inset);
    border-bottom: 1px solid var(--line);
    align-items: flex-start;
}
.detail-heading h2 svg {
    flex: none;
}
dt,
dd {
    padding: 0;
    border: none;
}
dl {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 14px;
    padding: var(--inset);
}
dd {
    font-weight: 600;
    margin: 3px 0 0;
}
.jump,
.silenced {
    padding: 0 var(--inset) var(--inset);
    gap: 18px;
}
.jump a {
    font-size: 13px;
    font-weight: 600;
}
.controls {
    background: var(--bg);
    border-block: 1px solid var(--line);
    padding: 14px var(--inset);
    gap: 8px;
}
.controls form {
    width: 100%;
}
.controls input {
    flex: 1 1 140px;
}
.controls button {
    font-size: 13px;
}
.event {
    position: relative;
    padding: 0 var(--card-gap) 16px 38px;
    gap: 4px;
}
.event:before {
    position: absolute;
    left: 19px;
    top: 7px;
    content: "";
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: var(--accent);
}
.event:not(:last-child):after {
    position: absolute;
    left: 22px;
    top: 18px;
    bottom: -4px;
    content: "";
    border-left: 1px solid var(--border);
}
.return {
    display: none;
}
@media (max-width: 1099px) {
    .incident-layout {
        grid-template-columns: minmax(0, 1fr);
    }
    .queue {
        position: static;
    }
    .entries {
        max-height: 330px;
    }
    .return {
        display: flex;
        color: var(--accent);
        margin: 4px;
    }
    .lookup {
        max-width: none;
    }
}
@media (max-width: 760px) {
    .alarm-bar {
        padding: 10px;
    }
    .groups {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        width: 100%;
    }
    .groups button {
        justify-content: space-between;
    }
    .incident {
        padding: 12px;
        font-size: 13px;
    }
    .controls button {
        flex: auto;
    }
    .detail-heading {
        flex-wrap: wrap;
    }
    .jump a {
        min-height: 32px;
        display: inline-flex;
        align-items: center;
    }
}
@media (max-width: 480px) {
    dl {
        grid-template-columns: 1fr;
        gap: 10px;
    }
}
</style>
