<script setup lang="ts">
import { wibStamp } from "./time";
import { notify, confirmAction } from "./feedback";
import { ref, onUnmounted, watch } from "vue";
import { router } from "@inertiajs/vue3";
import { ShieldCheck, Activity, Pause, Play, ChevronDown } from "@lucide/vue";
export type LabAgent = {
    olt_id: string;
    name: string;
    paused: boolean;
    can_control: boolean;
    revision: number;
    sys_name: string | null;
    sys_object_id: string | null;
    uptime_ticks: number | null;
    observed_at: string | null;
    last_seen_at: string | null;
    last_error: string | null;
    state: string | null;
};
const p = defineProps<{
    agents: LabAgent[];
    en: boolean;
    root: string;
    now: number;
}>();
const pending = ref("");
const error = ref("");
const t = (id: string, en: string) => (p.en ? en : id);
function connected(a: LabAgent) {
    return a.last_seen_at && p.now - Date.parse(a.last_seen_at) < 90000;
}
function stamp(at: string | null) {
    return at ? wibStamp(at, p.en) : "—";
}
function uptime(ticks: number | null) {
    if (ticks === null) return "—";
    const seconds = Math.floor(ticks / 100);
    return [
        Math.floor(seconds / 3600),
        Math.floor(seconds / 60) % 60,
        seconds % 60,
    ]
        .map((n) => String(n).padStart(2, "0"))
        .join(":");
}
async function send(agent: LabAgent, action: "pause" | "resume" | "refresh") {
    if (pending.value) return;
    if (
        action === "pause" &&
        !(await confirmAction(
            t("Jeda pemantauan?", "Pause monitoring?"),
            t(
                "Polling otomatis akan berhenti untuk ",
                "Automatic polling will stop for ",
            ) +
                agent.name +
                ".",
            t("Jeda", "Pause"),
            p.en,
        ))
    )
        return;
    pending.value = agent.olt_id;
    error.value = "";
    router.post(
        p.root + "/lab/" + agent.olt_id,
        { action, revision: agent.revision, request_id: crypto.randomUUID() },
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () =>
                notify(
                    action === "pause"
                        ? t("Jadwal dijeda.", "Schedule paused.")
                        : action === "resume"
                          ? t("Jadwal dilanjutkan.", "Schedule resumed.")
                          : t("Uji SNMP diminta.", "SNMP test requested."),
                ),
            onError: () => {
                error.value = t(
                    "Jadwal telah berubah. Muat ulang untuk memeriksanya.",
                    "Schedule changed. Reload to review.",
                );
            },
            onFinish: () => {
                pending.value = "";
            },
        },
    );
}
let timer: ReturnType<typeof setInterval> | undefined;
watch(
    () => p.agents.some((a) => a.state !== null),
    (busy) => {
        clearInterval(timer);
        if (busy)
            timer = setInterval(() => {
                if (!document.hidden && !pending.value)
                    router.reload({
                        only: ["agents", "olts", "summary"],
                        showProgress: false,
                    });
            }, 5000);
    },
    { immediate: true },
);
onUnmounted(() => clearInterval(timer));
</script>
<template>
    <section class="panel agents">
        <div class="panel-title">
            <h2>
                <ShieldCheck />{{ t("Agen simulasi", "Simulation agents") }}
            </h2>
            <span>mTLS · SNMP v2c</span>
        </div>
        <p>
            {{
                t(
                    "Identitas dan waktu aktif dibaca dari Net-SNMP lokal. Data ONU berasal dari simulasi ZTE.",
                    "Identity and uptime come from local Net-SNMP. ONU data comes from the ZTE simulator.",
                )
            }}
        </p>
        <p v-if="error" role="alert" class="bad">{{ error }}</p>
        <article v-for="agent in agents" :key="agent.olt_id">
            <div class="agent-row">
                <div>
                    <b>{{ agent.name }}</b><small>{{
                        agent.sys_name ?? "—"
                    }}</small>
                </div>
                <div>
                    <span
                        class="state"
                        :class="connected(agent) ? 'online' : 'warn'"
                        ><i
                            :class="connected(agent) ? 'online' : 'dying_gasp'"
                        ></i
                        >{{
                            connected(agent)
                                ? t("Agen aktif", "Agent online")
                                : t("Agen terputus", "Agent offline")
                        }}</span
                    >
                    <small>{{
                        agent.paused
                            ? t("Jadwal dijeda", "Schedule paused")
                            : t("Setiap 60 detik", "Every 60 seconds")
                    }}</small>
                </div>
                <div v-if="agent.can_control" class="actions">
                    <button
                        @click="send(agent, agent.paused ? 'resume' : 'pause')"
                        :disabled="!!pending"
                    >
                        <component :is="agent.paused ? Play : Pause" />{{
                            agent.paused
                                ? t("Lanjutkan", "Resume")
                                : t("Jeda", "Pause")
                        }}
                    </button>
                    <button
                        class="primary"
                        @click="send(agent, 'refresh')"
                        :disabled="
                            !!pending || !!agent.state || !connected(agent)
                        "
                    >
                        <Activity />{{
                            agent.state
                                ? t("Memeriksa…", "Checking…")
                                : t("Uji SNMP", "Test SNMP")
                        }}
                    </button>
                </div>
            </div>
            <div v-if="agent.last_error" class="bad" role="status">
                {{ agent.last_error }} ·
                {{
                    t(
                        "Data terakhir dipertahankan",
                        "Last observation retained",
                    )
                }}
            </div>
            <details>
                <summary>
                    {{ t("Detail koneksi", "Connection details")
                    }}<ChevronDown />
                </summary>
                <dl>
                    <dt>sysObjectID</dt>
                    <dd>
                        <code>{{ agent.sys_object_id ?? "—" }}</code>
                    </dd>
                    <dt>
                        {{
                            t(
                                "Waktu aktif (jam:menit:detik)",
                                "Uptime (hh:mm:ss)",
                            )
                        }}
                    </dt>
                    <dd>{{ uptime(agent.uptime_ticks) }}</dd>
                    <dt>
                        {{ t("SNMP terakhir berhasil", "Last SNMP success") }}
                    </dt>
                    <dd>{{ stamp(agent.observed_at) }}</dd>
                    <dt>
                        {{ t("Kontak agen terakhir", "Last agent contact") }}
                    </dt>
                    <dd>{{ stamp(agent.last_seen_at) }}</dd>
                </dl>
            </details>
        </article>
    </section>
</template>
<style scoped>
.panel-title {
    flex-wrap: wrap;
    padding-bottom: 6px;
}
.panel-title span,
small {
    color: var(--muted);
}
.agents p {
    padding-top: 0;
}
article {
    border-top: 1px solid var(--line);
    padding: 16px var(--inset);
}
.agent-row {
    display: grid;
    grid-template-columns: 1fr 1fr auto;
    gap: 12px;
    align-items: center;
}
.actions,
summary {
    display: flex;
    gap: 8px;
    align-items: center;
}
summary {
    color: var(--accent);
    cursor: pointer;
    font-weight: 600;
    font-size: 13px;
    width: fit-content;
    padding: 10px 0;
}
details[open] summary svg {
    transform: rotate(180deg);
}
.actions button {
    font-size: 13px;
}
.actions button:disabled {
    background: var(--alt);
    color: var(--muted);
    border-color: var(--border);
    cursor: default;
}
@media (max-width: 850px) {
    .agent-row {
        grid-template-columns: 1fr 1fr;
        font-size: 13px;
    }
    .actions {
        grid-column: 1/-1;
        flex-wrap: wrap;
    }
    article,
    .agents p {
        padding-inline: 12px;
    }
    .actions button {
        padding-inline: 9px;
    }
}
</style>
