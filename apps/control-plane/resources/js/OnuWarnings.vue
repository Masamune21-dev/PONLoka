<script setup lang="ts">
import { TriangleAlert } from "@lucide/vue";
import { wibStamp } from "./time";
export type DuplicateGroup = {
    serial: string | null;
    selected: string | null;
    locations: { address: string; state: string }[];
};
const p = defineProps<{
    groups: DuplicateGroup[];
    olt: string;
    at: string | null;
    en: boolean;
}>();
const t = (id: string, en: string) => (p.en ? en : id);
function status(state: string) {
    switch (state) {
        case "working":
            return "Online";
        case "los":
            return "LOS";
        case "dyinggasp":
            return "Dying gasp";
        case "offline":
            return "Offline";
        default:
            return t("Belum pasti", "Unconfirmed");
    }
}
</script>
<template>
    <section
        class="panel duplicates"
        :aria-label="t('Seri ONU ganda', 'Duplicate ONU serials')"
    >
        <div class="panel-title">
            <h2>
                <TriangleAlert />{{
                    t("Seri ONU ganda", "Duplicate ONU serials")
                }}
                · {{ olt }}
            </h2>
            <small v-if="at">{{ wibStamp(at, en) }}</small>
        </div>
        <div
            class="group"
            v-for="group in groups"
            :key="group.serial ?? group.locations[0].address"
        >
            <div>
                <strong>{{
                    group.serial ??
                    t("Seri belum tercatat", "Serial unavailable")
                }}</strong>
                <small>{{
                    group.selected
                        ? t("Slot / PON / ONU", "Slot / PON / ONU")
                        : t(
                              "Periksa posisi ONU. Pembacaan seri ini dilewati.",
                              "Check ONU locations. This serial was skipped.",
                          )
                }}</small>
            </div>
            <ul>
                <li v-for="loc in group.locations" :key="loc.address">
                    <code>{{ loc.address }}</code>
                    <span :class="{ online: loc.state === 'working' }">{{
                        status(loc.state)
                    }}</span>
                    <strong v-if="group.selected === loc.address">{{
                        t("Dipantau", "Monitored")
                    }}</strong>
                </li>
            </ul>
        </div>
    </section>
</template>
<style scoped>
.duplicates {
    border-color: color-mix(in srgb, var(--amber) 45%, var(--line));
    overflow-wrap: anywhere;
}
.duplicates h2 svg {
    color: var(--amber);
}
.group {
    display: grid;
    grid-template-columns: minmax(180px, 32%) minmax(0, 1fr);
    padding: 14px var(--inset);
    gap: var(--card-gap);
    border-top: 1px solid var(--line);
}
small {
    display: block;
    color: var(--muted);
    font-size: 13px;
}
ul {
    display: grid;
    gap: 6px;
}
li {
    display: flex;
    gap: 12px;
    align-items: center;
    flex-wrap: wrap;
}
code {
    min-width: 10ch;
}
li strong {
    color: var(--accent);
    font-size: 13px;
}
.online {
    color: var(--green);
}
@media (max-width: 650px) {
    .group {
        grid-template-columns: minmax(0, 1fr);
    }
}
</style>
