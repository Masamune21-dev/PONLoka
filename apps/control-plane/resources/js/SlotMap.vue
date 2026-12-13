<script setup lang="ts">
import { wibStamp } from "./time";
import { computed } from "vue";
import { Link } from "@inertiajs/vue3";
import { Cable } from "@lucide/vue";
import type { Port } from "./PonPorts.vue";
const p = defineProps<{ ports: Port[]; root: string; en: boolean }>();
const slots = computed(() => {
    const groups = new Map<number, Port[]>();
    for (const item of p.ports) {
        if (!groups.has(item.slot)) groups.set(item.slot, []);
        groups.get(item.slot)!.push(item);
    }
    return Array.from(groups);
});
</script>
<template>
    <section class="panel slots">
        <div class="panel-title">
            <h2>
                <Cable />{{ en ? "Slots and PON ports" : "Slot dan port PON"
                }}<span class="total">{{ slots.length }} slot</span>
            </h2>
        </div>
        <p v-if="slots.length">
            {{
                en
                    ? "Online ONUs / total per port"
                    : "ONU online / total per port"
            }}
            · {{ en ? "Link state" : "Status link" }}
            <span class="up">● Up</span> <span class="bad">● Down</span>
            <span>○ {{ en ? "Unknown" : "Belum diketahui" }}</span>
        </p>
        <div class="slot" v-for="[n, items] in slots" :key="n">
            <b
                >Slot {{ n }}<small>{{ items.length }} PON</small></b
            >
            <div>
                <Link
                    v-for="o in items"
                    :key="o.id"
                    :href="root + '/' + o.id + '/onus'"
                    :class="{ fault: o.los || o.oper === 'down' }"
                    :title="
                        [
                            'PON ' + o.slot + '/' + o.port,
                            o.description,
                            o.link_observed_at
                                ? wibStamp(o.link_observed_at, en)
                                : null,
                        ]
                            .filter(Boolean)
                            .join(' · ')
                    "
                >
                    <b
                        >PON {{ o.port }}
                        <span class="sr-only"
                            >Slot {{ o.slot }} · Link {{ o.oper }}</span
                        ><i aria-hidden="true" :class="o.oper">{{
                            o.oper === "up" || o.oper === "down" ? "●" : "○"
                        }}</i></b
                    >
                    <span>{{
                        o.total
                            ? o.online + " / " + o.total
                            : en
                              ? "Empty"
                              : "Kosong"
                    }}</span>
                    <small v-if="o.description">{{ o.description }}</small>
                    <small v-if="o.los" class="bad">{{ o.los }} LOS</small>
                    <small
                        class="warn"
                        v-if="o.total && o.freshness !== 'fresh'"
                        >{{ en ? "Stale" : "Terlambat" }}</small
                    >
                </Link>
            </div>
        </div>
        <p v-if="!slots.length">
            {{ en ? "No ports recorded yet." : "Belum ada port terdaftar." }}
        </p>
    </section>
</template>
<style scoped>
.slots {
    container-type: inline-size;
}
.slots .panel-title {
    flex-wrap: wrap;
}
.slots h2 {
    flex-wrap: wrap;
}
.slots p {
    padding: 0 var(--inset) 14px;
    font-size: 13px;
}
.slots p span {
    white-space: nowrap;
    margin-left: 8px;
}
.slot {
    display: grid;
    grid-template-columns: 66px minmax(0, 1fr);
    gap: 12px;
    padding: 16px var(--inset);
    border-top: 1px solid var(--border);
}
.slot > div {
    display: grid;
    gap: 8px;
    grid-template-columns: repeat(8, minmax(0, 1fr));
}
.slot > b small {
    display: block;
    margin-top: 4px;
}
a {
    display: grid;
    align-content: start;
    gap: 3px;
    padding: 9px 10px;
    background: var(--bg);
    border: 1px solid var(--border);
    border-radius: 9px;
    overflow-wrap: anywhere;
}
a b {
    display: flex;
    align-items: center;
    justify-content: space-between;
    font-size: 13px;
    color: var(--text);
}
a i {
    font-style: normal;
    color: var(--muted);
    font-size: 11px;
}
a.fault {
    border-color: color-mix(in srgb, var(--red) 54%, var(--paper));
    background: color-mix(in srgb, var(--red) 5%, var(--paper));
}
a:hover {
    background: var(--soft);
    border-color: var(--accent);
    text-decoration: none;
}
span,
small {
    font-size: 12px;
    color: var(--muted);
    font-weight: 400;
    font-variant-numeric: tabular-nums;
}
.up {
    color: var(--green);
}
.bad,
.down {
    color: var(--red);
    font-weight: 600;
}
.warn {
    color: var(--amber);
}
@container (max-width:840px) {
    .slot > div {
        grid-template-columns: repeat(4, minmax(0, 1fr));
    }
}
@container (max-width:520px) {
    .slot {
        grid-template-columns: minmax(0, 1fr);
        padding: 14px;
    }
    .slot > b small {
        display: inline;
        margin-left: 8px;
    }
}
@container (max-width:390px) {
    .slot > div {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}
</style>
