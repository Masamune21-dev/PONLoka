<script setup lang="ts" generic="T extends object">
import { Plus, Trash2 } from "@lucide/vue";
defineProps<{
    rows: T[];
    title: string;
    en: boolean;
    max: number;
    optional?: boolean;
}>();
defineEmits<{ add: []; remove: [index: number] }>();
</script>
<template>
    <section class="panel config-rows">
        <div class="top">
            <h2>
                {{ title }}<span class="total">{{ rows.length }}</span>
            </h2>
            <button
                type="button"
                class="add"
                v-if="rows.length < max"
                :aria-label="(en ? 'Add ' : 'Tambah ') + title"
                @click="$emit('add')"
            >
                <Plus />{{ en ? "Add" : "Tambah" }}
            </button>
        </div>
        <slot name="hint" />
        <div v-for="(row, i) in rows" :key="i" class="line">
            <div class="inputs"><slot :row="row" :index="i" /></div>
            <button
                type="button"
                v-if="optional || rows.length > 1"
                :aria-label="
                    (en ? 'Remove ' : 'Hapus ') + title + ' ' + (i + 1)
                "
                @click="$emit('remove', i)"
            >
                <Trash2 />
            </button>
        </div>
    </section>
</template>
<style scoped>
.config-rows {
    padding: 16px;
    container-type: inline-size;
}
.top,
.line {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
}
.top {
    flex-wrap: wrap;
}
.line {
    align-items: flex-start;
    margin-top: 12px;
}
.line + .line {
    padding-top: 12px;
    border-top: 1px solid var(--line);
}
.inputs {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 12px;
    flex: 1;
    min-width: 0;
}
.line button {
    color: var(--red);
    padding: 8px;
    margin-top: 25px;
}
.add {
    padding: 6px 10px;
    font-size: 13px;
    color: var(--accent);
}
@container (max-width:640px) {
    .inputs {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}
@container (max-width:340px) {
    .inputs {
        grid-template-columns: 1fr;
    }
    .line {
        display: grid;
        grid-template-columns: 1fr;
    }
    .line button {
        justify-self: end;
        margin: 0;
    }
}
</style>
