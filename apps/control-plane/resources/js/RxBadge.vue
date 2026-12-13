<script setup lang="ts">
import { computed } from "vue";
import { Check, TriangleAlert, CircleAlert } from "@lucide/vue";
import { useRx } from "./rx";
const { rxLevel } = useRx();
// Historical readings have no live status. Only an explicit offline state hides RX.
const p = withDefaults(
    defineProps<{
        value?: number | null;
        en: boolean;
        online?: boolean;
        expanded?: boolean;
    }>(),
    { online: true },
);
const level = computed(() => rxLevel(p.online === false ? null : p.value));
const label = computed(
    () =>
        ({
            good: p.en ? "Healthy" : "Baik",
            warning: p.en ? "Warning" : "Waspada",
            critical: p.en ? "Critical" : "Kritis",
            none: p.en ? "No RX data" : "RX tidak tersedia",
        })[level.value],
);
const text = computed(() => {
    const n = p.value;
    if (level.value === "none" || n == null) return "—";
    return rxLevel(Number(n.toFixed(2))) === level.value
        ? n.toFixed(2)
        : n.toFixed(3);
});
</script>
<template>
    <span class="rx-badge" :data-level="level" :title="label">
        <Check v-if="level === 'good'" aria-hidden="true" /><TriangleAlert
            v-else-if="level === 'warning'"
            aria-hidden="true"
        /><CircleAlert v-else-if="level === 'critical'" aria-hidden="true" />
        {{ text }}<template v-if="expanded && level !== 'none'"> dBm</template>
        <span :class="{ 'sr-only': !expanded }">{{ label }}</span>
    </span>
</template>
<style scoped>
.rx-badge {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    font-weight: 600;
    font-size: 12px;
    line-height: 1.45;
    font-variant-numeric: tabular-nums;
    background: color-mix(in srgb, currentColor 8%, var(--paper));
    border-radius: 6px;
    padding: 3px 6px;
    vertical-align: middle;
    white-space: nowrap;
}
.rx-badge svg {
    width: 13px;
    height: 13px;
    flex: none;
    stroke-width: 2.5;
}
</style>
