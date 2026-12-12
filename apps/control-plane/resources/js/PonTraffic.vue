<script setup lang="ts">
import { wibStamp } from "./time";
import type { Port } from "./PonPorts.vue";
defineProps<{ port: Port; en: boolean }>();
function rate(value: number | null) {
    return value === null ? "—" : value.toFixed(3).replace(/\.?0+$/, "");
}
</script>
<template>
    <small
        v-if="port.traffic"
        class="pon-speed"
        :title="wibStamp(port.traffic.sampled_at * 1000, en)"
        >↓ {{ rate(port.traffic.down_mbps) }} · ↑
        {{ rate(port.traffic.up_mbps) }} Mbps</small
    >
</template>
<style scoped>
.pon-speed {
    display: block;
    font-variant-numeric: tabular-nums;
    color: var(--muted);
    font-size: 12px;
}
</style>
