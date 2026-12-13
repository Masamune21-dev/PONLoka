<script setup lang="ts">
import { computed, ref, watch, onMounted, onUnmounted, useId } from "vue";
import axios from "axios";
import {
    ChartNoAxesCombined,
    ArrowDown,
    ArrowUp,
    RefreshCw,
} from "@lucide/vue";
import { formatWib, wibStamp } from "./time";

type Series = "down_mbps" | "up_mbps";
type Sample = { sampled_at: number; interval_seconds: number } & Record<
    Series,
    number | null
>;
type History = {
    from: number;
    to: number;
    interval: number;
    samples: Sample[];
};
const p = defineProps<{
    url: string;
    port: string;
    name: string;
    en: boolean;
    refresh?: string | null;
}>();
const t = (id: string, en: string) => (p.en ? en : id);
const ranges = computed(
    () =>
        [
            [15, t("15 menit", "15 min")],
            [60, t("1 jam", "1 hr")],
            [360, t("6 jam", "6 hr")],
            [1440, t("24 jam", "24 hr")],
        ] as const,
);
const minutes = ref(60),
    history = ref<History>(),
    error = ref(false),
    busy = ref(false);
const plot = ref<HTMLDivElement>(),
    width = ref(700),
    height = ref(206),
    cursor = ref<number | null>(null);
const id = useId();
let observer: ResizeObserver | undefined, request: AbortController | undefined;
let refreshTimer: number | undefined;
async function load(reset = false) {
    window.clearTimeout(refreshTimer);
    request?.abort();
    const controller = (request = new AbortController());
    if (reset) {
        history.value = undefined;
        cursor.value = null;
    }
    busy.value = true;
    error.value = false;
    try {
        const { data } = await axios.get<History>(p.url + "/traffic", {
            params: { interface: p.port, minutes: minutes.value },
            signal: controller.signal,
        });
        if (!controller.signal.aborted) history.value = data;
    } catch {
        if (!controller.signal.aborted) error.value = true;
    } finally {
        if (!controller.signal.aborted) {
            busy.value = false;
            // Advance the visible window even when polling is paused.
            refreshTimer = window.setTimeout(refreshIfVisible, 90000);
        }
    }
}
watch(
    () => [p.url, p.port, minutes.value],
    () => load(true),
    { immediate: true },
);
watch(
    () => p.refresh,
    () => {
        if (!busy.value) load();
    },
);
function refreshIfVisible() {
    if (!document.hidden && !busy.value) load();
}
onMounted(() => {
    document.addEventListener("visibilitychange", refreshIfVisible);
    observer = new ResizeObserver(([entry]) => {
        width.value = Math.max(1, Math.round(entry.contentRect.width));
        height.value = Math.max(1, Math.round(entry.contentRect.height));
    });
    if (plot.value) observer.observe(plot.value);
});
onUnmounted(() => {
    window.clearTimeout(refreshTimer);
    document.removeEventListener("visibilitychange", refreshIfVisible);
    observer?.disconnect();
    request?.abort();
});
const series: Series[] = ["down_mbps", "up_mbps"];
const visible = ref<Series[]>([...series]);
function toggle(key: Series) {
    visible.value = visible.value.includes(key)
        ? visible.value.length === 1
            ? [...series]
            : visible.value.filter((k) => k !== key)
        : [...series];
}
const samples = computed(() => history.value?.samples ?? []);
const latest = computed(() => samples.value.at(-1));
const stale = computed(
    () =>
        history.value &&
        latest.value &&
        history.value.to - latest.value.sampled_at > history.value.interval * 2,
);
const stats = computed(() =>
    series.map((key) => {
        const values = samples.value.flatMap((row) =>
            row[key] === null ? [] : [row[key]],
        );
        return {
            key,
            label:
                key === "down_mbps"
                    ? t("Unduh", "Download")
                    : t("Unggah", "Upload"),
            peak: values.length ? Math.max(...values) : null,
        };
    }),
);
const hasData = computed(() =>
    stats.value.some((s) => visible.value.includes(s.key) && s.peak !== null),
);
const ceiling = computed(() => {
    const peak = Math.max(
        0.01,
        ...stats.value
            .filter((s) => visible.value.includes(s.key))
            .map((s) => s.peak ?? 0),
    );
    const unit = 10 ** Math.floor(Math.log10(peak));
    return (
        ([1, 1.2, 1.6, 2, 2.4, 3, 4, 5, 6, 8, 10, 12].find(
            (v) => v * unit >= peak * 1.05,
        ) ?? 12) * unit
    );
});
const number = computed(
    () =>
        new Intl.NumberFormat(p.en ? "en-US" : "id-ID", {
            maximumFractionDigits: 3,
        }),
);
const rate = (n: number | null | undefined) =>
    n == null ? "—" : number.value.format(n);
const x = (time: number) =>
    history.value
        ? (width.value * (time - history.value.from)) /
          (history.value.to - history.value.from)
        : 0;
const y = (n: number) => height.value * (1 - n / ceiling.value);
const ticks = computed(() => {
    const parts = width.value < 235 ? 2 : width.value < 410 ? 3 : 6;
    return Array.from({ length: parts + 1 }, (_, i) => ({
        pos: i / parts,
        time: formatWib(
            ((history.value?.from ?? 0) + (minutes.value * 60 * i) / parts) *
                1000,
            p.en,
            "clock",
        ),
    }));
});
const lines = computed(() =>
    visible.value.map((key) => {
        const segments: { x: number; y: number }[][] = [];
        let prev: Sample | undefined;
        for (const point of samples.value) {
            const value = point[key];
            if (value === null) {
                prev = undefined;
                continue;
            }
            if (
                !prev ||
                point.sampled_at - prev.sampled_at >
                    point.interval_seconds * 1.5
            )
                segments.push([]);
            segments[segments.length - 1].push({
                x: x(point.sampled_at),
                y: y(value),
            });
            prev = point;
        }
        return {
            key,
            segments: segments.map((points) => {
                const start = points[0],
                    end = points[points.length - 1];
                const path =
                    "M" +
                    points
                        .map((pt) => pt.x.toFixed(2) + "," + pt.y.toFixed(2))
                        .join(" L");
                return {
                    path,
                    fill: path + " V" + height.value + " H" + start.x + " Z",
                    end,
                    single: points.length === 1,
                };
            }),
        };
    }),
);
const focusIndex = computed(() =>
    cursor.value === null
        ? -1
        : samples.value.findIndex((s) => s.sampled_at === cursor.value),
);
const focus = computed(() => samples.value[focusIndex.value]);
function hover(e: PointerEvent) {
    if (!plot.value || !history.value || !samples.value.length) return;
    const offset = e.clientX - plot.value.getBoundingClientRect().left;
    const near = samples.value.reduce((a, b) =>
        Math.abs(x(a.sampled_at) - offset) < Math.abs(x(b.sampled_at) - offset)
            ? a
            : b,
    );
    cursor.value = near.sampled_at;
}
function step(by: number) {
    const last = samples.value.length - 1;
    cursor.value =
        samples.value[
            focusIndex.value < 0
                ? last
                : Math.min(last, Math.max(0, focusIndex.value + by))
        ]?.sampled_at ?? null;
}
</script>
<template>
    <div
        class="panel traffic-chart"
        :class="{ summary: !!$slots.selector }"
        :aria-busy="busy"
    >
        <div class="panel-title">
            <h2>
                <ChartNoAxesCombined />{{ t("Trafik", "Traffic")
                }}<template v-if="!$slots.selector"> · {{ name }}</template>
                <template v-else> PON</template>
            </h2>
            <div
                class="period"
                role="group"
                :aria-label="t('Rentang waktu', 'Time range')"
            >
                <button
                    type="button"
                    v-for="[value, label] in ranges"
                    :key="value"
                    :aria-pressed="minutes === value"
                    @click="minutes = value"
                >
                    {{ label }}
                </button>
            </div>
        </div>
        <div class="content">
            <slot name="selector" />
            <div class="readings">
                <button
                    type="button"
                    v-for="s in stats"
                    :key="s.key"
                    :class="s.key"
                    :aria-pressed="visible.includes(s.key)"
                    @click="toggle(s.key)"
                >
                    <span
                        ><component
                            :is="s.key === 'down_mbps' ? ArrowDown : ArrowUp"
                        />{{ s.label }}</span
                    >
                    <b>{{ rate(latest?.[s.key]) }} <small>Mbps</small></b>
                    <small
                        >{{ t("Puncak", "Peak") }}
                        {{ rate(s.peak) }} Mbps</small
                    >
                </button>
            </div>
            <div class="graph" v-show="hasData">
                <div
                    class="plot"
                    ref="plot"
                    tabindex="0"
                    role="group"
                    :aria-label="
                        t(
                            'Trafik dalam Mbps. Gunakan panah kiri dan kanan untuk membaca sampel.',
                            'Traffic in Mbps. Use left and right arrows to inspect samples.',
                        )
                    "
                    @pointermove="hover"
                    @pointerdown="hover"
                    @pointerleave="
                        $event.pointerType !== 'touch' && (cursor = null)
                    "
                    @blur="cursor = null"
                    @keydown.left.prevent="step(-1)"
                    @keydown.right.prevent="step(1)"
                    @keydown.esc="cursor = null"
                >
                    <div
                        class="gridline"
                        v-for="i in [0, 1, 2, 3, 4]"
                        :key="i"
                        :style="{ top: i * 25 + '%' }"
                    >
                        <span>{{ rate((ceiling * (4 - i)) / 4) }}</span>
                    </div>
                    <svg
                        class="canvas"
                        :viewBox="'0 0 ' + width + ' ' + height"
                        preserveAspectRatio="none"
                        aria-hidden="true"
                    >
                        <g
                            v-for="line in lines"
                            :key="line.key"
                            :class="line.key"
                        >
                            <defs>
                                <linearGradient
                                    :id="id + line.key"
                                    x1="0"
                                    y1="0"
                                    x2="0"
                                    y2="1"
                                >
                                    <stop
                                        stop-color="currentColor"
                                        stop-opacity=".16"
                                    />
                                    <stop
                                        offset="1"
                                        stop-color="currentColor"
                                        stop-opacity=".015"
                                    />
                                </linearGradient>
                            </defs>
                            <g v-for="(seg, i) in line.segments" :key="i">
                                <path
                                    :d="seg.fill"
                                    :fill="'url(#' + id + line.key + ')'"
                                />
                                <path
                                    :d="seg.path"
                                    fill="none"
                                    stroke="currentColor"
                                    stroke-width="2"
                                    stroke-linejoin="round"
                                />
                                <circle
                                    v-if="
                                        seg.single ||
                                        i === line.segments.length - 1
                                    "
                                    :cx="seg.end.x"
                                    :cy="seg.end.y"
                                    r="3"
                                    fill="currentColor"
                                />
                            </g>
                        </g>
                        <g v-if="focus">
                            <line
                                :x1="x(focus.sampled_at)"
                                :x2="x(focus.sampled_at)"
                                y1="0"
                                :y2="height"
                                stroke="var(--muted)"
                                stroke-dasharray="3 3"
                            />
                            <template v-for="k in visible" :key="k">
                                <circle
                                    v-if="focus[k] !== null"
                                    :class="k"
                                    :cx="x(focus.sampled_at)"
                                    :cy="y(focus[k]!)"
                                    r="4"
                                    fill="currentColor"
                                    stroke="var(--paper)"
                                />
                            </template>
                        </g>
                    </svg>
                    <div
                        v-if="focus"
                        role="status"
                        class="tip"
                        :style="{
                            left:
                                Math.max(
                                    0,
                                    Math.min(
                                        width - 198,
                                        x(focus.sampled_at) +
                                            (x(focus.sampled_at) > width / 2
                                                ? -210
                                                : 12),
                                    ),
                                ) + 'px',
                        }"
                    >
                        {{ wibStamp(focus.sampled_at * 1000, en) }}
                        <div v-for="s in stats" :key="s.key" :class="s.key">
                            {{ s.label }} <b>{{ rate(focus[s.key]) }} Mbps</b>
                        </div>
                    </div>
                    <div class="times">
                        <span
                            v-for="tick in ticks"
                            :key="tick.pos"
                            :style="{ left: tick.pos * 100 + '%' }"
                            >{{ tick.time }}</span
                        >
                    </div>
                </div>
            </div>
            <div class="message" v-if="error" role="alert">
                {{
                    t(
                        "Gagal memuat riwayat trafik.",
                        "Could not load traffic history.",
                    )
                }}
                <button type="button" @click="load()">
                    <RefreshCw />{{ t("Coba lagi", "Retry") }}
                </button>
            </div>
            <div class="message" v-else-if="!hasData" role="status">
                {{
                    busy
                        ? t("Memuat trafik…", "Loading traffic…")
                        : t(
                              "Belum ada data trafik untuk rentang ini. Kecepatan dihitung dari dua pembacaan SNMP berurutan.",
                              "No traffic data in this window. Rates require two consecutive SNMP readings.",
                          )
                }}
            </div>
            <div class="caption" v-if="latest">
                <span :class="{ warn: stale }"
                    >{{
                        stale
                            ? t("Data terlambat", "Stale data")
                            : t("Sampel terakhir", "Latest sample")
                    }}
                    · {{ wibStamp(latest.sampled_at * 1000, en) }}</span
                ><span v-if="hasData">{{
                    t(
                        "Pilih arah untuk menyaring grafik",
                        "Select a direction to filter the chart",
                    )
                }}</span>
            </div>
        </div>
    </div>
</template>
<style scoped>
.traffic-chart {
    scroll-margin-top: 90px;
}
.period,
.readings,
.caption,
.message {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px;
}
.period {
    background: var(--bg);
    padding: 3px;
    border: 1px solid var(--line);
    border-radius: var(--control-radius);
    gap: 2px;
}
.period button,
.readings button {
    border: 1px solid transparent;
    background: transparent;
    min-height: 32px;
    color: var(--muted);
    font-size: 13px;
    padding: 5px 11px;
}
.period button[aria-pressed="true"] {
    background: var(--paper);
    color: var(--accent);
    border-color: var(--line);
}
.period button:hover,
.readings button:hover {
    background: var(--soft);
}
.content {
    padding: 0 var(--inset) 14px;
}
.readings {
    gap: var(--card-gap);
}
.readings button {
    padding: 4px 0;
    display: grid;
    grid-template-columns: auto auto;
    gap: 2px 12px;
    justify-content: start;
    text-align: left;
}
.readings button > small {
    grid-column: 1/-1;
}
.readings b small {
    display: inline;
    font-size: 12px;
}
.readings {
    gap: clamp(22px, 5vw, 68px);
}
.summary .panel-title {
    padding-bottom: 12px;
}
.summary .caption span:last-child {
    display: none;
}
.summary .message {
    min-height: 150px;
    max-width: 48ch;
}
.readings button[aria-pressed="false"] {
    opacity: 0.64;
}
.readings button[aria-pressed="false"] span {
    text-decoration: line-through;
}
.readings span {
    display: flex;
    align-items: center;
    gap: 4px;
    color: var(--series);
}
.readings b {
    font-size: 20px;
    color: var(--text);
    line-height: 1.2;
}
.down_mbps {
    --series: var(--accent);
    color: var(--series);
}
.up_mbps {
    --series: color-mix(in srgb, #9b51e0 70%, var(--text));
    color: var(--series);
}
.readings small,
.caption,
.message,
.plot {
    font-size: 12px;
    color: var(--muted);
    font-weight: 400;
}
.graph {
    padding: 26px 6px 36px 54px;
}
.plot {
    position: relative;
    height: 206px;
    cursor: crosshair;
    touch-action: pan-y;
}
.canvas {
    position: absolute;
    inset: 0;
    height: 100%;
    width: 100%;
    overflow: visible;
}
.gridline {
    position: absolute;
    width: 100%;
    border-top: 1px dashed var(--line);
}
.gridline span {
    position: absolute;
    right: calc(100% + 10px);
    transform: translateY(-55%);
}
.times {
    position: absolute;
    top: calc(100% + 9px);
    width: 100%;
}
.times span {
    position: absolute;
    transform: translateX(-50%);
}
.times span:first-child {
    transform: none;
}
.times span:last-child {
    transform: translateX(-100%);
}
.tip {
    position: absolute;
    top: 4px;
    width: 198px;
    max-width: 100%;
    pointer-events: none;
    padding: 10px;
    border: 1px solid var(--border);
    border-radius: 8px;
    background: var(--paper);
    color: var(--muted);
    box-shadow: 0 4px 12px #0001;
}
.tip div,
.caption {
    display: flex;
    justify-content: space-between;
    margin-top: 4px;
}
.caption {
    border-top: 1px solid var(--line);
    padding-top: 10px;
}
.message {
    padding: 26px 0;
    font-size: 14px;
}
@media (max-width: 760px) {
    .summary .plot {
        height: 154px;
    }
    .summary .graph {
        padding-top: 20px;
    }
    .summary .panel-title {
        gap: 8px;
    }
    .period {
        width: 100%;
        flex-wrap: nowrap;
    }
    .period button {
        flex: 1;
        padding: 4px 1px;
        font-size: 12px;
        min-height: 44px;
    }
    .readings {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 8px;
    }
    .readings button {
        grid-template-columns: 1fr;
        gap: 4px;
    }
    .readings b {
        font-size: 17px;
    }
    .graph {
        padding-left: 46px;
    }
}
</style>
