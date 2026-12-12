<script setup lang="ts">
import { wibStamp } from "./time";
import { computed, ref } from "vue";
import { CircuitBoard } from "@lucide/vue";
export type Card = {
    index: number;
    description: string | null;
    model: string | null;
    serial: string | null;
    software: string | null;
    firmware: string | null;
};
const p = defineProps<{
    cards: Card[];
    observed: string | null;
    en: boolean;
}>();
const t = (id: string, en: string) => (p.en ? en : id);
const filter = ref("");
const groups = computed(() =>
    Array.from(new Set(p.cards.map((c) => c.model).filter(Boolean))),
);
const visible = computed(() =>
    p.cards.filter((c) => !filter.value || c.model === filter.value),
);
</script>
<template>
    <details class="panel card-inventory">
        <summary>
            <CircuitBoard />{{ t("Kartu fisik", "Hardware cards")
            }}<span class="total">{{ cards.length }}</span
            ><small>{{ groups.join(" · ") }}</small>
        </summary>
        <div class="toolbar">
            <span
                >{{ t("Indeks entitas SNMP", "SNMP entity index")
                }}<template v-if="observed">
                    ·
                    {{ wibStamp(observed, en) }}</template
                ></span
            >
            <select aria-label="Model" v-model="filter">
                <option value="">{{ t("Semua model", "All models") }}</option>
                <option v-for="model in groups" :key="model!" :value="model">
                    {{ model }}
                </option>
            </select>
        </div>
        <table>
            <thead>
                <tr>
                    <th>{{ t("Indeks", "Index") }}</th>
                    <th>Model</th>
                    <th>{{ t("Nomor seri", "Serial number") }}</th>
                    <th>Firmware</th>
                    <th>Software</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="c in visible" :key="c.index">
                    <td :data-label="t('Indeks', 'Index')">{{ c.index }}</td>
                    <td data-label="Model">
                        <strong>{{ c.model }}</strong><small>{{
                            c.description
                        }}</small>
                    </td>
                    <td :data-label="t('Nomor seri', 'Serial number')">
                        <code>{{ c.serial || "—" }}</code>
                    </td>
                    <td data-label="Firmware">{{ c.firmware || "—" }}</td>
                    <td data-label="Software">{{ c.software || "—" }}</td>
                </tr>
            </tbody>
        </table>
    </details>
</template>
<style scoped src="./olt-panel.css"></style>
