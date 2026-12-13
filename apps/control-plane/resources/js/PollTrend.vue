<script setup lang="ts">
import { formatWib } from "./time";
import { computed } from "vue";
import { Link } from "@inertiajs/vue3";
import { Activity } from "@lucide/vue";
import type { PollJob } from "./PollHistory.vue";
const p = defineProps<{ jobs: PollJob[]; en: boolean; root: string }>();
const bins = computed(() => {
    const groups = new Map<
        number,
        { ok: number; partial: number; fail: number }
    >();
    for (const job of p.jobs) {
        if (!job.finished_at || job.error_code === "PAUSED") continue;
        const at = Math.floor(Date.parse(job.finished_at) / 120000) * 120000;
        const bucket = groups.get(at) ?? { ok: 0, partial: 0, fail: 0 };
        if (job.state === "succeeded") bucket.ok++;
        if (job.state === "partial") bucket.partial++;
        if (job.state === "failed") bucket.fail++;
        groups.set(at, bucket);
    }
    if (!groups.size) return [];
    const last = Math.max(...groups.keys());
    const first = Math.max(last - 11 * 120000, Math.min(...groups.keys()));
    return Array.from({ length: (last - first) / 120000 + 1 }, (_, i) => {
        const at = first + i * 120000;
        return {
            label: formatWib(at, p.en, "clock"),
            ...(groups.get(at) ?? { ok: 0, partial: 0, fail: 0 }),
        };
    });
});
const peak = computed(() =>
    Math.max(1, ...bins.value.map((b) => b.ok + b.partial + b.fail)),
);
</script>
<template>
    <section class="panel trend">
        <div class="panel-title">
            <h2><Activity />{{ en ? "Polling trend" : "Tren polling" }}</h2>
            <Link :href="root + '/operations'">{{
                en ? "History" : "Riwayat"
            }}</Link>
        </div>
        <small
            >{{
                en
                    ? "Completed per 2 min · Last 50 jobs"
                    : "Selesai per 2 menit · 50 pekerjaan terakhir"
            }}
            · WIB</small
        >
        <div v-if="bins.length" class="plot">
            <div
                v-for="(b, i) in bins"
                :key="b.label"
                :title="
                    b.label +
                    ' WIB · ' +
                    b.ok +
                    ' ✓ / ' +
                    b.fail +
                    ' × / ' +
                    b.partial +
                    (en ? ' partial' : ' sebagian')
                "
            >
                <strong>{{ b.ok + b.partial + b.fail }}</strong>
                <i
                    class="failed"
                    :style="{ height: (80 * b.fail) / peak + '%' }"
                ></i
                ><i
                    class="partial"
                    :style="{ height: (80 * b.partial) / peak + '%' }"
                ></i
                ><i :style="{ height: (80 * b.ok) / peak + '%' }"></i>
                <small v-if="i % 3 === 0">{{ b.label }}</small>
            </div>
        </div>
        <p v-else>
            {{ en ? "Waiting for polling results" : "Menunggu hasil polling" }}
        </p>
        <div class="legend">
            <span
                ><i class="online"></i>{{ en ? "Succeeded" : "Berhasil" }}</span
            ><span v-if="bins.some((b) => b.partial)"
                ><i class="warn"></i>{{ en ? "Partial" : "Sebagian" }}</span
            ><span><i class="los"></i>{{ en ? "Failed" : "Gagal" }}</span>
        </div>
    </section>
</template>
<style scoped>
.trend > small {
    color: var(--muted);
    padding: 0 18px;
}
.plot {
    height: 112px;
    margin: 10px 18px 28px;
    display: flex;
    background: repeating-linear-gradient(
        to top,
        var(--line) 0 1px,
        transparent 1px 25%
    );
}
.plot > div {
    flex: 1;
    display: flex;
    flex-direction: column;
    justify-content: end;
    align-items: center;
    position: relative;
    font-size: 12px;
}
.plot > div:hover {
    background: var(--soft);
}
.plot i {
    background: linear-gradient(#34dcc2, #109a82);
    width: 55%;
    max-width: 32px;
    border-radius: 4px 4px 0 0;
}
.plot .partial {
    background: #df9b28;
}
.legend {
    flex-wrap: wrap;
}
.plot .failed {
    background: var(--red);
}
.plot small {
    position: absolute;
    top: 103%;
    color: var(--muted);
}
.legend {
    padding: 6px var(--inset) 14px;
    gap: 18px;
    font-size: 13px;
}
.legend i {
    margin-right: 6px;
}
</style>
