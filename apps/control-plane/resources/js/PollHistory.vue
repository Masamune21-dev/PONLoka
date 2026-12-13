<script setup lang="ts">
import { formatWib } from "./time";
import { computed, ref } from "vue";
import {
    PauseCircle,
    CheckCircle2,
    Clock3,
    CircleAlert,
    LoaderCircle,
    ChevronRight,
} from "@lucide/vue";
export type PollJob = {
    id: string;
    olt: string;
    site: string;
    state: "queued" | "leased" | "succeeded" | "failed" | "partial";
    queued_at: string;
    finished_at: string | null;
    observations: number | null;
    error_code: string | null;
    attempts: number;
};
const p = defineProps<{ jobs: PollJob[]; en: boolean }>();
const filter = ref("");
const state = ref("");
const labels = computed(() => ({
    queued: p.en ? "Queued" : "Menunggu",
    leased: p.en ? "Running" : "Berjalan",
    succeeded: p.en ? "Succeeded" : "Berhasil",
    partial: p.en ? "Partial" : "Sebagian",
    paused: p.en ? "Cancelled" : "Dibatalkan",
    failed: p.en ? "Failed" : "Gagal",
}));
const icons = {
    queued: Clock3,
    leased: LoaderCircle,
    succeeded: CheckCircle2,
    partial: CircleAlert,
    paused: PauseCircle,
    failed: CircleAlert,
};
const options = computed(() => [
    ...new Set([
        ...p.jobs.map((j) => j.olt),
        ...(filter.value ? [filter.value] : []),
    ]),
]);
const scopedJobs = computed(() =>
    (filter.value ? p.jobs.filter((j) => j.olt === filter.value) : p.jobs).map(
        (job) =>
            job.error_code === "PAUSED"
                ? { ...job, state: "paused" as const }
                : job,
    ),
);
const statuses = computed(() => [
    { key: "", label: p.en ? "All" : "Semua", count: scopedJobs.value.length },
    ...Object.entries(labels.value).map(([key, label]) => ({
        key,
        label,
        count: scopedJobs.value.filter((j) => j.state === key).length,
    })),
]);
const visible = computed(() =>
    state.value
        ? scopedJobs.value.filter((j) => j.state === state.value)
        : scopedJobs.value,
);
const stamp = (s: string) => formatWib(s, p.en, "compact");
</script>
<template>
    <section class="panel poll-history">
        <div class="panel-title">
            <div>
                <h2>{{ en ? "Status checks" : "Pemeriksaan status" }}</h2>
                <small>{{
                    en ? "Last 50 jobs · WIB" : "50 pekerjaan terakhir · WIB"
                }}</small>
            </div>
        </div>
        <div class="poll-filters">
            <select v-model="filter" aria-label="OLT">
                <option value="">{{ en ? "All OLTs" : "Semua OLT" }}</option>
                <option v-for="name in options" :key="name">{{ name }}</option>
            </select>
            <div class="job-states" role="group" aria-label="Status">
                <button
                    v-for="item in statuses"
                    :key="item.key"
                    :aria-pressed="state === item.key"
                    @click="state = item.key"
                >
                    {{ item.label }} <span>{{ item.count }}</span>
                </button>
            </div>
            <select v-model="state" class="status-select" aria-label="Status">
                <option
                    v-for="item in statuses"
                    :key="item.key"
                    :value="item.key"
                >
                    {{
                        item.key
                            ? item.label
                            : en
                              ? "All statuses"
                              : "Semua status"
                    }}
                    ({{ item.count }})
                </option>
            </select>
        </div>
        <div class="poll-row poll-label wide">
            <span>OLT</span><span>{{ en ? "Queued at" : "Masuk antrean" }}</span
            ><span>Status</span><span>ONU</span
            ><span>{{ en ? "Attempts" : "Percobaan" }}</span>
        </div>
        <details v-for="job in visible" :key="job.id">
            <summary class="poll-row">
                <div>
                    <b>{{ job.olt }}</b><small>{{ job.site }}</small
                    ><small class="compact">{{ stamp(job.queued_at) }}</small>
                </div>
                <time class="wide" :datetime="job.queued_at">{{
                    stamp(job.queued_at)
                }}</time>
                <div>
                    <span
                        class="state"
                        :class="{
                            online: job.state === 'succeeded',
                            bad: job.state === 'failed',
                            warn:
                                job.state === 'queued' ||
                                job.state === 'partial',
                        }"
                        ><component :is="icons[job.state]" />{{
                            labels[job.state]
                        }}</span
                    ><small class="compact"
                        >{{ job.observations ?? "—" }} ONU</small
                    >
                </div>
                <span class="wide">{{ job.observations ?? "—" }}</span><span
                    class="wide"
                    >{{ job.attempts }}</span
                ><ChevronRight class="caret" />
            </summary>
            <dl>
                <dt>{{ en ? "Job ID" : "ID pekerjaan" }}</dt>
                <dd>
                    <code>{{ job.id }}</code>
                </dd>
                <dt>{{ en ? "Finished" : "Selesai" }}</dt>
                <dd>
                    {{
                        job.finished_at ? stamp(job.finished_at) + " WIB" : "—"
                    }}
                </dd>
                <dt>{{ en ? "Attempts" : "Percobaan" }}</dt>
                <dd>{{ job.attempts }}</dd>
                <template v-if="job.error_code === 'DUPLICATE_SERIAL'">
                    <dt>{{ en ? "Warning" : "Peringatan" }}</dt>
                    <dd class="warn">
                        {{
                            en ? "Duplicate ONU serial" : "Nomor seri ONU ganda"
                        }}
                    </dd>
                </template>
                <template v-else-if="job.error_code && job.state !== 'paused'"
                    ><dt>{{ en ? "Error code" : "Kode kesalahan" }}</dt>
                    <dd class="bad">{{ job.error_code }}</dd></template
                >
            </dl>
        </details>
        <p v-if="!visible.length">
            {{
                en
                    ? "No polling records in this selection."
                    : "Belum ada riwayat polling untuk pilihan ini."
            }}
        </p>
    </section>
</template>
<style scoped>
.poll-history small {
    color: var(--muted);
}
.poll-history {
    container-type: inline-size;
}
.poll-filters {
    display: grid;
    grid-template-columns: minmax(0, 240px) auto;
    justify-content: space-between;
    gap: 12px;
    padding: 0 18px 16px;
}
.poll-filters select {
    width: 100%;
    text-overflow: ellipsis;
    cursor: pointer;
}
.job-states {
    display: flex;
    gap: 6px;
}
.job-states button {
    padding: 6px 10px;
    border-color: var(--border);
    font-size: 13px;
    white-space: nowrap;
}
.job-states span {
    min-width: 21px;
    padding: 1px 5px;
    border-radius: 6px;
    font-size: 12px;
    font-variant-numeric: tabular-nums;
    background: var(--alt);
    color: var(--muted);
}
.job-states button[aria-pressed="true"] {
    background: var(--soft);
    border-color: var(--accent);
    color: var(--accent);
}
.job-states button[aria-pressed="true"] span {
    background: var(--paper);
    color: inherit;
}
.status-select {
    display: none;
}
@container (max-width: 940px) {
    .poll-filters {
        grid-template-columns: minmax(0, 240px) minmax(0, 200px);
        justify-content: start;
    }
    .job-states {
        display: none;
    }
    .status-select {
        display: block;
    }
}
@container (max-width: 500px) {
    .poll-filters {
        padding: 0 14px 14px;
        gap: 8px;
        grid-template-columns: 1fr 1fr;
    }
    .poll-filters select {
        font-size: 13px;
        padding-inline: 7px;
    }
}
@container (max-width: 365px) {
    .poll-filters {
        grid-template-columns: 1fr;
    }
}
.poll-row {
    display: grid;
    align-items: center;
    grid-template-columns: 1.4fr 1.2fr 1fr 0.55fr 0.7fr 18px;
    gap: 12px;
    border-top: 1px solid var(--line);
    padding: 12px 22px;
}
.poll-label {
    font-weight: 600;
    color: var(--muted);
    font-size: 13px;
    background: var(--alt);
}
summary {
    list-style: none;
    cursor: pointer;
}
summary:hover,
details[open] summary {
    background: var(--soft);
}
summary:focus-visible {
    outline-offset: -3px;
}
details[open] .caret {
    transform: rotate(90deg);
}
dl {
    background: var(--bg);
}
.state {
    font-weight: 600;
}
@media (max-width: 760px) {
    .poll-label {
        display: none;
    }
    .panel-title {
        align-items: flex-start;
        flex-direction: column;
    }
    .poll-row {
        grid-template-columns: 1fr auto 16px;
        gap: 8px;
        font-size: 13px;
        padding: 12px;
    }
}
</style>
