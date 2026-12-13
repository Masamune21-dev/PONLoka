<script setup lang="ts">
import { Save } from "@lucide/vue";

defineProps<{ en: boolean; disabled: boolean }>();
defineEmits<{ save: [] }>();
</script>

<template>
    <form class="panel preferences" @submit.prevent="$emit('save')">
        <div class="settings-content">
            <div class="intro">
                <h2><slot name="title" /></h2>
                <small><slot name="description" /></small>
            </div>
            <div class="settings-fields"><slot /></div>
        </div>
        <div class="save-bar">
            <button type="submit" class="primary" :disabled="disabled">
                <Save />{{ en ? "Save settings" : "Simpan pengaturan" }}
            </button>
        </div>
        <slot name="history" />
    </form>
</template>

<style scoped>
.settings-content {
    display: grid;
    grid-template-columns: minmax(220px, 32%) minmax(0, 1fr);
    gap: calc(2 * var(--card-gap));
    align-items: start;
    padding: var(--inset);
}
.intro h2 :deep(svg) {
    color: var(--accent);
}
.intro small {
    display: block;
    color: var(--muted);
    font-size: 13px;
    margin: 5px 0 0 26px;
    max-width: 35ch;
}
.settings-fields {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 14px var(--inset);
    align-items: start;
}
.settings-fields :deep(label:not(.check)) {
    display: grid;
    gap: 6px;
    font-weight: 600;
    min-width: 0;
}
.settings-fields :deep(label > :is(input:not([type="checkbox"]), select)) {
    width: 100%;
    min-width: 0;
    font-weight: 400;
}
.settings-fields :deep(.span) {
    grid-column: 1 / -1;
}
.save-bar {
    display: flex;
    justify-content: flex-end;
    border-top: 1px solid var(--line);
    padding: 14px var(--inset);
}
@media (max-width: 850px) {
    .settings-content {
        grid-template-columns: minmax(0, 1fr);
        gap: var(--card-gap);
    }
    .intro small {
        max-width: none;
        margin-left: 0;
    }
}
@media (max-width: 640px) {
    .settings-fields {
        grid-template-columns: minmax(0, 1fr);
    }
    .save-bar button {
        width: 100%;
    }
}
</style>
