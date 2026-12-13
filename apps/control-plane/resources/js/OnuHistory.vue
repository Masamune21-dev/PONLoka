<script setup lang="ts">
import { formatWib } from "./time";
import { useRx } from "./rx";
const { rxLevel, limits } = useRx();
import RxBadge from "./RxBadge.vue";
import { computed, ref, watch } from "vue";
import { router } from "@inertiajs/vue3";
import {
    Activity,
    ArrowRight,
    History,
    ChevronLeft,
    ChevronRight,
} from "@lucide/vue";
type Point = {
    timestamp: string;
    value?: number | null;
    break_before?: boolean;
    min?: number | null;
    max?: number | null;
    avg?: number | null;
    sample_count?: number;
    valid_count?: number;
};
type Metrics = {
    from: string;
    to: string;
    effective_resolution: "raw" | "hourly" | "daily";
    sample_count: number;
    valid_count: number;
    coverage: number;
    min: number | null;
    max: number | null;
    avg: number | null;
    points: Point[];
};
export type HistoryData = {
    window: string;
    metrics: Metrics;
    events: {
        version: number;
        timestamp: string;
        previous: string;
        current: string;
        revision: number;
    }[];
    bindings: {
        id: string;
        olt: string;
        site: string;
        slot: number;
        port: number;
        onu_index: number;
        revision: number;
        started_at: string;
        ended_at: string | null;
    }[];
};
const p = defineProps<{
    data: HistoryData;
    en: boolean;
    states: Record<string, string>;
}>();
const t = (id: string, en: string) => (p.en ? en : id);
const m = computed(() => p.data.metrics);
const raw = computed(() => m.value.effective_resolution === "raw");
const at = ref<number | null>(null);
const page = ref(0);
const pages = computed(() => Math.ceil(m.value.points.length / 20));
const table = computed(() =>
    m.value.points
        .slice()
        .reverse()
        .slice(page.value * 20, page.value * 20 + 20),
);
watch(m, () => {
    at.value = null;
    page.value = Math.min(page.value, Math.max(0, pages.value - 1));
});
function change(e: Event) {
    const url = new URL(location.href);
    url.searchParams.set("window", (e.target as HTMLSelectElement).value);
    router.get(
        url.href,
        {},
        {
            preserveScroll: true,
            preserveState: true,
            only: ["history", "detail"],
        },
    );
    page.value = 0;
}
function stamp(timestamp: string, short = false) {
    return formatWib(
        timestamp,
        p.en,
        short ? (raw.value ? "clock" : "day") : "full",
    );
}

const value = (point: Point) => (raw.value ? point.value : point.avg);
const plot = computed(() => {
    const metric = m.value;
    const lo = Math.floor((metric.min ?? 0) - 0.5);
    const hi = Math.ceil((metric.max ?? 0) + 0.5);
    const from = Date.parse(metric.from),
        span = Date.parse(metric.to) - from;
    const y = (n: number) => ((hi - n) * 100) / (hi - lo);
    const points = metric.points.map((point) => {
        const v = value(point);
        const x = (100 * (Date.parse(point.timestamp) - from)) / span;
        return {
            x,
            y: v == null ? null : y(v),
            top: point.max == null ? null : y(point.max),
            bottom: point.min == null ? null : y(point.min),
            point,
        };
    });
    let path = "",
        extents = "";
    const dots = [];
    for (const [i, a] of points.entries()) {
        if (a.y === null) continue;
        const start = a.point.break_before || points[i - 1]?.y == null;
        path += (start ? "M" : "L") + a.x + " " + a.y + " ";
        if (
            points.length <= 100 ||
            start ||
            points[i + 1]?.y == null ||
            points[i + 1]?.point.break_before
        )
            dots.push(a);
        if (a.top != null && a.bottom != null)
            extents += "M" + a.x + " " + a.top + "V" + a.bottom + " ";
    }
    return { points, dots, path, extents, labels: [hi, (hi + lo) / 2, lo] };
});
const selected = computed(
    () => plot.value.points[at.value ?? plot.value.points.length - 1],
);
function inspect(e: PointerEvent) {
    const box = (e.currentTarget as HTMLElement).getBoundingClientRect();
    const x = (100 * (e.clientX - box.left)) / box.width;
    const points = plot.value.points;
    let best = 0;
    for (let i = 1; i < points.length; i++)
        if (Math.abs(points[i].x - x) < Math.abs(points[best].x - x)) best = i;
    at.value = best;
}
</script>
<template>
    <div class="history">
        <section id="optics" class="panel optics">
            <div class="panel-title">
                <h2>
                    <Activity />{{ t("Daya terima ONU", "ONU receive power") }}
                </h2>
                <select
                    :aria-label="t('Rentang waktu', 'Time range')"
                    :value="data.window"
                    @change="change"
                >
                    <option
                        v-for="[key, label] in [
                            ['15m', t('15 menit', '15 minutes')],
                            ['1h', t('1 jam', '1 hour')],
                            ['24h', t('24 jam', '24 hours')],
                            ['7d', t('7 hari', '7 days')],
                            ['30d', t('30 hari', '30 days')],
                            ['365d', t('365 hari', '365 days')],
                        ]"
                        :key="key"
                        :value="key"
                    >
                        {{ label }}
                    </option>
                </select>
            </div>
            <div class="caption">
                RX · dBm ·
                {{
                    raw
                        ? t("Sampel asli", "Raw samples")
                        : m.effective_resolution === "hourly"
                          ? t("Rata-rata per jam", "Hourly averages")
                          : t("Rata-rata harian", "Daily averages")
                }}
                · WIB · {{ t("Cakupan polling", "Poll coverage") }}
                {{
                    new Intl.NumberFormat(en ? "en" : "id", {
                        style: "percent",
                        maximumFractionDigits: 2,
                    }).format(m.coverage)
                }}
            </div>
            <div class="caption zones">
                <span data-level="good"
                    >{{ t("Baik", "Healthy") }} &gt; {{ limits[1] }}
                    {{ t("dan", "and") }} &lt; {{ limits[2] }}</span
                ><span data-level="warning"
                    >{{ t("Waspada", "Warning") }} {{ limits[0] }}…{{
                        limits[1]
                    }}
                    / {{ limits[2] }}…{{ limits[3] }}</span
                ><span data-level="critical"
                    >{{ t("Kritis", "Critical") }} ≤ {{ limits[0] }} / ≥
                    {{ limits[3] }} dBm</span
                >
            </div>
            <div class="stats">
                <div>
                    Min<b><RxBadge :value="m.min" :en="en" /></b>
                </div>
                <div>
                    {{ t("Rata-rata", "Mean")
                    }}<b><RxBadge :value="m.avg" :en="en" /></b>
                </div>
                <div>
                    Max<b><RxBadge :value="m.max" :en="en" /></b>
                </div>
                <div>
                    {{ t("RX valid", "Valid RX")
                    }}<b>{{ m.valid_count }} / {{ m.sample_count }}</b>
                </div>
            </div>
            <template v-if="m.valid_count">
                <div
                    class="plot"
                    @pointermove="inspect"
                    @pointerdown="inspect"
                    @pointerleave="at = null"
                >
                    <div
                        v-for="(n, i) in plot.labels"
                        :key="i"
                        class="tick"
                        :style="{ top: i * 50 + '%' }"
                    >
                        <span>{{ n }}</span>
                    </div>
                    <svg
                        viewBox="0 0 100 100"
                        preserveAspectRatio="none"
                        role="img"
                        :aria-label="
                            t(
                                'Daya RX sepanjang waktu. Nilai tersedia di tabel.',
                                'RX over time. Values available in the table.',
                            )
                        "
                    >
                        <path
                            :d="plot.extents"
                            stroke-width="4"
                            class="spread"
                        />
                        <path :d="plot.path" stroke-width="2" />
                    </svg>
                    <i
                        v-for="(dot, i) in plot.dots"
                        :key="i"
                        :data-level="rxLevel(value(dot.point))"
                        :style="{ left: dot.x + '%', top: dot.y + '%' }"
                    ></i>
                    <div
                        v-if="selected"
                        class="hair"
                        :style="{ left: selected.x + '%' }"
                    ></div>
                </div>
                <div class="axis">
                    <span>{{ stamp(m.from, true) }}</span><span>{{
                        stamp(m.to, true)
                    }}</span>
                </div>
                <div v-if="selected" class="reading">
                    <time>{{ stamp(selected.point.timestamp) }} WIB</time
                    ><RxBadge
                        :value="value(selected.point)"
                        :en="en"
                        expanded
                    />
                </div>
                <div class="caption" v-if="!raw">
                    {{
                        t(
                            "Garis menunjukkan rata-rata. Batang menunjukkan rentang min–max.",
                            "Line shows mean. Bars show min–max.",
                        )
                    }}
                </div>
            </template>
            <p v-else>
                {{
                    m.sample_count
                        ? t(
                              "Pengamatan tersimpan tanpa nilai RX.",
                              "Observations recorded without RX readings.",
                          )
                        : t(
                              "Belum ada pengamatan pada rentang ini.",
                              "No observations in this range.",
                          )
                }}
            </p>
            <details v-if="m.sample_count">
                <summary>
                    {{ t("Tabel pengamatan", "Observation table") }}
                </summary>
                <table>
                    <thead>
                        <tr>
                            <th>WIB</th>
                            <th class="num">
                                {{
                                    raw
                                        ? "RX (dBm)"
                                        : t(
                                              "Min / rata-rata / max",
                                              "Min / mean / max",
                                          )
                                }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(row, i) in table" :key="i">
                            <td>{{ stamp(row.timestamp) }}</td>
                            <td class="num">
                                <RxBadge
                                    v-if="raw"
                                    :value="row.value"
                                    :en="en"
                                /><template v-else
                                    ><RxBadge
                                        v-for="(v, index) in [
                                            row.min,
                                            row.avg,
                                            row.max,
                                        ]"
                                        :key="index"
                                        :value="v"
                                        :en="en"
                                /></template>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <div class="paging" v-if="pages > 1">
                    <button
                        :disabled="page === 0"
                        @click="page--"
                        :aria-label="t('Sebelumnya', 'Previous')"
                    >
                        <ChevronLeft /></button
                    >{{ page + 1 }} / {{ pages
                    }}<button
                        :disabled="page + 1 >= pages"
                        @click="page++"
                        :aria-label="t('Berikutnya', 'Next')"
                    >
                        <ChevronRight />
                    </button>
                </div>
            </details>
        </section>
        <section class="panel">
            <div class="panel-title">
                <h2>
                    <History />{{ t("Perubahan status", "Status changes") }}
                </h2>
            </div>
            <p v-if="!data.events.length">
                {{
                    t(
                        "Belum ada perubahan status yang tercatat.",
                        "No recorded status changes.",
                    )
                }}
            </p>
            <div
                class="entry"
                v-for="event in data.events"
                :key="event.version"
            >
                <div>
                    <span :class="event.previous">{{
                        states[event.previous]
                    }}</span><ArrowRight /><b :class="event.current">{{
                        states[event.current]
                    }}</b>
                </div>
                <small
                    >{{ stamp(event.timestamp) }} WIB ·
                    {{ t("Revisi", "Revision") }} {{ event.revision }}</small
                >
            </div>
        </section>
        <section class="panel">
            <div class="panel-title">
                <h2>{{ t("Riwayat penempatan", "Binding history") }}</h2>
            </div>
            <div v-for="b in data.bindings" :key="b.id" class="entry">
                <b>{{ b.olt }} · {{ b.slot }}/{{ b.port }}/{{ b.onu_index }}</b>
                <small
                    >{{ b.site }} · {{ t("Revisi", "Revision") }}
                    {{ b.revision }}</small
                >
                <small
                    >{{ stamp(b.started_at) }} WIB –
                    {{
                        b.ended_at
                            ? stamp(b.ended_at) + " WIB"
                            : t("Sekarang", "Present")
                    }}</small
                >
            </div>
        </section>
    </div>
</template>
<style scoped>
.zones {
    display: flex;
    gap: 5px 14px;
    flex-wrap: wrap;
    font-size: 12px;
}
.num .rx-badge {
    margin: 2px;
}
.history {
    display: contents;
}
.panel-title {
    flex-wrap: wrap;
}
.caption,
.stats,
.axis,
.entry small {
    color: var(--muted);
    font-size: 13px;
}
.caption {
    padding: 0 22px 12px;
}
.stats {
    display: flex;
    gap: 24px;
    padding: 0 22px 14px;
    flex-wrap: wrap;
}
.stats b {
    display: block;
    color: var(--text);
    font-size: 18px;
}
.plot {
    position: relative;
    margin: 12px 30px 8px 70px;
    height: 150px;
    cursor: crosshair;
    touch-action: pan-y;
}
.plot svg {
    position: absolute;
    width: 100%;
    height: 100%;
    overflow: visible;
    stroke: var(--accent);
    fill: none;
}
.plot path {
    vector-effect: non-scaling-stroke;
}
.spread {
    stroke: var(--teal);
}
.plot i {
    position: absolute;
    width: 6px;
    height: 6px;
    transform: translate(-50%, -50%);
    border-radius: 50%;
    background: currentColor;
}
.tick {
    position: absolute;
    width: 100%;
    border-top: 1px dashed var(--border);
}
.tick span {
    position: absolute;
    right: calc(100% + 10px);
    transform: translateY(-50%);
    font-size: 12px;
    color: var(--muted);
}
.hair {
    height: 100%;
    position: absolute;
    border-left: 1px dotted var(--muted);
}
.axis,
.reading,
.paging,
.entry div {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
}
.axis {
    justify-content: space-between;
    margin: 12px 24px 8px 58px;
}
.reading {
    margin: 12px 22px 18px;
    padding: 10px 12px;
    background: var(--soft);
    border-radius: 6px;
    justify-content: space-between;
}
.entry,
summary {
    border-top: 1px solid var(--line);
    padding: 12px 22px;
}
summary {
    color: var(--accent);
    font-weight: 600;
    cursor: pointer;
}
.paging {
    justify-content: center;
    padding: 12px;
}
.panel p {
    padding-top: 4px;
}
@media (max-width: 760px) {
    .entry,
    .caption,
    .stats,
    summary {
        padding-inline: 14px;
    }
    .stats {
        gap: 12px 18px;
    }
    .stats b {
        font-size: 15px;
    }
    .reading {
        margin: 12px;
        font-size: 13px;
    }
    .plot {
        margin-inline: 52px 23px;
    }
}
</style>
