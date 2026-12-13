<script setup lang="ts">
import {
    ComboboxRoot,
    ComboboxAnchor,
    ComboboxInput,
    ComboboxTrigger,
    ComboboxContent,
    ComboboxPortal,
    ComboboxEmpty,
    ComboboxItem,
    ComboboxItemIndicator,
    ComboboxViewport,
} from "reka-ui";
import { Check, ChevronDown, Search } from "@lucide/vue";
import type { Port } from "./PonPorts.vue";
const p = defineProps<{ ports: Port[]; en: boolean; selected: Port }>();
const emit = defineEmits<{ choose: [id: string] }>();
const name = (port: Port) => port.olt + " · PON " + port.slot + "/" + port.port;
const label = () => name(p.selected);
</script>
<template>
    <div class="picker">
        <ComboboxRoot
            :model-value="selected.id"
            @update:model-value="
                (id) => {
                    if (typeof id === 'string') emit('choose', id);
                }
            "
            open-on-click
        >
            <ComboboxAnchor class="pick" as-child
                ><div>
                    <Search aria-hidden="true" />
                    <ComboboxInput
                        :display-value="label"
                        :title="name(selected)"
                        :aria-label="
                            en
                                ? 'Search OLT or PON port'
                                : 'Cari OLT atau port PON'
                        "
                        :placeholder="
                            en ? 'Search OLT or port' : 'Cari OLT atau port'
                        "
                        @focus="($event.target as HTMLInputElement).select()"
                    />
                    <ComboboxTrigger
                        type="button"
                        :aria-label="en ? 'Select port' : 'Pilih port'"
                        ><ChevronDown
                    /></ComboboxTrigger></div
            ></ComboboxAnchor>
            <ComboboxPortal
                ><ComboboxContent
                    style="z-index: 60"
                    position="popper"
                    :side-offset="5"
                    :collision-padding="12"
                >
                    <div class="port-options">
                        <ComboboxViewport class="port-scroll">
                            <ComboboxEmpty class="port-empty">{{
                                en ? "No ports found" : "Port tidak ditemukan"
                            }}</ComboboxEmpty>
                            <ComboboxItem
                                v-for="port in ports"
                                :key="port.id"
                                class="port-option"
                                :value="port.id"
                                :text-value="name(port)"
                            >
                                <span>{{ name(port) }}</span>
                                <ComboboxItemIndicator
                                    ><Check
                                /></ComboboxItemIndicator>
                            </ComboboxItem>
                        </ComboboxViewport></div></ComboboxContent
            ></ComboboxPortal>
        </ComboboxRoot>
    </div>
</template>
<style scoped>
.picker {
    min-width: 0;
    flex: 1;
    max-width: 350px;
}
.pick,
.port-option {
    display: flex;
    align-items: center;
    padding-left: 12px;
    gap: 8px;
}
.pick {
    background: var(--bg);
    border: 1px solid var(--border);
    border-radius: var(--control-radius);
    color: var(--muted);
}
.pick:focus-within {
    outline: 2px solid var(--accent);
    outline-offset: 1px;
}
.pick input,
.pick button {
    color: var(--text);
    background: none;
    border: none;
    min-height: 36px;
    padding: 0;
    font-size: 13px;
}
.pick input {
    flex: 1;
    min-width: 0;
    text-overflow: ellipsis;
    outline: none;
}
.pick button {
    width: 38px;
}
.port-options {
    position: relative;
    z-index: 60;
    width: var(--reka-combobox-trigger-width, 280px);
    max-width: calc(100vw - 24px);
    border: 1px solid var(--border);
    border-radius: 8px;
    background: var(--paper);
    box-shadow: 0 8px 25px #091d391a;
    overflow: hidden;
}
.port-options :deep(.port-scroll) {
    max-height: min(288px, 40dvh, var(--reka-combobox-content-available-height, 288px));
    overflow: auto;
    padding: 4px;
}
.port-option,
.port-empty {
    font-size: 14px;
    padding: 10px;
    justify-content: space-between;
    overflow-wrap: anywhere;
}
.port-option {
    cursor: pointer;
    border-radius: 5px;
}
.port-option[data-highlighted] {
    background: var(--soft);
    color: var(--accent);
}
.port-option[data-state="checked"] {
    font-weight: 600;
}
@media (max-width: 760px) {
    .pick input,
    .pick button,
    .port-option {
        min-height: 44px;
    }
    .pick button {
        width: 44px;
    }
}
</style>
